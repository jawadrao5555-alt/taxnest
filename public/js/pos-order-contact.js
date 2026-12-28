// Shared order contact editor. Every choice is explicit. Keep typed values out of the
// active order until a confirmed action succeeds on the same cart and customer.
(function (root) {
    'use strict';
    const byId = () => document.getElementById('tn-order-contact');
    const phone = root.TNPosPhone;
    const summary = row => [row?.name, row?.phone, row?.address].filter(Boolean).join(' · ');
    const blocked = ui => phone.contactLocked(ui);

    function open(ui, customer) {
        const dialog = byId();
        if (dialog.open) return;
        const labels = JSON.parse(dialog.dataset.labels);
        if (blocked(ui)) { ui.showToast(labels.locked, 'error'); return; }
        const field = key => dialog.querySelector('[data-field="' + key + '"]');
        const action = key => dialog.querySelector('[data-action="' + key + '"]');
        const fields = dialog.querySelector('fieldset');
        const tel = fields.querySelector('[name=phone]');
        const name = fields.querySelector('[name=name]');
        const address = fields.querySelector('[name=address]');
        const api = dialog.dataset.api;
        const fbr = api.startsWith('/fbr-pos/');
        const delivery = fbr ? ui.orderType === 'delivery' : ui.hasDeliveryPortion();
        const start = ui.selectedCustomer, cart = ui.cart, orderType = ui.orderType;
        const original = { ...customer };
        const previous = { ...start };
        const savedSnapshot = phone.savedProfile(ui, original);
        const destination = ui.selectedDeliveryAddress || '';
        const sourceNumber = String(original.phone || '').trim();
        tel.maxLength = fbr ? 20 : 30;
        const initialName = String(original.name || '').trim();
        let addressTouched = false, revision = 0, pending, saving = false, timer;
        const number = () => tel.value.trim();
        const same = () => sourceNumber === number() || (phone.validContact(number()) && !!phone.canonical(sourceNumber) &&
            phone.canonical(sourceNumber) === phone.canonical(number()));
        const current = () => dialog.open && ui.cart === cart && ui.orderType === orderType &&
            ui.selectedCustomer === start && start?.id === previous.id && start?.phone === previous.phone &&
            start?.name === previous.name && (ui.selectedDeliveryAddress || '') === destination && !blocked(ui);
        const notify = text => { field('notice').textContent = text; };
        const busy = value => {
            saving = value;
            fields.disabled = value;
            for (const button of dialog.querySelectorAll('button')) button.disabled = value;
        };
        function invalidate() {
            ++revision;
            clearTimeout(timer);
            pending?.abort();
            pending = null;
            field('matches').replaceChildren();
            field('manage').hidden = true;
            for (const key of ['update', 'create', 'once', 'retry']) action(key).hidden = true;
        }
        function guardShortcut(event) {
            // F5 normally means Hold at the counter. Keep it from reloading the page,
            // even when a save has temporarily disabled every focusable control.
            if (dialog.open && (/^F\d+$/.test(event.key) ||
                ((event.ctrlKey || event.metaKey) && /^[serp]$/i.test(event.key)))) {
                event.preventDefault();
                event.stopPropagation();
            }
        }
        function close() {
            root.removeEventListener('keydown', guardShortcut, true);
            invalidate();
            dialog.close();
            dialog.oncancel = dialog.onkeydown = tel.oninput = address.oninput = name.oninput = null;
            for (const button of dialog.querySelectorAll('button')) button.onclick = null;
        }
        function fail(text) {
            invalidate();
            notify(text);
            action('retry').hidden = false;
        }
        async function request(path, body, method = 'POST') {
            const controller = new AbortController();
            pending = controller;
            const timeout = setTimeout(() => controller.abort(), 12000);
            try {
                const replaceDefault = path === 'default-address';
                const url = replaceDefault ? '/pos/customers/' + original.id + '/addresses/0' : api + path;
                const res = await fetch(url, {
                    ...(replaceDefault ? {redirect:'error'} : {}),
                    method, cache: 'no-store', signal: controller.signal,
                    headers: { 'Content-Type': 'application/json', Accept: 'application/json',
                        'X-CSRF-TOKEN': dialog.dataset.csrf },
                    body: JSON.stringify(body),
                });
                const data = await res.json();
                return { ok: res.ok, data, status: res.status };
            } finally {
                clearTimeout(timeout);
                if (pending === controller) pending = null;
            }
        }
        function addressFor(row) {
            if (!delivery) return '';
            if ((addressTouched && address.value.trim()) || (row?.id && (row.id === original.id || row.id === previous.id)) || (!row?.id && same())) {
                return address.value.trim() || phone.retainedAddress(ui, row) || (row?.id ? row.address || '' : '');
            }
            return row?.address || '';
        }
        function apply(row, mode) {
            const editing = mode === 'update';
            const chosenAddress = addressFor(row);
            if (editing || mode === 'create') {
                for (const rows of [ui.allCustomers, ui.customerPhoneResults, ui.pickerServerResults]) {
                    if (Array.isArray(rows)) {
                        rows.filter(item => item.id === row.id).forEach(item => Object.assign(item, row));
                    }
                }
                if (mode === 'create' && !ui.allCustomers.some(item => item.id === row.id)) {
                    ui.allCustomers.push({ ...row });
                }
            }
            const sameProfile = row.id && row.id === previous.id;
            // Keep an order address separate from the customer's saved address book.
            if (sameProfile) Object.assign(start, row);
            else ui.selectedCustomer = { ...row };
            const selected = ui.selectedCustomer;
            if (fbr && !sameProfile) ui.customerNtn = '';
            ui.customerPhoneQuery = [row.name, row.phone].filter(Boolean).join(' · ');
            ui.customerPhoneResults = [];
            ui.customerPhoneDropdown = ui.showNewCustomerInline = ui.showNewCustomerModal = false;
            ui._callerCustomerDraft = null;
            ui.customerAddresses = [];
            ui.selectedDeliveryAddress = chosenAddress;
            ui.showAddrNew = false;
            ui.newAddrText = ui.newAddrLabel = '';
            if (fbr) {
                ui.pendingAddrRestore = null;
                // The FBR watcher loads addresses when the object changes.
                if (sameProfile && delivery) ui.loadCustomerAddresses();
                else ui._typedAddressCustomer = selected;
            } else if (delivery) {
                ui.loadCustomerAddresses(chosenAddress || null);
            }
            phone.clearPicker(ui);
            if (!sameProfile || previous.phone !== row.phone) {
                phone.refreshStats(ui, selected, fbr ? '/fbr-pos/api/customer-lookup' : '/pos/restaurant/api/customer-lookup');
            }
            if (ui.guidedFlow) ui.flowStep = 'items';
            close();
            const message = mode === 'once' ? labels.onceDone : mode === 'use' ? labels.selected : labels.saved;
            const orderAddress = editing && delivery && addressTouched && chosenAddress &&
                chosenAddress !== destination;
            const addressOnly = orderAddress && row.phone === sourceNumber && row.name === initialName;
            const feedback = addressOnly ? labels.address : orderAddress ? message + ' · ' + labels.address : message;
            ui.showToast(feedback + ' · ' + row.phone, 'success');
        }
        function showChoices(data) {
            const matches = (data.matches || []).filter(row => row.id && phone.matches(row.phone, number()));
            const available = data.status === 'available';
            if (data.status === 'matched' && !matches.length) { fail(labels.failed); return; }
            notify(labels[data.status] || labels.failed);
            const canCorrect = original.id && !savedSnapshot && available && data.can_edit_phone;
            action('update').hidden = !canCorrect;
            action('create').hidden = !available;
            if (available && savedSnapshot) notify(labels.snapshot + ' ' + labels.available);
            else if (available && original.id && !data.can_edit_phone) notify(labels.available + ' ' + labels.noEdit);
            if (['inactive', 'ambiguous'].includes(data.status) && data.manage_url && /^\/(?:pos|fbr-pos)\/customers(?:\?|$)/.test(data.manage_url)) {
                field('manage').href = data.manage_url;
                field('manage').hidden = false;
            }
            action('retry').hidden = !['inactive', 'ambiguous'].includes(data.status);
            const expected = number();
            for (const row of matches) {
                const card = document.createElement('section');
                const button = document.createElement('button');
                card.textContent = summary(row) + '\n#' + row.id + ' · ' + labels.orders + ' ' + row.total_orders + '\n';
                button.type = 'button';
                button.dataset.action = 'use';
                button.textContent = labels.use;
                button.onclick = async () => {
                    if (saving || !current() || number() !== expected) { fail(labels.changed); return; }
                    if (phone.snapshotConflict(ui, row)) { notify(labels.snapshot); return; }
                    const chosen = addressFor(row);
                    if (!root.confirm([labels.replace, summary(row), delivery ? labels.checkAddress + ' ' + chosen : ''].filter(Boolean).join('\n'))) return;
                    busy(true);
                    try {
                        // A second counter could have reassigned, disabled or corrected this profile.
                        const { ok, data: fresh } = await request('resolve', {phone: expected});
                        const active = ok && fresh.matches?.find(item => item.id === row.id);
                        if (!current() || !active || active.name !== row.name || active.address !== row.address ||
                            active.phone !== row.phone || fresh.status !== data.status) { fail(labels.changed); return; }
                        apply(active, 'use');
                    } catch (_) { fail(labels.failed); }
                    finally { busy(false); }
                };
                card.append(button);
                field('matches').append(card);
            }
        }
        // The address book can change independently of this order. Never promote
        // a destination during ordinary contact edits, selection or retry.
        function canReplaceDefault() {
            return api.startsWith('/pos/') && delivery && current() && ui.hasDeliveryPortion() &&
                !savedSnapshot && !ui.editingBillId && !ui.incomingOrderId && !ui.recalledOrderId && !ui.activeDraftId &&
                Number.isSafeInteger(original.id) && original.id > 0 && original.id === previous.id &&
                original.phone === previous.phone && original.name === previous.name &&
                start.address === original.address && !!original.address?.trim() && !!initialName &&
                number() === sourceNumber && phone.validContact(sourceNumber) && name.value.trim() === initialName;
        }
        function offerDefault() {
            if (!canReplaceDefault()) return;
            const button = document.createElement('button');
            button.type = 'button';
            button.dataset.action = 'default-address';
            button.textContent = labels.updateDefault || 'Update default address';
            button.onclick = async () => {
                if (saving || !canReplaceDefault()) return;
                const text = address.value.trim();
                if (!text || text === original.address.trim() || text.length > 500) {
                    notify(labels.enterDefault || 'Enter a different address (up to 500 characters).');
                    return;
                }
                const version = revision;
                const valid = () => version === revision && canReplaceDefault() && address.value.trim() === text;
                const denied = labels.defaultDenied || 'Updating the default requires customer management access.';
                busy(true);
                try {
                    notify(labels.checking);
                    const check = await request('resolve', {phone:sourceNumber, check_default_address:true});
                    if (!valid()) { notify(labels.changed); return; }
                    if (check.status === 403 || check.data?.can_update_default_address === false) { notify(denied); return; }
                    if (!check.ok || check.data?.can_update_default_address !== true) { notify(labels.failed); return; }
                    const row = check.data.matches?.[0];
                    if (check.data.status !== 'matched' || check.data.matches?.length !== 1 ||
                        row?.id !== original.id || row.phone !== original.phone || row.name !== original.name ||
                        row.address !== original.address) { notify(labels.changed); return; }
                    if (!root.confirm([button.textContent + '?', summary(row), '→ ' + text].join('\n'))) {
                        notify(labels.same); return;
                    }
                    if (!valid()) { notify(labels.changed); return; }
                    notify(labels.saving);
                    const {ok, data, status} = await request('default-address', {
                        address:text, expected_address:original.address, expected_label:null,
                        checkout_identity:{id:original.id, name:initialName, phone:sourceNumber}
                    }, 'PATCH');
                    if (!valid()) { notify(labels.changed); return; }
                    if (status === 403) { notify(denied); return; }
                    if (!ok || data?.success !== true || data.customer_id !== original.id ||
                        data.address?.id !== 0 || data.address.address !== text) {
                        notify(status === 409 ? labels.changed : status === 422 ? data?.message || labels.failed : labels.failed);
                        return;
                    }
                    // Only the address changed. Keep the current identity, lines and payment context.
                    for (const rows of [ui.allCustomers, ui.customerPhoneResults, ui.pickerServerResults]) {
                        if (Array.isArray(rows)) for (const item of rows) {
                            if (item.id === row.id && item.phone === row.phone && item.name === row.name &&
                                item.address === original.address) item.address = text;
                        }
                    }
                    start.address = text;
                    ui.selectedDeliveryAddress = text;
                    close();
                    ui.loadCustomerAddresses(text);
                    ui.showToast(labels.defaultSaved || 'Default address updated', 'success');
                } catch (_) { if (dialog.open) notify(labels.failed); }
                finally { busy(false); }
            };
            field('matches').append(button);
        }
        function check() {
            invalidate();
            if (!current()) { notify(labels.changed); return; }
            // Never copy one customer's saved location to a different profile by default.
            if (!addressTouched) address.value = same() && original.phone ? destination : '';
            if (sourceNumber && initialName === sourceNumber && !name.dataset.edited) name.value = number();
            const valid = phone.validContact(number()) && number().length <= tel.maxLength;
            action('once').hidden = !valid || !!ui.editingBillId || !!ui.incomingOrderId;
            if (original.id && same()) {
                action('update').hidden = savedSnapshot;
                notify(savedSnapshot ? labels.snapshot : labels.same);
                offerDefault();
                return;
            }
            if (!valid) { notify(labels.invalid); return; }
            notify(labels.checking);
            const version = revision, value = number();
            timer = setTimeout(async () => {
                try {
                    const { ok, data } = await request('resolve', {phone: value});
                    if (version !== revision || !dialog.open || value !== number()) return;
                    if (!current()) { fail(labels.changed); return; }
                    if (!ok) { fail(data.message || labels.failed); return; }
                    showChoices(data);
                } catch (_) {
                    if (version === revision && dialog.open) {
                        fail(labels.failed);
                        // An offline, bill-only contact never enters the profile sync queue.
                        if (current() && !ui.editingBillId && !ui.incomingOrderId) action('once').hidden = false;
                    }
                }
            }, 220);
        }
        async function save(mode) {
            if (saving || action(mode).hidden) return;
            if (!current()) { fail(labels.changed); return; }
            const value = number(), entered = name.value.trim(), editing = mode === 'update';
            const rename = editing && same();
            if (!rename && (!phone.validContact(value) || value.length > tel.maxLength)) { check(); return; }
            if ((editing || (fbr && mode === 'create')) && !entered) {
                notify(labels.required); name.focus(); return;
            }
            if (editing && savedSnapshot) { notify(labels.snapshot); return; }
            const row = { id: null, name: entered || value, phone: value, address: '' };
            const chosen = editing && !addressTouched ? destination : addressFor(editing ? original : row);
            const prompt = mode === 'once' ? labels.oncePrompt : editing ? labels.correct : labels.createPrompt;
            if (!rename && !root.confirm([prompt, editing ? sourceNumber + ' → ' + value : summary(row),
                delivery && chosen ? labels.checkAddress + ' ' + chosen : ''].filter(Boolean).join('\n'))) return;
            if (mode === 'once') { apply(row, mode); return; }
            const url = editing ? encodeURIComponent(original.id) + (rename ? '/name' : '/contact') : 'create';
            const body = editing
                ? { name: entered, expected_name: initialName, expected_phone: sourceNumber || null }
                : { name: entered || null, phone: value, address: chosen || null };
            if (editing && !rename) body.phone = value;
            busy(true);
            invalidate();
            notify(labels.saving);
            try {
                const { ok, data, status } = await request(url, body, editing ? 'PATCH' : 'POST');
                if (!current()) { fail(labels.changed); return; }
                if (!ok || !data.success) {
                    if (status === 422 && data.matches && data.status !== 'available') showChoices(data);
                    else fail(data.message || labels.failed);
                    return;
                }
                const saved = data.customer;
                if (!saved?.id || (editing && original.id !== saved.id) ||
                    (rename ? (saved.phone || '') !== sourceNumber : !phone.matches(saved.phone, value))) {
                    fail(labels.changed); return;
                }
                if (editing && !addressTouched) address.value = destination;
                apply(saved, mode);
            } catch (_) { fail(labels.failed); }
            finally { busy(false); }
        }
        tel.value = sourceNumber;
        name.value = initialName;
        delete name.dataset.edited;
        name.oninput = () => {
            name.dataset.edited = '1';
            if (!fbr && delivery && original.id && same() && !saving) check();
        };
        address.value = delivery ? destination : '';
        address.oninput = () => { addressTouched = true; };
        field('destination').hidden = !delivery;
        field('current').textContent = [labels.current + ' · ' + summary(previous),
            ui.customerStats ? labels.orders + ' ' + ui.customerStats.total_orders : ''].filter(Boolean).join('\n');
        field('current').hidden = !start;
        dialog.oncancel = event => { event.preventDefault(); if (!saving) close(); };
        dialog.onkeydown = event => event.stopPropagation();
        action('cancel').onclick = close;
        action('retry').onclick = check;
        for (const mode of ['update', 'create', 'once']) action(mode).onclick = () => save(mode);
        tel.oninput = check;
        busy(false);
        dialog.showModal();
        root.addEventListener('keydown', guardShortcut, true);
        check();
        tel.focus();
        tel.select();
    }
    root.TNOrderContact = { supported: () => typeof byId()?.showModal === 'function', open };
})(window);
