'use strict';

const upstream = require('glob-upstream');

function optionsFor(options) {
  return { windowsPathsNoEscape: process.platform === 'win32', magicalBraces: true, ...options };
}

// Electron ASAR promisifies glob.glob; legacy rimraf uses the callable
// export, its synchronous variant, and hasMagic before removing paths.
function glob(pattern, options, callback) {
  if (typeof options === 'function') {
    callback = options;
    options = undefined;
  }
  const result = upstream.glob(pattern, optionsFor(options)).then(matches => matches.sort());
  if (!callback) return result;
  result.then(matches => callback(null, matches), callback);
}

glob.glob = glob;
glob.sync = (pattern, options) => upstream.globSync(pattern, optionsFor(options)).sort();
glob.hasMagic = (pattern, options) => upstream.hasMagic(pattern, optionsFor(options));

module.exports = glob;
