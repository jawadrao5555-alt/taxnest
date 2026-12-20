import {test} from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {runInNewContext} from 'node:vm';
const read = p => readFileSync(new URL('../../' + p, import.meta.url), 'utf8');
const waiter = read('resources/views/pos/waiter.blade.php');
const code = waiter.slice(waiter.indexOf('async send()'),waiter.indexOf('// Task 1010: crypto'))
    .replace(/\{\{.*?\}\}/g,'false').replace(/@js\(__\('[^']+'\)\)/g,"'message'");
const ok = {ok:true,json:async()=>({success:true})};
function screen(transport, fallback) {
    const window = {confirm:()=>true,TaxNestWaiterLocalCore:{fallbackOrder:fallback}};
    let id = 0;
    return {...runInNewContext('({' + code + '})',{window}),
        cart:[{item_id:1,name:'Tea',quantity:1,unit_price:80}],selectedTable:{id:1,table_number:'A'},
        orderType:'dine_in',showToast(){},loadMyOrders(){},loadKotAttention(){},reloadTablesQuiet(){},
        _newHoldUuid:()=>String(++id),_fetchWithTimeout:transport};
}

for (const local of [false,true]) test('Waiter delayed ' + (local?'Local Core':'cloud') + ' acceptance protects later edits',async()=>{
    let finish, calls=0;
    const pending = new Promise(resolve=>finish=resolve);
    const pos = screen(async()=>{ calls++; if (local) throw Error('timeout'); return pending; },
        async (body,append,opts)=>{assert.equal(body.table_id,1);assert.equal(opts.tableLabel,'A');return pending;});
    const send = pos.send();
    await pos.send();
    pos.cart[0].quantity++;
    pos.cart.push({item_id:2,quantity:1});
    pos.selectedTable={id:2};
    pos.customerName='Next';
    finish(ok);
    await send;
    assert.equal(calls,1);
    assert.equal(pos.sending,false);
    assert.equal(pos.pendingSend,null);
    assert.equal(pos.selectedTable.id,2);
    assert.equal(pos.customerName,'Next');
    assert.deepEqual(pos.cart.map(l=>l.quantity),[1,1]);
});

test('Waiter timeout retries original append once and keeps new selection',async()=>{
    const attempts=[];
    const pos=screen(async(url,o)=>{ attempts.push([url,o.body]); if(attempts.length===1) throw Error('timeout'); return ok; },()=>({ok:false}));
    pos.appendOrderId=18;
    await pos.send();
    pos.appendOrderId=19;
    pos.cart=[{item_id:4,quantity:1}];
    await pos.send();
    assert.equal(attempts.length,2);
    assert.deepEqual(attempts[1],attempts[0]);
    assert.equal(pos.appendOrderId,19);
    assert.equal(pos.cart[0].item_id,4);
    assert.equal(pos.appendAttemptUuid,null);
});

test('DI HTML 503 releases busy state and prompts status check without a second POST',async()=>{
    const source = read('resources/views/invoice/show.blade.php').match(/^        async doSubmit\(mode\) \{[\s\S]*?^        \}/m)[0];
    let calls=0, message;
    const ui=runInNewContext('({'+source+'})',{document:{querySelector:()=>null},FormData,
        fetch:async()=>{calls++;return {status:503,headers:{get:()=> 'text/html'}};}, showFbrError:m=>message=m});
    await Promise.all([ui.doSubmit('smart'),ui.doSubmit('smart')]);
    assert.equal(calls,1);
    assert.equal(ui.submitting,false);
    assert.match(message,/503.*Check the invoice status/);
});

test('PRA numeric zero remains visible on both cash and card labels',()=>{
    const view=read('resources/views/pos/universal.blade.php');
    const labels=[...view.matchAll(/x-text="([^"]*tax_colon[^"]*taxRules\[[^"]+)"/g)];
    assert.equal(labels.length,4);
    for (const [,expr] of labels) assert.equal(runInNewContext(expr,{window:{TXT:{tax_colon:'Tax '}},
        taxInclusive:false,modalCardSaving:0,taxRules:{cash:0,debit_card:0,card:8}}),'Tax 0%');
});
