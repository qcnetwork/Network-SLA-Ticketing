/**
 * Copying and sharing the component's `text`, kept in the textarea with x-ref="text".
 */
export default () => ({
    copied: false,
    failed: false,
    canShare: typeof navigator.share === 'function',

    async copy() {
        try {
            await navigator.clipboard.writeText(this.text);
            this.copied = true;
        } catch {
            // No clipboard access, e.g. when the app is opened over plain http on the office network.
            this.$refs.text.select();
            this.copied = document.execCommand('copy');
        }
        this.failed = !this.copied;
    },

    share() {
        // Closing the share sheet rejects the promise; there is nothing to report then.
        navigator.share({ text: this.text }).catch(() => {});
    },
});
