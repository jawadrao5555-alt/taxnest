import { spawnSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { createReadStream } from 'node:fs';
import { realpath, stat } from 'node:fs/promises';
import { join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

// The two Caller variants deliberately share one package. Canonical host check
// distinguishes their APK content; an Android device cannot install both side by side.
const fleet = new Map([
  ['taxnest-pos.apk', 'pk.taxnest.pos'],
  ['taxnest-fbr-pos.apk', 'pk.taxnest.fbrpos'],
  ['taxnest-di.apk', 'pk.taxnest.di'],
  ['taxnest-waiter.apk', 'pk.taxnest.waiter'],
  ['taxnest-rider.apk', 'pk.taxnest.rider'],
  ['taxnest-caller.apk', 'pk.taxnest.callerid'],
  ['taxnest-caller-plus.apk', 'pk.taxnest.callerid'],
]);

function error(code, name, side) {
  throw new Error([code, name, side].filter(Boolean).join(': '));
}

function run(executable, args, stage, name, side, execute) {
  const result = execute(executable, args, {
    encoding: 'utf8', maxBuffer: 16 * 1024 * 1024, timeout: 120_000, windowsHide: true,
    env: { ...process.env, LANG: 'C', LC_ALL: 'C' },
  });
  if (result.error || result.status !== 0) error(stage, name, side);
  return result.stdout;
}

export function parseBadging(text, name, side) {
  const lines = text.split(/\r?\n/);
  const rows = lines.filter(row => row.startsWith('package:'));
  const match = rows.length === 1 &&
    /^package: name='([A-Za-z0-9._]+)' versionCode='([1-9][0-9]*)' versionName='([0-9]+\.[0-9]+\.[0-9]+)'(?:\s|$)/.exec(rows[0]);
  const versionCode = match && Number(match[2]);
  if (!match || !Number.isSafeInteger(versionCode)) error('invalid_apk_identity', name, side);
  // Older AAPT2 labels the minimum "sdkVersion"; newer AAPT2 also
  // exposes it as "minSdkVersion". A target SDK is not a minimum.
  const minimums = lines.filter(row => /^(?:sdkVersion|minSdkVersion)\b/.test(row));
  const minimum = minimums.length === 1 &&
    /^(?:sdkVersion|minSdkVersion):'([1-9][0-9]*)'$/.exec(minimums[0]);
  const minSdk = minimum && Number(minimum[1]);
  if (!minimum || !Number.isSafeInteger(minSdk)) error('invalid_apk_min_sdk', name, side);
  return { packageId: match[1], versionCode, versionName: match[3], minSdk };
}

export function parseSigner(text, name, side) {
  const rows = text.split(/\r?\n/).filter(row => /^Signer #[0-9]+ certificate SHA-256 digest:/.test(row));
  const signer = rows.length === 1 && /^Signer #1 certificate SHA-256 digest: ([a-fA-F0-9]{64})$/.exec(rows[0]);
  if (!signer) error('invalid_apk_signer', name, side);
  return signer[1].toLowerCase();
}

export function identifyAndroidApk(file, name, side, binaries, checkScript, execute = spawnSync) {
  const identity = parseBadging(run(binaries.aapt2, ['dump', 'badging', file], 'apk_badging_failed', name, side, execute), name, side);
  // Nonzero verification is a hard failure, even if output contains a digest.
  const signer = parseSigner(run(binaries.apksigner, ['verify', '--print-certs', file],
    'apk_signature_verification_failed', name, side, execute), name, side);
  // Enforces canonical filename↔package, host, and distinct Caller variants.
  // Compare to the installed baseline here, not to the current Gradle versions.
  run('bash', [checkScript, '--require-canonical-host', '--no-source-check', file],
    'apk_canonical_check_failed', name, side, execute);
  return { ...identity, signer };
}

async function hashFile(file, name, side) {
  try {
    if (!(await stat(file)).isFile()) error('unreadable_apk', name, side);
    const hash = createHash('sha256');
    for await (const chunk of createReadStream(file)) hash.update(chunk);
    return hash.digest('hex');
  } catch {
    error('unreadable_apk', name, side);
  }
}

function newerName(next, prior) {
  const parts = value => value.split('.').map(BigInt);
  const current = parts(next);
  const before = parts(prior);
  const index = current.findIndex((part, i) => part !== before[i]);
  return index >= 0 && current[index] > before[index];
}

export async function verifyAndroidUpgradeFleet(prior, candidate, adapters) {
  const checks = [];
  for (const [name, expectedPackage] of fleet) {
    const read = async (directory, side) => {
      const file = join(directory, name);
      const hash = await adapters.hash(file, name, side);
      const identity = await adapters.identify(file, name, side);
      if (identity.packageId !== expectedPackage) error('wrong_apk_package', name, side);
      return { ...identity, hash };
    };
    const old = await read(prior, 'prior');
    const next = await read(candidate, 'candidate');
    if (old.signer !== next.signer) error('apk_signer_changed', name);
    if (next.minSdk > old.minSdk) error('apk_min_sdk_increased', name, old.minSdk + ' → ' + next.minSdk);
    if (old.hash === next.hash) {
      if (old.versionCode !== next.versionCode || old.versionName !== next.versionName || old.minSdk !== next.minSdk) {
        error('unchanged_apk_identity_changed', name);
      }
    } else if (next.versionCode <= old.versionCode || !newerName(next.versionName, old.versionName)) {
      error('changed_apk_requires_version_increase', name);
    }
    checks.push({ name, unchanged: old.hash === next.hash, priorCode: old.versionCode, candidateCode: next.versionCode,
      priorMinSdk: old.minSdk, candidateMinSdk: next.minSdk });
  }
  return checks;
}

export async function main(args) {
  if (args.length < 2 || args.length > 3) {
    throw new Error('Usage: node scripts/verify-android-upgrade.mjs PRIOR_APK_DIR CANDIDATE_APK_DIR [ANDROID_BUILD_TOOLS_DIR]');
  }
  const [prior, candidate] = await Promise.all(args.slice(0, 2).map(directory => realpath(resolve(directory))));
  if (prior === candidate) error('prior_candidate_directories_must_differ');
  const tools = args[2] ? resolve(args[2]) : null;
  const binaries = Object.fromEntries(['aapt2', 'apksigner'].map(name => [name, tools ? join(tools, name) : name]));
  const checkScript = fileURLToPath(new URL('apk-release-check.sh', import.meta.url));
  const checks = await verifyAndroidUpgradeFleet(prior, candidate, {
    hash: hashFile,
    identify: (file, name, side) => identifyAndroidApk(file, name, side, binaries, checkScript),
  });
  for (const row of checks) {
    console.log(row.name + ': ' + (row.unchanged ? 'byte-identical' : row.priorCode + ' → ' + row.candidateCode) +
      ' (minSdk ' + row.priorMinSdk + ' → ' + row.candidateMinSdk + ')');
  }
  console.log('Verified offline continuity for all seven APKs. Installed-device testing remains separate.');
}

if (process.argv[1] && resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
  main(process.argv.slice(2)).catch(e => { console.error(e.message); process.exitCode = 1; });
}
