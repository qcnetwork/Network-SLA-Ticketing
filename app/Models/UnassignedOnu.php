<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * An SN in use on an OLT with no customer known for it yet. The row stays after pairing: whether it still needs
 * a customer is read from where the SN is recorded, so taking a wrong pairing off the customer lists it again.
 */
class UnassignedOnu extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['online' => 'boolean', 'ignored_at' => 'datetime'];
    }

    /**
     * Not at any customer, and not on a shelf or with a technician either.
     */
    public function scopeWaiting(Builder $query): Builder
    {
        return $query
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('gudang_pelanggan')
                ->whereColumn('gudang_pelanggan.serial_number', 'unassigned_onus.serial_number')->whereNull('gudang_pelanggan.removed_at'))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('serial_units')
                ->whereColumn('serial_units.serial_number', 'unassigned_onus.serial_number')->whereNotNull('serial_units.warehouse_id'));
    }

    public function port(): string
    {
        return trim("{$this->olt} {$this->pon}:{$this->onu_number}", ' :');
    }
}
