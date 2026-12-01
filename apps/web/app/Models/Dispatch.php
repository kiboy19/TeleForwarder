<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Dispatch extends Model
{
    protected $fillable = [
        'idempotency_key',
        'telegram_account_id',
        'parent_dispatch_id',
        'source_chat_id',
        'source_message_id',
        'source_message_date',
        'source_caption_excerpt',
        'source_preview_path',
        'source_preview_expires_at',
        'mode',
        'scheduled_for_utc',
        'confirmed_at',
    ];

    protected function casts(): array
    {
        return [
            'source_chat_id' => 'integer',
            'source_message_id' => 'integer',
            'source_message_date' => 'immutable_datetime',
            'source_preview_expires_at' => 'immutable_datetime',
            'scheduled_for_utc' => 'immutable_datetime',
            'confirmed_at' => 'immutable_datetime',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(TelegramAccount::class, 'telegram_account_id');
    }

    public function parentDispatch(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_dispatch_id');
    }

    public function targets(): HasMany
    {
        return $this->hasMany(DispatchTarget::class);
    }
}
