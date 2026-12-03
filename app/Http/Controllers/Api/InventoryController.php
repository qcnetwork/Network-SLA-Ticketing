<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\RespondsWithPages;
use App\Http\Controllers\Controller;
use App\Models\Item;
use App\Models\ItemCategory;
use App\Models\Stock;
use App\Models\Warehouse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * The warehouse catalogue and stock, read-only: items with how many sit in the main warehouse and with
 * technicians, and each warehouse with what it holds.
 */
class InventoryController extends Controller
{
    use RespondsWithPages;

    public function categories(): JsonResponse
    {
        return response()->json(['data' => ItemCategory::query()->orderBy('sort_order')->orderBy('name')->get()
            ->map(fn (ItemCategory $category) => [
                'name' => $category->name,
                'code_prefix' => $category->code_prefix,
                'kind' => $category->kind?->value,
                'requires_serial' => $category->requires_serial,
            ])]);
    }

    /** ?q= (code, name, variant, brand), ?category=, ?active=1|0, ?low=1 (at or under minimum), ?updated_since= */
    public function items(Request $request): JsonResponse
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'category' => ['nullable', 'string', 'max:80'],
            'active' => ['nullable', 'boolean'],
            'low' => ['nullable', 'boolean'],
            'updated_since' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:500'],
        ]);
        $mainId = Warehouse::main()->id;
        $search = trim((string) ($data['q'] ?? ''));

        $items = Item::query()
            ->with('category:id,name')
            ->withSum(['stocks as main_quantity' => fn ($query) => $query->where('warehouse_id', $mainId)], 'quantity')
            ->withSum(['stocks as technician_quantity' => fn ($query) => $query->where('warehouse_id', '!=', $mainId)], 'quantity')
            ->when($search !== '', fn ($query) => $query->search($search))
            ->when($data['category'] ?? null, fn ($query, $name) => $query->whereHas('category', fn ($q) => $q->where('name', $name)))
            ->when(isset($data['active']), fn ($query) => $query->where('active', $request->boolean('active')))
            ->when($request->boolean('low'), fn ($query) => $query->where('min_stock', '>', 0)
                ->whereRaw('coalesce((select sum(quantity) from stocks where stocks.item_id = items.id and stocks.warehouse_id = ?), 0) <= items.min_stock', [$mainId]))
            ->when($data['updated_since'] ?? null, fn ($query, $since) => $query->where('updated_at', '>', Carbon::parse($since)))
            ->orderBy('code')
            ->paginate($data['per_page'] ?? 100)
            ->withQueryString();

        return $this->page($items, fn (Item $item) => $this->presentItem($item));
    }

    public function item(string $code): JsonResponse
    {
        $item = Item::query()->with('category:id,name')->where('code', $code)->first();
        abort_unless($item, 404, 'Barang tidak ditemukan');

        $stocks = Stock::query()->with('warehouse.user:id,name')->where('item_id', $item->id)->where('quantity', '!=', 0)->get();
        $main = $stocks->first(fn (Stock $stock) => $stock->warehouse->isMain());
        $item->main_quantity = $main?->quantity ?? 0;
        $item->technician_quantity = $stocks->reject(fn (Stock $stock) => $stock->warehouse->isMain())->sum('quantity');

        return response()->json(['data' => [
            ...$this->presentItem($item),
            'stocks' => $stocks->map(fn (Stock $stock) => [
                'warehouse' => $stock->warehouse->name,
                'technician' => $stock->warehouse->user?->name,
                'quantity' => $stock->quantity,
            ])->values(),
        ]]);
    }

    public function warehouses(): JsonResponse
    {
        $warehouses = Warehouse::query()->with(['user:id,name', 'stocks' => fn ($query) => $query->where('quantity', '!=', 0)->with('item:id,code,name,unit')])
            ->orderByRaw('user_id is not null')->orderBy('name')->get();

        return response()->json(['data' => $warehouses->map(fn (Warehouse $warehouse) => [
            'id' => $warehouse->id,
            'name' => $warehouse->name,
            'is_main' => $warehouse->isMain(),
            'technician' => $warehouse->user?->name,
            'stocks' => $warehouse->stocks->sortBy(fn (Stock $stock) => $stock->item->code)->map(fn (Stock $stock) => [
                'item_code' => $stock->item->code,
                'item_name' => $stock->item->name,
                'unit' => $stock->item->unit,
                'quantity' => $stock->quantity,
            ])->values(),
        ])]);
    }

    /** @return array<string, mixed> */
    private function presentItem(Item $item): array
    {
        $main = (int) ($item->main_quantity ?? 0);

        return [
            'code' => $item->code,
            'name' => $item->name,
            'category' => $item->category?->name,
            'variant' => $item->variant,
            'brand' => $item->brand,
            'kind' => $item->kind?->value,
            'unit' => $item->unit,
            'identifier' => $item->identifier(),
            'active' => $item->active,
            'min_stock' => $item->min_stock,
            'stock' => [
                'main' => $main,
                'technicians' => (int) ($item->technician_quantity ?? 0),
                'is_low' => $item->isLow($main),
            ],
            'updated_at' => $item->updated_at?->toIso8601String(),
        ];
    }
}
