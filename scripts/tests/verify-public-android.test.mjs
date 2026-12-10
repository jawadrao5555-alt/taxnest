import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import test from 'node:test';
import { verifyPublicAndroid } from '../verify-public-android.mjs';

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

function fixture({ wrongBody, wrongUrl, status, metadataVariant } = {}) {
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
          : `https://taxnest.pk/downloads/${name}`,
      });
    }
    const name = parsed.pathname.split('/').pop();
    if (name === status) return new Response('Not found', { status: 404 });
    const bytes = body(name);
    if (name === wrongBody) bytes[0] ^= 1; // Same length and truthful-looking version.
    return new Response(bytes, { headers: { 'X-APK-Version': '1.2.3' } });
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
