import {test} from 'node:test';
import assert from 'node:assert/strict';
import {mkdtempSync, mkdirSync, writeFileSync, rmSync} from 'node:fs';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {betaManifest} from '../android-beta-manifest.mjs';

test('beta inventory binds all three bytes and distinct source versions without claiming phone QA', () => {
  const root = mkdtempSync(join(tmpdir(), 'android-manifest-'));
  try {
    for (const [module, code] of [['rider-app', 14], ['caller-app', 10]]) {
      mkdirSync(join(root, module, 'app'), {recursive: true});
      writeFileSync(join(root, module, 'app/build.gradle'), `versionName "1.8.0"\nversionCode ${code}\n`);
    }
    writeFileSync(join(root, 'rider-app/app/google-services.json'), '{"synthetic":true}');
    for (const name of ['taxnest-rider.apk', 'taxnest-caller.apk', 'taxnest-caller-plus.apk']) writeFileSync(join(root, name), name);
    const first = betaManifest('a'.repeat(40), root, root);
    assert.equal(first.rollout_status, 'OWNER_PHONE_TEST_REQUIRED');
    assert.deepEqual(first.artifacts.map(x => x.version_code), [14, 10, 10]);
    writeFileSync(join(root, 'taxnest-caller.apk'), 'different bytes');
    assert.notEqual(first.artifacts[1].sha256, betaManifest('a'.repeat(40), root, root).artifacts[1].sha256);
    writeFileSync(join(root, 'taxnest-caller-plus.apk'), 'different bytes');
    assert.throws(() => betaManifest('a'.repeat(40), root, root), /Duplicate APK content/);
    writeFileSync(join(root, 'taxnest-caller-plus.apk'), 'distinct Plus build');
    assert.throws(() => betaManifest('main', root, root), /SHA/);
    rmSync(join(root, 'taxnest-rider.apk'));
    assert.throws(() => betaManifest('a'.repeat(40), root, root));
  } finally { rmSync(root, {recursive: true, force: true}); }
});

test('full website inventory binds all seven packages and each push configuration', () => {
  const root = mkdtempSync(join(tmpdir(), 'android-fleet-manifest-'));
  try {
    for (const module of ['rider', 'caller', 'pos', 'fbr-pos', 'di', 'waiter']) {
      const app = join(root, `${module}-app`, 'app');
      mkdirSync(app, {recursive: true});
      writeFileSync(join(app, 'build.gradle'), 'versionName "1.2.3"\nversionCode 42\n');
      if (['rider', 'pos', 'fbr-pos'].includes(module)) {
        writeFileSync(join(app, 'google-services.json'), JSON.stringify({fixture: module}));
      }
      writeFileSync(join(root, `taxnest-${module}.apk`), module);
    }
    writeFileSync(join(root, 'taxnest-caller-plus.apk'), 'caller-plus');
    const full = betaManifest('b'.repeat(40), root, root, true);
    assert.deepEqual(full.artifacts.map(({name, package: id}) => [name, id]), [
      ['taxnest-rider.apk', 'pk.taxnest.rider'],
      ['taxnest-caller.apk', 'pk.taxnest.callerid'],
      ['taxnest-caller-plus.apk', 'pk.taxnest.callerid'],
      ['taxnest-pos.apk', 'pk.taxnest.pos'],
      ['taxnest-fbr-pos.apk', 'pk.taxnest.fbrpos'],
      ['taxnest-di.apk', 'pk.taxnest.di'],
      ['taxnest-waiter.apk', 'pk.taxnest.waiter'],
    ]);
    const posInput = join(root, 'pos-app/app/google-services.json');
    writeFileSync(posInput, '{"fixture":"updated"}');
    assert.notEqual(full.build_inputs_sha256, betaManifest('b'.repeat(40), root, root, true).build_inputs_sha256);
    writeFileSync(join(root, 'taxnest-waiter.apk'), 'di');
    assert.throws(() => betaManifest('b'.repeat(40), root, root, true), /Duplicate APK content/);
    writeFileSync(join(root, 'taxnest-waiter.apk'), 'waiter');
    rmSync(posInput);
    assert.throws(() => betaManifest('b'.repeat(40), root, root, true), /google-services\.json/);
    assert.equal(betaManifest('b'.repeat(40), root, root).artifacts.length, 3);
  } finally { rmSync(root, {recursive: true, force: true}); }
});

test('inventory rejects ambiguous or computed versions instead of recording a numeric prefix', () => {
  const root = mkdtempSync(join(tmpdir(), 'android-version-'));
  try {
    const literal = 'versionName "1.8.0"\nversionCode 16\n';
    for (const module of ['rider-app', 'caller-app']) {
      mkdirSync(join(root, module, 'app'), {recursive: true});
      writeFileSync(join(root, module, 'app/build.gradle'), literal);
    }
    writeFileSync(join(root, 'rider-app/app/google-services.json'), '{}');
    for (const name of ['rider', 'caller', 'caller-plus']) writeFileSync(join(root, `taxnest-${name}.apk`), name);
    const path = join(root, 'caller-app/app/build.gradle');
    const manifest = () => betaManifest('c'.repeat(40), root, root);
    for (const invalid of [
      literal.replace('16', '16 + 1'), literal.replace('16', '1_600'),
      literal.replace('"1.8.0"', '"1.8.0" + suffix'),
      literal + 'versionCode 17', literal + 'versionName "1.9.0"',
    ]) {
      writeFileSync(path, invalid);
      assert.throws(manifest, /Invalid source version/, invalid);
    }
    writeFileSync(path, '// versionCode 1\r\n  versionName "1.9.0"; // release\r\n  versionCode 17 // both flavors\r\n');
    assert.deepEqual(manifest().artifacts.slice(1).map(a => [a.version, a.version_code]),
      [['1.9.0', 17], ['1.9.0', 17]]);
  } finally { rmSync(root, {recursive: true, force: true}); }
});
