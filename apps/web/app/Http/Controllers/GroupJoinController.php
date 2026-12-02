<?php

namespace App\Http\Controllers;

use App\Models\GroupJoinBatch;
use App\Models\GroupJoinItem;
use App\Models\TelegramAccount;
use App\Services\GroupJoinCreator;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

class GroupJoinController extends Controller
{
    public function __construct(private readonly GroupJoinCreator $creator) {}

    public function index(): View
    {
        $accounts = TelegramAccount::active()
            ->orderBy('created_at')
            ->get();

        $selectableAccounts = $accounts
            ->filter(fn (TelegramAccount $a): bool => $a->auth_status === 'ready' && ! $a->is_queue_paused)
            ->values();

        $batches = GroupJoinBatch::query()
            ->with(['items.account'])
            ->orderByDesc('id')
            ->paginate(15);

        return view('group-joins.index', [
            'selectableAccounts' => $selectableAccounts,
            'allActiveAccountsCount' => $accounts->count(),
            'batches' => $batches,
            'idempotencyKey' => (string) Str::uuid(),
            'maxLinks' => max(1, (int) config('rajahemat.join_max_links_per_batch', 30)),
            'pacingMin' => max(1, (int) config('rajahemat.join_pacing_min_sec', 30)),
            'pacingMax' => max(1, (int) config('rajahemat.join_pacing_max_sec', 60)),
            'tz' => (string) config('rajahemat.display_timezone', 'Asia/Jakarta'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'idempotency_key' => ['required', 'uuid'],
            'account_ids' => ['required', 'array', 'min:1'],
            'account_ids.*' => ['uuid'],
            'links' => ['required', 'string'],
        ], [
            'account_ids.required' => 'Pilih minimal satu akun Telegram yang siap.',
            'links.required' => 'Masukkan minimal satu link grup Telegram.',
        ]);

        $result = $this->creator->create(
            accountIds: (array) $data['account_ids'],
            rawLinks: (string) $data['links'],
            idempotencyKey: (string) $data['idempotency_key'],
        );

        $batch = $result['batch'];
        if (! $result['created']) {
            return redirect()->route('group-joins.show', $batch)
                ->with('status', 'Batch join ini sudah dibuat sebelumnya.');
        }

        $dupNote = $result['duplicates_removed'] > 0
            ? " ({$result['duplicates_removed']} link duplikat otomatis dihapus)"
            : '';

        return redirect()->route('group-joins.show', $batch)
            ->with(
                'status',
                "Batch join #{$batch->id} dibuat: {$batch->total_links} link unik{$dupNote} untuk {$batch->total_accounts} akun. Proses berjalan otomatis dengan jeda anti-ban."
            );
    }

    public function show(GroupJoinBatch $batch): View
    {
        $batch->load([
            'items' => fn ($q) => $q->with('account')->orderBy('telegram_account_id')->orderBy('id'),
        ]);

        $counts = $batch->items->countBy('status');

        return view('group-joins.show', [
            'batch' => $batch,
            'counts' => $counts,
            'hasPending' => (int) $counts->get('pending', 0) > 0,
            'hasActive' => ((int) $counts->get('pending', 0) + (int) $counts->get('processing', 0)) > 0,
            'tz' => (string) config('rajahemat.display_timezone', 'Asia/Jakarta'),
        ]);
    }

    public function cancelPending(GroupJoinBatch $batch): RedirectResponse
    {
        $cancelledCount = DB::transaction(function () use ($batch): int {
            $now = CarbonImmutable::now('UTC');
            $pendingItems = GroupJoinItem::query()
                ->where('group_join_batch_id', $batch->id)
                ->where('status', 'pending')
                ->lockForUpdate()
                ->get();

            foreach ($pendingItems as $item) {
                $item->update([
                    'status' => 'cancelled',
                    'completed_at' => $now,
                ]);
            }

            return $pendingItems->count();
        });

        return back()->with('status', "{$cancelledCount} antrean join berstatus Menunggu berhasil dibatalkan.");
    }
}
