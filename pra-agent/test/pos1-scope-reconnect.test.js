'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const {createHash} = require('node:crypto');
const {heartbeatAllowsCore} = require('../src/local-core/lifecycle');
const source = fs.readFileSync(__dirname+'/../main.js','utf8');
const blade = fs.readFileSync(__dirname+'/../../resources/views/pos/universal.blade.php','utf8');
function part(start,end) {
  const i = source.indexOf(start), j = source.indexOf(end,i);
  assert.ok(i>=0 && j>i,start);
  return source.slice(i,j);
}
const tick = () => new Promise(resolve=>setImmediate(resolve));
function fixture() {
  const origin='https://shop.invalid', scope={company_id:'12',branch_id:'7',user_id:'42',device_id:'pc'};
  const config={companyId:'12',deviceUid:'pc',apiKey:'fixture',serverUrl:origin};
  const heartbeat={local_core:{enabled:true,device_registered:true,company_id:'12',device_uid:'pc'}};
  const allowed_actions=['order.hold','order.settle'];
  const lease={scope,allowed_actions,lease_id:10,token:'fixture',chain:{signing_secret:'fixture'},
    expires_at:new Date(Date.now()+3600000).toISOString()};
  const good={ok:true,status:200,json:async()=>({...scope,success:true,lease})};
  const hash=x=>createHash('sha256').update(x).digest('hex');
  const runtime={companyId:'12',deviceUid:'pc',store:{status:()=>({enabled:true})},
    key:hash('12\npc')+'|'+origin+'|'+hash('fixture')};
  const view={url:origin+'/pos/invoice/create',getURL:()=>view.url,session:{}};
  const win={webContents:view,isDestroyed:()=>false};
  const settings={offlineMode:true};
  let calls=0, reads=0, response=good, synced=false;
  view.session.fetch=async url=>{
    calls++;
    assert.equal(url,origin+'/pos/desktop/local-core-scope');
    if (response instanceof Error) throw response;
    return response;
  };
  const ctx=vm.createContext({require:require('node:module').createRequire(__dirname+'/../main.js'),
    URL,AbortSignal,console,heartbeatAllowsCore,coreRuntime:runtime,config,heartbeat,origin,view,
    trustedScopeGeneration:0,trustedPosScope:null,lastPositiveCoreHeartbeat:null,isQuitting:false,
    updateHandoff:false,store:new Map([['config',config]]),withAppMeta:c=>c,getPosSettings:()=>settings,
    getLanSettings:()=>({}),getPosWindowRef:()=>win,getDeviceUid:()=>'pc',isSecondaryPosPrintSender:()=>false,
    stopCoreRuntime:()=>{ctx.coreRuntime=null;ctx.clearTrustedPosScope();},
    scheduleCoreSync:()=>{if(ctx.trustedPosScope) synced=true;},
    coreLanDomain:()=>synced && ({snapshot:()=>({scope,bootstrap:{revision:1},catalog:{},
      settings:{session_identity:{user_id:'42',role:'pos_cashier'},permission_version:'1',allowed_actions,
        billing_scope:'both',pra_reporting_enabled:true}})})});
  vm.runInContext([
    part('const counterResume =','offlineSnapshot.setCounterHooks'),
    part('async function refreshTrustedPosScope','// ── Offline KOT drain'),
    part('function openLocalCoreRuntime','function applyLocalCoreSetting'),
    part('function currentCoreLanScope','function waiterAuthorityForToken'),
    part('function ownedCoreDomain','ipcMain.handle'),
    part('function primaryAdmission',"ipcMain.handle('local-core-admission-v1'"),
  ].join('\n'),ctx);
  const methods=['openTablePicker','loadTableStatus','_counterAdmission','tableStatusErrorMessage'].map(name=>{
    const i=blade.search(new RegExp('^        (?:async )?'+name+'[(]','m'));
    assert.ok(i>=0);
    return blade.slice(i,blade.indexOf('\n        },',i)+11);
  });
  const window={nestposDesktop:{localCore:{admission:req=>ctx.primaryAdmission({sender:view},req)}},
    NestPosLocal:{query:async key=>{reads++;return {success:true,data:key==='catalog'?{tables:[{id:1}]}:{}};}}};
  const pos=vm.runInNewContext('({'+methods.join('\n')+'})',{window,document:{}});
  Object.assign(pos,{_offlineCompanyId:12,_localCoreBranchId:7,_localCoreUserId:42,praEnabled:true,
    offlineAllowed:true,_tableRequestSerial:0,showToast:s=>{pos.toast=s;}});
  return {ctx,view,config,settings,pos,lease,good,heartbeat,runtime,counts:()=>[calls,reads],
    respond:r=>{response=r;},login:()=>ctx.refreshTrustedPosScope(view.session,origin),
    beat:()=>ctx.applyCoreHeartbeat(config,heartbeat)};
}
for(const failure of [new Error('offline'),{status:503}]) test('POS 1 picker recovers after missed login scope '+(failure.status||'transport'),async()=>{
  const f=fixture();
  f.respond(failure); await f.login();
  await f.pos.openTablePicker();
  assert.match(f.pos.toast,/Shop PC unavailable/);
  assert.match(f.pos.tableStatusErrorMessage(),/POS 1 not ready/);
  assert.deepEqual(f.counts(),[1,0]);
  f.respond(f.good);
  f.beat(); f.beat(); await tick();
  await f.pos.openTablePicker();
  assert.deepEqual(f.counts(),[2,3]);
  assert.equal(f.pos.tableFloors[0].tables[0].id,1);
  f.respond(new Error('WAN down'));
  await f.pos.openTablePicker();
  assert.deepEqual(f.counts(),[2,6]);
});
test('no automatic recovery from denial, expiry, logout, unknown registration, or foreign navigation',async()=>{
  for(const status of [401,403,419,422,200]) {
    const f=fixture(); f.respond({status}); await f.login(); f.beat(); await tick();
    await f.pos.openTablePicker(); assert.deepEqual(f.counts(),[1,0]);
  }
  for(const change of [f=>f.ctx.clearTrustedPosScope(),f=>f.view.url='https://other.invalid/pos/invoice/create',
    f=>f.heartbeat.local_core={},f=>f.heartbeat.local_core.kill_switch=true,f=>f.settings.offlineMode=false]) {
    const f=fixture(); f.respond({status:503}); await f.login(); change(f); f.beat(); await tick();
    assert.deepEqual(f.counts(),[1,0]);
  }
  const f=fixture();f.lease.expires_at=new Date(0).toISOString();await f.login();f.beat();await tick();
  await f.pos.openTablePicker();assert.deepEqual(f.counts(),[1,0]);
});
test('a late recovery response cannot undo logout or an explicit denial',async()=>{
  for(const logout of [true,false]) {
    const f=fixture(); f.respond({status:502}); await f.login();
    let release;
    f.respond(new Promise(resolve=>{release=resolve;})); f.beat();
    assert.deepEqual(f.counts(),[2,0]);
    if(logout) f.ctx.clearTrustedPosScope();
    else {f.respond({status:403});await f.login();}
    release(f.good); await tick(); f.beat(); await tick();
    assert.equal(f.ctx.trustedPosScope,null);
  }
});
test('retry is bounded and stops on revoked scope, credential change or redirected login',async()=>{
  const f=fixture(); f.respond({status:504}); await f.login();
  for(let i=0;i<6;i++) { f.beat(); await tick(); }
  assert.deepEqual(f.counts(),[4,0]);
  for(const response of [{status:403},{status:422},{status:302,redirected:true}]) {
    const d=fixture();d.respond(new Error('offline'));await d.login();
    d.respond(response);d.beat();await tick();d.respond(d.good);d.beat();await tick();
    await d.pos.openTablePicker();assert.deepEqual(d.counts(),[2,0]);
  }
  const changed=fixture();changed.respond(new Error('offline'));await changed.login();
  changed.ctx.store.set('config',{...changed.config,apiKey:'different'});
  changed.beat();await tick();assert.deepEqual(changed.counts(),[1,0]);
});
test('a failed refresh with an existing grant never starts a fresh login on heartbeat',async()=>{
  const f=fixture();await f.login();f.beat();await tick();
  f.respond(new Error('offline'));await f.login();f.beat();await tick();
  await f.pos.openTablePicker();assert.deepEqual(f.counts(),[2,3]);
  f.lease.expires_at=new Date(0).toISOString();
  f.respond(f.good);f.beat();await tick();await f.pos.openTablePicker();
  assert.equal(f.pos.counterReady,false);assert.deepEqual(f.counts(),[2,3]);
});
