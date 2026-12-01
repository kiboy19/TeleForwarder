<?php

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessAccountQueueJob;
use App\Jobs\ReconcileDispatchTargetJob;
use App\Models\DispatchEvent;
use App\Models\DispatchTarget;
use App\Models\TelegramAccount;
use App\Services\TelegramErrorPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class TdlibWebhookController extends Controller
{
    private const ALLOWED_AUTH_STATUSES = [
        'disconnected',
        'awaiting_phone',
        'awaiting_code',
        'awaiting_password',
        'ready',
        'revoked',
        'error',
    ];

    private const TERMINAL_TARGET_STATUSES = ['sent', 'cancelled', 'failed'];

    public function __construct(private readonly TelegramErrorPolicy $policy) {}

    public function handle(Request $request): JsonResponse
    {
        $event = (string) $request->input('event', '');
        $accountId = (string) $request->input('account_id', '');
        $payload = (array) $request->input('payload', []);

        if ($accountId !== '' && ! Str::isUuid($accountId)) {
            return response()->json(['error' => 'Invalid account_id'], 400);
        }

        match ($event) {
            'auth_state_changed' => $accountId !== '' ? $this->handleAuthStateChanged($accountId, $payload) : null,
            'message_send_succeeded' => $accountId !== '' ? $this->handleMessageSendSucceeded($accountId, $payload) : null,
            'message_send_failed' => $accountId !== '' ? $this->handleMessageSendFailed($accountId, $payload) : null,
            'scheduled_message_published' => $accountId !== '' ? $this->handleScheduledMessagePublished($accountId, $payload) : null,
            'scheduled_message_deleted' => $accountId !== '' ? $this->handleScheduledMessageDeleted($accountId, $payload) : null,
            default => Log::info('tdlib webhook received', ['event' => $event, 'account_id' => $accountId]),
        };

        return response()->json(['ok' => true]);
    }

    /** @param array<string, mixed> $payload */
    private function handleAuthStateChanged(string $accountId, array $payload): void
    {
        $newStatus = (string) ($payload['auth_status'] ?? '');
        if (! in_array($newStatus, self::ALLOWED_AUTH_STATUSES, true)) {
            return;
        }

        DB::transaction(function () use ($accountId, $newStatus, $payload): void {
            $account = TelegramAccount::query()->whereKey($accountId)->lockForUpdate()->first();
            if (! $account) {
                return;
            }

            $prevStatus = $account->auth_status;
            $updates = ['auth_status' => $newStatus];

            if (array_key_exists('telegram_user_id', $payload) && $payload['telegram_user_id'] !== null) {
                $tgUserId = (int) $payload['telegram_user_id'];
                $conflict = TelegramAccount::active()
                    ->where('telegram_user_id', $tgUserId)
                    ->where('id', '!=', $account->id)
                    ->exists();
                if (! $conflict) {
                    $updates['telegram_user_id'] = $tgUserId;
                }
            }
            if (array_key_exists('username', $payload) && $payload['username'] !== null) {
                $updates['username'] = (string) $payload['username'];
            }
            if ($newStatus === 'ready') {
                $updates['last_connected_at'] = now()->utc();
                $updates['last_error_code'] = null;
                $updates['last_error_message'] = null;
            }

            $isInterruption = $newStatus === 'revoked'
                || ($prevStatus === 'ready' && in_array($newStatus, ['disconnected', 'error'], true));

            if ($isInterruption) {
                $hasPending = $account->dispatchTargets()
                    ->where('dispatch_targets.status', 'pending')
                    ->exists();
                if ($hasPending) {
                    $updates['is_queue_paused'] = true;
                    $updates['pause_reason'] = $newStatus === 'revoked'
                        ? 'session_revoked'
                        : 'unexpected_disconnect';
                }
            }

            $account->update($updates);
        });
    }

    /** @param array<string, mixed> $payload */
    private function handleMessageSendSucceeded(string $accountId, array $payload): void
    {
        $chatId = isset($payload['chat_id']) ? (int) $payload['chat_id'] : null;
        $oldId = isset($payload['old_message_id']) ? (int) $payload['old_message_id'] : null;
        $newId = isset($payload['new_message_id']) ? (int) $payload['new_message_id'] : null;
        $isScheduled = (bool) ($payload['is_scheduled'] ?? false);

        if ($chatId === null || $oldId === null || $newId === null) {
            return;
        }

        DB::transaction(function () use ($accountId, $chatId, $oldId, $newId, $isScheduled): void {
            $target = DispatchTarget::query()
                ->select('dispatch_targets.*')
                ->join('dispatches', 'dispatches.id', '=', 'dispatch_targets.dispatch_id')
                ->where('dispatches.telegram_account_id', $accountId)
                ->where('dispatch_targets.chat_id', $chatId)
                ->where('dispatch_targets.temp_telegram_message_id', $oldId)
                ->lockForUpdate()
                ->first();

            if (! $target || in_array($target->status, self::TERMINAL_TARGET_STATUSES, true)) {
                return;
            }

            $now = now()->utc();
            $from = $target->status;

            if ($isScheduled) {
                $target->update([
                    'status' => 'scheduled',
                    'scheduled_message_id' => $newId,
                    'error_code' => null,
                    'error_message' => null,
                ]);
                DispatchEvent::create([
                    'dispatch_target_id' => $target->id,
                    'event_type' => 'scheduled_confirmed',
                    'from_status' => $from,
                    'to_status' => 'scheduled',
                    'external_ref' => (string) $newId,
                    'created_at' => $now,
                ]);
            } else {
                $target->update([
                    'status' => 'sent',
                    'sent_message_id' => $newId,
                    'error_code' => null,
                    'error_message' => null,
                    'completed_at' => $now,
                ]);
                DispatchEvent::create([
                    'dispatch_target_id' => $target->id,
                    'event_type' => 'sent_confirmed',
                    'from_status' => $from,
                    'to_status' => 'sent',
                    'external_ref' => (string) $newId,
                    'created_at' => $now,
                ]);
            }
        });
    }

    /** @param array<string, mixed> $payload */
    private function handleMessageSendFailed(string $accountId, array $payload): void
    {
        $chatId = isset($payload['chat_id']) ? (int) $payload['chat_id'] : null;
        $oldId = isset($payload['old_message_id']) ? (int) $payload['old_message_id'] : null;
        $errorCode = (string) ($payload['error_code'] ?? 'TDLIB_ERROR');
        $retryAfter = isset($payload['retry_after_seconds']) ? (int) $payload['retry_after_seconds'] : null;

        if ($chatId === null || $oldId === null) {
            return;
        }

        $cooldownToSchedule = null;

        DB::transaction(function () use ($accountId, $chatId, $oldId, $errorCode, $retryAfter, &$cooldownToSchedule): void {
            $target = DispatchTarget::query()
                ->select('dispatch_targets.*')
                ->join('dispatches', 'dispatches.id', '=', 'dispatch_targets.dispatch_id')
                ->where('dispatches.telegram_account_id', $accountId)
                ->where('dispatch_targets.chat_id', $chatId)
                ->where('dispatch_targets.temp_telegram_message_id', $oldId)
                ->lockForUpdate()
                ->first();

            if (! $target || in_array($target->status, self::TERMINAL_TARGET_STATUSES, true)) {
                return;
            }

            $now = now()->utc();
            $from = $target->status;

            if ($errorCode === 'FLOOD_WAIT') {
                $wait = max(5, $retryAfter ?? 30);
                $cooldownUntil = $now->addSeconds($wait + 5);
                TelegramAccount::query()->whereKey($accountId)->update(['cooldown_until' => $cooldownUntil]);
                $target->update([
                    'status' => 'pending',
                    'locked_at' => null,
                    'next_retry_at' => $cooldownUntil,
                    'error_code' => 'FLOOD_WAIT',
                    'error_message' => $this->policy->humanMessage('FLOOD_WAIT', $cooldownUntil),
                ]);
                DispatchEvent::create([
                    'dispatch_target_id' => $target->id,
                    'event_type' => 'flood_wait_delayed',
                    'from_status' => $from,
                    'to_status' => 'pending',
                    'payload_sanitized' => ['retry_after_seconds' => $wait],
                    'created_at' => $now,
                ]);
                $cooldownToSchedule = $cooldownUntil;

                return;
            }

            $target->update([
                'status' => 'failed',
                'error_code' => $errorCode,
                'error_message' => $this->policy->humanMessage($errorCode),
                'completed_at' => $now,
            ]);
            DispatchEvent::create([
                'dispatch_target_id' => $target->id,
                'event_type' => 'failed',
                'from_status' => $from,
                'to_status' => 'failed',
                'payload_sanitized' => ['error_code' => $errorCode],
                'created_at' => $now,
            ]);

            if ($this->policy->isAccountPauseError($errorCode)) {
                $updates = [
                    'is_queue_paused' => true,
                    'pause_reason' => $this->policy->isSessionRevoked($errorCode) ? 'session_revoked' : 'peer_flood',
                ];
                if ($this->policy->isSessionRevoked($errorCode)) {
                    $updates['auth_status'] = 'revoked';
                }
                TelegramAccount::query()->whereKey($accountId)->update($updates);
            }
        });

        if ($cooldownToSchedule !== null) {
            ProcessAccountQueueJob::dispatch($accountId)->delay($cooldownToSchedule);
        }
    }

    /** @param array<string, mixed> $payload */
    private function handleScheduledMessagePublished(string $accountId, array $payload): void
    {
        $chatId = isset($payload['chat_id']) ? (int) $payload['chat_id'] : null;
        $messageId = isset($payload['message_id']) ? (int) $payload['message_id'] : null;
        $topicId = isset($payload['topic_id']) && $payload['topic_id'] !== null ? (int) $payload['topic_id'] : null;
        $dateUtc = isset($payload['date_utc']) ? (int) $payload['date_utc'] : time();

        if ($chatId === null || $messageId === null) {
            return;
        }

        $windowStart = now()->utc()->setTimestamp($dateUtc)->subMinutes(5);
        $windowEnd = now()->utc()->setTimestamp($dateUtc)->addMinutes(2);

        DB::transaction(function () use ($accountId, $chatId, $topicId, $messageId, $windowStart, $windowEnd): void {
            $target = DispatchTarget::query()
                ->select('dispatch_targets.*')
                ->join('dispatches', 'dispatches.id', '=', 'dispatch_targets.dispatch_id')
                ->where('dispatches.telegram_account_id', $accountId)
                ->where('dispatch_targets.chat_id', $chatId)
                ->whereRaw('COALESCE(dispatch_targets.topic_id, 0) = ?', [$topicId ?? 0])
                ->where('dispatch_targets.status', 'scheduled')
                ->whereBetween('dispatches.scheduled_for_utc', [$windowStart, $windowEnd])
                ->orderBy('dispatches.scheduled_for_utc')
                ->lockForUpdate()
                ->first();

            if (! $target) {
                return;
            }

            $now = now()->utc();
            $target->update([
                'status' => 'sent',
                'sent_message_id' => $messageId,
                'error_code' => null,
                'error_message' => null,
                'completed_at' => $now,
            ]);
            DispatchEvent::create([
                'dispatch_target_id' => $target->id,
                'event_type' => 'sent_confirmed',
                'from_status' => 'scheduled',
                'to_status' => 'sent',
                'external_ref' => (string) $messageId,
                'created_at' => $now,
            ]);
        });
    }

    /** @param array<string, mixed> $payload */
    private function handleScheduledMessageDeleted(string $accountId, array $payload): void
    {
        $chatId = isset($payload['chat_id']) ? (int) $payload['chat_id'] : null;
        $messageIds = array_map('intval', (array) ($payload['message_ids'] ?? []));

        if ($chatId === null || $messageIds === []) {
            return;
        }

        $targets = DispatchTarget::query()
            ->select('dispatch_targets.*')
            ->join('dispatches', 'dispatches.id', '=', 'dispatch_targets.dispatch_id')
            ->where('dispatches.telegram_account_id', $accountId)
            ->where('dispatch_targets.chat_id', $chatId)
            ->whereIn('dispatch_targets.scheduled_message_id', $messageIds)
            ->where('dispatch_targets.status', 'scheduled')
            ->get();

        foreach ($targets as $target) {
            ReconcileDispatchTargetJob::dispatch($target->id, 50)->delay(5);
        }
    }
}
