'use strict';

const fs = require('node:fs');
const path = require('node:path');

// Windows ACLs can reject a write even when the directory is readable. Probe
// with the same user token as the detached updater, before closing the POS.
function canWriteUpdateDestination(directory, files = fs) {
  for (const folder of [directory, path.join(directory, 'resources')]) {
    let probe;
    try {
      probe = files.mkdtempSync(path.join(folder, '.taxnest-update-probe-'));
      files.rmdirSync(probe);
    } catch (error) {
      if (['EACCES', 'EPERM', 'EROFS'].includes(error.code)) return false;
      throw error;
    }
  }
  return true;
}

module.exports = { canWriteUpdateDestination };
