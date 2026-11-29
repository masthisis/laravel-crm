/*
 * Jalali (Solar Hijri) date / date-time picker for Alpine. No dependencies, no build step.
 * Conversion is a line-for-line port of App\Support\Jalali (jdf) - tests/Feature/JalaliParityTest.php pins it.
 * The submitted value is always Gregorian ISO ("Y-m-d" or "Y-m-d\TH:i"; format "filament" => "Y-m-d H:i:s").
 * Markup lives in resources/views/components/jalali-date.blade.php; styles in public/css/jalali-picker.css.
 */
(function () {
    const FA = '۰۱۲۳۴۵۶۷۸۹';
    const MONTHS = ['فروردین', 'اردیبهشت', 'خرداد', 'تیر', 'مرداد', 'شهریور', 'مهر', 'آبان', 'آذر', 'دی', 'بهمن', 'اسفند'];
    const WEEK = ['ش', 'ی', 'د', 'س', 'چ', 'پ', 'ج'];
    const pad = (n) => String(n).padStart(2, '0');
    const fa = (s) => String(s).replace(/\d/g, (d) => FA[d]);
    const en = (s) => String(s).replace(/[۰-۹]/g, (d) => FA.indexOf(d)).replace(/[٠-٩]/g, (d) => d.charCodeAt(0) - 1632);
    const tr = Math.trunc;

    function toJalali(gy, gm, gd) {
        const g = [0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334];
        const gy2 = gm > 2 ? gy + 1 : gy;
        let days = 355666 + 365 * gy + tr((gy2 + 3) / 4) - tr((gy2 + 99) / 100) + tr((gy2 + 399) / 400) + gd + g[gm - 1];
        let jy = -1595 + 33 * tr(days / 12053);
        days %= 12053;
        jy += 4 * tr(days / 1461);
        days %= 1461;
        if (days > 365) { jy += tr((days - 1) / 365); days = (days - 1) % 365; }
        return days < 186 ? [jy, 1 + tr(days / 31), 1 + (days % 31)] : [jy, 7 + tr((days - 186) / 30), 1 + ((days - 186) % 30)];
    }

    function toGregorian(jy, jm, jd) {
        jy += 1595;
        let days = -355668 + 365 * jy + tr(jy / 33) * 8 + tr(((jy % 33) + 3) / 4) + jd + (jm < 7 ? (jm - 1) * 31 : (jm - 7) * 30 + 186);
        let gy = 400 * tr(days / 146097);
        days %= 146097;
        if (days > 36524) {
            gy += 100 * tr(--days / 36524);
            days %= 36524;
            if (days >= 365) days++;
        }
        gy += 4 * tr(days / 1461);
        days %= 1461;
        if (days > 365) { gy += tr((days - 1) / 365); days = (days - 1) % 365; }
        let gd = days + 1;
        const leap = (gy % 4 === 0 && gy % 100 !== 0) || gy % 400 === 0 ? 29 : 28;
        const md = [0, 31, leap, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];
        let gm = 0;
        while (gm < 13 && gd > md[gm]) { gd -= md[gm]; gm++; }
        return [gy, gm, gd];
    }

    const isLeap = (jy) => toJalali(...toGregorian(jy, 12, 30)).join() === [jy, 12, 30].join();
    const dim = (jy, jm) => (jm <= 6 ? 31 : jm <= 11 ? 30 : isLeap(jy) ? 30 : 29);
    const isoOf = (gy, gm, gd) => `${String(gy).padStart(4, '0')}-${pad(gm)}-${pad(gd)}`;
    const jIso = (jy, jm, jd) => isoOf(...toGregorian(jy, jm, jd));
    const fromIso = (iso) => toJalali(+iso.slice(0, 4), +iso.slice(5, 7), +iso.slice(8, 10));
    const addDays = (jy, jm, jd, n) => {
        const [y, m, d] = toGregorian(jy, jm, jd);
        const t = new Date(Date.UTC(y, m - 1, d + n));
        return toJalali(t.getUTCFullYear(), t.getUTCMonth() + 1, t.getUTCDate());
    };

    window.JalaliCal = { toJalali, toGregorian, isLeap, daysInMonth: dim, fa, en };

    window.jalaliPicker = (cfg) => ({
        cfg,
        fa,
        open: false,
        text: '',
        iso: '', // 'Y-m-d' or ''
        hh: 0,
        mm: 0,
        vy: 1400,
        vm: 1,
        cur: null, // keyboard cursor [y, m, d]
        invalid: false,
        picked: false,
        pos: { top: 0, left: 0, up: false },
        months: MONTHS,
        week: WEEK,

        init() {
            const el = this.$refs.iso;
            const desc = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value');
            // wire:model / x-model assign el.value programmatically (no event): mirror that into the visible field.
            Object.defineProperty(el, 'value', {
                configurable: true,
                get: () => desc.get.call(el),
                set: (v) => {
                    // Like Livewire's "unintrusive" models: a stale server echo must not undo a pick while the user is in the field
                    // (wire:model.live.debounce reads el.value later, and wire:change reloads before the debounce fires).
                    if (this.$root.contains(document.activeElement) && (v ?? '') !== desc.get.call(el) && this.picked) return;
                    desc.set.call(el, v ?? ''); this.pull();
                },
            });
            this.pull();
            const away = (e) => { if (this.open && !this.$root.contains(e.target)) this.close(false); };
            document.addEventListener('pointerdown', away, true);
            const move = () => this.open && this.place();
            window.addEventListener('resize', move);
            window.addEventListener('scroll', move, true);
        },

        // hidden ISO value -> display state
        pull() {
            const m = /^(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{2}):(\d{2})(?::(\d{2}))?)?/.exec(this.$refs.iso.value || '');
            if (!m) { this.iso = ''; this.text = ''; this.cur = null; return; }
            this.iso = `${m[1]}-${m[2]}-${m[3]}`;
            if (this.cfg.time) { this.hh = +(m[4] || 0); this.mm = +(m[5] || 0); this.sec = m[6] || '00'; }
            const j = fromIso(this.iso);
            this.vy = j[0]; this.vm = j[1]; this.cur = j;
            this.text = this.label(j, this.cfg.time);
        },

        label(j, withTime) {
            return fa(`${j[0]}/${pad(j[1])}/${pad(j[2])}`) + (withTime ? fa(` ${pad(this.hh)}:${pad(this.mm)}`) : '');
        },

        // display state -> hidden ISO value, firing the events wire:model / x-model / wire:change listen to
        commit(iso) {
            const f = this.cfg.format === 'filament';
            let v = iso;
            if (iso && this.cfg.time) v += (f ? ' ' : 'T') + `${pad(this.hh)}:${pad(this.mm)}` + (f ? ':' + (this.sec || '00') : '');
            const el = this.$refs.iso;
            if (el.value === v) { this.pull(); return; }
            Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set.call(el, v);
            this.pull();
            this.picked = true; // set after the first user edit; initial server/x-model values still apply
            el.dispatchEvent(new Event('input', { bubbles: true }));
            el.dispatchEvent(new Event('change', { bubbles: true }));
        },

        inRange(iso) {
            return !((this.cfg.min && iso < this.cfg.min) || (this.cfg.max && iso > this.cfg.max));
        },

        // typed text: 1405/09/09, 1405-9-9 or Persian digits, optional " HH:mm"
        typed() {
            const t = en(this.text).trim();
            if (t === '') {
                if (!this.cfg.required && this.iso) this.commit('');
                this.invalid = false; this.pull(); return;
            }
            const m = /^(\d{4})\D(\d{1,2})\D(\d{1,2})(?:\s+(\d{1,2}):(\d{2}))?$/.exec(t);
            if (m) {
                const [y, mo, d] = [+m[1], +m[2], +m[3]];
                if (mo >= 1 && mo <= 12 && d >= 1 && d <= dim(y, mo)) {
                    const iso = jIso(y, mo, d);
                    if (this.inRange(iso) && (!m[4] || (+m[4] < 24 && +m[5] < 60))) {
                        if (this.cfg.time && m[4]) { this.hh = +m[4]; this.mm = +m[5]; }
                        this.invalid = false; this.commit(iso); return;
                    }
                }
            }
            this.invalid = true; this.pull(); // revert to the last valid value
        },

        // popup
        toggle() { this.open ? this.close(false) : this.show(); },
        show() {
            if (this.cfg.disabled) return;
            const j = this.cur || toJalali(...this.today());
            this.vy = j[0]; this.vm = j[1]; this.cur = this.cur || j;
            this.open = true;
            this.$nextTick(() => this.place());
        },
        close(refocus = true) {
            this.open = false;
            if (refocus) this.$refs.field.focus();
        },
        today() { const n = new Date(); return [n.getFullYear(), n.getMonth() + 1, n.getDate()]; },

        // position:fixed, so no ancestor overflow clips it; measure the fixed origin because a transformed
        // ancestor (Filament dropdown panels) re-bases fixed coordinates.
        place() {
            const p = this.$refs.pop, r = this.$refs.field.getBoundingClientRect();
            if (!p) return;
            p.style.left = '0px'; p.style.top = '0px';
            const o = p.getBoundingClientRect(), w = p.offsetWidth, h = p.offsetHeight;
            const up = r.bottom + h + 8 > innerHeight && r.top - h - 8 > 0;
            let left = Math.min(Math.max(8, r.right - w), innerWidth - w - 8);
            p.style.left = `${left - o.left}px`;
            p.style.top = `${(up ? r.top - h - 4 : r.bottom + 4) - o.top}px`;
        },

        get title() { return `${MONTHS[this.vm - 1]} ${fa(this.vy)}`; },

        get weeks() {
            const [gy, gm, gd] = toGregorian(this.vy, this.vm, 1);
            const lead = (new Date(Date.UTC(gy, gm - 1, gd)).getUTCDay() + 1) % 7; // Saturday first
            const n = dim(this.vy, this.vm), t = toJalali(...this.today()).join();
            const curIn = this.cur && this.cur[0] === this.vy && this.cur[1] === this.vm;
            const cells = [];
            for (let i = 0; i < lead; i++) cells.push({ blank: true, k: 'b' + i });
            for (let d = 1; d <= n; d++) {
                const iso = jIso(this.vy, this.vm, d);
                cells.push({
                    k: iso, d, iso, label: fa(d),
                    aria: `${fa(d)} ${MONTHS[this.vm - 1]} ${fa(this.vy)}`,
                    off: !this.inRange(iso),
                    sel: iso === this.iso,
                    now: [this.vy, this.vm, d].join() === t,
                    focus: curIn ? d === this.cur[2] : d === 1,
                });
            }
            while (cells.length % 7) cells.push({ blank: true, k: 'e' + cells.length });
            const rows = [];
            for (let i = 0; i < cells.length; i += 7) rows.push(cells.slice(i, i + 7));
            return rows;
        },

        shift(n) { // months
            let m = this.vm - 1 + n, y = this.vy + Math.floor(m / 12);
            m = ((m % 12) + 12) % 12;
            this.vy = y; this.vm = m + 1;
            this.$nextTick(() => this.place());
        },
        setYear(v) { const y = +en(v); if (y >= 1 && y <= 9999) { this.vy = y; this.$nextTick(() => this.place()); } },

        pick(c) {
            if (c.blank || c.off) return;
            this.cur = [this.vy, this.vm, c.d];
            if (this.cfg.time && !this.iso) { const n = new Date(); this.hh = n.getHours(); this.mm = n.getMinutes(); }
            this.commit(c.iso);
            if (!this.cfg.time) this.close();
        },
        setTime(h, m) {
            this.hh = Math.min(23, Math.max(0, +en(h) || 0));
            this.mm = Math.min(59, Math.max(0, +en(m) || 0));
            if (this.iso) this.commit(this.iso);
        },
        goToday() {
            const t = this.today(), iso = isoOf(...t);
            if (!this.inRange(iso)) return;
            if (this.cfg.time) { const n = new Date(); this.hh = n.getHours(); this.mm = n.getMinutes(); }
            this.commit(iso);
            if (!this.cfg.time) this.close();
        },
        clear() { this.commit(''); this.close(); },

        // keyboard (RTL: ArrowRight is the previous day)
        key(e) {
            if (e.key === 'Escape') { if (this.open) { e.preventDefault(); e.stopPropagation(); this.close(); } return; }
            if (!this.open) {
                if (e.key === 'ArrowDown') { e.preventDefault(); this.show(); this.focusCell(); }
                return;
            }
            if (e.target === this.$refs.field && e.key === 'ArrowDown') { e.preventDefault(); this.focusCell(); return; }
            if (!e.target.classList.contains('jp-day')) return;
            const c = this.cur || [this.vy, this.vm, 1];
            const step = { ArrowRight: -1, ArrowLeft: 1, ArrowUp: -7, ArrowDown: 7 }[e.key];
            if (step !== undefined) { e.preventDefault(); this.goto(addDays(...c, step)); }
            else if (e.key === 'PageUp' || e.key === 'PageDown') {
                e.preventDefault();
                const n = (e.key === 'PageUp' ? -1 : 1) * (e.shiftKey ? 12 : 1);
                let m = c[1] - 1 + n; const y = c[0] + Math.floor(m / 12); m = ((m % 12) + 12) % 12;
                this.goto([y, m + 1, Math.min(c[2], dim(y, m + 1))]);
            } else if (e.key === 'Enter' || e.key === ' ') {
                e.preventDefault();
                this.pick({ d: c[2], iso: jIso(...c), off: !this.inRange(jIso(...c)) });
            }
        },
        goto(j) { this.cur = j; this.vy = j[0]; this.vm = j[1]; this.focusCell(); },
        focusCell(tries = 8) { // the grid re-renders asynchronously: wait until the cursor's cell exists
            const c = this.cur || [this.vy, this.vm, 1], want = `${fa(c[2])} ${MONTHS[c[1] - 1]} ${fa(c[0])}`;
            const b = this.$refs.pop && [...this.$refs.pop.querySelectorAll('.jp-day')].find((x) => x.getAttribute('aria-label') === want && !x.disabled);
            if (b) b.focus();
            else if (tries > 0) setTimeout(() => this.focusCell(tries - 1), 20);
        },
    });
})();
