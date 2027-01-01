// Only pages that rendered an authorized bell participate. The history GET is
// authoritative. Tab messages only invalidate a snapshot and never mark a read.
(() => {
    const bell = document.querySelector('[data-notice-bell]');
    const control = bell?.querySelector('[data-notice-refresh]');
    const history = document.querySelector('[data-tn-whats-new-history]');
    if (!control || !history) return;

    const { noticeRefresh, context, prompt } = control.dataset;
    const rows = bell.querySelector('[data-notice-rows]');
    const initial = new Set(Array.from(rows.querySelectorAll('[data-notice-id]'), el => Number(el.dataset.noticeId)));
    const shown = new Set();
    let revision = '', generation = 0, running = false, stopped = false;
    let last = 0, pending = null, retry, channel;
    const visible = element => element?.getClientRects().length > 0;
    const available = () => !stopped && !document.hidden && navigator.onLine !== false;
    const reading = () => visible(bell.querySelector('[data-notice-menu]'))
        || history.querySelector('[data-notice-busy="yes"]');
    const busy = () => reading() || !document.hasFocus()
        || bell.contains(document.activeElement)
        || (prompt === 'modal' && document.activeElement?.matches('input, textarea, select, [contenteditable="true"]'))
        || Array.from(document.querySelectorAll('dialog[open], [role="dialog"], [aria-modal="true"], [role="alertdialog"], .modal, .fixed.inset-0')).some(visible);

    function offer() {
        clearTimeout(retry);
        if (!pending || !available() || !['modal', 'preview'].includes(prompt)) return;
        if (Date.now() - last > 30000) return refresh();
        if (busy()) {
            retry = setTimeout(offer, 2500);
            return;
        }
        const id = pending;
        pending = null;
        shown.add(id);
        window.dispatchEvent(new CustomEvent(prompt === 'preview' ? 'notice-preview' : 'notice-arrived', { detail: id }));
    }

    async function refresh() {
        if (!available() || running || Date.now() - last < 15000) return;
        if (reading()) {
            clearTimeout(retry);
            retry = setTimeout(refresh, 5000);
            return;
        }
        running = true;
        last = Date.now();
        pending = null;
        const ticket = generation;
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 12000);
        try {
            const response = await fetch(noticeRefresh, {
                credentials: 'same-origin', cache: 'no-store', redirect: 'error', signal: controller.signal,
                headers: { Accept: 'application/json', 'X-Notice-Context': context, 'X-Notice-Revision': revision },
            });
            if ([401, 403, 404, 409].includes(response.status)) {
                stopped = true;
                bell.hidden = true;
                bell.style.display = 'none';
                return;
            }
            if (!response.ok) return;
            const data = await response.json();
            if (!available() || generation !== ticket || data.context !== context || !data.revision) return;
            if (reading()) {
                setTimeout(refresh, 16000);
                return;
            }
            if (data.revision !== revision) {
                if (!Array.isArray(data.unread) || typeof data.rows !== 'string' || typeof data.details !== 'string') return;
                // Only the same-origin, server-rendered Blade fragments. Preserve
                // the page's original acknowledgement endpoint and bell root.
                const template = document.createElement('template');
                template.innerHTML = data.details;
                const details = template.content.querySelector('[data-tn-whats-new-history]');
                if (!details) return;
                history.replaceChildren(...details.childNodes);
                rows.innerHTML = data.rows;
                revision = data.revision;
                bell.dispatchEvent(new CustomEvent('notice-snapshot', { detail: data.unread }));
            }
            const id = data.popup;
            if (Number.isSafeInteger(id) && !initial.has(id) && !shown.has(id)
                && history.querySelector('[data-whats-new-detail-id="' + id + '"]')) {
                pending = id;
                // Allow Alpine's mutation observer to bind the new details first.
                retry = setTimeout(offer, 100);
            }
        } catch {
            // Transient failures leave the last good snapshot intact.
        } finally {
            clearTimeout(timeout);
            running = false;
        }
    }

    function invalidate() {
        generation++;
        revision = '';
        pending = null;
    }
    try {
        channel = new BroadcastChannel('tn-bell-' + context);
        channel.onmessage = () => {
            invalidate();
            setTimeout(refresh, Math.max(0, 15000 - (Date.now() - last)));
        };
    } catch { /* Older WebViews use the normal refresh. */ }
    window.addEventListener('whats-new-seen', () => {
        invalidate();
        channel?.postMessage('refresh');
    });
    window.addEventListener('online', refresh);
    window.addEventListener('focus', refresh);
    window.addEventListener('pageshow', event => { if (event.persisted) refresh(); });
    document.addEventListener('visibilitychange', refresh);
    setInterval(refresh, 90000 + Math.floor(Math.random() * 15000));
})();
