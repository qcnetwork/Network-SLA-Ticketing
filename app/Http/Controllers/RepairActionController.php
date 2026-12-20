<?php

namespace App\Http\Controllers;

use App\Models\Item;
use App\Models\ItemCategory;
use App\Models\RepairAction;
use App\Models\TicketCategory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Supervisor page for the actions a technician picks on the repair resume.
 */
class RepairActionController extends Controller
{
    public function index(): View
    {
        $actions = RepairAction::query()->ordered()->get();
        $itemCategories = ItemCategory::query()->orderBy('name')->get(['id', 'name']);
        $items = Item::query()->where('active', true)->orderBy('name')->get(['code', 'name', 'item_category_id']);

        return view('repair-actions.index', [
            'actions' => $actions,
            'counts' => $actions->mapWithKeys(fn (RepairAction $action) => [$action->id => $action->ticketCount()]),
            'ticketCategories' => TicketCategory::query()->ordered()->pluck('name'),
            'itemCategories' => $itemCategories,
            'items' => $items,
            // What a material line reads as, by its stored reference.
            'materialLabels' => $itemCategories->mapWithKeys(fn ($category) => ["category:{$category->id}" => "{$category->name} (pilih saat lapor)"])
                ->merge(Item::query()->get(['code', 'name'])->mapWithKeys(fn ($item) => ["item:{$item->code}" => "{$item->name} ({$item->code})"])),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);
        $action = RepairAction::create($data + ['sort_order' => (int) RepairAction::query()->max('sort_order') + 10, 'active' => true]);

        return redirect()->route('repair-actions.index')->with('success', "Tindakan \"{$action->name}\" berhasil ditambahkan");
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        $action = RepairAction::query()->findOrFail($id);
        $action->update($this->validated($request, $action));

        return redirect()->route('repair-actions.index')->with('success', "Tindakan \"{$action->name}\" berhasil diperbarui");
    }

    public function destroy(int $id): RedirectResponse
    {
        $action = RepairAction::query()->findOrFail($id);

        // Tickets keep the names they were reported with, so a used action is only switched off.
        if ($action->ticketCount() > 0) {
            return back()->withErrors(['action' => "Tindakan \"{$action->name}\" sudah dipakai di laporan tiket. Nonaktifkan saja supaya tidak muncul di pilihan."]);
        }
        $action->delete();

        return redirect()->route('repair-actions.index')->with('success', "Tindakan \"{$action->name}\" berhasil dihapus");
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?RepairAction $action = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('repair_actions', 'name')->ignore($action)],
            'sort_order' => [$action ? 'required' : 'nullable', 'integer', 'min:0', 'max:100000'],
            'active' => [$action ? 'required' : 'nullable', 'boolean'],
            'ticket_categories' => ['nullable', 'array'],
            'ticket_categories.*' => ['string', Rule::exists('ticket_categories', 'name')],
            'materials' => ['nullable', 'array', 'max:5'],
            'materials.*.ref' => ['required', 'string', 'max:120', 'regex:/^(item|category):.+$/'],
            'materials.*.quantity' => ['required', 'integer', 'min:1', 'max:1000'],
            'replaces_device' => ['nullable', 'boolean'],
        ], [
            'name.unique' => 'Tindakan ini sudah ada',
            'materials.*.ref.required' => 'Pilih barang untuk setiap material',
        ], ['name' => 'nama tindakan', 'sort_order' => 'urutan']);

        $materials = collect($data['materials'] ?? [])->map(function (array $line) {
            [$type, $ref] = explode(':', $line['ref'], 2);
            $known = $type === 'item'
                ? Item::query()->where('code', $ref)->exists()
                : ItemCategory::query()->whereKey((int) $ref)->exists();

            return $known ? ['type' => $type, 'ref' => $ref, 'quantity' => (int) $line['quantity']] : null;
        })->filter()->unique('ref')->values()->all();

        return array_filter([
            'name' => trim($data['name']),
            'sort_order' => $data['sort_order'] ?? null,
            'active' => isset($data['active']) ? (bool) $data['active'] : null,
        ], fn ($value) => $value !== null) + [
            'ticket_categories' => array_values(array_unique($data['ticket_categories'] ?? [])),
            'materials' => $materials,
            'replaces_device' => (bool) ($data['replaces_device'] ?? false),
        ];
    }
}
