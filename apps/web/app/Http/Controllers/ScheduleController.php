<?php

namespace App\Http\Controllers;

use App\Exceptions\TdlibServiceException;
use App\Models\Dispatch;
use App\Models\DispatchTarget;
use App\Services\DispatchCancellationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class ScheduleController extends Controller
{
    public function __construct(private readonly DispatchCancellationService $cancellation) {}

    public function index(): View
    {
        $dispatches = Dispatch::query()
            ->where('mode', 'scheduled')
            ->whereHas('targets', fn ($q) => $q->whereIn('status', ['pending', 'scheduled']))
            ->with([
                'account',
                'targets' => fn ($q) => $q->with('savedGroup')->orderBy('id'),
            ])
            ->orderBy('scheduled_for_utc')
            ->get();

        return view('schedules.index', [
            'dispatches' => $dispatches,
            'tz' => (string) config('rajahemat.display_timezone', 'Asia/Jakarta'),
        ]);
    }

    public function cancelTarget(DispatchTarget $target): RedirectResponse
    {
        try {
            $updated = $this->cancellation->cancelTarget($target);
            $msg = match ($updated->status) {
                'cancelled' => "Target {$updated->target_name_snapshot} berhasil dibatalkan.",
                'sent' => "Target {$updated->target_name_snapshot} sudah terlanjur terkirim di Telegram.",
                'needs_check' => "Status pembatalan {$updated->target_name_snapshot} belum dapat dipastikan (Perlu Dicek).",
                default => "Status target {$updated->target_name_snapshot}: {$updated->status}.",
            };

            return back()->with('status', $msg);
        } catch (TdlibServiceException $e) {
            return back()->withErrors(['cancel' => $e->getMessage()]);
        }
    }

    public function cancelRemaining(Dispatch $dispatch): RedirectResponse
    {
        $summary = $this->cancellation->cancelRemaining($dispatch);

        $parts = [
            "{$summary['cancelled']} dibatalkan",
            "{$summary['already_sent']} sudah terkirim",
            "{$summary['needs_check']} perlu dicek",
        ];
        if (($summary['reconciling'] ?? 0) > 0) {
            $parts[] = "{$summary['reconciling']} masuk antrean pemeriksaan ulang";
        }
        if (($summary['remaining'] ?? 0) > 0) {
            $parts[] = "{$summary['remaining']} tersisa (klik Batalkan lagi untuk melanjutkan)";
        }

        $detail = implode(', ', $parts);

        if ($summary['errors'] > 0) {
            return back()->withErrors([
                'cancel' => "Sebagian pembatalan gagal diproses ({$summary['errors']} target masih aktif di Telegram). Hasil lain: {$detail}.",
            ]);
        }

        return back()->with('status', "Hasil pembatalan: {$detail}.");
    }
}
