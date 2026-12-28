{{-- SN Terpakai Tanpa Pelanggan: SNs in use on the OLTs, each with the closest customers, paired by hand. --}}
<x-layouts.app title="SN Terpakai Tanpa Pelanggan">
    @include('warehouses.partials.nav', ['back' => ['Gudang Pelanggan', route('customer-materials.index')]])

    <div class="mb-6 flex items-center gap-3">
        <span class="grid h-12 w-12 shrink-0 place-items-center rounded-2xl bg-amber-500 text-white shadow-sm"><i data-lucide="link" class="h-6 w-6"></i></span>
        <div>
            <h1 class="text-2xl font-bold text-slate-900">SN Terpakai Tanpa Pelanggan</h1>
            <p class="text-sm text-slate-500">SN yang terdaftar di OLT tapi belum diketahui pelanggannya. Pilih pelanggan yang benar, SN langsung tercatat di Gudang Pelanggan.</p>
        </div>
    </div>

    @include('warehouses.partials.summary', ['tiles' => [
        ['Online', $stats['online'], 'plug', 'emerald', 'sedang dipakai, kerjakan dulu'],
        ['Offline', $stats['offline'], 'unplug', 'slate', 'mungkin sudah berhenti'],
        ['Ada Saran', $stats['suggested'], 'house', 'indigo', 'pelanggannya sudah diduga'],
        ['Dilewati', $stats['ignored'], 'x-circle', 'slate', 'disisihkan dari daftar'],
    ]])

    @if ($errors->any())
        <div class="mb-4 rounded-lg border border-rose-200 bg-rose-50 p-3 text-sm text-rose-700">
            @foreach ($errors->all() as $error)
                <p>{{ $error }}</p>
            @endforeach
        </div>
    @endif

    <form method="GET" class="card mb-4 flex flex-col gap-2 p-4 md:flex-row md:items-center">
        <input type="search" name="q" value="{{ $filters['q'] }}" class="input flex-1" autocomplete="off" aria-label="Cari" placeholder="Cari nama di OLT atau SN">
        <select name="olt" class="input md:w-48" aria-label="OLT">
            <option value="">Semua OLT</option>
            @foreach ($olts as $olt)
                <option value="{{ $olt }}" @selected($filters['olt'] === $olt)>{{ $olt }}</option>
            @endforeach
        </select>
        <select name="status" class="input md:w-40" aria-label="Status">
            <option value="">Online & offline</option>
            <option value="online" @selected($filters['status'] === 'online')>Online</option>
            <option value="offline" @selected($filters['status'] === 'offline')>Offline</option>
        </select>
        <label class="flex items-center gap-2 text-sm whitespace-nowrap text-slate-700">
            <input type="checkbox" name="ignored" value="1" @checked($filters['ignored']) class="rounded border-slate-300">Yang dilewati
        </label>
        <button class="btn-primary">Tampilkan</button>
    </form>

    <div class="space-y-3">
        @forelse ($onus as $onu)
            <article class="card grid gap-4 p-4 lg:grid-cols-3">
                <div class="min-w-0">
                    <p class="text-xs text-slate-500">Nama di OLT</p>
                    <h2 class="text-lg font-semibold break-words text-slate-900">{{ $onu->name ?: '(tanpa nama)' }}</h2>
                    <p class="font-mono text-sm font-semibold text-slate-700">{{ $onu->serial_number }}</p>
                    <p class="mt-1 text-xs text-slate-500">{{ $onu->port() }}{{ $onu->brand ? " · {$onu->brand}" : '' }}</p>
                    <p class="mt-2 flex flex-wrap items-center gap-2 text-xs">
                        <span class="rounded-full border px-2 py-0.5 font-semibold {{ $onu->online ? 'border-emerald-300 bg-emerald-50 text-emerald-700' : 'border-slate-300 bg-slate-50 text-slate-600' }}">{{ $onu->online ? 'Online' : ($onu->status ?: 'Offline') }}</span>
                        @if ($onu->reason)
                            <span class="text-slate-500">{{ $onu->reason }}</span>
                        @endif
                    </p>
                    <form method="POST" action="{{ route('unassigned-onus.ignore', $onu) }}" class="mt-3">
                        @csrf
                        <button class="btn-secondary text-xs">{{ $onu->ignored_at ? 'Kembalikan ke daftar' : 'Lewati' }}</button>
                    </form>
                </div>

                <div class="min-w-0 lg:col-span-2">
                    <p class="mb-1 text-xs text-slate-500">Kandidat pelanggan terdekat</p>
                    <ul class="divide-y divide-slate-100 rounded-lg border border-slate-200">
                        @forelse ($candidates[$onu->id] ?? [] as ['customer' => $customer, 'score' => $score, 'suggested' => $suggested, 'serials' => $serials])
                            <li class="flex items-center justify-between gap-3 px-3 py-2">
                                <div class="min-w-0 text-sm">
                                    <p class="font-medium text-slate-800">
                                        {{ $customer->name }}
                                        @if ($suggested)
                                            <span class="ml-1 rounded-full border border-indigo-300 bg-indigo-50 px-2 py-0.5 text-xs font-semibold text-indigo-700">Saran</span>
                                        @endif
                                        @if ($score !== null)
                                            <span class="ml-1 text-xs font-normal text-slate-500">{{ $score }}% mirip</span>
                                        @endif
                                    </p>
                                    <p class="truncate text-xs text-slate-500" title="{{ $customer->address }}"><span class="font-mono">{{ $customer->code }}</span>{{ $customer->address ? " · {$customer->address}" : '' }}</p>
                                    @if ($serials)
                                        <p class="text-xs text-amber-700">Sudah punya SN <span class="font-mono">{{ $serials }}</span></p>
                                    @endif
                                </div>
                                <form method="POST" action="{{ route('unassigned-onus.pair', $onu) }}" class="shrink-0"
                                    @if ($serials) data-confirm="{{ $customer->name }} sudah punya SN {{ $serials }}. Tetap tambahkan {{ $onu->serial_number }} sebagai modem kedua?" @endif>
                                    @csrf
                                    <input type="hidden" name="customer_code" value="{{ $customer->code }}">
                                    @if ($serials)
                                        <input type="hidden" name="allow_second" value="1">
                                    @endif
                                    <button class="{{ $suggested && ! $serials ? 'btn-primary' : 'btn-secondary' }} text-xs">Pasangkan</button>
                                </form>
                            </li>
                        @empty
                            <li class="px-3 py-3 text-sm text-slate-400">Tidak ada nama yang mendekati</li>
                        @endforelse
                    </ul>

                    <div class="relative mt-2" x-data="{
                            q: '', results: [], open: false, picked: null,
                            async find() {
                                this.picked = null;
                                const term = this.q.trim();
                                if (term.length < 2) { this.results = []; return; }
                                const response = await fetch(@js(route('unassigned-onus.search')) + '?q=' + encodeURIComponent(term), { headers: { Accept: 'application/json' } });
                                const found = response.ok ? await response.json() : [];
                                if (term === this.q.trim()) { this.results = found; this.open = true; }
                            },
                            pick(customer) { this.picked = customer; this.q = customer.name; this.open = false; },
                        }" @click.outside="open = false">
                        <form method="POST" action="{{ route('unassigned-onus.pair', $onu) }}" class="flex gap-2" @submit="picked || $event.preventDefault()"
                            :data-confirm="picked?.serials ? `${picked.name} sudah punya SN ${picked.serials}. Tetap tambahkan sebagai modem kedua?` : ''">
                            @csrf
                            <input type="hidden" name="customer_code" :value="picked?.code">
                            <input type="hidden" name="allow_second" :value="picked?.serials ? 1 : 0">
                            <input x-model="q" @input.debounce.300ms="find()" @focus="results.length && (open = true)" @keydown.escape="open = false" class="input flex-1 text-sm" autocomplete="off"
                                aria-label="Cari pelanggan lain untuk SN {{ $onu->serial_number }}" placeholder="Bukan mereka? Cari ID, nama, atau no. WA pelanggan lain">
                            <button class="btn-primary text-xs disabled:opacity-40" :disabled="! picked">Pasangkan</button>
                        </form>
                        <p x-show="picked" x-cloak class="mt-1 text-xs text-slate-600"><span class="font-mono" x-text="picked?.code"></span> · <span x-text="picked?.address"></span></p>
                        <ul x-show="open && results.length" x-cloak class="absolute z-20 mt-1 max-h-64 w-full overflow-y-auto rounded-lg border border-slate-200 bg-white text-sm shadow-lg">
                            <template x-for="customer in results" :key="customer.code">
                                <li>
                                    <button type="button" @click="pick(customer)" class="block w-full px-3 py-2 text-left hover:bg-indigo-50">
                                        <span class="font-medium text-slate-800" x-text="customer.name"></span>
                                        <span class="font-mono text-xs text-slate-500" x-text="customer.code"></span>
                                        <span class="block truncate text-xs text-slate-500" x-text="customer.address"></span>
                                        <span x-show="customer.serials" class="block text-xs text-amber-700" x-text="`Sudah punya SN ${customer.serials}`"></span>
                                    </button>
                                </li>
                            </template>
                        </ul>
                    </div>
                </div>
            </article>
        @empty
            <div class="card p-10 text-center text-slate-400">{{ $filters['q'] !== '' || $filters['olt'] !== '' || $filters['status'] !== '' || $filters['ignored'] ? 'Tidak ada SN yang cocok dengan filter ini' : 'Semua SN sudah punya pelanggan' }}</div>
        @endforelse
    </div>

    <div class="mt-4">{{ $onus->links() }}</div>
</x-layouts.app>
