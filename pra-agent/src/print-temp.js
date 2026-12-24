'use strict';

const fs = require('fs');
const path = require('path');
const { randomUUID } = require('crypto');

// Only retry deletion of files this process created exclusively. Never glob
// TEMP, scan profiles or remove anything after a path has changed identity.
const stale = new Map();
function cleanup(file, identity) {
  stale.delete(file);
  try {
    const entry = fs.lstatSync(file, { bigint: true });
    if (entry.isFile() && entry.nlink === 1n && entry.ino === identity.ino &&
        entry.dev === identity.dev && entry.birthtimeNs === identity.birthtimeNs) {
      fs.unlinkSync(file);
    }
  } catch (e) {
    if (e.code !== 'ENOENT' && stale.size < 64) stale.set(file, identity);
  }
}

function write(dir, html) {
  const file = path.join(dir, 'taxnest-print-' + randomUUID() + '.html');
  const fd = fs.openSync(file, 'wx', 0o600);
  let identity;
  try {
    try {
      identity = fs.fstatSync(fd, { bigint: true });
      fs.writeFileSync(fd, html, 'utf8');
    } finally {
      fs.closeSync(fd);
    }
    return { file, release: () => cleanup(file, identity) };
  } catch (error) {
    if (identity) cleanup(file, identity);
    throw error;
  }
}

exports.stagePrint = (html, temp, privateRoot) => {
  for (const [file, identity] of [...stale]) cleanup(file, identity);
  try {
    return write(temp, html);
  } catch (error) {
    if (!['ENOSPC', 'EDQUOT'].includes(error.code)) throw error;
    // One alternate staging attempt before Electron sees anything. The
    // private directory may be on the same full volume. Fail closed there.
    try {
      const dir = path.join(privateRoot(), 'print-temp');
      fs.mkdirSync(dir, { recursive: true, mode: 0o700 });
      if (!fs.lstatSync(dir).isDirectory()) throw error;
      return write(dir, html);
    } catch {
      throw error;
    }
  }
};
