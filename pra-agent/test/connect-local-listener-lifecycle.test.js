'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');
const { makeConnectLocalListenerLifecycle } = require('../src/connect-local-listener-lifecycle');

test('replaces the listener when the paired Agent scope changes', async () => {
    const started = [];
    const lifecycle = makeConnectLocalListenerLifecycle(async scope => {
        const listener = { scope, closes: 0, close() { this.closes++; } };
        started.push(listener);
        return listener;
    });

    const first = await lifecycle.replace({ companyId: 17, apiKey: 'first' });
    const second = await lifecycle.replace({ companyId: 17, apiKey: 'rotated' });

    assert.equal(first.closes, 1);
    assert.equal(second.closes, 0);
    assert.equal(lifecycle.current(), second);
    await lifecycle.close();
    assert.equal(second.closes, 1);
    assert.equal(lifecycle.current(), null);
});

test('waits for the old TCP listener to release its port before starting the replacement', async () => {
    let finishClose;
    const closeGate = new Promise(resolve => { finishClose = resolve; });
    const started = [];
    const lifecycle = makeConnectLocalListenerLifecycle(async scope => {
        started.push(scope.companyId);
        return scope.companyId === 1
            ? { close(done) { closeGate.then(done); } }
            : { close() {} };
    });

    await lifecycle.replace({ companyId: 1 });
    const replacement = lifecycle.replace({ companyId: 2 });
    await new Promise(resolve => setImmediate(resolve));
    assert.deepEqual(started, [1]);

    finishClose();
    await replacement;
    assert.deepEqual(started, [1, 2]);
});

test('closes a stale asynchronous listener without replacing the newest scope', async () => {
    let finishFirst;
    let firstStarted;
    const staleStart = new Promise(resolve => { finishFirst = resolve; });
    const startedFirst = new Promise(resolve => { firstStarted = resolve; });
    const listeners = [];
    const lifecycle = makeConnectLocalListenerLifecycle(async scope => {
        if (scope.companyId === 1) {
            firstStarted();
            await staleStart;
        }
        const listener = { scope, closes: 0, close() { this.closes++; } };
        listeners.push(listener);
        return listener;
    });

    const first = lifecycle.replace({ companyId: 1 });
    await startedFirst;
    const secondPending = lifecycle.replace({ companyId: 2 });
    finishFirst();
    const second = await secondPending;

    assert.equal(await first, null);
    assert.equal(lifecycle.current(), second);
    assert.equal(listeners.find(listener => listener.scope.companyId === 1).closes, 1);
    assert.equal(second.closes, 0);
});

test('shutdown invalidates and closes an in-flight listener', async () => {
    let finish;
    let started;
    const gate = new Promise(resolve => { finish = resolve; });
    const startGate = new Promise(resolve => { started = resolve; });
    let listener;
    const lifecycle = makeConnectLocalListenerLifecycle(async () => {
        started();
        await gate;
        listener = { closes: 0, close() { this.closes++; } };
        return listener;
    });

    const pending = lifecycle.replace({ companyId: 17 });
    await startGate;
    lifecycle.close();
    finish();

    assert.equal(await pending, null);
    assert.equal(listener.closes, 1);
    assert.equal(lifecycle.current(), null);
});
