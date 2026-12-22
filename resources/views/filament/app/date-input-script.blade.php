{{-- Alpine logic for the typeable date field (App\Filament\App\Support\DateInput, T-148). Loaded once per page in <head>. --}}
<script>
    (() => {
        const MESSAGE = @js(\App\Filament\App\Support\DateInput::INVALID_MESSAGE);
        const pad = (n) => String(n).padStart(2, '0');

        const build = (y, m, d) => {
            if (y < 1900 || y > 2199 || m < 1 || m > 12 || d < 1) return null;
            const date = new Date(Date.UTC(y, m - 1, d));
            if (date.getUTCMonth() !== m - 1 || date.getUTCDate() !== d) return null;
            return `${y}-${pad(m)}-${pad(d)}`;
        };

        // Same formats as DateInput::parse() on the server: day first, as typed in India.
        const parse = (value) => {
            const text = String(value ?? '').trim();
            let m;
            if (text === '') return null;
            if ((m = text.match(/^(\d{4})-(\d{2})-(\d{2})(?:[ T][\d:.]+(?:Z|[+-]\d{2}:?\d{2})?)?$/))) return build(+m[1], +m[2], +m[3]);
            if (/^\d{8}$/.test(text)) return build(+text.slice(4, 8), +text.slice(2, 4), +text.slice(0, 2));
            if (/^\d{6}$/.test(text)) return build(2000 + +text.slice(4, 6), +text.slice(2, 4), +text.slice(0, 2));
            if ((m = text.match(/^(\d{1,2})[-\/. ](\d{1,2})(?:[-\/. ](\d{2}|\d{4}))?$/))) {
                const year = m[3] === undefined ? new Date().getFullYear() : (m[3].length === 2 ? 2000 + +m[3] : +m[3]);
                return build(year, +m[2], +m[1]);
            }
            return null;
        };

        const display = (iso) => (iso ? `${iso.slice(8, 10)}-${iso.slice(5, 7)}-${iso.slice(0, 4)}` : '');

        const register = () => window.Alpine.data('aristoDateInput', ({ state }) => ({
            state,
            text: '',
            error: null,

            init() {
                this.text = display(parse(this.state));
                // A date set by the page (default, reset, another field) shows up in the box.
                this.$watch('state', (value) => {
                    const iso = parse(value);
                    if (iso !== null && iso !== parse(this.text)) {
                        this.text = display(iso);
                        this.setError(null);
                    } else if ((value === null || value === '') && this.text !== '' && ! this.error) {
                        this.text = '';
                    }
                });
            },

            onInput() {
                if (this.error) this.setError(null);
            },

            // Runs on blur and Enter. A wrong date stays in the box with a message and goes to the
            // server as typed, so saving fails with the same message instead of keeping an old date.
            commit() {
                const text = this.text.trim();
                if (text === '') {
                    this.setError(null);
                    if (this.state !== null && this.state !== '') this.state = null;
                    return;
                }
                const iso = parse(text);
                if (iso === null) {
                    this.setError(MESSAGE);
                    if (this.state !== text) this.state = text;
                    return;
                }
                this.setError(null);
                this.text = display(iso);
                if (this.state !== iso) this.state = iso;
            },

            setError(message) {
                this.error = message;
                this.$refs.text.setCustomValidity(message ?? '');
            },

            openCalendar() {
                const picker = this.$refs.picker;
                picker.value = parse(this.state) ?? parse(this.text) ?? '';
                try {
                    picker.showPicker();
                } catch (e) {
                    picker.focus();
                    picker.click();
                }
            },

            picked(value) {
                const iso = parse(value);
                if (iso === null) return;
                this.text = display(iso);
                this.setError(null);
                this.state = iso;
                this.$refs.text.focus();
            },
        }));

        if (window.Alpine) {
            register();
        } else {
            document.addEventListener('alpine:init', register);
        }
    })();
</script>
