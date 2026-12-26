'use strict';
// Synthetic stdin fixture only. Use actual cashier Hold and settlement builders,
// a fresh encrypted journal and the production sync serializer. No network.
const fs=require('node:fs'), vm=require('node:vm'), crypto=require('node:crypto');
const assert=require('node:assert/strict');
const {LocalCoreDomain}=require('../../pra-agent/src/local-core/domain');
const {CloudSyncClient}=require('../../pra-agent/src/local-core/cloud-sync');
const remote=process.argv.includes('--lan');
const exchange=remote||process.argv.includes('--close');
const input=exchange ? require('node:readline').createInterface({input:process.stdin})[Symbol.asyncIterator]() : null;
async function start(){
const {parts=[],voidAll=false,offlineClose=false,drawers=[],correct=false,reduceBy=1,noted=false,initial=1,extra=1,lease,products,day,customer,repeat,inclusiveRepeat}=JSON.parse(
    exchange ? (await input.next()).value : fs.readFileSync(0,'utf8'));
const {scope}=lease;
const dataDir=fs.mkdtempSync(require('node:path').join(require('node:os').tmpdir(),'pos-replay-'));
const options={dataDir,encryptionKey:crypto.randomBytes(32),authorityScope:scope,
    authority:{...lease.chain,scope,owner:true,allowed_actions:lease.allowed_actions,lease_id:lease.lease_id,token:lease.token}};
let domain=new LocalCoreDomain(options);
const blade=fs.readFileSync('resources/views/pos/universal.blade.php','utf8');
function method(name){
    const start=blade.search(new RegExp('^        (?:async )?'+name+'\\(','m'));
    assert.ok(start>=0);
    return blade.slice(start,blade.indexOf('\n        },',start)+11);
}
const ctx={document:{createElement:()=>({style:{},setAttribute(){}}),body:{appendChild(){}},documentElement:{setAttribute(){}},addEventListener(){}},window:{nestposDesktop:{localCore:{version:1,query:async q=>({ok:true,data:domain.snapshot()[q.projection][q.id]}),command(wire){
    const result=domain.execute({...JSON.parse(JSON.stringify(wire)),v:1,scope,at_ms:Date.now()});
    return Promise.resolve({...result,ok:true,success:true});
}}},addEventListener(){},dispatchEvent(){}},CustomEvent:function(){},console};
let server,clientScope=scope,selectClient;
async function attachSatellite(){
    const {host,pair,decode,request}=require('../../pra-agent/src/cashier-lan');
    const {createLocalCoreLanTls}=require('../../pra-agent/src/local-core/lan-tls');
    const {makeCertificate}=require('../../pra-agent/src/local-core/lan-tls-certificate');
    const exchangeMessage=async data=>{
        process.stdout.write(JSON.stringify(data)+'\n');
        return JSON.parse((await input.next()).value);
    };
    const original=domain.counterJournalRequest(scope,lease.lease_id);
    const initial=await exchangeMessage(original);
    domain.importSnapshot(initial);
    const origin='https://fixture.invalid';
    let online=true;
    const session={fetch:async (url,{headers})=>{
        assert.equal(online,true);
        assert.equal(url,origin+'/pos/desktop/local-core-scope');
        const data=await exchangeMessage({headers});
        return {ok:true,json:async()=>data};
    }};
    let saved;
    const runtime={get domain(){return domain;},get store(){return domain.eventStore;},
        companyId:scope.company_id,deviceUid:scope.device_id};
    const cashier=host({context:()=>({runtime,primary:scope,lease,session,origin}),
        storage:{read:()=>saved,save:(_,r)=>{saved=r;}},wake(){}});
    const identity=makeCertificate();
    server=createLocalCoreLanTls({identity,port:0,dataDir,listenHost:'127.0.0.1',cashier,
        domainProvider:()=>domain,waiterAuthorityProvider:()=>null});
    const status=await server.start();
    const clients=[];
    for (const [index,uid] of (drawers.length ? ['visitor','visitor2'] : ['visitor']).entries()) {
        const code=cashier.invite({...status,urls:['https://127.0.0.1:'+status.port]},identity.cert,String(drawers[index]??''));
        clients.push(await pair(decode(code),session,origin,{deviceUid:uid,companyId:scope.company_id}));
    }
    online=false;
    selectClient=index=>{
        const record=clients[index];
        clientScope=record.scope;
        const bridge=ctx.window.nestposDesktop.localCore;
        bridge.command=wire=>request(record,'command',wire);
        bridge.query=query=>request(record,'query',query);
    };
    selectClient(0);
}
async function replay(){
    const slips=[];
    const drain=()=>require('../../pra-agent/src/local-kot').drainLocalKotQueue(domain,{scope,deviceId:scope.device_id,
        printHtml:async html=>{slips.push(html);return {success:true};}});
    const fence=repeat ? {counter_fence:{journal:domain.counterJournalRequest(scope,lease.lease_id).counter_journal,
        day,closed:false,append_extra_note:noted,restaurant:true,requests:{}},allowed_actions:lease.allowed_actions,
        session_identity:{user_id:scope.user_id,role:'pos_cashier'},print:{kot_printer:'Kitchen',silent_print_enabled:true}} : {};
    const primaryBridge={...ctx.window.nestposDesktop.localCore};
    if(remote) await attachSatellite();
    else if (parts.length || voidAll) {
        process.stdout.write(JSON.stringify(domain.counterJournalRequest(scope,lease.lease_id))+'\n');
        const initialSnapshot=JSON.parse((await input.next()).value);
        domain.importSnapshot(initialSnapshot);
        if (parts.length) assert.deepEqual(domain.snapshot().recipes[products[0].id],parts);
        if (voidAll) assert.equal(domain.snapshot().settings.counter_fence.kitchen_void,true);
    } else domain.importSnapshot({schema:'local-core.snapshot.v1',scope,revision:1,hash:'a'.repeat(64),payload:{
        catalog:{products,ingredients:products,tables:[]},orders:{},sales:{},tables:{},recipes:{},customers:customer?{[customer.id]:customer}:{},
        stock:Object.fromEntries(products.map(p=>[p.id,20])),cash_days:{},staff_sessions:{},settings:{pra_reporting_enabled:false,...fence},
    }});
    vm.runInNewContext(fs.readFileSync('public/js/nestpos-local-core.js','utf8'),ctx);
    const pos=vm.runInNewContext('({'+['_counterDeliveryHold','_counterTime','_localCoreHold','_localKotDocument','localHeldSaleSnapshot'].map(method).join('\n')+'})',ctx);
    Object.assign(pos,{_offlineCompanyId:scope.company_id,_localCoreBranchId:scope.branch_id,_localCoreUserId:clientScope.user_id,
        _counterClock:{},_onlineOkByOrder:{},bizToday:day,holdAttemptUuid:crypto.randomUUID(),orderType:'takeaway',
        cart:products.map(p=>({item_id:p.id,item_type:'product',item_name:p.name,unit_price:p.price,quantity:1,
            cart_uid:crypto.randomUUID(),is_tax_exempt:p.is_tax_exempt})),
        taxRules:{cash:16},taxInclusive:true,taxAmount:18.62,subtotal:300,discountAmount:30,discountValue:30,
        discountType:'amount',totalAmount:270,silentKotPrint:true,_localCoreInventoryEnabled:true,
        hasMixedService:()=>false,getItemDiscount:()=>0,loadKotAttention:()=>{},r2:v=>Math.round(v*100)/100});
    if (repeat) Object.assign(pos,{cart:inclusiveRepeat?pos.cart.slice(0,1):pos.cart.slice(1),
        taxRules:{cash:inclusiveRepeat?16:0},taxInclusive:inclusiveRepeat,taxAmount:inclusiveRepeat?20.83:0,
        subtotal:inclusiveRepeat?151:150,discountAmount:0,discountValue:0,totalAmount:inclusiveRepeat?151:150});
    if (parts.length) Object.assign(pos.cart[0],{has_recipe:true,recipe_snapshot:parts});
    if (correct) {
        const original=pos.cart[0];
        for (const field of ['promotion_quote','promotion_snapshot','counter_offer','held_offer_policy','replacement_product_id']) {
            pos.cart[0]={...original,[field]:{valid_before_ms:Date.now()-1}};
            assert.equal((await pos._localCoreHold()).success,false);
            assert.equal(domain.localPrintJobs().length,0);
        }
        pos.cart[0]=original;
    }
    if (noted) pos.cart[0].special_notes='No nuts';
    if (initial>=2) {
        pos.cart[0].quantity=initial;
        pos.subtotal=pos.totalAmount=initial*(inclusiveRepeat?151:150);
        pos.taxAmount=inclusiveRepeat?Math.round(pos.subtotal*1600/116)/100:0;
    }
    if (customer) Object.assign(pos,{orderType:'delivery',isRestaurantMode:true,offlineAllowed:true,selectedCustomer:customer,
        selectedDeliveryAddress:customer.address,orderCustomerName:customer.name,orderCustomerPhone:customer.phone});
    if (remote && drawers.length) {
        pos.terminalId=drawers[0];
        const first=await pos._localCoreHold();
        assert.ok(first?.success);
        await drain();
        const api=ctx.window.NestPosLocal;
        const original=first.order.id;
        const row=api.offlineHeld.rowFromProjection((await api.query('orders')).data[original],{revision:1});
        const sale=pos.localHeldSaleSnapshot(original,row,'cash',270,crypto.randomUUID(),'takeaway',270);
        sale.counter_reporting=false;
        assert.ok((await api.heldOrder.settleWithSale(original,sale,{business_date:day,total_cents:27000,tax_cents:1862,
            discount_cents:3000,payment:{method:'cash',cash_received:270,terminal_id:drawers[0]}},1)).success);
        domain.close();
        domain=new LocalCoreDomain(options);
        selectClient(1);
        assert.equal((await api.query('orders')).data[original],undefined);
        pos._localCoreUserId=clientScope.user_id;
        pos.holdAttemptUuid=crypto.randomUUID();
        pos.terminalId=drawers[1];
        for(const item of pos.cart) item.cart_uid=crypto.randomUUID();
    }
    if (parts.length) {
        for (const change of [{version:parts[0].version+1},{quantity:0.25}]) {
            pos.cart[0].recipe_snapshot=[{...parts[0],...change},...parts.slice(1)];
            await assert.rejects(()=>pos._localCoreHold(),e=>e.code==='recipe_conflict');
            assert.equal(domain.eventStore.pending(10).length,0);
            assert.equal(domain.snapshot().stock[parts[0].stock_id],20);
        }
        pos.cart[0].recipe_snapshot=parts;
    }
    const held=await pos._localCoreHold();
    assert.ok(held?.success);
    if(remote) {await drain();assert.equal(slips.length,drawers.length||1);}
    domain.close();
    domain=new LocalCoreDomain(options);
    const id=held.order.id;
    if (!customer) {
        const api=ctx.window.NestPosLocal;
        const main=fs.readFileSync('pra-agent/main.js','utf8');
        let query, legacy=false;
        const ipc={getPosSettings:()=>({}),sharedRestaurant:()=>null,currentCoreLanScope:()=>scope,
            POS_CORE_PROJECTIONS:new Set(['orders']),ipcMain:{handle:(_,fn)=>{query=fn;}},
            ownedCoreDomain:()=>legacy ? {canRepeatLine:domain.canRepeatLine.bind(domain),snapshot(){
                const state=domain.snapshot();
                delete state.settings.counter_fence.append_extra_note;
                return state;
            }} : domain};
        vm.runInNewContext(main.slice(main.indexOf("ipcMain.handle('local-core-query-v1'"),
            main.indexOf("ipcMain.handle('cashier-lan-settings'")),ipc);
        const read=()=>api.offlineHeld.rowFromProjection(query({}, {v:1,projection:'orders',id}).data,
            {revision:domain.snapshot().revisions[id]});
        const kept = initial - reduceBy;
        const correctionTax = Math.round(15100*kept*16/116);
        const permission = initial === 2 ? 'can_reduce_pair' : 'can_reduce_partial';
        if (voidAll) {
            assert.equal(read().can_void_kot,false);
            await drain();
            const card=read();
            assert.equal(card.can_void_kot,true,JSON.stringify(lease.allowed_actions));
            card.voidReason='Customer withdrew';
            const handler=vm.runInNewContext('({'+method('voidCounterOrder')+'})',ctx);
            const ui={canOrderCancel:true,_counterAdmission:async()=>true,showToast(){},_mergeLocalCoreHeldOrders:async()=>{}};
            const local=ctx.window.nestposDesktop.localCore;
            const send=local.command;
            // Use the production primary command IPC as well as its query handler.
            let invoke;
            // Execute in the same Node realm as the domain. The command validator
            // rejects foreign Object prototypes, including those from a VM sandbox.
            const bindings={...ipc,ipcMain:{handle:(_,fn)=>{invoke=fn;}},scheduleCoreSync(){}};
            delete bindings.POS_CORE_PROJECTIONS;
            vm.compileFunction(main.slice(main.indexOf('const POS_CORE_COMMANDS ='),main.indexOf('function sharedRestaurant(event)'))+
                main.slice(main.indexOf("ipcMain.handle('local-core-command-v1'"),main.indexOf("ipcMain.handle('local-core-query-v1'")),
                Object.keys(bindings))(...Object.values(bindings));
            const dispatch=async wire=>invoke({},JSON.parse(JSON.stringify(wire)));
            const run=async row=>handler.voidCounterOrder.call(ui,row);
            ctx.window.confirm=()=>false;
            await run(card);
            assert.equal(domain.snapshot().revisions[id],1);
            ctx.window.confirm=q=>q.includes('ZERO prepared portions');
            const lost=async row=>{
                let sent;
                let receipt;
                local.command=async wire=>{sent=wire;receipt=await dispatch(wire);throw Error('lost ACK');};
                await run(row);
                local.command=send;
                assert.ok(sent);
                assert.equal(receipt?.success,true,receipt?.error);
                domain.close();
                domain=new LocalCoreDomain(options);
                const replayed=await dispatch(sent);
                assert.equal(replayed.result?.duplicate,true,JSON.stringify(replayed));
                assert.equal((await dispatch({...sent,payload:{...sent.payload,prepared_quantity:1}})).error,'idempotency_conflict');
            };
            const command={v:1,type:'order.line.correct',scope,at_ms:Date.now(),aggregate_id:id,
                expected_revision:1,id:'bad-stop',payload:{business_date:day,repeat_line_id:card.items[0].id,
                    reduce_by:initial,confirmed_unprepared:true,prepared_quantity:0,void_reason:card.voidReason}};
            for(const patch of [{prepared_quantity:1},{void_reason:''},{replacement_product_id:1},{promotion_quote:{}}])
                assert.throws(()=>domain.execute({...command,payload:{...command.payload,...patch}}));
            // A scheduled offer activated after Hold cannot reprice this kitchen line.
            const scheduled=domain.snapshot();
            scheduled.catalog.offer_starts=[{product_id:products[0].id,at_ms:Date.now()-1}];
            assert.throws(()=>domain._project(scheduled,command),e=>e.code==='repeat_unavailable');
            assert.equal(scheduled.revisions[id],1);
            assert.equal(Object.keys(scheduled.print_queue).length,1);
            await lost(card);
            const pending=read();
            assert.ok(pending.void_ticket);
            const blocked=vm.runInNewContext('({'+['payHeldOrder','payHeldOrderDirect','recallOrder'].map(method).join('\n')+'})',ctx);
            blocked.heldOrders=[pending];
            await blocked.payHeldOrder(id);
            assert.equal(blocked.showPayModal,undefined);
            assert.equal(await blocked.payHeldOrderDirect(id,'cash',302),false);
            blocked.recallOrder(pending);
            assert.equal(blocked.cart,undefined);
            assert.equal(pending.kitchen_pending,true);
            assert.equal(pending.can_confirm_void,false);
            assert.equal(pending.items[0].quantity,initial);
            const finish={...command,type:'order.cancel',expected_revision:2,payload:{business_date:day,
                void_ticket:pending.void_ticket,kitchen_received:true,prepared_quantity:0}};
            assert.throws(()=>domain.execute(finish),e=>e.code==='void_pending');
            assert.throws(()=>domain.execute({...finish,type:'order.settle'}),e=>e.code==='void_pending');
            await drain();
            await drain();
            assert.equal(slips.length,2);
            assert.ok(slips[1].includes('VOID - CANCEL ALL'));
            assert.throws(()=>domain.execute({...finish,scope:{...scope,user_id:'9999'}}));
            for(const patch of [{prepared_quantity:1},{kitchen_received:false},{void_ticket:'another'}])
                assert.throws(()=>domain.execute({...finish,payload:{...finish.payload,...patch}}));
            assert.equal(read().kitchen_pending,false);
            assert.equal(read().can_confirm_void,true);
            await lost(read());
            await drain();
            assert.equal(slips.length,2);
            assert.equal(domain.snapshot().orders[id].status,'cancelled');
            assert.equal(Object.keys(domain.snapshot().sales).length,0);
        } else if (correct) {
            assert.equal(read()[permission],false,'unprinted original must stay locked');
            await drain();
            const card = read();
            assert.equal(card[permission],true,JSON.stringify({actions:lease.allowed_actions,line:card.items[0]}));
            const original = domain.snapshot().print_queue['kot:'+id];
            const correction = {v:1,type:'order.line.correct',scope,at_ms:Date.now(),aggregate_id:id,
                expected_revision:1,id:'bad-correction',payload:{business_date:day,repeat_line_id:card.items[0].id,reduce_by:1}};
            const pairStock = () => {
                const state=domain.snapshot();
                if (!parts.length) return state.stock[products[0].id];
                for (const part of parts) assert.equal(state.stock[part.stock_id],20-part.quantity*initial);
                return state.stock[products[0].id];
            };
            assert.equal(pairStock(),parts.length?20:20-initial);
            assert.throws(()=>domain.execute({...correction,type:'order.cancel',payload:{business_date:day}}),
                e=>e.code===(scope.branch_id==='0'?'permission_denied':'kot_lines_immutable'));
            assert.throws(()=>domain.execute(correction),e=>e.code==='correction_unavailable');
            correction.payload.confirmed_unprepared=true;
            for (const reduce_by of [0, -1, 1.5, '1', initial, initial+1]) {
                assert.throws(()=>domain.execute({...correction,payload:{...correction.payload,reduce_by}}),e=>e.code==='correction_unavailable');
            }
            assert.throws(()=>domain.execute({...correction,scope:{...scope,user_id:'9999'}}));
            for (const patch of [{price:1},{replacement_product_id:123},{promotion_quote:{}},{promotion_snapshot:{}}])
                assert.throws(()=>domain.execute({...correction,payload:{...correction.payload,...patch}}));
            assert.equal(pairStock(),parts.length?20:20-initial);
            assert.equal(Object.keys(domain.snapshot().print_queue).length,1);
            const handler=vm.runInNewContext('({'+method('reduceCounterPair')+'})',ctx);
            const ui={_counterAdmission:async()=>true,showToast(){},_mergeLocalCoreHeldOrders:async()=>{}};
            if (initial>2) {
                assert.ok(blade.includes('x-model.number="order.reduceBy"'));
                ctx.window.confirm=()=>true;
                for (const reduceBy of [undefined,0,1.2,initial]) await handler.reduceCounterPair.call(ui,{...card,reduceBy});
                assert.equal(domain.snapshot().revisions[id],1);
                card.reduceBy=reduceBy;
            }
            ctx.window.confirm=()=>false;
            assert.ok(blade.includes('@click.stop="reduceCounterPair(order)"'));
            await handler.reduceCounterPair.call(ui,card);
            assert.equal(domain.snapshot().revisions[id],1);
            ctx.window.confirm=message=>message.includes('Cancel '+reduceBy+' of '+initial) && message.includes('keep '+kept);
            const local=ctx.window.nestposDesktop.localCore;
            const send=local.command;
            let sent;
            local.command=async wire=>{sent=wire;await send(wire);throw Error('lost correction ACK');};
            await handler.reduceCounterPair.call(ui,card);
            local.command=send;
            assert.equal(domain.snapshot().revisions[id],2);
            domain.close();
            domain=new LocalCoreDomain(options);
            assert.equal((await send(sent)).duplicate,true);
            if (initial>2) {
                assert.throws(()=>domain.execute({...correction,id:sent.id}),e=>e.code==='idempotency_conflict');
            }
            assert.equal(pairStock(),parts.length?20:20-initial);
            assert.equal(Object.keys(domain.snapshot().sales).length,0);
            assert.throws(()=>domain.execute(correction),e=>e.code==='revision_conflict');
            assert.equal(read()[permission],false);
            assert.equal(read().kitchen_pending,true);
            assert.equal(read().items[0].quantity,kept);
            assert.deepEqual(domain.snapshot().print_queue['kot:'+id],original);
            assert.throws(()=>domain.execute({...correction,type:'order.settle',id:'early-payment',expected_revision:2,
                payload:{business_date:day}}),e=>e.code==='correction_pending');
            await drain();
            await drain();
            assert.equal(slips.length,2);
            assert.ok(slips[1].includes('CORRECTION - CANCEL '+reduceBy+' OF '+initial+' - KEEP '+kept));
            assert.ok(!slips[0].includes('CORRECTION'));
            assert.deepEqual(Object.values(domain.snapshot().print_queue).map(job=>job.document.lines[0].quantity),[initial,reduceBy]);
            if (noted) assert.ok(slips.every(s=>s.includes('No nuts')));
            assert.equal(domain.snapshot().orders[id].totals.total_cents,15100*kept);
            assert.equal(pairStock(),parts.length?20:20-initial,'printing alone never releases stock');
            assert.equal(Object.keys(domain.snapshot().sales).length,0);
            domain.close();
            domain=new LocalCoreDomain(options);
            await drain();
            assert.equal(slips.length,2);
        } else if (repeat) {
            await drain();
            assert.equal(domain.canRepeatLine(id,scope),true);
            const beforeAddition=domain.snapshot();
            const handler=vm.runInNewContext('({'+method('repeatCounterLine')+'})',ctx);
            const card=read();
            if (noted) {
                assert.equal(card.can_repeat_note,true);
                legacy=true;
                assert.equal(read().can_repeat_note,false);
                legacy=false;
                assert.equal((await api.heldOrder.repeatLine(card,extra,'x'.repeat(80))).success,false);
                assert.throws(()=>domain.execute({v:1,id:'replace-note',type:'order.line.add',aggregate_id:id,
                    scope,expected_revision:1,at_ms:Date.now(),payload:{business_date:day,
                    repeat_line_id:card.items[0].id,addition_note:'Less salt'}}),e=>e.code==='repeat_unavailable');
                assert.equal(domain.snapshot().revisions[id],1);
            }
            card.extraNote='Less salt';
            const ui={_counterAdmission:async()=>true,showToast(){},_mergeLocalCoreHeldOrders:async()=>{}};
            await handler.repeatCounterLine.call(ui,card,extra);
            assert.equal(domain.snapshot().revisions[id],1,'plain add cannot drop typed kitchen instructions');
            assert.equal(card.extraNote,'Less salt');
            if (extra===2) assert.equal(card.can_repeat_pair,true);
            const click='repeatCounterLine(order, '+extra+', order.extraNote)';
            assert.ok(blade.includes('@click.stop="'+click+'"'));
            await vm.runInNewContext(click,{order:card,repeatCounterLine:handler.repeatCounterLine.bind(ui)});
            assert.equal(domain.snapshot().revisions[id],2);
            assert.equal(domain.snapshot().orders[id].lines[1].quantity,extra);
            domain.close();
            domain=new LocalCoreDomain(options);
            await drain();
            // Return the original lines and the post-restart revision on separate
            // IPC reads, just as a background poll spanning the add can observe.
            const board=vm.runInNewContext('({'+method('loadHeldOrders')+method('_mergeLocalCoreHeldOrders')+'})',ctx);
            const bridge=ctx.window.nestposDesktop.localCore;
            const originalQuery=bridge.query;
            ctx.window.TXT={held_local_shop_pc:'Shop PC'};
            board.heldOrders=[{id:'cloud'}];
            board._clampHeldCursor=()=>{};
            const answer=(state,key)=>({success:true,data:state[key],sequence:state.sequence});
            let reads=0;
            bridge.query=async q=>answer(++reads===1 ? beforeAddition : domain.snapshot(),q.projection);
            await board._mergeLocalCoreHeldOrders();
            const current=()=>board.heldOrders.find(row=>row.id===id);
            assert.equal(current()?.items.length,2,'never attach revision two to the original ticket');
            assert.equal(current().local_revision,2);
            assert.equal(reads,4,'retry the pair once');
            let release;
            bridge.query=async q=>q.projection==='orders' ? answer(beforeAddition,'orders') :
                new Promise(resolve=>{release=()=>resolve(answer(beforeAddition,'revisions'));});
            const slow=board._mergeLocalCoreHeldOrders();
            await new Promise(resolve=>setImmediate(resolve));
            bridge.query=async q=>answer(domain.snapshot(),q.projection);
            await board._mergeLocalCoreHeldOrders();
            release();
            await slow;
            assert.equal(current().local_revision,2,'late poll must not replace a newer revision');
            bridge.query=async q=>q.projection==='orders' ? answer(domain.snapshot(),'orders') :
                {success:false,error:'trusted_scope_unavailable'};
            await board._mergeLocalCoreHeldOrders();
            assert.equal(current(),undefined,'denied revision read must leave no selectable local hold');
            assert.equal(board.heldOrders[0].id,'cloud');
            bridge.query=async q=>answer(domain.snapshot(),q.projection);
            await board._mergeLocalCoreHeldOrders();
            assert.equal(current().local_revision,2);
            board._counterAdmission=async()=>false;
            bridge.query=async()=>{throw Error('denied operator must never read');};
            await board.loadHeldOrders();
            assert.equal(current(),undefined);
            board._counterAdmission=async()=>true;
            reads=0;
            bridge.query=async q=>answer(++reads%2 ? beforeAddition : domain.snapshot(),q.projection);
            await board.loadHeldOrders();
            assert.equal(reads,4);
            assert.equal(current(),undefined,'persistent journal churn cannot publish mixed records');
            bridge.query=async q=>({success:true,data:domain.snapshot()[q.projection]});
            await board.loadHeldOrders();
            assert.equal(current()?.local_revision,2,'legacy sequence-free pair remains readable');
            bridge.query=originalQuery;
            assert.equal(slips.length,2);
            assert.ok(slips[1].includes('ADD +'+extra));
            assert.ok(slips[1].includes('Less salt'));
            assert.ok(!slips[0].includes('Less salt'));
            await handler.repeatCounterLine.call({_counterAdmission:async()=>true,showToast(){},_mergeLocalCoreHeldOrders:async()=>{}},read());
            assert.equal(domain.snapshot().revisions[id],3);
            await drain();
            assert.equal(slips.length,3);
            assert.ok(!slips[2].includes('Less salt'));
            if (noted) {
                assert.ok(slips.every(s=>s.includes('No nuts')));
                assert.ok(slips[1].includes('No nuts, Less salt'));
                assert.deepEqual(domain.snapshot().orders[id].lines.map(l=>l.special_notes),
                    ['No nuts','No nuts, Less salt','No nuts']);
            }
        }
        if (!voidAll) {
            const amount=correct?151*kept:repeat?(initial+extra+1)*(inclusiveRepeat?151:150):270;
            if (repeat && !correct) {
                assert.deepEqual(read().items.map(row=>Number(row.quantity)),[initial,extra,1]);
                assert.deepEqual(Object.values(domain.snapshot().print_queue).map(job=>job.document.lines[0].quantity),[initial,extra,1]);
            }
            const sale=pos.localHeldSaleSnapshot(id,read(),'cash',amount,crypto.randomUUID(),'takeaway',amount);
            sale.counter_reporting=false;
            assert.equal(sale.totals.tax_amount,correct?correctionTax/100:inclusiveRepeat?(initial+extra===3?83.31:62.48):repeat?0:18.62);
            const paid=await api.heldOrder.settleWithSale(id,sale,{business_date:day,total_cents:amount*100,tax_cents:correct?correctionTax:inclusiveRepeat?(initial+extra===3?8331:6248):repeat?0:1862,
                discount_cents:repeat?0:3000,payment:{method:'cash',cash_received:amount,terminal_id:pos.terminalId||null}},correct?2:repeat?3:1);
            assert.ok(paid.success);
        }
    } else assert.equal(domain.snapshot().orders[id].delivery_handoff,"cloud_collection_v1");
    if (parts.length) {
        for (const part of parts) assert.equal(domain.snapshot().stock[part.stock_id],20-part.quantity*(voidAll?initial:initial-reduceBy));
        assert.equal(domain.snapshot().stock[products[0].id],20);
    } else for(const p of products) assert.equal(domain.snapshot().stock[p.id],repeat?(p.is_tax_exempt!==inclusiveRepeat?(correct?20-initial+(voidAll?0:reduceBy):19-initial-extra):20):drawers.length?18:19);
    assert.equal(Object.keys(domain.snapshot().print_queue).length,correct?2:repeat?3:drawers.length||1);
    if (offlineClose) {
        const primary={...ctx,window:{...ctx.window,nestposDesktop:{localCore:primaryBridge}}};
        vm.runInNewContext(fs.readFileSync('public/js/nestpos-local-core.js','utf8'),primary);
        const close=await primary.window.NestPosLocal.cash.close('close-'+day,{business_date:day,counted_cents:54000},0);
        assert.equal(close.success,true);
        domain.close();
        domain=new LocalCoreDomain(options);
        assert.equal(domain.snapshot().cash_days[day].closed,true);
        assert.equal(domain.snapshot().cash_days[day].counted_cents,54000);
    }
    let events;
    const sync=new CloudSyncClient({store:domain.eventStore,deviceUid:scope.device_id,
        request:async wire=>{events=wire.events;throw Error('lost acknowledgement');}});
    await sync.sync().catch(()=>{});
    assert.equal(events.length,offlineClose?7:correct?5:remote?3*(drawers.length||1):repeat?7:customer?1:2);
    assert.equal(domain.eventStore.pending(10).length,events.length);
    if (!exchange) return process.stdout.write(JSON.stringify(events));
    const request=()=>domain.counterJournalRequest(scope,lease.lease_id);
    process.stdout.write(JSON.stringify({events,journal:request().counter_journal})+'\n');
    const {snapshot,reply,conflict}=JSON.parse((await input.next()).value);
    if (conflict) return;
    domain.close();
    domain=new LocalCoreDomain(options);
    domain.importSnapshot(snapshot);
    if (voidAll) {
        if (parts.length) {
            for (const part of parts) assert.ok(domain.snapshot().stock[part.stock_id]<=20-part.quantity*initial);
        } else assert.ok(domain.snapshot().stock[products[0].id]<=20-initial);
    }
    assert.equal(request().counter_proof,undefined,'unacknowledged cash cannot seal');
    const reconnect=new CloudSyncClient({store:domain.eventStore,deviceUid:scope.device_id,
        request:async wire=>{assert.deepEqual(wire.events,events);return reply;}});
    const ack=await reconnect.sync();
    assert.equal(ack.ok,true,ack.error);
    assert.equal(ack.pending,offlineClose?1:0);
    domain.close();
    domain=new LocalCoreDomain(options);
    const proof=request().counter_proof;
    assert.ok(proof);
    process.stdout.write(JSON.stringify(proof)+'\n');
    if (offlineClose) {
        const last=JSON.parse((await input.next()).value);
        const drainClose=new CloudSyncClient({store:domain.eventStore,deviceUid:scope.device_id,
            request:async wire=>{assert.deepEqual(wire.events,events.slice(-1));return last;}});
        assert.equal((await drainClose.sync()).pending,0);
        assert.equal(domain.eventStore.status().rejected_count,0);
    }
}
await replay().finally(async()=>{await server?.stop();domain.close();fs.rmSync(dataDir,{recursive:true,force:true});});
}
start().catch(e=>{console.error(e);process.stdin.destroy();process.exitCode=1;});
