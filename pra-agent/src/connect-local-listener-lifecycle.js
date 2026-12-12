'use strict';

function makeConnectLocalListenerLifecycle(start) {
    if (typeof start !== 'function') throw new TypeError('Connect Local listener lifecycle requires a starter');

    let generation = 0;
    let active = null;
    let operations = Promise.resolve();
    const closeListener = listener => new Promise(resolve => {
        if (!listener || typeof listener.close !== 'function') return resolve();
        let settled = false;
        const done = () => {
            if (!settled) {
                settled = true;
                resolve();
            }
        };
        try {
            const result = listener.close.length > 0 ? listener.close(done) : listener.close();
            if (result && typeof result.then === 'function') result.then(done, done);
            else if (listener.close.length === 0) done();
        } catch {
            // Listener failure must not block Agent re-pairing.
            done();
        }
    });
    const enqueue = operation => {
        const result = operations.then(operation, operation);
        operations = result.then(() => undefined, () => undefined);
        return result;
    };

    return {
        replace(scope) {
            const requested = ++generation;
            return enqueue(async () => {
                if (requested !== generation) return null;
                const previous = active;
                active = null;
                await closeListener(previous);
                if (requested !== generation) return null;

                const listener = await start(scope);
                if (!listener) return null;
                if (requested !== generation) {
                    await closeListener(listener);
                    return null;
                }
                active = listener;
                return listener;
            });
        },
        close() {
            generation++;
            return enqueue(async () => {
                const previous = active;
                active = null;
                await closeListener(previous);
                return null;
            });
        },
        current() {
            return active;
        },
    };
}

module.exports = { makeConnectLocalListenerLifecycle };
