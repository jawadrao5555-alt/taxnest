'use strict';

const assert = require('node:assert/strict');
const { EventEmitter } = require('node:events');
const fs = require('node:fs');
const Module = require('node:module');
const test = require('node:test');
const { processCloudPrintJob } = require('../src/printer-job');

const windows = [];
const pendingPrints = [];
let reportedQueues;
const installedQueues = ['Kitchen 58mm', 'Kitchen 80mm', 'Counter 80mm', 'Counter 58mm',
  'p1', '92', 'p3', 'restart-printer', 'Fit kitchen', 'Fit counter', 'Oversize', 'Unsupported driver', 'Delayed'];

class FakeWebContents extends EventEmitter {
  constructor(owner) {
    super();
    this.owner = owner;
    this.debugger = { attach() {}, async sendCommand() {} };
  }

  async getPrintersAsync() {
    return (reportedQueues || installedQueues).map(name => ({ name }));
  }

  async executeJavaScript(script) {
    if (script.includes('taxnest-print-paper')) {
      return this.owner.html.match(/name="taxnest-print-paper" content="([^"]+)"/)?.[1] ?? null;
    }
    if (this.owner.fontsPending && !script.includes('measureReceipt')) return this.owner.fontsPending;
    if (script.includes('measureReceipt')) return this.owner.heightPx ?? 96;
    return 'fonts-ok';
  }
  async insertCSS() {}

  print(options, callback) {
    pendingPrints.push({ owner: this.owner, deviceName: options.deviceName, options, callback });
  }
}

class FakeBrowserWindow extends EventEmitter {
  constructor() {
    super();
    this.destroyed = false;
    this.webContents = new FakeWebContents(this);
    windows.push(this);
  }

  isDestroyed() {
    return this.destroyed;
  }

  loadFile(file) {
    this.html = fs.readFileSync(file, 'utf8');
    setImmediate(() => this.webContents.emit('did-finish-load'));
    return Promise.resolve();
  }

  destroy() {
    if (this.destroyed) return;
    this.destroyed = true;
    this.emit('closed');
  }
}

const originalLoad = Module._load;
Module._load = function mockedLoad(request, parent, isMain) {
  if (request === 'electron') return { BrowserWindow: FakeBrowserWindow, app: { getPath: () => privateRoot } };
  return originalLoad.call(this, request, parent, isMain);
};
const printer = require('../src/printer');
Module._load = originalLoad;

async function waitForPending(count) {
  const deadline = Date.now() + 1500;
  while (pendingPrints.length < count && Date.now() < deadline) {
    await new Promise((resolve) => setTimeout(resolve, 10));
  }
  assert.equal(pendingPrints.length, count);
}

test.afterEach(() => {
  reportedQueues = undefined;
  printer.setPaperProfiles({});
  while (pendingPrints.length) pendingPrints.shift().callback(true);
});

test('a missing assigned kitchen queue never falls back to the available counter queue', async () => {
  reportedQueues = ['Counter 80mm'];
  const reports = [];
  const result = await processCloudPrintJob({ id: 2, type: 'kot', target_printer: 'Kitchen 58mm' }, {
    fetchContent: async () => ({ status: 200, data: '<html>KOT</html>' }),
    printHtml: printer.printHtml,
    report: async (_, evidence) => reports.push(evidence),
  });
  assert.equal(result.success, false);
  assert.equal(result.outcome, 'pre_spool_failed');
  assert.match(result.error, /Assigned printer unavailable/);
  assert.equal(reports.length, 1);
  assert.equal(pendingPrints.length, 0);
});

// This exercises the real cloud-job -> printHtml -> Electron boundary. The
// Electron window is mocked; it does not claim a physical printer passed.
test('cloud tickets and bills request the selected printer paper defaults', async () => {
  const cases = [
    ['kot', 'Kitchen 58mm'],
    ['kot', 'Kitchen 80mm'],
    ['kot_void', 'Kitchen 58mm'],
    ['bill', 'Counter 80mm'],
    ['bill', 'Counter 80mm'], // Reprint of the same marked receipt on the same queue.
    ['proof', 'Counter 58mm'],
    ['test', 'Kitchen 80mm'],
  ];
  const bill = '<meta name="taxnest-print-paper" content="80mm"><body>SALE RECEIPT B001<br>Item 1<br>TOTAL 500</body>';
  for (const [index, [type, deviceName]] of cases.entries()) {
    const reports = [];
    const job = { id: index + 1, type, target_printer: deviceName };
    const result = processCloudPrintJob(job, {
      fetchContent: async () => ({ status: 200, data: type === 'bill' ? bill : '<html><body>Item 1</body></html>' }),
      printHtml: printer.printHtml,
      report: async (_, evidence) => reports.push(evidence),
    });
    await waitForPending(1);
    const pending = pendingPrints.shift();
    try {
      assert.equal(pending.options.usePrinterDefaultPageSize, true, `${type}: use the selected queue's paper, not Electron's A4 fallback`);
      assert.equal(pending.options.deviceName, deviceName);
      assert.equal(pending.options.silent, true);
      assert.equal(pending.options.printBackground, true);
      assert.deepEqual(pending.options.margins, { marginType: 'none' });
      assert.equal(Object.hasOwn(pending.options, 'pageSize'), false, 'do not force 58/80mm or override the saved driver paper');
    } finally {
      pending.callback(true);
      await result;
    }
    assert.equal(reports.length, 1);
    assert.equal(reports[0].outcome, 'spool_accepted');
    assert.equal(pendingPrints.length, 0, 'one cloud job must not produce a second print');
  }
});

test('different printers use different windows and can spool concurrently', async () => {
  const first = printer.printHtml('<html>one</html>', 'p1', 'kot');
  const second = printer.printHtml('<html>two</html>', '92', 'kot');

  await waitForPending(2);
  assert.deepEqual(new Set(pendingPrints.map((p) => p.deviceName)), new Set(['p1', '92']));
  assert.notEqual(pendingPrints[0].owner, pendingPrints[1].owner);

  pendingPrints.shift().callback(true);
  pendingPrints.shift().callback(true);
  assert.deepEqual(await Promise.all([first, second]), [
    { success: true, error: null },
    { success: true, error: null },
  ]);
});

test('only opted-in queues request custom paper for supported document types', async () => {
  printer.setPaperProfiles({
    'Fit kitchen': 58,
    'Fit counter': 'driver',
    'Counter 58mm': 'receipt',
  });
  for (const [paper, queue, width] of [
    ['58mm', 'Counter 80mm', null],
    ['80mm', 'Counter 80mm', null],
    ['58mm', 'Counter 58mm', 58],
    ['80mm', 'Counter 58mm', 80],
    ['a4', 'Counter 58mm', null],
    [null, 'Counter 58mm', null],
    ['80mm', 'Fit kitchen', 58],
    ['a4', 'Fit kitchen', null],
    ['80mm', 'Fit counter', null],
    ['80mm', undefined, null],
  ]) {
    const marker = paper ? `<meta name="taxnest-print-paper" content="${paper}">` : '';
    const result = printer.printHtml(`${marker}<p>Receipt</p>`, queue);
    await waitForPending(1);
    const pending = pendingPrints.shift();
    try {
      assert.equal(pending.deviceName, queue);
      assert.deepEqual(pending.options.pageSize, width ? { width: width * 1000, height: 29000 } : undefined);
      assert.equal(pending.options.usePrinterDefaultPageSize, width ? undefined : true);
    } finally {
      pending.callback(true);
      await result;
    }
    assert.equal(pending.owner.destroyed, !!width);
    assert.equal(pendingPrints.length, 0);
  }
});

test('same printer waits for its prior spool callback', async () => {
  const first = printer.printHtml('<html>one</html>', 'p3', 'kot');
  const second = printer.printHtml('<html>two</html>', 'p3', 'kot');

  await waitForPending(1);
  assert.equal(pendingPrints[0].deviceName, 'p3');
  pendingPrints.shift().callback(true);

  await waitForPending(1);
  assert.equal(pendingPrints[0].deviceName, 'p3');
  pendingPrints.shift().callback(true);
  await Promise.all([first, second]);
});

test('default printer lane never shares the discovery window', async () => {
  const before = windows.length;
  await printer.getLocalPrinters();
  const discoveryWindow = windows[before];

  // The Desktop IPC bridge also calls printHtml without a job type.
  const printing = printer.printHtml('<html>default</html>', undefined);
  await waitForPending(1);
  assert.notEqual(pendingPrints[0].owner, discoveryWindow);
  assert.equal(pendingPrints[0].deviceName, undefined);
  assert.equal(pendingPrints[0].options.usePrinterDefaultPageSize, true);
  pendingPrints.shift().callback(true);
  await printing;
});

test('stop and restart does not clear an in-flight printer lane', async () => {
  const first = printer.printHtml('<html>old</html>', 'restart-printer', 'kot');
  await waitForPending(1);
  const firstWindow = pendingPrints[0].owner;

  printer.stopPrinting();
  const second = printer.printHtml('<html>new</html>', 'restart-printer', 'kot');
  await new Promise((resolve) => setTimeout(resolve, 150));
  assert.equal(pendingPrints.length, 1);

  pendingPrints.shift().callback(true);
  await waitForPending(1);
  assert.equal(pendingPrints[0].owner, firstWindow);
  pendingPrints.shift().callback(true);
  await Promise.all([first, second]);
});


test('opt-in roll measures content, isolates queues, and default mode recovers its original window state', async () => {
  printer.setPaperProfiles({'Fit kitchen':58, 'Fit counter':80});
  for (const [queue,width,type] of [['Fit kitchen',58,'kot'],['Fit kitchen',58,'kot_void'],['Fit counter',80,'bill'],['Fit counter',80,'proof'],['Fit kitchen',58,'test']]) {
    const result = printer.printHtml('<html><body>One item</body></html>',queue,type);
    await waitForPending(1);
    const pending = pendingPrints.shift();
    assert.deepEqual(pending.options.pageSize,{width:width*1000,height:29000});
    assert.equal(pending.options.usePrinterDefaultPageSize,undefined);
    pending.callback(true);
    assert.equal((await result).success,true);
    assert.equal(pending.owner.isDestroyed(),true,'print-media emulation must not leak');
  }
  printer.setPaperProfiles({});
  const result = printer.printHtml('<html>Normal</html>','Fit kitchen','kot');
  await waitForPending(1);
  const pending = pendingPrints.shift();
  assert.equal(pending.options.usePrinterDefaultPageSize,true);
  assert.equal(pending.options.pageSize,undefined);
  pending.callback(true);
  await result;
});

test('measurement failure sends no print and never falls back to a duplicate copy', async () => {
  printer.setPaperProfiles({'Oversize':58});
  const result = printer.printHtml('<html>Too long</html>','Oversize','kot');
  await new Promise(resolve => setImmediate(resolve));
  windows[windows.length-1].heightPx = 100000;
  assert.match((await result).error,/2000mm/);
  assert.equal(pendingPrints.length,0);
  assert.equal(windows[windows.length-1].isDestroyed(),true);
});

test('driver refusal reports one failure with no automatic fallback', async () => {
  printer.setPaperProfiles({'Unsupported driver':80});
  const result = printer.printHtml('<html>One item</html>','Unsupported driver','kot');
  await waitForPending(1);
  pendingPrints.shift().callback(false,'Unsupported paper size');
  assert.deepEqual(await result,{success:false,error:'Unsupported paper size'});
  assert.equal(pendingPrints.length,0);
});


test('timeout before fonts settle cannot submit a late print or contaminate the next job', async (t) => {
  t.mock.timers.enable({apis:['setTimeout']});
  let release;
  const result=printer.printHtml('<html>Delayed fonts</html>','Delayed','kot');
  await Promise.resolve();
  const win=windows[windows.length-1];
  win.fontsPending=new Promise(resolve=>{release=resolve;});
  await new Promise(resolve=>setImmediate(resolve));
  t.mock.timers.tick(30000);
  assert.match((await result).error,/timeout/);
  release('fonts-ok');
  await Promise.resolve();await Promise.resolve();
  t.mock.timers.tick(1000);
  assert.equal(pendingPrints.length,0);
  assert.equal(win.isDestroyed(),true);
});

test('Connect uses exact queue and checks scope at driver handoff after waiting behind a previous bill', async () => {
  reportedQueues = ['Counter 80mm'];
  const holding = printer.printHtml('<html>earlier bill</html>', 'Counter 80mm', 'bill');
  await waitForPending(1);
  let active = true, checks = 0;
  const next = printer.printHtml('<html>Connect receipt</html>', 'Counter 80mm', 'bill', async target => {
    checks++; assert.equal(target, 'Counter 80mm'); return active;
  });
  active = false;
  assert.equal(checks, 0);
  pendingPrints.shift().callback(true);
  assert.equal((await holding).success, true);
  assert.equal((await next).preSpool, true);
  assert.equal(checks, 1);
  const renamed = await printer.printHtml('<html>Connect receipt</html>', 'counter 80mm', 'bill', () => assert.fail('renamed queue'));
  assert.equal(renamed.preSpool, true);
  assert.equal(pendingPrints.length, 0);
  const authorized = printer.printHtml('<html>Connect receipt</html>', 'Counter 80mm', 'bill', async target => target === 'Counter 80mm');
  await waitForPending(1);
  const job = pendingPrints.shift(); assert.equal(job.deviceName, 'Counter 80mm');
  job.callback(true); assert.equal((await authorized).success, true);
});

let privateRoot;
test('storage failure is per ticket and never retries a dispatched print', async t => {
  const path = require('node:path');
  const os = require('node:os');
  privateRoot = fs.mkdtempSync(path.join(os.tmpdir(), 'print-test-'));
  const alternate = path.join(privateRoot, 'print-temp');
  fs.mkdirSync(alternate);
  const witness = path.join(alternate, 'taxnest-print-foreign.html');
  fs.writeFileSync(witness, 'unrelated');
  const write = fs.writeFileSync;
  const attempts = [];
  t.mock.method(fs, 'writeFileSync', (fd, data, ...args) => {
    if (typeof fd === 'number' && data === 'full') {
      attempts.push(fd);
      write(fd, 'partial');
      throw Object.assign(new Error('disk full'), { code: 'ENOSPC' });
    }
    return write(fd, data, ...args);
  });
  const run = (id, target_printer, data) => processCloudPrintJob({ id, type: 'kot', target_printer }, {
    fetchContent: async () => ({ status: 200, data }), printHtml: printer.printHtml, report: async () => {},
  });
  const failed = run(401, 'p1', 'full');
  const companion = run(402, '92', 'ok');
  assert.equal((await failed).outcome, 'pre_spool_failed');
  assert.equal(attempts.length, 2);
  await waitForPending(1);
  const only = pendingPrints.shift();
  assert.equal(only.deviceName, '92');
  only.callback(true);
  assert.equal((await companion).outcome, 'spool_accepted');
  assert.deepEqual(fs.readdirSync(alternate), ['taxnest-print-foreign.html']);
  assert.equal(fs.readFileSync(witness, 'utf8'), 'unrelated');
  t.mock.restoreAll();
  let writes = 0;
  t.mock.method(fs, 'writeFileSync', (...args) => {
    if (++writes === 1) throw Object.assign(new Error('quota'), { code: 'EDQUOT' });
    return write(...args);
  });
  const recovered = run(403, 'p1', 'new ticket');
  await waitForPending(1);
  assert.equal(fs.readdirSync(alternate).length, 2);
  const dispatched = pendingPrints.shift();
  dispatched.callback(false, 'unknown');
  dispatched.callback(true);
  assert.equal((await recovered).outcome, 'output_unknown');
  assert.equal(writes, 2);
  assert.equal(pendingPrints.length, 0);
  assert.deepEqual(fs.readdirSync(alternate), ['taxnest-print-foreign.html']);
  fs.unlinkSync(witness);
  fs.rmdirSync(alternate);
  fs.rmdirSync(privateRoot);
});
