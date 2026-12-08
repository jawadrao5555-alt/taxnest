'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const test = require('node:test');
const { promisify } = require('node:util');
const asar = require('@electron/asar');
const glob = require('glob');
const rimraf = require('rimraf');

test('the locked glob packages an actual ASAR with dotfiles and unpacked content', async t => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'taxnest packaging '));
  t.after(() => fs.rmSync(root, { recursive: true, force: true }));
  const source = path.join(root, 'source');
  fs.mkdirSync(path.join(source, 'native'), { recursive: true });
  fs.writeFileSync(path.join(source, 'main.js'), 'fixture application');
  fs.writeFileSync(path.join(source, '.fixture'), 'include dotfile');
  fs.writeFileSync(path.join(source, 'native', 'module.node'), 'fixture native data');
  const archive = path.join(root, 'app.asar');

  await asar.createPackageWithOptions(source, archive, { unpack: '**/*.node' });

  assert.equal(asar.extractFile(archive, 'main.js').toString(), 'fixture application');
  assert.equal(asar.extractFile(archive, '.fixture').toString(), 'include dotfile');
  assert.equal(fs.readFileSync(path.join(archive + '.unpacked', 'native', 'module.node'), 'utf8'), 'fixture native data');
});

test('callback and synchronous glob calls preserve legacy cleanup and path matching', async t => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'taxnest cleanup '));
  t.after(() => fs.rmSync(root, { recursive: true, force: true }));
  for (const name of ['a.tmp', 'b.tmp', 'keep.txt']) fs.writeFileSync(path.join(root, name), '');
  const names = await promisify(glob.glob)('*.tmp', { cwd: root });
  assert.deepEqual(names, ['a.tmp', 'b.tmp']);
  assert.deepEqual(glob.sync('{a,b}.tmp', { cwd: root }), names);
  assert.equal(glob.hasMagic('{a,b}.tmp'), true);
  await promisify(rimraf)(path.join(root, '*.tmp'));
  assert.deepEqual(fs.readdirSync(root), ['keep.txt']);
});
