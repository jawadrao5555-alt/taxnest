const test = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const src = require('node:fs').readFileSync('resources/views/pos/deliveries.blade.php', 'utf8');
const i = src.indexOf('function tnCustLoc() {');
const j = src.indexOf('\n}', i);
assert.ok(i >= 0 && j > i);
const code = src.slice(i, j + 2).replace(/@js\(__\('([^']+)'\)\)/g, "'$1'");
const modal = src.slice(src.indexOf('<div x-show="shareOpen"')).split('\n');
const link = id => ({ ok: true, url: '/track/' + id, wa_text: 'test-' + id, phone: String(id) });
function setup() {
    const requests = [];
    let copied;
    const state = vm.runInNewContext(code + '\ntnCustLoc()', {
        fetch: (url, options) => new Promise((resolve, reject) => requests.push({
            url, options, send: data => resolve({ ok: data.ok, json: async () => data }),
            fail: () => reject(Error('offline')),
        })),
        navigator: { clipboard: { writeText: () => new Promise(resolve => { copied = resolve; }) } },
    });
    state.csrf = () => 'synthetic';
    const close = (line = 0) => vm.runInNewContext('with (state) { ' + modal[line].match(/@(?:keydown\.escape\.window|click)="([^"]+)"/)[1] + ' }', { state });
    return { state, requests, close, finishCopy: () => copied() };
}
for (const denied of [false, true]) {
    test('late first link cannot replace ' + (denied ? 'denial' : 'next delivery'), async () => {
        const { state, requests, close } = setup();
        const a = state.openShare({ id: 1 });
        close();
        const b = state.openShare({ id: 2 });
        assert.equal(requests[1].url, '/pos/deliveries/2/track-link');
        assert.equal(requests[1].options.method, 'POST');
        requests[1].send(denied ? { ok: false, message: 'denied' } : link(2));
        await b;
        requests[0].send(link(1));
        await a;
        assert.equal(state.shareUrl, denied ? '' : '/track/2');
        assert.equal(state.shareWaText, denied ? '' : 'test-2');
        assert.equal(state.sharePhone, denied ? '' : '2');
        assert.equal(state.shareErr, denied);
        assert.equal(requests.length, 2);
    });
}
test('stale failure leaves next request pending even on same bill', async () => {
    const { state, requests, close } = setup();
    const a = state.openShare({ id: 1 });
    close(1);
    const b = state.openShare({ id: 1 });
    requests[0].fail();
    await a;
    assert.equal(state.shareLoading, true);
    assert.equal(state.shareErr, false);
    requests[1].send(link(1));
    await b;
    assert.equal(state.shareLoading, false);
    assert.equal(state.shareUrl, '/track/1');
});
test('backdrop dismissal drops pending data', async () => {
    const { state, requests, close } = setup();
    const a = state.openShare({ id: 1 });
    close(1);
    requests[0].send(link(1));
    await a;
    assert.equal(state.shareOpen, false);
    assert.equal(state.shareUrl, '');
});
test('missing URL reports unavailable', async () => {
    const { state, requests } = setup();
    const a = state.openShare({ id: 1 });
    requests[0].send({ ok: true });
    await a;
    assert.equal(state.shareErr, true);
    assert.equal(state.shareMsg, 'pos.cl_link_fail');
});
test('late copy feedback cannot hide next denial', async () => {
    const { state, requests, close, finishCopy } = setup();
    const a = state.openShare({ id: 1 });
    requests[0].send(link(1));
    await a;
    state.copyShare();
    close();
    const b = state.openShare({ id: 2 });
    requests[1].send({ ok: false, message: 'denied' });
    await b;
    finishCopy();
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(state.shareMsg, 'denied');
    assert.equal(state.shareErr, true);
});
