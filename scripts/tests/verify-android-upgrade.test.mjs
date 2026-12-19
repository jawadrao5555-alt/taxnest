import assert from 'node:assert/strict';
import { basename, dirname } from 'node:path';
import test from 'node:test';
import { identifyAndroidApk, verifyAndroidUpgradeFleet } from '../verify-android-upgrade.mjs';

const expected = new Map([
  ['taxnest-pos.apk', 'pk.taxnest.pos'], ['taxnest-fbr-pos.apk', 'pk.taxnest.fbrpos'],
  ['taxnest-di.apk', 'pk.taxnest.di'], ['taxnest-waiter.apk', 'pk.taxnest.waiter'],
  ['taxnest-rider.apk', 'pk.taxnest.rider'], ['taxnest-caller.apk', 'pk.taxnest.callerid'],
  ['taxnest-caller-plus.apk', 'pk.taxnest.callerid'],
]);
const hashA = 'a'.repeat(64), hashB = 'b'.repeat(64), signer = 'c'.repeat(64);
const binaries = { aapt2: 'aapt2', apksigner: 'apksigner' };

function fixture({ files = new Map(), behavior = () => ({}) } = {}) {
  const commands = [];
  const adapter = {
    async hash(file, name, side) {
      const row = files.get(file);
      if (row?.missing) throw new Error('unreadable_apk: ' + name + ': ' + side);
      return row?.hash ?? (side === 'prior' ? hashA : hashB);
    },
    identify(file, name, side) {
      return identifyAndroidApk(file, name, side, binaries, 'canonical.sh', (command, args) => {
        commands.push([command, ...args]);
        const row = files.get(file) ?? {};
        const old = side === 'prior';
        const bespoke = behavior(command, name, side);
        if (bespoke.status != null) return bespoke;
        if (command === 'aapt2') {
          return { status: 0, stdout: "package: name='" + (row.packageId ?? expected.get(basename(file))) +
            "' versionCode='" + (row.code ?? (old ? 10 : 11)) + "' versionName='" +
            (row.version ?? (old ? '1.9.0' : '1.10.0')) + "' platformBuildVersionName='15'\n" +
            (row.minimumLine ?? "sdkVersion:'" + (row.minSdk ?? (name.startsWith('taxnest-caller') ? 26 : 24)) + "'\n") +
            "targetSdkVersion:'36'\n" };
        }
        if (command === 'apksigner') {
          const output = bespoke.stdout ?? 'Signer #1 certificate SHA-256 digest: ' + (row.signer ?? signer) + '\n';
          return { status: 0, stdout: output };
        }
        assert.deepEqual([command, ...args], ['bash', 'canonical.sh', '--require-canonical-host', '--no-source-check', file]);
        return { status: 0, stdout: '' };
      });
    },
  };
  const verify = () => verifyAndroidUpgradeFleet('/prior', '/candidate', adapter);
  return { verify, commands };
}

test('checks all seven known paths and actual identity commands on both sides', async () => {
  const f = fixture({ files: new Map([['/candidate/taxnest-di.apk', { hash: hashA, code: 10, version: '1.9.0' }]]) });
  const rows = await f.verify();
  assert.deepEqual(rows.map(row => row.name), [...expected.keys()]);
  assert.deepEqual(rows.filter(row => row.unchanged).map(row => row.name), ['taxnest-di.apk']);
  const signerCalls = f.commands.filter(([cmd]) => cmd === 'apksigner');
  assert.equal(signerCalls.length, 14);
  assert.deepEqual(new Set(signerCalls.map(x => dirname(x[3]))), new Set(['/prior', '/candidate']));
  assert.ok(signerCalls.every(([, verify, printCerts]) => verify === 'verify' && printCerts === '--print-certs'));
  assert.equal(f.commands.filter(([cmd]) => cmd === 'bash').length, 14);
});

test('fails a missing or mislabelled prior APK instead of inventing a baseline', async () => {
  const path = '/prior/taxnest-fbr-pos.apk';
  await assert.rejects(fixture({ files: new Map([[path, { missing: true }]]) }).verify(), /unreadable_apk: taxnest-fbr-pos.apk: prior/);
  await assert.rejects(fixture({ files: new Map([[path, { packageId: 'pk.taxnest.pos' }]]) }).verify(),
    /wrong_apk_package: taxnest-fbr-pos.apk: prior/);
});

test('fails signer change, multiple signers and failed verification despite printed digest', async () => {
  await assert.rejects(fixture({ files: new Map([['/candidate/taxnest-rider.apk', { signer: hashB }]]) }).verify(),
    /apk_signer_changed: taxnest-rider.apk/);
  for (const [reply, expectedError] of [
    [{ stdout: 'Signer #1 certificate SHA-256 digest: ' + signer + '\nSigner #2 certificate SHA-256 digest: ' + signer }, /invalid_apk_signer/],
    [{ status: 1, stdout: 'Signer #1 certificate SHA-256 digest: ' + signer }, /apk_signature_verification_failed/],
  ]) {
    await assert.rejects(fixture({ behavior: (command, name, side) =>
      command === 'apksigner' && side === 'prior' ? reply : {} }).verify(), expectedError);
  }
});

test('rejects changed bytes without independently increasing both version fields', async () => {
  for (const row of [{ code: 10 }, { code: 9 }, { version: '1.9.0' }, { version: '1.8.99' }]) {
    await assert.rejects(fixture({ files: new Map([['/candidate/taxnest-waiter.apk', row]]) }).verify(),
      /changed_apk_requires_version_increase: taxnest-waiter.apk/);
  }
});

test('rejects wrongly flavoured Caller bytes even though both variants share the package ID', async () => {
  const f = fixture({ behavior: (cmd, name, side) =>
    cmd === 'bash' && name === 'taxnest-caller-plus.apk' && side === 'candidate' ? { status: 1 } : {} });
  await assert.rejects(f.verify(), /apk_canonical_check_failed: taxnest-caller-plus.apk: candidate/);
});

test('allows the existing API floors and proven lower floor with either AAPT2 label', async () => {
  const checks = await fixture({ files: new Map([
    ['/candidate/taxnest-waiter.apk', { minimumLine: "minSdkVersion:'23'\n" }],
  ]) }).verify();
  assert.deepEqual(checks.map(row => [row.priorMinSdk, row.candidateMinSdk]),
    [[24, 24], [24, 24], [24, 24], [24, 23], [24, 24], [26, 26], [26, 26]]);
});

test('blocks a raised minimum on either a regular APK or a Caller variant', async () => {
  for (const [name, minSdk, expected] of [
    ['taxnest-waiter.apk', 25, /apk_min_sdk_increased: taxnest-waiter.apk: 24 → 25/],
    ['taxnest-caller-plus.apk', 27, /apk_min_sdk_increased: taxnest-caller-plus.apk: 26 → 27/],
  ]) {
    await assert.rejects(fixture({ files: new Map([['/candidate/' + name, { minSdk }]]) }).verify(), expected);
  }
});

test('fails closed without an unambiguous numeric minimum on either side', async () => {
  for (const side of ['prior', 'candidate']) {
    for (const minimumLine of [
      '', "sdkVersion:'Baklava'\n", "sdkVersion:'24.0'\n",
      "minSdkVersion:'0'\n", "sdkVersion:'9007199254740992'\n",
      "sdkVersion:'24'\nminSdkVersion:'24'\n", "sdkVersion:24\n",
    ]) {
      await assert.rejects(fixture({ files: new Map([
        ['/' + side + '/taxnest-pos.apk', { minimumLine }],
      ]) }).verify(), new RegExp('invalid_apk_min_sdk: taxnest-pos.apk: ' + side));
    }
  }
});

