import assert from 'node:assert/strict';
import { createReadStream } from 'node:fs';
import { mkdir, mkdtemp, readFile, rm, writeFile } from 'node:fs/promises';
import { createRequire } from 'node:module';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { pipeline } from 'node:stream/promises';
import { test } from 'node:test';

const requireFromAgent = createRequire(new URL('../../pra-agent/package.json', import.meta.url));
const tar = requireFromAgent('tar');

test('Agent build tar facade extracts a normal archive from a file and as a writable stream', async (t) => {
  const root = await mkdtemp(path.join(tmpdir(), 'taxnest-build-tar-'));
  t.after(() => rm(root, { recursive: true, force: true }));
  const source = path.join(root, 'source');
  const fileOutput = path.join(root, 'file-output');
  const streamOutput = path.join(root, 'stream-output');
  await Promise.all([source, fileOutput, streamOutput].map((dir) => mkdir(dir)));

  const example = 'synthetic build headers\n';
  const entry = 'headers.txt';
  const archive = path.join(root, 'headers.tar.gz');
  await writeFile(path.join(source, entry), example);
  await tar.create({ cwd: source, file: archive, gzip: true }, [entry]);

  await tar.extract({ cwd: fileOutput, file: archive }, [entry]);
  await pipeline(createReadStream(archive), tar.x({ cwd: streamOutput }, [entry]));
  assert.equal(await readFile(path.join(fileOutput, entry), 'utf8'), example);
  assert.equal(await readFile(path.join(streamOutput, entry), 'utf8'), example);
});
