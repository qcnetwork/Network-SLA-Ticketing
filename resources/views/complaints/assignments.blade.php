<x-layouts.app title="Pembagian Teknisi">
    <div class="mb-6 flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
        <div>
        <a href="{{ route('complaints.index') }}" class="mb-2 inline-flex items-center gap-1 text-sm text-slate-500 hover:text-indigo-600"><i data-lucide="arrow-left" class="h-4 w-4"></i>Tiket Komplain</a>
        <h1 class="flex items-center gap-2 text-2xl font-bold text-slate-900"><i data-lucide="users" class="h-6 w-6 text-indigo-600"></i>Pembagian Teknisi</h1>
        <p class="text-sm text-slate-500">Pekerjaan yang sudah ditugaskan, dikelompokkan per tim. Salin lalu kirim ke grup teknisi.</p>
        </div>
        @if (auth()->user()->hasRole(App\Enums\Role::HELPDESK, App\Enums\Role::SPV))
            <a href="{{ route('complaints.teams') }}" class="btn-primary"><i data-lucide="columns-3" class="h-4 w-4"></i>Atur Tim & Bagi Tiket</a>
        @endif
    </div>

    @if ($waiting > 0)
        <div class="mb-6 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
            <span class="font-semibold">{{ $waiting }} tiket masih di antrian dan belum dibagi.</span> Bagikan ke tim lewat Atur Tim & Bagi Tiket supaya masuk ke sini.
        </div>
    @endif

    <div class="grid gap-6 lg:grid-cols-2" x-data="workAssignment(@js(['crews' => $crews, 'idle' => $idle, 'notice' => $notice, 'notes' => $notes, 'date' => now()->toDateString()]))">
        <div class="space-y-4">
            <section class="card flex flex-wrap items-end gap-4 p-5">
                <div>
                    <label class="label" for="assignment_date">Tanggal pekerjaan</label>
                    <input type="date" id="assignment_date" x-model="date" class="input">
                </div>
                <label class="flex items-center gap-2 py-2 text-sm text-slate-700">
                    <input type="checkbox" x-model="numbers" class="rounded border-slate-300 text-indigo-600"> Nomor TIKET sesuai List Visit
                </label>
            </section>

            @forelse ($crews as $index => $crew)
                <section class="card p-5">
                    <label class="label" for="crew_{{ $index }}">Nama tim</label>
                    <input id="crew_{{ $index }}" x-model="crews[{{ $index }}].title" class="input font-semibold" maxlength="200">
                    <p class="mt-1 text-xs text-slate-500">Ubahan di sini hanya untuk teks ini. Supaya tersimpan, isi nama tim di Atur Tim.</p>
                    @foreach (['jobs' => null, 'installations' => 'PSB'] as $part => $label)
                        @if ($crew[$part])
                            @if ($label)
                                <h3 class="mt-3 text-sm font-semibold text-indigo-800">{{ $label }}</h3>
                            @endif
                            <ul class="divide-y divide-slate-100">
                                @foreach ($crew[$part] as $job)
                                    <li class="flex items-start gap-3 py-3">
                                        <input type="checkbox" id="{{ $job['key'] }}" value="{{ $job['key'] }}" x-model="selected" class="mt-1 rounded border-slate-300 text-indigo-600">
                                        <label for="{{ $job['key'] }}" class="min-w-0 flex-1 cursor-pointer text-sm break-words whitespace-pre-line text-slate-700">{{ $job['started'] ? '🔄 ' : '' }}{{ $job['text'] }}</label>
                                        <a href="{{ $job['url'] }}" class="shrink-0 text-xs font-medium text-indigo-600 hover:underline">Buka</a>
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    @endforeach
                </section>
            @empty
                <div class="card p-10 text-center text-sm text-slate-500">Belum ada pekerjaan yang ditugaskan ke teknisi.</div>
            @endforelse

            @if ($idle->isNotEmpty())
                <section class="card p-5">
                    <h2 class="font-semibold">Teknisi yang tidak berangkat</h2>
                    <p class="mb-3 text-xs text-slate-500">Otomatis berisi teknisi yang belum dapat tugas. Hapus centang kalau tetap berangkat.</p>
                    <div class="flex flex-wrap gap-x-4 gap-y-2">
                        @foreach ($idle as $name)
                            <label class="flex items-center gap-2 text-sm text-slate-700"><input type="checkbox" value="{{ $name }}" x-model="absent" class="rounded border-slate-300 text-indigo-600">{{ $name }}</label>
                        @endforeach
                    </div>
                </section>
            @endif

            <form method="POST" action="{{ route('complaints.assignments.notes') }}" class="card space-y-3 p-5">
                @csrf
                @method('PUT')
                <div>
                    <label class="label" for="notice">Note di atas</label>
                    <input id="notice" name="notice" x-model="notice" class="input" maxlength="500">
                    <x-field-error name="notice" />
                </div>
                <div>
                    <label class="label" for="notes">Note di bawah</label>
                    <textarea id="notes" name="notes" x-model="notes" rows="4" class="input" maxlength="2000"></textarea>
                    <x-field-error name="notes" />
                </div>
                <button class="btn-secondary"><i data-lucide="save" class="h-4 w-4"></i>Simpan Note untuk besok</button>
            </form>
        </div>

        @include('complaints.partials.text-output')
    </div>
</x-layouts.app>
