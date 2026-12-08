'use strict';

const { brandHeader } = require('./connect-receipt-brand');
const { imsReceipt } = require('./connect-ims-receipt');
const { externalId } = require('./connect-local-relay');

// The QR encoder is an internal dependency, but its output still crosses into a
// privileged print surface. Accept one small, structurally complete PNG only.
function boundedPngDataUrl(value) {
    const prefix = 'data:image/png;base64,';
    if (typeof value !== 'string' || !value.startsWith(prefix)) return null;
    const encoded = value.slice(prefix.length);
    if (encoded.length < 60 || encoded.length > 65532 || encoded.length % 4
        || !/^[A-Za-z0-9+/]+={0,2}$/.test(encoded)) return null;
    const png = Buffer.from(encoded, 'base64');
    if (png.length < 45 || png.length > 49149 || png.toString('base64') !== encoded
        || png.subarray(0, 8).toString('hex') !== '89504e470d0a1a0a') return null;
    let off = 8, header = false, data = false;
    while (off + 12 <= png.length) {
        const len = png.readUInt32BE(off), tag = png.toString('latin1', off + 4, off + 8);
        if (len > png.length - off - 12) return null;
        if (!header) {
            if (tag !== 'IHDR' || len !== 13) return null;
            const width = png.readUInt32BE(off + 8), height = png.readUInt32BE(off + 12);
            if (width < 1 || width > 1024 || height !== width) return null;
            header = true;
        } else if (tag === 'IHDR') return null;
        else if (tag === 'IDAT' && len) data = true;
        else if (tag === 'IEND') return len === 0 && data && off + 12 === png.length ? value : null;
        off += len + 12;
    }
    return null;
}

// A deliberate operator print of a stored sandbox acknowledgement. No invoice submission or printer fallback.
async function printSandboxAcknowledgement({ id, recover, scopeActive, printer, printers, confirm, qr, print }) {
    if (typeof id !== 'string' || !externalId.test(id) || !scopeActive() || !printer) return 'unavailable';
    const response = await recover(id);
    const receipt = response.status === 200 && imsReceipt(response.body);
    if (!receipt || receipt.status !== 'ims_local_accepted' || !scopeActive()) return 'no_acknowledgement';
    if (!(await printers()).some(p => p.name === printer)) return 'printer_unavailable';
    if (!await confirm(printer, id)) return 'cancelled';
    const image = boundedPngDataUrl(await qr(receipt.qr_payload));
    if (!scopeActive() || !image) return 'unavailable';
    // IDs and number can only contain the strictly validated ASCII characters above.
    const html = '<!doctype html><html><head><meta charset="utf-8"><title>Sandbox IMS acknowledgement</title></head>'
        + '<body>' + brandHeader(receipt.receipt_brand) + '<h2>Sandbox IMS acknowledgement</h2><p>Test copy</p><p>Invoice ' + id + '</p>'
        + '<p>Connect reference ' + receipt.reference + '</p><p>Fiscal number ' + receipt.fiscal_number + '</p><img width="148" height="148" alt="Invoice QR" src="' + image
        + '"><p>Central verification: ' + receipt.central_verification + '</p></body></html>';
    const result = await print(html, printer, 'bill');
    return result?.success === true ? 'sent_to_printer' : 'print_outcome_unknown';
}
module.exports = { printSandboxAcknowledgement };
