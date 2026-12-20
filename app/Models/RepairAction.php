<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Something a technician does on a repair visit, picked on the repair resume. It is offered first under the
 * complaint categories it lists, may add the material it usually takes (one item, or any item of a category
 * for the technician to pick), and may swap a device that is then taken off the customer.
 * Tickets keep the names they were reported with, in tickets.repair_actions.
 */
class RepairAction extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'sort_order' => 'integer',
            'replaces_device' => 'boolean',
            'ticket_categories' => 'array',
            'materials' => 'array',
        ];
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('name');
    }

    /**
     * @return array<string>
     */
    public static function activeNames(): array
    {
        return static::query()->where('active', true)->ordered()->pluck('name')->all();
    }

    /**
     * The active actions for a resume, those meant for this complaint category first.
     *
     * @return list<array{id: int, name: string, suggested: bool, materials: list<array{type: string, ref: string, quantity: int}>, replaces_device: bool}>
     */
    public static function forResume(?string $category): array
    {
        return static::query()->where('active', true)->ordered()->get()
            ->map(fn (self $action) => [
                'id' => $action->id,
                'name' => $action->name,
                'suggested' => $category !== null && in_array($category, $action->ticket_categories ?? [], true),
                'materials' => array_values($action->materials ?? []),
                'replaces_device' => $action->replaces_device,
            ])
            ->sortByDesc('suggested')->values()->all();
    }

    public function ticketCount(): int
    {
        return Ticket::query()->whereJsonContains('repair_actions', $this->name)->count();
    }
}
