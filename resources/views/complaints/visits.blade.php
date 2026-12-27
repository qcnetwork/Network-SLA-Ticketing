<x-layouts.app title="List Visit Teknisi">
    <div class="mb-6">
        <a href="{{ route('complaints.index') }}" class="mb-2 inline-flex items-center gap-1 text-sm text-slate-500 hover:text-indigo-600"><i data-lucide="arrow-left" class="h-4 w-4"></i>Tiket Komplain</a>
        <h1 class="flex items-center gap-2 text-2xl font-bold text-slate-900"><i data-lucide="clipboard-list" class="h-6 w-6 text-indigo-600"></i>List Visit Teknisi</h1>
        <p class="text-sm text-slate-500">Semua yang perlu dikunjungi teknisi, urut dari yang paling lama. Tiket Pending dipisah di bawah. Salin lalu kirim ke grup teknisi.</p>
    </div>

    @if ($entries->isEmpty())
        <div class="card p-10 text-center text-sm text-slate-500">Belum ada tiket yang perlu dikunjungi teknisi.</div>
    @else
        <div class="grid gap-6 lg:grid-cols-2" x-data="visitList(@js($entries), @js($heading))">
            <section class="card self-start p-5">
                <h2 class="font-semibold">Pilih yang masuk list <span class="text-sm font-normal text-slate-500">(<span x-text="selected.length">{{ $entries->count() }}</span> dari {{ $entries->count() }})</span></h2>
                <div class="my-3 flex flex-wrap gap-2">
                    @foreach ($groups as $group)
                        <button type="button" @click="toggleGroup('{{ $group->value }}')" :aria-pressed="hasGroup('{{ $group->value }}')"
                            :class="hasGroup('{{ $group->value }}') || 'opacity-40'" class="badge {{ $group->badgeClasses() }}">
                            <i data-lucide="{{ $group->icon() }}" class="h-3.5 w-3.5"></i>{{ $group->label() }} ({{ $entries->where('group', $group->value)->count() }})
                        </button>
                    @endforeach
                </div>
                @foreach ($entries->groupBy(fn ($entry) => $entry['group'] === 'PENDING' ? 'pending' : 'visit') as $section => $sectionEntries)
                @if ($section === 'pending')
                    <h3 class="mt-4 flex items-center gap-2 rounded-lg bg-indigo-50 px-3 py-2 text-sm font-semibold text-indigo-800"><i data-lucide="pause-circle" class="h-4 w-4"></i>Pending ({{ $sectionEntries->count() }})</h3>
                @endif
                <ul class="divide-y divide-slate-100">
                    @foreach ($sectionEntries as $entry)
                        <li class="flex items-start gap-3 py-3">
                            <input type="checkbox" id="{{ $entry['key'] }}" value="{{ $entry['key'] }}" x-model="selected" class="mt-1 rounded border-slate-300 text-indigo-600">
                            <label for="{{ $entry['key'] }}" class="min-w-0 flex-1 cursor-pointer text-sm break-words whitespace-pre-line text-slate-700">{{ $entry['text'] }}</label>
                            <a href="{{ $entry['url'] }}" class="shrink-0 text-xs font-medium text-indigo-600 hover:underline" aria-label="Buka {{ $entry['title'] }}">Buka</a>
                        </li>
                    @endforeach
                </ul>
                @endforeach
            </section>

            <section class="card space-y-3 self-start p-5 lg:sticky lg:top-20">
                <div>
                    <label for="visit_text" class="font-semibold">Teks siap kirim</label>
                    <p class="text-xs text-slate-500">Boleh diedit dulu. Editan tidak disimpan dan ditulis ulang kalau pilihan diubah.</p>
                </div>
                <textarea id="visit_text" x-ref="text" x-model="text" rows="22" class="input"></textarea>
                <div class="flex flex-wrap gap-2">
                    <button type="button" @click="copy()" :disabled="selected.length === 0" class="btn-primary flex-1">
                        <i data-lucide="clipboard-check" class="h-4 w-4"></i><span x-text="copied ? 'Tersalin' : 'Salin List'">Salin List</span>
                    </button>
                    <button type="button" x-show="canShare" x-cloak @click="share()" :disabled="selected.length === 0" class="btn-secondary flex-1">
                        <i data-lucide="share-2" class="h-4 w-4"></i>Bagikan
                    </button>
                </div>
                <p x-show="failed" x-cloak class="text-xs text-rose-600">Gagal menyalin otomatis. Teksnya sudah diblok, tekan Ctrl+C.</p>
            </section>
        </div>
    @endif
</x-layouts.app>
