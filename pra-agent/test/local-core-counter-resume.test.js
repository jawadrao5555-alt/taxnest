'use strict';
const test=require('node:test');
const assert=require('node:assert/strict');
const fs=require('node:fs'), os=require('node:os'), path=require('node:path'), vm=require('node:vm');
const {createRequire}=require('node:module');
const {seal,restore,digest}=require('../src/local-core/counter-resume');
const {heartbeatAllowsCore}=require('../src/local-core/lifecycle');
const storage={isEncryptionAvailable:()=>true,encryptString:s=>Buffer.from(s),decryptString:b=>b.toString()};
const origin='https://counter.invalid', url=origin+'/pos/invoice/create', now=Date.now();
const config={companyId:'1',deviceUid:'pc',apiKey:'fixture',serverUrl:origin+'/api'};
const sessionBinding={name:'example-session',key:'b'.repeat(64)};
function refreshed(value, key=sessionBinding.key){
    const attrs={httpOnly:true,secure:true,domain:'counter.invalid',path:'/',expirationDate:now/1000+7200};
    return [{...attrs,name:sessionBinding.name,value:encodeURIComponent(value)},
        {...attrs,name:'tn_counter_proof',value:require('crypto').createHmac('sha256',key).update(value).digest('hex')}];
}
const cookies=refreshed('first+fixture==');
const context={config,origin,cookies};
const ids={company_id:'1',branch_id:'2',user_id:'3'};
const scope={...ids,device_id:'pc'};
const lease={scope,lease_id:1,token:'fixture',expires_at:new Date(now+3600000).toISOString(),
    allowed_actions:['order.hold'],chain:{signing_secret:'fixture'}};
const trusted={...ids,device_uid:'pc',lease,configCompanyId:'1',sessionBinding};
const heartbeat={positive:true,at_ms:now,local_core:{enabled:true,device_registered:true,company_id:'1',device_uid:'pc'}};
const html='<html><body>Saved counter</body></html>';
const page={...ids,origin,savedAt:new Date(now).toISOString(),hash:digest(html),assets:{}};
test('sealed grant fails closed for mismatched cookie, enrollment, origin, actor, disabled PC, rollback or expiry',()=>{
    const blob=seal(storage,context,trusted,heartbeat,page);
    assert.ok(restore(storage,context,blob));
    assert.ok(restore(storage,{...context,cookies:refreshed('second+fixture==')},blob));
    for(const invalid of [refreshed('different session','a'.repeat(64)),[cookies[0],refreshed('rotated')[1]],
        [...cookies,cookies[0]],[cookies[0]],cookies.map(c=>({...c,expirationDate:now/1000-1}))]){
        assert.equal(restore(storage,{...context,cookies:invalid},blob),null);
    }
    for(const other of [{cookies:[]},{cookies:[{...cookies[0],value:'two'}]},{origin:'https://other.invalid'},
        ...['deviceUid','companyId','apiKey','serverUrl'].map(k=>({config:{...config,[k]:'changed'}}))])
        assert.equal(restore(storage,{...context,...other},blob),null);
    for(const at of [now-1000,now+3600001]) assert.equal(restore(storage,context,blob,at),null);
    assert.equal(seal(storage,context,trusted,{...heartbeat,local_core_kill_switch:true},page),null);
    assert.equal(seal(storage,context,trusted,heartbeat,{...page,user_id:'4'}),null);
    assert.equal(seal({...storage,getSelectedStorageBackend:()=> 'basic_text'},context,trusted,heartbeat,page),null);
});

test('Desktop sale navigation restores only the bound screen without waiting for WAN', {timeout:3000}, async t=>{
    const dir=fs.mkdtempSync(path.join(os.tmpdir(),'counter-screen-'));
    t.after(()=>fs.rmSync(dir,{recursive:true,force:true}));
    fs.mkdirSync(path.join(dir,'pos-offline-snapshot'));
    const file=path.join(dir,'pos-offline-snapshot','page.html');
    fs.writeFileSync(file,html);
    const mod=require('module'), orig=mod._load;
    let offlineSnapshot;
    try {
        mod._load=function(name,...args){
            if(name==='electron')return {app:{getPath:()=>dir},net:{}};
            return orig.call(this,name,...args);
        };
        offlineSnapshot=require('../src/offline-snapshot');
    } finally {mod._load=orig;}
    const main=path.resolve(__dirname,'../main.js');
    const code=fs.readFileSync(main,'utf8');
    const fragment=code.slice(code.indexOf('const counterResume ='),code.indexOf('async function refreshTrustedPosScope'));
    let handle,network=0,opened=0;
    const ses={protocol:{handle:(scheme,h)=>{handle=h;}},cookies:{get:async()=>refreshed("second+fixture==")},
        fetch:()=>{network++;return new Promise(()=>{});}};
    const win={webContents:{session:ses}};
    const store=new Map([['config',config],['counterResume',seal(storage,context,trusted,heartbeat,page)]]);
    const ctx={offlineSnapshot,store,URL,safeStorage:storage,require:createRequire(main),
        getPosWindowRef:()=>win,withAppMeta:c=>c,getPosSettings:()=>({offlineMode:true}),
        trustedScopeGeneration:0,trustedPosScope:null,lastPositiveCoreHeartbeat:null,isQuitting:false,
        heartbeatAllowsCore,getLanSettings:()=>({enabled:false}),openLocalCoreRuntime:()=>opened++,
        currentCoreLanScope:()=>scope,coreLanDomain:()=>({snapshot:()=>({scope,bootstrap:{revision:1},catalog:{},
            settings:{allowed_actions:lease.allowed_actions,billing_scope:'both',permission_version:'v1',pra_reporting_enabled:true,
                session_identity:{user_id:'3',role:'pos_cashier'}}})})};
    vm.runInNewContext(fragment,ctx);
    offlineSnapshot.registerOfflineInterception(ses,origin,()=>true);
    const res=await handle(new Request(url));
    assert.match(await res.text(),/Saved counter/);
    assert.equal(ctx.trustedPosScope.webContents,win.webContents);
    assert.equal(opened,1);
    assert.equal(network,0);
    ctx.clearTrustedPosScope();
    assert.equal(store.has('counterResume'),false);
    assert.equal(ctx.trustedPosScope,null);
    store.set('counterResume',seal(storage,context,trusted,heartbeat,page));
    fs.writeFileSync(file,'replaced');
    ses.fetch=async()=>{throw Error('unreachable');};
    await assert.rejects(handle(new Request(url)),/unreachable/);
    assert.equal(opened,1);
});

test('new local work cannot cancel an uncertain batch backoff or start a second flight',async()=>{
    const code=fs.readFileSync(path.resolve(__dirname,'../main.js'),'utf8');
    const fragment=code.slice(code.indexOf('function scheduleCoreSync(delay)'),code.indexOf('function openLocalCoreRuntime'));
    let timer, clock=1, finish, count=0;
    const runtime={failures:0,client:{sync(){count++;return new Promise(resolve=>{finish=resolve;});}}};
    const ctx={updateHandoff:false,coreRuntime:runtime,coreTimer:null,trustedPosScope:null,Date:{now:()=>clock},
        setTimeout:(fn,delay)=>(timer={fn,delay}),clearTimeout:()=>{}};
    vm.runInNewContext(fragment,ctx);
    ctx.scheduleCoreSync(0);
    const flight=timer.fn();
    const first=timer;
    ctx.scheduleCoreSync(0);
    assert.equal(timer,first);
    finish({ok:false});
    await flight;
    assert.equal(timer.delay,30000);
    clock+=15000;
    ctx.scheduleCoreSync(0);
    assert.equal(timer.delay,15000);
    assert.equal(count,1);
    clock+=15000;
    const next=timer.fn();
    finish({ok:true});
    await next;
    assert.equal(count,2);
    assert.equal(runtime.failures,0);
    assert.equal(timer.delay,30000);
});

test('head office resume needs explicit grant and matching saved counter',()=>{
    const office={...trusted,branch_id:'0',lease:{...lease,head_office:true,scope:{...scope,branch_id:'0'}}};
    const saved={...page,branch_id:'0'};
    assert.ok(restore(storage,context,seal(storage,context,office,heartbeat,saved)));
    assert.ok(!seal(storage,context,office,heartbeat,page));
    office.lease.head_office=false;
    assert.ok(!seal(storage,context,office,heartbeat,saved));
});
