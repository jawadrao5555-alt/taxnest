import {readFileSync, writeFileSync} from 'node:fs';
import {createHash} from 'node:crypto';
import {resolve, join} from 'node:path';
import {pathToFileURL} from 'node:url';

const sha256 = bytes => createHash('sha256').update(bytes).digest('hex');

// These modules use one literal declaration per field. Do not guess a
// flavor's effective version from the first digits of a Gradle expression.
function sourceVersion(gradle) {
  const lines = gradle.split(/\r?\n/).map(line => line.trim());
  const names = lines.filter(line => /^versionName\b/.test(line));
  const codes = lines.filter(line => /^versionCode\b/.test(line));
  if (names.length !== 1 || codes.length !== 1) throw new Error('Invalid source version');
  const version = names[0].match(/^versionName\s+"(\d+\.\d+\.\d+)"\s*;?\s*(?:\/\/.*)?$/)?.[1];
  const code = Number(codes[0].match(/^versionCode\s+([1-9]\d*)\s*;?\s*(?:\/\/.*)?$/)?.[1]);
  if (!version || !Number.isSafeInteger(code)) throw new Error('Invalid source version');
  return {version, code};
}

// Invoked only AFTER APK identity, signing-lineage and Firebase guards pass.
export function betaManifest(source, directory, root = process.cwd(), allWebsiteApps = false) {
  if (!/^[a-f0-9]{40}$/.test(source)) throw new Error('Full lowercase source SHA required');
  const apps = [
    ['rider-app', 'taxnest-rider.apk', 'pk.taxnest.rider'],
    ['caller-app', 'taxnest-caller.apk', 'pk.taxnest.callerid'],
    ['caller-app', 'taxnest-caller-plus.apk', 'pk.taxnest.callerid'],
  ];
  const firebaseModules = ['rider-app'];
  if (allWebsiteApps) {
    apps.push(
      ['pos-app', 'taxnest-pos.apk', 'pk.taxnest.pos'],
      ['fbr-pos-app', 'taxnest-fbr-pos.apk', 'pk.taxnest.fbrpos'],
      ['di-app', 'taxnest-di.apk', 'pk.taxnest.di'],
      ['waiter-app', 'taxnest-waiter.apk', 'pk.taxnest.waiter'],
    );
    firebaseModules.push('pos-app', 'fbr-pos-app');
  }
  const firebaseInputs = Object.fromEntries(firebaseModules.map(module => [
    `${module.replace(/-app$/, '').replaceAll('-', '_')}_firebase_sha256`,
    sha256(readFileSync(join(root, module, 'app/google-services.json'))),
  ]));
  // Caller and Caller Plus share a package ID, but are distinct builds.
  const seenDigests = new Set();
  return {
    schema_version: 1, product: 'taxnest-android-release', source_sha: source,
    build_inputs_sha256: sha256(JSON.stringify({
      signer_sha256: '490d5c3bae13abb212bfe2a33abac66e8387e623cc0ecd724c5fdd8ffb72245b',
      ...firebaseInputs,
      gradle: '8.11.1', java: '17',
    })),
    built_at: new Date().toISOString(), rollout_status: 'OWNER_PHONE_TEST_REQUIRED',
    artifacts: apps.map(([module, name, applicationId]) => {
      const gradle = readFileSync(join(root, module, 'app/build.gradle'), 'utf8');
      const {version, code} = sourceVersion(gradle);
      const bytes = readFileSync(join(directory, name));
      if (!bytes.length) throw new Error('Empty artifact');
      const digest = sha256(bytes);
      if (seenDigests.has(digest)) throw new Error(`Duplicate APK content: ${name}`);
      seenDigests.add(digest);
      return {name, package: applicationId, version, version_code: code, size: bytes.length, sha256: digest};
    }),
  };
}
if (process.argv[1] && import.meta.url === pathToFileURL(resolve(process.argv[1])).href) {
  const [source, directory, scope] = process.argv.slice(2);
  if (scope !== undefined && scope !== 'all-website-apps') throw new Error('Unknown Android beta scope');
  const manifest = betaManifest(source, directory, process.cwd(), scope === 'all-website-apps');
  writeFileSync(join(directory, 'beta-manifest.json'), JSON.stringify(manifest, null, 2) + '\n');
}
