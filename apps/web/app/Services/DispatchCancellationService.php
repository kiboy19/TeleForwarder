<?php

namespace App\Services;

use App\Exceptions\TdlibServiceException;
use App\Jobs\ReconcileDispatchTargetJob;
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

    public function cancelTarget(DispatchTarget $target, bool $deferReconcile = false): DispatchTarget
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
            if ($deferReconcile) {
                // In bulk cancel, offload slow getChatHistory scans to worker so web requests never 500 timeout.
                ReconcileDispatchTargetJob::dispatch($target->id, 50);

                return $target->refresh();
            }

            // Race condition: scheduled message already left Telegram queue -> reconcile for proof!
            return $this->reconciler->reconcile($target, 50);
        }

        $errorCode = (string) ($res['error_code'] ?? 'CANCEL_FAILED');
        $errorDetail = isset($res['error_detail']) && is_string($res['error_detail']) && trim($res['error_detail']) !== ''
            ? trim($res['error_detail'])
            : null;
        $detailSuffix = $errorDetail !== null && strcasecmp($errorDetail, $errorCode) !== 0
            ? " — {$errorDetail}"
            : '';

        throw new TdlibServiceException(
            $errorCode,
            "Telegram menolak pembatalan target {$target->target_name_snapshot} ({$errorCode}{$detailSuffix}). Jadwal masih aktif di Telegram.",
            502
        );
    }

    /**
     * @return array{cancelled: int, already_sent: int, needs_check: int, reconciling: int, remaining: int, errors: int}
     */
    public function cancelRemaining(Dispatch $dispatch, float $timeBudgetSeconds = 20.0): array
    {
        if (function_exists('set_time_limit')) {
            @set_time_limit(90);
        }

        $summary = [
            'cancelled' => 0,
            'already_sent' => 0,
            'needs_check' => 0,
            'reconciling' => 0,
            'remaining' => 0,
            'errors' => 0,
        ];

        $targets = $dispatch->targets()
            ->where(function ($q): void {
                $q->whereIn('status', ['pending', 'scheduled'])
                    ->orWhere(function ($sq): void {
                        $sq->where('status', 'needs_check')
                            ->where('error_code', 'SCHEDULE_STUCK_IN_TELEGRAM')
                            ->whereNotNull('scheduled_message_id');
                    });
            })
            ->orderBy('id')
            ->get();

        $startedAt = microtime(true);
        $processed = 0;
        $total = $targets->count();

        foreach ($targets as $target) {
            if ($processed > 0 && $timeBudgetSeconds > 0 && (microtime(true) - $startedAt) >= $timeBudgetSeconds) {
                $summary['remaining'] = $total - $processed;
                break;
            }

            $processed++;
            $wasNeedsCheck = $target->status === 'needs_check';

            try {
                $updated = $this->cancelTarget($target, deferReconcile: true);
                if ($updated->status === 'cancelled') {
                    $summary['cancelled']++;
                } elseif ($updated->status === 'sent') {
                    $summary['already_sent']++;
                } elseif ($updated->status === 'needs_check' && ! $wasNeedsCheck) {
                    $summary['needs_check']++;
                } else {
                    $summary['reconciling']++;
                }
            } catch (TdlibServiceException) {
                $summary['errors']++;
            }
        }

        return $summary;
    }
}
