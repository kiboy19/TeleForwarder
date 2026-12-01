<?php

namespace App\Services;

use App\Models\SavedGroup;
use App\Models\TelegramAccount;
use Illuminate\Support\Collection;

class TargetDeduplicator
{
    /**
     * Resolve active saved groups for an account from individual selections and/or overlapping tags,
     * guaranteeing each (chat_id, topic_id) target appears at most once and belongs strictly to $account.
     *
     * @param  array<int, int|string>  $savedGroupIds
     * @param  array<int, int|string>  $tagIds
     * @return Collection<int, SavedGroup>
     */
    public function resolve(TelegramAccount $account, array $savedGroupIds = [], array $tagIds = []): Collection
    {
        $cleanGroupIds = array_values(array_filter(array_map('intval', $savedGroupIds), fn (int $id) => $id > 0));
        $cleanTagIds = array_values(array_filter(array_map('intval', $tagIds), fn (int $id) => $id > 0));

        if ($cleanGroupIds === [] && $cleanTagIds === []) {
            return collect();
        }

        $groups = SavedGroup::query()
            ->where('telegram_account_id', $account->id)
            ->where('is_active', true)
            ->where(function ($query) use ($account, $cleanGroupIds, $cleanTagIds): void {
                if ($cleanGroupIds !== []) {
                    $query->whereIn('id', $cleanGroupIds);
                }
                if ($cleanTagIds !== []) {
                    $method = $cleanGroupIds !== [] ? 'orWhereHas' : 'whereHas';
                    $query->{$method}('tags', function ($tagQuery) use ($account, $cleanTagIds): void {
                        $tagQuery->where('tags.telegram_account_id', $account->id)
                            ->whereIn('tags.id', $cleanTagIds);
                    });
                }
            })
            ->with('tags')
            ->orderBy('chat_title')
            ->orderBy('topic_title')
            ->get();

        return $groups
            ->unique(fn (SavedGroup $group): string => $group->chat_id.':'.($group->topic_id ?? 0))
            ->values();
    }
}
