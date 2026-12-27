<x-layouts.app title="Atur Tim">
    <form method="POST" action="{{ route('complaints.teams.save') }}" @submit="submit($event)"
        x-data="teamBoard(@js(['jobs' => $jobs, 'technicians' => $technicians, 'teams' => $teams, 'pool' => $pool]))">
        @csrf
        @method('PUT')
        <input type="hidden" name="board" :value="payload()">

        <div class="mb-4 flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
            <div>
                <a href="{{ route('complaints.assignments') }}" class="mb-2 inline-flex items-center gap-1 text-sm text-slate-500 hover:text-indigo-600"><i data-lucide="arrow-left" class="h-4 w-4"></i>Pembagian Teknisi</a>
                <h1 class="flex items-center gap-2 text-2xl font-bold text-slate-900"><i data-lucide="columns-3" class="h-6 w-6 text-indigo-600"></i>Atur Tim & Bagi Tiket</h1>
                <p class="text-sm text-slate-500">Isi teknisi tiap tim, lalu geser tiketnya. Centang beberapa tiket untuk menggeser sekaligus. Baru berlaku setelah disimpan.</p>
            </div>
            <button class="btn-primary" :disabled="saving || ! changed()"><i data-lucide="save" class="h-4 w-4"></i><span x-text="saving ? 'Menyimpan…' : 'Simpan Pembagian'">Simpan Pembagian</span></button>
        </div>

        <p x-show="message" x-cloak x-text="message" role="alert" class="mb-4 rounded-lg border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800"></p>

        <div x-show="ticked.length" x-cloak class="card sticky top-20 z-20 mb-4 flex flex-wrap items-center gap-3 border-indigo-300 p-3 text-sm">
            <span class="font-semibold"><span x-text="ticked.length"></span> tiket dipilih</span>
            <select class="input w-auto" aria-label="Pindahkan ke" @change="if ($event.target.value !== '') move([...ticked], Number($event.target.value)); $event.target.value = ''">
                <option value="">Pindahkan ke…</option>
                <template x-for="(team, index) in teams" :key="team.id"><option :value="team.id" x-text="'Tim ' + (index + 1)"></option></template>
                <option value="0">Belum dibagi</option>
            </select>
            <button type="button" @click="ticked = []" class="text-slate-500 hover:underline">Batal pilih</button>
        </div>

        <div class="grid items-start gap-4 lg:grid-cols-[22rem_1fr]">
            <section class="card p-4 lg:sticky lg:top-20 lg:max-h-[calc(100vh-6rem)] lg:overflow-y-auto">
                <h2 class="mb-3 font-semibold">Belum dibagi (<span x-text="pool.length">{{ count($pool) }}</span>)</h2>
                @include('complaints.partials.team-jobs', ['column' => '0'])
            </section>

            <div class="grid items-start gap-4 md:grid-cols-2 2xl:grid-cols-3">
                <template x-for="(team, index) in teams" :key="team.id">
                    <section class="card space-y-3 p-4">
                        <div class="flex items-center justify-between">
                            <h2 class="font-semibold">Tim <span x-text="index + 1"></span> <span class="text-sm font-normal text-slate-500">(<span x-text="team.jobs.length"></span> tiket)</span></h2>
                            <button type="button" @click="removeTeam(team.id)" class="text-xs font-medium text-rose-600 hover:underline">Hapus tim</button>
                        </div>
                        <div>
                            <div class="mb-2 flex flex-wrap gap-1.5">
                                <template x-for="id in team.technician_ids" :key="id">
                                    <span class="badge" :class="isElsewhere(team, id) ? 'border-amber-300 bg-amber-100 text-amber-800' : 'border-indigo-200 bg-indigo-50 text-indigo-800'" :title="isElsewhere(team, id) ? 'Juga ada di tim lain' : ''">
                                        <span x-text="technicianName(id)"></span>
                                        <button type="button" @click="team.technician_ids = team.technician_ids.filter((other) => other !== id)" :aria-label="'Keluarkan ' + technicianName(id)">&times;</button>
                                    </span>
                                </template>
                            </div>
                            <select class="input" :aria-label="'Tambah teknisi Tim ' + (index + 1)" @change="addTechnician(team, $event.target.value); $event.target.value = ''">
                                <option value="">+ Tambah teknisi</option>
                                <template x-for="technician in technicians.filter((candidate) => ! team.technician_ids.includes(candidate.id))" :key="technician.id">
                                    <option :value="technician.id" x-text="technician.name + (isElsewhere(team, technician.id) ? ' (sudah di tim lain)' : '')"></option>
                                </template>
                            </select>
                        </div>
                        <input x-model="team.name" class="input" maxlength="200" :aria-label="'Nama Tim ' + (index + 1)" placeholder="Nama di teks (opsional): GL Rasyid, Teknisi Riski, PKL Kedungwuni">
                        @include('complaints.partials.team-jobs', ['column' => 'team.id'])
                    </section>
                </template>
                <button type="button" @click="addTeam()" class="flex min-h-32 items-center justify-center gap-2 rounded-xl border-2 border-dashed border-slate-300 text-sm font-semibold text-slate-500 transition hover:border-indigo-400 hover:text-indigo-600">
                    <i data-lucide="plus" class="h-5 w-5"></i>Tambah Tim
                </button>
            </div>
        </div>
    </form>
</x-layouts.app>
