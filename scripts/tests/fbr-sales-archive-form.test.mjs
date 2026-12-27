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
    assert.doesNotMatch(apply, /@csrf|archive_create|prepare_archive|sales_archive_range|_token/);
    assert.match(archive, /method="POST" action="{{ route\('fbrpos\.sales-archive\.create'\) }}"/);
    assert.match(archive, /@csrf/);
    assert.match(archive, /pos_history\.prepare_archive/);
    assert.match(archive, /@foreach\(\$exportRange \+/);
    assert.match(archive, /in_array\(\$key, \['from', 'to', 'branch_id'\], true\)/);
    assert.match(archive, /name="{{ \$key }}" value="{{ \$value }}"/);
    assert.match(block, /reports_enabled[\s\S]*?hasTable[\s\S]*?<form method="POST"/);
    assert.match(block, /analytics-pdf', \['from' => \$ra->from, 'to' => \$ra->to\]/);
    assert.match(block, /reports\.export-csv', \$exportRange/);
});

test('Archive describes the applied export range even when analytics is not shortened', () => {
    const archive = block.match(/<form method="POST"[\s\S]*?<\/form>/)[0];
    assert.match(archive, /aria-describedby="sales-archive-range"/);
    assert.match(archive, /id="sales-archive-range"/);
    assert.ok(archive.includes("__('pos_history.sales_archive_range', ['from' => $exportRange['from'], 'to' => $exportRange['to'], 'apply' => __('pos.apply_word')])"));
    assert.doesNotMatch(block, /pos_history\.archive_create/);
    assert.match(blade.slice(end), /The on-screen analytics shows a shorter period/);
});

for (const locale of ['en', 'rur', 'ur']) {
    test(locale + ' provides the resumable download label and applied dates', () => {
        const messages = readFileSync('lang/' + locale + '/pos_history.php', 'utf8');
        assert.match(messages, /'prepare_archive'\s*=>\s*'[^']+'/);
        const hint = messages.match(/'sales_archive_range'\s*=>\s*'([^']+)'/)?.[1];
        assert.ok(hint);
        assert.deepEqual(hint.match(/:\w+/g)?.sort(), [':apply', ':from', ':to']);
    });
}
