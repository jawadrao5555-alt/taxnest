/* Shared search identity only; never rewrites saved customer or bill snapshots. */
(function (root) {
    'use strict';
    const digits = value => String(value || '').replace(/\D/g, '');
    function canonical(raw) {
        let n = digits(raw);
        if (n.startsWith('00')) n = n.slice(2);
        if (n.startsWith('920') && n.length === 13) n = '92' + n.slice(3);
        if (n.startsWith('92')) return n.length >= 11 && n.length <= 12 ? n : null;
        if (n.startsWith('0')) { n = '92' + n.slice(1); return n.length >= 11 && n.length <= 12 ? n : null; }
        if (n.startsWith('3') && n.length === 10) return '92' + n;
        return n.length >= 10 && n.length <= 15 ? n : null;
    }
    root.TNPosPhone = {
        canonical,
        verifiedCallerMatch(event) {
            const phone = canonical(event?.phone);
            const match = event?.match;
            return phone && match && match.matched_by !== 'name' && canonical(match.phone) === phone ? match : null;
        },
        async lookupCaller(url, phone) {
            const key = canonical(phone);
            if (!key) return null;
            try {
                const response = await fetch(url + '?phone=' + encodeURIComponent(phone), { headers: { 'Accept': 'application/json' } });
                if (!response.ok) return null;
                const data = await response.json();
                return data.found && !data.ambiguous && data.customer?.id && canonical(data.customer.phone) === key ? data : null;
            } catch (_) {
                return null;
            }
        },
        matches(value, query) {
            const term = String(query || '').trim();
            if (!/^[0-9+().\s-]+$/.test(term)) return false;
            const key = digits(term);
            if (key.length < 3) return false;
            const full = canonical(term);
            return full ? canonical(value) === full : digits(value).includes(key);
        }
    };
})(typeof window === 'undefined' ? globalThis : window);
