<?php

namespace App\Jobs;

use App\Models\DispatchTarget;
use App\Services\DispatchReconciler;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ReconcileDispatchTargetJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;
    public int $timeout = 60;

    public function __construct(
        public readonly int $dispatchTargetId,
        public readonly int $historyLimit = 50,
    ) {}

    public function handle(DispatchReconciler $reconciler): void
    {
        $target = DispatchTarget::query()->find($this->dispatchTargetId);
        if (! $target) {
            return;
        }

        $reconciler->reconcile($target, $this->historyLimit);
    }
}
