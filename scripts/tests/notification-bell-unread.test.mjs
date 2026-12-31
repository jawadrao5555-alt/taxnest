import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
const html=fs.readFileSync(new URL('../../resources/views/partials/whats-new-detail-modals.blade.php',import.meta.url),'utf8');
function fixture(fetch,readonly=false){
 const match=html.match(/x-data="([\s\S]*?)"\s+@whats-new-seen/);assert(match);
 const expression=match[1].replace(/\{\{ in_array\([^\n]+\}\}/g,'false')
  .replaceAll('{{ (int) $detailUpdate->id }}','123').replace('@json(empty($seenEndpoint))',readonly?'true':'false');
 const events=[];const ui=vm.runInNewContext('('+expression+')',{fetch,
  window:{TnModalA11y:{open(){},close(){}},dispatchEvent:e=>events.push(e)},
  document:{querySelector:()=>({content:'synthetic-csrf'})},CustomEvent:class{constructor(type,args){this.type=type;this.detail=args.detail;}}});
 ui.$refs={detailDialog:{}};ui.$nextTick=fn=>fn();ui.$el={closest:()=>({dataset:{tnSeenEndpoint:'/pos/whats-new/seen'}})};
 return {ui,events};
}
test('opening a particular notification acknowledges it and decrements only after success',async()=>{
 let calls=0;const f=fixture(async(url,options)=>{calls++;assert.equal(url,'/pos/whats-new/seen');assert.equal(JSON.parse(options.body).update_id,123);return {ok:true,json:async()=>({ok:true})};});
 await f.ui.openDetail();assert.equal(calls,1);assert.equal(f.ui.wasSeen,true);assert.equal(f.events.length,1);
});
test('read is confirmed once despite concurrent open, close and reopen',async()=>{
 let resolve;let calls=0;const f=fixture(()=>{calls++;return new Promise(r=>resolve=r);});
 const pending=f.ui.openDetail();await f.ui.openDetail();f.ui.dismissDetail();
 assert.equal(calls,1);assert.equal(f.ui.wasSeen,false);assert.equal(f.events.length,0);
 resolve({ok:true,json:async()=>({ok:true})});await pending;await f.ui.openDetail();
 assert.equal(calls,1);assert.equal(f.events.length,1);
});
for(const failure of ['http','payload','network'])test(failure+' failure keeps unread and allows retry',async()=>{
 let calls=0;const f=fixture(async()=>{calls++;if(calls===1){if(failure==='network')throw new Error('offline');return {ok:failure!=='http',json:async()=>({ok:false})};}return {ok:true,json:async()=>({ok:true})};});
 await f.ui.openDetail();assert.equal(f.ui.wasSeen,false);assert.equal(f.ui.seenError,true);assert.equal(f.events.length,0);
 await f.ui.markDetailSeen();assert.equal(f.ui.wasSeen,true);assert.equal(f.ui.seenError,false);assert.equal(f.events.length,1);
});
test('read-only impersonation opens details without acknowledgement',async()=>{
 const f=fixture(()=>{throw new Error('must not send');},true);await f.ui.openDetail();
 assert.equal(f.ui.open,true);assert.equal(f.ui.wasSeen,false);assert.equal(f.events.length,0);
});
for(const layout of ['pos-app','fbr-pos-app'])test(layout+': repeated and unrelated acknowledgement never double decrements',()=>{
 const source=fs.readFileSync(new URL('../../resources/views/layouts/'+layout+'.blade.php',import.meta.url),'utf8');
 const handler=source.match(/@whats-new-seen.window="(unreadIds = [^"]+)"/)[1];
 const state={unreadIds:[12,13,14],unseen:3,$event:{detail:{id:13}}};
 vm.runInNewContext(handler,state);assert.equal(state.unseen,2);
 vm.runInNewContext(handler,state);assert.equal(state.unseen,2);
 state.$event.detail.id=999;vm.runInNewContext(handler,state);assert.equal(state.unseen,2);
});

const script = fs.readFileSync(new URL('../../public/js/whats-new-refresh.js', import.meta.url), 'utf8');
function openTab({ prompt = 'modal', initial = [], popup = 4 } = {}) {
    const events = {}, timers = new Map(), requests = [], arrivals = [], snapshots = [];
    let time = 100000, seq = 0, channel;
    const state = { dialog: false, next: { context: 'pra:1:2:1', revision: 'a', popup,
        unread: [4, 3, 2, 1], rows: 'list', details: 'detail' } };
    const rows = { querySelectorAll: () => initial.map(noticeId => ({ dataset: { noticeId } })) };
    const control = { dataset: { noticeRefresh: '/pos/whats-new/history?bell=live', context: state.next.context, prompt } };
    const bell = {
        contains: () => false,
        querySelector: key => ({ '[data-notice-refresh]': control, '[data-notice-rows]': rows })[key],
        dispatchEvent: e => snapshots.push(e.detail), style: {},
    };
    const history = {
        replaceChildren() {},
        querySelector: key => key.includes('detail-id') ? {} : null,
    };
    const listen = (name, callback) => { events[name] = callback; };
    const document = {
        hidden: false, hasFocus: () => true, addEventListener: listen,
        querySelector: key => key.includes('bell') ? bell : history,
        querySelectorAll: () => state.dialog ? [{ getClientRects: () => [1] }] : [],
        createElement: () => ({ content: { querySelector: () => ({ childNodes: [] }) } }),
    };
    vm.runInNewContext(script, {
        window: { addEventListener: listen, dispatchEvent: e => arrivals.push([e.type, e.detail]) },
        document, navigator: { onLine: true }, Date: { now: () => time }, AbortController,
        CustomEvent: class { constructor(type, args) { this.type = type; this.detail = args.detail; } },
        BroadcastChannel: class { constructor() { channel = this; } postMessage() {} },
        setInterval: fn => { events.poll = fn; },
        setTimeout(fn, ms) { timers.set(++seq, { fn, due: time + ms }); return seq; },
        clearTimeout: id => timers.delete(id),
        fetch: async (url, options) => {
            requests.push([url, options]);
            return { ok: true, json: async () => state.next };
        },
    });
    async function tick(ms) {
        time += ms;
        for (const [id, timer] of [...timers]) {
            if (timer.due <= time && timers.delete(id)) await timer.fn();
        }
    }
    return { events, arrivals, snapshots, requests, state, tick, document, channel };
}

test('new original on an open tab waits for a dialog, appears once and never acknowledges on refresh', async () => {
    const t = openTab();
    t.state.dialog = true;
    await t.events.poll();
    await t.tick(100);
    assert.deepEqual(t.snapshots, [[4, 3, 2, 1]]);
    assert.deepEqual(t.arrivals, []);
    t.state.dialog = false;
    await t.tick(2500);
    assert.deepEqual(t.arrivals, [['notice-arrived', 4]]);
    await t.tick(90000);
    await t.events.focus();
    await t.events.online();
    await t.tick(100);
    assert.deepEqual(t.arrivals, [['notice-arrived', 4]]);
    assert.equal(t.requests.length, 2);
    for (const [url, options] of t.requests) {
        assert.equal(url, '/pos/whats-new/history?bell=live');
        assert.equal(options.method ?? 'GET', 'GET');
        assert.equal(options.cache, 'no-store');
    }
});

test('blocked prompts, previously rendered and bell-only notices stay readable without automatic interruption', async () => {
    for (const options of [{ prompt: 'none' }, { initial: [4] }, { popup: null }]) {
        const t = openTab(options);
        t.document.hidden = true;
        await t.events.poll();
        assert.equal(t.requests.length, 0);
        t.document.hidden = false;
        await t.events.visibilitychange();
        await t.tick(100);
        assert.equal(t.snapshots.length, 1);
        assert.deepEqual(t.arrivals, []);
    }
});

test('a confirmed read invalidates late replies and a second tab rechecks without trusting message content', async () => {
    const t = openTab();
    const old = t.events.poll();
    t.events['whats-new-seen']();
    await old;
    assert.deepEqual(t.snapshots, []);
    t.state.next.unread = [3, 2, 1];
    t.state.next.popup = null;
    t.channel.onmessage({ data: [99] });
    await t.tick(16000);
    assert.deepEqual(t.snapshots, [[3, 2, 1]]);
    t.state.next = { ...t.state.next, revision: 'b', context: 'pra:2:2:1' };
    await t.tick(90000);
    await t.events.poll();
    assert.equal(t.snapshots.length, 1);
});

test('automatic appearance is passive, dismissal retries and confirms only once', async () => {
    let calls = 0;
    const f = fixture(async () => ({ ok: ++calls > 1, json: async () => ({ ok: true }) }));
    const handler = html.match(/@notice-arrived.window="([^"]+)"/)[1].replace('{{ (int) $detailUpdate->id }}', '123');
    f.ui.$event = { detail: 123 };
    // Alpine calls methods with its reactive component as receiver.
    f.ui.showDetail = f.ui.showDetail.bind(f.ui);
    vm.runInNewContext(handler, f.ui);
    assert.equal(f.ui.open, true);
    assert.equal(calls, 0);
    await f.ui.dismissDetail();
    assert.equal(f.ui.open, true);
    assert.equal(f.events.length, 0);
    await f.ui.dismissDetail();
    await f.ui.dismissDetail();
    assert.equal(f.ui.open, false);
    assert.equal(f.events.length, 1);
});

for (const path of ['layouts/pos-app', 'layouts/fbr-pos-app', 'partials/di-update-bell']) {
    test(path + ': four reads in arbitrary order, duplicate and zero', () => {
        const source = fs.readFileSync(new URL('../../resources/views/' + path + '.blade.php', import.meta.url), 'utf8');
        assert.match(source, /partials.whats-new-indicator/);
        const bell = source.slice(source.indexOf('data-notice-bell'));
        assert.ok(bell.indexOf('data-notice-menu') > 0);
        assert.ok(bell.indexOf('data-notice-menu') < bell.indexOf('partials.whats-new-indicator'));
        const listButton = source.split('data-tn-topnav-control="notification"')[1].split('</button>')[0];
        assert.match(listButton, /bellOpen = !bellOpen/);
        assert.match(listButton, /x-show="unseen > 0" x-cloak x-text="unseen"/);
        const handler = source.match(/@whats-new-seen.window="(unreadIds = [^"]+)"/)[1];
        const state = { unreadIds: [4, 3, 2, 1], unseen: 4 };
        for (const [id, count] of [[2, 3], [2, 3], [4, 2], [1, 1], [3, 0]]) {
            state.$event = { detail: { id } };
            vm.runInNewContext(handler, state);
            assert.equal(state.unseen, count);
        }
    });
}

test('Roman Urdu indicator opens the latest unread detail and hides at zero, leaving the list separate', () => {
    const indicator = fs.readFileSync(new URL('../../resources/views/partials/whats-new-indicator.blade.php', import.meta.url), 'utf8');
    assert.match(indicator, /aria-live="polite" aria-atomic="true"/);
    assert.doesNotMatch(indicator, /role="status"/, 'page forms own the confirmation status');
    const labels = indicator.match(/'rur' => (\[[^\]]+\])/)[1];
    const [single, plural] = vm.runInNewContext(labels);
    const text = indicator.match(/x-text="(unseen === 1[^"]+)"/)[1]
        .replace('@js($single)', JSON.stringify(single)).replace('@js($plural)', JSON.stringify(plural));
    const show = indicator.match(/x-show="([^"]+)"/)[1];
    const opens = [];
    const state = { previewId: null, unseen: 4, unreadIds: [15, 12, 3, 1], bellOpen: true,
        CustomEvent: class { constructor(type, args) { this.type = type; this.detail = args.detail; } },
        window: { dispatchEvent: e => opens.push([e.type, e.detail.id]) } };
    assert.equal(state.unseen + ' ' + vm.runInNewContext(text, state), '4 naye elaan');
    vm.runInNewContext(indicator.match(/@click="([^"]+)"/)[1], state);
    assert.deepEqual(opens, [['open-whats-new-detail', 15]]);
    assert.equal(state.unseen, 4);
    state.unseen = 1;
    assert.equal(vm.runInNewContext(text, state), 'naya elaan');
    state.unseen = 0;
    assert.equal(vm.runInNewContext(show, state), false);
});

test('open billing page with scanner focus gets one nonmodal preview after dialog, never a read or a stolen focus', async () => {
    const t = openTab({ prompt: 'preview' });
    const scanner = { matches: () => true };
    t.document.activeElement = scanner;
    t.state.dialog = true;
    await t.events.online();
    await t.tick(100);
    assert.deepEqual(t.arrivals, []);
    t.state.dialog = false;
    await t.tick(2500);
    assert.deepEqual(t.arrivals, [['notice-preview', 4]]);
    const html = fs.readFileSync(new URL('../../resources/views/partials/whats-new-indicator.blade.php', import.meta.url), 'utf8');
    const state = { previewId: null, unreadIds: [7, 4], $event: { detail: 4 }, bellOpen: false };
    const show = html.match(/@notice-preview.window="([^"]+)"/)[1];
    vm.runInNewContext(show, state);
    assert.equal(state.previewId, 4);
    const opens = [];
    state.window = { dispatchEvent: e => opens.push([e.type, e.detail.id]) };
    state.CustomEvent = class { constructor(type, { detail }) { Object.assign(this, { type, detail }); } };
    const [open, dismiss] = Array.from(html.matchAll(/@click="([^"]+)"/g), match => match[1]);
    vm.runInNewContext(open, { ...state });
    assert.deepEqual(opens, [['open-whats-new-detail', 4]]);
    vm.runInNewContext(dismiss, state);
    assert.equal(state.previewId, null);
    assert.deepEqual(state.unreadIds, [7, 4]);
    await t.tick(92000);
    await t.events.poll();
    await t.tick(100);
    assert.deepEqual(t.arrivals, [['notice-preview', 4]]);
    assert.equal(t.document.activeElement, scanner);
    assert.ok(t.requests.every(([, options]) => (options.method ?? 'GET') === 'GET'));
    const reannounce = openTab({ prompt: 'preview', popup: null });
    await reannounce.events.poll();
    await reannounce.tick(100);
    assert.deepEqual(reannounce.arrivals, []);
});
