// Exercise the actual Alpine methods shared by DI's automatic popup and bell detail.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { runInNewContext } from 'node:vm';

const view = readFileSync(new URL('../../resources/views/partials/whats-new-detail-modals.blade.php', import.meta.url), 'utf8');
function detailState() {
    const source = view.match(/x-data="(\{[\s\S]+?\})"/)[1]
        .replaceAll('{{ (int) $detailUpdate->id }}', '22')
        .replace("{{ in_array($detailUpdate->id, $seenIds) ? 'true' : 'false' }}", 'false')
        .replace('@json(empty($seenEndpoint))', 'false');
    const requests = [], seen = [];
    let ok = false;
    const state = runInNewContext('(' + source + ')', {
        document: { querySelector: () => ({ content: 'test-token' }) },
        CustomEvent: class { constructor(type, { detail }) { Object.assign(this, { type, detail }); } },
        window: { TnModalA11y: { open() {}, close() {} }, dispatchEvent: event => seen.push(event.detail.id) },
        fetch: async (url, options) => {
            requests.push([url, JSON.parse(options.body)]);
            return { ok, json: async () => ({ ok }) };
        },
    });
    Object.assign(state, { $refs: {}, $nextTick: fn => fn(), $el: { closest: () => ({ dataset: { tnSeenEndpoint: '/di/whats-new/seen' } }) } });
    return { state, requests, seen, allowSave() { ok = true; } };
}

test('DI auto-open does not acknowledge on display and dismiss retries just its own row', async () => {
    const { state, requests, seen, allowSave } = detailState();
    state.automatic = true;
    state.showDetail();
    assert.equal(state.open, true);
    assert.equal(requests.length, 0);
    await state.dismissDetail();
    assert.equal(state.open, true);
    assert.equal(state.seenError, true);
    assert.deepEqual(seen, []);
    allowSave();
    await state.dismissDetail();
    assert.equal(state.open, false);
    assert.equal(state.wasSeen, true);
    assert.deepEqual(requests, Array(2).fill(['/di/whats-new/seen', { update_id: 22 }]));
    assert.deepEqual(seen, [22]);
    await state.openDetail();
    assert.equal(state.open, true);
    assert.equal(requests.length, 2);
});

test('DI manual bell detail still marks the opened row seen', async () => {
    const { state, requests, seen, allowSave } = detailState();
    allowSave();
    await state.openDetail();
    assert.equal(state.open, true);
    assert.equal(requests.length, 1);
    assert.deepEqual(seen, [22]);
    await state.dismissDetail();
    assert.equal(requests.length, 1);
});
