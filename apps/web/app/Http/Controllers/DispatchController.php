<?php

namespace App\Http\Controllers;

use App\Exceptions\TdlibServiceException;
use App\Models\TelegramAccount;
use App\Services\DispatchCreator;
use App\Services\TargetDeduplicator;
use App\Services\TdlibClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

class DispatchController extends Controller
{
    public function __construct(
        private readonly TdlibClient $tdlib,
        private readonly TargetDeduplicator $deduplicator,
        private readonly DispatchCreator $creator,
    ) {}

    public function create(): View
    {
        $readyAccounts = TelegramAccount::active()
            ->where('auth_status', 'ready')
            ->where('is_queue_paused', false)
            ->with([
                'savedGroups' => fn ($q) => $q->where('is_active', true)->with('tags')->orderBy('chat_title'),
                'tags' => fn ($q) => $q->orderBy('name'),
            ])
            ->orderBy('label')
            ->get();

        return view('dispatches.create', [
            'accounts' => $readyAccounts,
            'idempotencyKey' => (string) Str::uuid(),
            'defaultWibSchedule' => now()->setTimezone(config('rajahemat.display_timezone', 'Asia/Jakarta'))->addMinutes(15)->format('Y-m-d\TH:i'),
        ]);
    }

    public function storeBotMessages(TelegramAccount $account): JsonResponse
    {
        if ($account->archived_at !== null || $account->auth_status !== 'ready') {
            return response()->json(['error' => 'Akun tidak dalam status Siap.'], 422);
        }

        if (! $account->store_bot_chat_id) {
            return response()->json(['error' => 'Bot toko belum di-resolve pada akun ini.'], 422);
        }

        try {
            $messages = $this->tdlib->listMessages($account->id, (int) $account->store_bot_chat_id, 30);

            return response()->json(['messages' => $messages]);
        } catch (TdlibServiceException $e) {
            return response()->json(['error' => $e->getMessage()], 502);
        }
    }

    public function previewTargets(Request $request, TelegramAccount $account): JsonResponse
    {
        $data = $request->validate([
            'saved_group_ids' => ['sometimes', 'array'],
            'saved_group_ids.*' => ['integer'],
            'tag_ids' => ['sometimes', 'array'],
            'tag_ids.*' => ['integer'],
        ]);

        $resolved = $this->deduplicator->resolve(
            $account,
            (array) ($data['saved_group_ids'] ?? []),
            (array) ($data['tag_ids'] ?? []),
        );

        return response()->json([
            'count' => $resolved->count(),
            'targets' => $resolved->map(fn ($g) => [
                'id' => $g->id,
                'chat_id' => $g->chat_id,
                'topic_id' => $g->topic_id,
                'chat_title' => $g->chat_title,
                'topic_title' => $g->topic_title,
                'posting_rules_note' => $g->posting_rules_note,
            ])->all(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'idempotency_key' => ['required', 'uuid'],
            'telegram_account_id' => ['required', 'uuid', 'exists:telegram_accounts,id'],
            'source_message_id' => ['required', 'integer'],
            'source_message_date_utc' => ['nullable', 'integer'],
            'source_caption' => ['nullable', 'string', 'max:4096'],
            'photo_file_id' => ['nullable', 'integer'],
            'saved_group_ids' => ['sometimes', 'array'],
            'saved_group_ids.*' => ['integer'],
            'tag_ids' => ['sometimes', 'array'],
            'tag_ids.*' => ['integer'],
            'mode' => ['required', 'in:immediate,scheduled'],
            'scheduled_for_wib' => ['nullable', 'string'],
            'scheduled_for_wibs' => ['nullable', 'array', 'max:'.DispatchCreator::MAX_BULK_SCHEDULES],
            'scheduled_for_wibs.*' => ['nullable', 'string'],
            'stagger_targets' => ['nullable', 'boolean'],
        ]);

        $account = TelegramAccount::query()->findOrFail($data['telegram_account_id']);
        $dispatches = $this->creator->createBatch($account, $data);

        if ($dispatches->count() === 1) {
            return redirect()->route('dispatches.show', $dispatches->first())
                ->with('status', 'Pengiriman dikonfirmasi dan masuk antrean pemrosesan.');
        }

        $totalTargets = $dispatches->sum(fn ($d) => $d->targets()->count());

        return redirect()->route('schedules.index')
            ->with('status', "Berhasil menjadwalkan {$dispatches->count()} waktu pengiriman sekaligus ({$totalTargets} target total) ke antrean pemrosesan.");
    }
}
