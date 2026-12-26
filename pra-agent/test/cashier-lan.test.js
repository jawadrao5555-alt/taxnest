'use strict';
const fs=require('fs'), path=require('path'), assert=require('node:assert/strict');
const {test}=require('node:test');
const {fork}=require('node:child_process');
const lan=require('../src/cashier-lan');
const {createLocalCoreLanTls}=require('../src/local-core/lan-tls');
const {loadOrCreateTlsIdentity}=require('../src/local-core/lan-tls-identity');

if (process.argv[2]==='satellite') {
  const vm=require('vm'), crypto=require('crypto');
  const origin='https://fictional.example';
  const config={deviceUid:'visitor',companyId:'1',apiKey:'fixture',serverUrl:origin+'/api'};
  const proof={name:'fixture-session',key:'b'.repeat(64)};
  const cookie={secure:true,httpOnly:true,path:'/',domain:'fictional.example',expirationDate:Date.now()/1000+7200};
  let branch, connected=false;
  const session={cookies:{get:async()=>[{...cookie,name:proof.name,value:'example'},
    {...cookie,name:'tn_counter_proof',value:crypto.createHmac('sha256',proof.key).update('example').digest('hex')}]},
    fetch:async (_,opt)=>{
      assert.equal(connected,true);
      assert.equal(opt.headers['X-NestPOS-Cashier'],'request');
      return {ok:true,json:async()=>({success:true,company_id:'1',user_id:'2',branch_id:branch,
        desktop_resume:proof,cashier_ticket:'one-use'})};
    }};
  const sender={session,mainFrame:{},getURL:()=>origin+'/pos/invoice/create'};
  const fixture=process.argv[3];
  const storage=lan.vault({
    get:()=>fs.existsSync(fixture)?fs.readFileSync(fixture,'utf8'):undefined,
    set:(_,value)=>fs.writeFileSync(fixture,value),delete:()=>fs.rmSync(fixture,{force:true})},
    {isEncryptionAvailable:()=>true,encryptString:s=>Buffer.from(s),decryptString:b=>b.toString()});
  const satellite=require('../src/cashier-client').cashierClient({storage,
    current:()=>({config,win:{webContents:sender}}),
    heartbeat:()=>connected?{positive:true,at_ms:Date.now(),local_core:{enabled:true,device_registered:true,
      company_id:'1',device_uid:'visitor'}}:null,
    capture:()=>satellite.cached(session,origin,{origin,company_id:'1',user_id:'2',branch_id:branch,
      hash:'fixture',assets:{},savedAt:new Date().toISOString()})});
  const main=fs.readFileSync(require.resolve('../main.js'),'utf8');
  const handlers={};
  const context={getPosSettings:()=>({cashierClient:true,offlineMode:true}),satellite,cashierLan:lan,URL,
    store:{get:()=>config},ipcMain:{handle:(k,v)=>{handlers[k]=v;}}};
  vm.runInNewContext(main.slice(main.indexOf('function cashierDispatch('),main.indexOf('const counterResume ='))+
    main.slice(main.indexOf('function primaryAdmission('),main.indexOf("ipcMain.handle('get-lan-settings'")),context);
  let sent;
  const window={addEventListener(){},dispatchEvent(){}};
  vm.runInNewContext(fs.readFileSync(require.resolve('../src/pos-print-preload.js'),'utf8'),{
    require:()=>({contextBridge:{exposeInMainWorld:(k,v)=>{window[k]=v;}},
      ipcRenderer:{invoke:async(k,v)=>{
        if(k==='local-core-command-v1') sent=v;
        return handlers[k]({sender,senderFrame:sender.mainFrame},v);
      }}})});
  vm.runInNewContext(fs.readFileSync(require.resolve('../../public/js/nestpos-local-core.js'),'utf8'),{
    window,document:{createElement:()=>({style:{},setAttribute(){}}),body:{appendChild(){}},documentElement:{setAttribute(){}},addEventListener(){}},CustomEvent:function(){},
    fetch:()=>new Promise(()=>{})});
  const blade=fs.readFileSync(path.resolve(__dirname,'../../resources/views/pos/universal.blade.php'),'utf8');
  function method(name) {
    const start=blade.search(new RegExp('^        (?:async )?'+name+'\\(','m'));
    assert.ok(start>=0);
    return blade.slice(start,blade.indexOf('\n        },',start)+11);
  }
  const pos=vm.runInNewContext('({'+['_counterTime','_localCoreHold','_localKotDocument','localHeldSaleSnapshot']
    .map(method).join('\n')+'})',{window});
  process.on('message',async ({code,action,input})=>{
    if(code || action==='recover') {
      connected=true;
      branch=input;
      if(code) satellite.configure(code);
      await satellite.refresh(session,origin);
      connected=false;
      process.send({ok:!!storage.read('client')?.key,hasLease:!!storage.read('client')?.lease});
    } else if(action==='punch') {
      Object.assign(pos,{_offlineCompanyId:'1',_localCoreUserId:'2',_localCoreBranchId:branch,
        _counterClock:{},_onlineOkByOrder:{},bizToday:input,holdAttemptUuid:'new-2',orderType:'dine_in',
        cart:[{item_id:1,item_type:'product',item_name:'Tea',unit_price:1,quantity:1,cart_uid:'line-1'}],
        selectedTable:{id:7},terminalId:3,taxRules:{cash:0},taxInclusive:false,taxAmount:0,subtotal:1,
        discountAmount:0,totalAmount:1,praEnabled:true,silentKotPrint:true,_localCoreInventoryEnabled:false,
        hasMixedService:()=>false,getItemDiscount:()=>0,loadKotAttention:()=>{},r2:v=>Math.round(v*100)/100});
      const result=await pos._localCoreHold();
      process.send({success:result.success,sent});
    } else if(action==='pay') {
      const poll = require('../../tests/Fixtures/cashier-held-interleave.cjs');
      const pay = async () => {
        const orders=await window.NestPosLocal.query('orders');
        const revisions=await window.NestPosLocal.query('revisions');
        assert.ok(orders.success && revisions.success);
        const row=window.NestPosLocal.offlineHeld.rowFromProjection(orders.data['new-2'],
          {revision:revisions.data['new-2']});
        const sale=pos.localHeldSaleSnapshot('new-2',row,'cash',1,'original-2','dine_in',1);
        sale.counter_reporting=true;
        const reply=await window.NestPosLocal.heldOrder.settleWithSale('new-2',sale,{total_cents:100},row.local_revision);
        return {success:reply.success,sent};
      };
      process.send(input?.cutLan ? await pay() : await poll(key => window.NestPosLocal.query(key), pay));
    } else if(action==='resume') {
      const ok=await satellite.cached(session,origin,null,async page=>page.hash==='fixture');
      if (ok && input) {
        const saved=storage.read('client').scope;
        Object.assign(pos,{_offlineCompanyId:saved.company_id,_localCoreUserId:saved.user_id,
          _localCoreBranchId:saved.branch_id,bizToday:input,_counterClock:{},_onlineOkByOrder:{},
          praEnabled:true,terminalId:3,r2:v=>Math.round(v*100)/100});
      }
      process.send({ok});
    } else if(action==='raw') process.send(await window.nestposDesktop.localCore.command(input));
    else if(action==='command') {
      const p=input.payload;
      const held=window.NestPosLocal.heldOrder;
      const response=input.type==='order.hold'?
        await held.hold(input.aggregate_id,p.order_snapshot,input.expected_revision,p.kot_document):
        await held.settleWithSale(input.aggregate_id,p.sale_snapshot,{},input.expected_revision);
      process.send(response);
    } else if(action==='query') process.send(await window.NestPosLocal.query(input.projection,input.id));
    else process.send(await window.nestposDesktop.localCore[action](input));
  });
} else for (const branch of ['0', '7']) for (const outage of ['none','hold','cash'])
test('Independent LAN PC, one journal on outlet ' + branch + (outage === 'none' ? '' : ' with primary unreachable after ' + outage + ' commit'), {timeout:20000},async () => {
  const cutLan = outage === 'cash';
  const { LocalCoreDomain } = require('../src/local-core/domain');
  let server, client;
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
    const lease = { scope, lease_id:2, permission_version:'v1', token:'synthetic-lease-value-00000000000000000000', head_office:branch === '0',
      allowed_actions:['order.hold','order.settle'], expires_at:new Date(Date.now()+600000).toISOString(),
      chain:{next_sequence:1,prev_hash:'0'.repeat(64),signing_secret:Buffer.alloc(32,2).toString('base64url')} };

    auth.expires_at=lease.expires_at;
    auth.chain={signing_secret:auth.signing_secret};
    const storage={read:k=>storage[k],save:(k,v)=>{storage[k]=v;}};
    let revokeFirst=false,online=true,redemptions=0,checks=0,dropPair=branch==='0';
    const session={fetch:async (_,opt)=>{
      if(!online) throw Error('WAN unavailable');
      if(opt.headers['X-NestPOS-Cashier']==='check') {
        checks++;
        if(revokeFirst) {
          if(opt.headers['X-NestPOS-Previous']==='2') return {ok:false,status:403};
          assert.equal(opt.headers['X-NestPOS-Previous'],'3');
          return {ok:true,json:async()=>({success:true,current_lease:3,
            shared_counter:{journal,role:'pos_cashier',billing_scope:'both',pra_reporting_enabled:true}})};
        }
        assert.equal(opt.headers['X-NestPOS-Previous'],'2');
        return {ok:true,json:async()=>({success:true,current_lease:lease.lease_id,
          shared_counter:{journal,role:'pos_cashier',billing_scope:'both',pra_reporting_enabled:true}})};
      }
      redemptions++;
      assert.equal(opt.headers['X-NestPOS-Cashier'],'redeem');
      if(opt.headers['X-NestPOS-Ticket']==='third-ticket') {
        return {ok:true,json:async()=>({success:true,client_uid:'third',lease:{...lease,lease_id:3,
          scope:{...scope,user_id:'3'},chain:{...lease.chain,signing_secret:Buffer.alloc(32,3).toString('base64url')}},
          shared_counter:{journal,role:'pos_cashier',billing_scope:'both',pra_reporting_enabled:true}})};
      }
      assert.equal(opt.headers['X-NestPOS-Ticket'],'one-use');
      return {ok:true,json:async()=>({success:true,client_uid:'visitor',lease,
        shared_counter:{journal,role:'pos_cashier',billing_scope:'both',pra_reporting_enabled:true}})};
    }};
    const context=()=>({runtime,primary,lease:auth,origin,session});
    let loseReply=false, beforeReply, stopping;
    const start=async port=>{
      const host=lan.host({storage,context,wake:()=>{}});
      const identity=loadOrCreateTlsIdentity({dataDir:root,protector:{protect:b=>b,unprotect:b=>b}});
      server=createLocalCoreLanTls({dataDir:root,identity,port,listenHost:'127.0.0.1',cashier:{route:async(...args)=>{
          const response=await host.route(...args);
          if(dropPair && args[1].action==='pair') {dropPair=false;throw Error('lost enrollment reply');}
          if(beforeReply && response.success) await beforeReply();
          if(loseReply && args[1].input?.type==='order.settle' && response.success) {
            loseReply=false;
            // Stop accepting connections after the durable commit, before any client acknowledgment.
            if (cutLan) stopping=server.stop();
            throw Error('original response lost');
          }
          return response;
        }},
        domainProvider:()=>domain,waiterAuthorityProvider:()=>null});
      const status=await server.start();
      return {host,identity,status};
    };
    const spawn=()=>fork(__filename,['satellite',path.join(root,'fixture')],{env:{...process.env,NODE_TEST_CONTEXT:''}});
    const call=(action,input,code)=>new Promise((resolve,reject)=>{
      const peer=client;
      const exited=()=>reject(Error('cashier client stopped'));
      peer.once('exit',exited);
      peer.once('message',value=>{peer.removeListener('exit',exited);resolve(value);});
      peer.send({action,input,code});
    });
    const {host,status,identity}=await start(0);
    const code=host.invite({...status,urls:['https://127.0.0.1:'+status.port]},identity.cert,'3');
    client=spawn();
    if(dropPair) {
      assert.deepEqual(await call('pair',branch,code),{ok:false,hasLease:false});
      assert.ok(host.paired());
      client.kill();
      client=spawn();
      assert.equal((await call('admission',{...scope,action:'order.hold',business_date:day,pra_reporting_enabled:true})).ready,false);
      online=false;
      assert.deepEqual(await call('recover',branch),{ok:false,hasLease:false});
      assert.equal(checks,0);
      online=true;
      assert.deepEqual(await call('recover',branch),{ok:true,hasLease:false});
      assert.equal(checks,1);
    } else assert.deepEqual(await call('pair',branch,code),{ok:true,hasLease:false});
    assert.equal(redemptions,1);
    const invite=drawer=>host.invite({...status,urls:['https://127.0.0.1:'+status.port]},identity.cert,drawer);
    assert.throws(()=>invite('3'));
    assert.throws(()=>invite('5'));
    const third = await lan.pair(lan.decode(invite('4')), {fetch:async()=>({ok:true,json:async()=>({
      success:true,desktop_resume:{},cashier_ticket:'third-ticket',company_id:'1',branch_id:branch,user_id:'3',
    })})}, origin, {deviceUid:'third',companyId:'1'});
    const thirdCall=(action,input)=>lan.request(third,action,input);
    assert.equal(redemptions,2);
    online=false;
    const api={command:data=>call('command',data),admission:data=>call('admission',data)};
    const request = { ...scope,action:'order.hold',business_date:day,pra_reporting_enabled:true };
    assert.equal((await api.admission(request)).ready,true);
    await assert.rejects(host.route('123456',{action:'admission',input:request}));
    await assert.rejects(host.route('a'.repeat(64),{action:'admission',input:request}));
    assert.equal((await call('query',{v:1,projection:'actors'})).ok,false);
    assert.equal((await api.admission({...request, user_id:'1'})).ready,false);
    assert.equal((await api.admission({...request, branch_id:'9'})).ready,false);
    const lines = [{line_id:'line-1',item_type:'product',product_id:'1',name:'Tea',quantity:1,
      unit_price_cents:100,has_recipe:false,tax_snapshot:{rate_basis_points:0,menu_rate_basis_points:0,exempt:false,inclusive:false},recipe_snapshot:[],deal_snapshot:[],direct_consumption_snapshot:[]}];
    const totals = {tax_inclusive:false,gross_subtotal_cents:100,item_discount_cents:0,subtotal_cents:100,discount_cents:0,total_cents:100,tax_cents:0};
    const holdDoc = { idempotency_key:'second-hold',terminal_id:3,order_id:'new-2',business_date:day,order_type:'dine_in',table_id:'7',lines,totals };
    const hold = {v:1,type:'order.hold',id:'second-hold',aggregate_id:'new-2',expected_revision:0,
      payload:{order_snapshot:holdDoc,kot_document:{kind:'kot',order_id:'new-2',lines:[{line_id:'line-1',name:'Tea',quantity:1}]}}};
    assert.equal((await api.command({...hold,payload:{order_snapshot:{...holdDoc,terminal_id:9}}})).success,false);

    // An independent primary request arrives before the remote commit ACK.
    let signal,release;
    const committed=new Promise(resolve=>{signal=resolve;});
    const barrier=new Promise(resolve=>{release=resolve;});
    beforeReply=async()=>{
      signal();
      await barrier;
      if (outage === 'hold') {
        stopping=server.stop();
        throw Error('Hold response lost');
      }
    };
    const pending=call('punch',day);
    await Promise.race([committed,pending.then(()=>{throw Error('Missing commit barrier');})]);
    try {
      assert.throws(()=>domain.execute({...hold,scope:primary,at_ms:Date.now(),id:'first-race',aggregate_id:'other',
        payload:{order_snapshot:{...holdDoc,order_id:'other'}}}),e=>e.code==='already_claimed');
    } finally {beforeReply=null;release();}
    const result=await pending;
    if (outage === 'hold') {
      assert.ok(stopping);
      await stopping;
      assert.equal(result.success,false);
      assert.equal((await api.admission(request)).ready,false);
      assert.equal((await call('raw',result.sent)).success,false);
      assert.equal(domain.eventStore.pending(10).length,1);
      assert.equal(Object.keys(domain.snapshot().print_queue).length,1);
      client.kill();
      domain.close();
      runtime.domain=domain=open();
      runtime.store=domain.eventStore;
      await start(status.port);
      client=spawn();
      assert.equal((await call('resume',day)).ok,true);
      const recovered=await call('query',{v:1,projection:'orders',id:'new-2'});
      assert.equal(recovered.data.status,'open');
      assert.equal(recovered.data.order_id,'new-2');
      assert.equal(Object.keys(domain.snapshot().sales).length,0);
    } else assert.equal(result.success,true,JSON.stringify(result));
    assert.equal((await call('raw',result.sent)).duplicate,true);
    assert.equal(Object.keys(domain.snapshot().print_queue).length,1);
    assert.deepEqual((await thirdCall('query',{v:1,projection:'orders'})).data,{});
    assert.equal((await thirdCall('command',result.sent)).success,false);
    const cash = {v:1,type:'order.settle',id:'second-pay',aggregate_id:'new-2',expected_revision:1,
      payload:{sale_snapshot:{order_id:'new-2',business_date:day,offline_uuid:'original-2',items:lines.map(line=>({...line,deal_snapshot:null})),totals,scope,terminal_id:3,pra_reporting_enabled:true,counter_reporting:true,payment_method:'cash',payment:{terminal_id:3,method:'card'}}}};
    assert.equal((await call('raw',cash)).success,false);
    cash.payload.sale_snapshot.payment.method = 'cash';
    for (const bad of [{terminal_id:4,payment:{terminal_id:4,method:'cash'}}, {counter_reporting:false},
      {scope:primary}, {pra_reporting_enabled:false}, {online_payment_confirmed:true}, {payment_method:'card'}]) {
      assert.equal((await api.command({...cash,payload:{sale_snapshot:{...cash.payload.sale_snapshot,...bad}}})).success,false);
    }
    assert.equal(domain.eventStore.pending(10).length,1);

    // Simulate a dropped ACK at the client boundary. No response is
    // delivered to the renderer before both processes restart.
    // One background poll straddles the only granted modification to
    // this cashier's open order. A lost cash reply must invalidate the pair.
    const readList=projection=>call('query',{v:1,projection});
    const before=await readList('orders');
    assert.equal(before.data['new-2'].status,'open');
    assert.match(before.sequence,/^[a-f0-9]{64}$/);
    assert.equal((await readList('revisions')).sequence,before.sequence);
    assert.equal((await readList('tables')).sequence,undefined);
    assert.equal((await call('raw',{...hold,type:'order.line.add'})).success,false);
    loseReply=true;
    const lost=await call('pay',{cutLan});
    assert.equal(lost.success,false);
    assert.equal(loseReply,false);
    if (cutLan) {
      assert.ok(stopping);
      await stopping;
      const blocked=await api.admission(request);
      assert.equal(blocked.selected,true);
      assert.equal(blocked.ready,false);
      assert.equal((await readList('orders')).success,false);
      assert.equal((await api.command(hold)).success,false);
      assert.equal((await call('raw',lost.sent)).success,false);
      assert.equal((await call('raw',result.sent)).success,false);
      assert.equal(domain.eventStore.pending(10).length,2);
      assert.equal(Object.keys(domain.snapshot().print_queue).length,1);
    }
    const after=cutLan ? null : await readList('revisions');
    if (!cutLan) {
      assert.equal(after.data['new-2'],2);
      assert.notEqual(before.sequence,after.sequence);
      const fresh=await readList('orders');
      assert.equal(fresh.sequence,after.sequence);
      assert.equal(fresh.data['new-2'].status,'settled');
      assert.equal((await readList('revisions')).sequence,fresh.sequence);
    }
    assert.equal(Object.keys(domain.snapshot().sales).length,1);
    client.kill();
    await server.stop();
    domain.close();
    runtime.domain=domain=open();
    runtime.store=domain.eventStore;
    const restarted=await start(status.port);
    client=spawn();
    assert.equal((await call("resume")).ok,true);
    const statusAfter=await api.admission({...request,summary:true});
    assert.equal(statusAfter.summary.recent.length,1);
    assert.equal(statusAfter.summary.recent[0].ref,'L-NEW2');
    assert.equal(statusAfter.summary.recent[0].amount,1);
    assert.equal(statusAfter.summary.recent[0].sync,'pending');
    assert.equal(statusAfter.summary.pending,2);
    assert.equal(statusAfter.summary.queued,1);
    const original=await call('query',{v:1,projection:'orders',id:'new-2'});
    assert.equal(original.success,true);
    assert.equal(original.sequence,undefined);
    const restored=await readList('revisions');
    assert.equal(restored.data['new-2'],2);
    assert.notEqual(restored.sequence,before.sequence);
    if (after) assert.equal(restored.sequence,after.sequence);
    assert.equal((await readList('orders')).sequence,restored.sequence);
    assert.equal(original.data.order_id,'new-2');
    assert.equal(original.data.status,'settled');
    assert.equal(original.data.sale_snapshot.offline_uuid,'original-2');
    assert.equal((await call('raw',lost.sent)).duplicate,true);
    assert.equal((await call('raw',result.sent)).duplicate,true);
    assert.equal(Object.keys(domain.snapshot().print_queue).length,1);
    assert.equal(Object.keys(domain.snapshot().sales).length,1);
    assert.deepEqual(domain.eventStore.pending(10).map(e=>[e.scope.user_id,e.lease_chain.lease_id,e.lease_chain.sequence]),
      [['2',2,1],['2',2,2]]);
    // Both encrypted grants survive restart. A second drawer can now claim
    // the released table but cannot see or settle the prior cashier's bill.
    assert.equal((await thirdCall('command',lost.sent)).success,false);
    const next={...hold,id:'third-hold',aggregate_id:'new-3',payload:{
      order_snapshot:{...holdDoc,idempotency_key:'third-hold',order_id:'new-3',terminal_id:4},
      kot_document:{...hold.payload.kot_document,order_id:'new-3'}}};
    assert.equal((await thirdCall('command',next)).success,true);
    assert.equal((await thirdCall('command',next)).duplicate,true);
    assert.deepEqual(Object.keys((await thirdCall('query',{v:1,projection:'orders'})).data),['new-3']);
    const sameView=await readList('orders');
    assert.equal(sameView.sequence,restored.sequence);
    assert.deepEqual(Object.keys(sameView.data),['new-2']);
    const thirdPay={...cash,id:'third-pay',aggregate_id:'new-3',payload:{sale_snapshot:{
      ...cash.payload.sale_snapshot,scope:third.scope,terminal_id:4,payment:{terminal_id:4,method:'cash'},
      order_id:'new-3',offline_uuid:'original-3'}}};
    assert.equal((await call('raw',thirdPay)).success,false);
    const expiry=auth.expires_at;
    auth.expires_at=new Date(0).toISOString();
    assert.equal((await api.admission(request)).ready,false);
    auth.expires_at=expiry;
    assert.equal((await api.admission(request)).ready,true);
    // A remote denial for drawer 3 leaves drawer 4's existing hold live.
    // Preserve both pending chains and do not repeat the first payment.
    const beforeCheck=checks;
    online=true;
    revokeFirst=true;
    await restarted.host.check();
    assert.equal(checks,beforeCheck+2);
    online=false;
    assert.equal((await api.admission(request)).ready,false);
    assert.equal((await call('raw',cash)).success,false);
    assert.equal(Object.keys(domain.snapshot().sales).length,1);
    assert.equal((await thirdCall('command',thirdPay)).success,true);
    assert.equal((await thirdCall('command',thirdPay)).duplicate,true);
    assert.deepEqual(domain.eventStore.pending(10).map(e=>[e.scope.user_id,e.lease_chain.lease_id,e.lease_chain.sequence]),
      [['2',2,1],['2',2,2],['3',3,1],['3',3,2]]);
    assert.equal(Object.keys(domain.snapshot().print_queue).length,2);
    restarted.host.revoke();
    assert.equal((await thirdCall('command',thirdPay)).success,false);
    assert.equal((await readList('orders')).success,false);
    assert.equal((await readList('revisions')).sequence,undefined);
    assert.equal((await api.admission(request)).ready,false);
    assert.equal((await call('raw',cash)).success,false);
    assert.equal(Object.keys(domain.snapshot().sales).length,2);
  } finally {
    client?.kill();
    await server?.stop();
    domain.close();
    fs.rmSync(root,{recursive:true,force:true});
  }
});
