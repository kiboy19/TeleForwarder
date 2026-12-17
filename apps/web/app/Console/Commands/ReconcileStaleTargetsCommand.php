<?php

namespace App\Console\Commands;

use App\Jobs\ProcessAccountJoinQueueJob;
use App\Jobs\ProcessAccountQueueJob;
use App\Models\DispatchTarget;
use App\Models\GroupJoinItem;
use App\Models\TelegramAccount;
use App\Services\DispatchReconciler;
use App\Services\TelegramErrorPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

class ReconcileStaleTargetsCommand extends Command
{
    protected $signature = 'rajahemat:reconcile-targets';

    protected $description = 'Rekonsiliasi target processing macet (>2 menit), target terjadwal terlewat, dan antrean join macet';

    public function handle(DispatchReconciler $reconciler, TelegramErrorPolicy $policy): int
    {
        $now = CarbonImmutable::now('UTC');

        $stuckProcessing = DispatchTarget::query()
            ->select('dispatch_targets.*')
            ->join('dispatches', 'dispatches.id', '=', 'dispatch_targets.dispatch_id')
            ->join('telegram_accounts', 'telegram_accounts.id', '=', 'dispatches.telegram_account_id')
            ->where('telegram_accounts.auth_status', 'ready')
            ->whereNull('telegram_accounts.archived_at')
            ->whereNotNull('telegram_accounts.telegram_user_id')
            ->where('dispatch_targets.status', 'processing')
            ->whereNotNull('dispatch_targets.locked_at')
            ->where('dispatch_targets.locked_at', '<', $now->subMinutes(2))
            ->with('dispatch')
            ->limit(50)
            ->get();

        $dueScheduled = DispatchTarget::query()
            ->select('dispatch_targets.*')
            ->join('dispatches', 'dispatches.id', '=', 'dispatch_targets.dispatch_id')
            ->join('telegram_accounts', 'telegram_accounts.id', '=', 'dispatches.telegram_account_id')
            ->where('telegram_accounts.auth_status', 'ready')
            ->whereNull('telegram_accounts.archived_at')
            ->whereNotNull('telegram_accounts.telegram_user_id')
            ->where('dispatch_targets.status', 'scheduled')
            ->whereRaw('COALESCE(dispatch_targets.scheduled_for_utc, dispatches.scheduled_for_utc) IS NOT NULL')
            ->whereRaw(
                'COALESCE(dispatch_targets.scheduled_for_utc, dispatches.scheduled_for_utc) <= ?',
                [$now->subSeconds(30)]
            )
            ->orderByRaw('CASE WHEN dispatch_targets.last_reconciled_at IS NULL THEN 0 ELSE 1 END ASC')
            ->orderBy('dispatch_targets.last_reconciled_at')
            ->orderByRaw('COALESCE(dispatch_targets.scheduled_for_utc, dispatches.scheduled_for_utc) DESC')
            ->limit(100)
            ->get();

        $recoveredAccountIds = $stuckProcessing
            ->map(fn (DispatchTarget $t): ?string => $t->dispatch?->telegram_account_id)
            ->filter()
            ->unique()
            ->values();

        $targets = $stuckProcessing->concat($dueScheduled)->unique('id');
        $startedAt = microtime(true);
        $checkedCount = 0;
        foreach ($targets as $target) {
            if ($checkedCount > 0 && (microtime(true) - $startedAt) >= 45.0) {
                break;
            }
            $reconciler->reconcile($target, 50);
            $checkedCount++;
        }

        foreach ($recoveredAccountIds as $accountId) {
            $account = TelegramAccount::query()->find($accountId);
            if (! $account || $account->archived_at !== null || $account->auth_status !== 'ready' || $account->is_queue_paused) {
                continue;
            }
            $hasProcessing = $account->dispatchTargets()->where('dispatch_targets.status', 'processing')->exists();
            $hasPending = $account->dispatchTargets()->where('dispatch_targets.status', 'pending')->exists();
            if (! $hasProcessing && $hasPending) {
                ProcessAccountQueueJob::dispatch($account->id);
            }
        }

        $stuckJoins = GroupJoinItem::query()
            ->select('group_join_items.*')
            ->join('telegram_accounts', 'telegram_accounts.id', '=', 'group_join_items.telegram_account_id')
            ->where('telegram_accounts.auth_status', 'ready')
            ->whereNull('telegram_accounts.archived_at')
            ->where('group_join_items.status', 'processing')
            ->whereNotNull('group_join_items.locked_at')
            ->where('group_join_items.locked_at', '<', $now->subMinutes(2))
            ->limit(50)
            ->get();

        $recoveredJoinAccountIds = $stuckJoins->pluck('telegram_account_id')->unique()->values();
        foreach ($stuckJoins as $joinItem) {
            $joinItem->update([
                'status' => 'failed',
                'locked_at' => null,
                'error_code' => 'JOIN_INTERRUPTED',
                'error_message' => $policy->humanMessage('JOIN_INTERRUPTED'),
                'completed_at' => $now,
            ]);
        }

        foreach ($recoveredJoinAccountIds as $accountId) {
            $account = TelegramAccount::query()->find($accountId);
            if (! $account || $account->archived_at !== null || $account->auth_status !== 'ready' || $account->is_queue_paused) {
                continue;
            }
            $hasProcessing = $account->groupJoinItems()->where('status', 'processing')->exists();
            $hasPending = $account->groupJoinItems()->where('status', 'pending')->exists();
            if (! $hasProcessing && $hasPending) {
                ProcessAccountJoinQueueJob::dispatch($account->id);
            }
        }

        $this->info("Rekonsiliasi selesai: {$checkedCount}/{$targets->count()} target pengiriman & {$stuckJoins->count()} item join diperiksa.");

        return self::SUCCESS;
    }
}
