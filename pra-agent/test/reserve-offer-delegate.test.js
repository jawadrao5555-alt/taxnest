'use strict';
const test=require('node:test');
const assert=require('node:assert/strict');
const vm=require('node:vm');
const fs=require('node:fs');
const reserve=require('../src/reserve-offer-stock');
test('owner selects and confirms one current paired cashier, never an arbitrary or implicit delegation',async()=>{
    const peer={lease_id:'18',user_id:'4',name:'Test cashier',drawer:'8',client:'pc2'};
    const catalog={products:[],offer_delegates:[peer]};
    const scope={company_id:'1',branch_id:'7',user_id:'3',device_id:'primary'};
    const lease={scope,lease_id:17,token:'local-only'};
    const runtime={scope,lease,serverUrl:'https://shop.invalid',domain:{snapshot:()=>({catalog,orders:{}}),
        eventStore:{status:()=>({})},counterJournalRequest:()=>({counter_journal:'journal'})}};
    const mainFrame={}, calls=[], prompts=[];
    const event={senderFrame:mainFrame,sender:{mainFrame,getURL:()=>runtime.serverUrl,session:{
        fetch:async(url,options)=>{calls.push(JSON.parse(options.body));return {ok:true,json:async()=>({success:true})};},
    }}};
    const send=input=>reserve(event,input,runtime);
    const window={NestPosLocal:{query:async()=>({ok:true,data:catalog})},nestposDesktop:{localCore:{reserveOfferStock:send}}};
    const blade=fs.readFileSync(require.resolve('../../resources/views/pos/universal.blade.php'),'utf8');
    const start=blade.indexOf('        async reserveOfferUnits(');
    let confirmed=false;
    const ui=vm.runInNewContext('({'+blade.slice(start,blade.indexOf('\n        },',start)+11)+'})',
        {window,confirm:message=>{prompts.push(message);return confirmed;},document:{querySelector:()=>({content:'test'})}});
    const item={item_id:7,item_name:'Rice',quantity:2,unit_price:100,promotion_quote:{version:'v1',percent:10}};
    Object.assign(ui,{cart:[item],showToast(){}});
    await ui.reserveOfferUnits(item);
    assert.equal(prompts.length,0);
    assert.equal(calls.length,0);
    await ui.reserveOfferUnits(item,'18');
    assert.match(prompts[0],/2 × Rice ONLY for Test cashier .*pc2.*drawer 8/);
    assert.equal(calls.length,0);
    confirmed=true;
    await ui.reserveOfferUnits(item);
    peer.drawer='9';
    await ui.reserveOfferUnits(item,'18');
    assert.equal(calls.length,0);
    await ui.reserveOfferUnits(item);
    await ui.reserveOfferUnits(item,'18');
    assert.equal(calls.length,1);
    assert.equal(calls[0].delegate_lease_id,'18');
    await ui.reserveOfferUnits(item);
    await ui.reserveOfferUnits(item,null);
    assert.equal(calls.length,2);
    assert.equal(Object.hasOwn(calls[1],'delegate_lease_id'),false);
    for(const delegate_lease_id of ['19','',null,'18x',18]) assert.equal(await send({csrf:'test',delegate_lease_id}),false);
    delete catalog.products;
    const before=prompts.length;
    await ui.reserveOfferUnits(item);
    assert.equal(prompts.length,before);
    catalog.offer_delegates=[];
    assert.equal(await send({csrf:'test',delegate_lease_id:'18'}),false);
    assert.equal(calls.length,2);
});
