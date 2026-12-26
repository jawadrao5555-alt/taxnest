'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

// Run the real board reader against either second-window IPC or the TLS child.
// Commit the authorized payment between projection reads and drop its reply.
module.exports = async function pollAcrossPayment(read, pay) {
    const blade = fs.readFileSync(require.resolve('../../resources/views/pos/universal.blade.php'), 'utf8');
    const start = blade.indexOf('        async _mergeLocalCoreHeldOrders(');
    assert.ok(start >= 0);
    const source = blade.slice(start, blade.indexOf('\n        },', start) + 11);
    const calls = [];
    let receipt;
    const local = {
        async query(key) {
            const answer = await read(key);
            calls.push(key);
            if (calls.length === 1) {
                assert.equal(answer.data['new-2'].status, 'open');
                receipt = await pay();
            }
            return answer;
        },
        offlineHeld: {rowFromProjection() { assert.fail('Paid hold remained actionable'); }},
    };
    const board = vm.runInNewContext('({' + source + '})', {window:{NestPosLocal:local,TXT:{}}});
    Object.assign(board, {heldOrders:[{id:'new-2',local:true}], _clampHeldCursor() {}});
    await board._mergeLocalCoreHeldOrders();
    assert.deepEqual(calls, ['orders','revisions','orders','revisions']);
    assert.equal(board.heldOrders.length, 0);
    return receipt;
};
