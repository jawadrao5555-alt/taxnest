        // Shared by PRA and FBR. Poll events are ascending, recent calls are newest first.
        // Only the poll drives alerts. Opening or refreshing history must never replay one.
        _callerHistoryRead: 0,
        _callerClearRevision: 0,
        _callerClearing: 0,
        openCallerLog() {
            this.showCallerLog = true;
            this.callerLog = this.callerLog.filter(row => row.local);
            return this.loadCallerLog();
        },
        markCallerLogSeen() {
            if (!this.showCallerLog) return;
            this.callerSeenId = this.callerLog.reduce((id, row) => Math.max(id, Number(row.id) || 0), this.callerSeenId);
            this.callerUnseen = 0;
            try { localStorage.setItem('tn_caller_seen_id:' + this._offlineCompanyId, String(this.callerSeenId)); } catch (_) {}
        },
        mergeCallerRows(rows) {
            // A LAN event and its cloud acknowledgement share a UUID, not an ID.
            // Keep distinct calls from the same number. Never group rows by phone.
            const cloud = new Map();
            const local = new Map();
            for (const row of rows) {
                if (row.local) {
                    if (row.uuid && row.at_ms > Date.now() - 86400000) local.set(row.uuid, row);
                    continue;
                }
                const id = Number(row.id);
                if (!Number.isSafeInteger(id) || id <= 0) continue;
                const old = cloud.get(id);
                cloud.set(id, old?.called_back && !row.called_back
                    ? { ...row, called_back: true, called_back_at: old.called_back_at }
                    : row);
            }
            for (const row of cloud.values()) if (row.uuid) local.delete(row.uuid);
            this.callerLog = [...local.values(), ...cloud.values()].sort((a, b) =>
                (b.at_ms || 0) - (a.at_ms || 0) || (Number(b.id) || 0) - (Number(a.id) || 0)
            ).slice(0, 30);
            this.markCallerLogSeen();
        },
        async loadCallerLog() {
            if (!this.showCallerLog || this._callerClearing) return;
            const read = ++this._callerHistoryRead;
            const cursor = this.callerLastId;
            const pending = this.callerPending;
            const previous = new Set(this.callerLog.map(row => row.id));
            this.callerLogLoading = !this.callerLog.length;
            try {
                const response = await fetch('{{ route($recentRoute, [], false) }}', { headers: { 'Accept': 'application/json' }, cache: 'no-store' });
                if (!response.ok) throw new Error('caller-recent');
                const data = await response.json();
                if (read !== this._callerHistoryRead || !this.showCallerLog) return;
                if (data?.enabled === false) { this.resetCallerHistory(); return; }
                if (!Array.isArray(data?.calls)) throw new Error('caller-recent');
                // A slow initial read cannot replace a newer ring or undo a callback.
                const live = this.callerLog.filter(row => row.local || (!previous.has(row.id) && Number(row.id) > cursor));
                this.mergeCallerRows([...data.calls, ...live]);
                if (this.callerLastId === cursor && this.callerPending === pending) this.applyCallerPending(data.pending);
            } catch (_) {
                if (read === this._callerHistoryRead && this.showCallerLog) this.showToast(window.TXT.network_error, 'error');
            } finally {
                if (read === this._callerHistoryRead) this.callerLogLoading = false;
            }
        },
        resetCallerHistory() {
            this._callerHistoryRead++;
            this.callerLogLoading = this.showCallerLog = false;
            this.callerLog = [];
            this.callerQueue = [];
            this.callerPopup = null;
            this.callerDialFallback = null;
            this.callerUnseen = this.callerPending = 0;
            clearTimeout(this._callerHideTimer);
        },
