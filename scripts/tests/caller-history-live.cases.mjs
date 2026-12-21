import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';

const view = path => fs.readFileSync(new URL('../../resources/views/' + path + '.blade.php', import.meta.url), 'utf8');
const history = view('pos/partials/caller-history');
const response = data => ({ok: true, json: async () => data});
const tick = () => new Promise(resolve => setImmediate(resolve));
const now = Date.now();
const ring = (id, age = 0, phone = '0300-0000001') =>
    ({id, at_ms: now - age, uuid: 'fixture-' + id, source: 'sim', phone, match: null});
const first = ring(1, 480000);
const second = ring(2, 123000, '0300-0000002');
const latest = ring(3);
function fixture(panel) {
    const html = view(panel + '/universal');
    assert.ok(html.includes("@include('pos.partials.caller-history'"));
    const names = ['pollCallerEvents', 'pollCallerLan', 'callerBlocked', 'rememberCallerKey',
        'maybeShowCallerPopup', 'callerMuteKey', 'callerMuted', 'muteCaller', 'dismissCallerPopup',
        'applyCallerPending', 'clearCallerEvent', 'postCallerClear'];
    const methods = names.map(name => {
        const start = html.search(new RegExp('^        (?:async )?' + name + '\\(', 'm'));
        assert.notEqual(start, -1, name);
        return html.slice(start, html.indexOf('\n        },', start) + 11);
    }).join('\n');
    const source = ('({' + history + methods + '})').replace(/\{\{[^\n]*?\}\}/g, str =>
        str.includes('caller-events') ? '/events' : str.includes('caller-clear') ? '/clear' : '/recent');
    const state = {clock:now, calls:[second, first], reads:0, beeps:0, events:[latest], cursor:3, pending:3, storage:{}};
    const ui = vm.runInNewContext(source, {
        Date: class extends Date { static now() { return state.clock; } },
        window:{TXT:{}}, setTimeout(){}, clearTimeout(){}, localStorage:{setItem(k, v){state.storage[k] = v;}},
        async fetch(url) {
            if (url.includes('?after=')) return state.poll?.() ?? response({
                enabled:true, events:state.events, pending:state.pending, last_id:state.cursor,
            });
            if (url.includes('/clear')) return response({ok:true, pending:state.pending});
            state.reads++;
            return state.history?.() ?? response({enabled:true, calls:state.calls, pending:state.calls.length});
        },
    });
    Object.assign(ui, {callerIdOn:true, _offlineCompanyId:7, callerLog:[], callerQueue:[],
        callerLastId:2, callerSeenId:0, callerUnseen:0, _callerSeenKeys:[], _callerBeeped:[],
        scheduleCallerPoll(){}, playCallerBeep(){state.beeps++;}, showToast(){}, callerLanPorts:()=>[],
    });
    return {ui, state};
}

async function openAfterFirstPopup(panel) {
    const {ui, state} = fixture(panel);
    await ui.openCallerLog();
    await ui.pollCallerEvents();
    assert.equal(ui.callerPopup.id, 3);
    ui.dismissCallerPopup();
    async function incoming(elapsed, source = 'sim') {
        state.clock = now + elapsed;
        const id = ++state.cursor;
        state.events = [{...ring(id, -elapsed), source}];
        await ui.pollCallerEvents();
        assert.equal(ui.callerLog[0].id, id);
        assert.equal(ui.callerLog[0].source, source);
        return id;
    }
    return {ui, state, incoming};
}

for (const panel of ['pos', 'fbr-pos']) {
    test(panel + ' shows a repeat ring immediately over open history, without another HTTP request', async () => {
        const {ui, state} = fixture(panel);
        await ui.openCallerLog();
        assert.equal(ui.callerLog[0].id, 2);
        await ui.pollCallerEvents();
        assert.deepEqual(Array.from(ui.callerLog, row => row.id), [3,2,1]);
        assert.equal(ui.callerPopup.id, 3);
        assert.equal(ui.callerPending, 3);
        assert.equal(ui.callerUnseen, 0);
        assert.equal(state.storage['tn_caller_seen_id:7'], '3');
        assert.equal(state.storage['tn_caller_last_id:7'], '3');
        assert.equal(state.reads, 1);
        ui.dismissCallerPopup();
        assert.equal(ui.showCallerLog, true);
        assert.equal(ui.callerLog[0].id, 3);
        await ui.pollCallerEvents();
        assert.equal(state.beeps, 1);
        assert.equal(ui.callerLog.length, 3);
    });
    test(panel + ' same caller alerts at 90 seconds and again after eight minutes', async () => {
        const {ui, state, incoming} = await openAfterFirstPopup(panel);
        const secondId = await incoming(90000);
        assert.equal(ui.callerPopup?.id, secondId);
        ui.dismissCallerPopup();
        const nextId = await incoming(90000 + 480000);
        assert.equal(ui.callerPopup?.id, nextId);
        assert.equal(state.beeps, 3);
    });
    test(panel + ' repeated SIM copies cannot slide popup suppression past four minutes', async () => {
        const {ui, state, incoming} = await openAfterFirstPopup(panel);
        for (const elapsed of [60000, 120000, 180000, 239999]) {
            await incoming(elapsed);
            assert.equal(ui.callerPopup, null);
            assert.equal(state.beeps, 1);
        }
        const nextId = await incoming(240000);
        assert.equal(ui.callerPopup?.id, nextId);
        assert.equal(state.beeps, 2);
        ui.dismissCallerPopup();
        await incoming(240001);
        assert.equal(ui.callerPopup, null);
        assert.equal(state.beeps, 2);
    });
    test(panel + ' SIM suppression leaves WhatsApp for the same number independent', async () => {
        const {ui, state, incoming} = await openAfterFirstPopup(panel);
        const waId = await incoming(30000, 'whatsapp');
        assert.equal(ui.callerPopup?.id, waId);
        ui.dismissCallerPopup();
        await incoming(60000, 'whatsapp');
        assert.equal(ui.callerPopup, null);
        const simId = await incoming(90000);
        assert.equal(ui.callerPopup?.id, simId);
        assert.equal(state.beeps, 3);
    });
    test(panel + ' late initial history cannot lose a live ring or overwrite its pending count', async () => {
        const {ui, state} = fixture(panel);
        let resolve;
        state.history = () => new Promise(done => {resolve=done;});
        const reading = ui.openCallerLog();
        await ui.pollCallerEvents();
        resolve(response({calls:[second, first], pending:2}));
        await reading;
        assert.deepEqual(Array.from(ui.callerLog, row => row.id), [3,2,1]);
        assert.equal(ui.callerPending, 3);
        assert.equal(ui.callerLogLoading, false);
    });
    test(panel + ' LAN and cloud share one history entry and alert; checkout still defers it', async () => {
        const {ui, state} = fixture(panel);
        await ui.openCallerLog();
        ui.showPayModal = true;
        ui.callerLanPorts = () => [1234];
        ui.callerLanFetch = async () => ({events:[{...latest,number:latest.phone,at:new Date(now).toISOString()}]});
        ui.callerLocalTime = () => '12:00 PM';
        await ui.pollCallerLan();
        assert.equal(ui.callerLog[0].id, 'L3');
        await ui.pollCallerEvents();
        assert.equal(ui.callerLog.length, 3);
        assert.equal(ui.callerLog[0].id, 3);
        assert.equal(state.beeps, 0);
        ui.showPayModal = false;
        ui.maybeShowCallerPopup();
        assert.equal(state.beeps, 1);
        assert.equal(ui.callerQueue.length, 0);
    });
    test(panel + ' recovered history sorts by original ring time without a stale popup', async () => {
        const {ui, state} = fixture(panel);
        await ui.openCallerLog();
        state.calls = [second, first, ring(3, 600000)];
        state.events = [];
        await ui.pollCallerEvents();
        await tick();
        assert.deepEqual(Array.from(ui.callerLog, row => row.id), [2,1,3]);
        assert.equal(state.beeps, 0);
        await ui.pollCallerEvents();
        assert.equal(state.reads, 2);
    });
    test(panel + ' history remains bounded; callback survives a duplicate and a closed panel stays closed', async () => {
        const {ui, state} = fixture(panel);
        ui.mergeCallerRows([...Array.from({length:40},(_,i) => ring(i+1)), {...ring(40), called_back:true}, ring(40)]);
        assert.equal(ui.callerLog.length, 30);
        assert.equal(ui.callerLog[0].called_back, true);
        await ui.pollCallerEvents();
        assert.equal(state.reads, 0);
        assert.equal(ui.callerUnseen, 1);
        assert.equal(state.beeps, 1);
    });
    test(panel + ' a stale poll cannot restore a cleared number', async () => {
        const {ui, state} = fixture(panel);
        await ui.openCallerLog();
        let resolve;
        state.poll = () => new Promise(done => {resolve=done;});
        const poll = ui.pollCallerEvents();
        state.calls = [first];
        state.pending = 1;
        ui.clearCallerEvent(second);
        await tick();
        resolve(response({enabled:true, events:[second], last_id:2, pending:2}));
        await poll;
        assert.deepEqual(Array.from(ui.callerLog, row => row.id), [1]);
        assert.equal(state.beeps, 0);
        assert.equal(ui.callerPending, 1);
    });
    test(panel + ' disabled access closes old data and invalidates outstanding reads', async () => {
        const {ui, state} = fixture(panel);
        let resolve;
        state.history = () => new Promise(done => {resolve=done;});
        const loading = ui.openCallerLog();
        state.poll = () => response({enabled:false, events:[]});
        await ui.pollCallerEvents();
        resolve(response({calls:[first],pending:1}));
        await loading;
        assert.equal(ui.callerLog.length, 0);
        assert.equal(ui.showCallerLog, false);
        assert.equal(ui.callerPending, 0);
    });
}
