import copyText from './copy-text';

const LINE = '-'.repeat(51);
/**
 * The day's work per crew for the technicians' group. A crew's heading can be reworded for this post;
 * a name to keep is given on the team board.
 */
export default ({ crews, idle, notice, notes, date }) => ({
    crews: crews.map((crew) => ({ ...crew, title: crew.heading })),
    selected: crews.flatMap((crew) => [...crew.jobs, ...crew.installations].map((job) => job.key)),
    absent: [...idle],
    notice,
    notes,
    date,
    numbers: true,
    text: '',
    ...copyText(),

    init() {
        this.compose();
        for (const field of ['crews', 'selected', 'absent', 'notice', 'notes', 'date', 'numbers']) {
            this.$watch(field, () => this.compose());
        }
        this.$watch('text', () => { this.copied = false; });
    },

    compose() {
        const day = this.date
            ? new Date(`${this.date}T00:00:00`).toLocaleDateString('id-ID', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' }).toUpperCase()
            : '';
        const blocks = [`PEMBAGIAN PEKERJAAN TIM TEKNISI ${day}`.trim(), LINE];
        if (this.notice.trim()) {
            blocks.push(`Note: ${this.notice.trim()}`, LINE);
        }
        blocks.push('');

        for (const crew of this.crews) {
            const jobs = this.list(crew.jobs);
            const installations = this.list(crew.installations);
            if (jobs.length || installations.length) {
                blocks.push(crew.title.trim() || crew.heading, ...jobs);
                if (installations.length) {
                    blocks.push(...(jobs.length ? [''] : []), 'PSB', ...installations);
                }
                blocks.push(LINE, '');
            }
        }
        if (this.absent.length) {
            blocks.push('Teknisi/HD yang tidak berangkat:', ...this.absent.map((name, index) => `${index + 1}. ${name}`), '');
        }
        if (this.notes.trim()) {
            blocks.push('Note:', this.notes.trim());
        }
        this.text = blocks.join('\n').trim();
    },

    list(jobs) {
        return jobs.filter((job) => this.selected.includes(job.key)).map((job, index) => {
            const [title, ...details] = job.text.split('\n');
            const number = this.numbers && job.number ? `TIKET${job.number}. ` : '';
            return [`${index + 1}. ${job.started ? '🔄 ' : ''}${number}${title}${job.started ? ' (PROSES)' : ''}`, ...details].join('\n');
        });
    },
});
