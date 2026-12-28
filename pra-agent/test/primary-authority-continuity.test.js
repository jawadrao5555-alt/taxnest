'use strict';
const test=require('node:test'),assert=require('node:assert/strict');
const fs=require('node:fs'),path=require('node:path'),os=require('node:os'),crypto=require('node:crypto');
const {counterAdmission}=require('../src/local-core/counter-admission');
const {renewCounter}=require('../src/local-core/counter-renewal');
const {EventStore}=require('../src/local-core/event-store');
const {CloudSyncClient}=require('../src/local-core/cloud-sync');
const {LocalCoreDomain}=require('../src/local-core/domain-engine');
const {seal,restore}=require('../src/local-core/counter-resume');
const now=Date.now(),origin='https://example.invalid';
const scope={company_id:'31',branch_id:'9',device_id:'unit',user_id:'81'};
const actions=['order.hold','order.settle'], request={...scope,action:'order.hold',pra_reporting_enabled:false};
const binding={name:'fixture',key:'f'.repeat(64)};
const lease=(id,ms)=>({lease_id:id,scope,token:'mock',expires_at:new Date(now+ms).toISOString(),allowed_actions:actions,
 chain:{signing_secret:Buffer.alloc(32,id).toString('base64url'),next_sequence:1,prev_hash:'0'.repeat(64)}});
const snapshot={scope,bootstrap:{revision:1},catalog:{},settings:{session_identity:{user_id:'81',role:'pos_admin'},
 permission_version:'1',allowed_actions:actions,billing_scope:'local',pra_reporting_enabled:false,
 counter_fence:{day:'2026-12-28',closed:false,requests:{},opens_ms:now-1,cutoff_ms:now+60000}}};
test('valid cache and matching fence only; expired, mismatched, closed or killed blocked',async()=>{
 const config={apiKey:'fictional',serverUrl:origin+'/api/agent',companyId:'31',deviceUid:'unit'};
 const heart={positive:true,at_ms:now,local_core:{company_id:'31',device_uid:'unit',enabled:true,device_registered:true}};
 const cookie={name:'fixture',value:'mock',httpOnly:true,domain:'example.invalid',path:'/',secure:true,expirationDate:now/1000+7200};
 const ctx={config,origin,cookies:[cookie,{...cookie,name:'tn_counter_proof',value:crypto.createHmac('sha256',binding.key).update(cookie.value).digest('hex')}]};
 const storage={isEncryptionAvailable:()=>true,encryptString:s=>Buffer.from(s),decryptString:b=>b.toString()};
 const page={...scope,origin,savedAt:new Date(now).toISOString(),hash:'model',assets:{}};
 const trusted={...scope,device_uid:'unit',sessionBinding:binding,lease:lease(1,3600000)};
 const sealed=seal(storage,ctx,trusted,heart,page,now);
 assert.ok(sealed);const grant=restore(storage,ctx,sealed,now+1).scope.lease;
 assert.equal(counterAdmission(scope,grant,snapshot,request,now+1).ready,true);
 assert.equal(restore(storage,ctx,sealed,now+3600000),null);
 assert.equal(restore(storage,{...ctx,cookies:[cookie]},sealed,now),null);
 assert.equal(counterAdmission(scope,grant,snapshot,request,now+3600000).ready,false);
 for(const fence of [{closed:true},{requests:{'2026-12-28':{}}},{cutoff_ms:now}]){
  const next=structuredClone(snapshot);Object.assign(next.settings.counter_fence,fence);
  assert.equal(counterAdmission(scope,grant,next,request,now).ready,false);
 }
 const main=path.resolve(__dirname,'../main.js'),src=fs.readFileSync(main,'utf8');
 const hook=src.slice(src.indexOf('offlineSnapshot.setCounterHooks('),src.indexOf('async function refreshTrustedPosScope'));
 const resume=async(live)=>{
   let hooks;
   const context={trustedScopeGeneration:0,store:new Map([['counterResume',sealed]]),trustedPosScope:null,
    offlineSnapshot:{setCounterHooks:h=>{hooks=h}},openLocalCoreRuntime:()=>{},lastPositiveCoreHeartbeat:live,
    heartbeatAllowsCore:require('../src/local-core/lifecycle').heartbeatAllowsCore,
    require:require('node:module').createRequire(main),coreLanDomain:()=>({snapshot:()=>snapshot}),
    primarySession:()=>({config,win}),counterResume:require('../src/local-core/counter-resume'),
    getLanSettings:()=>({}),safeStorage:storage,currentCoreLanScope:()=>scope,resumedPage:null,stopCoreRuntime:()=>{}};
   const win={webContents:{}};
   require('node:vm').runInNewContext(hook,context);
   return hooks.resume({cookies:{get:async()=>ctx.cookies}},origin,async()=>({fixture:true}));
 };
 assert.equal((await resume(null)).fixture,true);
 heart.local_core.kill_switch=true;assert.equal(await resume(heart),null);
 assert.equal(seal(storage,ctx,trusted,heart,page,now),null);
});
test('renewal transient retains still-valid only; explicit denial invalidates; past deadline no call',async()=>{
 for(const status of [401,403,419,422,503,'network','expired']){
  let calls=0,invalid=false;
  const current={lease:lease(1,status==='expired'?0:30000),sessionBinding:binding,device_uid:'unit',
   webContents:{session:{fetch:async()=>{calls++;if(status==='network')throw Error();return {status,ok:false}}}}};
  assert.equal(await renewCounter({current,runtime:{},origin,stillCurrent:()=>true,invalidate:()=>invalid=true,now:()=>now}),false);
  assert.equal(invalid,[401,403,419,422].includes(status));assert.equal(calls,status==='expired'?0:1);
 }
});
test('same encrypted primary journal across verified rotation, reconciliation, restart and actor revocation',async t=>{
 const dir=fs.mkdtempSync(path.join(os.tmpdir(),'fictional-core-'));
 t.after(()=>fs.rmSync(dir,{recursive:true,force:true}));
 const opts={dataDir:dir,encryptionKey:Buffer.alloc(32,12),now:()=>now};
 const open=()=>new EventStore(opts);
 let store=open();
 const start=a=>new LocalCoreDomain({...opts,eventStore:store,authorityScope:scope,authority:{...a,...a.chain,owner:true},allowAuthorityRotation:true});
 const old=lease(1,60000),next=lease(2,11*3600000);
 const domain=start(old), journal=domain.counterJournalRequest(scope,1).counter_journal;
 assert.ok(journal);
 assert.throws(()=>domain.importSnapshot({schema:'local-core.snapshot.v1',revision:1,scope,hash:'0'.repeat(64),
  payload:{settings:{counter_fence:{...snapshot.settings.counter_fence,journal:'different-journal'}}}}),{code:'snapshot_invalid'});
 assert.throws(()=>domain.counterJournalRequest({...scope,company_id:'32'},1),{code:'scope_mismatch'});
 assert.throws(()=>domain.counterJournalRequest({...scope,device_id:'other'},1),{code:'scope_lease_required'});
 assert.equal(domain.counterJournalRequest(scope,1).counter_journal,journal);
 const event={id:'fictional-0001',idempotency_key:'fixture-0001',scope,type:'caller.ring',at_ms:now,v:1,payload:{}};
 store.append(event);assert.equal(store.append(event).duplicate,true);
 const client=new CloudSyncClient({store,deviceUid:'unit',request:async()=>({ok:true,received_count:1,stored_count:1,duplicate_count:0,acknowledged_ids:[],rejected:[],results:[{event_id:event.id,status:'reconciliation-required'}]})});
 const result=await client.sync();assert.equal(result.ok,true);assert.equal(result.sent,0);assert.equal(result.pending,1);assert.equal(store.syncResult(event.id),null);
 assert.equal(store.outboxState(event.id).state,'queued');
 const current={...scope,lease:old,device_uid:'unit',sessionBinding:binding,webContents:{session:{fetch:async()=>({status:200,ok:true,json:async()=>({...scope,success:true,renewed_from:'1',desktop_resume:binding,lease:next})})}}};
 let captures=0;
 assert.equal(await renewCounter({current,runtime:{domain},origin,stillCurrent:()=>true,invalidate:()=>{},capture:()=>captures++,now:()=>now}),true);
 assert.equal(captures,1);assert.equal(domain.counterJournalRequest(scope,2).counter_journal,journal);
 assert.throws(()=>domain.counterJournalRequest(scope,1));
 domain.close();store.close();store=open();
 const again=start(next);assert.equal(again.counterJournalRequest(scope,2).counter_journal,journal);
 assert.deepEqual(store.pending(5).map(e=>e.id),[event.id]);
 assert.equal(store.outboxState(event.id).state,'queued');assert.equal(store.syncResult(event.id),null);
 again.revokeActorSession(scope);assert.throws(()=>again.counterJournalRequest(scope,2));
 again.close();store.close();
});
