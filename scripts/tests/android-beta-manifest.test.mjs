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
