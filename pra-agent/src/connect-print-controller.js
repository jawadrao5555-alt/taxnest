'use strict';

const { printSandboxAcknowledgement } = require('./connect-receipt-print');
const { imsReceipt } = require('./connect-ims-receipt');

// The Electron UI and optional numeric-loopback caller share one attended printer and recovery path.
function createConnectReceiptPrinter({ getScope, getPrinter, scopeActive, recover, printers, qr, confirm, print }) {
    let busy = false;
    return async (id, signal, localRequest = false) => {
        if (busy) return 'unavailable';
        busy = true;
        let spoolStarted = false;
        try {
            const scope = getScope(), printer = getPrinter();
            const active = () => !!scope && !signal?.aborted && getScope() === scope && getPrinter() === printer && scopeActive(scope);
            let proof, withheld;
            const result = await printSandboxAcknowledgement({
                id, scopeActive: active, printer, printers, qr,
                recover: async original => {
                    const result = await recover(scope, original);
                    if (result?.status === 200) proof = imsReceipt(result.body);
                    return result;
                },
                confirm: (name, original) => active() && confirm(name, original, signal, localRequest),
                print: (html, queue, kind) => print(html, queue, kind, async target => {
                    if (!active() || target !== printer || !proof || proof.status !== 'ims_local_accepted') { withheld = 'unavailable'; return false; }
                    // A grant may rotate or the acknowledgement become contested while the operator is deciding.
                    const current = await recover(scope, id);
                    const accepted = current?.status === 200 && imsReceipt(current.body);
                    if (!active()) { withheld = 'unavailable'; return false; }
                    if (!accepted || JSON.stringify(accepted) !== JSON.stringify(proof)) { withheld = 'no_acknowledgement'; return false; }
                    spoolStarted = true;
                    return true;
                }),
            });
            return withheld ?? result;
        } catch {
            return spoolStarted ? 'print_outcome_unknown' : 'unavailable';
        } finally { busy = false; }
    };
}

module.exports = { createConnectReceiptPrinter };
