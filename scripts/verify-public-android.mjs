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

function checkManifest(manifest) {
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
    names.add(row.name);
  }
  return rows;
}

async function checkBytes(url, row, fetcher) {
  const response = await get(url, fetcher);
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

export async function verifyPublicAndroid(manifest, fetcher = globalThis.fetch) {
  for (const row of checkManifest(manifest)) {
    const app = apps.get(row.name);
    const stable = `${origin}/downloads/${row.name}`;
    const metadata = await (await get(`${origin}/api/app-version?app=${app}`, fetcher)).json();
    if (metadata.ok !== true || metadata.app !== app || metadata.latest !== row.version) {
      throw new Error(`Unexpected updater metadata: ${app}`);
    }
    // The updater and website currently resolve to the same stable URL.
    // Assert that exact contract; the one full GET then proves both.
    if (metadata.apk_url !== stable) {
      throw new Error(`Unexpected updater download URL: ${app}`);
    }
    await checkBytes(stable, row, fetcher);
  }
}

export async function main([manifestPath], fetcher = globalThis.fetch) {
  if (!manifestPath) throw new Error('Usage: node scripts/verify-public-android.mjs MANIFEST.json');
  await verifyPublicAndroid(JSON.parse(await readFile(manifestPath, 'utf8')), fetcher);
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
  main(process.argv.slice(2)).then(() => {
    console.log('Verified all seven public Android APKs against the approved manifest.');
  }).catch(error => {
    console.error(error.message);
    process.exitCode = 1;
  });
}
