import { createHash } from 'node:crypto';
import { readFile } from 'node:fs/promises';
import { pathToFileURL } from 'node:url';

const origin = 'https://taxnest.pk';
const apps = new Map([
  ['taxnest-pos.apk', 'pos'],
  ['taxnest-fbr-pos.apk', 'fbrpos'],
  ['taxnest-di.apk', 'di'],
  ['taxnest-waiter.apk', 'waiter'],
  ['taxnest-rider.apk', 'rider'],
  ['taxnest-caller.apk', 'caller'],
  ['taxnest-caller-plus.apk', 'caller_plus'],
]);

async function get(url, fetcher) {
  const response = await fetcher(url, {
    method: 'GET',
    redirect: 'error',
    cache: 'no-store',
    signal: AbortSignal.timeout(90_000),
  });
  if (response.status !== 200) throw new Error(`HTTP ${response.status}: ${url}`);
  return response;
}

function checkManifest(manifest, expectedBatch) {
  if (expectedBatch !== undefined && (typeof expectedBatch !== 'string' || !/^[a-f0-9]{64}$/.test(expectedBatch))) {
    throw new Error('Expected a lowercase 64-character approved batch ID');
  }
  const rows = manifest?.artifacts;
  if (!Array.isArray(rows) || rows.length !== apps.size) {
    throw new Error('Expected all seven Android artifacts');
  }
  const names = new Set();
  for (const row of rows) {
    if (!row || !apps.has(row.name) || names.has(row.name)
      || typeof row.version !== 'string' || !row.version.trim()
      || !Number.isSafeInteger(row.size) || row.size <= 0
      || typeof row.sha256 !== 'string' || !/^[a-f0-9]{64}$/i.test(row.sha256)) {
      throw new Error('Invalid or duplicate Android artifact in manifest');
    }
    if (expectedBatch !== undefined) {
      const app = apps.get(row.name);
      const packageName = app === 'caller' || app === 'caller_plus' ? 'callerid' : app;
      if (row.package !== 'pk.taxnest.' + packageName || !Number.isSafeInteger(row.version_code)
        || row.version_code < 1 || row.version_code > 2100000000 || !/^\d{1,2}\.\d+\.\d+$/.test(row.version)) {
        throw new Error('Invalid approved Android identity: ' + row.name);
      }
    }
    names.add(row.name);
  }
  return rows;
}

async function checkBytes(url, row, fetcher, batch) {
  const response = await get(url, fetcher);
  // A stale unpinned or differently pinned response can contain identical
  // bytes when the app was unchanged across two fleet activations.
  if (batch !== null && response.headers.get('X-Android-Batch') !== batch) {
    throw new Error(`APK response batch does not match updater URL: ${row.name}`);
  }
  const hash = createHash('sha256');
  let size = 0;
  for await (const chunk of response.body ?? []) {
    size += chunk.byteLength;
    if (size > row.size) throw new Error(`APK size mismatch: ${row.name}`);
    hash.update(chunk);
  }
  if (size !== row.size || hash.digest('hex') !== row.sha256.toLowerCase()) {
    throw new Error(`APK bytes do not match approved manifest: ${row.name}`);
  }
}

export async function verifyPublicAndroid(manifest, fetcher = globalThis.fetch, expectedBatch) {
  let fleetBatch;
  for (const row of checkManifest(manifest, expectedBatch)) {
    const app = apps.get(row.name);
    const stable = `${origin}/downloads/${row.name}`;
    const metadata = await (await get(`${origin}/api/app-version?app=${app}`, fetcher)).json();
    if (metadata.ok !== true || metadata.app !== app || metadata.latest !== row.version) {
      throw new Error(`Unexpected updater metadata: ${app}`);
    }
    // Before the first activation, both surfaces use the stable URL. Once
    // activated, both advertise an immutable URL pinned to one fleet batch.
    const url = metadata.apk_url;
    const suffix = typeof url === 'string' && url.startsWith(stable)
      ? url.slice(stable.length) : undefined;
    const batch = suffix === '' ? null
      : suffix?.length === 71 ? /^\?batch=([a-f0-9]{64})$/.exec(suffix)?.[1] : undefined;
    if (batch === undefined) {
      throw new Error(`Unexpected updater download URL: ${app}`);
    }
    // Identical APK bytes may be present in more than one published generation.
    if (expectedBatch !== undefined && batch !== expectedBatch) {
      throw new Error('Updater does not advertise the approved Android batch: ' + app);
    }
    if (fleetBatch !== undefined && fleetBatch !== batch) {
      throw new Error(`Unexpected mixed Android publication batches: ${app}`);
    }
    fleetBatch = batch;
    await checkBytes(url, row, fetcher, batch);
  }
}

export async function main([manifestPath, flag, batch, ...extra], fetcher = globalThis.fetch) {
  if (!manifestPath || extra.length || (flag !== undefined && (flag !== '--expected-batch' || !batch))) {
    throw new Error('Usage: node scripts/verify-public-android.mjs MANIFEST.json [--expected-batch BATCH_ID]');
  }
  await verifyPublicAndroid(JSON.parse(await readFile(manifestPath, 'utf8')), fetcher, batch);
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
  main(process.argv.slice(2)).then(() => {
    console.log('Verified all seven public Android APKs against the approved manifest.');
  }).catch(error => {
    console.error(error.message);
    process.exitCode = 1;
  });
}
