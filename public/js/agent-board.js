/*
 * Agent board «ارجاع روز»: all interaction is client-side and event-delegated, so the page carries one
 * handler instead of one per card. A move is a tiny Livewire call ($wire.moveCard) that validates and
 * saves; the card is then moved in the DOM here. The server never re-renders the board for a move.
 */
window.agentBoard = (cfg) => ({
    cfg,
    drag: null,
    over: null,
    refused: [],
    menu: null,
    busy: false,
    notes: {}, // «یادداشت‌های لید» already fetched, by card (type:id)
    smsCache: {}, // «ارسال پیام» options already fetched, by card (type:id)
    dlg: { c: null, key: null, at: '', course: '', reason: '', subject: '', content: '', err: '', notes: [], sms: null, tid: null, code: '', loading: false },

    fa(n) { return String(n).replace(/\d/g, (d) => '۰۱۲۳۴۵۶۷۸۹'[d]); },
    en(t) { return parseInt(String(t).replace(/[۰-۹]/g, (d) => '۰۱۲۳۴۵۶۷۸۹'.indexOf(d)).replace(/[^\d]/g, ''), 10) || 0; },
    // From the document, not $root: the dialogs are teleported to <body>, so a save there has the modal as $root
    // and the card never moved («پیگیری مجدد» and «عدم خرید» saved but stayed in their column until a reload).
    col(key) { return document.querySelector('.agb .agb-col[data-key="' + key + '"]'); },
    bump(col, d) {
        const el = col && col.querySelector('.agb-count');
        if (el) el.textContent = this.fa(Math.max(0, this.en(el.textContent) + d));
    },
    keyOf(card) { return card.closest('.agb-col').dataset.key; },

    // ---- drag and drop (one set of handlers on the board root) ----
    start(e) {
        const c = e.target.closest && e.target.closest('.agb-card');
        if (!c) return;
        this.drag = c;
        this.refused = (c.dataset.refuse || '').split(',').filter(Boolean);
        e.dataTransfer.effectAllowed = 'move';
        e.dataTransfer.setData('text/plain', c.dataset.t + ':' + c.dataset.i);
        c.classList.add('is-lifted');
        this.menu = null;
    },
    end() {
        if (this.drag) this.drag.classList.remove('is-lifted');
        this.drag = null; this.over = null; this.refused = [];
    },
    hover(e) {
        if (!this.drag) return;
        const col = e.target.closest('.agb-col');
        if (col) { e.preventDefault(); this.over = col.dataset.key; }
    },
    drop(e) {
        const col = e.target.closest('.agb-col');
        const card = this.drag;
        this.end();
        if (col && card) { e.preventDefault(); this.move(card, col.dataset.key); }
    },

    // ---- moving ----
    async move(card, key) {
        if (this.busy || this.keyOf(card) === key) return;
        this.busy = true;
        card.classList.add('is-saving');
        try {
            const r = await this.$wire.moveCard(card.dataset.t, parseInt(card.dataset.i, 10), key);
            if (r && r.ok) this.place(card, key, r.meta, r.late);
            else if (r && r.ask === 'follow') this.ask('follow', card, key);
            else if (r && r.ask === 'reject') this.ask('reject', card, key);
        } finally {
            card.classList.remove('is-saving');
            this.busy = false;
        }
    },
    place(card, key, meta, late) {
        const from = card.closest('.agb-col');
        const to = this.col(key);
        if (!to) return;
        const list = to.querySelector('.agb-cards');
        const empty = list.querySelector('.agb-empty');
        if (empty) empty.remove();
        list.prepend(card);
        this.bump(from, -1);
        this.bump(to, +1);
        if (!from.querySelector('.agb-card')) {
            from.querySelector('.agb-cards').insertAdjacentHTML('afterbegin', '<p class="agb-empty">' + this.cfg.empty + '</p>');
        }
        const when = card.querySelector('[data-when]');
        if (when) {
            when.dataset.orig = when.dataset.orig || when.textContent; // remember the server text once, so a later move can restore it
            when.textContent = meta || when.dataset.orig;
            when.classList.toggle('is-late', !!late);
        }
        card.classList.remove('is-overdue');
        card.classList.add('just-moved');
        setTimeout(() => card.classList.remove('just-moved'), 900);
    },
    // A rejected referral lands in «عدم خرید» as a locked card, like a reload would show it.
    lock(card) {
        card.querySelectorAll('.agb-actions, .agb-note, .agb-line, .agb-comm').forEach((el) => el.remove());
        card.draggable = false;
        card.setAttribute('draggable', 'false');
        card.dataset.refuse = this.cfg.columns.map((c) => c.key).join(',');
        card.title = this.cfg.lockClosed;
        const when = card.querySelector('[data-when]');
        if (when) when.insertAdjacentHTML('beforebegin', '<div class="agb-lock"><svg class="agb-ic"><use href="#ic-lock"/></svg>' + this.cfg.lockClosed + '</div>');
        this.place(card, 'lost', (card.querySelector('[data-when]')?.dataset.orig || card.querySelector('[data-when]')?.textContent));
        card.classList.add('is-compact');
    },

    // ---- the shared «انتقال به» menu ----
    allowed(key) {
        if (!this.menu) return false;
        const card = this.menu.card;
        return key !== this.keyOf(card) && !(card.dataset.t === 'oncall' && ['none', 'lost', 'waiting'].includes(key));
    },
    openMenu(btn) {
        const r = btn.getBoundingClientRect();
        this.menu = {
            card: btn.closest('.agb-card'),
            top: Math.min(r.bottom + 6, window.innerHeight - 260),
            right: Math.max(8, document.documentElement.clientWidth - r.right),
        };
    },
    pick(key) {
        const card = this.menu.card;
        this.menu = null;
        this.move(card, key);
    },

    // ---- delegated clicks ----
    click(e) {
        const b = e.target.closest('[data-act]');
        if (!b) { this.menu = null; return; }
        const card = b.closest('.agb-card');
        const act = b.dataset.act;
        if (act === 'move') { e.stopPropagation(); this.menu && this.menu.card === card ? (this.menu = null) : this.openMenu(b); }
        else if (act === 'note') this.ask('note', card);
        else if (act === 'sms') this.ask('sms', card);
        else if (act === 'dial') this.$wire.dial(b.dataset.phone);
    },

    // ---- dialogs (client-side; they open instantly and save with one small call) ----
    ask(kind, card, key) {
        this.menu = null;
        Object.assign(this.dlg, { c: card, key: key || null, at: '', course: '', reason: '', subject: '', content: '', err: '', notes: this.notes[this.noteKey(card)] || [], sms: this.smsCache[this.noteKey(card)] || null, tid: null, code: '', loading: false });
        this.$dispatch('open-modal', { id: 'board-' + kind });
        if (kind === 'note' && !this.notes[this.noteKey(card)]) this.loadNotes(card);
        if (kind === 'sms' && !this.dlg.sms) this.loadSms(card);
    },
    async loadSms(card) {
        this.dlg.loading = true;
        try {
            const o = await this.$wire.smsOptions(card.dataset.t, parseInt(card.dataset.i, 10));
            if (o && o.can) this.smsCache[this.noteKey(card)] = o;
            if (this.dlg.c === card) this.dlg.sms = o;
        } finally { if (this.dlg.c === card) this.dlg.loading = false; }
    },
    // ---- «ارسال پیام»: read-only preview filled here; unresolved slots show their label ----
    smsText(t) {
        const o = this.dlg.sms, L = this.cfg.labels;
        const v = { lead_name: o.lead, agent_name: o.agent.name, agent_code: o.agent.code, discount_code: this.dlg.code.trim() };
        return t.preview.replace(/\{([^{}]*)\}/g, (m, k) => v[k] || '«' + (L[k] || k) + '»');
    },
    smsParts(text) {
        const n = [...text].length;
        return /[^\x00-\x7F]/.test(text) ? (n <= 70 ? 1 : Math.ceil(n / 67)) : (n <= 160 ? 1 : Math.ceil(n / 153));
    },
    smsNeedsCode() {
        const o = this.dlg.sms;
        return !!(o && this.dlg.tid && o.templates.some((t) => t.id === this.dlg.tid && t.needs_discount_code));
    },
    async sendSms() {
        this.dlg.err = '';
        if (!this.dlg.tid) { this.dlg.err = this.cfg.needTemplate; return; }
        const code = this.smsNeedsCode() ? this.dlg.code.trim() : null;
        if (code !== null && !/^[A-Za-z0-9_-]{2,30}$/.test(code)) { this.dlg.err = this.cfg.badCode; return; }
        this.busy = true;
        try {
            const r = await this.$wire.sendSms(this.dlg.c.dataset.t, parseInt(this.dlg.c.dataset.i, 10), this.dlg.tid, code);
            if (r && r.ok) { this.smsSeen(this.dlg.c, r.at); this.shut('sms'); }
        } finally { this.busy = false; }
    },
    smsSeen(card, at) {
        let m = card.querySelector('[data-sms]');
        if (!m) {
            m = document.createElement('div');
            m.className = 'agb-meta';
            m.setAttribute('data-sms', '');
            card.querySelector('[data-when]').after(m);
        }
        m.textContent = this.cfg.smsOn + ' ' + at;
    },
    noteKey(card) { return card.dataset.t + ':' + card.dataset.i; },
    async loadNotes(card) {
        const list = await this.$wire.leadNotes(card.dataset.t, parseInt(card.dataset.i, 10));
        this.notes[this.noteKey(card)] = list;
        if (this.dlg.c === card) this.dlg.notes = list;
    },
    // The card shows the lead's newest note subject, like a reload would.
    preview(card, text) {
        let p = card.querySelector('.agb-note');
        if (!p) {
            p = document.createElement('p');
            p.className = 'agb-note';
            const at = card.querySelector('.agb-actions');
            if (!at) return;
            at.before(p);
        }
        p.textContent = text;
    },
    shut(kind) { this.$dispatch('close-modal', { id: 'board-' + kind }); },
    async saveFollow() {
        if (!this.dlg.at) { this.dlg.err = this.cfg.needDate; return; }
        this.busy = true;
        try {
            const r = await this.$wire.saveFollowUp(parseInt(this.dlg.c.dataset.i, 10), this.dlg.at);
            if (r && r.ok) { this.place(this.dlg.c, this.dlg.key, r.meta, r.late); this.shut('follow'); }
        } finally { this.busy = false; }
    },
    async saveReject() {
        if (!this.dlg.course || !this.dlg.reason) { this.dlg.err = this.cfg.needReason; return; }
        this.busy = true;
        try {
            const r = await this.$wire.confirmReject(parseInt(this.dlg.c.dataset.i, 10), this.dlg.course, this.dlg.reason);
            if (r && r.ok) { this.lock(this.dlg.c); this.shut('reject'); }
        } finally { this.busy = false; }
    },
    async saveNote() {
        if (!this.dlg.subject.trim() || !this.dlg.content.trim()) { this.dlg.err = this.cfg.needNote; return; }
        this.busy = true;
        try {
            const r = await this.$wire.saveNote(this.dlg.c.dataset.t, parseInt(this.dlg.c.dataset.i, 10), this.dlg.subject, this.dlg.content);
            if (r && r.ok) {
                const k = this.noteKey(this.dlg.c);
                if (r.note && this.notes[k]) this.notes[k] = [r.note, ...this.notes[k]];
                this.preview(this.dlg.c, this.dlg.subject);
                this.shut('note');
            }
        } finally { this.busy = false; }
    },
});
