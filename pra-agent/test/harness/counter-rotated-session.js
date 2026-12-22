'use strict';
// Run two independent Electron processes with a disposable profile. This also
// accepts synthetic Laravel middleware response frames from the PHP harness.
const fs = require('fs'), path = require('path'), crypto = require('crypto');
const assert = require('assert/strict');
const origin = 'https://counter.invalid';
const url = origin + '/pos/invoice/create';
const hash = s => crypto.createHash('sha256').update(s).digest();
function fixture() {
    const binding = {name:'example-session', key:crypto.randomBytes(32).toString('hex')};
    const frames = ['first+fixture==','ordinary+fixture=='].map(value=>[
        {name:binding.name,value:encodeURIComponent(value)},
        {name:'tn_counter_proof',value:crypto.createHmac('sha256',binding.key).update(value).digest('hex')}
    ]);
    return [binding,frames];
}
module.exports = function run(root, frames=fixture()) {
    const electron = require('electron');
    const xvfb = process.env.XVFB_RUN || 'xvfb-run';
    const dir = path.join(root,'rotated-session');
    fs.mkdirSync(dir);
    for (const stage of ['enroll','restart']) {
        const args = [electron,__filename,'--no-sandbox','--disable-gpu','--disable-dev-shm-usage','--user-data-dir='+dir];
        const result = require('child_process').spawnSync(xvfb,['-a',...args],{
            timeout:30000,encoding:'utf8',input:JSON.stringify(stage==='enroll'?frames:null),
            env:{...process.env,COUNTER_STAGE:stage}
        });
        if (result.error || result.status || !result.stdout.includes('PASS '+stage))
            throw Error('Desktop '+stage+' failed: '+(result.error?.code || result.stderr.match(/COUNTER_FAILED \w+/)?.[0] || result.status));
        console.log('PASS '+stage+' Electron counter, persistent session and encrypted journal');
    }
};

async function launch() {
    const {app,BrowserWindow,ipcMain} = require('electron');
    const stage = process.env.COUNTER_STAGE;
    let step = 'start';
    try {
        const input = JSON.parse(fs.readFileSync(0,'utf8'));
        await app.whenReady();
        const dir = app.getPath('userData');
        const win = new BrowserWindow({show:false,webPreferences:{partition:'persist:pos',
            preload:path.resolve(__dirname,'../../src/pos-preload.js'),contextIsolation:true,sandbox:true}});
        const ses = win.webContents.session;
        const main = path.resolve(__dirname,'../../main.js');
        const source = fs.readFileSync(main,'utf8');
        const part = (from,to)=>source.slice(source.indexOf(from),source.indexOf(to,source.indexOf(from)));
        const config = {companyId:'1',deviceUid:'pc',apiKey:'fixture',serverUrl:origin+'/api'};
        const ids = {company_id:'1',branch_id:'2',user_id:'3'};
        const scope = {...ids,device_id:'pc'};
        const allowed_actions = ['order.hold','order.settle'];
        const authority = {lease_id:17,token:'fixture',signing_secret:'A'.repeat(43),next_sequence:1,
            prev_hash:'0'.repeat(64),scope,owner:true,allowed_actions};
        const {LocalCoreDomain} = require('../../src/local-core/domain');
        const open = ()=>new LocalCoreDomain({dataDir:path.join(dir,'journal'),encryptionKey:hash(dir),
            authorityScope:scope,authority});
        let domain = open();
        const store = new Map([['config',config]]);
        const grant = path.join(dir,'grant');
        // Synthetic storage adapter in place of Windows DPAPI.
        const key = hash('test-only:'+dir);
        const safeStorage = {isEncryptionAvailable:()=>true,encryptString(s){
            const iv = crypto.randomBytes(12), c = crypto.createCipheriv('aes-256-gcm',key,iv);
            return Buffer.concat([iv,c.update(s),c.final(),c.getAuthTag()]);
        },decryptString(b){
            const d = crypto.createDecipheriv('aes-256-gcm',key,b.subarray(0,12));
            d.setAuthTag(b.subarray(-16));
            return Buffer.concat([d.update(b.subarray(12,-16)),d.final()]).toString();
        }};
        const offlineSnapshot = require('../../src/offline-snapshot');
        let hooks;
        const ctx = {store,safeStorage,URL,ipcMain,require:require('module').createRequire(main),
            offlineSnapshot:{setCounterHooks(h){hooks=h;offlineSnapshot.setCounterHooks(h);}},
            getPosWindowRef:()=>win,withAppMeta:c=>c,getPosSettings:()=>({offlineMode:true}),
            trustedScopeGeneration:0,trustedPosScope:null,lastPositiveCoreHeartbeat:null,isQuitting:false,
            heartbeatAllowsCore:require('../../src/local-core/lifecycle').heartbeatAllowsCore,
            getLanSettings:()=>({enabled:false}),openLocalCoreRuntime(){},currentCoreLanScope:()=>scope,
            coreLanDomain:()=>domain,coreRuntime:{companyId:'1',deviceUid:'pc',store:domain.eventStore},
            isSecondaryPosPrintSender:()=>false,scheduleCoreSync:()=>new Promise(()=>{}),
            createSaleAcceptance:require('../../src/local-core/sale-acceptance').createSaleAcceptance};
        step = 'main';
        require('vm').runInNewContext([
            part('const counterResume =','async function refreshTrustedPosScope'),
            part('const acceptCoreSaleFromPos =','const acceptSecondarySale ='),
            part('function ownedCoreDomain(', "ipcMain.handle('local-core-command-v1'"),
            part('function primaryAdmission(', '  return acceptCoreSaleFromPos(event, input);')+
                '  return acceptCoreSaleFromPos(event, input);\n});'
        ].join('\n'),ctx);
        if (stage === 'enroll') {
            step = 'snapshot';
            const [sessionBinding,frames] = input;
            const now = Date.now();
            const setCookies = async frame=>{
                for (const {name,value} of frame) await ses.cookies.set({url,name,value,path:'/',
                    secure:true,httpOnly:true,expirationDate:now/1000+7200});
            };
            domain.importSnapshot({schema:'local-core.snapshot.v1',revision:1,scope,hash:hash('fixture').toString('hex'),
                payload:{catalog:{revision:1,products:[],ingredients:[],tables:[]},settings:{allowed_actions,
                    billing_scope:'both',permission_version:'1',pra_reporting_enabled:true,
                    session_identity:{user_id:'3',role:'pos_cashier'}}}});
            ctx.trustedPosScope = {...ids,device_uid:'pc',configCompanyId:'1',webContents:win.webContents,sessionBinding,
                lease:{scope,lease_id:17,token:'fixture',expires_at:new Date(now+3600000).toISOString(),
                    allowed_actions,chain:{signing_secret:authority.signing_secret}}};
            ctx.lastPositiveCoreHeartbeat = {positive:true,at_ms:now,local_core:{enabled:true,device_registered:true,
                company_id:'1',device_uid:'pc'}};
            const html = '<html><body><main>Cached counter</main></body></html>';
            fs.mkdirSync(path.join(dir,'pos-offline-snapshot'),{recursive:true});
            fs.writeFileSync(path.join(dir,'pos-offline-snapshot/page.html'),html);
            step = 'seal';
            await setCookies(frames[0]);
            await hooks.saved(ses,origin,{...ids,origin,savedAt:new Date(now).toISOString(),hash:hash(html).toString('hex'),assets:{}});
            fs.writeFileSync(grant,store.get('counterResume'));
            assert.ok(frames[0][0].value!==frames[1][0].value);
            await setCookies(frames[1]); // ordinary response, deliberately no reseal
            await ses.cookies.flushStore();
        } else {
            step = 'resume';
            assert.equal(input,null);
            store.set('counterResume',fs.readFileSync(grant,'utf8'));
            let attempts = 0;
            ses.fetch = ()=>{attempts++;return new Promise(()=>{});};
            offlineSnapshot.registerOfflineInterception(ses,origin,()=>true);
            await win.loadURL(url);
            step = 'page';
            assert.equal(await win.webContents.executeJavaScript("document.querySelector('main').textContent"),'Cached counter');
            const cash = {scope:ids,offline_uuid:'offline-uuid-00000001',occurred_at_ms:Date.now(),payment_method:'cash',
                provisional:false,pra_reporting_enabled:true,inventory_enabled:false,order_type:null,customer_credit:false,
                items:[{name:'Tea',quantity:2,unit_price:100,line_total:200}],local_first:true,business_date:'2026-09-01',
                totals:{subtotal:200,discount_amount:0,tax_amount:32,total_amount:232},discount_type:'percentage',discount_value:0};
            step = 'cash';
            const submit = ()=>win.webContents.executeJavaScript('window.nestposDesktop.acceptImmediateSale('+JSON.stringify(cash)+')');
            assert.equal((await submit()).status,'accepted_local');
            assert.equal((await submit()).status,'duplicate');
            assert.equal(attempts,0);
            step = 'journal';
            domain.close();
            domain = open();
            assert.equal(domain.eventStore.pending(10).length,1);
        }
        domain.close();
        console.log('PASS '+stage);
        app.exit(0);
    } catch (_) {
        console.error('COUNTER_FAILED '+step);
        app.exit(1);
    }
}
if (process.versions.electron && process.env.COUNTER_STAGE) launch();
