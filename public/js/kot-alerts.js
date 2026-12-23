// The seen list affects only the short announcement. Job evidence comes from
// the server on every poll. No order contents or printer names are persisted.
window.kotAlerts = function (scope, endpoint, csrf) {
    const key = 'tn.kot.seen.1.' + scope;
    const seen = new Set();
    let timer;
    function readSeen() {
        try {
            const stored = JSON.parse(localStorage.getItem(key));
            if (Array.isArray(stored)) stored.forEach(id => seen.add(id));
        } catch {}
    }
    return {
        notice: false, busy: false, message: '', confirmed: {},
        init() {
            this.$watch('kotStatusJobs', rows => this.observe(rows));
            this.observe(this.kotStatusJobs);
        },
        destroy() { clearTimeout(timer); },
        received(row) { return row.received || this.confirmed[row.fingerprint]; },
        get unresolved() {
            return this.kotStatusJobs.filter(j => !this.received(j) &&
                ['action_required', 'waiting', 'no_document'].includes(j.state));
        },
        get attentionCount() {
            const current = this.unresolved;
            const failures = current.filter(j => j.state === 'action_required').length;
            return current.length - failures + Math.max(failures, this.kotStatusMeta?.open || 0);
        },
        observe(rows) {
            // Browsing older failures must not announce them as new.
            if (this.kotStatusMeta?.page > 1) return this.dismiss();
            readSeen();
            const open = rows.filter(j => !this.received(j) &&
                ['action_required', 'waiting', 'no_document'].includes(j.state));
            if (!open.length) return this.dismiss();
            const fresh = open.filter(j => j.fingerprint && !seen.has(j.fingerprint));
            if (!fresh.length) return;
            fresh.forEach(j => seen.add(j.fingerprint));
            try { localStorage.setItem(key, JSON.stringify([...seen].slice(-2048))); } catch {}
            this.dismiss();
            this.notice = true;
            timer = setTimeout(() => this.dismiss(), 5000);
        },
        dismiss() { clearTimeout(timer); this.notice = false; },
        async confirmSlip(row) {
            if (this.busy || !row.can_confirm || this.received(row)) return;
            this.busy = true;
            this.message = '';
            try {
                const res = await fetch(endpoint, {
                    method: 'POST', headers: {
                        'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf,
                    },
                    body: JSON.stringify({ job_id: row.id, fingerprint: row.fingerprint, slip_received: true }),
                });
                if (!res.ok || (await res.json()).received !== true) throw Error();
                this.confirmed[row.fingerprint] = true;
                if (this.kotStatusMeta?.open > 0) this.kotStatusMeta.open--;
                this.kotActionRequired = this.kotActionRequired.filter(j => j.id !== row.id);
                this.message = 'Slip receipt recorded for job #' + row.id + '. Printer result unchanged.';
                if (!this.unresolved.length) this.dismiss();
            } catch {
                this.message = 'Confirmation not verified. Check the latest job status.';
            } finally {
                this.busy = false;
                void this.loadKotAttention();
            }
        },
    };
};
