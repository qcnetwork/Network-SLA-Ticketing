<x-layouts.app title="Toko Asal">
    @include('warehouses.partials.nav')
    <div class="mb-6 flex items-center gap-3">
        <span class="grid h-12 w-12 shrink-0 place-items-center rounded-2xl bg-violet-600 text-white shadow-sm"><i data-lucide="store" class="h-6 w-6"></i></span>
        <div>
            <h1 class="text-2xl font-bold text-slate-900">Toko Asal</h1>
            <p class="text-sm text-slate-500">Toko tempat membeli barang ber-SN. Dipilih saat scan barang masuk dan tetap tercatat di tiap SN walau sudah dipasang di pelanggan, jadi aman saat retur ke toko.</p>
        </div>
    </div>

    <div class="grid gap-6 lg:grid-cols-3">
        <section class="card h-fit p-5">
            <h2 class="mb-4 flex items-center gap-2 font-semibold text-slate-800"><i data-lucide="plus-circle" class="h-4 w-4 text-violet-600"></i>Tambah Toko</h2>
            <form method="POST" action="{{ route('suppliers.store') }}" class="space-y-3">
                @csrf
                <div>
                    <label class="label" for="name">Nama toko</label>
                    <input id="name" name="name" value="{{ old('name') }}" class="input" required maxlength="100" placeholder="mis. Toko Sinar Jaya">
                    <x-field-error name="name" />
                </div>
                <div>
                    <label class="label" for="phone">No. WA <span class="font-normal text-slate-400">(opsional)</span></label>
                    <input id="phone" name="phone" value="{{ old('phone') }}" class="input" maxlength="30" inputmode="tel">
                </div>
                <div>
                    <label class="label" for="address">Alamat <span class="font-normal text-slate-400">(opsional)</span></label>
                    <input id="address" name="address" value="{{ old('address') }}" class="input" maxlength="255">
                </div>
                <div>
                    <label class="label" for="supplier_notes">Catatan <span class="font-normal text-slate-400">(opsional)</span></label>
                    <input id="supplier_notes" name="notes" value="{{ old('notes') }}" class="input" maxlength="255" placeholder="mis. garansi 1 tahun, retur max 7 hari">
                </div>
                <button class="btn-primary w-full"><i data-lucide="save" class="h-4 w-4"></i>Simpan Toko</button>
            </form>
        </section>

        <section class="space-y-3 lg:col-span-2">
            @forelse ($suppliers as $supplier)
                <div x-data="{ edit: false }" @class(['card p-4', 'opacity-60' => ! $supplier->active])>
                    <div x-show="! edit" class="flex flex-wrap items-start justify-between gap-3">
                        <div class="min-w-0">
                            <p class="flex items-center gap-2 font-semibold text-slate-800">
                                {{ $supplier->name }}
                                @unless ($supplier->active)
                                    <span class="badge border-slate-300 bg-slate-100 text-slate-600">Nonaktif</span>
                                @endunless
                            </p>
                            <p class="text-xs text-slate-500">{{ collect([$supplier->phone, $supplier->address])->filter()->implode(' · ') ?: 'Belum ada kontak' }}</p>
                            @if ($supplier->notes)
                                <p class="text-xs text-slate-400">{{ $supplier->notes }}</p>
                            @endif
                        </div>
                        <div class="flex items-center gap-4 text-right text-xs">
                            <a href="{{ route('tracking.index', ['toko' => $supplier->id]) }}" class="hover:underline">
                                <span class="block text-sm font-bold text-slate-900">{{ number_format($supplier->serial_units_count, 0, ',', '.') }} unit</span>
                                <span class="text-slate-500">{{ number_format($supplier->idle_count, 0, ',', '.') }} masih di gudang</span>
                            </a>
                            <button type="button" @click="edit = true" class="btn-secondary px-2 py-1 text-xs"><i data-lucide="pencil" class="h-3.5 w-3.5"></i>Ubah</button>
                        </div>
                    </div>

                    <form x-show="edit" x-cloak method="POST" action="{{ route('suppliers.update', $supplier) }}" class="grid gap-3 sm:grid-cols-2">
                        @csrf
                        @method('PUT')
                        <input name="name" value="{{ $supplier->name }}" class="input" required maxlength="100" placeholder="Nama toko">
                        <input name="phone" value="{{ $supplier->phone }}" class="input" maxlength="30" placeholder="No. WA">
                        <input name="address" value="{{ $supplier->address }}" class="input" maxlength="255" placeholder="Alamat">
                        <input name="notes" value="{{ $supplier->notes }}" class="input" maxlength="255" placeholder="Catatan">
                        <label class="flex items-center gap-2 text-sm text-slate-700"><input type="checkbox" name="active" value="1" @checked($supplier->active) class="rounded border-slate-300">Aktif (muncul di pilihan saat barang masuk)</label>
                        <div class="flex justify-end gap-2">
                            <button type="button" @click="edit = false" class="btn-secondary">Batal</button>
                            <button class="btn-primary"><i data-lucide="save" class="h-4 w-4"></i>Simpan</button>
                        </div>
                    </form>
                </div>
            @empty
                <div class="card px-5 py-12 text-center text-sm text-slate-400">Belum ada toko. Tambahkan di form sebelah kiri, atau langsung saat scan barang masuk.</div>
            @endforelse

            @if ($withoutSupplier)
                <a href="{{ route('tracking.index', ['toko' => 'tanpa']) }}" class="card flex items-center justify-between gap-3 border-dashed p-4 text-sm text-slate-600 hover:border-violet-300">
                    <span><b>{{ number_format($withoutSupplier, 0, ',', '.') }} unit</b> belum ada toko asalnya (tercatat sebelum fitur ini). Toko bisa diisi dari halaman detail SN.</span>
                    <i data-lucide="chevron-right" class="h-4 w-4 shrink-0"></i>
                </a>
            @endif
        </section>
    </div>
</x-layouts.app>
