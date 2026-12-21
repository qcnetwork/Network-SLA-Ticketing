<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

/**
 * A shop the warehouse buys SN-tracked stock from (Toko asal). Every unit keeps the shop it was bought at, so
 * a faulty one goes back to the right place, and the modem sheet has one tab per shop.
 */
class Supplier extends Model
{
    protected $guarded = ['id'];

    /** The modem sheet's tab for units registered before shops were recorded. */
    public const NO_SUPPLIER = 'Tanpa Toko';

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }

    public function serialUnits(): HasMany
    {
        return $this->hasMany(SerialUnit::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('active', true);
    }

    /**
     * Validation for the shop picked on a receive form: an active shop's id, or "baru" with the new shop's name.
     *
     * @return array{0: array<string, mixed>, 1: array<string, string>}
     */
    public static function rules(): array
    {
        return [[
            'supplier' => ['required', 'string', 'max:20'],
            'supplier_name' => ['nullable', 'required_if:supplier,baru', 'string', 'max:100'],
        ], [
            'supplier.required' => 'Pilih toko asal barang ini',
            'supplier_name.required_if' => 'Tulis nama toko barunya',
        ]];
    }

    /**
     * The shop a validated receive form picked (see rules()).
     */
    public static function picked(array $data): self
    {
        if (($data['supplier'] ?? null) === 'baru') {
            return static::findOrCreateByName((string) $data['supplier_name']);
        }

        return static::query()->active()->find((int) ($data['supplier'] ?? 0))
            ?? throw ValidationException::withMessages(['supplier' => 'Toko asal tidak ditemukan, pilih dari daftar atau tambah toko baru']);
    }

    /**
     * The shop with this name, ignoring case and extra spaces, made when it is new (or switched back on), so a
     * shop typed again while receiving does not become a second tab.
     */
    public static function findOrCreateByName(string $name): self
    {
        $name = preg_replace('/\s+/', ' ', trim($name));
        $supplier = static::query()->whereRaw('lower(name) = ?', [mb_strtolower($name)])->first();
        if ($supplier) {
            $supplier->active || $supplier->update(['active' => true]);

            return $supplier;
        }

        return static::query()->create(['name' => $name, 'active' => true]);
    }
}
