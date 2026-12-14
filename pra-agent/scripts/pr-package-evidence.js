'use strict';

// QA evidence only. This script never signs, launches, installs or uploads either package.
const { execFileSync } = require('node:child_process');
const { createHash } = require('node:crypto');
const fs = require('node:fs');
const path = require('node:path');

async function packageEvidence(root, expectedHead) {
  if (typeof expectedHead !== 'string' || !/^[a-f0-9]{40}$/.test(expectedHead)) throw new Error('Invalid expected PR head');
  const head = execFileSync('git', ['rev-parse', '--verify', 'HEAD^{commit}'], { cwd: root, encoding: 'utf8' }).trim();
  if (head !== expectedHead) throw new Error('Checked-out commit does not match the PR head');

  const { version } = JSON.parse(fs.readFileSync(path.join(root, 'pra-agent/package.json'), 'utf8'));
  if (typeof version !== 'string' || !/^\d+\.\d+\.\d+$/.test(version)) throw new Error('Invalid Agent version');
  const assets = [];
  for (const name of [`TaxNest-Agent-Setup-${version}.exe`, 'TaxNest-PRA-Agent-Windows.zip']) {
    const filename = path.join(root, 'pra-agent/dist', name);
    const stat = fs.lstatSync(filename);
    if (!stat.isFile() || stat.size < 1000000) throw new Error('Missing or undersized Windows output: ' + name);
    const hash = createHash('sha256');
    let size = 0;
    for await (const chunk of fs.createReadStream(filename)) { hash.update(chunk); size += chunk.length; }
    if (size !== stat.size) throw new Error('Windows output changed while reading: ' + name);
    assets.push({ name, size, sha256: hash.digest('hex') });
  }
  return { schema_version: 1, purpose: 'disposable_pr_verification', product: 'taxnest-pra-agent', version, source_sha: head, assets };
}

if (require.main === module) {
  packageEvidence(path.resolve(__dirname, '../..'), process.env.EXPECTED_PR_HEAD).then(evidence => {
    const json = JSON.stringify(evidence, null, 2);
    process.stdout.write(json + '\n');
    if (process.env.GITHUB_STEP_SUMMARY) fs.appendFileSync(process.env.GITHUB_STEP_SUMMARY,
      '### Disposable Windows package evidence\n\n```json\n' + json + '\n```\n\n');
  }).catch(e => { console.error(e.message); process.exitCode = 1; });
}

module.exports = { packageEvidence };
