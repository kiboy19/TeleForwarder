<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class SavedGroup extends Model
{
    protected $fillable = [
        'telegram_account_id',
        'chat_id',
        'topic_id',
        'chat_title',
        'topic_title',
        'chat_link',
        'is_forum',
        'can_send_photos',
        'media_checked_at',
        'is_active',
        'posting_rules_note',
        'last_synced_at',
    ];

    protected function casts(): array
    {
        return [
            'chat_id' => 'integer',
            'topic_id' => 'integer',
            'is_forum' => 'boolean',
            'can_send_photos' => 'boolean',
            'media_checked_at' => 'immutable_datetime',
            'is_active' => 'boolean',
            'last_synced_at' => 'immutable_datetime',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(TelegramAccount::class, 'telegram_account_id');
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class, 'saved_group_tag');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }
}
