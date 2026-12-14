// Exercise the actual Alpine acknowledgement handler without a network or DB.
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';

for (const panel of ['pos', 'fbr-pos']) {
    test(panel + ' updates only the acknowledged bell row after a successful save', async () => {
        const template = readFileSync(new URL('../../resources/views/layouts/' + panel + '-app.blade.php', import.meta.url), 'utf8');
        const start = template.indexOf('async wnDismiss()');
        const end = template.indexOf('async wnTry(', start);
        assert.ok(start >= 0 && end > start);
        const handler = template.slice(start, end)
            .replaceAll('{{ (int) $whatsNewPopup->id }}', '41')
            .replace(/@if\(\$surveyPopup[^\n]*@endif/g, '');
        const seen = [];
        let success = false;
        const state = runInNewContext('({' + handler + '})', {
            document: { querySelector: () => ({ content: 'fixture' }) },
            CustomEvent: class { constructor(type, { detail }) { Object.assign(this, { type, detail }); } },
            window: {
                TnModalA11y: { close() {} },
                dispatchEvent: event => seen.push([event.type, event.detail.id]),
            },
            fetch: async (url, options) => {
                assert.equal(url, '/' + panel + '/whats-new/seen');
                assert.deepEqual(JSON.parse(options.body), { update_id: 41 });
                return { ok: true, json: async () => ({ ok: success }) };
            },
        });
        Object.assign(state, { wnOpen: true, $refs: {}, $nextTick: fn => fn() });
        assert.equal(await state.wnDismiss(), false);
        assert.equal(state.wnOpen, true);
        assert.deepEqual(seen, []);
        success = true;
        assert.equal(await state.wnDismiss(), true);
        assert.equal(state.wnOpen, false);
        assert.deepEqual(seen, [['whats-new-seen', 41]]);
    });
}
