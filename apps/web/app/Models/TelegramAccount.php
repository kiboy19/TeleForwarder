<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

class TelegramAccount extends Model
{
    use HasUuids;

    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'label',
        'phone_number_masked',
        'telegram_user_id',
        'username',
        'store_bot_chat_id',
        'store_bot_username',
        'auth_status',
        'session_key_encrypted',
        'cooldown_until',
        'is_queue_paused',
        'pause_reason',
        'last_error_code',
        'last_error_message',
        'last_connected_at',
        'archived_at',
    ];

    protected $hidden = [
        'session_key_encrypted',
    ];

    protected function casts(): array
    {
        return [
            'telegram_user_id' => 'integer',
            'store_bot_chat_id' => 'integer',
            'session_key_encrypted' => 'encrypted',
            'cooldown_until' => 'immutable_datetime',
            'is_queue_paused' => 'boolean',
            'last_connected_at' => 'immutable_datetime',
            'archived_at' => 'immutable_datetime',
        ];
    }

    public function savedGroups(): HasMany
    {
        return $this->hasMany(SavedGroup::class);
    }

    public function tags(): HasMany
    {
        return $this->hasMany(Tag::class);
    }

    public function dispatches(): HasMany
    {
        return $this->hasMany(Dispatch::class);
    }

    public function dispatchTargets(): HasManyThrough
    {
        return $this->hasManyThrough(DispatchTarget::class, Dispatch::class);
    }

    public function groupJoinItems(): HasMany
    {
        return $this->hasMany(GroupJoinItem::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('archived_at');
    }

    public function scopeReadyForBootstrap(Builder $query): Builder
    {
        return $query->where('auth_status', 'ready')->whereNull('archived_at');
    }

    public function effectiveStoreBotUsername(): string
    {
        return $this->store_bot_username ?: (string) config('rajahemat.store_bot_username', '@rajahemat_bot');
    }
}
