{{-- One action's fields, for adding ($action null) or editing. Materials post as materials[n][ref, quantity], ref being
     item:CODE for one item or category:ID for any item of a category, picked by the technician. --}}
@php
    $key = $action?->id ?? 'new';
    $chosen = old('_form') === (string) $key ? old('ticket_categories', []) : ($action?->ticket_categories ?? []);
    $lines = old('_form') === (string) $key
        ? array_values(old('materials', []))
        : collect($action?->materials ?? [])->map(fn ($line) => ['ref' => "{$line['type']}:{$line['ref']}", 'quantity' => $line['quantity']])->all();
@endphp
<input type="hidden" name="_form" value="{{ $key }}">
<div class="grid gap-3 {{ $action ? 'sm:grid-cols-[1fr_7rem]' : '' }}">
    <div>
        <label class="label" for="name_{{ $key }}">Nama tindakan</label>
        <input id="name_{{ $key }}" name="name" value="{{ old('_form') === (string) $key ? old('name') : $action?->name }}" class="input" required maxlength="100" placeholder="Contoh: Ganti splitter ODP">
    </div>
    @if ($action)
        <div>
            <label class="label" for="sort_{{ $key }}">Urutan</label>
            <input id="sort_{{ $key }}" name="sort_order" type="number" min="0" value="{{ $action->sort_order }}" class="input" required>
        </div>
    @endif
</div>

<div x-data="{ open: false }">
    <span class="label">Disarankan untuk kategori kendala</span>
    <p class="mb-2 text-xs text-slate-500">Muncul paling atas di laporan tiket dengan kategori ini. Tanpa kategori, tindakan tetap ada di bagian "Tindakan lain".</p>
    <button type="button" @click="open = ! open" class="btn-secondary w-full justify-between text-xs">
        <span>{{ count($chosen) }} kategori dipilih</span><i data-lucide="chevron-down" class="h-3.5 w-3.5"></i>
    </button>
    <div x-show="open" x-cloak class="mt-2 grid max-h-64 gap-1 overflow-y-auto rounded-lg border border-slate-200 p-2 sm:grid-cols-2">
        @foreach ($ticketCategories as $category)
            <label class="flex items-center gap-2 rounded px-2 py-1 text-sm text-slate-700 hover:bg-slate-50">
                <input type="checkbox" name="ticket_categories[]" value="{{ $category }}" @checked(in_array($category, $chosen, true)) class="rounded border-slate-300 text-indigo-600">{{ $category }}
            </label>
        @endforeach
    </div>
</div>

<div x-data="{ lines: @js($lines), next: 1 }">
    <span class="label">Material yang otomatis ditambahkan</span>
    <p class="mb-2 text-xs text-slate-500">Diambil dari stok teknisi. Pilih kategori jika modelnya beda-beda (mis. Modem / ONT), teknisi memilih barang & SN-nya saat lapor.</p>
    <div class="space-y-2">
        <template x-for="(line, index) in lines" :key="index">
            <div class="grid grid-cols-[1fr_4.5rem_auto] gap-2">
                <select :name="`materials[${index}][ref]`" x-model="line.ref" class="input text-sm" required>
                    <option value="">Pilih barang</option>
                    <optgroup label="Satu kategori (teknisi pilih barangnya)">
                        @foreach ($itemCategories as $category)
                            <option value="category:{{ $category->id }}">Semua {{ $category->name }}</option>
                        @endforeach
                    </optgroup>
                    @foreach ($items->groupBy(fn ($item) => $itemCategories->firstWhere('id', $item->item_category_id)?->name ?? 'Tanpa kategori')->sortKeys() as $group => $groupItems)
                        <optgroup label="{{ $group }}">
                            @foreach ($groupItems as $item)
                                <option value="item:{{ $item->code }}">{{ $item->name }} ({{ $item->code }})</option>
                            @endforeach
                        </optgroup>
                    @endforeach
                </select>
                <input :name="`materials[${index}][quantity]`" x-model="line.quantity" type="number" min="1" max="1000" class="input text-sm" title="Jumlah" required>
                <button type="button" @click="lines.splice(index, 1)" class="btn-secondary px-2 text-xs" title="Hapus">&times;</button>
            </div>
        </template>
    </div>
    <button type="button" x-show="lines.length < 5" @click="lines.push({ ref: '', quantity: 1 })" class="mt-2 w-full rounded-md border border-dashed border-slate-300 py-1.5 text-xs font-medium text-indigo-700 hover:bg-slate-50">+ Tambah material</button>
    <x-field-error name="materials" />
</div>

<label class="flex items-start gap-2 text-sm text-slate-700">
    <input type="hidden" name="replaces_device" value="0">
    <input type="checkbox" name="replaces_device" value="1" @checked(old('_form') === (string) $key ? old('replaces_device') : $action?->replaces_device) class="mt-0.5 rounded border-slate-300 text-indigo-600">
    <span>Mengganti alat pelanggan<span class="block text-xs text-slate-500">Laporan otomatis menanyakan alat lama yang dicabut (wajib diserahkan ke Gudang).</span></span>
</label>
@if ($action)
    <label class="flex items-center gap-2 text-sm text-slate-700">
        <input type="hidden" name="active" value="0">
        <input type="checkbox" name="active" value="1" @checked($action->active) class="rounded border-slate-300 text-indigo-600"> Aktif (muncul di laporan)
    </label>
@endif
