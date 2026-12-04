'use strict';

const { reviewedBrand } = require('./connect-receipt-brand');
const { fiscalNumber } = require('./fiscal-result');
const reference = /^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i;

// Only project evidence from the scoped Cloud recovery. Never trust fiscal fields in a caller invoice.
function imsReceipt(json) {
    if (!json || typeof json.reference !== 'string' || !reference.test(json.reference)
        || json.service !== 'fbr_pos' || json.environment !== 'sandbox') return null;
    const accepted = json.status === 'ims_local_accepted';
    if (!accepted && !['pending', 'verification_pending', 'ims_rejected'].includes(json.status)) return null;
    if (!['unknown', 'verified'].includes(json.central_verification)
        || (!accepted && json.central_verification !== 'unknown')
        || json.reported !== (accepted && json.central_verification === 'verified')) return null;
    if (accepted ? (!fiscalNumber(json.fiscal_number) || fiscalNumber(json.fiscal_number) !== json.fiscal_number
        || json.qr_payload !== json.fiscal_number) : (json.fiscal_number !== null || json.qr_payload !== null)) return null;
    const brand = accepted && reviewedBrand(json.receipt_brand);
    return { ...(brand ? { receipt_brand: brand } : {}), reference: json.reference, service: 'fbr_pos', environment: 'sandbox',
        // v1 can recover a local acknowledgement only. A legacy central status label is not original-bound proof.
        status: json.status, central_verification: 'unknown', reported: false,
        fiscal_number: json.fiscal_number, qr_payload: json.qr_payload,
        ...(json.status === 'ims_rejected' && typeof json.response_code === 'string'
            && /^[0-9]{2,6}$/.test(json.response_code) ? { response_code: json.response_code } : {}) };
}

module.exports = { imsReceipt };
