#!/usr/bin/env node
// Reviewed 19 Dec 2026: Agent 1.13.60 changes only the two root lockfile version fields. All dependencies are unchanged.
// Reviewed 17 Dec 2026: Vite 7.3.8 in root and mockup; only version, registry URL and integrity changed.
// Reviewed: Agent 1.13.59 advances only the two root lockfile release versions.
// Reviewed: Agent 1.13.57 uses a new release identity for the scoped semver updates.
// The mockup lock updates semver; the Agent graph drops one redundant nested entry.
// Reviewed: Agent 1.13.55 changes only the two root lockfile version fields.
// Reviewed 5 Dec 2026: Agent 1.13.50 pins patched cross-spawn, minimatch and glob.
// Reviewed 2 Dec 2026: pin patched ws, minimatch and tar for both Agent and gateway audits.
// Agent 1.13.48 retains the Windows compatibility facade and updates upstream tar to 8.0.5.
// Agent 1.13.43 updates cross-spawn to 7.1.0 for GHSA-ghv9-86vm-4v8m. Other locked dependencies are unchanged.
// Agent 1.13.42 changes only the two root release version fields.
// Reviewed 28 November: Agent 1.13.41 advances only the two root release version fields.
// Reviewed 27 November: Agent 1.13.40 advances only the two root release version fields.
// Reviewed 19 November: Agent 1.13.39 changes only the two root version fields. Dependencies are unchanged.
// Reviewed 12 November: Agent 1.13.37 changes only the two root release version fields.
// Reviewed 7 November: only Agent root release versions advance 1.13.35 -> 1.13.36; dependencies unchanged.
// Reviewed 5 November: only Agent root release versions advance 1.13.34 -> 1.13.35; dependency graph unchanged.
/**
 * Offline guard for the five committed npm lockfiles.
 *
 * The registry-host migration must not alter versions, integrity values, or
 * dependency edges. The graph fingerprint below excludes only `resolved`;
 * every other lockfile field remains covered by the fingerprint.
 */

import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

// Reviewed 31 Oct 2026: follow-redirects 1.16.2 and minimatch upstream 11.0.1
// close GHSA-mrwp-f3q8-3g9p / GHSA-g3hv-75wg-m249. The hash-pinned
// facade preserves old callable packaging APIs without an older matching engine.
// Reviewed 5 Nov 2026: Agent 1.13.34: full JSON comparison changes only two root release version fields.
// Reviewed 5 Nov 2026: Agent 1.13.33 changes only the two root version fields; full JSON comparison preserves the dependency graph.
// Reviewed 4 Nov 2026: Agent 1.13.32 changes only the two root version fields; dependency graph preserved.
// Reviewed 4 Nov 2026: Agent 1.13.31; full JSON comparison shows only two root version fields changed.
// Reviewed 3 Nov 2026: Agent 1.13.30 adds the separate PRA + IMS bridge.
// Full JSON comparison confirms only the two root release-version fields changed.
// Reviewed 2 Nov 2026: Agent 1.13.29 reconciles the customer bulk with 1.13.28.
// Only the two root release-version fields change; dependency entries remain identical.
// Reviewed 2 Nov 2026: Agent 1.13.28 adds opt-in thermal paper sizing.
// Compared the entire lock: only the two root version fields changed.
// Reviewed 2 Nov 2026: Agent 1.13.27 carries the printer-default-paper fix;
// 1.13.26 is reserved by the separate customer-bulk PR. A full lock comparison
// confirmed that only the two root release-version fields changed.
// Reviewed 31 Oct 2026: Agent 1.13.25 avoids replacing the released 1.13.24 tag.
// Only the two root version fields change; dependency versions/integrities/edges stay pinned.
// Reviewed 27 Oct 2026: owner-requested Agent bulk uses source identity 1.13.24.
// Preserve the current patched dependency graph; only root version identity changes.
// Reviewed 24 Oct 2026 (PR #275): Agent identity 1.13.23 packages IMS
// discovery without replacing immutable v1.13.22. Only the two root version
// fields change; all dependency entries, integrity values and edges stay pinned.
// Reviewed 24 Oct 2026: exact Electron runtime 42.11.16 blocks compromised
// eMudhra certificates (GHSA-jr5w-w6x2-84p9). Undici 6.29.1/7.30.1 and
// fast-uri 3.1.9 close the new build-tool advisories. Mockup Zod 4.6.6
// closes GHSA-mrhx-c7xc-m3w5; no source imports Zod. Only these five
// package entries and direct specs change; counts, dependency edges and local
// fork hashes remain pinned. Fresh lock audits and native packaging required.
// Reviewed 23 Oct 2026: Electron/package/build runtime 42.11.9 addresses
// GHSA-x562-297c-g43g, GHSA-3qxv-5xgr-q7w9 and GHSA-h3v5-h239-pg29.
// Agent source identity 1.13.22 preserves immutable released v1.13.21.
// Only the root identity/Electron spec and Electron package entry change;
// all remaining 306 entries, dependency edges, counts and fork hashes stay pinned.
// Reviewed 22 Oct 2026: pin Electron/package/build runtime 42.11.3 for
// GHSA-fw47-9c62-h3vw. Only the root Electron spec and Electron package entry
// change; all other locked entries, counts and local-fork hashes stay pinned.
// Reviewed 21 Oct 2026: Agent package identity advances to 1.13.21 to release
// the already-reviewed redirect patch without overwriting immutable v1.13.20.
// Dependency versions, edges, integrity values and source checks are unchanged.
// Reviewed 21 Oct 2026: Vite 7.3.7 (root/mockup) and follow-redirects
// 1.16.1 (root/Agent) address GHSA-587h-7wmj-h5pm and GHSA-q3jh-wrc6-jgq8
// plus related advisories. Only those version, resolved and integrity fields
// changed; package counts, dependency edges and all source checks stay pinned.
// Reviewed 7 Oct 2026: root shell-quote 1.11.0 addresses GHSA-pqg4-j6r4-53mv.
// Reviewed 6 Oct 2026: source-map-js 1.2.2 and root selector-parser 7.1.6
// address GHSA-68fv-2mgg-jv7q / GHSA-rj75-hqrm-r3gf. All other
// graph entries, local-fork hashes and registry/integrity checks stay pinned.
// Pin the reviewed picomatch security fork for GHSA-fc5q-39xc-vjpf.
// GHSA-26pv-57r2-4g6r: Axios 1.22.0 uses the existing follow-redirects
// 1.16.2 and drops its sole proxy-from-env edge in both affected locks.
const LOCKS = [
  {
    lock: 'package-lock.json',
    packages: 243,
    resolved: 236,
    graph: '5c54226d6c74d25a10cb92b8054e96a143044493526da852a59c7d6f389242c3',
  },
  {
    lock: 'agent-realtime-gateway/package-lock.json',
    packages: 2,
    resolved: 1,
    graph: 'a822a65d8f0bdbc55c8ae7dfeb4954397a02b05adf702fcb8f5b487653c12ae1',
  },
  {
    lock: 'artifacts/mockup-sandbox/package-lock.json',
    packages: 318,
    resolved: 311,
    graph: 'dfa0234ed3ae7af1ff9b9bc71f8dfcf32f84d7f54a219effabcfe96b8442140f',
  },
  {
    lock: 'pra-agent/package-lock.json',
    // 1.13.62: build-only plist 5.0.1 and xmldom 0.9.12 replace plist 3 and its base64-js edge.
    packages: 284,
    resolved: 283,
    // 1.13.74 changes the two root version fields only; dependencies unchanged.
    // 1.13.73 updates ws, js-yaml, glob and its required minimatch and path-scurry pins.
    // 1.13.72 updates build-only minimatch and tar facades, upstream pins and two matcher dependencies.
    graph: '956381c430a6735aa324fa29b4c022ada6925ff25933d44e57c6687f791494bc',
  },
  {
    lock: 'tools/video-pipeline/package-lock.json',
    packages: 2,
    resolved: 1,
    graph: '6f0c93bd9311f920e9e43075f21bc77b06cbadbd342814dfc8a01ddf567f95a4',
  },
];

const PUBLIC_REGISTRY = 'https://registry.npmjs.org/';
const SRI = /^(?:sha1|sha256|sha384|sha512)-[A-Za-z0-9+/]+={0,2}$/;
const scriptRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const rootFlag = process.argv.indexOf('--root');
const root = path.resolve(
  rootFlag === -1 ? scriptRoot : (process.argv[rootFlag + 1] ?? ''),
);
const errors = [];


// Only explicitly reviewed local security/compatibility packages are allowed. Every file is
// hash-pinned below; local packages are not silently exempt from validation.
const FORK_FILES = {
  "LICENSE": "35bdd8a44339719441900fb50fbefc5e2dca1ca662cbaed7a687de842c8b70f2",
  "PATCH.md": "0846cca26dbe372499f1445eee2f0eaedfa9e7c4286e83b409d4407b4228ecd5",
  "README.md": "947b0fc3cc12eaaa070207126213fbdf9ab2bf8cd13dcc6e4007b36b79309866",
  "index.js": "332ea07c7b006361aad12aa994ca75dc1db8e8382b884909e2f38f10b85c88a4",
  "lib/compile.js": "925bd3f251d79825fa03b3230678ac2d2fd3291906ff89a8e4eda7616534d7cf",
  "lib/constants.js": "c18ac5adb57308f1ce42a28552da3a31f5d83709743ebd9a636336813a744d4b",
  "lib/depth-guard.js": "aa2a5b699212348a3d6a6903c06ab308d6c925e39358b0a26188ecae40a731e4",
  "lib/expand.js": "7a81ed45b9b873ac19df030a0b2a1aa02c5016425d43c2e049ce4775fa622e3d",
  "lib/parse.js": "7edbc21687b6e031a5cc17b2c38bfc8377320968a573f5e369f58b07a40e5a64",
  "lib/stringify.js": "ab1fa4364cc41ce6c4bdafcf22775b9941653c78c44367b3d2134862afeb2e4c",
  "lib/utils.js": "b5a7596aa67730412b3c029ef09e84e6b67b8e445cffd35d1d295549c89066c7",
  "package.json": "41ae524edddcd03b8289de9cfb73051115fc6830cb1042c69ee7e204caf9e542"
};
const MINIMATCH_FILES = {
  "PATCH.md": "9294085245c89999340b71a79ff9500e20e6224278cb1c4ad3910be7e184961a",
  "index.cjs": "be7f390d0dc24f63701967225c9ac87d025882ea7dc07750f1f34547fab58545",
  "package.json": "4894bcad22c6f4c8d262820cc6a48da11a06a47ddf16dce60acd73f5d363c7f2"
};
const GLOB_FILES = {
  "index.cjs": "c1a6930e4a809c8e538f87f2a4579bf93db564f5b3629c84cb78ec51bbd27081",
  "package.json": "bfc9848e08c7f34d9003fc4ab8b7d27de5674fe81c9c6f37afaeff12ba6cda33"
};
const TAR_FILES = {
  "index.cjs": "3c0a5bc20123c5828553fbaf3647964c816df483d8d33235781b6b37edec831b",
  "package.json": "0d8d2449daac3925346e5de34b2f189784596d7fbb6f479c9911a6988066ab5f"
};
function reviewedFork(lockPath, entryPath, pkg) {
  if (lockPath === 'pra-agent/package-lock.json' && entryPath === 'node_modules/minimatch') {
    return pkg.resolved === 'file:vendor/minimatch-compat' &&
      pkg.name === '@taxnest/minimatch-compat' && pkg.version === '11.0.26-taxnest.1';
  }
  if (lockPath === 'pra-agent/package-lock.json' && entryPath === 'node_modules/glob') {
    return pkg.resolved === 'file:vendor/glob-compat' &&
      pkg.name === '@taxnest/glob-compat' && pkg.version === '15.0.14-taxnest.1';
  }
  if (lockPath === 'pra-agent/package-lock.json' && entryPath === 'node_modules/tar') {
    return pkg.resolved === 'file:vendor/tar-compat' &&
      pkg.name === '@taxnest/tar-compat' && pkg.version === '8.2.3-taxnest.1';
  }

  const expected = lockPath === 'package-lock.json'
    ? 'file:tools/npm-patches/braces'
    : lockPath === 'artifacts/mockup-sandbox/package-lock.json'
      ? 'file:../../tools/npm-patches/braces' : undefined;
  return entryPath === 'node_modules/braces' && expected &&
    pkg.resolved === expected && pkg.name === '@taxnest/braces-bounded' &&
    pkg.version === '3.0.3-taxnest.1';
}
const forkRoot = path.join(root, 'tools/npm-patches/braces');
function forkInventory(dir, prefix = '') {
  return fs.readdirSync(dir, { withFileTypes: true }).flatMap(entry => {
    const name = prefix + entry.name;
    if (entry.isSymbolicLink()) throw new Error('symlink in reviewed fork');
    return entry.isDirectory() ? forkInventory(path.join(dir, entry.name), name + '/') : [name];
  });
}
try {
  if (JSON.stringify(forkInventory(forkRoot).sort()) !== JSON.stringify(Object.keys(FORK_FILES).sort())) {
    errors.push('reviewed fork source inventory differs');
  }
} catch { errors.push('reviewed fork source inventory unreadable'); }

for (const [file, expected] of Object.entries(FORK_FILES)) {
  try {
    const actual = crypto.createHash('sha256').update(fs.readFileSync(path.join(forkRoot, file))).digest('hex');
    if (actual !== expected) errors.push(`reviewed fork source hash mismatch: ${file}`);
  } catch { errors.push(`reviewed fork source missing: ${file}`); }
}

for (const [name, files] of [['minimatch', MINIMATCH_FILES], ['glob', GLOB_FILES], ['tar', TAR_FILES]]) {
  const source = path.join(root, 'pra-agent/vendor', `${name}-compat`);
  try {
    if (JSON.stringify(forkInventory(source).sort()) !== JSON.stringify(Object.keys(files).sort())) {
      errors.push(`reviewed ${name} facade source inventory differs`);
    }
    for (const [file, expected] of Object.entries(files)) {
      const actual = crypto.createHash('sha256').update(fs.readFileSync(path.join(source, file))).digest('hex');
      if (actual !== expected) errors.push(`reviewed ${name} facade source hash mismatch: ${file}`);
    }
  } catch { errors.push(`reviewed ${name} facade source unreadable`); }
}

function withoutResolved(value) {
  if (Array.isArray(value)) return value.map(withoutResolved);
  if (!value || typeof value !== 'object') return value;
  return Object.fromEntries(
    Object.keys(value)
      .filter((key) => key !== 'resolved')
      .sort()
      .map((key) => [key, withoutResolved(value[key])]),
  );
}

function graphFingerprint(lock) {
  return crypto
    .createHash('sha256')
    .update(JSON.stringify(withoutResolved(lock)))
    .digest('hex');
}

function manifestDependencies(manifest) {
  const result = {};
  for (const key of [
    'dependencies',
    'devDependencies',
    'optionalDependencies',
    'peerDependencies',
  ]) {
    if (manifest[key]) result[key] = manifest[key];
  }
  return result;
}

for (const expected of LOCKS) {
  const lockPath = path.join(root, expected.lock);
  const manifestPath = path.join(path.dirname(lockPath), 'package.json');
  let lock;
  let manifest;

  try {
    lock = JSON.parse(fs.readFileSync(lockPath, 'utf8'));
    manifest = JSON.parse(fs.readFileSync(manifestPath, 'utf8'));
  } catch (error) {
    errors.push(`${expected.lock}: unable to read JSON (${error.message})`);
    continue;
  }

  if (lock.lockfileVersion !== 3) {
    errors.push(`${expected.lock}: expected lockfileVersion 3`);
  }
  if (!lock.packages || typeof lock.packages !== 'object') {
    errors.push(`${expected.lock}: missing packages object`);
    continue;
  }

  const entries = Object.entries(lock.packages);
  const resolvedEntries = entries.filter(([, pkg]) => pkg && pkg.resolved);
  const privateEntries = resolvedEntries.filter(([entryPath, pkg]) => {
    if (reviewedFork(expected.lock, entryPath, pkg)) return false;
    try {
      const url = new URL(pkg.resolved);
      return url.protocol !== 'https:' || url.host !== 'registry.npmjs.org';
    } catch {
      return true;
    }
  });
  const invalidIntegrity = resolvedEntries.filter(
    ([entryPath, pkg]) => !reviewedFork(expected.lock, entryPath, pkg) &&
      (typeof pkg.integrity !== 'string' || !SRI.test(pkg.integrity)),
  );

  if (entries.length !== expected.packages) {
    errors.push(
      `${expected.lock}: expected ${expected.packages} package entries, found ${entries.length}`,
    );
  }
  if (resolvedEntries.length !== expected.resolved) {
    errors.push(
      `${expected.lock}: expected ${expected.resolved} resolved entries, found ${resolvedEntries.length}`,
    );
  }
  if (privateEntries.length) {
    errors.push(
      `${expected.lock}: ${privateEntries.length} resolved URL(s) are not ${PUBLIC_REGISTRY}`,
    );
  }
  if (invalidIntegrity.length) {
    errors.push(`${expected.lock}: resolved package(s) missing valid SRI integrity`);
  }

  const rootPackage = lock.packages[''];
  if (!rootPackage) {
    errors.push(`${expected.lock}: missing root package entry`);
  } else {
    const lockedDependencies = manifestDependencies(rootPackage);
    const declaredDependencies = manifestDependencies(manifest);
    if (JSON.stringify(withoutResolved(lockedDependencies)) !== JSON.stringify(withoutResolved(declaredDependencies))) {
      errors.push(`${expected.lock}: root manifest dependency declarations drifted`);
    }
  }

  const actualGraph = graphFingerprint(lock);
  if (actualGraph !== expected.graph) {
    errors.push(
      `${expected.lock}: version/integrity/dependency graph fingerprint changed (${actualGraph})`,
    );
  }

  console.log(
    `${expected.lock}: ${entries.length} packages, ${resolvedEntries.length} reviewed resolved sources, graph ${actualGraph}`,
  );
}

if (errors.length) {
  console.error('\nNPM LOCK PORTABILITY GUARD FAILED');
  for (const error of errors) console.error(`- ${error}`);
  process.exit(1);
}

console.log('NPM LOCK PORTABILITY GUARD PASSED');
