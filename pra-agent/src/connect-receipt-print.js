'use strict';

const { brandHeader } = require('./connect-receipt-brand');
const { imsReceipt } = require('./connect-ims-receipt');
const { externalId } = require('./connect-local-relay');

// A deliberate operator print of a stored sandbox acknowledgement. No invoice submission or printer fallback.
async function printSandboxAcknowledgement({ id, recover, scopeActive, printer, printers, confirm, qr, print }) {
    if (typeof id !== 'string' || !externalId.test(id) || !scopeActive() || !printer) return 'unavailable';
    const response = await recover(id);
    const receipt = response.status === 200 && imsReceipt(response.body);
    if (!receipt || receipt.status !== 'ims_local_accepted' || !scopeActive()) return 'no_acknowledgement';
    if (!(await printers()).some(p => p.name === printer)) return 'printer_unavailable';
    if (!await confirm(printer, id)) return 'cancelled';
    const image = await qr(receipt.qr_payload);
    if (!scopeActive() || typeof image !== 'string' || !/^data:image\/png;base64,[A-Za-z0-9+/=]+$/.test(image)) return 'unavailable';
    // IDs and number can only contain the strictly validated ASCII characters above.
    const html = '<!doctype html><html><head><meta charset="utf-8"><title>Sandbox IMS acknowledgement</title></head>'
        + '<body>' + brandHeader(receipt.receipt_brand) + '<h2>Sandbox IMS acknowledgement</h2><p>Test copy</p><p>Invoice ' + id + '</p>'
        + '<p>Connect reference ' + receipt.reference + '</p><p>Fiscal number ' + receipt.fiscal_number + '</p><img width="148" height="148" alt="Invoice QR" src="' + image
        + '"><p>Central verification: ' + receipt.central_verification + '</p></body></html>';
    const result = await print(html, printer, 'bill');
    return result?.success === true ? 'sent_to_printer' : 'print_outcome_unknown';
}
module.exports = { printSandboxAcknowledgement };
