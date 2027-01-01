import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import vm from 'node:vm';

const view = readFileSync(new URL('../../resources/views/admin/announcements.blade.php', import.meta.url), 'utf8');
const code = [...view.matchAll(/<script>([\s\S]*?)<\/script>/g)].find(m => m[1].includes('announcementPreviewButton'))[1];

function screen() {
    const elements = {};
    const getElementById = id => elements[id] ??= {
        disabled: true,
        addEventListener(type, fn) { this[type] = fn; },
    };
    const pending = [];
    const fields = {target: ['all'], audience_panel: ['pra'], audience_scope: ['categories'], 'target_categories[]': ['hotel']};
    class FormData {
        values = structuredClone(fields);
        getAll(name) { return this.values[name] ?? []; }
    }
    vm.runInNewContext(code, {
        document: {getElementById}, FormData,
        fetch: () => new Promise(resolve => pending.push(data => resolve({ok: true, json: async () => data}))),
    });
    const form = elements.announcementForm;
    return {
        fields, form, button: elements.announcementPublish, result: elements.announcementPreviewResult,
        preview() {
            const done = elements.announcementPreviewButton.click();
            const reply = pending.shift();
            return async data => { reply(data); await done; };
        },
        blocked() {
            let prevented = false;
            form.submit?.({preventDefault() { prevented = true; }});
            return prevented;
        },
    };
}

const positive = {count: 1, examples: ['Sample']};

test('late positive response cannot replace a newer empty preview', async () => {
    const s = screen(), first = s.preview(), second = s.preview();
    await second({count: 0, examples: []});
    await first(positive);
    assert.equal(s.button.disabled, true);
    assert.doesNotMatch(s.result.textContent, /Sample/);
});

test('invalid counts leave publication disabled', async () => {
    for (const count of [undefined, '1', -1, 1.5, null]) {
        const s = screen();
        await s.preview()({count, examples: []});
        assert.equal(s.button.disabled, true);
    }
});

test('submit requires the previewed audience, including every selected category', async () => {
    const s = screen();
    assert.equal(s.blocked(), true);
    await s.preview()(positive);
    s.fields.title = ['Updated copy'];
    assert.equal(s.button.disabled, false);
    assert.equal(s.blocked(), false);
    s.fields['target_categories[]'].push('other');
    assert.equal(s.blocked(), true);
    assert.equal(s.button.disabled, true);
});

test('changing panel while waiting invalidates the response, a fresh preview works', async () => {
    const s = screen(), reply = s.preview();
    s.fields.audience_panel = ['fbr'];
    s.form.change({target: {name: 'audience_panel'}});
    await reply(positive);
    assert.equal(s.button.disabled, true);
    await s.preview()(positive);
    assert.equal(s.blocked(), false);
    assert.equal(s.button.disabled, false);
});

test('an unannounced selection change while waiting requires another preview', async () => {
    const s = screen(), reply = s.preview();
    s.fields.target = ['specific'];
    s.fields.target_company_id = ['42'];
    await reply(positive);
    assert.equal(s.button.disabled, true);
    assert.equal(s.blocked(), true);
    await s.preview()(positive);
    assert.equal(s.blocked(), false);
});

test('a new request immediately invalidates the previous successful preview', async () => {
    const s = screen();
    await s.preview()(positive);
    const retry = s.preview();
    assert.equal(s.button.disabled, true);
    await retry({count: null, examples: []});
    assert.equal(s.blocked(), true);
});

test('inconsistent or unreadable recipient samples invalidate even a previously valid preview', async () => {
    for (const data of [
        {count: 1, examples: []},
        {count: 1, examples: ['A', 'B']},
        {count: 6, examples: ['A', 'B', 'C', 'D']},
        {count: 6, examples: ['A', 'B', 'C', 'D', 'E', 'F']},
        {count: 1, examples: [null]},
        {count: 1, examples: [{}]},
        {count: 1, examples: ['  ']},
    ]) {
        const s = screen();
        await s.preview()(positive);
        await s.preview()(data);
        assert.equal(s.result.textContent, 'Preview unavailable.');
        assert.equal(s.button.disabled, true);
        assert.equal(s.blocked(), true);
        await s.preview()(positive);
        assert.equal(s.blocked(), false);
    }
});

test('five names suffice for larger audiences and distinct companies may share names', async () => {
    for (const count of [5, 6]) {
        const s = screen();
        await s.preview()({count, examples: ['Hotel', 'Hotel', 'C', 'D', 'E']});
        assert.equal(s.blocked(), false);
        assert.equal(s.result.textContent.endsWith('…'), count > 5);
    }
});

const updates = readFileSync(new URL('../../resources/views/admin/app-updates.blade.php', import.meta.url), 'utf8');
function updateScreen(prefix) {
    const elements = {};
    const element = key => elements[key] ??= {
        disabled: true, value: 'pos', classList: {toggle() {}},
        addEventListener(event, handler) { this[event] = handler; },
        closest() { return element(key + 'form'); },
        querySelector(name) { return element(key + name); },
    };
    const get = part => element('[data-audience-' + part + '="' + prefix + '"]');
    const fields = {audience:'pos', audience_scope:'all', audience_family:'all',
        recipient_role:'company_admin', windows_channel:'modern', points_text:'private draft'};
    const trigger = get('check');
    const form = trigger.closest();
    const requests = [];
    class Data extends URLSearchParams {
        constructor(input) { super(input ? fields : undefined); }
    }
    vm.runInNewContext(updates.slice(updates.indexOf('var audienceVersions'), updates.indexOf('// Task 1585: "Which shops"')), {
        document:{querySelector:element, getElementById:element}, FormData:Data,
        fetch:(url, options) => new Promise(resolve => requests.push({resolve, url, options})),
    });
    return {fields, form, requests, button:get('submit'), result:get('result'), check(response) {
        const promise = trigger.click();
        requests.at(-1).resolve(response);
        return promise;
    }, trigger};
}

for (const prefix of ['add', 'edit']) {
    test(prefix + ' POS preview handles upstream HTML, retries explicitly and never submits', async () => {
        const s = updateScreen(prefix);
        await s.check({ok:false, json:async () => JSON.parse('<html>')});
        assert.match(s.result.textContent, /Retry Check actual audience/);
        assert.equal(s.button.disabled, true);
        assert.equal(s.requests.length, 1);
        assert.equal(s.requests[0].options.body.has('points_text'), false);
        const result = {count:1, examples:['Example'], products:{pra:1, fbr:0, di:0},
            counters:{mixed:1, unknown:0, stale:0, unbound:0}, filters:{recipient_role:'company_admin', windows_channel:'modern'}};
        const good = {ok:true, json:async () => result};
        await s.check(good);
        assert.equal(s.button.disabled, false);
        assert.match(s.result.textContent, /mixed channels: 1/);
        let blocked = false;
        s.form.submit({preventDefault:() => {blocked=true;}});
        assert.equal(blocked, false);
        s.fields.windows_channel = 'legacy';
        s.form.submit({preventDefault:() => {blocked=true;}});
        assert.equal(blocked, true);
        await s.check(good);
        assert.equal(s.button.disabled, true);
        s.fields.windows_channel = 'modern';
        const stale = s.trigger.click();
        s.form.change({target:{name:'recipient_role'}});
        s.requests.at(-1).resolve(good);
        await stale;
        assert.equal(s.button.disabled, true);
        for (const data of [{...result, count:0}, {...result, products:{pra:0, fbr:0, di:1}},
            {...result, examples:[]}, {...result, counters:null}, {...result, count:0, examples:[], products:{pra:0,fbr:0,di:0}}]) {
            await s.check({ok:true, json:async () => data});
            assert.equal(s.button.disabled, true);
        }
        assert.ok(s.requests.every(r => r.url === '/admin/app-updates/audience-preview'));
    });
}
