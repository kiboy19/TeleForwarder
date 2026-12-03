<?php

namespace App\Http\Controllers;

use App\Exceptions\TdlibServiceException;
use App\Jobs\ProcessAccountQueueJob;
use App\Models\Dispatch;
use App\Models\DispatchEvent;
use App\Models\DispatchTarget;
use App\Models\TelegramAccount;
use App\Services\DispatchReconciler;
use App\Services\TdlibClient;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\View\View;

class DispatchHistoryController extends Controller
{
    public function __construct(
        private readonly DispatchReconciler $reconciler,
        private readonly TdlibClient $tdlib,
    ) {}

    public function index(Request $request): View
    {
        $tz = (string) config('rajahemat.display_timezone', 'Asia/Jakarta');
        $accountId = trim((string) $request->query('account_id', ''));
        $status = trim((string) $request->query('status', ''));
        $dateFrom = trim((string) $request->query('date_from', ''));
        $dateTo = trim((string) $request->query('date_to', ''));

        $query = Dispatch::query()
            ->with(['account', 'targets'])
            ->orderByDesc('confirmed_at');

        if ($accountId !== '' && Str::isUuid($accountId)) {
            $query->where('telegram_account_id', $accountId);
        }

        if ($status !== '' && in_array($status, ['pending', 'processing', 'scheduled', 'sent', 'failed', 'needs_check', 'cancelled'], true)) {
            $query->whereHas('targets', fn ($q) => $q->where('status', $status));
        }

        if ($dateFrom !== '') {
            try {
                $fromUtc = CarbonImmutable::createFromFormat('Y-m-d', $dateFrom, $tz)->startOfDay()->setTimezone('UTC');
                $query->where('confirmed_at', '>=', $fromUtc);
            } catch (\Throwable) {
            }
        }

        if ($dateTo !== '') {
            try {
                $nextDayUtc = CarbonImmutable::createFromFormat('Y-m-d', $dateTo, $tz)->startOfDay()->addDay()->setTimezone('UTC');
                $query->where('confirmed_at', '<', $nextDayUtc);
            } catch (\Throwable) {
            }
        }

        return view('dispatches.index', [
            'dispatches' => $query->paginate(20)->withQueryString(),
            'accounts' => TelegramAccount::query()->orderBy('label')->get(),
            'filters' => compact('accountId', 'status', 'dateFrom', 'dateTo'),
            'tz' => $tz,
        ]);
    }

    public function show(Dispatch $dispatch): View
    {
        $dispatch->load([
            'account',
            'parentDispatch',
            'targets' => fn ($q) => $q->with([
                'savedGroup',
                'events' => fn ($eq) => $eq->orderBy('created_at'),
            ])->orderBy('id'),
        ]);

        $hasPreview = $dispatch->source_preview_path !== null
            && (! $dispatch->source_preview_expires_at || $dispatch->source_preview_expires_at->isFuture())
            && Storage::disk('local')->exists($dispatch->source_preview_path);

        return view('dispatches.show', [
            'dispatch' => $dispatch,
            'hasPreview' => $hasPreview,
            'hasCancellable' => $dispatch->targets->contains(fn ($t) => $t->status === 'pending' || $t->isCancellableScheduled()),
            'hasFailed' => $dispatch->targets->contains(fn ($t) => $t->status === 'failed'),
            'retryIdempotencyKey' => (string) Str::uuid(),
            'tz' => (string) config('rajahemat.display_timezone', 'Asia/Jakarta'),
        ]);
    }

    public function recheck(DispatchTarget $target): RedirectResponse
    {
        try {
            $updated = $this->reconciler->reconcile($target, historyLimit: 100, throwOnFailure: true);
        } catch (TdlibServiceException $e) {
            return back()->withErrors(['recheck' => $e->getMessage()]);
        }

        $msg = match (true) {
            $updated->status === 'sent' => "Terverifikasi! Pesan untuk {$updated->target_name_snapshot} ditemukan sudah terkirim.",
            $updated->status === 'scheduled' => "Target {$updated->target_name_snapshot} masih berada di antrean terjadwal Telegram.",
            $updated->status === 'needs_check' && $updated->error_code === 'SCHEDULE_STUCK_IN_TELEGRAM' => "Pesan untuk {$updated->target_name_snapshot} masih tertahan di jadwal Telegram lewat waktunya. Periksa status limit/@SpamBot akun ini atau klik Batalkan.",
            default => "Belum ditemukan bukti kuat pada 100 pesan terakhir untuk {$updated->target_name_snapshot}. Silakan cek grup langsung lalu lakukan Resolusi Manual.",
        };

        return back()->with('status', $msg);
    }

    public function resolve(Request $request, DispatchTarget $target): RedirectResponse
    {
        $data = $request->validate([
            'resolution' => ['required', 'in:sent,cancelled,failed'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        if ($target->status !== 'needs_check') {
            return back()->withErrors(['resolve' => 'Resolusi manual hanya berlaku untuk target berstatus Perlu Dicek.']);
        }

        $resolution = (string) $data['resolution'];
        $note = trim((string) ($data['note'] ?? ''));

        DB::transaction(function () use ($target, $resolution, $note): void {
            $locked = DispatchTarget::query()->whereKey($target->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'needs_check') {
                return;
            }

            $now = now()->utc();
            $locked->update([
                'status' => $resolution,
                'error_code' => $resolution === 'failed' ? 'OWNER_CONFIRMED_FAILED' : null,
                'error_message' => $note !== '' ? $note : ($resolution === 'failed' ? 'Dikonfirmasi gagal oleh pemilik setelah pengecekan manual.' : null),
                'completed_at' => $now,
            ]);

            DispatchEvent::create([
                'dispatch_target_id' => $locked->id,
                'event_type' => 'owner_resolved',
                'from_status' => 'needs_check',
                'to_status' => $resolution,
                'payload_sanitized' => ['note' => $note !== '' ? $note : null],
                'created_at' => $now,
            ]);
        });

        return back()->with('status', "Status target {$target->target_name_snapshot} diperbarui secara manual.");
    }

    public function retryFailed(Request $request, Dispatch $dispatch): RedirectResponse
    {
        $validated = $request->validate([
            'idempotency_key' => ['nullable', 'uuid'],
        ]);
        $idempotencyKey = (string) ($validated['idempotency_key'] ?? Str::uuid());

        $existing = Dispatch::query()
            ->where('idempotency_key', $idempotencyKey)
            ->where('parent_dispatch_id', $dispatch->id)
            ->first();
        if ($existing) {
            return redirect()->route('dispatches.show', $existing)
                ->with('status', 'Percobaan ulang ini sudah dibuat sebelumnya.');
        }

        $dispatch->load(['account', 'targets']);
        $account = $dispatch->account;

        $failedTargets = $dispatch->targets->where('status', 'failed')->values();
        if ($failedTargets->isEmpty()) {
            return back()->withErrors(['retry' => 'Tidak ada target berstatus Gagal yang dapat dicoba ulang (UR-09).']);
        }

        if (! $account || $account->archived_at !== null || $account->auth_status !== 'ready' || $account->is_queue_paused) {
            return back()->withErrors(['retry' => 'Akun pengirim belum berstatus Siap atau antreannya sedang dijeda.']);
        }

        try {
            $verified = $this->tdlib->verifyMessage($account->id, (int) $dispatch->source_chat_id, (int) $dispatch->source_message_id);
        } catch (TdlibServiceException $e) {
            return back()->withErrors(['retry' => $e->getMessage()]);
        }

        if (! ($verified['exists'] ?? false) || ! ($verified['has_photo'] ?? false) || ! ($verified['can_be_forwarded'] ?? false)) {
            return back()->withErrors(['retry' => 'Pesan promo sumber tidak lagi tersedia, bukan pesan foto, atau diproteksi dari penerusan.']);
        }

        try {
            $retryDispatch = DB::transaction(function () use ($dispatch, $account, $failedTargets, $idempotencyKey): Dispatch {
                $now = CarbonImmutable::now('UTC');
                $child = Dispatch::create([
                    'idempotency_key' => $idempotencyKey,
                    'telegram_account_id' => $account->id,
                    'parent_dispatch_id' => $dispatch->id,
                    'source_chat_id' => $dispatch->source_chat_id,
                    'source_message_id' => $dispatch->source_message_id,
                    'source_message_date' => $dispatch->source_message_date,
                    'source_caption_excerpt' => $dispatch->source_caption_excerpt,
                    'source_preview_path' => $dispatch->source_preview_path,
                    'source_preview_expires_at' => $dispatch->source_preview_expires_at,
                    'mode' => 'immediate',
                    'scheduled_for_utc' => null,
                    'confirmed_at' => $now,
                ]);

                foreach ($failedTargets as $oldTarget) {
                    $newTarget = DispatchTarget::create([
                        'dispatch_id' => $child->id,
                        'saved_group_id' => $oldTarget->saved_group_id,
                        'chat_id' => $oldTarget->chat_id,
                        'topic_id' => $oldTarget->topic_id,
                        'target_name_snapshot' => $oldTarget->target_name_snapshot,
                        'topic_name_snapshot' => $oldTarget->topic_name_snapshot,
                        'status' => 'pending',
                    ]);
                    DispatchEvent::create([
                        'dispatch_target_id' => $newTarget->id,
                        'event_type' => 'created',
                        'from_status' => null,
                        'to_status' => 'pending',
                        'payload_sanitized' => ['retry_of_target_id' => $oldTarget->id],
                        'created_at' => $now,
                    ]);
                }

                return $child;
            });
        } catch (UniqueConstraintViolationException) {
            $concurrent = Dispatch::query()
                ->where('idempotency_key', $idempotencyKey)
                ->where('parent_dispatch_id', $dispatch->id)
                ->first();
            if ($concurrent) {
                return redirect()->route('dispatches.show', $concurrent)
                    ->with('status', 'Percobaan ulang ini sudah dibuat sebelumnya.');
            }

            return back()->withErrors(['retry' => 'Permintaan percobaan ulang konflik dengan permintaan lain.']);
        }

        ProcessAccountQueueJob::dispatch($account->id);

        return redirect()->route('dispatches.show', $retryDispatch)
            ->with('status', "Percobaan ulang dibuat untuk {$failedTargets->count()} target Gagal.");
    }
}
