const { test } = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { runInNewContext } = require('node:vm');
const { resolve } = require('node:path');

test('survey edit lock follows all response rows across modal reuse', () => {
    const blade = readFileSync(resolve(__dirname, '../../resources/views/admin/surveys.blade.php'), 'utf8');
    assert.match(blade, /\$sv->seen_count > 0 \? 'true' : 'false'/);
    const source = blade.match(/function openEditModal\([\s\S]*?\n        \}/)[0];
    const nodes = {};
    const document = {
        getElementById(id) {
            if (!nodes[id]) {
                const classes = new Set(['hidden']);
                nodes[id] = { classList: {
                    add: (...names) => names.forEach(name => classes.add(name)),
                    remove: (...names) => names.forEach(name => classes.delete(name)),
                    has: name => classes.has(name),
                } };
            }
            return nodes[id];
        },
    };
    document.getElementById('editSurveyForm').elements = Object.fromEntries(
        ['starts_at', 'expires_at', 'response_policy', 'target_companies', 'target_users', 'target_roles']
            .map(name => [name, {}])
    );
    const open = runInNewContext('(' + source + ')', { document, _editBuilderRef: null });
    for (const published of [false, true]) {
        for (const answeredAt of [null, '2026-01-01']) {
            for (const rows of [[{ answered_at: answeredAt }], []]) {
                const locked = rows.length > 0; // seen_count includes rows without answers
                open(1, 'Example', '', [], false, 'pos_all', published, locked);
                assert.equal(nodes.editSurveySubmitBtn.disabled, locked);
                assert.equal(nodes.editHasResponsesWarn.classList.has('hidden'), !locked);
                assert.equal(nodes.editPublish.checked, published);
            }
        }
    }
});
