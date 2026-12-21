'use strict';

function isOfflineStatus(status) {
    return status === 7 || (typeof status === 'string' && status.trim() === '7');
}

function isWorkOffline(value) {
    return value === true || value === 1 ||
        (typeof value === 'string' && /^(?:true|1)$/i.test(value.trim()));
}

function printerNames(printers) {
    const available = new Set();
    const offline = new Set();
    for (const printer of Array.isArray(printers) ? printers : []) {
        if (!printer) continue;
        const name = String(printer.name || printer.Name || '').trim().toLocaleLowerCase('en-US');
        if (!name) continue;
        // A conflicting offline observation wins for this inventory read only.
        if (printer.readinessUnavailable === true || isWorkOffline(printer.workOffline) || isWorkOffline(printer.WorkOffline) ||
            isOfflineStatus(printer.printerStatus) || isOfflineStatus(printer.PrinterStatus)) {
            offline.add(name);
            available.delete(name);
        } else if (!offline.has(name)) {
            available.add(name);
        }
    }
    return available;
}

// The idle print monitor polls every minute. An unavailable or retained older
// inventory cannot support readiness even when it still has matching queues.
function currentPrinterInventory(history, now = Date.now()) {
    if (!history || !['online', 'event_log_unavailable', 'printer_inventory_only'].includes(history.health) ||
        !Number.isFinite(history.lastChecked) || history.lastChecked > now ||
        now - history.lastChecked > 120_000 || !Array.isArray(history.printers)) return [];
    if (history.health === 'printer_inventory_only') {
        return history.printers.map(printer => ({ ...printer,
            readinessUnavailable: ![3, 4, 5].includes(Number(printer?.printerStatus)),
        }));
    }
    return history.printers;
}

function snapshotReadiness(snapshot, printers, deviceId) {
    const checks = {
        snapshot: false,
        menu: false,
        taxes: false,
        permissions: false,
        printers: false,
    };
    const fail = (status) => ({ ready: false, status, checks });

    if (!snapshot || !snapshot.bootstrap || !Number.isInteger(snapshot.bootstrap.revision) ||
        snapshot.bootstrap.revision < 1 || !/^[a-f0-9]{64}$/.test(String(snapshot.bootstrap.hash || ''))) {
        return fail('snapshot_required');
    }
    checks.snapshot = true;

    const catalog = snapshot.catalog;
    if (!catalog || typeof catalog !== 'object' || Array.isArray(catalog) ||
        !Array.isArray(catalog.products) || !Array.isArray(catalog.taxes)) {
        return fail('snapshot_incomplete');
    }
    if (!catalog.products.length || catalog.products.some((product) =>
        !product || typeof product !== 'object' || String(product.id || '').trim() === '')) {
        return fail('menu_unavailable');
    }
    checks.menu = true;
    checks.taxes = true;

    const settings = snapshot.settings;
    if (!settings || !Array.isArray(settings.allowed_actions) || !settings.allowed_actions.length ||
        settings.allowed_actions.some((action) => typeof action !== 'string' || !action.trim())) {
        return fail('permissions_unavailable');
    }
    checks.permissions = true;

    const print = settings.print && typeof settings.print === 'object' ? settings.print : {};
    // Older authenticated snapshots predate the explicit boolean. The KOT
    // drain still treats a saved kitchen queue as automatic unless printing
    // was explicitly disabled, so readiness must enforce the same contract.
    const automaticPrinting = print.silent_print_enabled === true ||
        (print.silent_print_enabled !== false && String(print.kot_printer || '').trim() !== '');
    if (automaticPrinting) {
        const required = [print.kot_printer];
        if (print.counter_kot_enabled === true) required.push(print.counter_kot_printer);
        if (required.some((name) => !String(name || '').trim())) return fail('printer_configuration_incomplete');
        // The same Windows queue name can exist on several PCs. The local KOT
        // drain refuses an assigned device mismatch, so pairing must not claim
        // this PC can print while the cloud is unavailable.
        const assigned = [print.kot_printer_device];
        if (print.counter_kot_enabled === true) assigned.push(print.counter_kot_printer_device);
        if (assigned.some((id) => id && String(id) !== String(deviceId || ''))) {
            return fail('printer_device_mismatch');
        }
        const installed = printerNames(printers);
        if (!installed.size || required.some((name) => !installed.has(String(name).trim().toLocaleLowerCase('en-US')))) {
            return fail('printer_unavailable');
        }
    }
    checks.printers = true;
    return { ready: true, status: 'ready', checks };
}

function localCoreReadinessStatus(input) {
    const state = input || {};
    if (!state.offlineMode) return { status: 'offline_mode_off', ready: false, checks: {} };
    if (state.startupError || (state.journal && (state.journal.read_only || state.journal.storage_full))) {
        return { status: 'storage_unavailable', ready: false, checks: {} };
    }
    if (!state.runtimeActive) return { status: 'awaiting_activation', ready: false, checks: {} };
    if (!state.scope) return { status: 'cashier_login_required', ready: false, checks: {} };

    const snapshot = snapshotReadiness(state.snapshot, state.printers, state.scope && state.scope.device_id);
    if (!snapshot.ready) return { status: snapshot.status, ready: false, checks: snapshot.checks };
    if (!state.coreTlsEnabled) return { status: 'native_waiter_off', ready: false, checks: snapshot.checks };
    if (!state.listenerRunning) return { status: 'listener_unavailable', ready: false, checks: snapshot.checks };
    if (state.waiterAuthorityReady !== true) {
        return { status: 'waiter_pairing_unavailable', ready: false, checks: snapshot.checks };
    }
    return { status: 'listener_running', ready: true, checks: snapshot.checks };
}

function pairingReadinessGate(readiness) {
    if (!readiness || readiness.ready !== true) {
        return { allowed: false, error: String(readiness && readiness.status || 'core_tls_unavailable') };
    }
    return { allowed: true, error: null };
}

module.exports = { currentPrinterInventory, snapshotReadiness, localCoreReadinessStatus, pairingReadinessGate };
