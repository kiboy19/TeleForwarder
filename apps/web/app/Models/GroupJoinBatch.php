<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class GroupJoinBatch extends Model
{
    protected $fillable = [
        'idempotency_key',
        'total_links',
        'total_accounts',
    ];

    protected function casts(): array
    {
        return [
            'total_links' => 'integer',
            'total_accounts' => 'integer',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(GroupJoinItem::class);
    }
}
