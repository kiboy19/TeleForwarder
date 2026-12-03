<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DispatchTarget extends Model
{
    protected $fillable = [
        'dispatch_id',
        'saved_group_id',
        'chat_id',
        'topic_id',
        'target_name_snapshot',
        'topic_name_snapshot',
        'status',
        'scheduled_for_utc',
        'temp_telegram_message_id',
        'scheduled_message_id',
        'sent_message_id',
        'attempt_count',
        'locked_at',
        'next_retry_at',
        'error_code',
        'error_message',
        'last_reconciled_at',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'chat_id' => 'integer',
            'topic_id' => 'integer',
            'scheduled_for_utc' => 'immutable_datetime',
            'temp_telegram_message_id' => 'integer',
            'scheduled_message_id' => 'integer',
            'sent_message_id' => 'integer',
            'attempt_count' => 'integer',
            'locked_at' => 'immutable_datetime',
            'next_retry_at' => 'immutable_datetime',
            'last_reconciled_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
        ];
    }

    public function effectiveScheduledForUtc(): ?CarbonImmutable
    {
        return $this->scheduled_for_utc ?? $this->dispatch?->scheduled_for_utc;
    }

    public function isCancellableScheduled(): bool
    {
        if ($this->scheduled_message_id === null) {
            return false;
        }

        return $this->status === 'scheduled'
            || ($this->status === 'needs_check' && $this->error_code === 'SCHEDULE_STUCK_IN_TELEGRAM');
    }

    public function dispatch(): BelongsTo
    {
        return $this->belongsTo(Dispatch::class);
    }

    public function savedGroup(): BelongsTo
    {
        return $this->belongsTo(SavedGroup::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(DispatchEvent::class);
    }
}
