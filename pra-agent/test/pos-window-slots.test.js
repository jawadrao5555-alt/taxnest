'use strict';
const assert = require('node:assert/strict');
const { EventEmitter } = require('node:events');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

test('the POS 2 preload exposes printing without POS 1 local authority', async () => {
  const exposed = new Map();
  const messages = [];
  const filename = path.join(__dirname, '../src/pos-print-preload.js');
  vm.runInNewContext(fs.readFileSync(filename, 'utf8'), {
    require(name) {
      assert.equal(name, 'electron');
      return {
        contextBridge: { exposeInMainWorld: (key, api) => exposed.set(key, api) },
        ipcRenderer: { invoke: async (...args) => { messages.push(args); } },
      };
    },
  }, { filename });

  assert.deepEqual([...exposed.keys()], ['nestposDesktop']);
  const bridge = exposed.get('nestposDesktop');
  assert.deepEqual(Object.keys(bridge).sort(), ['acceptImmediateSale', 'desktop', 'getVersion', 'localCore', 'printHtml']);
  assert.deepEqual(Object.keys(bridge.localCore).sort(), ['admission','command','counterOnly','query','version']);
  assert.equal(bridge.localCore.counterOnly, true);
  assert.equal((await bridge.localCore.command({ type:'cash.close' })).ok, false);
  assert.equal((await bridge.localCore.query({ projection:'staff_sessions' })).ok, false);
  await bridge.printHtml('<p>Fictional receipt</p>');
  await bridge.acceptImmediateSale({ offline_uuid: 'fictional-sale-id' });
  await bridge.getVersion();
  assert.deepEqual(messages, [
    ['pos-print-html', '<p>Fictional receipt</p>', null],
    ['local-core-accept-immediate-sale', { offline_uuid: 'fictional-sale-id' }],
    ['get-version'],
  ]);
});

test('POS windows retain independent sessions and reopen without affecting the other slot', () => {
  const sessions = new Map();
  const offlinePartitions = [];
  const loginPartitions = [];

  class Window extends EventEmitter {
    constructor(options) {
      super();
      this.options = options;
      const partition = options.webPreferences.partition;
      if (!sessions.has(partition)) sessions.set(partition, new EventEmitter());
      this.webContents = Object.assign(new EventEmitter(), {
        session: sessions.get(partition),
        getURL: () => this.url,
        setWindowOpenHandler: (handler) => { this.popup = handler; },
      });
    }

    loadURL(url) { this.url = url; return Promise.resolve(); }
    isDestroyed() { return !!this.destroyed; }
    isMinimized() { return false; }
    show() { this.hidden = false; }
    hide() { this.hidden = true; }
    focus() {}
    close() {
      let prevented = false;
      this.emit('close', { preventDefault: () => { prevented = true; } });
      if (!prevented) {
        this.destroyed = true;
        this.emit('closed');
      }
    }
  }

  const filename = path.join(__dirname, '../src/pos-window.js');
  const context = {
    __dirname: path.dirname(filename),
    module: { exports: {} },
    process,
    URL,
    require(name) {
      if (name === 'electron') return { BrowserWindow: Window, Notification: { isSupported: () => false } };
      if (name === './company-login-hook') return {
        wireCompanyLogin(win) { loginPartitions.push(win.webContents.session); },
      };
      if (name === './offline-snapshot') return {
        registerOfflineInterception(session) { offlinePartitions.push(session); },
      };
      return require(name);
    },
  };
  vm.runInNewContext(fs.readFileSync(filename, 'utf8'), context, { filename });
  const { openPosWindow, getPosWindowRef, closePosWindow, isSecondaryPosPrintSender } = context.module.exports;
  const config = { serverUrl: 'http://127.0.0.1:8080' };
  assert.throws(() => openPosWindow(config, { slotNumber: 3 }), /Invalid POS/);
  const primaryOptions = { isOfflineEnabled: () => true, onLoggedIn() {} };
  const first = openPosWindow(config, primaryOptions);
  const second = openPosWindow(config, { ...primaryOptions, slotNumber: 2 });
  assert.equal(getPosWindowRef(), first);
  assert.equal(getPosWindowRef(2), second);
  assert.notEqual(first.webContents.session, second.webContents.session);
  assert.deepEqual(offlinePartitions, [first.webContents.session]);
  assert.deepEqual(loginPartitions, [first.webContents.session]);
  assert.equal(first.options.webPreferences.partition, 'persist:pos');
  assert.equal(second.options.webPreferences.partition, 'persist:pos-2');
  assert.equal(path.basename(second.options.webPreferences.preload), 'pos-print-preload.js');
  const frame = { url: config.serverUrl + '/pos/invoice/create' };
  second.webContents.mainFrame = frame;
  assert.equal(isSecondaryPosPrintSender({ sender: second.webContents, senderFrame: frame }), true);
  assert.equal(isSecondaryPosPrintSender({ sender: second.webContents, senderFrame: { ...frame } }), false);
  assert.equal(isSecondaryPosPrintSender({ sender: first.webContents, senderFrame: frame }), false);
  frame.url = config.serverUrl + '/pos/login';
  assert.equal(isSecondaryPosPrintSender({ sender: second.webContents, senderFrame: frame }), false);
  frame.url = 'https://example.invalid/pos/invoice/create';
  assert.equal(isSecondaryPosPrintSender({ sender: second.webContents, senderFrame: frame }), false);
  assert.equal(second.popup({ url: config.serverUrl + '/pos/receipt' })
    .overrideBrowserWindowOptions.webPreferences.partition, 'persist:pos-2');
  second.close();
  assert.equal(second.hidden, true);
  assert.equal(first.hidden, undefined);
  assert.equal(openPosWindow(config, { slotNumber: 2 }), second);
  assert.equal(second.hidden, false);
  closePosWindow();
  assert.equal(getPosWindowRef(), null);
  assert.equal(getPosWindowRef(2), null);
  const client = openPosWindow(config, {...primaryOptions,cashierClient:true});
  assert.equal(path.basename(first.options.webPreferences.preload),'pos-preload.js');
  assert.equal(path.basename(client.options.webPreferences.preload),'pos-print-preload.js');
  assert.equal(client.options.webPreferences.partition,'persist:pos');
  assert.equal(offlinePartitions.at(-1),client.webContents.session);
  assert.equal(loginPartitions.at(-1),client.webContents.session);
  closePosWindow();
});

test('secondary cashier uses its own active lease and drops delayed replies across logout', async () => {
  const { secondarySaleSession } = require('../src/secondary-sale-session');
  const origin = 'https://fictional.example';
  const win = new EventEmitter();
  const contents = new EventEmitter();
  let currentUrl = origin + '/pos/invoice/create';
  win.webContents = contents;
  win.isDestroyed = () => false;
  contents.getURL = () => currentUrl;
  let runtime = { companyId: '10', deviceUid: 'fictional-device' };
  const scope = { company_id: '10', device_id: runtime.deviceUid, branch_id: '2', user_id: '8' };
  const data = { ...scope, success: true, immediate_sale_allowed: true, lease: {
    lease_id: 1, token: 'fictional', allowed_actions:['order.settle'], expires_at: new Date(Date.now() + 60000).toISOString(), scope,
  } };
  const response = { ok: true, json: async () => data };
  contents.session = { fetch: async (url, options) => {
    assert.equal(url, origin + '/pos/desktop/local-core-scope');
    assert.equal(options.headers['X-NestPOS-Device-Uid'], runtime.deviceUid);
    return response;
  } };
  const session = secondarySaleSession(win, origin, () => runtime);
  await session.refresh();
  assert.deepEqual(session.scope(), scope);
  runtime = { ...runtime };
  assert.equal(session.scope(), null);
  await session.refresh();
  data.lease.allowed_actions=['order.hold'];
  await session.refresh();
  assert.equal(session.scope(),null);
  data.lease.allowed_actions=['order.settle'];
  data.lease.expires_at=new Date(Date.now()+13*3600000).toISOString();
  await session.refresh();
  assert.equal(session.scope(),null);
  data.lease.expires_at=new Date(Date.now()+60000).toISOString();
  data.immediate_sale_allowed = false;
  await session.refresh();
  assert.equal(session.scope(), null);
  data.immediate_sale_allowed = true;
  data.company_id = '99';
  await session.refresh();
  assert.equal(session.scope(), null);
  data.company_id = '10';
  data.lease.expires_at = new Date(0).toISOString();
  await session.refresh();
  assert.equal(session.scope(), null);
  data.lease.expires_at = new Date(Date.now() + 60000).toISOString();
  await session.refresh();
  let finish;
  contents.session.fetch = () => new Promise(resolve => { finish = resolve; });
  const pending = session.refresh();
  currentUrl = origin + '/pos/logout';
  contents.emit('did-start-navigation', {}, currentUrl, false, true);
  currentUrl = origin + '/pos/invoice/create';
  finish(response);
  await pending;
  assert.equal(session.scope(), null);
});

for (const branch of ['0', '7']) test('POS 2 shared journal, scoped Hold and cash on outlet ' + branch, async () => {
  const { LocalCoreDomain } = require('../src/local-core/domain');
  const { secondarySaleSession } = require('../src/secondary-sale-session');
  const crypto = require('crypto');
  const root = fs.mkdtempSync(path.join(require('os').tmpdir(), 'second-cashier-'));
  const primary = { company_id:'1', branch_id:branch, device_id:'counter', user_id:'1' };
  const scope = { ...primary, user_id:'2' };
  const day = '2026-12-23';
  const auth = { scope:primary, lease_id:1, signing_secret:Buffer.alloc(32,1).toString('base64url'),
    next_sequence:1, prev_hash:'0'.repeat(64), owner:true, allowed_actions:['*'] };
  const key = crypto.randomBytes(32);
  const open = () => new LocalCoreDomain({dataDir:root,encryptionKey:key,authorityScope:primary,authority:auth});
  let domain = open();
  try {
    const journal = domain.counterJournalRequest(primary, 1).counter_journal;
    const runtime = { companyId:'1', deviceUid:'counter', domain, store:domain.eventStore };
    domain.importSnapshot({ schema:'local-core.snapshot.v1', scope:primary, revision:1, hash:'a'.repeat(64),
      payload:{ catalog:{ products:[{id:'1',price:1}],tables:[{id:'7'}] }, settings:{
        session_identity:{user_id:'1'}, billing_scope:'both',pra_reporting_enabled:true,
        counter_fence:{journal,open_terminals:['3','4'],restaurant:true,day,closed:false,requests:[]},
      } } });
    const origin = 'https://fictional.example';
    const win = new EventEmitter();
    const contents = win.webContents = new EventEmitter();
    contents.getURL = () => origin + '/pos/invoice/create';
    win.isDestroyed = () => false;
    const lease = { scope, lease_id:2, permission_version:'v1', token:'synthetic-lease-value-00000000000000000000', head_office:branch === '0',
      allowed_actions:['order.hold','order.settle'], expires_at:new Date(Date.now()+600000).toISOString(),
      chain:{next_sequence:1,prev_hash:'0'.repeat(64),signing_secret:Buffer.alloc(32,2).toString('base64url')} };
    contents.session = { fetch:async (url, options) => {
      assert.equal(options.headers['X-NestPOS-Shared-Counter'], journal);
      return {ok:true,json:async()=>({success:true,...scope,immediate_sale_allowed:true,lease,
        shared_counter:{ journal, role:'pos_cashier',billing_scope:'both',pra_reporting_enabled:true }})};
    }};
    const secondaryCashier = secondarySaleSession(win,origin,()=>runtime);
    await secondaryCashier.refresh();
    contents.session.fetch = () => new Promise(()=>{});
    void secondaryCashier.refresh();
    const handlers = {};
    let dropCashReply=false;
    const sender = {sender:contents};
    const primaryWindow = { webContents:{} };
    const mainFile = path.resolve(__dirname,'../main.js');
    const source = fs.readFileSync(mainFile,'utf8');
    const ctx = { secondaryCashier, coreRuntime:runtime, currentCoreLanScope:()=>primary,
      isSecondaryPosPrintSender:e=>e===sender, getPosWindowRef:()=>primaryWindow, getPosSettings:()=>({offlineMode:true}),
      trustedPosScope:{webContents:primaryWindow.webContents, lease:auth}, scheduleCoreSync:()=>{},
      ipcMain:{handle:(k,fn)=>{handlers[k]=fn;}},require:require('module').createRequire(mainFile) };
    auth.expires_at = lease.expires_at;
    vm.runInNewContext(source.slice(source.indexOf('function primaryAdmission('),source.indexOf("ipcMain.handle('get-lan-settings'")),ctx);
    let api;
    vm.runInNewContext(fs.readFileSync(path.resolve(__dirname,'../src/pos-print-preload.js'),'utf8'),{
      require:()=>({contextBridge:{exposeInMainWorld:(_,exposed)=>{api=exposed.localCore;}},
        ipcRenderer:{invoke:async(k,data)=>{
          const response=await handlers[k](sender,data);
          if(dropCashReply && k==='local-core-command-v1' && data.type==='order.settle') {
            dropCashReply=false;
            assert.equal(response.success,true);
            throw Error('lost ACK');
          }
          return response;
        }}}),
    });
    const request = { ...scope,action:'order.hold',business_date:day,pra_reporting_enabled:true };
    assert.equal((await api.admission(request)).ready,true);
    assert.equal((await api.admission({...request, user_id:'1'})).ready,false);
    assert.equal((await api.admission({...request, branch_id:'9'})).ready,false);
    const lines = [{line_id:'line-1',item_type:'product',product_id:'1',name:'Tea',quantity:1,
      unit_price_cents:100,tax_snapshot:{rate_basis_points:0},recipe_snapshot:[],deal_snapshot:[],direct_consumption_snapshot:[]}];
    const totals = {subtotal_cents:100,discount_cents:0,total_cents:100,tax_cents:0};
    const holdDoc = { terminal_id:3,order_id:'new-2',business_date:day,order_type:'dine_in',table_id:'7',lines,totals };
    const hold = {v:1,type:'order.hold',id:'second-hold',aggregate_id:'new-2',expected_revision:0,
      payload:{order_snapshot:holdDoc,kot_document:{kind:'kot',order_id:'new-2',lines:[{line_id:'line-1',name:'Tea',quantity:1}]}}};
    assert.equal((await api.command({...hold,payload:{order_snapshot:{...holdDoc,terminal_id:9}}})).success,false);
    ctx.getPosSettings = () => ({offlineMode:false});
    assert.equal((await api.command(hold)).success,false);
    ctx.getPosSettings = () => ({offlineMode:true});
    const result = await api.command(hold);
    assert.equal(result.success,true, JSON.stringify(result));
    assert.equal((await api.command(hold)).result.duplicate,true);
    assert.equal((await api.query({v:1,projection:'tables'})).data['7'].order_id,'new-2');
    assert.equal((await api.query({v:1,projection:'orders'})).data['new-2'].held_by_user_id,'2');
    assert.equal(Object.keys(domain.snapshot().print_queue).length,1);
    assert.throws(()=>domain.execute({...hold,scope:primary,at_ms:Date.now(),id:'first-race',aggregate_id:'other',
      payload:{order_snapshot:{...holdDoc,order_id:'other'}}}),e=>e.code==='already_claimed');
    const cash = {v:1,type:'order.settle',id:'second-pay',aggregate_id:'new-2',expected_revision:1,
      payload:{sale_snapshot:{order_id:'new-2',business_date:day,offline_uuid:'original-2',items:lines,totals,scope,terminal_id:3,pra_reporting_enabled:true,counter_reporting:true,payment_method:'cash',payment:{terminal_id:3,method:'card'}}}};
    assert.equal((await api.command(cash)).success,false);
    cash.payload.sale_snapshot.payment.method = 'cash';
    for (const bad of [{terminal_id:4,payment:{terminal_id:4,method:'cash'}}, {counter_reporting:false},
      {scope:primary}, {pra_reporting_enabled:false}, {online_payment_confirmed:true}, {payment_method:'card'}]) {
      assert.equal((await api.command({...cash,payload:{sale_snapshot:{...cash.payload.sale_snapshot,...bad}}})).success,false);
    }
    assert.equal(domain.eventStore.pending(10).length,1);
    // A second-window board poll spans a committed payment whose IPC
    // reply is lost. Never pair the old open row with the new revision.
    const read = projection => api.query({v:1, projection});
    const before = await read('orders');
    assert.equal(before.data['new-2'].status,'open');
    assert.match(before.sequence,/^[a-f0-9]{64}$/);
    assert.equal((await read('revisions')).sequence,before.sequence);
    assert.equal((await read('tables')).sequence,undefined);
    assert.equal((await api.query({v:1,projection:'orders',id:'new-2'})).sequence,undefined);
    await require('../../tests/Fixtures/cashier-held-interleave.cjs')(read, async () => {
      dropCashReply=true;
      await assert.rejects(api.command(cash),/lost ACK/);
    });
    const after = await read('revisions');
    assert.equal(after.data['new-2'],2);
    assert.notEqual(before.sequence,after.sequence);
    const fresh = await read('orders');
    assert.equal(fresh.sequence,after.sequence);
    assert.equal((await read('revisions')).sequence,fresh.sequence);
    assert.equal(fresh.data['new-2'].status,'settled');
    assert.equal(Object.keys(domain.snapshot().print_queue).length,1);
    assert.equal((await api.command(cash)).result.duplicate,true);
    assert.equal(domain.snapshot().tables['7'],undefined);
    assert.equal(Object.keys(domain.snapshot().sales).length,1);
    assert.deepEqual(domain.eventStore.pending(10).map(e=>[e.scope.user_id,e.lease_chain.lease_id,e.lease_chain.sequence]),
      [['2',2,1],['2',2,2]]);
    assert.equal(domain.snapshot().actors['counter:1'].chain.next_sequence,1);
    // Keep a copy of an already admitted request. A delayed callback cannot
    // replace a rotated chain or resurrect an actor after a primary restart.
    const queued = secondaryCashier.restaurant(primary);
    const later = {...hold, id:'after-rotation', aggregate_id:'later',payload:{
      order_snapshot:{...holdDoc,order_id:'later'},kot_document:{...hold.payload.kot_document,order_id:'later'}}};
    const rotate = () => domain.registerActorSession({scope,lease_id:3,token:lease.token,...lease.chain,
      role:'pos_cashier',owner:false,allowed_actions:lease.allowed_actions,permissions:lease.allowed_actions,
      allow_rotation:true,expires_at_ms:Date.parse(lease.expires_at)});
    rotate();
    assert.equal((await read('orders')).sequence,undefined);
    assert.throws(()=>queued.execute(later),/unavailable/);
    assert.equal((await api.admission(request)).ready,false);
    assert.equal((await api.command(later)).success,false);
    assert.equal(domain.snapshot().actors['counter:2'].chain.lease_id,3);
    const restart = () => {
      domain.close();
      runtime.domain = domain = open();
      runtime.store = domain.eventStore;
    };
    restart();
    assert.equal((await api.admission(request)).ready,false);
    assert.equal((await api.command(later)).success,false);
    lease.lease_id=3;
    assert.equal((await api.admission(request)).ready,true);
    const resumed = secondaryCashier.restaurant(primary);
    const validUntil = lease.expires_at;
    lease.expires_at = new Date(0).toISOString();
    assert.equal((await api.admission(request)).ready,false);
    assert.equal((await api.command(later)).success,false);
    lease.expires_at = validUntil;
    assert.equal((await api.admission(request)).ready,true);
    domain.revokeActorSession(scope);
    assert.throws(()=>resumed.execute(later),/unavailable/);
    assert.equal(resumed.query('tables'),null);
    restart();
    assert.equal((await api.admission(request)).ready,false);
    assert.equal((await api.command(later)).success,false);
    assert.equal((await api.query({v:1,projection:'orders'})).ok,false);
    assert.equal(domain.eventStore.pending(10).length,2);
    assert.equal(Object.keys(domain.snapshot().print_queue).length,1);
    assert.equal(domain.snapshot().tables['7'],undefined);
    lease.expires_at = new Date(0).toISOString();
    assert.equal((await api.admission(request)).ready,false);
    contents.emit('did-start-navigation',{},origin+'/pos/logout',false,true);
    assert.equal((await api.command(hold)).success,false);
  } finally {
    domain.close();
    fs.rmSync(root,{recursive:true,force:true});
  }
});

test('late restaurant enrollment fences POS 2 before any delayed immediate-sale reply', async () => {
  const {secondarySaleSession} = require('../src/secondary-sale-session');
  const origin='https://fictional.example';
  const win=new EventEmitter();
  const contents=win.webContents=new EventEmitter();
  contents.getURL=()=>origin+'/pos/invoice/create';
  win.isDestroyed=()=>false;
  const runtime={companyId:'10',deviceUid:'pc'};
  const scope={company_id:'10',device_id:'pc',branch_id:'2',user_id:'8'};
  const reply=(journal,device_id='pc')=>({ok:true,json:async()=>({...scope,success:true,immediate_sale_allowed:true,
    lease:{lease_id:1,token:'fixture',scope:{...scope,device_id},allowed_actions:['order.hold','order.settle'],
      expires_at:new Date(Date.now()+7200000).toISOString()},
    ...(journal?{shared_counter:{journal}}:{})})});
  contents.session={fetch:async()=>reply()};
  const counter=secondarySaleSession(win,origin,()=>runtime);
  await counter.refresh();
  assert.deepEqual(counter.scope(),scope);
  let finish;
  contents.session.fetch=()=>new Promise(resolve=>{finish=resolve});
  const delayed=counter.refresh();
  let fence={restaurant:true,journal:'a'};
  runtime.domain={snapshot:()=>({settings:{counter_fence:fence}})};
  assert.equal(counter.selected(),true);
  assert.equal(counter.scope(),null);
  finish(reply());
  await delayed;
  assert.equal(counter.scope(),null);
  let requests=0;
  contents.session.fetch=async(_,options)=>{
    requests++;
    assert.equal(options.headers['X-NestPOS-Shared-Counter'],'a');
    return reply('a');
  };
  await counter.snapshotReady();
  await counter.snapshotReady();
  assert.equal(requests,1);
  assert.deepEqual(counter.scope(),scope);
  fence={restaurant:true,journal:'other'};
  assert.equal(counter.scope(),null);
  contents.session.fetch=async()=>reply('other','foreign');
  await counter.refresh();
  assert.equal(counter.scope(),null);
  fence=null;
  contents.session.fetch=async()=>reply();
  await counter.refresh();
  assert.equal(counter.selected(),true);
  assert.equal(counter.scope(),null);
});

test('shared cashier checks revocation after online snapshot without minting or waiting on WAN', async t => {
  const {secondarySaleSession} = require('../src/secondary-sale-session');
  const origin='https://fictional.example', win=new EventEmitter(), contents=win.webContents=new EventEmitter();
  const runtime={companyId:'10',deviceUid:'pc',domain:{restaurantFence:()=>({restaurant:true,journal:'active'})}};
  const scope={company_id:'10',device_id:'pc',branch_id:'2',user_id:'8'};
  const descriptor={journal:'active',check_version:1,pra_reporting_enabled:true,role:'pos_cashier',billing_scope:'both'};
  const data={...scope,success:true,immediate_sale_allowed:true,shared_counter:descriptor};
  const ok=body=>({ok:true,json:async()=>body});
  let clock=Date.now(), calls=0, respond;
  t.mock.method(Date,'now',()=>clock);
  contents.getURL=()=>origin+'/pos/invoice/create';
  win.isDestroyed=()=>false;
  contents.session={fetch:async(_,o)=>{
    calls++;
    return respond(o.headers);
  }};
  const enroll=()=>ok({...data,lease:{lease_id:7,token:'fixture',scope,allowed_actions:['order.hold','order.settle'],
    expires_at:new Date(clock+7200000).toISOString()}});
  respond=enroll;
  const session=secondarySaleSession(win,origin,()=>runtime);
  await session.refresh();
  const tick=async()=>{clock+=61000;await session.snapshotReady();};
  const seen=[];
  respond=h=>{seen.push(h);return ok({...data,current_lease:7});};
  await tick();
  assert.equal(seen[0]['X-NestPOS-Check-Shared'],'7');
  assert.deepEqual(session.scope(),scope);
  respond=()=>{throw Error('DNS unavailable');};
  await tick();
  assert.deepEqual(session.scope(),scope);
  let finish;
  respond=()=>new Promise(resolve=>{finish=resolve;});
  const pending=tick();
  assert.deepEqual(session.scope(),scope);
  finish({ok:false,status:403});
  await pending;
  assert.equal(session.scope(),null);
  const before=calls;
  respond=enroll;
  await tick();
  assert.equal(calls,before);
  assert.equal(session.scope(),null);
  contents.emit('did-start-navigation',{},origin+'/pos/logout',false,true);
  await session.refresh();
  assert.deepEqual(session.scope(),scope);
  clock+=3600000;
  const renewal=[];
  respond=h=>{
    renewal.push(h);
    return ok({...data,lease:{lease_id:8,token:'fixture-new',scope,allowed_actions:['order.hold','order.settle'],
      expires_at:new Date(clock+7200000).toISOString()}});
  };
  await tick();
  assert.equal(renewal[0]['X-NestPOS-Renew'],'7');
  assert.deepEqual(session.scope(),scope);
  respond=()=>ok({...data,current_lease:8,shared_counter:{...descriptor,billing_scope:'local'}});
  await tick();
  assert.equal(session.scope(),null);
});
