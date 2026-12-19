<?php

namespace App\Http\Controllers;

use App\Exceptions\TdlibServiceException;
use App\Models\DispatchTarget;
use App\Models\GroupJoinItem;
use App\Models\SavedGroup;
use App\Models\Tag;
use App\Models\TelegramAccount;
use App\Services\TdlibClient;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class SavedGroupController extends Controller
{
    public function __construct(private readonly TdlibClient $tdlib) {}

    public function landing(): RedirectResponse
    {
        $first = TelegramAccount::active()->orderBy('created_at')->first();
        if (! $first) {
            return redirect()->route('accounts.index')
                ->with('status', 'Hubungkan akun Telegram terlebih dahulu sebelum mengelola grup.');
        }

        return redirect()->route('groups.index', $first);
    }

    public function index(Request $request, TelegramAccount $account): View
    {
        $search = trim((string) $request->query('q', ''));
        $tagId = $request->query('tag');
        $media = (string) $request->query('media', '');
        if (! in_array($media, ['supported', 'restricted', 'unknown'], true)) {
            $media = '';
        }

        $allAccountGroups = $account->savedGroups()->get(['id', 'can_send_photos']);
        $totalAccountGroups = $allAccountGroups->count();
        $mediaSupportedCount = $allAccountGroups->filter(static fn (SavedGroup $g): bool => $g->can_send_photos === true)->count();
        $mediaRestrictedCount = $allAccountGroups->filter(static fn (SavedGroup $g): bool => $g->can_send_photos === false)->count();
        $mediaUnknownCount = $allAccountGroups->filter(static fn (SavedGroup $g): bool => $g->can_send_photos === null)->count();

        $groupsQuery = $account->savedGroups()
            ->with('tags')
            ->orderByDesc('is_active')
            ->orderBy('chat_title')
            ->orderBy('topic_title');

        if ($search !== '') {
            $like = '%'.strtolower($search).'%';
            $groupsQuery->where(function ($q) use ($like): void {
                $q->whereRaw('LOWER(chat_title) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(topic_title, \'\')) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(posting_rules_note, \'\')) LIKE ?', [$like]);
            });
        }

        if ($tagId !== null && $tagId !== '' && ctype_digit((string) $tagId)) {
            $groupsQuery->whereHas('tags', fn ($q) => $q
                ->where('tags.telegram_account_id', $account->id)
                ->where('tags.id', (int) $tagId));
        }

        if ($media === 'supported') {
            $groupsQuery->where('can_send_photos', true);
        } elseif ($media === 'restricted') {
            $groupsQuery->where('can_send_photos', false);
        } elseif ($media === 'unknown') {
            $groupsQuery->whereNull('can_send_photos');
        }

        $groups = $groupsQuery->get();
        $copyableLinks = $groups
            ->pluck('chat_link')
            ->filter(static fn ($link): bool => is_string($link) && trim($link) !== '')
            ->unique()
            ->values()
            ->all();
        $missingLinkCount = $groups
            ->filter(static fn (SavedGroup $g): bool => ! is_string($g->chat_link) || trim($g->chat_link) === '')
            ->count();

        return view('groups.index', [
            'account' => $account,
            'accounts' => TelegramAccount::active()->orderBy('created_at')->get(),
            'groups' => $groups,
            'copyableLinks' => $copyableLinks,
            'missingLinkCount' => $missingLinkCount,
            'tags' => $account->tags()->orderBy('name')->get(),
            'search' => $search,
            'selectedTagId' => $tagId,
            'selectedMedia' => $media,
            'totalAccountGroups' => $totalAccountGroups,
            'mediaSupportedCount' => $mediaSupportedCount,
            'mediaRestrictedCount' => $mediaRestrictedCount,
            'mediaUnknownCount' => $mediaUnknownCount,
        ]);
    }

    public function telegramChats(Request $request, TelegramAccount $account): JsonResponse
    {
        if ($account->auth_status !== 'ready') {
            return response()->json(['error' => 'Akun belum terhubung (status bukan Siap).'], 422);
        }

        try {
            $chats = $this->tdlib->listChats(
                $account->id,
                trim((string) $request->query('query', '')),
                min(max((int) $request->query('limit', 100), 1), 200)
            );

            $savedNonForumChatIds = $account->savedGroups()
                ->whereNull('topic_id')
                ->pluck('chat_id')
                ->map(static fn ($id): int => (int) $id)
                ->all();
            $savedLookup = array_flip($savedNonForumChatIds);

            $filtered = array_values(array_filter(
                $chats,
                static function (array $chat) use ($savedLookup): bool {
                    if ((bool) ($chat['is_forum'] ?? false)) {
                        return true;
                    }

                    return ! isset($savedLookup[(int) ($chat['chat_id'] ?? 0)]);
                }
            ));

            return response()->json(['chats' => $filtered]);
        } catch (TdlibServiceException $e) {
            return response()->json(['error' => $e->getMessage()], 502);
        }
    }

    public function telegramTopics(Request $request, TelegramAccount $account, int $chatId): JsonResponse
    {
        if ($account->auth_status !== 'ready') {
            return response()->json(['error' => 'Akun belum terhubung (status bukan Siap).'], 422);
        }

        try {
            $topics = $this->tdlib->listTopics(
                $account->id,
                $chatId,
                trim((string) $request->query('query', ''))
            );

            $savedTopicIds = $account->savedGroups()
                ->where('chat_id', $chatId)
                ->whereNotNull('topic_id')
                ->pluck('topic_id')
                ->map(static fn ($id): int => (int) $id)
                ->all();
            $savedTopicLookup = array_flip($savedTopicIds);

            $filtered = array_values(array_filter(
                $topics,
                static fn (array $topic): bool => ! isset($savedTopicLookup[(int) ($topic['topic_id'] ?? 0)])
            ));

            return response()->json(['topics' => $filtered]);
        } catch (TdlibServiceException $e) {
            return response()->json(['error' => $e->getMessage()], 502);
        }
    }

    public function store(Request $request, TelegramAccount $account): RedirectResponse
    {
        $data = $request->validate([
            'chat_id' => ['required', 'integer'],
            'topic_id' => ['nullable', 'integer'],
            'chat_title' => ['required', 'string', 'max:255'],
            'topic_title' => ['nullable', 'string', 'max:255'],
            'chat_link' => ['nullable', 'string', 'max:255'],
            'is_forum' => ['sometimes', 'boolean'],
            'can_send_photos' => ['nullable', 'boolean'],
            'posting_rules_note' => ['nullable', 'string', 'max:1000'],
            'tag_ids' => ['sometimes', 'array'],
            'tag_ids.*' => ['integer'],
        ]);

        $rawTopicId = isset($data['topic_id']) && $data['topic_id'] !== '' ? (int) $data['topic_id'] : 0;
        $topicId = $rawTopicId > 0 ? $rawTopicId : null;
        $chatId = (int) $data['chat_id'];

        $chatLink = isset($data['chat_link']) && trim((string) $data['chat_link']) !== ''
            ? trim((string) $data['chat_link'])
            : null;
        if ($chatLink === null) {
            $chatLink = $this->findSavedJoinLink($chatId);
        }

        $exists = SavedGroup::query()
            ->where('telegram_account_id', $account->id)
            ->where('chat_id', $chatId)
            ->whereRaw('COALESCE(topic_id, 0) = ?', [$topicId ?? 0])
            ->exists();

        if ($exists) {
            return back()->withInput()->withErrors([
                'chat_id' => 'Grup/topik ini sudah tersimpan pada akun tersebut.',
            ]);
        }

        $hasCanSendPhotos = array_key_exists('can_send_photos', $data) && $data['can_send_photos'] !== null;
        $now = now()->utc();

        try {
            $group = SavedGroup::create([
                'telegram_account_id' => $account->id,
                'chat_id' => $chatId,
                'topic_id' => $topicId,
                'chat_title' => trim($data['chat_title']),
                'topic_title' => $topicId !== null && isset($data['topic_title']) && trim((string) $data['topic_title']) !== ''
                    ? trim((string) $data['topic_title'])
                    : null,
                'chat_link' => $chatLink,
                'is_forum' => (bool) ($data['is_forum'] ?? false),
                'can_send_photos' => $hasCanSendPhotos ? (bool) $data['can_send_photos'] : null,
                'media_checked_at' => $hasCanSendPhotos ? $now : null,
                'is_active' => true,
                'posting_rules_note' => isset($data['posting_rules_note']) ? trim((string) $data['posting_rules_note']) : null,
                'last_synced_at' => $now,
            ]);
        } catch (UniqueConstraintViolationException|QueryException) {
            return back()->withInput()->withErrors([
                'chat_id' => 'Grup/topik ini sudah tersimpan pada akun tersebut.',
            ]);
        }

        $this->syncOwnedTags($account, $group, (array) ($data['tag_ids'] ?? []));

        return redirect()->route('groups.index', $account)->with('status', "Grup {$group->chat_title} berhasil disimpan.");
    }

    public function storeBulk(Request $request, TelegramAccount $account): RedirectResponse
    {
        if (! $request->has('groups') && $request->filled('groups_json')) {
            $decoded = json_decode((string) $request->input('groups_json'), true);
            if (! is_array($decoded)) {
                throw ValidationException::withMessages([
                    'groups' => 'Daftar grup terpilih tidak valid. Muat ulang grup lalu pilih kembali.',
                ]);
            }
            $request->merge(['groups' => $decoded]);
        }

        $data = $request->validate([
            'groups' => ['required', 'array', 'min:1', 'max:200'],
            'groups.*.chat_id' => ['required', 'integer'],
            'groups.*.chat_title' => ['required', 'string', 'max:255'],
            'groups.*.chat_link' => ['nullable', 'string', 'max:255'],
            'groups.*.is_forum' => ['sometimes', 'boolean'],
            'groups.*.can_send_photos' => ['nullable', 'boolean'],
            'posting_rules_note' => ['nullable', 'string', 'max:1000'],
            'tag_ids' => ['sometimes', 'array'],
            'tag_ids.*' => ['integer'],
        ]);

        $existingChatIds = $account->savedGroups()
            ->whereNull('topic_id')
            ->pluck('chat_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
        $existingLookup = array_flip($existingChatIds);

        $validTagIds = [];
        if (! empty($data['tag_ids'])) {
            $validTagIds = Tag::query()
                ->where('telegram_account_id', $account->id)
                ->whereIn('id', array_map('intval', (array) $data['tag_ids']))
                ->pluck('id')
                ->all();
        }

        $note = isset($data['posting_rules_note']) && trim((string) $data['posting_rules_note']) !== ''
            ? trim((string) $data['posting_rules_note'])
            : null;
        $now = now()->utc();
        $created = 0;
        $skipped = 0;

        foreach ($data['groups'] as $item) {
            $chatId = (int) $item['chat_id'];
            if (isset($existingLookup[$chatId])) {
                $skipped++;

                continue;
            }
            $existingLookup[$chatId] = true;

            $chatLink = isset($item['chat_link']) && trim((string) $item['chat_link']) !== ''
                ? trim((string) $item['chat_link'])
                : $this->findSavedJoinLink($chatId);

            $hasCanSendPhotos = array_key_exists('can_send_photos', $item) && $item['can_send_photos'] !== null;

            try {
                $group = SavedGroup::create([
                    'telegram_account_id' => $account->id,
                    'chat_id' => $chatId,
                    'topic_id' => null,
                    'chat_title' => trim((string) $item['chat_title']),
                    'topic_title' => null,
                    'chat_link' => $chatLink,
                    'is_forum' => (bool) ($item['is_forum'] ?? false),
                    'can_send_photos' => $hasCanSendPhotos ? (bool) $item['can_send_photos'] : null,
                    'media_checked_at' => $hasCanSendPhotos ? $now : null,
                    'is_active' => true,
                    'posting_rules_note' => $note,
                    'last_synced_at' => $now,
                ]);
            } catch (UniqueConstraintViolationException|QueryException) {
                $skipped++;

                continue;
            }

            if ($validTagIds !== []) {
                $group->tags()->sync($validTagIds);
            }

            $created++;
        }

        if ($created === 0) {
            return redirect()->route('groups.index', $account)
                ->with('status', 'Semua grup yang dipilih sudah tersimpan sebelumnya.');
        }

        $msg = "{$created} grup berhasil disimpan.";
        if ($skipped > 0) {
            $msg .= " ({$skipped} grup dilewati karena sudah tersimpan.)";
        }

        return redirect()->route('groups.index', $account)->with('status', $msg);
    }

    public function checkMediaSupport(TelegramAccount $account): RedirectResponse
    {
        if ($account->auth_status !== 'ready') {
            return redirect()->route('groups.index', $account)
                ->withErrors(['check_media' => 'Akun belum terhubung (status bukan Siap).']);
        }

        $savedGroups = $account->savedGroups()->get();
        if ($savedGroups->isEmpty()) {
            return redirect()->route('groups.index', $account)
                ->with('status', 'Belum ada grup tersimpan untuk dicek.');
        }

        $uniqueChatIds = $savedGroups
            ->pluck('chat_id')
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        $permissions = [];
        try {
            foreach (array_chunk($uniqueChatIds, 200) as $chunk) {
                $chunkResult = $this->tdlib->checkChatPermissions($account->id, $chunk);
                foreach ($chunkResult as $cid => $allowed) {
                    $permissions[(int) $cid] = $allowed;
                }
            }
        } catch (TdlibServiceException $e) {
            return redirect()->route('groups.index', $account)
                ->withErrors(['check_media' => $e->getMessage()]);
        }

        $now = now()->utc();
        $supported = 0;
        $restricted = 0;
        $failed = 0;

        foreach ($savedGroups as $group) {
            $allowed = $permissions[(int) $group->chat_id] ?? null;
            if (is_bool($allowed)) {
                $group->update([
                    'can_send_photos' => $allowed,
                    'media_checked_at' => $now,
                ]);
                if ($allowed) {
                    $supported++;
                } else {
                    $restricted++;
                }
            } else {
                $failed++;
            }
        }

        $msg = "Pengecekan support media foto selesai: {$supported} grup support foto, {$restricted} grup membatasi foto.";
        if ($failed > 0) {
            $msg .= " ({$failed} grup gagal dicek karena tidak dapat diakses TDLib.)";
        }

        return redirect()->route('groups.index', $account)->with('status', $msg);
    }

    public function update(Request $request, TelegramAccount $account, SavedGroup $savedGroup): RedirectResponse
    {
        $data = $request->validate([
            'posting_rules_note' => ['nullable', 'string', 'max:1000'],
            'chat_link' => ['nullable', 'string', 'max:255'],
            'tag_ids' => ['sometimes', 'array'],
            'tag_ids.*' => ['integer'],
        ]);

        $updates = [
            'posting_rules_note' => isset($data['posting_rules_note']) ? trim((string) $data['posting_rules_note']) : null,
        ];
        if ($request->has('chat_link')) {
            $trimmedLink = trim((string) ($data['chat_link'] ?? ''));
            $updates['chat_link'] = $trimmedLink !== '' ? $trimmedLink : null;
        }

        $savedGroup->update($updates);

        if ($request->has('tag_ids') || $request->has('tags_submitted')) {
            $this->syncOwnedTags($account, $savedGroup, (array) ($data['tag_ids'] ?? []));
        }

        return redirect()->route('groups.index', $account)->with('status', "Pengaturan grup {$savedGroup->chat_title} diperbarui.");
    }

    public function syncLinks(TelegramAccount $account): RedirectResponse
    {
        $missingGroups = $account->savedGroups()
            ->where(function ($q): void {
                $q->whereNull('chat_link')->orWhere('chat_link', '');
            })
            ->get();

        if ($missingGroups->isEmpty()) {
            return redirect()->route('groups.index', $account)
                ->with('status', 'Semua grup tersimpan sudah memiliki link.');
        }

        $updated = 0;
        $stillMissingChatIds = [];

        // 1. Check prior successful GroupJoinItem records first (works even for private groups!)
        foreach ($missingGroups as $group) {
            $fromJoin = $this->findSavedJoinLink((int) $group->chat_id);
            if ($fromJoin !== null) {
                $group->update(['chat_link' => $fromJoin]);
                $updated++;
            } else {
                $stillMissingChatIds[] = (int) $group->chat_id;
            }
        }

        $stillMissingChatIds = array_values(array_unique($stillMissingChatIds));

        // 2. Ask TDLib for remaining groups (public username or invite link if permitted)
        if ($stillMissingChatIds !== [] && $account->auth_status === 'ready') {
            try {
                $resolved = $this->tdlib->resolveChatLinks($account->id, $stillMissingChatIds);
                foreach ($missingGroups as $group) {
                    if ($group->chat_link) {
                        continue;
                    }
                    $link = $resolved[(int) $group->chat_id] ?? null;
                    if (is_string($link) && trim($link) !== '') {
                        $group->update(['chat_link' => trim($link)]);
                        $updated++;
                    }
                }
            } catch (TdlibServiceException $e) {
                return redirect()->route('groups.index', $account)
                    ->withErrors(['sync_links' => $e->getMessage()]);
            }
        }

        $remaining = $account->savedGroups()
            ->where(function ($q): void {
                $q->whereNull('chat_link')->orWhere('chat_link', '');
            })
            ->count();

        $msg = "Sinkronisasi link selesai: {$updated} grup berhasil diperbarui.";
        if ($remaining > 0) {
            $msg .= " {$remaining} grup privat tidak memiliki link publik/akses undangan (bisa diisi manual di kartu grup).";
        }

        return redirect()->route('groups.index', $account)->with('status', $msg);
    }

    public function toggle(TelegramAccount $account, SavedGroup $savedGroup): RedirectResponse
    {
        $savedGroup->update(['is_active' => ! $savedGroup->is_active]);

        $label = $savedGroup->is_active ? 'diaktifkan' : 'dinonaktifkan';

        return redirect()->route('groups.index', $account)->with('status', "Grup {$savedGroup->chat_title} {$label}.");
    }

    public function destroy(TelegramAccount $account, SavedGroup $savedGroup): RedirectResponse
    {
        $title = $savedGroup->topic_title
            ? "{$savedGroup->chat_title} / {$savedGroup->topic_title}"
            : $savedGroup->chat_title;

        $activeScheduleCount = DispatchTarget::query()
            ->where('saved_group_id', $savedGroup->id)
            ->whereIn('status', ['pending', 'scheduled'])
            ->count();

        $savedGroup->delete();

        $msg = "Grup {$title} berhasil dihapus dari Grup Tersimpan.";
        if ($activeScheduleCount > 0) {
            $msg .= " Catatan: masih ada {$activeScheduleCount} jadwal/antrean aktif untuk grup ini yang tetap dapat dibatalkan di menu Jadwal.";
        }

        return redirect()->route('groups.index', $account)->with('status', $msg);
    }

    public function destroyBulk(Request $request, TelegramAccount $account): RedirectResponse
    {
        if (! $request->has('saved_group_ids') && $request->filled('saved_group_ids_json')) {
            $decoded = json_decode((string) $request->input('saved_group_ids_json'), true);
            if (! is_array($decoded)) {
                throw ValidationException::withMessages([
                    'saved_group_ids' => 'Daftar grup terpilih tidak valid.',
                ]);
            }
            $request->merge(['saved_group_ids' => $decoded]);
        }

        $data = $request->validate([
            'saved_group_ids' => ['required', 'array', 'min:1', 'max:200'],
            'saved_group_ids.*' => ['integer'],
        ]);

        $ids = array_values(array_unique(array_map('intval', (array) $data['saved_group_ids'])));
        $deleted = $account->savedGroups()->whereIn('id', $ids)->delete();

        return redirect()->route('groups.index', $account)
            ->with('status', "{$deleted} grup berhasil dihapus dari Grup Tersimpan (akun tetap berada di grup Telegram).");
    }

    public function leaveChats(Request $request, TelegramAccount $account): RedirectResponse
    {
        if (! $request->has('chat_ids') && $request->filled('chat_ids_json')) {
            $decoded = json_decode((string) $request->input('chat_ids_json'), true);
            if (! is_array($decoded)) {
                throw ValidationException::withMessages([
                    'chat_ids' => 'Daftar grup terpilih tidak valid.',
                ]);
            }
            $request->merge(['chat_ids' => $decoded]);
        }

        $data = $request->validate([
            'chat_ids' => ['required', 'array', 'min:1', 'max:100'],
            'chat_ids.*' => ['integer'],
            'all_accounts' => ['sometimes', 'boolean'],
        ]);

        $chatIds = array_values(array_unique(array_map('intval', (array) $data['chat_ids'])));
        $allAccounts = (bool) ($data['all_accounts'] ?? false);

        if ($allAccounts) {
            $targetAccounts = TelegramAccount::active()
                ->where('auth_status', 'ready')
                ->orderBy('created_at')
                ->get();
        } else {
            if ($account->auth_status !== 'ready') {
                return redirect()->route('groups.index', $account)
                    ->withErrors(['leave_chats' => 'Akun belum terhubung (status bukan Siap).']);
            }
            $targetAccounts = collect([$account]);
        }

        if ($targetAccounts->isEmpty()) {
            return redirect()->route('groups.index', $account)
                ->withErrors(['leave_chats' => 'Tidak ada akun Telegram berstatus Siap untuk keluar dari grup.']);
        }

        if (function_exists('set_time_limit')) {
            @set_time_limit(120);
        }

        $leftCount = 0;
        $alreadyLeftCount = 0;
        $removedSavedCount = 0;
        $skippedOwnerCount = 0;
        $skippedNotGroupCount = 0;
        $failedCount = 0;
        $accountErrors = 0;

        foreach ($targetAccounts as $targetAcc) {
            try {
                $results = $this->tdlib->leaveChats($targetAcc->id, $chatIds);
            } catch (TdlibServiceException) {
                $accountErrors++;

                continue;
            }

            $chatIdsToClean = [];
            foreach ($results as $row) {
                match ($row['outcome']) {
                    'left' => (function () use (&$leftCount, &$chatIdsToClean, $row): void {
                        $leftCount++;
                        $chatIdsToClean[] = (int) $row['chat_id'];
                    })(),
                    'already_left' => (function () use (&$alreadyLeftCount, &$chatIdsToClean, $row): void {
                        $alreadyLeftCount++;
                        $chatIdsToClean[] = (int) $row['chat_id'];
                    })(),
                    'skipped_owner' => $skippedOwnerCount++,
                    'skipped_not_group' => $skippedNotGroupCount++,
                    default => $failedCount++,
                };
            }

            if ($chatIdsToClean !== []) {
                $removedSavedCount += $targetAcc->savedGroups()
                    ->whereIn('chat_id', array_values(array_unique($chatIdsToClean)))
                    ->delete();
            }
        }

        $scopeLabel = $allAccounts ? " ({$targetAccounts->count()} akun siap)" : " (akun {$account->label})";
        $parts = ["{$leftCount} keluar dari Telegram"];
        if ($removedSavedCount > 0) {
            $parts[] = "{$removedSavedCount} dihapus dari Grup Tersimpan";
        }
        if ($alreadyLeftCount > 0) {
            $parts[] = "{$alreadyLeftCount} sudah tidak tergabung";
        }
        if ($skippedOwnerCount > 0) {
            $parts[] = "{$skippedOwnerCount} dilewati karena akun adalah pemilik (Creator) grup";
        }
        if ($skippedNotGroupCount > 0) {
            $parts[] = "{$skippedNotGroupCount} dilewati (bukan grup)";
        }

        $summary = 'Proses keluar grup'.$scopeLabel.': '.implode(', ', $parts).'.';

        if ($failedCount > 0 || $accountErrors > 0) {
            return redirect()->route('groups.index', $account)
                ->with('status', $summary)
                ->withErrors([
                    'leave_chats' => "Sebagian permintaan gagal diproses ({$failedCount} grup gagal keluar, {$accountErrors} akun gagal dihubungi).",
                ]);
        }

        return redirect()->route('groups.index', $account)->with('status', $summary);
    }

    private function findSavedJoinLink(int $chatId): ?string
    {
        $link = GroupJoinItem::query()
            ->where('resolved_chat_id', $chatId)
            ->whereIn('status', ['joined', 'already_member'])
            ->orderByDesc('id')
            ->value('normalized_link');

        return is_string($link) && trim($link) !== '' ? trim($link) : null;
    }

    /**
     * @param  array<int, int|string>  $tagIds
     */
    private function syncOwnedTags(TelegramAccount $account, SavedGroup $group, array $tagIds): void
    {
        $validTagIds = Tag::query()
            ->where('telegram_account_id', $account->id)
            ->whereIn('id', array_map('intval', $tagIds))
            ->pluck('id')
            ->all();

        $group->tags()->sync($validTagIds);
    }
}
