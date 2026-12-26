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
const { offerKey, coreBlocker, stage } = require('../src/update-stage');
const { CANONICAL_ZIP, PRODUCT, validateUpdateInfo } = require('../src/release-manifest');

const zip = Buffer.from('fixture bytes only');
const current = '1.13.69';
const info = {
  version:'1.13.70', tag:'v1.13.70', product:PRODUCT, asset_name:CANONICAL_ZIP,
  min_agent_version:'1.13.0', max_agent_version:'1.13.70',
  zip_url:'https://github.com/jawadrao5555-alt/nestpos-releases/releases/download/v1.13.70/' + CANONICAL_ZIP,
  source_sha:'a'.repeat(40), build_sha:'a'.repeat(40), zip_size:zip.length,
  zip_sha256:crypto.createHash('sha256').update(zip).digest('hex'),
};
function directory(t) {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'agent-update-fixture-'));
  t.after(() => fs.rmSync(dir,{recursive:true,force:true,maxRetries:3}));
  return dir;
}

test('only exact newer canonical release may stage; cached bytes cannot authorize themselves', async t => {
  assert.ok(offerKey(info, current));
  for (const change of [{tag:'v1.13.71'}, {source_sha:'d'.repeat(40)}, {zip_url:info.zip_url+'?other'},
    {zip_url:info.zip_url.replace('/v1.13.70/', '/v1.13.71/')}, {zip_sha256:null}]) {
    assert.equal(offerKey({...info,...change}, current),null);
  }
  assert.equal(offerKey(info, info.version),null);
  const root = directory(t);
  const request = {root,info,current,progress(){},download:async (_, options) => {
    assert.throws(()=>options.beforeRedirect({protocol:'http:',hostname:'github.com'}));
    assert.throws(()=>options.beforeRedirect({protocol:'https:',hostname:'example.invalid'}));
    options.beforeRedirect({protocol:'https:',hostname:'release-assets.githubusercontent.com'});
    return {data:Readable.from([zip])};
  }};
  const file = await stage(request);
  assert.deepEqual(fs.readFileSync(file), zip);
  fs.writeFileSync(file, Buffer.alloc(zip.length));
  await assert.rejects(stage({...request,download:async()=>({data:Readable.from([Buffer.alloc(zip.length)])})}),/SHA-256/);
  assert.deepEqual(fs.readdirSync(root),[]);
  for (const code of ['ECONNRESET','ENOSPC']) {
    async function* broken() { yield zip.subarray(0,2); throw Object.assign(new Error(code),{code}); }
    await assert.rejects(stage({...request,download:async()=>({data:Readable.from(broken())})}),{code});
    assert.deepEqual(fs.readdirSync(root),[]);
  }
  await assert.rejects(stage({...request,download:async()=>({data:Readable.from([zip,zip])})}),/exceeds/);
  fs.writeFileSync(path.join(root,'transfer.part'),zip);
  assert.equal(await stage(request),file);
  assert.deepEqual(fs.readdirSync(root),['verified.zip']);
});

test('unreadable, foreign or unreconciled Core blocks installation including hidden drafts and claims', t => {
  const root = directory(t);
  const partition = 'a'.repeat(64);
  fs.mkdirSync(path.join(root,partition));
  assert.equal(coreBlocker(root,null,false),'journal');
  const status = {read_only:false,storage_full:false,pending_count:0,rejected_count:0};
  const state = {orders:{},print_queue:{}};
  const runtime = {partition,client:{},store:{status:()=>status},domain:{state}};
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
    app:{getVersion:()=>current,getPath:()=>root,isPackaged:true},
    os:{tmpdir:()=>root},path,fs,crypto,process:{platform:'win32',execPath:path.join(root,'app.exe'),pid:12},
    console:{log(){}},AbortController,DOWNLOAD_URL:'unused', BUILD_TIMESTAMP:current,validateUpdateInfo,
    ...load('./src/update-install-result'), ...load('./src/update-retry'),
    getPosWindowRef:n=>state.slot === n, trustedPosScope:null, isQuitting:false,
    connectLocalMode:false, getLanSettings:()=>({enabled:state.lan ?? false}),coreLanTls:null,lanServer:real.lanServer || null,
    coreStartupError:null,coreRuntime:null,localKotBusy:false,getPosSettings:()=>({offlineMode:false}),
    require(name) {
      if (name === 'electron') return {powerMonitor:{getSystemIdleTime:()=>state.idle}};
      if (name === './src/pos-window') return {getFbrWindowRef:()=>state.fbr};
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
    axios:{get:async()=>{ state.http++; if (state.error) throw new Error(state.error); return {data:Readable.from([zip])}; }},
    sendUpdateState(){},pruneCompletedRecovery(){},buildUpdateHandoffScript:()=>'',buildRecoveryScript:()=>'',
    registerRecovery:async()=>{state.onFence?.(); if (state.failRecovery) throw new Error('policy');},
    setTimeout(){},stopAgent(){state.stopped=true;},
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

test('auto OFF, active work, restart without internet, same fresh offer and final admission fence', async t => {
  const root = directory(t);
  const old = agent(root);
  old.toggle(false); await old.offer(); assert.equal(old.http,0);
  old.toggle(true); old.slot=2; await old.offer();
  assert.equal(old.view().deferred,'counter');
  assert.equal(old.http,1); assert.equal(old.install,0);
  const next = agent(root);
  await next.offer(null); assert.equal(next.install,0);
  for (const [key,value,reason] of [['slot',1,'counter'],['lan',true,'lan'],['fbr',true,'counter'],
    ['busy',true,'sync'],['idle',2,'active'],['print',true,'printer']]) {
    const original = next[key]; next[key] = value;
    await next.offer(); assert.equal(next.view().deferred,reason); assert.equal(next.install,0);
    next[key] = original;
  }
  next.afterPoll = ()=>{ next.slot=1; };
  await next.offer(); assert.equal(next.view().deferred,'counter'); assert.equal(next.install,0);
  next.slot=null;
  next.afterPoll = ()=>next.epoch++;
  await next.offer(); assert.equal(next.view().checkUnavailable,true); assert.equal(next.install,0);
  next.afterPoll = null;
  let refused;
  next.onFence = ()=>{refused=next.open()===false;};
  await next.offer();
  assert.equal(next.http,0); assert.equal(next.install,1); assert.equal(next.stopped,true);
  assert.equal(refused,true); assert.deepEqual(next.locks,[['agent',true],['printer',true]]);
});

test('disabling mid-preparation, registration failure and transport backoff keep previous Agent working', async t => {
  const root = directory(t);
  const first = agent(root);
  first.error='ENOSPC'; await first.offer(); await first.offer();
  assert.equal(first.http,1); assert.equal(first.install,0); assert.equal(first.view().autoRetrying,true);
  const next = agent(root); next.afterPoll=()=>next.toggle(false);
  await next.offer(); await next.offer(); assert.equal(next.install,0); assert.deepEqual(next.locks,[]);
  next.toggle(true); next.afterPoll=null; next.failRecovery=true;
  await next.offer(); await next.offer();
  assert.equal(next.install,0); assert.equal(next.stopped,false);
  assert.deepEqual(next.locks,[['agent',true],['printer',true],['agent',false],['printer',false]]);
});

test('invalid packed identity or late print blocks handoff and promptly cleans only that extraction',async t=>{
  const root=directory(t);
  const wrong=agent(root);
  wrong.wrong=true;
  await wrong.offer();
  assert.equal(wrong.install,0);
  assert.equal(wrong.view().autoRetrying,true);
  const live=agent(root);
  let extractions=0;
  live.beforeExpand=()=>{live.print=true; extractions++;};
  await live.offer();
  assert.equal(live.view().deferred,'printer');
  assert.deepEqual(fs.readdirSync(root),['agent-stage']);
  live.print=false;
  await live.offer();
  assert.equal(extractions,1);
  assert.equal(live.install,0);
});

for (const [product, revoked] of [['pra',false],['fbrpos',false],['pra',true]]) {
  test(product + (revoked ? ' failed heartbeat invalidates before fiscal reconnection' :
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
        assert.equal(config.headers.Authorization,'Bearer synthetic');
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
    assert.equal(busyAtOffer,true);
    assert.equal(waiting,true);
    assert.equal(session.install,1,JSON.stringify(session.view()));
    assert.equal(session.stopped,true);
    assert.equal((await printer.printHtml('never queued')).error,'update_handoff');
  });
}

test('unresolved Windows recovery preserves original handoff and denies even a newer target',async t=>{
  const dir=directory(t);
  const state={target:'1.13.68',resultPath:path.join(dir,'result'),recoveryPath:path.join(dir,'repair.cmd')};
  for (const marker of ['failed_restore','recovery_waiting_for_agent','failed_copy_or_verify']) {
    fs.writeFileSync(state.resultPath,marker);
    const pending=agent(dir);
    pending.settings.set('updateHandoffState',state);
    await pending.offer();
    assert.equal(pending.view().recoveryPending,true);
    assert.equal(pending.http,0);
    assert.equal(pending.install,0);
    assert.equal(pending.settings.get('updateHandoffState'),state);
    assert.equal(fs.readFileSync(state.resultPath,'utf8'),marker);
  }
});

const {createLanServer} = require('../src/lan-server');
const ring = (id,at_ms) => ({id,at_ms,number:'000',name:null,source:'sim',uuid:null,synced:false});
const sixHours = 6*60*60*1000;

test('restart and heartbeat respect the inclusive six-hour Caller ID cutoff before any LAN poll', async t => {
  const dataDir = directory(t);
  const file = path.join(dataDir,'lan-caller-events.json');
  const now = Date.UTC(2026,11,24,12);
  let clock = now;
  t.mock.method(Date,'now',()=>clock);
  const boundary = ring(2,now-sixHours);
  const recent = ring(3,now-sixHours+1);
  fs.writeFileSync(file,JSON.stringify({events:[ring(1,now-sixHours-1),boundary,recent]}));
  const lan = createLanServer({dataDir});
  const sent = [];
  const code = fs.readFileSync(path.resolve(__dirname,'../src/agent.js'),'utf8');
  const flush = vm.runInNewContext('('+code.slice(code.indexOf('async function flushLanCallerEvents()'),
    code.indexOf('const status = {'))+')',{
    currentConfig:{serverUrl:'synthetic'},lanBridgeProvider:()=>lan,lanFlushInFlight:false,log(){},
    axios:{post:async (_,payload)=>{sent.push(...payload.events.map(e=>e.at));return {data:{ok:false}};}},
  });
  await flush();
  assert.deepEqual(sent,[boundary.at_ms,recent.at_ms]);
  assert.deepEqual(JSON.parse(fs.readFileSync(file,'utf8')).events,[boundary,recent]);
  clock = now+1;
  assert.equal(lan.status().pending_events,1);
  assert.deepEqual(createLanServer({dataDir}).pendingEvents(),[recent]);
  clock = now+2;
  assert.deepEqual(lan.pendingEvents(),[]);
  const saved = JSON.parse(fs.readFileSync(file,'utf8'));
  assert.deepEqual(saved.events,[]);
  assert.equal(saved.nextEventId,4,'do not reuse a previous poll cursor');
});

test('LAN off: fresh ring defers install, only expired rings clear on idle restart without another fetch',async t=>{
  const root = directory(t);
  const file = path.join(root,'lan-caller-events.json');
  fs.writeFileSync(file,JSON.stringify({events:[ring(7,Date.now())]}));
  const active = agent(root);
  await active.offer();
  assert.equal(active.install,0);
  assert.equal(active.view().deferred,'lan');
  assert.equal(active.http,1);
  fs.writeFileSync(file,JSON.stringify({events:[ring(7,Date.now()-sixHours-1000)]}));
  const next = agent(root);
  await next.offer();
  assert.equal(next.http,0);
  assert.equal(next.install,1);
  assert.deepEqual(JSON.parse(fs.readFileSync(file,'utf8')).events,[]);
});

test('unrecognized caller buffers are neither sent nor rewritten and cannot authorize installation',async t=>{
  const dataDir=directory(t);
  const file=path.join(dataDir,'lan-caller-events.json');
  const expired=ring(1,Date.now()-sixHours-1000);
  for (const text of ['{', '{"events":null}', JSON.stringify({events:[expired],unknown:1}),
    JSON.stringify({events:[{...expired,synced:'no'}]}),JSON.stringify({events:[{...expired,at_ms:null}]}),
    JSON.stringify({events:[expired,{...expired,id:2,unknown:true}]})]) {
    fs.writeFileSync(file,text);
    const lan=createLanServer({dataDir});
    assert.deepEqual(lan.pendingEvents(),[]);
    assert.ok(lan.status().error);
    lan.markSynced([1]);
    const session=agent(dataDir);
    await session.offer();
    assert.equal(session.install,0);
    assert.equal(fs.readFileSync(file,'utf8'),text);
  }
});

test('LAN reader retries failed expiry safely and delayed acknowledgements cannot consume a new ring',async t=>{
  const dataDir=directory(t);
  const file=path.join(dataDir,'lan-caller-events.json');
  const token='synthetic-buffer-only';
  fs.writeFileSync(path.join(dataDir,'lan-devices.json'),JSON.stringify({
    [crypto.createHash('sha256').update(token).digest('hex')]:{kind:'caller'},
  }));
  const previous=JSON.stringify({events:[ring(9,Date.now()-sixHours-1000)]});
  fs.writeFileSync(file,previous);
  let route;
  t.mock.method(require('node:http'),'createServer',handler=>{
    route=handler;
    return {on(){},listen(_port,_bind,ready){ready();}};
  });
  function request(url,body) {
    return new Promise(resolve=>{
      const req=Object.assign(Readable.from(body?[Buffer.from(JSON.stringify(body))]:[]),{
        socket:{remoteAddress:'127.0.0.1'},method:body?'POST':'GET',url,headers:{'x-lan-token':token},
      });
      route(req,{writeHead(){},end:data=>resolve(JSON.parse(data))});
    });
  }
  const original=fs.renameSync;
  const fail=t.mock.method(fs,'renameSync',(source,destination)=>{
    if(destination===file) throw new Error('simulated storage full');
    return original(source,destination);
  });
  const lan=createLanServer({dataDir});
  await lan.start();
  assert.equal((await request('/lan/caller/events')).error,'caller_buffer_unavailable');
  assert.equal(fs.readFileSync(file,'utf8'),previous);
  assert.equal(require('../src/lan-server').hasPendingCallerEvents(dataDir),true);
  fail.mock.restore();
  assert.deepEqual((await request('/lan/caller/events')).events,[]);
  assert.deepEqual(JSON.parse(fs.readFileSync(file,'utf8')).events,[]);
  const incoming={uuid:'synthetic-new',number:'000'};
  assert.equal((await request('/lan/caller/ring',incoming)).id,10);
  assert.equal((await request('/lan/caller/ring',incoming)).duplicate,true);
  lan.markSynced([9]);
  assert.deepEqual(createLanServer({dataDir}).pendingEvents().map(e=>e.id),[10]);
  assert.equal((await request('/lan/caller/events?after=9')).last_id,10);
  lan.markSynced([10]);
  assert.equal(lan.status().pending_events,0);
});

test('missing or malformed opt-in cannot start a transfer or consume cached bytes', async t => {
  const root = directory(t);
  for (const value of [undefined, null, 'false', 1, false]) {
    const session = agent(root);
    session.settings.set('autoUpdateEnabled', value);
    await session.offer();
    assert.equal(session.http, 0);
    assert.equal(session.install, 0);
  }
  const enabled = agent(root);
  enabled.slot = 1;
  await enabled.offer();
  assert.equal(enabled.http, 1);
  const restart = agent(root);
  restart.settings.delete('autoUpdateEnabled');
  await restart.offer();
  assert.equal(restart.install, 0);
  restart.toggle(true);
  await restart.offer();
  assert.equal(restart.http, 0);
  assert.equal(restart.install, 1);
});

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

test('LAN startup, draining connections and unknown listener state defer installation', async t => {
  const root = directory(t);
  const socket = new EventEmitter();
  let listening, drained;
  socket.listen = (port, host, cb) => { listening = cb; };
  socket.close = cb => { drained = cb; };
  t.mock.method(require('node:http'), 'createServer', () => socket);
  const lanServer = require('../src/lan-server').createLanServer({dataDir:root, log(){}});
  const starting = lanServer.start();
  const during = agent(root, {lanServer});
  await during.offer();
  assert.equal(during.install, 0);
  listening();
  await starting;
  const stopping = lanServer.stop();
  const closing = agent(root, {lanServer});
  await closing.offer();
  assert.equal(closing.install, 0);
  drained();
  await stopping;
  const unknown = agent(root, {lanServer:{status:()=>({})}});
  await unknown.offer();
  assert.equal(unknown.install, 0);
  const clear = agent(root, {lanServer});
  await clear.offer();
  assert.equal(clear.install, 1);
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
  assert.equal(session.http, 1);
  assert.equal(session.view().deferred, 'counter');
  assert.equal(session.install, 0);
  assert.equal(session.settings.get('autoUpdateEnabled'), false);
});
