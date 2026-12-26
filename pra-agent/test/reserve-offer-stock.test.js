'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

for (const branch of ['0','7']) test('only the primary main frame sends the original journal to the configured online stock route '+branch,async()=>{
    const main=fs.readFileSync(require.resolve('../main.js'),'utf8');
    const start=main.indexOf("ipcMain.handle('local-core-reserve-offer-stock-v1'");
    const end=main.indexOf("ipcMain.handle('local-core-command-v1'",start);
    const handlers={}, calls=[];
    let api, sync=0, client=false, secondary=false, owner=true, location='https://fixture.invalid/pos';
    const orders={}, status={};
    const scope={company_id:'1',branch_id:branch,user_id:'3',device_id:'primary'};
    const lease={lease_id:1,token:'trusted',scope:{...scope}};
    const frame={};
    const event={senderFrame:frame,sender:{mainFrame:frame,getURL:()=>location,session:{
        fetch:async(url,options)=>{calls.push({url,options});return {ok:true,json:async()=>({success:true})};},
    }}};
    const electron={contextBridge:{exposeInMainWorld:(name,value)=>{api=value;}},
        ipcRenderer:{invoke:(name,arg)=>handlers[name](event,arg)}};
    let invalidated=0;
    const context={updateHandoff:false,reservationFlights:0,clearOffer(){},
        agentWork:{invalidateStockOffer(){invalidated++;}},
        ipcMain:{handle:(key,handler)=>{handlers[key]=handler;}},
        getPosSettings:()=>({cashierClient:client}),isSecondaryPosPrintSender:()=>secondary,
        ownedCoreDomain:()=>owner&&({snapshot:()=>({orders}),eventStore:{status:()=>status},counterJournalRequest:()=>({counter_journal:'original'})}),
        currentCoreLanScope:()=>scope,trustedPosScope:{lease},
        store:{get:()=>({serverUrl:'https://fixture.invalid'})},scheduleCoreSync:()=>sync++,
        require:name=>require('../'+name),
    };
    vm.runInNewContext(main.slice(start,end),context);
    vm.runInNewContext(fs.readFileSync(require.resolve('../src/pos-preload'),'utf8'),{require:()=>electron});
    const send=()=>api.localCore.reserveOfferStock({csrf:'synthetic',product_id:4,units:2,
        price:50,percent:10,version:'v1',lease_token:'injected',journal:'other'});
    lease.head_office=branch!=='0';
    assert.equal(await send(),false);
    lease.head_office=branch==='0';
    scope.branch_id=null;
    assert.equal(await send(),false);
    scope.branch_id=branch;
    lease.scope.company_id='2';
    assert.equal(await send(),false);
    lease.scope.company_id='1';
    client=true; assert.equal(await send(),false); client=false;
    secondary=true; assert.equal(await send(),false); secondary=false;
    owner=false; assert.equal(await send(),false); owner=true;
    event.senderFrame={}; assert.equal(await send(),false); event.senderFrame=frame;
    location='https://other.invalid'; assert.equal(await send(),false);
    location='https://fixture.invalid/pos';
    orders.pair={status:'open',reserved_consumptions:[{stock_id:'4',quantity:2}]};
    assert.equal(await send(),false);
    orders.pair.status='settled';
    status.pending_count=1;
    assert.equal(await send(),false);
    status.pending_count=0;
    assert.equal(await send(),true);
    assert.equal(calls.length,1);
    assert.equal(sync,1);
    assert.equal(calls[0].url,'https://fixture.invalid/pos/desktop/counter-offer-stock');
    assert.equal(calls[0].options.redirect,'error');
    assert.deepEqual(JSON.parse(calls[0].options.body),{lease_id:1,lease_token:'trusted',journal:'original',
        product_id:4,units:2,price:50,percent:10,version:'v1'});
    const previous=invalidated;
    context.updateHandoff=true;
    assert.equal(await send(),false);
    assert.equal(calls.length,1);
    context.updateHandoff=false;
    let lose;
    event.sender.session.fetch=()=>new Promise((_,reject)=>{lose=reject;});
    const uncertain=send();
    assert.equal(context.reservationFlights,1);
    lose(Error('lost allocation ack'));
    assert.equal(await uncertain,false);
    assert.equal(invalidated,previous+1);
    assert.equal(context.reservationFlights,0);
});
