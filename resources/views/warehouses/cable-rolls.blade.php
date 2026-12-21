{{-- Kabel Roll: per kind of fiber cable, the whole rolls still stacked (counted), the opened rolls with the meters
     left on each, and the forms to receive rolls, open one and cut meters for a technician. --}}
<x-layouts.app title="Kabel Roll">
    @include('warehouses.partials.nav', ['back' => ['Gudang', route('warehouses.index')]])
    <div class="mb-6 flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between" x-data>
        <div class="flex items-center gap-3">
            <span class="grid h-12 w-12 shrink-0 place-items-center rounded-2xl bg-teal-600 text-white shadow-sm"><i data-lucide="cable" class="h-6 w-6"></i></span>
            <div>
                <h1 class="text-2xl font-bold text-slate-900">Kabel Roll</h1>
                <p class="text-sm text-slate-500">Dropcore, ADSS, Fig8 dibeli per roll. Roll utuh ditumpuk, tiap roll punya SN dan panjangnya sendiri; roll yang dibuka dicatat meternya, dan teknisi menerima kabel dalam meter.</p>
            </div>
        </div>
        <button type="button" @click="$dispatch('cable-type')" class="btn-secondary shrink-0"><i data-lucide="plus" class="h-4 w-4"></i>Tambah jenis kabel</button>
    </div>

    {{-- A new kind of cable: its roll item and meter item are made and linked together. --}}
    <section x-data="{ open: @js($types->isEmpty() || $errors->hasAny(['name', 'roll_code', 'meter_code', 'category_id']) || old('_form') === 'type') }" @cable-type.window="open = ! open" x-show="open" x-cloak class="card mb-6 p-5">
        <h2 class="mb-1 font-semibold text-slate-800">Tambah jenis kabel</h2>
        <p class="mb-3 text-xs text-slate-500">Dibuat dua barang di Master Barang: satu untuk roll (stok Gudang Utama) dan satu untuk meter (yang diterima teknisi).</p>
        <form method="POST" action="{{ route('cable-rolls.store-type') }}" class="grid gap-3 sm:grid-cols-2 lg:grid-cols-6">
            @csrf
            <input type="hidden" name="_form" value="type">
            <div class="lg:col-span-2">
                <label class="label" for="type_name">Nama kabel</label>
                <input id="type_name" name="name" value="{{ old('name') }}" class="input" required maxlength="120" placeholder="Mis. ADSS 12 CORE, FIG8 24 CORE">
                <x-field-error name="name" />
            </div>
            <div>
                <label class="label" for="type_roll">Kode roll</label>
                <input id="type_roll" name="roll_code" value="{{ old('roll_code') }}" class="input font-mono" required maxlength="30" placeholder="ADS012-R">
                <x-field-error name="roll_code" />
            </div>
            <div>
                <label class="label" for="type_meter">Kode meter</label>
                <input id="type_meter" name="meter_code" value="{{ old('meter_code') }}" class="input font-mono" required maxlength="30" placeholder="ADS012-M">
                <x-field-error name="meter_code" />
            </div>
            <div>
                <label class="label" for="type_length">Panjang per roll (m)</label>
                <input id="type_length" name="length" type="number" min="1" value="{{ old('length', 1000) }}" class="input" required>
                <x-field-error name="length" />
            </div>
            <div>
                <label class="label" for="type_category">Kategori</label>
                <select id="type_category" name="category_id" class="input">
                    <option value="">Tanpa kategori</option>
                    @foreach ($categories as $category)
                        <option value="{{ $category->id }}" @selected((string) old('category_id') === (string) $category->id)>{{ $category->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="sm:col-span-2 lg:col-span-6">
                <button class="btn-primary"><i data-lucide="save" class="h-4 w-4"></i>Simpan Jenis Kabel</button>
            </div>
        </form>
    </section>

    @if ($types->isEmpty())
        <div class="card p-8 text-center text-slate-500">
            Belum ada kabel roll. Tambahkan jenis kabel di atas, atau di Master Barang atur barang roll dengan "Kirim ke teknisi sebagai" barang meter.
        </div>
    @endif

    <div class="space-y-6">
        @foreach ($types as $type)
            @php
                $roll = $type['roll'];
                $meter = $type['meter'];
                $openRolls = $type['rolls']->where('remaining', '>', 0);
                $mine = old('roll') == $roll->id;
                $units = $type['units'];
                $wholeMeters = $units->sum(fn ($unit) => $unit->length ?: $roll->send_ratio) + $type['loose'] * $roll->send_ratio;
            @endphp
            <section class="card overflow-hidden" id="kabel-{{ $roll->id }}">
                <div class="flex flex-wrap items-start justify-between gap-3 border-b border-slate-100 px-5 py-4">
                    <div>
                        <h2 class="text-lg font-semibold text-slate-900">{{ preg_replace('/\s*\(ROLL\)$/i', '', $roll->name) }}</h2>
                        <p class="text-xs text-slate-500">
                            <span class="font-mono">{{ $roll->code }}</span> roll → <span class="font-mono">{{ $meter->code }}</span> {{ $meter->unit }}
                            {{ $roll->category ? '· '.$roll->category->name : '' }}
                        </p>
                    </div>
                </div>

                <div class="grid gap-px bg-slate-100 sm:grid-cols-3">
                    <div class="bg-white px-5 py-3" x-data="{ list: false }">
                        <p class="text-xs text-slate-500">Roll utuh</p>
                        <p class="text-2xl font-bold text-slate-900">{{ $type['whole'] }} <span class="text-sm font-medium text-slate-500">roll</span></p>
                        <p class="text-xs text-slate-400">
                            {{ number_format($wholeMeters, 0, ',', '.') }} {{ $meter->unit }}{{ $type['loose'] && $roll->tracks_serial ? " · {$type['loose']} tanpa SN" : '' }}
                            @if ($units->isNotEmpty())
                                · <button type="button" @click="list = ! list" class="font-semibold text-indigo-700 hover:underline" x-text="list ? 'tutup SN' : 'lihat SN'"></button>
                            @endif
                        </p>
                        @if ($units->isNotEmpty())
                            <ul x-show="list" x-cloak class="mt-2 max-h-48 space-y-0.5 overflow-y-auto text-xs">
                                @foreach ($units as $unit)
                                    <li class="flex justify-between gap-2"><a href="{{ route('tracking.unit', $unit) }}" class="font-mono text-indigo-700 hover:underline">{{ $unit->serial_number }}</a><span class="text-slate-500">{{ number_format($unit->length ?: $roll->send_ratio, 0, ',', '.') }} {{ $meter->unit }}</span></li>
                                @endforeach
                            </ul>
                        @endif
                    </div>
                    <div class="bg-white px-5 py-3">
                        <p class="text-xs text-slate-500">Roll bukaan</p>
                        <p class="text-2xl font-bold text-teal-700">{{ number_format($type['opened'], 0, ',', '.') }} <span class="text-sm font-medium text-slate-500">{{ $meter->unit }}</span></p>
                        <p class="text-xs text-slate-400">dari {{ $openRolls->where('is_pool', false)->count() }} roll terbuka{{ $type['finished'] ? " · {$type['finished']} roll sudah habis" : '' }}</p>
                    </div>
                    <div class="bg-white px-5 py-3">
                        <p class="text-xs text-slate-500">Total kabel di Gudang Utama</p>
                        <p class="text-2xl font-bold text-slate-900">{{ number_format($wholeMeters + $type['opened'], 0, ',', '.') }} <span class="text-sm font-medium text-slate-500">{{ $meter->unit }}</span></p>
                        <p class="text-xs text-slate-400">roll utuh + bukaan{{ $type['loose'] ? ', roll tanpa SN dihitung @ '.number_format($roll->send_ratio, 0, ',', '.').' '.$meter->unit : '' }}</p>
                    </div>
                </div>

                <div class="grid gap-6 p-5 xl:grid-cols-2" x-data="{ tab: @js($mine && old('_form') ? old('_form') : 'cut') }">
                    {{-- The forms. Whole rolls are only stacked here: the SN is scanned when a roll is taken to cut
                         from, opened or sent whole. --}}
                    @php
                        // What a scanned SN is: an opened roll (and what is left on it) or a whole roll (and its length).
                        $known = $openRolls->where('is_pool', false)->mapWithKeys(fn ($open) => [$open->code => ['open', $open->remaining]])
                            ->merge($units->mapWithKeys(fn ($unit) => [$unit->serial_number => ['whole', $unit->length ?: $roll->send_ratio]]));
                        $chips = $openRolls->where('is_pool', false)->take(8);
                    @endphp
                    <div x-data="{ known: @js((object) $known->all()), unit: @js($meter->unit),
                            what(sn) {
                                const code = (sn || '').toUpperCase().replace(/\s+/g, '');
                                if (! code) return null;
                                const hit = this.known[code];
                                if (! hit) return { kind: 'none', text: 'SN tidak ditemukan di roll kabel ini' };
                                const m = Number(hit[1]).toLocaleString('id-ID') + ' ' + this.unit;
                                return hit[0] === 'open' ? { kind: 'open', text: 'Roll bukaan · sisa ' + m } : { kind: 'whole', text: 'Roll utuh · ' + m + ' · akan dibuka' };
                            } }">
                        <div class="mb-3 grid grid-cols-2 gap-1 rounded-lg bg-slate-100 p-1 text-sm font-medium sm:grid-cols-4">
                            @foreach (['cut' => 'Potong & kirim', 'send' => 'Kirim roll utuh', 'receive' => 'Roll masuk', 'open' => 'Buka roll'] as $key => $label)
                                @continue($key === 'send' && ! $roll->tracks_serial)
                                <button type="button" @click="tab = '{{ $key }}'" class="rounded-md px-3 py-1.5" :class="tab === '{{ $key }}' ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-500'">{{ $label }}</button>
                            @endforeach
                        </div>

                        <form x-show="tab === 'cut'" method="POST" action="{{ route('cable-rolls.cut') }}" class="space-y-3"
                            x-data="{ meters: @js($mine ? old('meters') : ''), sn: @js($mine ? (string) old('sn') : ''), loose: @js($mine && old('source') === 'baru'),
                                source: @js($mine ? (string) old('source') : (string) ($openRolls->firstWhere('is_pool', false)?->id ?? ($type['loose'] ? 'baru' : ''))) }">
                            @csrf
                            <input type="hidden" name="roll" value="{{ $roll->id }}">
                            <input type="hidden" name="_form" value="cut">
                            <div>
                                <label class="label">Panjang dipotong ({{ $meter->unit }})</label>
                                <div class="flex flex-wrap gap-2">
                                    <input name="meters" type="number" min="1" x-model="meters" class="input w-32" required>
                                    @foreach ([100, 150, 200, 300, 500] as $preset)
                                        <button type="button" @click="meters = {{ $preset }}" class="rounded-lg border px-3 py-1.5 text-sm" :class="meters == {{ $preset }} ? 'border-teal-600 bg-teal-50 font-semibold text-teal-700' : 'border-slate-200 text-slate-600'">{{ $preset }}</button>
                                    @endforeach
                                </div>
                                @if ($mine)
                                    <x-field-error name="meters" />
                                    <x-field-error name="quantity" />
                                @endif
                            </div>

                            @if ($roll->tracks_serial)
                                {{-- Scan the roll in hand: an opened one to cut from, or a whole one to open. --}}
                                <div>
                                    <label class="label">Scan SN roll yang dipotong</label>
                                    <input name="sn" x-model="sn" :disabled="loose" :required="! loose" autocomplete="off" class="input font-mono uppercase" placeholder="Scan / ketik SN roll">
                                    <input type="hidden" name="source" :value="loose ? 'baru' : ''">
                                    <template x-if="what(sn)">
                                        <p class="mt-1 text-xs font-medium" :class="{ 'text-teal-700': what(sn).kind === 'open', 'text-indigo-700': what(sn).kind === 'whole', 'text-rose-600': what(sn).kind === 'none' }" x-text="what(sn).text"></p>
                                    </template>
                                    @if ($chips->isNotEmpty())
                                        <div class="mt-2 flex flex-wrap gap-1.5">
                                            <span class="text-xs text-slate-500">Roll bukaan:</span>
                                            @foreach ($chips as $open)
                                                <button type="button" @click="sn = @js($open->code); loose = false" class="rounded-full border px-2 py-0.5 font-mono text-xs"
                                                    :class="sn.toUpperCase() === @js($open->code) ? 'border-teal-600 bg-teal-50 text-teal-700' : 'border-slate-200 text-slate-600 hover:border-teal-300'">{{ $open->code }} · {{ number_format($open->remaining, 0, ',', '.') }}</button>
                                            @endforeach
                                        </div>
                                    @endif
                                    @if ($type['loose'] > 0)
                                        <label class="mt-2 flex items-center gap-2 text-xs text-slate-600">
                                            <input type="checkbox" x-model="loose" class="rounded border-slate-300"> Buka roll lama tanpa SN ({{ $type['loose'] }} tersisa)
                                        </label>
                                    @endif
                                    <p class="mt-1 text-xs text-slate-400">Kalau sisa roll ini kurang, kekurangannya diambil dari roll bukaan lain.</p>
                                    @if ($mine)
                                        <x-field-error name="sn" />
                                        <x-field-error name="roll" />
                                    @endif
                                </div>
                                @php($opening = "loose || what(sn)?.kind === 'whole'")
                            @else
                                <div>
                                    <label class="label">Dipotong dari</label>
                                    <select name="source" x-model="source" class="input" required>
                                        @foreach ($openRolls as $open)
                                            <option value="{{ $open->id }}">{{ $open->label() }} · sisa {{ number_format($open->remaining, 0, ',', '.') }} {{ $meter->unit }}{{ $open->notes ? ' · '.$open->notes : '' }}</option>
                                        @endforeach
                                        @if ($type['loose'] > 0)
                                            <option value="baru">Buka roll utuh baru ({{ $type['loose'] }} tersisa)</option>
                                        @endif
                                    </select>
                                    <p class="mt-1 text-xs text-slate-400">Kalau sisa roll ini kurang, kekurangannya diambil dari roll bukaan lain.</p>
                                    @if ($mine)
                                        <x-field-error name="source" />
                                        <x-field-error name="roll" />
                                    @endif
                                </div>
                                @php($opening = "source === 'baru'")
                            @endif

                            {{-- Opening a whole roll: its length (as received, or corrected now) and a note for it. --}}
                            <div x-show="{{ $opening }}" class="grid gap-2 rounded-lg bg-teal-50/60 p-3 sm:grid-cols-3">
                                <div>
                                    <label class="label">Panjang roll ini ({{ $meter->unit }})</label>
                                    <input name="open_length" type="number" min="1" class="input" placeholder="sesuai data roll" :disabled="! ({{ $opening }})">
                                </div>
                                <div class="sm:col-span-2">
                                    <label class="label">Keterangan roll</label>
                                    <input name="open_notes" value="{{ $mine ? old('open_notes') : '' }}" maxlength="255" class="input" placeholder="Mis. merk, toko, tanggal beli" :disabled="! ({{ $opening }})">
                                </div>
                            </div>
                            @include('warehouses.partials.cable-recipient')
                            <input name="notes" value="{{ $mine ? old('notes') : '' }}" maxlength="200" class="input" placeholder="Catatan (opsional), mis. untuk tarik ulang di Jagung">
                            <button class="btn-primary w-full sm:w-auto"><i data-lucide="scissors" class="h-4 w-4"></i>Potong & Kirim</button>
                        </form>

                        @if ($roll->tracks_serial)
                            {{-- Whole rolls to a technician: scanned, each arriving as its own length in meters. --}}
                            <form x-show="tab === 'send'" x-cloak method="POST" action="{{ route('cable-rolls.send') }}" class="space-y-3" x-data="{ text: @js($mine ? (string) old('serials') : '') }">
                                @csrf
                                <input type="hidden" name="roll" value="{{ $roll->id }}">
                                <input type="hidden" name="_form" value="send">
                                <div>
                                    <label class="label">Scan SN roll yang dikirim <span class="font-normal text-slate-400">(satu per baris)</span></label>
                                    <textarea name="serials" x-model="text" rows="3" class="input font-mono uppercase" required placeholder="Scan SN roll"></textarea>
                                    <template x-for="line in text.split(/[\n,;]+/).filter((sn) => sn.trim())" :key="line">
                                        <p class="text-xs" :class="what(line)?.kind === 'whole' ? 'text-indigo-700' : 'text-rose-600'">
                                            <span class="font-mono" x-text="line.trim().toUpperCase()"></span> · <span x-text="what(line)?.kind === 'whole' ? what(line).text.replace(' · akan dibuka', '') : 'bukan roll utuh di Gudang Utama'"></span>
                                        </p>
                                    </template>
                                    @if ($mine)
                                        <x-field-error name="serials" />
                                    @endif
                                </div>
                                @include('warehouses.partials.cable-recipient')
                                <input name="notes" value="{{ $mine ? old('notes') : '' }}" maxlength="200" class="input" placeholder="Catatan (opsional)">
                                <button class="btn-primary w-full sm:w-auto"><i data-lucide="truck" class="h-4 w-4"></i>Kirim Roll Utuh</button>
                            </form>
                        @endif

                        <form x-show="tab === 'receive'" x-cloak method="POST" action="{{ route('cable-rolls.receive') }}" class="space-y-3">
                            @csrf
                            <input type="hidden" name="roll" value="{{ $roll->id }}">
                            <input type="hidden" name="_form" value="receive">
                            <div class="grid gap-2 sm:grid-cols-2">
                                @if ($roll->tracks_serial)
                                    <div class="sm:col-span-2" x-data="{ text: @js($mine ? (string) old('serials') : '') }">
                                        <label class="label">SN tiap roll <span class="font-normal text-slate-400">(scan satu per baris)</span></label>
                                        <textarea name="serials" x-model="text" rows="4" class="input font-mono" required placeholder="DRC2412001&#10;DRC2412002"></textarea>
                                        <p class="mt-1 text-xs text-slate-500"><span x-text="text.split(/[\n,;]+/).filter((sn) => sn.trim()).length"></span> roll</p>
                                    </div>
                                @else
                                    <div>
                                        <label class="label">Jumlah roll</label>
                                        <input name="count" type="number" min="1" value="{{ $mine ? old('count') : '' }}" class="input" required>
                                    </div>
                                @endif
                                <div>
                                    <label class="label">Panjang per roll ({{ $meter->unit }})</label>
                                    <input name="length" type="number" min="1" value="{{ $mine ? old('length', $roll->send_ratio) : $roll->send_ratio }}" class="input" required>
                                </div>
                            </div>
                            @if ($mine)
                                <x-field-error name="count" />
                                <x-field-error name="serials" />
                                <x-field-error name="length" />
                            @endif
                            <p class="text-xs text-slate-400">Panjang dicatat di tiap roll dan jadi panjang standar kabel ini. Roll dengan panjang lain disimpan terpisah.</p>
                            @if ($roll->tracks_serial)
                                @include('warehouses.partials.supplier-picker', ['id' => "supplier_{$roll->id}", 'old' => $mine])
                            @endif
                            <input name="notes" value="{{ $mine ? old('notes') : '' }}" maxlength="200" class="input" placeholder="{{ $roll->tracks_serial ? 'Catatan batch (opsional), mis. nota 123' : 'Keterangan (opsional), mis. beli di toko X, nota 123' }}">
                            <button class="btn-success"><i data-lucide="download" class="h-4 w-4"></i>Simpan Roll Masuk</button>
                        </form>

                        <form x-show="tab === 'open'" x-cloak method="POST" action="{{ route('cable-rolls.open') }}" class="space-y-3" x-data="{ sn: '', loose: false }">
                            @csrf
                            <input type="hidden" name="roll" value="{{ $roll->id }}">
                            <input type="hidden" name="_form" value="open">
                            <p class="text-sm text-slate-600">Buka satu roll utuh tanpa langsung memotong. Meternya masuk stok roll bukaan.</p>
                            @if ($roll->tracks_serial)
                                <div>
                                    <label class="label">Scan SN roll yang dibuka</label>
                                    <input name="sn" x-model="sn" :disabled="loose" :required="! loose" autocomplete="off" class="input font-mono uppercase" placeholder="Scan / ketik SN roll">
                                    <template x-if="what(sn)">
                                        <p class="mt-1 text-xs font-medium" :class="what(sn).kind === 'whole' ? 'text-indigo-700' : 'text-rose-600'" x-text="what(sn).kind === 'whole' ? what(sn).text : 'Bukan roll utuh di Gudang Utama'"></p>
                                    </template>
                                    @if ($type['loose'] > 0)
                                        <label class="mt-2 flex items-center gap-2 text-xs text-slate-600">
                                            <input type="checkbox" x-model="loose" class="rounded border-slate-300"> Roll lama tanpa SN ({{ $type['loose'] }} tersisa)
                                        </label>
                                    @endif
                                </div>
                            @endif
                            <div class="grid gap-2 sm:grid-cols-3">
                                <div>
                                    <label class="label">Panjang roll ({{ $meter->unit }})</label>
                                    <input name="length" type="number" min="1" class="input" placeholder="sesuai data roll">
                                </div>
                                <div class="sm:col-span-2">
                                    <label class="label">Keterangan roll</label>
                                    <input name="notes" maxlength="255" class="input" placeholder="Mis. merk, toko, tanggal beli">
                                </div>
                            </div>
                            @if ($mine && old('_form') === 'open')
                                <x-field-error name="roll" />
                                <x-field-error name="sn" />
                            @endif
                            <button class="btn-secondary" @disabled($type['whole'] < 1)><i data-lucide="scissors" class="h-4 w-4"></i>Buka 1 Roll</button>
                        </form>
                    </div>

                    {{-- The opened rolls: what each started with and what is left on it. --}}
                    <div>
                        <h3 class="mb-2 text-sm font-semibold text-slate-700">Rincian roll bukaan</h3>
                        @if ($type['rolls']->isEmpty())
                            <p class="rounded-lg bg-slate-50 p-4 text-center text-sm text-slate-400">Belum ada roll yang dibuka</p>
                        @else
                            <ul class="divide-y divide-slate-100 rounded-lg border border-slate-200">
                                @foreach ($type['rolls'] as $open)
                                    <li>
                                        <a href="{{ route('cable-rolls.show', $open) }}" class="block px-4 py-2.5 hover:bg-slate-50">
                                            <div class="flex items-center justify-between gap-3">
                                                <span class="font-medium text-slate-800 {{ $open->is_pool ? '' : 'font-mono' }}">{{ $open->label() }}</span>
                                                <span @class(['font-semibold', 'text-teal-700' => $open->remaining > 0, 'text-rose-600' => $open->remaining < 0])>
                                                    {{ number_format($open->remaining, 0, ',', '.') }} {{ $meter->unit }}
                                                </span>
                                            </div>
                                            @unless ($open->is_pool)
                                                <div class="mt-1 h-1.5 overflow-hidden rounded-full bg-slate-100">
                                                    <div class="h-full rounded-full bg-teal-500" style="width: {{ $open->length ? max(0, min(100, round($open->remaining / $open->length * 100))) : 0 }}%"></div>
                                                </div>
                                            @endunless
                                            <p class="mt-1 text-xs text-slate-500">
                                                @if ($open->is_pool)
                                                    Kabel retur teknisi dan stok bukaan lama
                                                @else
                                                    {{ number_format($open->length, 0, ',', '.') }} {{ $meter->unit }} · terpakai {{ number_format($open->used(), 0, ',', '.') }} · dibuka {{ $open->opened_at?->format('d/m/Y') }} {{ $open->opener?->name }}
                                                @endif
                                                {{ $open->notes ? '· '.$open->notes : '' }}
                                            </p>
                                        </a>
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    </div>
                </div>
            </section>
        @endforeach
    </div>
</x-layouts.app>
