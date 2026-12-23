import test from 'node:test';import assert from 'node:assert/strict';import fs from 'node:fs';import vm from 'node:vm';
const sandbox={module:{exports:{}}};vm.runInNewContext(fs.readFileSync(new URL('../../public/js/rider-settlement-selection.js',import.meta.url),'utf8'),sandbox);const api=sandbox.module.exports;
const fixture=()=>{const items=[{checked:false},{checked:false},{checked:false},{checked:true,disabled:true}];return{items,form:{querySelectorAll:()=>items}}};
test('select all then omit a bill submits only intended enabled selections',()=>{const {items,form}=fixture();api.selectAll(form,true);assert.deepEqual({...api.selection(form)},{count:3,selected:3});items[1].checked=false;assert.deepEqual({...api.selection(form)},{count:3,selected:2});assert.equal(items[3].checked,true);api.selectAll(form,false);assert.deepEqual({...api.selection(form)},{count:3,selected:0});});
test('confirmation states count/cash; cancellation prevents submit without changing selection',()=>{const {form}=fixture();api.selectAll(form,true);let message;assert.equal(api.confirmSelection(form,900,1500,false,text=>{message=text;return false;},'Receive :amount for :count bills'),false);assert.equal(message,'Receive 900 for 3 bills');assert.equal(api.selection(form).selected,3);assert.equal(api.confirmSelection(form,1500,1500,false,()=>true,'Confirm :count :amount'),true);});
test('empty, invalid, over-received and prepaid-pending states cannot confirm',()=>{const {form}=fixture();let calls=0;const confirm=()=>{calls++;return true;};api.confirmSelection(form,100,100,false,confirm,'test');api.selectAll(form,true);for(const [amount,total,pending]of [[0,100,false],[101,100,false],['invalid',100,false],[100,100,true]])assert.equal(api.confirmSelection(form,amount,total,pending,confirm,'test'),false);assert.equal(calls,0);});

test('native form data packs more than a thousand bill IDs without individual PHP form inputs', () => {
  const items = Array.from({ length: 1001 }, (_, i) => ({ checked: true, value: String(i + 1) }));
  items.push({ checked: true, disabled: true, value: 'not-eligible' });
  const form = { querySelectorAll: () => items };
  const data = new Map([['bill_ids[]', '1']]);
  api.packSelection(form, data, 125625.5);
  assert.equal(data.has('bill_ids[]'), false);
  assert.equal(data.get('expected_outstanding'), '125625.50');
  assert.deepEqual(JSON.parse(data.get('bill_selection')), items.slice(0, 1001).map(item => item.value));
});

const cashierSource = fs.readFileSync(new URL('../../resources/views/pos/universal.blade.php', import.meta.url), 'utf8');
function deliveryCounter(send) {
  const stats = { requests: [], messages: [], copies: 0, local: 0, refresh: 0 };
  const ctx = {
    navigator: { onLine: true }, setTimeout, clearTimeout, AbortController, TXT: {},
    NestPosLocal: { printQueue: { enqueue() { stats.local++; return {success:true}; } } },
    fetch: async (url, options) => {
      stats.requests.push(JSON.parse(options.body));
      return send(url);
    },
  };
  ctx.window = ctx;
  vm.createContext(ctx);
  vm.runInContext(fs.readFileSync(new URL('../../public/js/pos-print-attempt.js', import.meta.url), 'utf8'), ctx);
  const cashier = {
    silentBillPrint: true, deliveryPrintReceipt: true, printWorkInFlight: 0,
    showToast: message => stats.messages.push(message), _newPrintAttemptUuid: () => 'attempt-one',
    _printViaIframe: () => stats.copies++, loadLocalBills: async () => stats.refresh++,
  };
  for (const name of ['assignRider', 'printAssignedDeliveryReceipt', 'trySilentPrint', '_trySilentPrintInner', 'fetchWithTimeout']) {
    const start = cashierSource.search(new RegExp('^        (?:async )?' + name + '\\(','m'));
    assert.ok(start >= 0, name);
    const method = cashierSource.slice(start, cashierSource.indexOf('\n        },', start) + 11)
      .replace(/@json\(__\('[^']+'\)\)/g, '"localized"').replace(/\{\{[^}]+\}\}/g, 'fixture');
    cashier[name] = vm.runInContext('({' + method + '})', ctx)[name];
  }
  return { cashier, stats, ctx };
}

test('lost rider assignment response refreshes original without replay or paper', async () => {
  const {cashier, stats} = deliveryCounter(() => { throw Error('ACK lost'); });
  const bill = {id: 14, is_final:true, assignment_revision:'original'};
  await Promise.all([cashier.assignRider(bill, '5'), cashier.assignRider(bill, '5')]);
  assert.equal(stats.requests.length, 1);
  assert.equal(stats.requests[0].assignment_revision, 'original');
  assert.equal(stats.refresh, 1);
  assert.equal(cashier.riderAssignBusyId, null);
  assert.match(stats.messages[0], /unknown/);
  assert.equal(stats.copies + stats.local, 0);
});

test('unknown assigned receipt never switches queues or repeats after reconnect', async () => {
  for (const status of [0, 503, 200, 401]) {
    const {cashier, stats} = deliveryCounter(() => {
      if (!status) throw Error('reply lost after commit');
      return {ok: status === 200, status, json: async () => { throw Error('not JSON'); }};
    });
    await cashier.printAssignedDeliveryReceipt({id:14});
    assert.equal(stats.requests.length, 1);
    assert.equal(stats.requests[0].print_attempt_uuid, 'attempt-one');
    assert.equal(stats.local + stats.copies, 0);
    assert.equal(cashier.printWorkInFlight, 0);
    assert.match(stats.messages[0], /unknown/);
  }
});

test('assigned receipt distinguishes known refusal, success and no connection', async () => {
  for (const status of [422, 200, 0]) {
    const {cashier, stats, ctx} = deliveryCounter(() => ({
      ok: status === 200, status, json: async () => ({success: status === 200}),
    }));
    ctx.navigator.onLine = status !== 0;
    await cashier.printAssignedDeliveryReceipt({id:14});
    assert.equal(stats.requests.length, status ? 1 : 0);
    assert.equal(stats.copies, status === 422 ? 1 : 0);
    assert.equal(stats.local, 0);
    if (!status) assert.match(stats.messages[0], /not sent/);
  }
});
