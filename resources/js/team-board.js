/**
 * The team board: jobs are dragged (one, or all ticked ones together) between the pile still to divide and
 * the teams. Nothing is sent until it is saved. Phones cannot drag, so ticked jobs also move with a menu.
 */
export default ({ jobs, technicians, teams, pool }) => ({
    jobs: Object.fromEntries(jobs.map((job, order) => [job.key, { ...job, order }])),
    technicians,
    teams: teams.map((team, index) => ({ ...team, id: index + 1 })),
    pool,
    nextId: teams.length + 1,
    ticked: [],
    dragged: [],
    over: null,
    message: '',
    before: '',
    saving: false,

    init() {
        this.before = this.payload();
        window.addEventListener('beforeunload', (event) => {
            if (!this.saving && this.changed()) {
                event.preventDefault();
            }
        });
    },

    // 0 is the pile that is not divided yet.
    keysIn(id) {
        return id === 0 ? this.pool : this.teams.find((team) => team.id === id).jobs;
    },

    title(key) {
        return this.jobs[key].text.split('\n')[0];
    },

    details(key) {
        return this.jobs[key].text.split('\n').slice(1).filter((line) => /^(Note|ODP|Pelanggan)/.test(line)).join('\n');
    },

    toggle(key) {
        this.ticked = this.ticked.includes(key) ? this.ticked.filter((other) => other !== key) : [...this.ticked, key];
    },

    startDrag(event, key) {
        this.dragged = this.ticked.includes(key) ? [...this.ticked] : [key];
        event.dataTransfer.effectAllowed = 'move';
        // Firefox only starts a drag that carries data.
        event.dataTransfer.setData('text/plain', key);
    },

    drop(id) {
        this.move(this.dragged, id);
        this.dragged = [];
        this.over = null;
    },

    move(keys, id) {
        this.message = '';
        let moving = keys;
        if (id === 0) {
            moving = keys.filter((key) => !key.startsWith('incident-'));
            if (moving.length < keys.length) {
                this.message = 'Gamas tidak bisa dikembalikan ke antrian, pindahkan ke tim lain.';
            }
        }
        const inOrder = (list) => list.sort((a, b) => this.jobs[a].order - this.jobs[b].order);
        this.pool = this.pool.filter((key) => !moving.includes(key));
        this.teams.forEach((team) => { team.jobs = team.jobs.filter((key) => !moving.includes(key)); });
        if (id === 0) {
            this.pool = inOrder([...this.pool, ...moving]);
        } else {
            const team = this.teams.find((candidate) => candidate.id === id);
            team.jobs = inOrder([...team.jobs, ...moving]);
        }
        this.ticked = this.ticked.filter((key) => !moving.includes(key));
    },

    addTeam() {
        this.teams.push({ id: this.nextId++, name: '', technician_ids: [], jobs: [] });
    },

    removeTeam(id) {
        this.move([...this.keysIn(id)], 0);
        if (this.keysIn(id).length === 0) {
            this.teams = this.teams.filter((team) => team.id !== id);
        }
    },

    technicianName(id) {
        return this.technicians.find((technician) => technician.id === id)?.name ?? '-';
    },

    addTechnician(team, value) {
        const id = Number(value);
        if (id && !team.technician_ids.includes(id)) {
            team.technician_ids.push(id);
            this.message = '';
        }
    },

    isElsewhere(team, id) {
        return this.teams.some((other) => other.id !== team.id && other.technician_ids.includes(id));
    },

    unmanned() {
        return this.teams.findIndex((team) => team.jobs.length > 0 && team.technician_ids.length === 0);
    },

    payload() {
        return JSON.stringify({
            teams: this.teams.map(({ name, technician_ids, jobs: keys }) => ({ name, technician_ids, jobs: keys })),
            pool: this.pool,
            states: Object.fromEntries(Object.values(this.jobs).map((job) => [job.key, job.state])),
        });
    },

    changed() {
        return this.payload() !== this.before;
    },

    submit(event) {
        const unmanned = this.unmanned();
        if (unmanned >= 0) {
            event.preventDefault();
            this.message = `Tim ${unmanned + 1} belum diisi teknisi.`;
            return;
        }
        this.saving = true;
    },
});
