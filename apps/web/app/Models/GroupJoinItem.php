<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GroupJoinItem extends Model
{
    protected $fillable = [
        'group_join_batch_id',
        'telegram_account_id',
        'raw_link',
        'normalized_link',
        'link_kind',
        'status',
        'resolved_chat_id',
        'resolved_chat_title',
        'attempt_count',
        'locked_at',
        'next_retry_at',
        'error_code',
        'error_message',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'resolved_chat_id' => 'integer',
            'attempt_count' => 'integer',
            'locked_at' => 'immutable_datetime',
            'next_retry_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
        ];
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(GroupJoinBatch::class, 'group_join_batch_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(TelegramAccount::class, 'telegram_account_id');
    }
}
