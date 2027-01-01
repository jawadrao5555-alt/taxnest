'use strict';
// Synthetic first-party Agent main, preload and login paths. No sale document.
const test=require('node:test'), assert=require('node:assert/strict');
const fs=require('node:fs'),vm=require('node:vm'),{createRequire}=require('node:module');
const {createHash}=require('node:crypto');
const {heartbeatAllowsCore}=require('../src/local-core/lifecycle');
const {createCompanyConfigurator}=require('../src/company-configurator');
const {wireCompanyLogin}=require('../src/company-login-hook');
const main=__dirname+'/../main.js',src=fs.readFileSync(main,'utf8');
function part(a,b){const i=src.indexOf(a),j=src.indexOf(b,i);assert(i>=0&&j>i,a);return src.slice(i,j)}
const tick=()=>new Promise(r=>setImmediate(r));
function desk(){
 const origin='https://counter.invalid',sale=origin+'/pos/invoice/create',dashboard=origin+'/pos/dashboard';
 const cfg={serverUrl:origin+'/api/agent',companyId:'31',deviceUid:'unit',apiKey:'fixture'};
 const hash=s=>createHash('sha256').update(s).digest('hex');
 const runtime={companyId:'31',deviceUid:'unit',key:hash('31\nunit')+'|'+cfg.serverUrl+'|'+hash('fixture'),store:{status:()=>({enabled:true})}};
 const gate={local_core:{company_id:'31',device_uid:'unit',device_registered:true,enabled:true}};
 const scope={company_id:'31',user_id:'81',branch_id:'9',device_id:'unit'};
 const actions=['order.hold'],lease={scope,allowed_actions:actions,lease_id:9,token:'fixture',chain:{signing_secret:'fixture'},expires_at:new Date(Date.now()+3600000).toISOString()};
 const good={ok:true,status:200,json:async()=>({...scope,success:true,lease})};
 const events={},calls=[],f={cfg,runtime,gate,lease,good,sale,dashboard,configured:true,response:{status:503},offline:true};
 const session={async fetch(url,options){if(url===origin+'/pos/desktop/agent-pairing'){
   if(options.method==='POST')throw Error('unexpected pairing');
   return {ok:f.configured,json:async()=>({success:true,company_id:f.switching?'90':'31',company_name:'Synthetic',
     nonce:'a'.repeat(64),csrf_token:'synthetic',agent_enabled:!f.disabled,credential_digest:hash('fixture')})};
  }
  calls.push({url,options});if(f.response instanceof Error)throw f.response;return f.response}};
 const contents={session,getURL:()=>f.url,on:(name,fn)=>{events[name]=fn}};
 const win={webContents:contents,isDestroyed:()=>false};
 const store=new Map([['config',cfg]]);
 let snapshot=false;
 const c=vm.createContext({require:createRequire(main),URL,AbortSignal,console,store,withAppMeta:x=>x,
   heartbeatAllowsCore,trustedScopeGeneration:0,trustedPosScope:null,lastPositiveCoreHeartbeat:null,
   isQuitting:false,updateInProgress:false,coreRuntime:runtime,getDeviceUid:()=>cfg.deviceUid,
   getPosWindowRef:()=>win,getPosSettings:()=>({offlineMode:f.offline}),getLanSettings:()=>({}),
   stopCoreRuntime:()=>{c.coreRuntime=null;c.clearTrustedPosScope()},isSecondaryPosPrintSender:()=>false,
   autoConfigureAgent:createCompanyConfigurator({getConfig:()=>store.get('config'),
     saveConfig:()=>{f.saved=true},showMessageBox:async()=>{f.cancelled=true;return {response:0}},onConfigured:()=>{f.changed=true}}),
   scheduleCoreSync:()=>{if(c.trustedPosScope)snapshot=true},
   coreLanDomain:()=>snapshot&&({snapshot:()=>({scope,bootstrap:{revision:1},catalog:{},settings:{
     session_identity:{user_id:'81',role:'pos_admin'},permission_version:'1',allowed_actions:actions,
     billing_scope:'local',pra_reporting_enabled:false}})})});
 vm.runInContext([part('const counterResume =','offlineSnapshot.setCounterHooks'),
   part('async function refreshTrustedPosScope','// ── Offline KOT drain'),
   part('function openLocalCoreRuntime','function applyLocalCoreSetting'),
   part('function currentCoreLanScope','function waiterAuthorityForToken'),
   part('function ownedCoreDomain','ipcMain.handle'),
   part('function primaryAdmission',"ipcMain.handle('local-core-admission-v1'"),
   'this.login=({'+part('      onLoggedIn: async','      // Keep-alive')+'}).onLoggedIn'].join('\n'),c);
 wireCompanyLogin(win,origin,'pos',c.login);
 let api;
 vm.runInNewContext(fs.readFileSync(__dirname+'/../src/pos-preload.js','utf8'),{require:name=>{
   assert.equal(name,'electron');return {contextBridge:{exposeInMainWorld:(k,v)=>{api=v}},
     ipcRenderer:{invoke:async(k,q)=>{assert.equal(k,'local-core-admission-v1');return c.primaryAdmission({sender:contents},q)}}};
 }});
 return Object.assign(f,{c,contents,calls,store,
   async visit(url){f.url=url;events['did-navigate']({},url);events['did-finish-load']();await tick()},
   beat:()=>c.applyCoreHeartbeat(cfg,gate),
   ready:async (change={})=>(await api.localCore.admission({...scope,action:'order.hold',pra_reporting_enabled:false,...change})).ready});
}
for(const landing of ['sale','dashboard']) for(const failure of [502,503,504,'transport']){
 test(landing+' '+failure+' retains intent until registered sale heartbeat',async()=>{
  const d=desk();d.response=failure==='transport'?new Error('offline'):{status:failure};
  await d.visit(d[landing]);await d.visit(d.dashboard);d.response=d.good;
  d.beat();d.beat();await tick();assert.equal(d.calls.length,1);assert.equal(await d.ready(),false);
  await d.visit(d.sale);assert.equal(d.calls.length,1);d.beat();d.beat();await tick();
  assert.equal(d.calls.length,2);assert.equal(d.calls[1].url,'https://counter.invalid/pos/desktop/local-core-scope');
  assert.equal(d.calls[1].options.redirect,'manual');assert.equal(await d.ready(),true);
  for(const q of [{user_id:'1'},{branch_id:'2'},{company_id:'2'},{action:'order.settle'},{pra_reporting_enabled:true}])assert.equal(await d.ready(q),false);
  d.lease.expires_at=new Date(0).toISOString();assert.equal(await d.ready(),false);
  d.beat();await tick();assert.equal(d.calls.length,2);
 });
}
test('original screen needs no navigation',async()=>{
 const d=desk();await d.visit(d.sale);d.response=d.good;d.beat();await tick();assert.equal(await d.ready(),true);
});
test('a failed confirmation is not a pending login',async()=>{
 const d=desk();d.configured=false;await d.visit(d.sale);d.response=d.good;d.beat();await tick();assert.equal(d.calls.length,1);
});
test('first successful login and ordinary pulses do not issue another lease',async()=>{
 const d=desk();d.response=d.good;await d.visit(d.sale);d.beat();await tick();
 assert.equal(await d.ready(),true);assert.equal(d.calls.length,1);
});
test('three retries maximum',async()=>{
 const d=desk();await d.visit(d.sale);for(let i=0;i<9;i++){d.beat();await tick()}
 assert.equal(d.calls.length,4);assert.equal(await d.ready(),false);
});
for(const status of [401,403,419,422,429,500])test('terminal '+status,async()=>{
 const d=desk();d.response={status};await d.visit(d.sale);d.response=d.good;d.beat();await tick();assert.equal(d.calls.length,1);
 const r=desk();await r.visit(r.sale);r.response={status};r.beat();await tick();r.response=r.good;r.beat();await tick();
 assert.equal(r.calls.length,2);assert.equal(await r.ready(),false);
});
for(const [name,change] of Object.entries({
 logout:d=>d.c.clearTrustedPosScope(),kill:d=>d.gate.local_core.kill_switch=true,
 unregistered:d=>d.gate.local_core.device_registered=false,wrongCompany:d=>d.gate.local_core.company_id='1',
 changedKey:d=>d.store.set('config',{...d.cfg,apiKey:'changed'}),device:d=>d.c.getDeviceUid=()=>'new',
 selectedOff:d=>d.offline=false,full:d=>d.runtime.store.storageFull=true,readOnly:d=>d.runtime.store.readOnly=true,
 session:d=>d.contents.session={},quit:d=>d.c.isQuitting=true,update:d=>d.c.updateInProgress=true,
 foreign:d=>d.url='https://other.invalid/pos/invoice/create',other:d=>d.url=d.dashboard+'/nested',
 insecure:d=>d.url=d.sale.replace('https:','http:')
}))test('no recovery after '+name,async()=>{
 const d=desk();await d.visit(d.sale);change(d);d.response=d.good;d.beat();await tick();assert.equal(d.calls.length,1);assert.equal(d.c.trustedPosScope,null);
});
for(const [name,change] of Object.entries({
 expiry:d=>d.lease.expires_at=new Date(0).toISOString(),redirect:d=>d.good.redirected=true,
 wrongUser:d=>d.lease.scope={...d.lease.scope,user_id:'9'},wrongDevice:d=>d.lease.scope={...d.lease.scope,device_id:'else'},
 noProof:d=>d.lease.chain=null,latePage:d=>d.url=d.dashboard,lateLogout:d=>d.c.clearTrustedPosScope()
}))test('reject late or invalid result '+name,async()=>{
 const d=desk();await d.visit(d.sale);let finish;d.response=new Promise(r=>finish=r);d.beat();await tick();
 assert.equal(d.calls.length,2);change(d);finish(d.good);await tick();assert.equal(d.c.trustedPosScope,null);assert.equal(await d.ready(),false);
});

for(const flag of ['switching','disabled'])test('cancel '+flag+' cannot arm a retry',async()=>{
 const d=desk();d[flag]=true;await d.visit(d.sale);assert.equal(d.cancelled,true);
 d.response=d.good;d.beat();await tick();assert.equal(d.calls.length,1);assert.equal(d.c.trustedPosScope,null);
 assert.ok(!d.saved&&!d.changed);
});
test('stale or malformed responses never arm a new attempt',async()=>{
 for(const bad of [{status:503,redirected:true},{ok:true,json:async()=>{throw Error('malformed')}}]){
  const d=desk();d.response=bad;await d.visit(d.sale);d.response=d.good;d.beat();await tick();assert.equal(d.calls.length,1);
 }
});
test('positive heartbeat alone with no initial login cannot create authority',async()=>{
 const d=desk();d.url=d.sale;d.response=d.good;d.beat();await tick();
 assert.equal(d.calls.length,0);assert.equal(await d.ready(),false);
});

function coldDesk(){
 const d=desk(), c=d.c;
 Object.assign(c,{coreRuntime:null,secondaryCashier:null,path:require('node:path'),Buffer,
  app:{getPath:()=>'/fictional'},SafeStorageKeyProvider:class{},safeStorage:{},
  loadOrCreateCoreKey:()=>({key:Buffer.alloc(32,7),keyId:'fixture'}),
  recoverInterruptedRestore:()=>{},EventStore:class{constructor(){return d.runtime.store}},
  CloudSyncClient:class{},fs:{existsSync:()=>false},scheduleLocalKotDrain:()=>{},LOCAL_KOT_DRAIN_MS:1000,
  createBackup:()=>({backup_count:0,backup_bytes:0}),coreBackupTelemetry:{},coreStartupError:null,
  stopCoreRuntime:clear=>{c.coreRuntime=null;if(clear)c.clearTrustedPosScope()}});
 return d;
}
for(const landing of ['sale','dashboard'])for(const failure of [502,503,504,'offline']){
 test('cold '+landing+' transient '+failure+' survives first registered open',async()=>{
  const d=coldDesk();d.response=failure==='offline'?new Error('offline'):{status:failure};
  await d.visit(d[landing]);assert.equal(d.calls.length,1);
  assert.equal(d.beat().enabled,true);await tick();
  assert.equal(await d.ready(),false);
  if(landing==='dashboard'){assert.equal(d.calls.length,1);await d.visit(d.sale)}
  d.response=d.good;d.beat();d.beat();await tick();
  assert.equal(await d.ready(),true);
  assert.equal(d.calls.length,landing==='dashboard'?2:3);
  assert.equal(d.calls.at(-1).options.redirect,'manual');
  assert.equal(d.calls.at(-1).options.cache,'no-store');
  assert.equal(await d.ready({branch_id:'999'}),false);
  d.lease.expires_at=new Date(0).toISOString();
  assert.equal(await d.ready(),false);d.beat();await tick();
  assert.equal(d.calls.length,landing==='dashboard'?2:3);
 });
}
test('cold overlapping registered open does not duplicate in-flight scope',async()=>{
 const d=coldDesk();let finish;d.response=new Promise(r=>{finish=r});
 await d.visit(d.sale);d.beat();await tick();assert.equal(d.calls.length,1);
 finish({status:503});await tick();d.response=d.good;d.beat();await tick();
 assert.equal(d.calls.length,2);assert.equal(await d.ready(),true);
});
for(const [name,change] of Object.entries({
 kill:d=>d.gate.local_core.kill_switch=true,unregistered:d=>d.gate.local_core.device_registered=false,
 full:d=>d.runtime.store.storageFull=true,foreign:d=>d.url='https://else.invalid/pos/invoice/create',
 changedKey:d=>d.store.set('config',{...d.cfg,apiKey:'changed'}),differentSession:d=>d.contents.session={},
 changedDevice:d=>d.c.getDeviceUid=()=>'other',off:d=>d.offline=false,quit:d=>d.c.isQuitting=true
}))test('cold binding refused '+name,async()=>{
 const d=coldDesk();await d.visit(d.sale);change(d);d.response=d.good;
 d.beat();await tick();d.beat();await tick();
 assert.equal(d.calls.length,1);
 if(name==='off')assert.equal(d.c.primaryAdmission({sender:d.contents},{}).selected,false);
 else assert.equal(await d.ready(),false);
});
for(const status of [401,403,419,422,429,500])test('cold retry stops at '+status,async()=>{
 const d=coldDesk();await d.visit(d.sale);d.response={status};d.beat();await tick();
 d.response=d.good;d.beat();await tick();assert.equal(d.calls.length,2);assert.equal(await d.ready(),false);
});
test('cold repeated failure preserves bound of three retries',async()=>{
 const d=coldDesk();await d.visit(d.sale);for(let i=0;i<8;i++){d.beat();await tick()}
 assert.equal(d.calls.length,4);assert.equal(await d.ready(),false);
});

test('cold registration does not replace a pending successful scope or race a late logout',async()=>{
 for(const logout of [false,true]){
  const d=coldDesk();let finish;d.response=new Promise(r=>{finish=r});
  await d.visit(d.sale);d.beat();await tick();assert.equal(d.calls.length,1);
  if(logout)d.c.clearTrustedPosScope();finish(d.good);await tick();
  assert.equal(!!d.c.trustedPosScope,!logout);
 }
});

test('cold opening on another POS route retains normal startup and does not arm retries',async()=>{
 const d=coldDesk();await d.visit(d.dashboard+'/nested');d.beat();await tick();
 assert.equal(d.calls.length,2);d.response=d.good;await d.visit(d.sale);d.beat();await tick();
 assert.equal(d.calls.length,2);assert.equal(await d.ready(),false);
});
test('cold attempt cannot survive logout while waiting on the dashboard',async()=>{
 const d=coldDesk();await d.visit(d.dashboard);d.beat();await tick();d.c.clearTrustedPosScope();
 d.response=d.good;await d.visit(d.sale);d.beat();await tick();
 assert.equal(d.calls.length,1);assert.equal(await d.ready(),false);
});

// Real Open POS 1 IPC + existing-window path. No browser page or live data.
function reopenPrimary(d) {
 const win=d.c.getPosWindowRef(), ipc=new Map();
 const windowSource=fs.readFileSync(__dirname+'/../src/pos-window.js','utf8');
 function extract(start,end){
  const i=windowSource.indexOf(start), j=windowSource.indexOf(end,i);
  assert.ok(i>=0&&j>i);return windowSource.slice(i,j);
 }
 let focused=0;
 Object.assign(win,{isMinimized:()=>false,show(){},focus(){focused++},on(){}});
 Object.assign(d.contents,{executeJavaScript:async()=>true,loadURL(){assert.fail('must not reload')}});
 Object.assign(d.c,{process:{platform:'linux'},getMigratedAgentConfig:()=>d.cfg,posSlots:[{window:win}],
   lastResumeChecks:new WeakMap(),ipcMain:{handle:(k,f)=>ipc.set(k,f)}});
 vm.runInContext([extract('function runResumeCheck','// ─── Silent downloads'),
   extract('function openPosWindow','  const onKioskToggleCb')+'}',
   part('function openPos(slotNumber','// FBR POS window'),
   part("ipcMain.handle('open-pos-window'",'// Explicit owner/cashier click')].join('\n'),d.c);
 assert.equal(ipc.get('open-pos-window')({},1).ok,true);
 assert.equal(focused,1);
}
test('Open POS 1: registered heartbeat before first scope schedules inbound sync without waiting for another pulse',async()=>{
 const d=desk();d.beat();await tick();
 let finish;d.response=new Promise(resolve=>{finish=resolve});
 await d.visit(d.sale);reopenPrimary(d);
 assert.equal(await d.ready(),false);assert.equal(d.calls.length,1);
 finish(d.good);await tick();
 assert.equal(await d.ready(),true);assert.equal(d.calls.length,1);
 assert.equal(await d.ready({action:'order.settle'}),false);
 assert.equal(await d.ready({branch_id:'8'}),false);
});
test('Open POS 1: stalled initial confirmed scope has a deadline and uses only the next registered heartbeat',async()=>{
 const d=desk();d.beat();await tick();
 const controller=new AbortController();
 d.c.AbortSignal={timeout(ms){assert.equal(ms,15000);return controller.signal}};
 const request=d.contents.session.fetch;
 d.contents.session.fetch=async(url,options)=>{
  if(!url.endsWith('/local-core-scope')||d.calls.length)return request(url,options);
  d.calls.push({url,options});
  return new Promise((_,reject)=>options.signal?.addEventListener('abort',()=>reject(Error('timeout'))));
 };
 await d.visit(d.sale);reopenPrimary(d);
 assert.equal(d.calls.length,1);assert.equal(await d.ready(),false);
 assert.equal(d.calls[0].options.signal,controller.signal);
 controller.abort();await tick();d.response=d.good;
 assert.equal(d.calls.length,1);d.c.AbortSignal=AbortSignal;d.beat();await tick();
 assert.equal(d.calls.length,2);assert.equal(await d.ready(),true);
});

for(const stop of ['expired','denied','wrong-company','logout','read-only','unregistered']){
 test('Open POS 1 never repairs authority by focus: '+stop,async()=>{
  const d=desk();d.beat();await tick();
  let finish;d.response=new Promise(resolve=>{finish=resolve});
  await d.visit(d.sale);reopenPrimary(d);
  let result=d.good;
  if(stop==='expired')d.lease.expires_at=new Date(0).toISOString();
  if(stop==='denied')result={status:403};
  if(stop==='wrong-company')result={...d.good,json:async()=>({...await d.good.json(),company_id:'99'})};
  if(stop==='logout')await d.visit('https://counter.invalid/pos/logout');
  if(stop==='read-only')d.runtime.store.readOnly=true;
  if(stop==='unregistered'){d.gate.local_core.device_registered=false;d.beat()}
  finish(result);await tick();
  assert.equal(d.calls.length,1);assert.equal(await d.ready(),false);
  assert.equal(d.c.coreLanDomain(),false);
 });
}
test('Open POS 1 initial sync respects existing outbox retry floor',async()=>{
 const d=desk();d.beat();await tick();
 let delay;
 Object.assign(d.c,{coreTimer:null,Date:{now:()=>1000,parse:Date.parse},setTimeout:(_,ms)=>{delay=ms}});
 d.runtime.retryAt=46000;
 vm.runInContext(part('function scheduleCoreSync(delay)','function openLocalCoreRuntime'),d.c);
 d.response=d.good;await d.visit(d.sale);reopenPrimary(d);
 assert.equal(delay,45000);assert.equal(d.calls.length,1);assert.equal(await d.ready(),false);
});

// Complete the real scheduler cycle with an empty outbox and a synthetic
// snapshot response. Do not replace scheduleCoreSync with a readiness flag.
for (const branch of ['0','7']) for (const cash of [false,true]) {
 test('delayed dashboard authorization primes POS 1 once, branch '+branch+', cash='+cash,async t=>{
  const d=coldDesk(), c=d.c, scope=d.lease.scope;
  const dir=fs.mkdtempSync(require('node:path').join(require('node:os').tmpdir(),'primary-sync-'));
  t.after(()=>{
   c.coreRuntime?.domain?.close();c.coreRuntime?.store?.close?.();
   fs.rmSync(dir,{recursive:true,force:true});
  });
  scope.branch_id=branch;d.lease.head_office=branch==='0';
  if(cash)d.lease.allowed_actions.push('order.settle');
  d.lease.chain={next_sequence:1,prev_hash:'0'.repeat(64),signing_secret:Buffer.alloc(32,1).toString('base64url')};
  const {SnapshotSyncClient,canonicalJson}=require('../src/local-core/snapshot-sync');
  const timers=new Set(), posts=[];
  Object.assign(c,{fs,app:{getPath:()=>dir},coreTimer:null,SnapshotSyncClient,
   EventStore:require('../src/local-core/event-store').EventStore,
   LocalCoreDomain:require('../src/local-core/domain-engine').LocalCoreDomain,
   CloudSyncClient:require('../src/local-core/cloud-sync').CloudSyncClient,
   setTimeout(fn,ms){const timer={fn,ms};timers.add(timer);return timer},
   clearTimeout(timer){timers.delete(timer)},
   axios:{async post(url,query){
    posts.push(url);
    const data={schema:'local-core.snapshot.v1',revision:1,scope,payload:{
     catalog:{products:[{id:7}]},settings:{permission_version:'1',session_identity:{user_id:scope.user_id,role:'pos_admin'},
      allowed_actions:['order.hold','order.settle'],billing_scope:'local',pra_reporting_enabled:false,
      counter_fence:{day:'2026-12-31',requests:{},journal:query.counter_journal}}}};
    return {data:{...data,hash_algorithm:'sha256',hash:createHash('sha256').update(canonicalJson(data)).digest('hex')}};
   }}
  });
  vm.runInContext(part('function scheduleCoreSync(delay)','function openLocalCoreRuntime')+
    part('function coreLanDomain(','function coreLanInstance('),c);
  async function runNow(){
   assert.equal(timers.size,1);
   const [timer]=timers;assert.equal(timer.ms,0);timers.delete(timer);await timer.fn();await tick();
  }
  let finish;d.response=new Promise(resolve=>{finish=resolve});
  await d.visit(d.dashboard);d.beat();await runNow();
  assert.equal([...timers][0].ms,30000);
  finish(d.good);await tick();await d.visit(d.sale);reopenPrimary(d);
  assert.equal(await d.ready(),false);
  await runNow();
  assert.equal(await d.ready(),true);
  assert.equal(await d.ready({action:'order.settle'}),cash);
  assert.equal(await d.ready({company_id:'99'}),false);
  assert.equal(await d.ready({branch_id:branch==='0'?'7':'0'}),false);
  assert.equal(d.calls.length,1);
  assert.deepEqual(posts,[d.cfg.serverUrl+'/v2/snapshot']);
  assert.equal(c.coreRuntime.store.status().pending_count,0);
  assert.equal(timers.size,1);assert.equal([...timers][0].ms,30000);
 });
}

for (const reason of ['stale','future','overlong','redirected','unregistered','expired','storage','other-page','logout','busy','backoff']) {
 test('dashboard first sync guard: '+reason,async()=>{
  const d=desk(), c=d.c;d.beat();await tick();
  const delays=[], now=Date.now();
  Object.assign(c,{coreTimer:null,Date:{now:()=>now,parse:Date.parse},setTimeout:(_,ms)=>delays.push(ms)});
  vm.runInContext(part('function scheduleCoreSync(delay)','function openLocalCoreRuntime'),c);
  let finish;d.response=new Promise(resolve=>{finish=resolve});await d.visit(d.dashboard);
  if(reason==='stale') c.lastPositiveCoreHeartbeat.at_ms=now-121000;
  if(reason==='future') c.lastPositiveCoreHeartbeat.at_ms=now+60000;
  if(reason==='overlong') d.lease.expires_at=new Date(now+13*3600000).toISOString();
  if(reason==='unregistered') c.lastPositiveCoreHeartbeat.local_core.device_registered=false;
  if(reason==='expired') d.lease.expires_at=new Date(0).toISOString();
  if(reason==='storage') d.runtime.store.readOnly=true;
  if(reason==='other-page') d.url=d.dashboard+'/nested';
  if(reason==='logout') await d.visit('https://counter.invalid/pos/logout');
  if(reason==='busy') d.runtime.syncing=true;
  if(reason==='backoff') d.runtime.retryAt=now+47000;
  finish({...d.good,redirected:reason==='redirected'});await tick();
  assert.deepEqual(delays,reason==='backoff'?[47000]:[]);
  assert.equal(d.calls.length,1);
 });
}
