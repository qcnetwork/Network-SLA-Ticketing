{{-- A warehouse's stock: category cards to browse from, or (while searching or looking at uncategorised items)
     category chips and one row per item (SN-tracked items list their units). --}}
@php
    $showLow = $showLow ?? false;
@endphp
<section class="card overflow-hidden">
    <div class="flex flex-col gap-3 border-b border-slate-100 p-5 sm:flex-row sm:items-center sm:justify-between">
        <h2 class="flex items-center gap-2 font-semibold text-slate-800"><i data-lucide="package" class="h-4 w-4"></i>{{ $title }}</h2>
        <form method="GET" class="flex gap-2">
            @if ($categoryFilter !== '')
                <input type="hidden" name="kategori" value="{{ $categoryFilter }}">
            @endif
            <input type="search" name="q" value="{{ $search }}" class="input sm:w-60" placeholder="Cari barang, SN, atau MAC">
            <button class="btn-secondary" title="Cari"><i data-lucide="search" class="h-4 w-4"></i></button>
        </form>
    </div>

    @if ($search === '' && $categoryFilter === '')
        @php
            $bands = $categories->filter(fn ($category) => isset($byCategory[$category->id]))
                ->map(fn ($category) => [
                    'key' => $category->id, 'name' => $category->name, 'icon' => $category->icon, 'serial' => $category->requires_serial,
                    'url' => route('warehouses.category', [$stockWarehouse, $category]), 'row' => $byCategory[$category->id], 'loose' => false,
                ])->values();
            if (isset($byCategory['none'])) {
                $bands->push([
                    'key' => 'none', 'name' => 'Tanpa kategori', 'icon' => 'circle-alert', 'serial' => false,
                    'url' => request()->fullUrlWithQuery(['kategori' => 'none', 'stok' => null]), 'row' => $byCategory['none'], 'loose' => true,
                ]);
            }
        @endphp
        @php
            // Cable bought by the roll opens its Kabel Roll card (main warehouse only): both the roll and its meters.
            $cableCards = $stockWarehouse->isMain() && auth()->user()?->canAccess(App\Enums\Menu::WAREHOUSE_MANAGE)
                ? App\Models\Item::query()->cableRolls()->get(['id', 'send_as_item_id'])
                    ->flatMap(fn ($roll) => [$roll->id => $roll->id, $roll->send_as_item_id => $roll->id])
                : collect();
            $shown = 6;
        @endphp
        {{-- Compact category boxes side by side; inside each, its jenis (or its models when it has no jenis), each
             with its quantity and opening the category page narrowed to it. --}}
        <div class="@container">
        <div class="grid gap-3 p-4 @lg:grid-cols-2 @3xl:grid-cols-3 @5xl:grid-cols-4">
            @forelse ($bands as $band)
                @php
                    $held = $categoryItems[$band['key']] ?? collect();
                    $byVariant = $held->contains(fn ($stock) => $stock->item->variant !== null);
                    $rows = $byVariant
                        ? $held->groupBy(fn ($stock) => $stock->item->variant ?? '-')
                            ->map(function ($group, $variant) use ($band, $showLow, $stockWarehouse) {
                                $units = $group->pluck('item.unit')->unique();

                                return [
                                    'name' => $variant === '-' ? 'Belum ditentukan' : $variant,
                                    'sub' => $group->count().' model'.($group->pluck('item.brand')->filter()->unique()->count() ? ' · '.$group->pluck('item.brand')->filter()->unique()->take(3)->implode(', ') : ''),
                                    'quantity' => (int) $group->sum('quantity'),
                                    'unit' => $units->count() === 1 ? $units->first() : '',
                                    'low' => $showLow && $group->contains(fn ($stock) => $stock->item->isLow((int) $stock->quantity)),
                                    'url' => $band['loose'] ? $band['url'] : route('warehouses.category', [$stockWarehouse, $band['key'], 'jenis' => $variant]),
                                ];
                            })->sortByDesc('quantity')->values()
                        : $held->map(fn ($stock) => [
                            'name' => $stock->item->name,
                            'sub' => collect([$stock->item->code, $stock->item->brand])->filter()->implode(' · '),
                            'quantity' => (int) $stock->quantity,
                            'unit' => $stock->item->unit,
                            'low' => $showLow && $stock->item->isLow((int) $stock->quantity),
                            'url' => isset($cableCards[$stock->item_id]) ? route('cable-rolls.index').'#kabel-'.$cableCards[$stock->item_id]
                                : ($band['loose'] ? $band['url'] : route('warehouses.category', [$stockWarehouse, $band['key'], 'semua' => 1])),
                        ])->values();
                @endphp
                @php
                    // Never hide a single row behind a button.
                    $limit = $rows->count() > $shown + 1 ? $shown : $rows->count();
                @endphp
                <div x-data="{ more: false }" class="flex flex-col overflow-hidden rounded-xl border {{ $band['loose'] ? 'border-dashed border-amber-300' : 'border-slate-200' }}">
                    <a href="{{ $band['url'] }}" class="group flex items-center gap-2.5 px-3 py-2.5 transition {{ $band['loose'] ? 'bg-amber-50/60 hover:bg-amber-50' : 'bg-slate-50 hover:bg-indigo-50/60' }}">
                        <span class="grid h-8 w-8 shrink-0 place-items-center rounded-lg {{ $band['loose'] ? 'bg-amber-100 text-amber-600' : 'bg-indigo-100 text-indigo-600' }}"><i data-lucide="{{ $band['icon'] }}" class="h-4 w-4"></i></span>
                        <span class="min-w-0 flex-1">
                            <span class="block truncate text-sm font-semibold {{ $band['loose'] ? 'text-amber-700' : 'text-slate-800' }}">{{ $band['name'] }}</span>
                            <span class="block truncate text-[11px] text-slate-500">{{ $band['row']->kinds }} {{ $band['loose'] ? 'barang' : 'model' }}{{ $byVariant ? ' · '.$rows->count().' jenis' : '' }}{{ $band['serial'] ? ' · per SN' : '' }}</span>
                        </span>
                        <span class="text-right text-base leading-tight font-bold text-slate-900">{{ number_format((int) $band['row']->total, 0, ',', '.') }}</span>
                        <i data-lucide="chevron-right" class="h-4 w-4 shrink-0 text-slate-300 transition group-hover:text-indigo-500"></i>
                    </a>
                    <ul class="flex-1 divide-y divide-slate-100 border-t border-slate-100 text-sm">
                        @foreach ($rows as $index => $row)
                            <li @if ($index >= $limit) x-show="more" x-cloak @endif>
                                <a href="{{ $row['url'] }}" class="flex items-center gap-2 px-3 py-1.5 transition hover:bg-indigo-50/60">
                                    <span class="min-w-0 flex-1">
                                        <span class="block truncate font-medium text-slate-800" title="{{ $row['name'] }}">{{ $row['name'] }}</span>
                                        @if ($row['sub'] !== '')
                                            <span class="block truncate text-[11px] text-slate-500">{{ $row['sub'] }}</span>
                                        @endif
                                    </span>
                                    <span class="shrink-0 text-right {{ $row['low'] ? 'text-rose-600' : 'text-slate-900' }}">
                                        <span class="font-semibold">{{ number_format($row['quantity'], 0, ',', '.') }}</span>
                                        <span class="text-[11px] text-slate-500">{{ $row['unit'] }}</span>
                                        @if ($row['low'])
                                            <span class="block text-[10px] leading-none font-medium">menipis</span>
                                        @endif
                                    </span>
                                </a>
                            </li>
                        @endforeach
                    </ul>
                    @if ($rows->count() > $limit)
                        <button type="button" @click="more = ! more" class="border-t border-slate-100 py-1.5 text-xs font-semibold text-indigo-700 hover:bg-indigo-50/60"
                            x-text="more ? 'Sembunyikan' : @js('+ '.($rows->count() - $limit).' lainnya')"></button>
                    @endif
                </div>
            @empty
                <p class="col-span-full py-8 text-center text-slate-400">Belum ada stok</p>
            @endforelse
        </div>
        </div>
    @else
    {{-- Category chips: only categories that hold something here, plus the one being filtered. --}}
    <div class="flex gap-2 overflow-x-auto border-b border-slate-100 px-5 py-3 text-xs">
        @php
            $chip = fn (bool $on) => $on ? 'border-indigo-600 bg-indigo-600 text-white' : 'border-slate-200 bg-white text-slate-600 hover:border-indigo-300 hover:text-indigo-700';
        @endphp
        <a href="{{ request()->fullUrlWithQuery(['kategori' => null, 'stok' => null]) }}" class="inline-flex shrink-0 items-center gap-1.5 rounded-full border px-3 py-1 font-semibold {{ $chip($categoryFilter === '') }}">
            <i data-lucide="layers" class="h-3.5 w-3.5"></i>Semua <span class="opacity-70">{{ $summary['kinds'] }}</span>
        </a>
        @foreach ($categories as $category)
            @php
                $row = $byCategory[$category->id] ?? null;
            @endphp
            @continue(! $row && $categoryFilter !== (string) $category->id)
            <a href="{{ request()->fullUrlWithQuery(['kategori' => $category->id, 'stok' => null]) }}" class="inline-flex shrink-0 items-center gap-1.5 rounded-full border px-3 py-1 font-semibold {{ $chip($categoryFilter === (string) $category->id) }}">
                <i data-lucide="{{ $category->icon }}" class="h-3.5 w-3.5"></i>{{ $category->name }} <span class="opacity-70">{{ $row->kinds ?? 0 }}</span>
            </a>
        @endforeach
        @if (isset($byCategory['none']) || $categoryFilter === 'none')
            <a href="{{ request()->fullUrlWithQuery(['kategori' => 'none', 'stok' => null]) }}" class="inline-flex shrink-0 items-center gap-1.5 rounded-full border px-3 py-1 font-semibold {{ $chip($categoryFilter === 'none') }}">
                Tanpa kategori <span class="opacity-70">{{ $byCategory['none']->kinds ?? 0 }}</span>
            </a>
        @endif
    </div>

    <div class="overflow-x-auto">
        <table class="min-w-full divide-y divide-slate-200 text-sm">
            <thead class="bg-slate-50 text-left text-xs font-semibold text-slate-500 uppercase">
                <tr>
                    <th class="px-5 py-3">Barang</th>
                    <th class="hidden px-4 py-3 md:table-cell">Kategori</th>
                    <th class="px-5 py-3 text-right">Stok</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
                @forelse ($stocks as $stock)
                    @include('warehouses.partials.stock-row')
                @empty
                    <tr>
                        <td colspan="3" class="px-5 py-10 text-center text-slate-400">
                            <i data-lucide="package-open" class="mx-auto mb-2 h-8 w-8 text-slate-300"></i>
                            {{ $search !== '' || $categoryFilter !== '' ? 'Tidak ada barang yang cocok' : 'Belum ada stok' }}
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if ($stocks->hasPages())
        <div class="border-t border-slate-100 p-4">{{ $stocks->links() }}</div>
    @endif
    @endif
</section>
