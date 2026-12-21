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
const cookies=[{httpOnly:true,name:'example-session',value:'one',expirationDate:now/1000+7200}];
const context={config,origin,cookies};
const ids={company_id:'1',branch_id:'2',user_id:'3'};
const scope={...ids,device_id:'pc'};
const lease={scope,lease_id:1,token:'fixture',expires_at:new Date(now+3600000).toISOString(),
    allowed_actions:['order.hold'],chain:{signing_secret:'fixture'}};
const trusted={...ids,device_uid:'pc',lease,configCompanyId:'1'};
const heartbeat={positive:true,at_ms:now,local_core:{enabled:true,device_registered:true,company_id:'1',device_uid:'pc'}};
const html='<html><body>Saved counter</body></html>';
const page={...ids,origin,savedAt:new Date(now).toISOString(),hash:digest(html),assets:{}};
test('sealed grant fails closed for mismatched cookie, enrollment, origin, actor, disabled PC, rollback or expiry',()=>{
    const blob=seal(storage,context,trusted,heartbeat,page);
    assert.ok(restore(storage,context,blob));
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
    const ses={protocol:{handle:(scheme,h)=>{handle=h;}},cookies:{get:async()=>cookies},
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
