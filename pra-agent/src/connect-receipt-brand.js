'use strict';

const { createHash } = require('node:crypto');

// Accept only the bounded, palette PNG produced by the Cloud raster normalizer.
// Arbitrary data URLs, external URLs, text chunks and trailing data are never rendered.
function reviewedBrand(value) {
    if (!value || typeof value.name !== 'string' || !value.name.trim() || [...value.name].length > 80
        || /[<>\p{C}]/u.test(value.name) || typeof value.accent !== 'string' || !/^#[0-9a-f]{6}$/.test(value.accent)
        || typeof value.logo_sha256 !== 'string' || !/^[a-f0-9]{64}$/.test(value.logo_sha256)
        || typeof value.logo_png !== 'string' || value.logo_png.length > 32768) return null;
    const png = Buffer.from(value.logo_png, 'base64');
    if (png.length < 57 || png.length > 24576 || png.toString('base64') !== value.logo_png
        || png.subarray(0, 8).toString('hex') !== '89504e470d0a1a0a'
        || createHash('sha256').update(png).digest('hex') !== value.logo_sha256) return null;
    let off = 8, palette = false, data = false, end = false;
    while (off + 12 <= png.length && !end) {
        const len = png.readUInt32BE(off), tag = png.toString('latin1', off + 4, off + 8);
        if (len > png.length - off - 12) return null;
        if (off === 8) {
            if (tag !== 'IHDR' || len !== 13 || png.readUInt32BE(16) < 1 || png.readUInt32BE(16) > 256
                || png.readUInt32BE(20) < 1 || png.readUInt32BE(20) > 96
                || ![1, 2, 4, 8].includes(png[24]) || png[25] !== 3 || png[26] || png[27] || png[28]) return null;
        } else if (tag === 'PLTE' && !palette && !data && len >= 3 && len <= 768 && len % 3 === 0) palette = true;
        else if (tag === 'IDAT' && palette && len) data = true;
        else if (tag === 'IEND' && data && !len) end = true;
        else if (!(tag === 'pHYs' && !data && len === 9)) return null;
        off += len + 12;
    }
    return end && off === png.length ? { name: value.name, accent: value.accent, logo_sha256: value.logo_sha256, logo_png: value.logo_png } : null;
}

function brandHeader(value) {
    if (!value) return '';
    const label = value.name.replaceAll('&', '&amp;').replaceAll('"', '&quot;').replaceAll("'", '&#39;');
    return '<header style="border-bottom:2px solid ' + value.accent + ';overflow-wrap:anywhere">'
        + '<img style="display:block;max-width:42mm;max-height:12mm" alt="Business logo" src="data:image/png;base64,'
        + value.logo_png + '"><strong>' + label + '</strong></header>';
}

module.exports = { reviewedBrand, brandHeader };
