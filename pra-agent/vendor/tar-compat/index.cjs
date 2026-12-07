'use strict';

const { PassThrough, Writable } = require('node:stream');
const upstream = require('tar-upstream');

// node-gyp still uses the tar 7 writable destination when it downloads headers.
function extract(options = {}, paths) {
  if (options.file || options.input) return upstream.extract(options, paths);

  const input = new PassThrough();
  const completion = upstream.extract({ ...options, input }, paths);
  const destination = new Writable({
    write(chunk, encoding, done) {
      input.write(chunk, encoding, done);
    },
    final(done) {
      input.end();
      completion.then(() => done(), done);
    },
    destroy(error, done) {
      input.destroy();
      done(error);
    },
  });
  completion.catch(error => destination.destroy(error));
  return destination;
}

module.exports = { ...upstream, extract, x: extract };
