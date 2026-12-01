<?php

namespace App\Console\Commands;

use App\Jobs\ProcessAccountQueueJob;
use App\Models\DispatchTarget;
use App\Models\TelegramAccount;
use App\Services\DispatchReconciler;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

class ReconcileStaleTargetsCommand extends Command
{
    protected $signature = 'rajahemat:reconcile-targets';

    protected $description = 'Rekonsiliasi target processing macet (>2 menit) dan target terjadwal yang sudah melewati jam kirim';

    public function handle(DispatchReconciler $reconciler): int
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
            ->whereNotNull('dispatches.scheduled_for_utc')
            ->where('dispatches.scheduled_for_utc', '<=', $now->subSeconds(30))
            ->limit(50)
            ->get();

        $recoveredAccountIds = $stuckProcessing
            ->map(fn (DispatchTarget $t): ?string => $t->dispatch?->telegram_account_id)
            ->filter()
            ->unique()
            ->values();

        $targets = $stuckProcessing->concat($dueScheduled)->unique('id');
        foreach ($targets as $target) {
            $reconciler->reconcile($target, 50);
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

        $this->info("Rekonsiliasi selesai: {$targets->count()} target diperiksa.");

        return self::SUCCESS;
    }
}
