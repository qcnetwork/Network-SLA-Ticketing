<x-layouts.app title="Tindakan Perbaikan">
    <div class="mx-auto max-w-3xl space-y-6">
        <div>
            <a href="{{ route('settings.edit') }}" class="mb-4 inline-flex items-center gap-1 text-sm text-slate-500 hover:text-indigo-700">
                <i data-lucide="arrow-left" class="h-4 w-4"></i>Kembali ke Pengaturan
            </a>
            <h1 class="text-2xl font-bold text-slate-900">Tindakan Perbaikan</h1>
            <p class="text-sm text-slate-500">Pilihan yang diketuk teknisi di laporan perbaikan, menggantikan mengetik tindakan. Tindakan bisa otomatis menambah material dari stok teknisi dan menanyakan alat yang dicabut.</p>
        </div>

        <x-field-error name="action" />

        <form method="POST" action="{{ route('repair-actions.store') }}" class="card space-y-4 p-5" x-data="{ adding: @js(old('_form') === 'new') }">
            @csrf
            <div class="flex items-center justify-between gap-3">
                <h2 class="font-semibold text-slate-800">Tindakan baru</h2>
                <button type="button" x-show="! adding" @click="adding = true" class="btn-primary"><i data-lucide="plus" class="h-4 w-4"></i>Tambah</button>
            </div>
            <div x-show="adding" x-cloak class="space-y-4">
                @include('repair-actions.form', ['action' => null])
                <div class="flex justify-end gap-2">
                    <button type="button" @click="adding = false" class="btn-secondary">Batal</button>
                    <button class="btn-primary"><i data-lucide="save" class="h-4 w-4"></i>Simpan</button>
                </div>
            </div>
        </form>

        <div class="card divide-y divide-slate-100">
            @forelse ($actions as $action)
                @php($used = $counts[$action->id] ?? 0)
                <div class="p-4" x-data="{ editing: @js(old('_form') === (string) $action->id) }">
                    <div class="flex flex-wrap items-start justify-between gap-3" x-show="! editing">
                        <div class="min-w-0 flex-1 space-y-1.5">
                            <div class="flex flex-wrap items-center gap-2">
                                <span @class(['font-medium', 'text-slate-800' => $action->active, 'text-slate-400 line-through' => ! $action->active])>{{ $action->name }}</span>
                                @if ($action->replaces_device)
                                    <span class="badge border-amber-300 bg-amber-50 text-amber-800">Ganti alat</span>
                                @endif
                                @unless ($action->active)
                                    <span class="badge border-slate-300 bg-slate-100 text-slate-500">Nonaktif</span>
                                @endunless
                            </div>
                            @if ($action->materials)
                                <div class="flex flex-wrap items-center gap-1 text-xs text-slate-600">
                                    <i data-lucide="package" class="h-3.5 w-3.5 text-slate-400"></i>
                                    @foreach ($action->materials as $line)
                                        <span class="rounded bg-slate-100 px-1.5 py-0.5">{{ $line['quantity'] }}× {{ $materialLabels["{$line['type']}:{$line['ref']}"] ?? $line['ref'] }}</span>
                                    @endforeach
                                </div>
                            @endif
                            <div class="text-xs text-slate-500">
                                {{ $action->ticket_categories ? 'Untuk: '.implode(', ', $action->ticket_categories) : 'Tidak disarankan untuk kategori tertentu' }}
                            </div>
                            <div class="text-xs text-slate-400">Urutan {{ $action->sort_order }} · dipakai {{ $used }} tiket</div>
                        </div>
                        <div class="flex gap-2">
                            <button type="button" @click="editing = true" class="btn-secondary px-3 py-1.5 text-xs"><i data-lucide="pencil" class="h-3.5 w-3.5"></i>Ubah</button>
                            @if ($used === 0)
                                <form method="POST" action="{{ route('repair-actions.destroy', $action->id) }}" data-confirm="{{ 'Hapus tindakan '.$action->name.'?' }}">
                                    @csrf
                                    @method('DELETE')
                                    <button class="btn-danger px-3 py-1.5 text-xs"><i data-lucide="trash-2" class="h-3.5 w-3.5"></i>Hapus</button>
                                </form>
                            @endif
                        </div>
                    </div>

                    <form method="POST" action="{{ route('repair-actions.update', $action->id) }}" x-show="editing" x-cloak class="space-y-4">
                        @csrf
                        @method('PUT')
                        @include('repair-actions.form', ['action' => $action])
                        @if ($used > 0)
                            <p class="text-xs text-slate-500">Tiket lama tetap menyimpan nama tindakan saat dilaporkan.</p>
                        @endif
                        <div class="flex justify-end gap-2">
                            <button type="button" @click="editing = false" class="btn-secondary">Batal</button>
                            <button class="btn-primary"><i data-lucide="save" class="h-4 w-4"></i>Simpan</button>
                        </div>
                    </form>
                </div>
            @empty
                <p class="p-6 text-center text-sm text-slate-500">Belum ada tindakan perbaikan.</p>
            @endforelse
        </div>
    </div>
</x-layouts.app>
