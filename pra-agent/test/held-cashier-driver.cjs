'use strict';
const assert = require('node:assert/strict');
const fs = require('fs');
const path = require('path');
const vm = require('vm');
const read = file => fs.readFileSync(path.join(__dirname,'../..',file),'utf8');
const blade = read('resources/views/pos/universal.blade.php');
function method(name) {
    const start = blade.search(new RegExp('^        (?:async )?'+name+'\\(','m'));
    const end = blade.indexOf('\n        },',start);
    assert.ok(start >= 0 && end > start);
    return blade.slice(start,end+11);
}

module.exports=function cashier(getDomain,sent,scope={},clock=Date.now,shared=()=>null) {
    const main=read('pra-agent/main.js');
    let query;
    vm.runInNewContext(main.slice(main.indexOf("ipcMain.handle('local-core-query-v1'"),main.indexOf('// ─── NestPOS LAN Mode IPC')),{
        ipcMain:{handle:(_,handler)=>{query=handler;}},getPosSettings:()=>({}),sharedRestaurant:shared,
        POS_CORE_PROJECTIONS:new Set(['catalog','orders','revisions']),ownedCoreDomain:getDomain,currentCoreLanScope:()=>scope,
    });
    const window={TXT:{},nestposDesktop:{localCore:{version:1,query:async input=>query({},input),
        command:async input=>{sent.push(structuredClone(input));return {ok:true,success:true};}}},
        dispatchEvent(){},addEventListener(){},confirm:()=>true,prompt:()=> 'KOT-100'};
    const ctx={window,Date:class extends Date {static now(){return clock();}},CustomEvent:function(){},document:{body:{appendChild(){}},createElement:()=>({style:{},setAttribute(){}}),documentElement:{setAttribute(){}},addEventListener(){}}};
    vm.runInNewContext(read('public/js/nestpos-local-core.js'),ctx);
    const api=window.NestPosLocal;
    const ui=vm.runInNewContext('({'+['_localCoreHold','_localKotDocument','counterOfferAction','reduceCounterPair',
        'localHeldSaleSnapshot','_counterHold','payHeldOrderDirect','_mergeLocalCoreHeldOrders'].map(method).join('\n')+'})',ctx);
    return {api,ui};
};
