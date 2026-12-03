<?php

namespace App\Jobs;

use App\Exceptions\TdlibServiceException;
use App\Http\Controllers\Internal\TdlibWebhookController;
use App\Models\DispatchEvent;
use App\Models\DispatchTarget;
use App\Models\TelegramAccount;
use App\Services\TdlibClient;
use App\Services\TelegramErrorPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class ProcessAccountQueueJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;
    public int $timeout = 90;

    public function __construct(public readonly string $accountId) {}

    public function handle(TdlibClient $tdlib, TelegramErrorPolicy $policy): void
    {
        $lock = Cache::lock("tg_account:{$this->accountId}", 95);
        if (! $lock->get()) {
            $account = TelegramAccount::query()->find($this->accountId);
            if (
                $account
                && $account->archived_at === null
                && $account->auth_status === 'ready'
                && ! $account->is_queue_paused
                && $account->dispatchTargets()->where('dispatch_targets.status', 'pending')->exists()
            ) {
                self::dispatch($this->accountId)->delay(2);
            }

            return;
        }

        try {
            $this->processNextTarget($tdlib, $policy);
        } finally {
            $lock->release();
        }
    }

    private function processNextTarget(TdlibClient $tdlib, TelegramErrorPolicy $policy): void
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

        /** @var DispatchTarget|null $target */
        $target = DB::transaction(function () use ($account): ?DispatchTarget {
            $now = now()->utc();
            $candidate = DispatchTarget::query()
                ->select('dispatch_targets.*')
                ->join('dispatches', 'dispatches.id', '=', 'dispatch_targets.dispatch_id')
                ->where('dispatches.telegram_account_id', $account->id)
                ->where('dispatch_targets.status', 'pending')
                ->where(function ($q) use ($now): void {
                    $q->whereNull('dispatch_targets.next_retry_at')
                        ->orWhere('dispatch_targets.next_retry_at', '<=', $now);
                })
                ->orderByRaw("CASE WHEN dispatches.mode = 'immediate' THEN 0 ELSE 1 END ASC")
                ->orderByRaw('COALESCE(dispatch_targets.scheduled_for_utc, dispatches.scheduled_for_utc) ASC')
                ->orderBy('dispatch_targets.id')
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

            DispatchEvent::create([
                'dispatch_target_id' => $candidate->id,
                'event_type' => 'claimed',
                'from_status' => 'pending',
                'to_status' => 'processing',
                'created_at' => $now,
            ]);

            return $candidate->load('dispatch');
        });

        if (! $target) {
            return;
        }

        $dispatch = $target->dispatch;
        $now = now()->utc();
        $effectiveScheduledForUtc = $target->effectiveScheduledForUtc();

        // Enforce FR-06: never silently send immediately if scheduled time already passed (< 15s left).
        if (
            $dispatch->mode === 'scheduled'
            && $effectiveScheduledForUtc !== null
            && $now->gte($effectiveScheduledForUtc->subSeconds(15))
        ) {
            $this->markFailed($target, 'SCHEDULE_TIME_PASSED', $policy->humanMessage('SCHEDULE_TIME_PASSED'));
            $this->scheduleNextIfPending($account, $dispatch->mode);

            return;
        }

        // Verify source message before forwarding (FR-03).
        try {
            $verify = $tdlib->verifyMessage($account->id, (int) $dispatch->source_chat_id, (int) $dispatch->source_message_id);
        } catch (TdlibServiceException $e) {
            // Read-only verify never forwarded anything: mark failed (retryable via UR-09), never needs_check.
            $this->markFailed($target, $e->errorCode, $e->getMessage() ?: $policy->humanMessage($e->errorCode));
            $this->scheduleNextIfPending($account, $dispatch->mode);

            return;
        }

        if (! ($verify['exists'] ?? false) || ! ($verify['has_photo'] ?? false)) {
            $this->failSourceForDispatch($target, 'MESSAGE_NOT_FOUND', $policy->humanMessage('MESSAGE_NOT_FOUND'));
            $this->scheduleNextIfPending($account, $dispatch->mode);

            return;
        }

        if (! ($verify['can_be_forwarded'] ?? false)) {
            $this->failSourceForDispatch($target, 'PROTECTED_CONTENT', $policy->humanMessage('PROTECTED_CONTENT'));
            $this->scheduleNextIfPending($account, $dispatch->mode);

            return;
        }

        // Re-check FR-06 15s cutoff immediately before forwarding in case verifyMessage() was slow.
        if (
            $dispatch->mode === 'scheduled'
            && $effectiveScheduledForUtc !== null
            && now()->utc()->gte($effectiveScheduledForUtc->subSeconds(15))
        ) {
            $this->markFailed($target, 'SCHEDULE_TIME_PASSED', $policy->humanMessage('SCHEDULE_TIME_PASSED'));
            $this->scheduleNextIfPending($account, $dispatch->mode);

            return;
        }

        DispatchEvent::create([
            'dispatch_target_id' => $target->id,
            'event_type' => 'tdlib_requested',
            'from_status' => 'processing',
            'to_status' => 'processing',
            'created_at' => now()->utc(),
        ]);

        try {
            $res = $tdlib->forward(
                accountId: $account->id,
                fromChatId: (int) $dispatch->source_chat_id,
                messageId: (int) $dispatch->source_message_id,
                toChatId: (int) $target->chat_id,
                topicId: $target->topic_id !== null ? (int) $target->topic_id : null,
                scheduleDateUtc: $dispatch->mode === 'scheduled' && $effectiveScheduledForUtc
                    ? $effectiveScheduledForUtc->getTimestamp()
                    : null,
                idempotencyRef: "{$dispatch->idempotency_key}:{$target->id}",
            );
        } catch (TdlibServiceException $e) {
            if ($e->statusCode >= 400 && $e->statusCode < 500) {
                // Definite pre-send HTTP 4xx rejection (e.g. 404 Account not connected): never forwarded.
                $this->markFailed($target, $e->errorCode, $e->getMessage() ?: $policy->humanMessage($e->errorCode));
            } else {
                // Transport timeout or 5xx after sending request -> mark needs_check, NEVER auto-retry.
                $this->markNeedsCheck($target, $e->errorCode, $policy->humanMessage($e->errorCode));
            }
            $this->scheduleNextIfPending($account, $dispatch->mode);

            return;
        }

        if ($res['accepted'] ?? false) {
            $tempId = isset($res['temp_message_id']) ? (int) $res['temp_message_id'] : null;
            $schedId = isset($res['scheduled_message_id']) ? (int) $res['scheduled_message_id'] : null;

            if ($dispatch->mode === 'scheduled' && $schedId !== null) {
                $target->update([
                    'status' => 'scheduled',
                    'temp_telegram_message_id' => $tempId,
                    'scheduled_message_id' => $schedId,
                ]);
                DispatchEvent::create([
                    'dispatch_target_id' => $target->id,
                    'event_type' => 'scheduled_confirmed',
                    'from_status' => 'processing',
                    'to_status' => 'scheduled',
                    'external_ref' => (string) $schedId,
                    'created_at' => now()->utc(),
                ]);
            } else {
                $target->update([
                    'temp_telegram_message_id' => $tempId,
                ]);

                if ($tempId !== null) {
                    $early = Cache::pull(TdlibWebhookController::earlySendCacheKey($account->id, (int) $target->chat_id, $tempId));
                    if (is_array($early) && isset($early['event'], $early['payload']) && is_array($early['payload'])) {
                        app(TdlibWebhookController::class)->replayCachedSendEvent(
                            $account->id,
                            (string) $early['event'],
                            $early['payload']
                        );
                    }
                }
            }

            $this->scheduleNextIfPending($account, $dispatch->mode);

            return;
        }

        $errorCode = (string) ($res['error_code'] ?? 'TDLIB_ERROR');

        if ($errorCode === 'FLOOD_WAIT') {
            $retrySec = max(5, (int) ($res['retry_after_seconds'] ?? 30));
            $nowImmutable = CarbonImmutable::now('UTC');
            $cooldownUntil = $nowImmutable->addSeconds($retrySec + 5);
            $account->update(['cooldown_until' => $cooldownUntil]);
            $target->update([
                'status' => 'pending',
                'locked_at' => null,
                'next_retry_at' => $cooldownUntil,
                'error_code' => 'FLOOD_WAIT',
                'error_message' => $policy->humanMessage('FLOOD_WAIT', $cooldownUntil),
            ]);
            DispatchEvent::create([
                'dispatch_target_id' => $target->id,
                'event_type' => 'flood_wait_delayed',
                'from_status' => 'processing',
                'to_status' => 'pending',
                'payload_sanitized' => ['retry_after_seconds' => $retrySec],
                'created_at' => $nowImmutable,
            ]);
            self::dispatch($account->id)->delay($cooldownUntil);

            return;
        }

        if ($policy->isAccountPauseError($errorCode)) {
            $this->markFailed($target, $errorCode, $policy->humanMessage($errorCode));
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
            DispatchEvent::create([
                'dispatch_target_id' => $target->id,
                'event_type' => $policy->isSessionRevoked($errorCode) ? 'session_revoked_paused' : 'peer_flood_paused',
                'from_status' => 'failed',
                'to_status' => 'failed',
                'payload_sanitized' => ['error_code' => $errorCode],
                'created_at' => now()->utc(),
            ]);

            return;
        }

        if ($policy->isSourceFatal($errorCode)) {
            $this->failSourceForDispatch($target, $errorCode, $policy->humanMessage($errorCode));
            $this->scheduleNextIfPending($account, $dispatch->mode);

            return;
        }

        // Isolated per-group failure (FR-08): mark this target failed and continue to next group.
        $this->markFailed($target, $errorCode, $policy->humanMessage($errorCode));
        $this->scheduleNextIfPending($account, $dispatch->mode);
    }

    private function markFailed(DispatchTarget $target, string $code, string $message): void
    {
        $now = now()->utc();
        $from = $target->status;
        $target->update([
            'status' => 'failed',
            'error_code' => $code,
            'error_message' => $message,
            'completed_at' => $now,
        ]);
        DispatchEvent::create([
            'dispatch_target_id' => $target->id,
            'event_type' => 'failed',
            'from_status' => $from,
            'to_status' => 'failed',
            'payload_sanitized' => ['error_code' => $code],
            'created_at' => $now,
        ]);
    }

    private function failSourceForDispatch(DispatchTarget $target, string $code, string $message): void
    {
        DB::transaction(function () use ($target, $code, $message): void {
            $lockedTarget = DispatchTarget::query()->whereKey($target->id)->lockForUpdate()->first();
            if ($lockedTarget && ! in_array($lockedTarget->status, ['sent', 'cancelled', 'failed'], true)) {
                $this->markFailed($lockedTarget, $code, $message);
            }

            $siblings = DispatchTarget::query()
                ->where('dispatch_id', $target->dispatch_id)
                ->where('id', '!=', $target->id)
                ->where('status', 'pending')
                ->lockForUpdate()
                ->get();

            foreach ($siblings as $sibling) {
                $this->markFailed($sibling, $code, $message);
            }
        });
    }

    private function markNeedsCheck(DispatchTarget $target, string $code, string $message): void
    {
        $now = now()->utc();
        $from = $target->status;
        $target->update([
            'status' => 'needs_check',
            'error_code' => $code,
            'error_message' => $message,
        ]);
        DispatchEvent::create([
            'dispatch_target_id' => $target->id,
            'event_type' => 'marked_needs_check',
            'from_status' => $from,
            'to_status' => 'needs_check',
            'payload_sanitized' => ['error_code' => $code],
            'created_at' => $now,
        ]);

        if (class_exists(ReconcileDispatchTargetJob::class)) {
            ReconcileDispatchTargetJob::dispatch($target->id)->delay(60);
        }
    }

    private function scheduleNextIfPending(TelegramAccount $account, string $mode): void
    {
        $account->refresh();
        if ($account->auth_status !== 'ready' || $account->is_queue_paused || $account->archived_at !== null) {
            return;
        }

        $hasMore = DispatchTarget::query()
            ->join('dispatches', 'dispatches.id', '=', 'dispatch_targets.dispatch_id')
            ->where('dispatches.telegram_account_id', $account->id)
            ->where('dispatch_targets.status', 'pending')
            ->exists();

        if (! $hasMore) {
            return;
        }

        $min = $mode === 'scheduled'
            ? max(1, (int) config('rajahemat.pacing_scheduled_min_sec', 1))
            : max(1, (int) config('rajahemat.pacing_immediate_min_sec', 3));
        $max = $mode === 'scheduled'
            ? max($min, (int) config('rajahemat.pacing_scheduled_max_sec', 3))
            : max($min, (int) config('rajahemat.pacing_immediate_max_sec', 7));

        self::dispatch($account->id)->delay(random_int($min, $max));
    }
}
