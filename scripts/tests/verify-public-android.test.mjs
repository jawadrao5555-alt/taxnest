import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import test from 'node:test';
import { mkdtemp, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { main, verifyPublicAndroid } from '../verify-public-android.mjs';

const names = [
  ['taxnest-pos.apk', 'pos'],
  ['taxnest-fbr-pos.apk', 'fbrpos'],
  ['taxnest-di.apk', 'di'],
  ['taxnest-waiter.apk', 'waiter'],
  ['taxnest-rider.apk', 'rider'],
  ['taxnest-caller.apk', 'caller'],
  ['taxnest-caller-plus.apk', 'caller_plus'],
];
const digest = bytes => createHash('sha256').update(bytes).digest('hex');
const body = name => Buffer.from(`synthetic bytes for ${name}`);
const manifest = () => ({ artifacts: names.map(([name]) => ({
  name,
  version: '1.2.3',
  size: body(name).length,
  sha256: digest(body(name)),
})) });

function fixture({ wrongBody, wrongUrl, status, metadataVariant, suffix = () => '', responseBatch = (_, batch) => batch } = {}) {
  const seen = [];
  const fetcher = async (url, options) => {
    const parsed = new URL(url);
    assert.equal(parsed.origin, 'https://taxnest.pk');
    assert.equal(options.method, 'GET');
    assert.equal(options.redirect, 'error');
    seen.push(url);
    if (parsed.pathname === '/api/app-version') {
      const app = parsed.searchParams.get('app');
      const [name] = names.find(([, variant]) => variant === app);
      return Response.json({
        ok: true, app: app === metadataVariant ? 'caller' : app, latest: '1.2.3',
        apk_url: name === wrongUrl ? `https://example.test/downloads/${name}`
          : `https://taxnest.pk/downloads/${name}${suffix(name)}`,
      });
    }
    const name = parsed.pathname.split('/').pop();
    if (name === status) return new Response('Not found', { status: 404 });
    const bytes = body(name);
    if (name === wrongBody) bytes[0] ^= 1; // Same length and truthful-looking version.
    const headers = { 'X-APK-Version': '1.2.3' };
    const batch = responseBatch(name, parsed.searchParams.get('batch'));
    if (batch != null) headers['X-Android-Batch'] = batch;
    return new Response(bytes, { headers });
  };
  return { seen, fetcher };
}

test('hashes each of the seven stable downloads, including both Caller variants', async () => {
  const f = fixture();
  await verifyPublicAndroid(manifest(), f.fetcher);
  assert.equal(f.seen.length, 14);
  for (const [name, app] of names) {
    assert.ok(f.seen.includes(`https://taxnest.pk/api/app-version?app=${app}`));
    assert.ok(f.seen.includes(`https://taxnest.pk/downloads/${name}`));
  }
});

test('rejects a wrong body with the approved version header and byte count', async () => {
  const f = fixture({ wrongBody: 'taxnest-caller-plus.apk' });
  await assert.rejects(verifyPublicAndroid(manifest(), f.fetcher), /bytes do not match.*caller-plus/);
});

test('rejects an updater URL on another origin before requesting it', async () => {
  const f = fixture({ wrongUrl: 'taxnest-pos.apk' });
  await assert.rejects(verifyPublicAndroid(manifest(), f.fetcher), /Unexpected updater download URL/);
  assert.equal(f.seen.length, 1);
});

test('fails on missing downloads and mislabeled Caller variants', async () => {
  await assert.rejects(verifyPublicAndroid(manifest(), fixture({ status: 'taxnest-waiter.apk' }).fetcher), /HTTP 404/);
  await assert.rejects(verifyPublicAndroid(manifest(), fixture({ metadataVariant: 'caller_plus' }).fetcher),
    /Unexpected updater metadata: caller_plus/);
});

test('rejects incomplete or duplicate manifest rows before any request', async () => {
  const f = fixture();
  const incomplete = manifest();
  incomplete.artifacts.pop();
  await assert.rejects(verifyPublicAndroid(incomplete, f.fetcher), /all seven/);
  const duplicate = manifest();
  duplicate.artifacts[1] = duplicate.artifacts[0];
  await assert.rejects(verifyPublicAndroid(duplicate, f.fetcher), /duplicate/);
  assert.deepEqual(f.seen, []);
});


test('hashes all seven pinned updater URLs from the same activated batch', async () => {
  const batch = 'a'.repeat(64);
  const f = fixture({ suffix: () => `?batch=${batch}` });
  await verifyPublicAndroid(manifest(), f.fetcher);
  assert.equal(f.seen.length, 14);
  for (const [name] of names) {
    assert.ok(f.seen.includes(`https://taxnest.pk/downloads/${name}?batch=${batch}`));
  }
});

test('rejects mixed activated batches or legacy URLs before fetching divergent bytes', async () => {
  for (const divergent of ['', `?batch=${'b'.repeat(64)}`]) {
    const f = fixture({ suffix: name => name === 'taxnest-fbr-pos.apk'
      ? divergent : `?batch=${'a'.repeat(64)}` });
    await assert.rejects(verifyPublicAndroid(manifest(), f.fetcher),
      /mixed Android publication batches: fbrpos/);
    assert.equal(f.seen.length, 3);
  }
});

test('rejects malformed or extra components on a pinned updater URL before GET', async () => {
  for (const suffix of ['?batch=short', `?batch=${'a'.repeat(64)}&x=1`,
    `?batch=${'a'.repeat(64)}#unsafe`, `?batch=${'a'.repeat(64)}\n`, `/child?batch=${'a'.repeat(64)}`]) {
    const f = fixture({ suffix: () => suffix });
    await assert.rejects(verifyPublicAndroid(manifest(), f.fetcher), /Unexpected updater download URL: pos/);
    assert.equal(f.seen.length, 1);
  }
});

test('requires the server to honor a pinned generation even when stale APK bytes match', async () => {
  for (const stale of [null, 'b'.repeat(64)]) {
    const f = fixture({
      suffix: () => `?batch=${'a'.repeat(64)}`,
      responseBatch: (name, requested) => name === 'taxnest-fbr-pos.apk' ? stale : requested,
    });
    await assert.rejects(verifyPublicAndroid(manifest(), f.fetcher),
      /APK response batch does not match updater URL: taxnest-fbr-pos.apk/);
    assert.equal(f.seen.length, 4);
  }
});

test('publication uses the dispatch revision verifier and the activation response before card proof', async () => {
  const workflow = await readFile(new URL('../../.github/workflows/publish-android-website.yml', import.meta.url), 'utf8');
  const step = workflow.split('id: activate')[1].split('  public-cards:')[0];
  const verifier = step.indexOf('git show "$GITHUB_SHA:scripts/verify-public-android.mjs" > "$RUNNER_TEMP/verify-public-android.mjs"');
  const stage = step.indexOf('"$api/stage/$app"');
  const activation = step.indexOf('batch="$(curl');
  const check = step.indexOf('node "$RUNNER_TEMP/verify-public-android.mjs" "$directory/beta-manifest.json" --expected-batch "$batch"');
  const cards = step.indexOf('>> "$GITHUB_OUTPUT"');
  assert.ok(verifier >= 0 && verifier < stage, 'load the protected verifier before staging');
  assert.ok(stage < activation && activation < check && check < cards, 'verify the returned batch before card proof');
});

test('CLI binds all seven updater and download responses to the approved publication', async t => {
  const dir = await mkdtemp(join(tmpdir(), 'android-fleet-'));
  t.after(() => rm(dir, { recursive: true, force: true }));
  const path = join(dir, 'beta-manifest.json');
  const approved = manifest();
  for (const [i, row] of approved.artifacts.entries()) {
    row.package = 'pk.taxnest.' + (i >= 5 ? 'callerid' : names[i][1]);
    row.version_code = i >= 5 ? 12 : i + 1;
  }
  await writeFile(path, JSON.stringify(approved));
  const batch = 'c'.repeat(64);
  const args = [path, '--expected-batch', batch];
  const current = fixture({ suffix: () => '?batch=' + batch });
  await main(args, current.fetcher);
  assert.equal(current.seen.length, 14);
  for (const responseBatch of [null, 'd'.repeat(64)]) {
    const stale = fixture({
      suffix: () => '?batch=' + batch,
      responseBatch: (name, requested) => name === 'taxnest-caller-plus.apk' ? responseBatch : requested,
    });
    await assert.rejects(main(args, stale.fetcher), /APK response batch does not match updater URL: taxnest-caller-plus.apk/);
    assert.equal(stale.seen.length, 14);
  }
  for (const suffix of ['', '?batch=' + 'd'.repeat(64)]) {
    const old = fixture({ suffix: () => suffix });
    await assert.rejects(main(args, old.fetcher), /approved Android batch/);
    assert.equal(old.seen.length, 1);
  }
  const offline = fixture();
  await assert.rejects(main(args.slice(0, 2), offline.fetcher), /Usage/);
  await assert.rejects(main([path, '--expected-batch', 'invalid'], offline.fetcher), /approved batch ID/);
  for (const change of [{ package: 'pk.taxnest.pos' }, { version_code: 0 }, { version_code: '12' }]) {
    const invalid = structuredClone(approved);
    Object.assign(invalid.artifacts.at(-1), change);
    await writeFile(path, JSON.stringify(invalid));
    await assert.rejects(main(args, offline.fetcher), /Invalid approved Android identity: taxnest-caller-plus/);
  }
  assert.deepEqual(offline.seen, []);
});
