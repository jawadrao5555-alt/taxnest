// node --test scripts/tests/fbr-sales-archive-form.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const blade = readFileSync('resources/views/fbr-pos/reports.blade.php', 'utf8');
const start = blade.indexOf('<form method="GET" action="{{ route(\'fbrpos.reports\') }}"');
const end = blade.indexOf("@if($exportRange['from'] !== $ra->from)", start);
const block = blade.slice(start, end);

test('Apply GET closes before the archive POST and owns only its report filters', () => {
    assert.ok(start >= 0 && end > start);
    assert.deepEqual(block.match(/<\/?form\b/g), ['<form', '</form', '<form', '</form']);
    const [apply, archive] = block.match(/<form\b[\s\S]*?<\/form>/g);
    assert.match(apply, /pos\.apply_word/);
    assert.deepEqual([...apply.matchAll(/name="([^"]+)"/g)].map(m => m[1]), ['branch_id','from','to']);
    assert.doesNotMatch(apply, /@csrf|archive_create|_token/);
    assert.match(archive, /method="POST" action="{{ route\('fbrpos\.sales-archive\.create'\) }}"/);
    assert.match(archive, /@csrf/);
    assert.match(archive, /pos_history\.archive_create/);
    assert.match(archive, /@foreach\(\$exportRange \+/);
    assert.match(archive, /in_array\(\$key, \['from', 'to', 'branch_id'\], true\)/);
    assert.match(archive, /name="{{ \$key }}" value="{{ \$value }}"/);
    assert.match(block, /reports_enabled[\s\S]*?hasTable[\s\S]*?<form method="POST"/);
    assert.match(block, /analytics-pdf', \['from' => \$ra->from, 'to' => \$ra->to\]/);
    assert.match(block, /reports\.export-csv', \$exportRange/);
});
