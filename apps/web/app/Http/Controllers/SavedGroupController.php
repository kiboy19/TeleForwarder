<?php

namespace App\Http\Controllers;

use App\Exceptions\TdlibServiceException;
use App\Models\DispatchTarget;
use App\Models\SavedGroup;
use App\Models\Tag;
use App\Models\TelegramAccount;
use App\Services\TdlibClient;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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

        return view('groups.index', [
            'account' => $account,
            'accounts' => TelegramAccount::active()->orderBy('created_at')->get(),
            'groups' => $groupsQuery->get(),
            'tags' => $account->tags()->orderBy('name')->get(),
            'search' => $search,
            'selectedTagId' => $tagId,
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
            'is_forum' => ['sometimes', 'boolean'],
            'posting_rules_note' => ['nullable', 'string', 'max:1000'],
            'tag_ids' => ['sometimes', 'array'],
            'tag_ids.*' => ['integer'],
        ]);

        $rawTopicId = isset($data['topic_id']) && $data['topic_id'] !== '' ? (int) $data['topic_id'] : 0;
        $topicId = $rawTopicId > 0 ? $rawTopicId : null;

        $exists = SavedGroup::query()
            ->where('telegram_account_id', $account->id)
            ->where('chat_id', (int) $data['chat_id'])
            ->whereRaw('COALESCE(topic_id, 0) = ?', [$topicId ?? 0])
            ->exists();

        if ($exists) {
            return back()->withInput()->withErrors([
                'chat_id' => 'Grup/topik ini sudah tersimpan pada akun tersebut.',
            ]);
        }

        try {
            $group = SavedGroup::create([
                'telegram_account_id' => $account->id,
                'chat_id' => (int) $data['chat_id'],
                'topic_id' => $topicId,
                'chat_title' => trim($data['chat_title']),
                'topic_title' => $topicId !== null && isset($data['topic_title']) && trim((string) $data['topic_title']) !== ''
                    ? trim((string) $data['topic_title'])
                    : null,
                'is_forum' => (bool) ($data['is_forum'] ?? false),
                'is_active' => true,
                'posting_rules_note' => isset($data['posting_rules_note']) ? trim((string) $data['posting_rules_note']) : null,
                'last_synced_at' => now()->utc(),
            ]);
        } catch (UniqueConstraintViolationException|QueryException) {
            return back()->withInput()->withErrors([
                'chat_id' => 'Grup/topik ini sudah tersimpan pada akun tersebut.',
            ]);
        }

        $this->syncOwnedTags($account, $group, (array) ($data['tag_ids'] ?? []));

        return redirect()->route('groups.index', $account)->with('status', "Grup {$group->chat_title} berhasil disimpan.");
    }

    public function update(Request $request, TelegramAccount $account, SavedGroup $savedGroup): RedirectResponse
    {
        $data = $request->validate([
            'posting_rules_note' => ['nullable', 'string', 'max:1000'],
            'tag_ids' => ['sometimes', 'array'],
            'tag_ids.*' => ['integer'],
        ]);

        $savedGroup->update([
            'posting_rules_note' => isset($data['posting_rules_note']) ? trim((string) $data['posting_rules_note']) : null,
        ]);

        if ($request->has('tag_ids') || $request->has('tags_submitted')) {
            $this->syncOwnedTags($account, $savedGroup, (array) ($data['tag_ids'] ?? []));
        }

        return redirect()->route('groups.index', $account)->with('status', "Pengaturan grup {$savedGroup->chat_title} diperbarui.");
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
