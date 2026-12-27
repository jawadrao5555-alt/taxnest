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
        validContact(raw) {
            const phone = String(raw || '').trim(), n = digits(phone), key = canonical(phone);
            return /^[0-9+().\s-]+$/.test(phone) && n.length >= 10 && n.length <= 15
                && !!key && (!key.startsWith('923') || key.length === 12);
        },
        // A Local Core draft reserves a key before a Hold has ever been sent.
        // Never release an uncertain write, or discard its key to permit a change.
        contactLocked(ui) {
            return !!(ui.submitting || ui.payingHeldOrderId || ui.incomingEditBusy ||
                (ui.holdAttemptUuid && ui.holdAttemptUuid !== ui._editableHoldKey) ||
                (ui.payAttemptUuid && ui.payAttemptUuid !== ui._editablePayKey));
        },
        // A deliberate delivery destination belongs to the order. Re-selecting the
        // same profile must not replace it with the first address in the address book.
        retainedAddress(ui, row) {
            return row?.id && String(row.id) === String(ui.selectedCustomer?.id)
                ? ui.selectedDeliveryAddress || null : null;
        },
        savedProfile(ui, row) {
            const original = ui._savedOrderContact;
            return !!(row?.id && original?.id && String(row.id) === String(original.id) &&
                (ui.editingBillId || ui.recalledOrderId || ui.activeDraftId));
        },
        snapshotConflict(ui, row) {
            if (!this.savedProfile(ui, row)) return false;
            const original = ui._savedOrderContact;
            if (String(original.phone || '') === String(row.phone || '') &&
                String(original.name || '') === String(row.name || '')) return false;
            ui.showToast(ui.savedContactText || root.TXT.customer_contact_changed, 'error');
            return true;
        },
        // An explicit saved ID wins over a matching name, or a shared family number.
        canSwitch(ui, next) {
            const active = ui.selectedCustomer;
            if (this.snapshotConflict(ui, next)) return false;
            if (this.contactLocked(ui)) {
                ui.showToast(root.TXT.customer_contact_changed, 'error');
                return false;
            }
            if (!active || (active.id && String(active.id) === String(next?.id))) return true;
            const label = row => [row?.name, row?.phone, row?.address].filter(Boolean).join(' · ');
            return root.confirm([ui.replaceCustomerText || root.TXT.replace_order_customer,
                label(active), '→ ' + (label(next) || root.TXT.walk_in_customer)].join('\n'));
        },
        clearPicker(ui) {
            if (ui.customerLookupTimer) clearTimeout(ui.customerLookupTimer);
            if (ui.pickerSearchTimer) clearTimeout(ui.pickerSearchTimer);
            ui.customerLookupResult = null;
            ui.pickerServerResults = null;
            ui.customerSearch = '';
            ui.showCustomerPicker = false;
            ui.showQuickAdd = false;
            ui.quickCustomerPhone = ui.quickCustomerName = ui.quickCustomerAddress = '';
            ui.pickerRevision = (ui.pickerRevision || 0) + 1;
        },
        refreshStats(ui, customer, url) {
            ui.customerStats = null;
            if (!customer?.id || !customer.phone) return;
            const phone = customer.phone;
            this.lookupCaller(url, phone).then(data => {
                if (ui.selectedCustomer === customer && customer.phone === phone &&
                    data && Number(data.customer.id) === Number(customer.id)) ui.customerStats = data.stats || null;
            });
        },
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
