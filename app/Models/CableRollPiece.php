<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Meters onto (positive) or off (negative) one roll, with the stock movement they were part of.
 */
class CableRollPiece extends Model
{
    protected $guarded = [];

    public function roll(): BelongsTo
    {
        return $this->belongsTo(CableRoll::class, 'cable_roll_id');
    }

    public function movement(): BelongsTo
    {
        return $this->belongsTo(StockMovement::class, 'stock_movement_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
