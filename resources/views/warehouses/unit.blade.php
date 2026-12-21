{{-- One SN's whole story: what it is, where it is now, and every step from the sheet and from the app. --}}
@php
    $destination = $unit->destination();
    $item = $unit->item;
@endphp
<x-layouts.app :title="'SN '.$unit->serial_number">
    @include('warehouses.partials.nav')
    <a href="{{ url()->previous() !== url()->current() ? url()->previous() : route('tracking.index') }}" class="mb-4 inline-flex items-center gap-1 text-sm text-slate-500 hover:text-indigo-700">
        <i data-lucide="arrow-left" class="h-4 w-4"></i>Kembali
    </a>

    <section class="card mb-6 p-5">
        <h2 class="mb-3 flex items-center gap-2 font-semibold text-slate-800"><i data-lucide="route" class="h-4 w-4"></i>Perjalanan Unit</h2>
        @include('warehouses.partials.journey', ['nodes' => $journey])
    </section>

    <div class="grid gap-6 lg:grid-cols-3">
        <section class="card space-y-4 p-5">
            <div>
                <p class="text-xs font-semibold tracking-wide text-slate-500 uppercase">Serial Number</p>
                <p class="font-mono text-xl font-bold break-all text-slate-900">{{ $unit->serial_number }}</p>
                @if ($unit->mac)
                    <p class="font-mono text-sm text-slate-500">MAC {{ $unit->formattedMac() }}</p>
                @endif
            </div>
            <dl class="space-y-3 text-sm">
                <div>
                    <dt class="text-xs text-slate-500">Barang</dt>
                    <dd class="font-medium text-slate-800">{{ $item->name }}</dd>
                    <dd class="text-xs text-slate-500">
                        <span class="font-mono">{{ $item->code }}</span>
                        {{ collect([$item->category?->name, $item->variant, $item->brand])->filter()->map(fn ($part) => ' · '.$part)->implode('') }}
                    </dd>
                </div>
                {{-- Where it was bought: kept for good, so a faulty unit goes back to the right shop. --}}
                <div x-data="{ edit: @js($errors->has('supplier') || $errors->has('supplier_name')) }">
                    <dt class="flex items-center justify-between text-xs text-slate-500">
                        Toko asal
                        <button type="button" x-show="! edit" @click="edit = true" class="font-semibold text-indigo-700 hover:underline">{{ $unit->supplier ? 'Ubah' : 'Isi' }}</button>
                    </dt>
                    <dd x-show="! edit">
                        @if ($unit->supplier)
                            <a href="{{ route('tracking.index', ['toko' => $unit->supplier_id]) }}" class="inline-flex items-center gap-1 font-medium text-violet-700 hover:underline"><i data-lucide="store" class="h-3.5 w-3.5"></i>{{ $unit->supplier->name }}</a>
                            @if ($unit->supplier->phone)
                                <span class="text-xs text-slate-500">· {{ $unit->supplier->phone }}</span>
                            @endif
                        @else
                            <span class="text-slate-400">Belum dicatat</span>
                        @endif
                        @if ($unit->purchase_note)
                            <span class="block text-xs text-slate-500">{{ $unit->purchase_note }}</span>
                        @endif
                        @if ($unit->received_at && ! $unit->imported_at)
                            <span class="block text-xs text-slate-400">Masuk {{ $unit->received_at->format('d/m/Y') }}</span>
                        @endif
                    </dd>
                    <form x-show="edit" x-cloak method="POST" action="{{ route('tracking.unit-supplier', $unit) }}" class="mt-1 space-y-2 rounded-lg border border-indigo-200 p-2">
                        @csrf
                        @method('PUT')
                        @include('warehouses.partials.supplier-picker', ['label' => 'Toko', 'id' => 'unit_supplier', 'selected' => $unit->supplier_id, 'hint' => false, 'old' => $errors->has('supplier') || $errors->has('supplier_name')])
                        <input name="purchase_note" value="{{ old('purchase_note', $unit->purchase_note) }}" class="input text-sm" maxlength="255" placeholder="Catatan batch (opsional), mis. nota 0123">
                        <div class="flex justify-end gap-2">
                            <button type="button" @click="edit = false" class="btn-secondary px-2 py-1 text-xs">Batal</button>
                            <button class="btn-primary px-2 py-1 text-xs"><i data-lucide="save" class="h-3 w-3"></i>Simpan</button>
                        </div>
                    </form>
                </div>
                <div>
                    <dt class="text-xs text-slate-500">Posisi sekarang</dt>
                    <dd>
                        @if ($destination === null)
                            <span class="badge border-emerald-300 bg-emerald-50 text-emerald-700">Idle · {{ $unit->warehouse->isMain() ? 'Gudang Utama' : 'dipegang teknisi' }}</span>
                            <a href="{{ route('warehouses.show', $unit->warehouse) }}" class="mt-1 block font-medium text-slate-800 hover:text-indigo-700 hover:underline">{{ $unit->warehouse->name }}</a>
                            @if ($idleSince)
                                <span class="text-xs {{ $idleDays >= 90 ? 'font-semibold text-rose-600' : ($idleDays >= 30 ? 'font-semibold text-amber-600' : 'text-slate-500') }}">
                                    Di sini sejak {{ $idleSince->format('d/m/Y') }} · idle {{ $idleDays }} hari
                                </span>
                            @endif
                        @elseif ($parked)
                            <span class="badge border-rose-300 bg-rose-50 text-rose-700">Rusak · dianggurkan di gudang</span>
                        @else
                            <span class="badge border-amber-300 bg-amber-50 text-amber-700">Terpakai · {{ App\Models\SerialUnit::DESTINATIONS[$destination] }}</span>
                            <span class="mt-1 block font-medium text-slate-800">
                                @if ($unit->ticket)
                                    <a href="{{ route('tickets.show', $unit->ticket) }}" class="text-indigo-700 hover:underline">{{ $unit->placeName() }}</a>
                                @else
                                    {{ $unit->placeName() }}
                                @endif
                            </span>
                        @endif
                    </dd>
                </div>
                @if ($unit->holder_name)
                    <div>
                        <dt class="text-xs text-slate-500">Teknisi / pemegang terakhir</dt>
                        <dd class="text-slate-800">{{ $unit->holder_name }}{{ $unit->taken_at ? ' · diambil '.$unit->taken_at->format('d/m/Y') : '' }}</dd>
                    </div>
                @endif
                @if ($unit->install_status || $unit->replaced_device)
                    <div>
                        <dt class="text-xs text-slate-500">Pemasangan</dt>
                        <dd class="text-slate-800">{{ $unit->install_status ?? '-' }}</dd>
                        @if ($unit->replaced_device)
                            <dd class="text-xs text-slate-500">Menggantikan {{ $unit->replaced_device }}</dd>
                        @endif
                    </div>
                @endif
                @if ($unit->notes)
                    <div>
                        <dt class="text-xs text-slate-500">Keterangan</dt>
                        <dd class="text-slate-700">{{ $unit->notes }}</dd>
                    </div>
                @endif
            </dl>

            @if ($parked)
                <a href="{{ route('removed-devices.index', ['status' => App\Enums\RemovedDeviceStatus::RUSAK->value, 'q' => $unit->serial_number]) }}"
                    class="block rounded-lg border border-rose-200 bg-rose-50 p-3 text-sm text-rose-800 hover:bg-rose-100">
                    <span class="font-semibold">Rusak (dianggurkan)</span> sejak {{ $parked->checked_at?->format('d/m/Y') }}{{ $parked->check_notes ? ': '.$parked->check_notes : '' }}
                    <span class="mt-1 block text-xs font-semibold text-rose-700">Perbaiki atau buang di Alat Cabutan →</span>
                </a>
            @endif

            @if ($destination === null && $canMarkBroken)
                {{-- A unit dead before it was used: out of stock so it is not sent out, onto the parked-broken list. --}}
                <div x-data="{ open: @js($errors->has('reason') || $errors->has('serial_unit')) }" class="border-t border-slate-100 pt-4">
                    <button type="button" x-show="! open" @click="open = true" class="btn-secondary w-full text-sm text-rose-700"><i data-lucide="x-circle" class="h-4 w-4"></i>Tandai rusak</button>
                    <form x-show="open" x-cloak method="POST" action="{{ route('removed-devices.mark-broken', $unit) }}" class="space-y-2"
                        data-confirm="{{ 'Keluarkan SN '.$unit->serial_number.' dari stok '.$unit->warehouse->name.' sebagai rusak?' }}">
                        @csrf
                        <label class="label" for="broken_reason">Kerusakan</label>
                        <input id="broken_reason" name="reason" class="input text-sm" required maxlength="200" placeholder="Mis. mati total sejak baru, port PON tidak nyala">
                        <x-field-error name="reason" />
                        <x-field-error name="serial_unit" />
                        <p class="text-xs text-slate-500">Unit keluar dari stok {{ $unit->warehouse->name }} dan masuk daftar Rusak (dianggurkan). Bisa dimasukkan lagi ke stok setelah diperbaiki.</p>
                        <div class="flex gap-2">
                            <button class="btn-danger flex-1 text-sm">Keluarkan dari Stok</button>
                            <button type="button" @click="open = false" class="btn-secondary text-sm">Batal</button>
                        </div>
                    </form>
                </div>
            @endif
        </section>

        <section class="card p-5 lg:col-span-2">
            <h2 class="mb-4 flex items-center gap-2 font-semibold text-slate-800"><i data-lucide="history" class="h-4 w-4"></i>Riwayat Unit</h2>
            @if ($sheet->isEmpty() && $moves->isEmpty())
                <p class="py-6 text-center text-slate-400">Belum ada riwayat</p>
            @endif
            <ol class="relative space-y-4 border-l border-slate-200 pl-6">
                @foreach ($sheet as $event)
                    <li class="relative">
                        <span class="absolute top-0.5 -left-[2.05rem] grid h-7 w-7 place-items-center rounded-full border border-slate-300 bg-slate-50 text-slate-500"><i data-lucide="{{ $event['icon'] }}" class="h-3.5 w-3.5"></i></span>
                        <p class="text-sm font-medium text-slate-800">{{ $event['title'] }}</p>
                        @if ($event['detail'])
                            <p class="text-sm text-slate-600">{{ $event['detail'] }}</p>
                        @endif
                        <p class="text-xs text-slate-400">{{ $event['date']?->format('d/m/Y') ?? 'Tanpa tanggal' }} · data TRACKING ALAT</p>
                    </li>
                @endforeach
                @foreach ($moves as $move)
                    <li class="relative">
                        <span class="absolute top-0.5 -left-[2.05rem] grid h-7 w-7 place-items-center rounded-full border {{ $move->type->badgeClasses() }}"><i data-lucide="{{ $move->type->icon() }}" class="h-3.5 w-3.5"></i></span>
                        <p class="text-sm font-medium text-slate-800">{{ $move->type->label() }}</p>
                        <p class="text-sm text-slate-600">
                            {{ $move->fromWarehouse?->name ?? 'Pemasok' }} → {{ $move->toWarehouse?->name ?? ($move->ticket ? $move->ticket->customer_name : ($move->sale?->buyer_name ?? ($move->usage?->location ?? '-'))) }}
                            @if ($move->ticket)
                                · <a href="{{ route('tickets.show', $move->ticket) }}" class="font-mono text-indigo-700 hover:underline">{{ $move->ticket->ticket_number }}</a>
                            @endif
                        </p>
                        @if ($move->notes)
                            <p class="text-xs text-slate-500">{{ $move->notes }}</p>
                        @endif
                        <p class="text-xs text-slate-400">{{ $move->created_at->format('d/m/Y H:i') }} · {{ $move->user?->name ?? 'Sistem' }}</p>
                    </li>
                @endforeach
            </ol>
        </section>
    </div>
</x-layouts.app>
