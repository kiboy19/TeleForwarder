<?php

namespace App\Jobs;

use App\Exceptions\TdlibServiceException;
use App\Models\GroupJoinItem;
use App\Models\TelegramAccount;
use App\Services\TdlibClient;
use App\Services\TelegramErrorPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class ProcessAccountJoinQueueJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;
    public int $timeout = 90;

    public function __construct(public readonly string $accountId) {}

    public function handle(TdlibClient $tdlib, TelegramErrorPolicy $policy): void
    {
        // Share per-account lock with ProcessAccountQueueJob so forward and join never collide.
        $lock = Cache::lock("tg_account:{$this->accountId}", 95);
        if (! $lock->get()) {
            $account = TelegramAccount::query()->find($this->accountId);
            if (
                $account
                && $account->archived_at === null
                && $account->auth_status === 'ready'
                && ! $account->is_queue_paused
                && $account->groupJoinItems()->where('status', 'pending')->exists()
            ) {
                self::dispatch($this->accountId)->delay(5);
            }

            return;
        }

        try {
            $this->processNextItem($tdlib, $policy);
        } finally {
            $lock->release();
        }
    }

    private function processNextItem(TdlibClient $tdlib, TelegramErrorPolicy $policy): void
    {
        $account = TelegramAccount::query()->find($this->accountId);
        if (
            ! $account
            || $account->archived_at !== null
            || $account->auth_status !== 'ready'
            || $account->is_queue_paused
        ) {
            return;
        }

        if ($account->cooldown_until && $account->cooldown_until->isFuture()) {
            self::dispatch($this->accountId)->delay($account->cooldown_until);

            return;
        }

        // Account-level pacing gate: prevents multiple concurrent job chains from bypassing anti-ban delay.
        $nowUtc = CarbonImmutable::now('UTC');
        $nextAllowedTs = (int) Cache::get(self::pacingCacheKey($account->id), 0);
        if ($nextAllowedTs > $nowUtc->getTimestamp()) {
            self::dispatch($this->accountId)->delay(CarbonImmutable::createFromTimestampUTC($nextAllowedTs));

            return;
        }

        /** @var GroupJoinItem|null $item */
        $item = DB::transaction(function () use ($account): ?GroupJoinItem {
            $now = CarbonImmutable::now('UTC');
            $candidate = GroupJoinItem::query()
                ->where('telegram_account_id', $account->id)
                ->where('status', 'pending')
                ->where(function ($q) use ($now): void {
                    $q->whereNull('next_retry_at')
                        ->orWhere('next_retry_at', '<=', $now);
                })
                ->orderBy('id')
                ->lockForUpdate()
                ->first();

            if (! $candidate) {
                return null;
            }

            $candidate->update([
                'status' => 'processing',
                'locked_at' => $now,
                'attempt_count' => $candidate->attempt_count + 1,
            ]);

            return $candidate;
        });

        if (! $item) {
            return;
        }

        try {
            $res = $tdlib->joinByLink($account->id, $item->normalized_link, $item->link_kind);
        } catch (TdlibServiceException $e) {
            $isTransient = in_array($e->statusCode, [0, 404, 409, 502, 503, 504], true)
                || $e->errorCode === 'TDLIB_UNREACHABLE';

            if ($isTransient && $item->attempt_count < 3) {
                $retryAt = CarbonImmutable::now('UTC')->addSeconds(15);
                $item->update([
                    'status' => 'pending',
                    'locked_at' => null,
                    'next_retry_at' => $retryAt,
                    'error_code' => $e->errorCode,
                    'error_message' => 'Layanan Telegram sedang menyambung ulang. Mencoba otomatis dalam 15 detik.',
                ]);
                self::dispatch($account->id)->delay($retryAt);

                return;
            }

            $this->markFailed($item, $e->errorCode, $e->getMessage() ?: $policy->humanMessage($e->errorCode));
            $this->scheduleNextIfPending($account, heavyJoinPacing: false);

            return;
        }

        $outcome = (string) ($res['outcome'] ?? 'failed');
        $resolvedChatId = isset($res['chat_id']) && $res['chat_id'] !== null ? (int) $res['chat_id'] : null;
        $resolvedChatTitle = isset($res['chat_title']) && is_string($res['chat_title']) && trim($res['chat_title']) !== ''
            ? trim($res['chat_title'])
            : null;

        if (in_array($outcome, ['joined', 'already_member', 'join_request_sent'], true)) {
            $item->update([
                'status' => $outcome,
                'resolved_chat_id' => $resolvedChatId,
                'resolved_chat_title' => $resolvedChatTitle,
                'error_code' => null,
                'error_message' => null,
                'locked_at' => null,
                'next_retry_at' => null,
                'completed_at' => CarbonImmutable::now('UTC'),
            ]);

            $this->scheduleNextIfPending(
                $account,
                heavyJoinPacing: in_array($outcome, ['joined', 'join_request_sent'], true)
            );

            return;
        }

        $errorCode = (string) ($res['error_code'] ?? 'TDLIB_ERROR');

        if ($errorCode === 'FLOOD_WAIT') {
            $now = CarbonImmutable::now('UTC');
            $retrySec = max(5, (int) ($res['retry_after_seconds'] ?? 60));
            $cooldownUntil = $now->addSeconds($retrySec + 5);

            $account->update(['cooldown_until' => $cooldownUntil]);
            $item->update([
                'status' => 'pending',
                'locked_at' => null,
                'next_retry_at' => $cooldownUntil,
                'error_code' => 'FLOOD_WAIT',
                'error_message' => $policy->humanMessage('FLOOD_WAIT', $cooldownUntil),
            ]);

            self::dispatch($account->id)->delay($cooldownUntil);

            return;
        }

        if ($policy->isAccountPauseError($errorCode)) {
            $this->markFailed($item, $errorCode, $policy->humanMessage($errorCode), $resolvedChatId, $resolvedChatTitle);

            $updates = [
                'is_queue_paused' => true,
                'pause_reason' => $policy->isSessionRevoked($errorCode) ? 'session_revoked' : 'peer_flood',
                'last_error_code' => $errorCode,
                'last_error_message' => $policy->humanMessage($errorCode),
            ];
            if ($policy->isSessionRevoked($errorCode)) {
                $updates['auth_status'] = 'revoked';
            }
            $account->update($updates);

            return;
        }

        if ($errorCode === 'CHANNELS_TOO_MUCH') {
            $msg = $policy->humanMessage('CHANNELS_TOO_MUCH');
            DB::transaction(function () use ($item, $msg, $resolvedChatId, $resolvedChatTitle): void {
                $locked = GroupJoinItem::query()->whereKey($item->id)->lockForUpdate()->first();
                if ($locked && ! in_array($locked->status, ['joined', 'already_member', 'join_request_sent', 'cancelled', 'failed'], true)) {
                    $this->markFailed($locked, 'CHANNELS_TOO_MUCH', $msg, $resolvedChatId, $resolvedChatTitle);
                }

                // Account-wide Telegram group quota reached: fail all pending join items across all batches.
                $siblings = GroupJoinItem::query()
                    ->where('telegram_account_id', $item->telegram_account_id)
                    ->where('id', '!=', $item->id)
                    ->where('status', 'pending')
                    ->lockForUpdate()
                    ->get();

                foreach ($siblings as $sibling) {
                    $this->markFailed($sibling, 'CHANNELS_TOO_MUCH', $msg);
                }
            });

            return;
        }

        $this->markFailed($item, $errorCode, $policy->humanMessage($errorCode), $resolvedChatId, $resolvedChatTitle);
        $this->scheduleNextIfPending($account, heavyJoinPacing: false);
    }

    private function markFailed(
        GroupJoinItem $item,
        string $code,
        string $message,
        ?int $resolvedChatId = null,
        ?string $resolvedChatTitle = null,
    ): void {
        $item->update([
            'status' => 'failed',
            'resolved_chat_id' => $resolvedChatId ?? $item->resolved_chat_id,
            'resolved_chat_title' => $resolvedChatTitle ?? $item->resolved_chat_title,
            'locked_at' => null,
            'error_code' => $code,
            'error_message' => $message,
            'completed_at' => CarbonImmutable::now('UTC'),
        ]);
    }

    public static function pacingCacheKey(string $accountId): string
    {
        return "tg_join_next_at:{$accountId}";
    }

    private function scheduleNextIfPending(TelegramAccount $account, bool $heavyJoinPacing): void
    {
        if ($heavyJoinPacing) {
            $min = max(1, (int) config('rajahemat.join_pacing_min_sec', 30));
            $max = max($min, (int) config('rajahemat.join_pacing_max_sec', 60));
        } else {
            $min = max(1, (int) config('rajahemat.join_error_pacing_min_sec', 5));
            $max = max($min, (int) config('rajahemat.join_error_pacing_max_sec', 10));
        }

        $delaySec = random_int($min, $max);
        $nextAllowedTs = CarbonImmutable::now('UTC')->getTimestamp() + $delaySec;
        Cache::put(self::pacingCacheKey($account->id), $nextAllowedTs, $delaySec + 60);

        $account->refresh();
        if ($account->auth_status !== 'ready' || $account->is_queue_paused || $account->archived_at !== null) {
            return;
        }

        $hasMore = $account->groupJoinItems()->where('status', 'pending')->exists();
        if (! $hasMore) {
            return;
        }

        self::dispatch($account->id)->delay($delaySec);
    }
}
