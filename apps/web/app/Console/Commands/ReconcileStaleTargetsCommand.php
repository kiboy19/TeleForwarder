<?php

namespace App\Console\Commands;

use App\Models\DispatchTarget;
use App\Services\DispatchReconciler;
use Illuminate\Console\Command;

class ReconcileStaleTargetsCommand extends Command
{
    protected $signature = 'rajahemat:reconcile-targets';

    protected $description = 'Rekonsiliasi target processing macet (>2 menit) dan target terjadwal yang sudah melewati jam kirim';

    public function handle(DispatchReconciler $reconciler): int
    {
        $now = now()->utc();

        $stuckProcessing = DispatchTarget::query()
            ->where('status', 'processing')
            ->whereNotNull('locked_at')
            ->where('locked_at', '<', $now->subMinutes(2))
            ->limit(50)
            ->get();

        $dueScheduled = DispatchTarget::query()
            ->select('dispatch_targets.*')
            ->join('dispatches', 'dispatches.id', '=', 'dispatch_targets.dispatch_id')
            ->where('dispatch_targets.status', 'scheduled')
            ->whereNotNull('dispatches.scheduled_for_utc')
            ->where('dispatches.scheduled_for_utc', '<=', $now->subSeconds(30))
            ->limit(50)
            ->get();

        $targets = $stuckProcessing->concat($dueScheduled)->unique('id');
        foreach ($targets as $target) {
            $reconciler->reconcile($target, 50);
        }

        $this->info("Rekonsiliasi selesai: {$targets->count()} target diperiksa.");

        return self::SUCCESS;
    }
}
