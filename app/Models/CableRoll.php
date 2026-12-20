<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An opened roll of fiber cable in the main warehouse: how long it was, how many meters are left on it, and
 * (through its pieces) where every cut went. The pool row holds meters that belong to no roll.
 */
class CableRoll extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_pool' => 'boolean', 'opened_at' => 'datetime'];
    }

    public function rollItem(): BelongsTo
    {
        return $this->belongsTo(Item::class, 'roll_item_id');
    }

    public function meterItem(): BelongsTo
    {
        return $this->belongsTo(Item::class, 'meter_item_id');
    }

    /** The whole roll's SN, when it had one. */
    public function serialUnit(): BelongsTo
    {
        return $this->belongsTo(SerialUnit::class);
    }

    public function opener(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opened_by');
    }

    public function pieces(): HasMany
    {
        return $this->hasMany(CableRollPiece::class);
    }

    /** Opened rolls first by age, the pool last: the order cable is taken in. */
    public function scopeTakingOrder(Builder $query): Builder
    {
        return $query->orderBy('is_pool')->orderBy('opened_at')->orderBy('id');
    }

    public function label(): string
    {
        return $this->is_pool ? 'Sisa / retur (tanpa roll)' : $this->code;
    }

    /** Meters cut off so far. */
    public function used(): int
    {
        return $this->is_pool ? 0 : max(0, $this->length - $this->remaining);
    }
}
