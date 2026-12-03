'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const { createHash } = require('node:crypto');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { packageEvidence } = require('../scripts/pr-package-evidence');

test('reports exact committed source, both expected output names and full-file byte counts and hashes', async t => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'tn-qa-package-'));
  t.after(() => fs.rmSync(root, { recursive: true, force: true }));
  const dist = path.join(root, 'pra-agent', 'dist');
  fs.mkdirSync(dist, { recursive: true });
  const git = (...args) => execFileSync('git', args, { cwd: root, encoding: 'utf8' }).trim();
  git('init', '--quiet');
  fs.writeFileSync(path.join(root, 'pra-agent', 'package.json'), '{"version":"1.2.3"}');
  git('add', 'pra-agent/package.json');
  git('-c', 'user.name=QA', '-c', 'user.email=qa@example.invalid', '-c', 'commit.gpgsign=false', 'commit', '--quiet', '-m', 'fixture');
  const sha = git('rev-parse', 'HEAD');
  const names = ['TaxNest-Agent-Setup-1.2.3.exe', 'TaxNest-PRA-Agent-Windows.zip'];
  const assets = names.map((name, i) => {
    const bytes = Buffer.alloc(1000000 + i, 65 + i);
    fs.writeFileSync(path.join(dist, name), bytes);
    return { name, size: bytes.length, sha256: createHash('sha256').update(bytes).digest('hex') };
  });
  assert.deepEqual(await packageEvidence(root, sha), {
    schema_version: 1, purpose: 'disposable_pr_verification', product: 'taxnest-pra-agent',
    version: '1.2.3', source_sha: sha, assets,
  });
  await assert.rejects(() => packageEvidence(root, 'a'.repeat(40)), /does not match/);
  await assert.rejects(() => packageEvidence(root, 'HEAD'), /Invalid expected/);
  fs.truncateSync(path.join(dist, names[0]), 999999);
  await assert.rejects(() => packageEvidence(root, sha), /undersized/);
  fs.renameSync(path.join(dist, names[0]), path.join(dist, 'wrong-name.exe'));
  await assert.rejects(() => packageEvidence(root, sha), /ENOENT/);
});
