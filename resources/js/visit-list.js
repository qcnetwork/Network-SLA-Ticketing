import copyText from './copy-text';

/**
 * The visit list for the technicians' group: ticking jobs rewrites and renumbers the text, which can
 * still be edited by hand before it is copied or shared.
 */
export default (entries, heading) => ({
    selected: entries.map((entry) => entry.key),
    text: '',
    ...copyText(),

    init() {
        this.compose();
        this.$watch('selected', () => this.compose());
        this.$watch('text', () => { this.copied = false; });
    },

    compose() {
        const jobs = entries.filter((entry) => this.selected.includes(entry.key));
        const numbered = (list) => list.map((entry, index) => `${index + 1}. ${entry.text}`);
        const pending = jobs.filter((entry) => entry.group === 'PENDING');
        this.text = [
            heading,
            ...numbered(jobs.filter((entry) => entry.group !== 'PENDING')),
            // Tickets on hold go under their own heading with their own numbers.
            ...(pending.length ? ['PENDING', ...numbered(pending)] : []),
        ].join('\n\n');
    },

    keysOf(group) {
        return entries.filter((entry) => entry.group === group).map((entry) => entry.key);
    },

    hasGroup(group) {
        return this.keysOf(group).every((key) => this.selected.includes(key));
    },

    toggleGroup(group) {
        const keys = this.keysOf(group);
        const others = this.selected.filter((key) => !keys.includes(key));
        this.selected = this.hasGroup(group) ? others : [...others, ...keys];
    },
});
