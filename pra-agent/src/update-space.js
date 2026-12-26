'use strict';

// Electron's normal fs treats app.asar as a directory. Robocopy copies the
// physical archive, so inspect the underlying filesystem instead.
const fs = process.versions.electron ? require('original-fs') : require('node:fs');
const path = require('node:path');
const { promisify } = require('node:util');
const execFile = promisify(require('node:child_process').execFile);
const reserve = 128n * 1024n ** 2n; // existing staging reserve, once per volume

async function archiveSizes(file) {
  // Read the same .NET ZIP metadata used by Expand-Archive. Never estimate
  // space from the compressed transfer size or execute packaged code.
  const script = [
    "$ErrorActionPreference='Stop'",
    'Add-Type -AssemblyName System.IO.Compression.FileSystem',
    "$zip=[IO.Compression.ZipFile]::OpenRead('" + file.replace(/'/g, "''") + "')",
    'try { foreach($item in $zip.Entries){ $item.Length } } finally { $zip.Dispose() }',
  ].join(';');
  const { stdout } = await execFile('powershell.exe',
    ['-NoProfile','-NonInteractive','-Command',script], {windowsHide:true,timeout:30000});
  return stdout.trim().split(/\r?\n/).map(line => {
    if (!/^\d+$/.test(line)) throw new Error('Unknown ZIP entry size');
    return BigInt(line);
  });
}

async function directorySizes(root) {
  const sizes = [];
  const pending = [root];
  while (pending.length) {
    const file = pending.pop();
    const stat = await fs.promises.lstat(file, {bigint:true});
    if (stat.isDirectory()) {
      for (const name of await fs.promises.readdir(file)) pending.push(path.join(file, name));
    } else if (stat.isFile()) sizes.push(stat.size);
    else throw new Error('Unmeasured update path'); // links, junctions and special files
  }
  return sizes;
}

function volume(stage, folder) {
  // First use may predate the per-install recovery directory. Measure
  // its closest existing parent, then check the created directory again.
  let stat;
  for (;;) {
    try { stat = fs.lstatSync(folder, {bigint:true}); break; }
    catch (error) {
      const parent = path.dirname(folder);
      if (stage !== 'recovery' || error.code !== 'ENOENT' || parent === folder) throw error;
      folder = parent;
    }
  }
  if (!stat.isDirectory()) throw new Error('Invalid update destination');
  const {bavail,bsize} = fs.statfsSync(folder, {bigint:true});
  return {id:stat.dev, block:bsize, free:bavail*bsize};
}

function allocation(sizes, block) {
  let bytes = 0n;
  for (const size of sizes) {
    if (typeof size !== 'bigint' || size < 0n) throw new Error('Unknown update size');
    bytes += ((size + block - 1n) / block) * block;
  }
  if (!bytes) throw new Error('Empty update source');
  return bytes;
}

// Before extraction reserve the expanded package in TEMP and a full copy in
// the installation, plus the existing tree under recovery. After extraction
// TEMP is already charged to free space. Never credit overwrites or pruning.
async function plan({zip, temp, recovery, install, extracted}, io = {archiveSizes,directorySizes,volume}) {
  let incoming, backup;
  try {
    incoming = extracted ? await io.directorySizes(extracted) : await io.archiveSizes(zip);
  } catch { return () => extracted ? 'space_install_unknown' : 'space_temp_unknown'; }
  try { backup = await io.directorySizes(install); }
  catch { return () => 'space_recovery_unknown'; }

  return function check(recoveryFolder = recovery) {
    const budgets = new Map();
    const copies = [['recovery',recoveryFolder,backup], ['install',install,incoming]];
    if (!extracted) copies.unshift(['temp',temp,incoming]);
    for (const [stage,folder,sizes] of copies) {
      try {
        const {id,block,free} = io.volume(stage,folder);
        if (typeof id !== 'bigint' || id <= 0n || typeof block !== 'bigint' || block <= 0n ||
            typeof free !== 'bigint' || free < 0n) throw new Error('Unknown volume');
        const previous = budgets.get(id);
        const required = (previous?.required ?? reserve) + allocation(sizes,block);
        const available = previous && previous.available < free ? previous.available : free;
        if (available < required) return 'space_' + stage;
        budgets.set(id, {required,available});
      } catch { return 'space_' + stage + '_unknown'; }
    }
    return null;
  };
}

module.exports = {plan, directorySizes, archiveSizes, volume};
