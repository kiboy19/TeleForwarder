<?php

namespace App\Services;

use App\Exceptions\TdlibServiceException;
use App\Models\DispatchEvent;
use App\Models\DispatchTarget;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class DispatchReconciler
{
    private const TERMINAL_STATUSES = ['sent', 'cancelled', 'failed'];

    public function __construct(private readonly TdlibClient $tdlib) {}

    public function reconcile(DispatchTarget $target, int $historyLimit = 50, bool $throwOnFailure = false): DispatchTarget
    {
        $target->loadMissing('dispatch.account');
        $dispatch = $target->dispatch;
        $account = $dispatch?->account;

        if (in_array($target->status, self::TERMINAL_STATUSES, true)) {
            return $target;
        }

        if (! $dispatch || ! $account || $account->auth_status !== 'ready' || ! $account->telegram_user_id) {
            if ($throwOnFailure) {
                throw new TdlibServiceException(
                    'ACCOUNT_NOT_READY',
                    'Akun pengirim belum berstatus Siap, sehingga Telegram tidak dapat diperiksa ulang saat ini.',
                    422
                );
            }

            return $target;
        }

        $effectiveScheduledForUtc = $target->effectiveScheduledForUtc();
        $expectedAfterUtc = $dispatch->mode === 'scheduled' && $effectiveScheduledForUtc
            ? $effectiveScheduledForUtc->getTimestamp()
            : ($target->locked_at?->getTimestamp() ?? $dispatch->confirmed_at->getTimestamp());

        try {
            $res = $this->tdlib->reconcile($account->id, [
                'chat_id' => (int) $target->chat_id,
                'topic_id' => $target->topic_id !== null ? (int) $target->topic_id : null,
                'scheduled_message_id' => $target->scheduled_message_id !== null ? (int) $target->scheduled_message_id : null,
                'expected_after_utc' => $expectedAfterUtc,
                'source_caption_prefix' => mb_substr(trim((string) ($dispatch->source_caption_excerpt ?? '')), 0, 80),
                'sender_user_id' => (int) $account->telegram_user_id,
                'history_limit' => min(max($historyLimit, 1), 100),
            ]);
        } catch (TdlibServiceException $e) {
            Log::warning('reconcile request failed', [
                'dispatch_target_id' => $target->id,
                'error_code' => $e->errorCode,
            ]);

            if ($throwOnFailure) {
                throw $e;
            }

            // Stamp last_reconciled_at so repeatedly failing targets rotate to the back
            // instead of starving freshly-due targets behind them.
            $target->update(['last_reconciled_at' => now()->utc()]);

            return $target;
        }

        $evidence = (string) ($res['evidence'] ?? 'inconclusive');
        $sentMessageId = isset($res['sent_message_id']) && $res['sent_message_id'] !== null
            ? (int) $res['sent_message_id']
            : null;

        return DB::transaction(function () use ($target, $evidence, $sentMessageId, $historyLimit, $effectiveScheduledForUtc): DispatchTarget {
            $locked = DispatchTarget::query()->whereKey($target->id)->lockForUpdate()->firstOrFail();
            if (in_array($locked->status, self::TERMINAL_STATUSES, true)) {
                return $locked;
            }

            $now = now()->utc();
            $from = $locked->status;

            if ($evidence === 'still_scheduled') {
                $stuckMinutes = max(1, (int) config('rajahemat.scheduled_stuck_minutes', 15));
                if (
                    $effectiveScheduledForUtc !== null
                    && $now->gte($effectiveScheduledForUtc->addMinutes($stuckMinutes))
                ) {
                    $overdueMinutes = max($stuckMinutes, (int) floor($effectiveScheduledForUtc->diffInMinutes($now)));
                    $locked->update([
                        'status' => 'needs_check',
                        'error_code' => 'SCHEDULE_STUCK_IN_TELEGRAM',
                        'error_message' => "Pesan masih tertahan di jadwal Telegram lebih dari {$stuckMinutes} menit setelah waktu kirim. Periksa apakah akun terkena pembatasan (@SpamBot) atau dilarang mengirim di grup ini.",
                        'last_reconciled_at' => $now,
                    ]);
                    if ($from !== 'needs_check' || $locked->wasChanged('error_code')) {
                        DispatchEvent::create([
                            'dispatch_target_id' => $locked->id,
                            'event_type' => 'marked_needs_check',
                            'from_status' => $from,
                            'to_status' => 'needs_check',
                            'payload_sanitized' => [
                                'evidence' => 'still_scheduled_overdue',
                                'overdue_minutes' => $overdueMinutes,
                            ],
                            'created_at' => $now,
                        ]);
                    }

                    return $locked->refresh();
                }

                $locked->update([
                    'status' => 'scheduled',
                    'error_code' => null,
                    'error_message' => null,
                    'last_reconciled_at' => $now,
                ]);
                if ($from !== 'scheduled') {
                    DispatchEvent::create([
                        'dispatch_target_id' => $locked->id,
                        'event_type' => 'reconciled',
                        'from_status' => $from,
                        'to_status' => 'scheduled',
                        'payload_sanitized' => ['evidence' => 'still_scheduled'],
                        'created_at' => $now,
                    ]);
                }

                return $locked->refresh();
            }

            if ($evidence === 'confirmed_sent') {
                $locked->update([
                    'status' => 'sent',
                    'sent_message_id' => $sentMessageId,
                    'error_code' => null,
                    'error_message' => null,
                    'last_reconciled_at' => $now,
                    'completed_at' => $now,
                ]);
                DispatchEvent::create([
                    'dispatch_target_id' => $locked->id,
                    'event_type' => 'reconciled',
                    'from_status' => $from,
                    'to_status' => 'sent',
                    'external_ref' => $sentMessageId !== null ? (string) $sentMessageId : null,
                    'payload_sanitized' => ['evidence' => 'confirmed_sent'],
                    'created_at' => $now,
                ]);

                return $locked->refresh();
            }

            $locked->update([
                'status' => 'needs_check',
                'error_code' => 'EVIDENCE_INCONCLUSIVE',
                'error_message' => "Pesan tidak lagi di antrean jadwal, namun bukti terbit tidak ditemukan pada {$historyLimit} pesan terakhir grup. Periksa grup secara manual.",
                'last_reconciled_at' => $now,
            ]);
            DispatchEvent::create([
                'dispatch_target_id' => $locked->id,
                'event_type' => 'marked_needs_check',
                'from_status' => $from,
                'to_status' => 'needs_check',
                'payload_sanitized' => ['evidence' => 'inconclusive', 'history_limit' => $historyLimit],
                'created_at' => $now,
            ]);

            return $locked->refresh();
        });
    }
}
