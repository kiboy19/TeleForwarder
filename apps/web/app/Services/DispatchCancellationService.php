<?php

namespace App\Services;

use App\Exceptions\TdlibServiceException;
use App\Models\Dispatch;
use App\Models\DispatchEvent;
use App\Models\DispatchTarget;
use Illuminate\Support\Facades\DB;

class DispatchCancellationService
{
    public function __construct(
        private readonly TdlibClient $tdlib,
        private readonly DispatchReconciler $reconciler,
    ) {}

    public function cancelTarget(DispatchTarget $target): DispatchTarget
    {
        $target->loadMissing('dispatch.account');

        if ($target->status === 'pending') {
            return DB::transaction(function () use ($target): DispatchTarget {
                $locked = DispatchTarget::query()->whereKey($target->id)->lockForUpdate()->firstOrFail();
                if ($locked->status !== 'pending') {
                    return $locked;
                }

                $now = now()->utc();
                $locked->update([
                    'status' => 'cancelled',
                    'completed_at' => $now,
                ]);
                DispatchEvent::create([
                    'dispatch_target_id' => $locked->id,
                    'event_type' => 'cancelled_confirmed',
                    'from_status' => 'pending',
                    'to_status' => 'cancelled',
                    'payload_sanitized' => ['reason' => 'cancelled_before_processing'],
                    'created_at' => $now,
                ]);

                return $locked->refresh();
            });
        }

        if (! $target->isCancellableScheduled()) {
            return $target;
        }

        $account = $target->dispatch?->account;
        if (! $account || $account->auth_status !== 'ready') {
            throw new TdlibServiceException(
                'ACCOUNT_NOT_READY',
                'Akun tidak sedang terhubung (Siap), tidak dapat mengirim pembatalan ke Telegram.',
                422
            );
        }

        $fromStatus = $target->status;
        DispatchEvent::create([
            'dispatch_target_id' => $target->id,
            'event_type' => 'cancel_requested',
            'from_status' => $fromStatus,
            'to_status' => $fromStatus,
            'external_ref' => (string) $target->scheduled_message_id,
            'created_at' => now()->utc(),
        ]);

        $res = $this->tdlib->cancelScheduled(
            $account->id,
            (int) $target->chat_id,
            (int) $target->scheduled_message_id
        );

        if ($res['cancelled'] ?? false) {
            return DB::transaction(function () use ($target): DispatchTarget {
                $locked = DispatchTarget::query()->whereKey($target->id)->lockForUpdate()->firstOrFail();
                if (in_array($locked->status, ['sent', 'cancelled', 'failed'], true)) {
                    return $locked;
                }

                $now = now()->utc();
                $prev = $locked->status;
                $locked->update([
                    'status' => 'cancelled',
                    'error_code' => null,
                    'error_message' => null,
                    'completed_at' => $now,
                ]);
                DispatchEvent::create([
                    'dispatch_target_id' => $locked->id,
                    'event_type' => 'cancelled_confirmed',
                    'from_status' => $prev,
                    'to_status' => 'cancelled',
                    'external_ref' => (string) $locked->scheduled_message_id,
                    'created_at' => $now,
                ]);

                return $locked->refresh();
            });
        }

        if ($res['already_missing'] ?? false) {
            // Race condition: scheduled message already left Telegram queue -> reconcile for proof!
            return $this->reconciler->reconcile($target, 50);
        }

        $errorCode = (string) ($res['error_code'] ?? 'CANCEL_FAILED');

        throw new TdlibServiceException(
            $errorCode,
            "Telegram menolak pembatalan target {$target->target_name_snapshot} ({$errorCode}). Jadwal masih aktif di Telegram.",
            502
        );
    }

    /**
     * @return array{cancelled: int, already_sent: int, needs_check: int, errors: int}
     */
    public function cancelRemaining(Dispatch $dispatch): array
    {
        $summary = ['cancelled' => 0, 'already_sent' => 0, 'needs_check' => 0, 'errors' => 0];

        $targets = $dispatch->targets()
            ->where(function ($q): void {
                $q->whereIn('status', ['pending', 'scheduled'])
                    ->orWhere(function ($sq): void {
                        $sq->where('status', 'needs_check')
                            ->where('error_code', 'SCHEDULE_STUCK_IN_TELEGRAM')
                            ->whereNotNull('scheduled_message_id');
                    });
            })
            ->get();

        foreach ($targets as $target) {
            try {
                $updated = $this->cancelTarget($target);
                if ($updated->status === 'cancelled') {
                    $summary['cancelled']++;
                } elseif ($updated->status === 'sent') {
                    $summary['already_sent']++;
                } elseif ($updated->status === 'needs_check') {
                    $summary['needs_check']++;
                }
            } catch (TdlibServiceException) {
                $summary['errors']++;
            }
        }

        return $summary;
    }
}
