'use strict';

/*
 * Electron release-gate harness. It launches the shipped main.js, the real
 * pos-preload bridge and a real BrowserWindow against this local origin.
 * LOCAL_CORE_RELEASE_GATE=1 makes an Electron/X server startup failure fatal.
 */
const assert = require('assert');
const childProcess = require('child_process');
const fs = require('fs');
const https = require('node:https');
const os = require('os');
const path = require('path');
const crypto = require('crypto');
const { SafeStorageKeyProvider, loadOrCreateCoreKey } = require('../src/local-core/key-store');
const { canonicalJson } = require('../src/local-core/snapshot-sync');
const { laravelJson } = require('../src/local-core/lease-chain');
const holdFixture = require('../../tests/Fixtures/local-core-held-order.json');
const { managedProcess, stopManagedProcess: stopElectron } = require('./helpers/managed-process');

const token = 'electron-harness-token';
// Kitchen slip that rides INSIDE order.hold — never a separate print.enqueue
// event, so the cloud can stamp the lines printed and never print them again.
const kotDocument = {
  kind: 'kot', order_id: holdFixture.aggregate_id, order_type: 'dine_in', table_label: 'T-70',
  token_label: null, order_label: 'L-FX01', waiter_name: 'Harness Waiter', customer_name: null,
  kitchen_notes: 'no onions', priority: false,
  lines: holdFixture.snapshot.lines.map(line => ({
    line_id: line.line_id, name: line.name, quantity: line.quantity, special_notes: null,
  })),
};
const scope = { company_id: '41', branch_id: '7', device_id: 'harness-device-01', user_id: '19' };
const lease = {
  lease_id: 7001,
  token: 'L'.repeat(80),
  expires_at: new Date(Date.now()+6*3600000).toISOString(),
  permission_version: crypto.createHash('sha256').update('harness-owner-permissions-v1').digest('hex'),
  allowed_actions: [
    'order.hold', 'order.claim', 'order.cancel', 'order.settle',
    'table.claim', 'table.release', 'stock.set', 'stock.adjust', 'customer.upsert', 'khata.debit',
    'wasooli.record', 'refund.record', 'cash.open', 'cash.expense', 'cash.close', 'staff.start',
    'staff.end', 'print.enqueue', 'print.claim', 'print.complete', 'print.fail',
  ],
  scope,
  chain: {
    algorithm: 'HMAC-SHA256',
    signing_secret: Buffer.alloc(32, 0x41).toString('base64url'),
    next_sequence: 1,
    prev_hash: '0'.repeat(64),
  },
};
const root = fs.mkdtempSync(path.join(os.tmpdir(), 'pra-electron-core-'));
let app;

function eventually(check, label, timeout) {
  const end = Date.now() + (timeout || 15000);
  return new Promise((resolve, reject) => {
    const tick = () => {
      try { const value = check(); if (value) return resolve(value); } catch (e) { return reject(e); }
      if (Date.now() >= end) return reject(new Error('timed out: ' + label));
      setTimeout(tick, 100);
    }; tick();
  });
}
function wireSale() {
  return {
    scope, offline_uuid: 'electron-cut-sale-0001', occurred_at_ms: 1700000000000,
    payment_method: 'cash', provisional: false, pra_reporting_enabled: true,
    inventory_enabled: false, order_type: null, customer_credit: false,
    items: [{ name: 'Electron Chai', quantity: 2, unit_price: 100, line_total: 200 }],
    totals: { subtotal: 200, discount_amount: 0, tax_amount: 32, total_amount: 232 },
    discount_type: 'percentage', discount_value: 0, cash_received: 250,
  };
}
function filesUnder(dir) {
  return fs.readdirSync(dir, { withFileTypes: true }).flatMap(entry => {
    const target = path.join(dir, entry.name);
    return entry.isDirectory() ? filesUnder(target) : [target];
  });
}
// This profile alone trusts the ephemeral loopback certificate. No OS trust changes.
function loopbackIdentity() {
  const cert = path.join(root, 'loopback.pem');
  const keyPath = path.join(root, 'loopback.key');
  childProcess.execFileSync('openssl', ['req','-x509','-newkey','rsa:2048','-nodes',
    '-days','1','-subj','/CN=127.0.0.1','-addext','subjectAltName=IP:127.0.0.1',
    '-addext','extendedKeyUsage=serverAuth','-keyout',keyPath,'-out',cert],
    {stdio:['ignore','pipe','pipe']});
  const key=fs.readFileSync(keyPath);
  fs.unlinkSync(keyPath);
  return {key,cert:fs.readFileSync(cert)};
}

// Exercise the shipped table picker and preload admission IPC in the same document.
function pickerScript() {
  const blade = fs.readFileSync(path.join(__dirname,'../../resources/views/pos/universal.blade.php'),'utf8');
  const methods = ['openTablePicker','loadTableStatus','_counterAdmission','tableStatusErrorMessage'].map(name=>{
    const start=blade.search(new RegExp('^        (?:async )?'+name+'[(]','m'));
    const end=blade.indexOf('\n        },',start);
    assert.ok(start>=0 && end>start,name);
    return blade.slice(start,end+11);
  });
  return `const page=crypto.randomUUID(), picker={
    _offlineCompanyId:41,_localCoreBranchId:7,_localCoreUserId:19,praEnabled:true,offlineAllowed:true,
    _tableRequestSerial:0,bizToday:${JSON.stringify(holdFixture.snapshot.business_date)},
    showToast(t){this.toast=t;},${methods.join('\n')}
  };
  let probing=false, last='';
  async function probe() {
    if(probing || last==='ready') return;
    probing=true;
    try {
      await picker.openTablePicker();
      const status=picker.counterReady===true && !picker.tablesError &&
        picker.tableFloors.some(f=>f.tables.some(t=>String(t.id)==='70')) ? 'ready' :
        picker.counterReady===false && picker.tablesErrorKind==='counter' &&
        picker.tableStatusErrorMessage().includes('POS 1 not ready') &&
        picker.toast?.includes('Shop PC unavailable') ? 'blocked' : 'unexpected';
      if(status==='ready') {
        const action={company_id:'41',branch_id:'7',user_id:'19',business_date:picker.bizToday,
          action:'order.hold',pra_reporting_enabled:true};
        for(const foreign of [{user_id:'20'},{company_id:'42'},{branch_id:'8'},{pra_reporting_enabled:false}]) {
          const denied=await window.nestposDesktop.localCore.admission({...action,...foreign});
          if(denied?.selected!==true || denied.ready!==false) throw Error('foreign scope admitted');
        }
      }
      if(status!==last) {
        await fetch('/picker',{method:'POST',body:JSON.stringify({page,status})});
        last=status;
      }
    } finally { probing=false; }
  }
  setInterval(probe,250);`;
}

function cloud() {
  const state = { failedAt:0, blocked:null, ready:null, recoveredAt:0, restarting:false, heartbeat: 0, scoped: 0, action: 'idle', reports: [], cut: false,
    loseResponse: false, syncRequests: 0, snapshotRequests: 0, attempts: 0,
    projected: new Map(), chainHead: lease.chain.prev_hash, chainSequence: 0 };
  function verifyEvent(event) {
    assert.deepStrictEqual(event.scope, scope, 'event scope must match the issued lease');
    assert.strictEqual(event.scope_lease_id == null || Number(event.scope_lease_id) === lease.lease_id, true,
      'scope lease id must match');
    if (!String(event.payload && event.payload.schema || '').startsWith('local-core.')) {
      assert.strictEqual(event.payload.schema, 'pra.manual-immediate.v1',
        'only the immediate-sale schema may use the non-domain event path');
      return;
    }
    const chain = event.lease_chain;
    assert.ok(chain, 'Local Core domain event requires a signed lease chain');
    assert.strictEqual(Number(chain.lease_id), lease.lease_id);
    const unsigned = {
      event_id: event.event_id, event_type: event.event_type, occurred_at: event.occurred_at,
      idempotency_key: event.idempotency_key, scope: event.scope, payload: event.payload,
      lease_id: lease.lease_id, sequence: Number(chain.sequence), prev_hash: chain.prev_hash,
    };
    const canonical = laravelJson(unsigned);
    const signature = crypto.createHmac('sha256', Buffer.from(lease.chain.signing_secret))
      .update(canonical).digest('hex');
    assert.strictEqual(chain.signature, signature, 'lease-chain HMAC must verify');
    const nextHash = crypto.createHash('sha256').update(canonical + ':' + signature).digest('hex');
    const duplicate = state.projected.get(event.event_id);
    if (!duplicate) {
      assert.strictEqual(Number(chain.sequence), state.chainSequence + 1, 'lease chain sequence gap');
      assert.strictEqual(chain.prev_hash, state.chainHead, 'lease chain previous hash mismatch');
      state.chainSequence = Number(chain.sequence); state.chainHead = nextHash;
    }
  }
  function snapshotEnvelope() {
    const signed = {
      schema: 'local-core.snapshot.v1',
      revision: 1,
      scope,
      payload: {
        catalog: {
          revision: 1,
          products: [{ id: '51', revision: 4 }, { id: '77', revision: 5 }, { id: '50', revision: 3 }],
          ingredients: [{ id: '51', revision: 1 }, { id: 'ingredient-4', revision: 8 }],
          tables: [{ id: '70', revision: 2 }],
          taxes: [],
        },
        stock: { '51': 5, 'ingredient-4': 5 },
        recipes: { '50': [{ stock_id: 'ingredient-4', quantity: 1 }] },
        customers: { [holdFixture.snapshot.customer_ref.id]: holdFixture.snapshot.customer_ref },
        tables: {}, orders: {},
        cash_days: {}, staff_sessions: {},
        settings: {
          allowed_actions: lease.allowed_actions,
          permission_version: lease.permission_version,
          counter_fence: { journal: state.journal, day: holdFixture.snapshot.business_date, requests: [], closed: false },
          session_identity: { user_id: scope.user_id, name: 'Harness Cashier', role: 'pos_cashier' },
          billing_scope:'both', pra_reporting_enabled:true,
        },
      },
    };
    return Object.assign({}, signed, {
      hash_algorithm: 'sha256',
      hash: crypto.createHash('sha256').update(canonicalJson(signed)).digest('hex'),
      generated_at: '2026-09-03T00:00:00.000Z',
      mode: 'full-refresh-merge',
    });
  }
  const server = https.createServer(loopbackIdentity(), (req, res) => {
    if (req.url.startsWith('/api/agent/')) req.url=req.url.slice('/api/agent'.length);
    const body = []; req.on('data', c => body.push(c)); req.on('end', () => {
      const json = () => { res.setHeader('content-type', 'application/json'); };
      const payload = body.length ? JSON.parse(Buffer.concat(body).toString()) : {};
      // The POS is sent through the same login redirect/cookie boundary used
      // by Laravel before its authenticated scope endpoint is allowed.
      if (req.url === '/pos/invoice/create' && !/(?:^|;\s*)pra_harness_session=ok(?:;|$)/.test(req.headers.cookie || '')) {
        // Hold first navigation until the registered heartbeat has already opened
        // this journal. A successful initial runtime open must not mask a missed login.
        const partition=crypto.createHash('sha256').update(scope.company_id+'\n'+scope.device_id).digest('hex');
        eventually(()=>state.heartbeat && fs.existsSync(path.join(root,'local-core',partition)),
          'registered primary journal',20000).then(()=>res.writeHead(302,{location:'/pos/login'}).end(),
          ()=>res.writeHead(503).end());
        return;
      }
      if (req.url === '/pos/login') {
        res.writeHead(302, { location: '/pos/invoice/create', 'set-cookie': 'pra_harness_session=ok; Path=/; HttpOnly; Secure' }).end(); return;
      }
      if (req.url === '/pos/invoice/create') {
        res.setHeader('content-type', 'text/html');
        // The real production web client calls through the shipped preload and
        // main IPC handler into the encrypted LocalCoreDomain.
        // Offline KOT (Sep 2026): the hold carries its kitchen slip as the 4th
        // argument exactly like the sale screen / waiter page do offline.
        res.end('<!doctype html><script src="/nestpos-local-core.js"></script><script>' +
          (state.restarting ? '' : pickerScript()) + 'let submitted=false;async function go(){let c=await fetch("/control").then(x=>x.json());if(c.action==="hold"&&!submitted&&window.NestPosLocal){submitted=true;let result=await window.NestPosLocal.heldOrder.hold(' +
          JSON.stringify(holdFixture.aggregate_id) + ',' + JSON.stringify(holdFixture.snapshot) + ',' +
          JSON.stringify(holdFixture.revision) + ',' + JSON.stringify(kotDocument) + ');if(!result.success){await fetch("/renderer-report",{method:"POST",body:JSON.stringify({result})});return;}let replay=await window.NestPosLocal.heldOrder.hold(' +
          JSON.stringify(holdFixture.aggregate_id) + ',' + JSON.stringify(holdFixture.snapshot) + ',' +
          JSON.stringify(holdFixture.revision) + ',' + JSON.stringify(kotDocument) + ');let orders=await window.NestPosLocal.query("orders");let tables=await window.NestPosLocal.query("tables");let printQueue=await window.NestPosLocal.query("print_queue");' +
          // Counter side (same production client): the held-orders poll failed, so
          // the sale screen maps the Local Core `orders` projection into its
          // held list, recalls the row and settles CASH from the frozen lines.
          'let row=window.NestPosLocal.offlineHeld.rowFromProjection(orders.data[' + JSON.stringify(holdFixture.aggregate_id) + '],{revision:1,table_number:function(id){return "T"+id;},staff_fallback:"Shop PC"});' +
          'let facts=window.NestPosLocal.offlineHeld.settlementFromRow(row,{discount_cents:0});' +
          'let sale=facts&&{offline_uuid:"harness-pay-1",business_date:' + JSON.stringify(holdFixture.snapshot.business_date) + ',payment_method:"cash",incoming_order_id:null,recalled_order_id:null,table_id:row.table_id,online_payment_confirmed:false,order_ref:{id:row.id,order_number:row.order_number,order_type:row.order_type,table_id:row.table_id},customer_ref:{id:row.customer_id,name:row.customer_name,phone:row.customer_phone},customer_id:row.customer_id,delivery_address:null,discount_type:"amount",discount_value:0,cash_received:facts.totals.total_amount,terminal_id:null,items:facts.items,totals:facts.totals,tax_pricing:facts.tax_pricing};' +
          'let settled=sale?await window.NestPosLocal.heldOrder.settleWithSale(row.id,sale,{payment_method:"cash"}):{ok:false,error:"no_settlement_facts"};' +
          'let ordersAfter=await window.NestPosLocal.query("orders");' +
          'await fetch("/renderer-report",{method:"POST",headers:{"content-type":"application/json"},body:JSON.stringify({result,replay,orders,tables,printQueue,row,facts,settled,ordersAfter})});}}setInterval(go,100);</script>');
        return;
      }
      if (req.url === '/nestpos-local-core.js') {
        res.setHeader('content-type', 'application/javascript');
        res.end(fs.readFileSync(path.join(__dirname, '..', '..', 'public', 'js', 'nestpos-local-core.js')));
        return;
      }
      if (req.url === '/pos/desktop/agent-pairing') {
        assert.equal(req.method,'GET');
        json();res.end(JSON.stringify({success:true,company_id:scope.company_id,company_name:'Harness',
          nonce:'A'.repeat(64),csrf_token:'fixture',agent_enabled:true,
          credential_digest:crypto.createHash('sha256').update(token).digest('hex')}));
        return;
      }
      if (req.url === '/picker') {
        assert.match(req.headers.cookie || '',/(?:^|;\s*)pra_harness_session=ok(?:;|$)/);
        assert.match(payload.page,/^[a-f0-9-]{36}$/);
        if (payload.status==='blocked') {
          assert.equal(state.scoped,0);
          assert.equal(state.blocked,null);
          state.blocked=payload.page;
        } else {
          assert.equal(payload.status,'ready');
          assert.equal(payload.page,state.blocked,'recovery must not navigate or replace the cashier window');
          assert.ok(state.snapshotRequests && state.recoveredAt>state.failedAt);
          state.ready=payload.page;
        }
        json();res.end('{}');return;
      }
      if (req.url === '/control') { json(); res.end(JSON.stringify({ action: state.action })); return; }
      if (req.url === '/renderer-report') { state.reports.push(payload); json(); res.end('{}'); return; }
      if (req.url === '/pos/desktop/local-core-scope') {
        if (!/(?:^|;\s*)pra_harness_session=ok(?:;|$)/.test(req.headers.cookie || '')) {
          res.writeHead(401).end(); return;
        }
        assert.strictEqual(req.headers['x-nestpos-device-uid'], scope.device_id,
          'scope lease must be bound to the configured device');
        if (!state.restarting) {
          assert.ok(state.heartbeat>0);
          assert.equal(state.scoped,0,'duplicate automatic authorization');
          if (!state.failedAt) {
            state.failedAt=state.heartbeat;
            res.writeHead(503,{'cache-control':'no-store'}).end();return;
          }
          assert.ok(state.blocked && state.heartbeat>state.failedAt,'retry requires a new heartbeat');
          state.recoveredAt=state.heartbeat;
        }
        state.scoped++; json(); res.end(JSON.stringify({ success: true, company_id: scope.company_id,
          branch_id: scope.branch_id, user_id: scope.user_id, lease })); return;
      }
      if (req.headers.authorization !== 'Bearer ' + token) { res.writeHead(401).end(); return; }
      if (req.url === '/heartbeat') {
        assert.equal(String(payload.company_id),scope.company_id);
        assert.equal(payload.device_uid,scope.device_id);
        const capability = {
          enabled: true, device_registered: true, company_id: scope.company_id, device_uid: scope.device_id,
          scope_lease_id: lease.lease_id, permission_version: lease.permission_version,
          allowed_actions: lease.allowed_actions, snapshot: {
            endpoint: '/v2/snapshot', schema: 'local-core.snapshot.v1', hash_algorithm: 'sha256',
          },
        };
        state.heartbeat++; json(); res.end(JSON.stringify({
          ok: true, company: { id: Number(scope.company_id), name: 'Harness Company' },
          local_core_enabled: true, local_core: capability, capabilities: { local_core: capability },
          healed: 0, repromoted: 0, stuck_transaction_ids: [],
        })); return;
      }
      if (req.url === '/v2/snapshot') {
        assert.match(payload.counter_journal, /^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/);
        if (!state.journal) state.journal = payload.counter_journal;
        assert.deepStrictEqual(payload, {
          device_uid: scope.device_id, branch_id: scope.branch_id,
          lease_id: lease.lease_id, lease_token: lease.token,
          counter_journal: state.journal,
        }, 'snapshot request must carry the current scoped lease');
        state.snapshotRequests++; json(); res.end(JSON.stringify(snapshotEnvelope())); return;
      }
      if (req.url === '/v2/events') {
        state.syncRequests++;
        if (!state.firstFlight) state.firstFlight = payload;
        if (state.cut) { req.socket.destroy(); return; }
        assert.strictEqual(payload.device_uid, scope.device_id);
        assert.strictEqual(payload.version, 1);
        const duplicates = payload.events.filter(e => state.projected.has(e.event_id)).length;
        state.attempts++;
        if (state.attempts <= 2) {
          assert.deepStrictEqual(payload, state.firstFlight, 'restart and lost ACK must replay the exact cut flight');
          assert.deepStrictEqual(payload.events.map(e => e.event_type),
            ['order.held', 'order.settled'].slice(0, payload.events.length));
        } else {
          // Once the hold is acknowledged, the unconfigured local printer
          // returns its KOT to the cloud. This may share the settlement batch.
          const remaining = ['order.held', 'order.settled', 'print.requested'].slice(state.projected.size);
          assert.ok(payload.events.length > 0);
          assert.deepStrictEqual(payload.events.map(e => e.event_type), remaining.slice(0, payload.events.length));
        }
        payload.events.forEach((event) => {
          verifyEvent(event);
          if (event.event_type === 'print.requested') {
            assert.strictEqual(event.payload.command_type, 'print.fail');
            assert.strictEqual(event.payload.aggregate_id, 'kot:' + holdFixture.aggregate_id);
            assert.strictEqual(event.payload.data.kind, 'kot');
            assert.strictEqual(event.payload.data.order_id, holdFixture.aggregate_id);
            assert.strictEqual(event.payload.data.terminal, true);
            assert.strictEqual(event.payload.data.error, 'local_kot_printer_unavailable');
            state.projected.set(event.event_id, { event_id: event.event_id, event_type: event.event_type,
              status: 'projected' });
            return;
          }
          assert.strictEqual(event.payload.aggregate_id, holdFixture.aggregate_id);
          if (event.event_type === 'order.held') {
            assert.strictEqual(event.payload.data.handoff_policy, 'confirm_before_retry');
            assert.deepStrictEqual(event.payload.data.kot_document && event.payload.data.kot_document.lines.map(l => l.line_id),
              kotDocument.lines.map(l => l.line_id), 'cloud order.held must carry the KOT the shop PC is printing (cloud opens a local handoff, stamps only on the ack)');
          } else {
            // The cloud's held-snapshot match: settlement lines are the frozen
            // held lines verbatim (ids, prices, tax/recipe/deal snapshots).
            const items = event.payload.data.sale_snapshot.items;
            assert.strictEqual(items.length, holdFixture.snapshot.lines.length);
            holdFixture.snapshot.lines.forEach((line, i) => {
              ['line_id', 'product_id', 'quantity', 'unit_price_cents'].forEach((key) => {
                assert.strictEqual(String(items[i][key]), String(line[key]), 'settled ' + key + ' must match the hold');
              });
              ['tax_snapshot', 'recipe_snapshot', 'direct_consumption_snapshot'].forEach((key) => {
                assert.deepStrictEqual(items[i][key], line[key], 'settled ' + key + ' must match the hold');
              });
              assert.deepStrictEqual(items[i].deal_snapshot || [], line.deal_snapshot || []);
              assert.strictEqual(items[i].has_recipe, line.recipe_snapshot.length > 0);
            });
            assert.strictEqual(event.payload.data.sale_snapshot.totals.total_cents, holdFixture.snapshot.totals.total_cents,
              'a shop-PC settlement keeps the hold-time totals');
            assert.strictEqual(event.payload.data.sale_snapshot.payment.method, 'cash');
          }
          if (!state.projected.has(event.event_id)) state.projected.set(event.event_id, {
              event_id: event.event_id, event_type: event.event_type, status: 'projected', transaction_id: 8801,
              invoice_number: 'PRA-8801', pra_status: 'reported',
              scope_lease_id: event.scope_lease_id || null,
              lease_sequence: event.lease_chain ? event.lease_chain.sequence : null,
            });
        });
        if (state.loseResponse) { state.loseResponse = false; req.socket.destroy(); return; }
        json(); res.end(JSON.stringify({
          ok: true, received_count: payload.events.length, rejected: [],
          stored_count: payload.events.length - duplicates, duplicate_count: duplicates,
          acknowledged_ids: payload.events.map((e) => e.event_id),
          results: payload.events.map((e) => state.projected.get(e.event_id)),
        })); return;
      }
      res.writeHead(404).end();
    });
  });
  return { server, state };
}
function launch(origin) {
  const electron = path.join(__dirname, '..', 'node_modules', 'electron', 'dist', 'electron');
  const args = [path.join(__dirname, '..'), '--pos', '--user-data-dir=' + root,
    '--no-sandbox', '--disable-gpu', '--disable-dev-shm-usage', '--headless'];
  // Xvfb is preferred for BrowserWindow. The headless flags remain present for
  // CI images whose Electron supports native headless startup.
  const command = process.env.XVFB_RUN || 'xvfb-run';
  const hasXvfb = childProcess.spawnSync('sh', ['-c', 'command -v ' + command]).status === 0;
  const shim = path.join(__dirname, 'harness', 'electron-safe-storage-shim.js');
  const harnessKey = crypto.createHash('sha256').update('safe-storage\0' + root).digest('hex');
  const env = Object.assign({}, process.env, {
    NODE_OPTIONS: [process.env.NODE_OPTIONS, '--require=' + shim].filter(Boolean).join(' '),
    PRA_HARNESS_SAFE_STORAGE_PROFILE: root,
    PRA_HARNESS_SAFE_STORAGE_KEY: harnessKey,
  });
  const processGroup = process.platform !== 'win32';
  const options = { cwd: path.join(__dirname, '..'), env, detached: processGroup, stdio: ['ignore', 'pipe', 'pipe'] };
  const child = hasXvfb
    ? childProcess.spawn(command, ['-a', electron].concat(args), options)
    : childProcess.spawn(electron, args, options);
  let output = '';
  const instance = Object.assign(managedProcess(child, processGroup), { output: () => output, command: hasXvfb ? command + ' -a' : electron + ' (headless fallback)', exited: false });
  child.stdout.on('data', b => { output += b; });
  child.stderr.on('data', b => { output += b; });
  child.once('exit', () => { instance.exited = true; });
  return instance;
}

(async () => {
  const mock = cloud();
  try {
    // This exercises the unmodified production provider separately: without
    // OS secure storage it must refuse to create or replace a Core key.
    const unavailable = new SafeStorageKeyProvider({
      isEncryptionAvailable: () => false,
      encryptString: () => { throw new Error('must not wrap'); },
      decryptString: () => { throw new Error('must not unwrap'); },
    });
    assert.strictEqual(unavailable.available(), false);
    assert.throws(() => loadOrCreateCoreKey({
      dataDir: path.join(root, 'fail-closed-check'), keyProvider: unavailable,
    }), /secure storage is unavailable/);

    await new Promise((resolve, reject) => mock.server.listen(0, '127.0.0.1', e => e ? reject(e) : resolve()));
    const origin = 'https://127.0.0.1:' + mock.server.address().port;
    // electron-store is deliberately seeded as an isolated installation
    // profile; subsequent launches reuse it exactly like a shop installation.
    fs.writeFileSync(path.join(root, 'config.json'), JSON.stringify({
      config: { serverUrl: origin + '/api/agent', apiKey: token, companyId: scope.company_id },
      posSettings: { openOnStartup: false, kiosk: false, offlineMode: true },
      deviceUid: scope.device_id,
    }));
    app = launch(origin);
    await eventually(() => {
      if (app.exited) throw new Error('Electron exited before heartbeat');
      return mock.state.ready && mock.state.heartbeat && mock.state.scoped && mock.state.snapshotRequests;
    }, 'Electron registered heartbeat, 503, same picker recovery and canonical snapshot', 90000);
    assert.equal(mock.state.scoped,1);
    assert.equal(mock.state.ready,mock.state.blocked);
    assert.equal(mock.state.syncRequests,0,'nothing posted before the cashier acts');
    console.log('PASS HTTPS POS 1 scope 503 recovered on a later heartbeat in the original picker');
    mock.state.cut = true; mock.state.action = 'hold';
    const held = await eventually(() => mock.state.reports[0], 'renderer production client order.hold');
    assert.strictEqual(held.result.success, true, JSON.stringify(held.result));
    assert.strictEqual(held.result.state, 'pending');
    assert.strictEqual(held.replay.success, true, JSON.stringify(held.replay));
    assert.ok(held.orders.data[holdFixture.aggregate_id], 'durable held order missing from projection');
    assert.strictEqual(held.tables.data['70'].order_id, holdFixture.aggregate_id, 'table reservation missing');
    // Offline KOT: one LOCAL-ONLY print job per held order (the replay must not
    // queue a second slip), visible to the agent's drain loop via print_queue.
    const kotJobs = Object.entries(held.printQueue.data || {}).filter(([, job]) => job && job.kind === 'kot');
    assert.strictEqual(kotJobs.length, 1, 'exactly one local KOT job expected: ' + JSON.stringify(held.printQueue));
    assert.strictEqual(kotJobs[0][0], 'kot:' + holdFixture.aggregate_id);
    assert.strictEqual(kotJobs[0][1].local_only, true, 'KOT job must stay local-only');
    assert.strictEqual(kotJobs[0][1].document.order_label, 'L-FX01');
    assert.strictEqual(held.orders.data[holdFixture.aggregate_id].kot_job_id, 'kot:' + holdFixture.aggregate_id);
    // Counter merge → recall → local cash settlement (recipe-backed deal line).
    assert.strictEqual(held.row.local, true);
    assert.strictEqual(held.row.items.length, 2);
    assert.strictEqual(held.row.items[1].item_type, 'deal');
    assert.strictEqual(held.row.items[1].deal_snapshot[0].recipe_snapshot[0].stock_id, 'ingredient-4',
      'recipe-backed deal component survives the counter mapping');
    assert.ok(held.facts, 'settlement facts derive from the frozen lines');
    assert.strictEqual(held.facts.totals.total_amount, holdFixture.snapshot.totals.total_cents / 100);
    assert.strictEqual(held.settled.ok, true, 'local cash settlement must be accepted: ' + JSON.stringify(held.settled));
    assert.strictEqual(held.ordersAfter.data[holdFixture.aggregate_id].status, 'settled');
    // Each committed command wakes the outbox sync (hold, then settlement), so
    // the cut lane may see more than one attempt before the shutdown.
    await eventually(() => mock.state.syncRequests >= 1, 'cut cloud submit');
    await stopElectron(app); app = null;
    const cutAttempts = mock.state.syncRequests;
    const cutSnapshots = mock.state.snapshotRequests;
    for (const file of filesUnder(path.join(root, 'local-core'))) {
      const bytes = fs.readFileSync(file, 'utf8');
      assert.strictEqual(bytes.includes('Burger Combo'), false, 'plaintext held order on disk');
      assert.strictEqual(bytes.includes(holdFixture.aggregate_id), false, 'plaintext identity on disk');
    }
    assert.equal(mock.state.scoped,1,'cash and kitchen dispatch must use the recovered grant');
    mock.state.restarting = true;
    mock.state.cut = false; mock.state.action = 'idle'; mock.state.loseResponse = true;
    app = launch(origin);
    await eventually(() => mock.state.attempts >= 1, 'first post-restart cloud attempt');
    await eventually(() => mock.state.attempts >= 2, 'idempotent retry after lost response', 45000);
    await eventually(() => mock.state.projected.size === 3, 'settlement and single printer hand-back delivered', 150000);
    await eventually(() => mock.state.snapshotRequests > cutSnapshots, 'same journal after restart');
    assert.strictEqual(mock.state.projected.size, 3, 'one hold, one settlement and one KOT hand-back');
    const projected = Array.from(mock.state.projected.values());
    assert.deepStrictEqual(projected.map(row => row.event_type), ['order.held', 'order.settled', 'print.requested']);
    assert.strictEqual(mock.state.syncRequests, cutAttempts + mock.state.attempts);
    assert.ok(mock.state.attempts >= 3 && mock.state.attempts <= 4, 'only the lost flight retries');
    require('./harness/counter-rotated-session')(root);
    console.log('PASS Electron Local Core release-gate harness (incl. offline KOT: local print job + single cloud order.held + single order.settled)');
  } catch (error) {
    const detail = app ? app.output().trim() : '';
    console.error('Electron release-gate harness failed:', error.message);
    if (app) console.error('Electron command:', app.command, '\nElectron output:\n' + (detail || '(no output)'));
    // A missing display server is a real blocker, not a passing GUI skip.
    process.exitCode = 1;
  } finally {
    await stopElectron(app);
    if (typeof mock.server.closeAllConnections === 'function') mock.server.closeAllConnections();
    await new Promise(resolve => mock.server.close(resolve));
    fs.rmSync(root, { recursive: true, force: true, maxRetries: 10, retryDelay: 100 });
  }
})();