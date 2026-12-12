'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const { createHash } = require('node:crypto');
const { imsReceipt } = require('../src/connect-ims-receipt');
const { reviewedBrand, brandHeader } = require('../src/connect-receipt-brand');
const { printSandboxAcknowledgement } = require('../src/connect-receipt-print');

const canonical = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAABQAAAAKAQMAAACOm+ylAAAAA1BMVEU4esm6amKaAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAADElEQVQI12NgIA4AAAAoAAHkd23bAAAAAElFTkSuQmCC', 'base64');
const printPng = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';
const value = bytes => ({ name: 'West & Co', accent: '#1234ab', logo_sha256: createHash('sha256').update(bytes).digest('hex'), logo_png: bytes.toString('base64') });
const accepted = { reference: '28bd21e0-bee3-43c4-b03e-fdb936b75e08', service: 'fbr_pos', environment: 'sandbox',
    status: 'ims_local_accepted', central_verification: 'unknown', reported: false, fiscal_number: 'QA-123456', qr_payload: 'QA-123456' };

test('receipt filters arbitrary art without losing fiscal evidence, and suppresses all branding on pending or rejected results', () => {
    const brand = value(canonical);
    assert.deepEqual(imsReceipt({ ...accepted, receipt_brand: brand }).receipt_brand, brand);
    const large = Buffer.from(canonical);
    large.writeUInt32BE(65535, 16);
    for (const bad of [value(Buffer.from('<svg></svg>')), value(large), value(Buffer.concat([canonical, Buffer.from('trailer')])),
        { ...brand, logo_sha256: '0'.repeat(64) }, { ...brand, name: '<iframe>' }, { ...brand, accent: 'url(https://example.test)' },
        { ...brand, logo_png: 'https://example.test/logo' }, { ...brand, logo_png: 'a'.repeat(32769) }]) {
        assert.equal(reviewedBrand(bad), null);
        assert.deepEqual(imsReceipt({ ...accepted, receipt_brand: bad }), accepted);
    }
    for (const status of ['pending', 'verification_pending', 'ims_rejected']) {
        assert.equal(imsReceipt({ ...accepted, status, fiscal_number: null, qr_payload: null, receipt_brand: brand }).receipt_brand, undefined);
    }
    assert.match(brandHeader(brand), /West &amp; Co/);
});

test('two manual prints recover identical private art and fiscal number without changing status or sending a document', async () => {
    let reads = 0;
    const prints = [];
    for (let i = 0; i < 2; ++i) {
        const result = await printSandboxAcknowledgement({ id: 'TEST-151', scopeActive: () => true, printer: 'Test',
            printers: async () => [{ name: 'Test' }], confirm: async () => true,
            recover: async () => { reads++; return { status: 200, body: { ...accepted, receipt_brand: value(canonical) } }; },
            qr: async text => { assert.equal(text, accepted.fiscal_number); return 'data:image/png;base64,' + printPng; },
            print: async html => { prints.push(html); return { success: true }; } });
        assert.equal(result, 'sent_to_printer');
    }
    assert.equal(reads, 2);
    assert.equal(prints[0], prints[1]);
    assert.match(prints[0], /West &amp; Co/);
    assert.ok(prints[0].includes(accepted.reference));
    assert.match(prints[0], /Fiscal number QA-123456/);
    assert.ok(prints[0].includes('alt="Invoice QR" src="data:image/png;base64,' + printPng + '"'));
    assert.doesNotMatch(prints[0], /https?:\/\//);
});
