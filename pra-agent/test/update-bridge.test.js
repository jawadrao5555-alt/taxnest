'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');
const crypto = require('node:crypto');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const vm = require('node:vm');
const { EventEmitter } = require('node:events');
const { Readable } = require('node:stream');
const { createRequire } = require('node:module');
const { coreBlocker } = require('../src/update-stage');
const { CANONICAL_ZIP, PRODUCT, validateUpdateInfo } = require('../src/release-manifest');

const zip = Buffer.from('fixture bytes only');
const current = '1.13.68';
const info = {
  version:'1.13.69', tag:'v1.13.69', product:PRODUCT, asset_name:CANONICAL_ZIP,
  min_agent_version:'1.13.68', max_agent_version:'1.13.69',
  zip_url:'https://github.com/jawadrao5555-alt/nestpos-releases/releases/download/v1.13.69/' + CANONICAL_ZIP,
  source_sha:'a'.repeat(40), build_sha:'a'.repeat(40), zip_size:zip.length,
  zip_sha256:crypto.createHash('sha256').update(zip).digest('hex'),
};
function directory(t) {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'agent-update-fixture-'));
  t.after(() => fs.rmSync(dir,{recursive:true,force:true,maxRetries:3}));
  return dir;
}

test('unreadable, foreign or unreconciled Core blocks installation including hidden drafts and claims', t => {
  const root = directory(t);
  const partition = 'a'.repeat(64);
  fs.mkdirSync(path.join(root,partition));
  assert.equal(coreBlocker(root,null,false),'journal');
  const status = {read_only:false,storage_full:false,pending_count:0,rejected_count:0,generation:0};
  const state = {orders:{},print_queue:{}};
  const runtime = {partition,client:{},store:{syncBatch:[],status:()=>status},domain:{state}};
  assert.equal(coreBlocker(root,runtime,true),null);
  for (const key of Object.keys(status)) {
    const previous = status[key]; status[key] = 1;
    assert.equal(coreBlocker(root,runtime,true),'journal'); status[key] = previous;
  }
  for (const change of [{renewing:true},{syncing:true},{snapshotClient:{inFlight:true}}]) {
    assert.equal(coreBlocker(root,{...runtime,...change},true),'sync');
  }
  state.counterDrafts = {counter2:{}};
  assert.equal(coreBlocker(root,runtime,true),'counter');
  state.counterDrafts = {};
  state.orders[1] = {status:'open'};
  assert.equal(coreBlocker(root,runtime,true),'counter');
  state.orders[1].status = 'settled';
  state.print_queue[1] = {status:'claimed'};
  assert.equal(coreBlocker(root,runtime,true),'printer');
  state.print_queue[1].status = 'completed';
  assert.equal(coreBlocker(root,runtime,true),null);
  fs.mkdirSync(path.join(root,'b'.repeat(64)));
  assert.equal(coreBlocker(root,runtime,true),'journal');
});

// Run the shipped Electron heartbeat decision, toggle IPC and shell admission.
// Windows process creation, installer, device probes and network are fakes.
function agent(root, real = {}) {
  const file = path.resolve(__dirname,'../main.js');
  const code = fs.readFileSync(file,'utf8');
  const load = createRequire(file);
  const handlers = {};
  const state = {http:0, install:0, busy:false, print:false, epoch:1, idle:180, locks:[], stopped:false};
  const settings = new Map([['autoUpdateEnabled', true]]);
  const context = {
    tray:null,app:{getVersion:()=>current,getPath:()=>root,isPackaged:true},
    os:{tmpdir:()=>root},path,fs,crypto,process:{platform:'win32',execPath:path.join(root,'app.exe'),pid:12},
    console:{log(){}},setImmediate,clearTimeout,AbortController,DOWNLOAD_URL:'unused', BUILD_TIMESTAMP:current,validateUpdateInfo,
    ...load('./src/update-install-result'), ...load('./src/update-retry'),
    getPosWindowRef:n=>state.unknown ? undefined : state.slot === n ? {} : null, trustedPosScope:null, isQuitting:false,
    connectLocalMode:false, getLanSettings:()=>({enabled:state.lan ?? false}),coreLanTls:null,lanServer:real.lanServer || null,
    coreStartupError:null,coreRuntime:real.runtime || null,localKotBusy:false,getPosSettings:()=>({offlineMode:false}),
    require(name) {
      if (name === './src/update-space') {
        const space = load(name);
        return {...space, plan: opts => space.plan(opts, {
          archiveSizes: async () => [8192n],
          directorySizes: async () => [16384n],
          volume: stage => real.volume ? real.volume(stage) : {id:1n, block:4096n, free:2n**32n},
        })};
      }
      if (name === 'electron') return {powerMonitor:{getSystemIdleTime:()=>state.idle}};
      if (name === './src/pos-window') return {getFbrWindowRef:()=>state.fbr ? {} : null};
      if (name === './src/agent') return real.worker || {idleForUpdate:()=>!state.busy,updateGeneration:()=>state.epoch,
        fenceAgent:v=>state.locks.push(['agent',v])};
      if (name === './src/printer') return real.printer || {afterEmptyPoll:async()=>state.afterPoll?.(),
        idleForUpdate:()=>!state.print,fencePrinter:v=>state.locks.push(['printer',v])};
      return load(name);
    },
    getStatus:()=>({running:true,connected:true}),heartbeat:async()=>{},
    dialog:{showMessageBox:async()=>({response:state.answer})},
    mainWindow:{webContents:{}},ipcMain:{handle:(k,fn)=>{handlers[k]=fn;}},
    canWriteUpdateDestination:()=>true,store:settings,
    axios:{get:async()=>{ state.http++; if (state.error) throw new Error(state.error); return {headers:{},data:Readable.from([zip])}; }},
    sendUpdateState(){},pruneCompletedRecovery(){},buildUpdateHandoffScript:()=>'',buildRecoveryScript:()=>'',
    registerRecovery:async()=>{state.onFence?.(); if (state.failRecovery) throw new Error('policy');},
    setTimeout(){return 1;},stopAgent(){state.stopped=true;},
    spawn(program,args) {
      const child = new EventEmitter(); child.unref = ()=>{}; child.stderr = new EventEmitter();
      if (program === 'powershell.exe') {
        const dest = args.at(-1).match(/-DestinationPath '(.+)' -Force/)[1].replace(/''/g,"'");
        state.beforeExpand?.();
        const archive = path.join(dest,'resources','app.asar');
        fs.mkdirSync(archive,{recursive:true}); fs.writeFileSync(path.join(dest,'app.exe'),'fixture only');
        fs.writeFileSync(path.join(archive,'package.json'),JSON.stringify({name:PRODUCT,version:state.wrong ? current : info.version}));
        fs.writeFileSync(path.join(archive,'build-info.json'),JSON.stringify(load('./src/build-info').createBuildInfo(info.version)));
        if (state.delayExpansion) state.delayExpansion(()=>child.emit('close',0));
        else queueMicrotask(()=>child.emit('close',0));
      } else {
        assert.equal(program,'cmd.exe'); state.install++; queueMicrotask(()=>child.emit('spawn'));
      }
      return child;
    },
  };
  const fragment = (start,end) => code.slice(code.indexOf(start),code.indexOf(end, code.indexOf(start)));
  vm.runInNewContext(fragment('let updateInfo =','function sendUpdateState()') +
    fragment("ipcMain.handle('set-auto-update'","ipcMain.handle('open-download'") +
    fragment('function openPos(slotNumber','function nestposIconPath') +
    ';globalThis.view=()=>updateInfo;',context);
  return Object.assign(state,{settings,handle:context.handleAgentUpdate,offer:(release=info)=>context.handleAgentUpdate(release,false,state.epoch),
    check:interactive=>handlers['check-update']({sender:context.mainWindow.webContents},interactive),
    toggle:value=>handlers['set-auto-update']({sender:context.mainWindow.webContents},value),
    open:()=>context.openPos(1),view:context.view});
}

for (const [product, revoked, wake, stock] of [['pra',false],['fbrpos',false],['pra',true],['pra',false,true],['pra',false,false,true]]) {
  test(product + (stock ? ' reservation invalidates an older heartbeat before response' : wake ? ' reconnect during recovery cancels handoff' : revoked ? ' failed heartbeat invalidates before fiscal reconnection' :
    ' authenticated heartbeat and long printer poll reach idle after the real sync flight'), async t=>{
    const root = directory(t);
    const endpoint = 'https://taxnest.pk/api/agent';
    let finishPoll, resolveUpdate, fiscalPoll, unavailable = false;
    const complete = new Promise(resolve=>{resolveUpdate=resolve;});
    const axios = {
      get:async url=>{
        if (url.includes('/print-jobs')) return new Promise(resolve=>{finishPoll=()=>resolve({data:{ok:true,jobs:[]}});});
        assert.equal(url,endpoint+'/pending-invoices');
        return {data:{invoices:[],count:0,fiscal_product:product}};
      },
      post:async (url,payload,config)=>{
        if (unavailable) throw new Error('WAN unavailable');
        assert.equal(url,endpoint+'/heartbeat');
        assert.equal(payload.update_guard,'idle-v1');
        assert.equal(config.headers.Authorization,'Bearer synthetic');
        if (stock) worker.invalidateStockOffer();
        return {data:{ok:true,company:{id:15,product_type:product},agent_update:info},
          request:{res:{responseUrl:url}}};
      },
    };
    function run(name, overrides) {
      const file=path.resolve(__dirname,'../src/'+name+'.js');
      const load=createRequire(file);
      const context={module:{exports:{}},process:{platform:'synthetic'},Buffer,console:{log(){}},
        require:key=>overrides[key] || load(key),setInterval:(fn,ms)=>{if (name==='agent' && ms===5000) fiscalPoll=fn;return 1;},clearInterval(){},
        setTimeout,clearTimeout};
      vm.runInNewContext(fs.readFileSync(file,'utf8'),context,{filename:file});
      return context.module.exports;
    }
    const printer=run('printer',{axios,electron:{},ws:{}});
    const worker=run('agent',{axios,os:{...os,homedir:()=>root},'./printer':printer,
      './ims-discovery':{discover:async()=>[]},'./pra-ims-bridge':{createBridge:()=>async()=>{}}});
    t.after(()=>worker.stopAgent());
    const session=agent(root,{worker,printer});
    const original=printer.afterEmptyPoll;
    let waiting=false, busyAtOffer;
    printer.afterEmptyPoll=()=>{
      if (!waiting) {
        waiting=true;
        assert.equal(printer.idleForUpdate(),false);
        queueMicrotask(finishPoll);
      }
      return original();
    };
    let finishExtraction, reached;
    const extraction = new Promise(resolve=>{reached=resolve;});
    if (wake) session.onFence=()=>worker.wakeAgent('network-reconnect');
    if (revoked) session.delayExpansion = done=>{ finishExtraction=done; reached(); };
    worker.startAgent({serverUrl:endpoint,companyId:15,apiKey:'synthetic',appVersion:current},null,(...args)=>{
      busyAtOffer=!worker.idleForUpdate();
      resolveUpdate(session.handle(...args));
    });
    if (revoked) {
      await extraction;
      unavailable=true;
      await worker.heartbeat();
      assert.equal(worker.getStatus().connected,false);
      await fiscalPoll();
      assert.equal(worker.getStatus().connected,true);
      assert.equal(worker.idleForUpdate(),true);
      finishExtraction();
      await complete;
      assert.equal(session.view().checkUnavailable,true);
      assert.equal(session.install,0);
      assert.equal(session.stopped,false);
      return;
    }
    await complete;
    if (stock) {
      assert.equal(session.install,0);
      assert.equal(session.stopped,false);
      assert.equal(session.settings.has('updateHandoffState'),false);
      return;
    }
    assert.equal(busyAtOffer,true);
    assert.equal(waiting,true);
    if (wake) {
      assert.equal(session.install,0);
      assert.equal(session.stopped,false);
      assert.equal(session.settings.has('updateHandoffState'),false);
      return;
    }
    assert.equal(session.install,1,JSON.stringify(session.view()));
    assert.equal(session.stopped,true);
    assert.equal((await printer.printHtml('never queued')).error,'update_handoff');
  });
}

test('late activity during asynchronous recovery registration releases the fence without replacing files', async t => {
  for (const [field, value] of [['idle', 0], ['idle', Infinity], ['print', true], ['busy', true], ['slot', 2], ['lan', true]]) {
    const session = agent(directory(t));
    session.onFence = () => { session[field] = value; };
    await session.offer();
    assert.equal(session.install, 0, field);
    assert.equal(session.stopped, false);
    assert.equal(session.settings.has('updateHandoffState'), false);
    assert.deepEqual(session.locks.slice(-2), [['agent', false], ['printer', false]]);
  }
});

test('Auto Update OFF requires an interactive confirmation and never overrides a hidden counter', async t => {
  const session = agent(directory(t));
  session.toggle(false);
  await session.offer();
  session.answer = 1;
  await session.check(true);
  session.answer = 0;
  await session.check(false);
  assert.equal(session.http, 0);
  session.slot = 2;
  await session.check(true);
  for (let n = 0; n < 100 && !session.view().deferred; n++) {
    await new Promise(resolve => setTimeout(resolve, 10));
  }
  assert.equal(session.http, 0);
  assert.equal(session.view().deferred, 'counter');
  assert.equal(session.install, 0);
  assert.equal(session.settings.get('autoUpdateEnabled'), false);
});

test('bridge cannot bypass low TEMP, recovery or install capacity', async t => {
  for (const stage of ['temp', 'recovery', 'install']) {
    const root = directory(t);
    const session = agent(root, {volume: name => ({
      id: {temp:1n,recovery:2n,install:3n}[name], block:4096n, free:name === stage ? 0n : 2n**32n,
    })});
    const prior = {target:current, attempts:1};
    session.settings.set('updateHandoffState', prior);
    let extracted = 0;
    session.beforeExpand = () => { extracted++; };
    await session.offer();
    await session.offer();
    assert.equal(extracted, 0, stage);
    assert.equal(session.http, 1);
    assert.equal(session.install, 0);
    assert.equal(session.stopped, false);
    assert.equal(session.settings.get('updateHandoffState'), prior);
    assert.equal(session.view().deferred, 'space_' + stage);
  }
});

test('shared volume accumulates backup and replacement and preserves one reserve', async t => {
  const root = directory(t);
  const reserve = 128n * 1024n ** 2n;
  const session = agent(root, {volume: () => ({id:9n,block:4096n,free:reserve+24576n})});
  await session.offer();
  assert.equal(session.install, 0);
  assert.equal(session.view().deferred, 'space_install');
  const enough = agent(root, {volume: () => ({id:9n,block:4096n,free:reserve+32768n})});
  await enough.offer();
  assert.equal(enough.http, 1);
  assert.equal(enough.install, 1);
});

test('unknown free space and capacity lost during registration leave Agent and journal intact', async t => {
  for (const late of [false,true]) {
    let free = late ? 2n**32n : undefined;
    const session = agent(directory(t), {volume: () => ({id:4n,block:4096n,free})});
    session.onFence = () => { free = 0n; };
    await session.offer();
    assert.equal(session.install, 0);
    assert.equal(session.stopped, false);
    assert.equal(session.settings.has('updateHandoffState'), false);
    assert.equal(session.view().deferred, late ? 'space_recovery' : 'space_temp_unknown');
  }
});

test('a restarted journal with an acknowledged but unfinished sync batch defers handoff', t => {
  const {EventStore} = require('../src/local-core/event-store');
  const {PROTOCOL_VERSION} = require('../src/local-core/protocol');
  const root = directory(t), partition = 'c'.repeat(64);
  const options = {dataDir:path.join(root,partition), encryptionKey:crypto.randomBytes(32), minFreeBytes:0};
  const store = new EventStore(options);
  store.append({v:PROTOCOL_VERSION,id:'event-0001',idempotency_key:'idem-event-0001',
    scope:{company_id:'company-1',branch_id:'branch-1',device_id:'device-1',user_id:'user-1'},
    type:'sale.created',at_ms:1700000000000,payload:{sale_id:12}});
  const ids = store.beginSyncBatch(10,null).map(event=>event.id);
  store.markSent(ids);
  const restarted = new EventStore(options);
  const runtime = {partition,client:{},store:restarted,domain:{state:{generation:restarted.status().generation,orders:{},print_queue:{}}}};
  assert.equal(restarted.status().pending_count,0);
  assert.deepEqual(restarted.syncBatch,['event-0001']);
  assert.equal(coreBlocker(root,runtime,true),'sync');
  restarted.finishSyncBatch();
  assert.equal(coreBlocker(root,runtime,true),null);
});

test('counter proof must be sealed even with an empty outbox', () => {
  const {domainBlocker} = require('../src/update-stage');
  const requests = {'2026-01-01':{sealed:false}};
  const state = {orders:{},print_queue:{},settings:{counter_fence:{requests}}};
  assert.equal(domainBlocker(state),'counter');
  requests['2026-01-01'].sealed = true;
  assert.equal(domainBlocker(state),null);
  delete state.settings.counter_fence.requests;
  assert.equal(domainBlocker(state),'journal');
});

test('cashier enrollment or a retained pairing blocks handoff without a visible POS', async t => {
  for (const key of ['cashierClient','cashierLanClient','cashierLanHost']) {
    const session = agent(directory(t));
    session.settings.set(key,true);
    await session.offer();
    assert.equal(session.install,0,key);
    assert.equal(session.stopped,false);
    session.settings.delete(key);
    await session.offer();
    assert.equal(session.install,1,key);
  }
});

test('bridge requires saved opt-in and positive idle evidence before quitting',async t=>{
  for (const value of [undefined,false,1,'true',null]) {
    const session=agent(directory(t));
    if(value===undefined) session.settings.delete('autoUpdateEnabled');
    else session.settings.set('autoUpdateEnabled',value);
    await session.offer();
    assert.equal(session.install,0,String(value));
    assert.equal(session.http,0);
  }
});
test('hidden POS, active printer, reconnect and unknown idle cannot install',async t=>{
  for (const flags of [{unknown:true},{slot:1},{slot:2},{fbr:true},{idle:NaN},{idle:0},{busy:true},{lan:true},{print:true}]) {
    const session=Object.assign(agent(directory(t)),flags);
    await session.offer();
    assert.equal(session.install,0,JSON.stringify(flags));
    assert.equal(session.stopped,false);
  }
});
test('bridge refuses unresolved reservations, tickets, close proof and durable sync at handoff',async t=>{
  for (const scenario of ['reservation','ticket','proof','batch','pending','mismatch']) {
    const root=directory(t), partition='a'.repeat(64);
    fs.mkdirSync(path.join(root,'local-core',partition),{recursive:true});
    const status={read_only:false,storage_full:false,pending_count:0,rejected_count:0,generation:3};
    const state={orders:{},print_queue:{},generation:3};
    const runtime={partition,client:{},domain:{state},store:{syncBatch:[],status:()=>status}};
    if(scenario==='reservation') state.orders.x={status:'open',reserved_consumptions:[{quantity:1}]};
    if(scenario==='ticket') state.print_queue.kot={status:'claimed'};
    if(scenario==='proof') state.settings={counter_fence:{requests:{day:{sealed:false}}}};
    if(scenario==='batch') runtime.store.syncBatch=['flight'];
    if(scenario==='pending') status.pending_count=1;
    if(scenario==='mismatch') status.generation++;
    const session=agent(root,{runtime});
    await session.offer();
    assert.equal(session.install,0,scenario);
    assert.equal(session.stopped,false);
  }
});

test('stock assigned before the first order blocks installation until refreshed, even after offer expiry',async t=>{
  for (const field of ['counter_offers','delegated_offers']) {
    const root=directory(t),partition='d'.repeat(64);
    fs.mkdirSync(path.join(root,'local-core',partition),{recursive:true});
    const status={read_only:false,storage_full:false,pending_count:0,rejected_count:0,generation:2};
    const state={generation:2,orders:{},print_queue:{},catalog:{[field]:[{lot:4,units:5,valid_before_ms:1}]}};
    const runtime={partition,client:{},domain:{state},store:{syncBatch:[],status:()=>status}};
    const session=agent(root,{runtime});
    await session.offer();
    assert.equal(session.install,0,field);
    assert.equal(session.stopped,false);
    delete state.catalog[field];
    await session.offer();
    assert.equal(session.install,1);
  }
});

test('a closed projection must match the generation inspected at startup', t=>{
  const root=directory(t), partition='d'.repeat(64);
  fs.mkdirSync(path.join(root,partition));
  const status={read_only:false,storage_full:false,pending_count:0,rejected_count:0,generation:2};
  const runtime={partition,client:{},store:{syncBatch:[],status:()=>status},idleInspection:null,inspectedGeneration:1};
  assert.equal(coreBlocker(root,runtime,true),'journal');
  runtime.inspectedGeneration=2;
  assert.equal(coreBlocker(root,runtime,true),null);
  delete runtime.inspectedGeneration;
  assert.equal(coreBlocker(root,runtime,true),'journal');
});

test('a pending or damaged caller buffer blocks installation without modification',async t=>{
  for(const data of ['{',JSON.stringify({events:[{synced:false}]})]) {
    const root=directory(t), file=path.join(root,'lan-caller-events.json');
    fs.writeFileSync(file,data);
    const session=agent(root);
    await session.offer();
    assert.equal(session.install,0);
    assert.equal(fs.readFileSync(file,'utf8'),data);
  }
});

test('bridge refuses a broad channel, corrupt ZIP, mismatched build and late opt-out',async t=>{
  for (const change of [{min_agent_version:'1.3.0'},{zip_sha256:'b'.repeat(64)},{build_sha:'c'.repeat(40)}]) {
    const session=agent(directory(t));
    await session.offer({...info,...change});
    assert.equal(session.install,0);
    assert.equal(session.stopped,false);
  }
  const session=agent(directory(t));
  session.beforeExpand=()=>session.toggle(false);
  await session.offer();
  assert.equal(session.install,0);
  assert.equal(session.settings.get('autoUpdateEnabled'),false);
  assert.equal(session.stopped,false);
});
