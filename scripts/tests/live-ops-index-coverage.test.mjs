import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';

const controller = readFileSync(new URL('../../app/Http/Controllers/SaasAdmin/AdminLiveOpsController.php', import.meta.url), 'utf8');
const view = readFileSync(new URL('../../resources/views/saas-admin/live-ops/index.blade.php', import.meta.url), 'utf8');

test('bounded Live Ops histories disclose omitted retained records', () => {
    for (const key of ['reports', 'remediations', 'commands', 'audit']) {
        assert.match(controller, new RegExp("'" + key + "'\\s*=>"));
        assert.match(view, new RegExp("data-history-coverage=\\\"" + key + "\\\""));
    }
    assert.match(controller, /limit\(\$limit \+ 1\)/);
    assert.match(controller, /\$rows->count\(\) > \$limit/);
    assert.doesNotMatch(controller, /->count\(\)\s*;/);
});

test('missing history stays unknown instead of reporting zero events', () => {
    assert.match(controller, /return \[collect\(\), null\]/);
    for (const key of ['reports', 'remediations', 'commands', 'audit']) {
        assert.ok(view.includes("data_get($historyCoverage, '" + key + ".omitted') === null"));
    }
});
