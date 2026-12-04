<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * One event bound for NETA (the Telegram group bot), kept until NETA accepts it or the retries run out.
 */
class NetaDelivery extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'attempts' => 'integer',
            'next_attempt_at' => 'datetime',
            'delivered_at' => 'datetime',
            'failed_at' => 'datetime',
        ];
    }

    /** Not yet delivered, not given up on, and its next try is due. */
    public function scopeDue(Builder $query): Builder
    {
        return $query->whereNull('delivered_at')->whereNull('failed_at')->where('next_attempt_at', '<=', now());
    }
}
