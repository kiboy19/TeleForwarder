<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DispatchEvent extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'dispatch_target_id',
        'event_type',
        'from_status',
        'to_status',
        'external_ref',
        'payload_sanitized',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'payload_sanitized' => 'array',
            'created_at' => 'immutable_datetime',
        ];
    }

    public function target(): BelongsTo
    {
        return $this->belongsTo(DispatchTarget::class, 'dispatch_target_id');
    }
}
