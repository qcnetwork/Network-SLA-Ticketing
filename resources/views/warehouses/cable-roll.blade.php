{{-- One opened roll: how long it was, what is left, its note, and every piece cut off it (or put back on it). --}}
<x-layouts.app :title="'Roll '.$roll->code">
    @include('warehouses.partials.nav', ['back' => ['Kabel Roll', route('cable-rolls.index')]])
    <a href="{{ route('cable-rolls.index') }}#kabel-{{ $roll->roll_item_id }}" class="mb-4 inline-flex items-center gap-1 text-sm text-slate-500 hover:text-indigo-700">
        <i data-lucide="arrow-left" class="h-4 w-4"></i>Kabel Roll
    </a>

    <div class="grid gap-6 lg:grid-cols-3">
        <section class="card space-y-4 p-5">
            <div>
                <p class="text-xs font-semibold tracking-wide text-slate-500 uppercase">{{ $roll->is_pool ? 'Tanpa roll' : 'Roll' }}</p>
                <p class="text-xl font-bold text-slate-900 {{ $roll->is_pool ? '' : 'font-mono' }}">{{ $roll->label() }}</p>
                <p class="text-sm text-slate-500">{{ $roll->meterItem->code }} · {{ $roll->meterItem->name }}</p>
            </div>
            <dl class="grid grid-cols-2 gap-3 text-sm">
                @unless ($roll->is_pool)
                    <div>
                        <dt class="text-xs text-slate-500">Panjang awal</dt>
                        <dd class="font-semibold text-slate-800">{{ number_format($roll->length, 0, ',', '.') }} {{ $roll->meterItem->unit }}</dd>
                    </div>
                    <div>
                        <dt class="text-xs text-slate-500">Terpakai</dt>
                        <dd class="font-semibold text-slate-800">{{ number_format($roll->used(), 0, ',', '.') }} {{ $roll->meterItem->unit }}</dd>
                    </div>
                @endunless
                <div>
                    <dt class="text-xs text-slate-500">Sisa</dt>
                    <dd class="text-lg font-bold {{ $roll->remaining < 0 ? 'text-rose-600' : 'text-teal-700' }}">{{ number_format($roll->remaining, 0, ',', '.') }} {{ $roll->meterItem->unit }}</dd>
                </div>
                @if ($roll->opened_at)
                    <div>
                        <dt class="text-xs text-slate-500">Dibuka</dt>
                        <dd class="text-slate-800">{{ $roll->opened_at->format('d/m/Y H:i') }}<br><span class="text-xs text-slate-500">{{ $roll->opener?->name ?? '-' }}</span></dd>
                    </div>
                @endif
            </dl>
            @if ($roll->is_pool)
                <p class="rounded-lg bg-slate-50 p-3 text-xs text-slate-500">Kabel yang tidak berasal dari roll tertentu: sisa kabel yang diretur teknisi, adjust stok, dan stok bukaan sebelum roll dicatat. Dipakai setelah roll bukaan lain habis.</p>
            @endif
            <form method="POST" action="{{ route('cable-rolls.update', $roll) }}" class="space-y-2 border-t border-slate-100 pt-4">
                @csrf
                @method('PUT')
                <label class="label" for="roll_notes">Keterangan roll</label>
                <input id="roll_notes" name="notes" value="{{ old('notes', $roll->notes) }}" maxlength="255" class="input" placeholder="Mis. merk, toko, tanggal beli, kondisi">
                <button class="btn-secondary text-sm"><i data-lucide="save" class="h-4 w-4"></i>Simpan Keterangan</button>
            </form>
        </section>

        <section class="card p-5 lg:col-span-2">
            <h2 class="mb-4 flex items-center gap-2 font-semibold text-slate-800"><i data-lucide="history" class="h-4 w-4"></i>Riwayat Potongan</h2>
            @if ($pieces->isEmpty())
                <p class="py-6 text-center text-slate-400">Belum ada potongan</p>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead class="text-left text-xs text-slate-500 uppercase">
                            <tr><th class="py-2 pr-3">Tanggal</th><th class="py-2 pr-3 text-right">Meter</th><th class="py-2 pr-3">Ke / dari</th><th class="py-2">Keterangan</th></tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            @foreach ($pieces as $piece)
                                @php($movement = $piece->movement)
                                <tr>
                                    <td class="py-2 pr-3 whitespace-nowrap text-slate-600">{{ $piece->created_at->format('d/m/Y H:i') }}</td>
                                    <td class="py-2 pr-3 text-right font-semibold whitespace-nowrap {{ $piece->quantity < 0 ? 'text-rose-600' : 'text-emerald-600' }}">{{ $piece->quantity > 0 ? '+' : '' }}{{ number_format($piece->quantity, 0, ',', '.') }}</td>
                                    <td class="py-2 pr-3">
                                        @if ($movement)
                                            <span class="badge {{ $movement->type->badgeClasses() }}">{{ $movement->type->label() }}</span>
                                            <span class="text-slate-700">
                                                @if ($piece->quantity < 0)
                                                    {{ $movement->toWarehouse?->user?->name ?? $movement->toWarehouse?->name ?? ($movement->ticket?->customer_name ?? '-') }}
                                                @else
                                                    {{ $movement->fromWarehouse?->name ?? 'Gudang Utama' }}
                                                @endif
                                            </span>
                                            @if ($movement->ticket)
                                                · <a href="{{ route('tickets.show', $movement->ticket) }}" class="font-mono text-xs text-indigo-700 hover:underline">{{ $movement->ticket->ticket_number }}</a>
                                            @endif
                                        @else
                                            <span class="text-slate-500">-</span>
                                        @endif
                                    </td>
                                    <td class="py-2 text-xs text-slate-500">
                                        {{ collect([$piece->notes, $movement?->notes, $movement?->takenBy ? 'diambil '.$movement->takenBy->name : null, $piece->user?->name])->filter()->implode(' · ') }}
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="mt-4">{{ $pieces->links() }}</div>
            @endif
        </section>
    </div>
</x-layouts.app>
