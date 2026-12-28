import {test} from 'node:test'
import assert from 'node:assert/strict'
import fs from 'node:fs'
import vm from 'node:vm'
const view=fs.readFileSync('resources/views/pos/customer-history.blade.php','utf8')
const script=view.slice(view.indexOf('function historyBills()'),view.lastIndexOf('</script>'))
 .replace("@json(route('pos.customers.history.bill', ['id' => 'ID'], false))","'/pos/customers/history/bill/ID'")
 .replaceAll("@json(__('pos.failed_word'))","'failed'").replaceAll("@json(__('pos.network_error'))","'offline'")
assert.ok(!script.includes('@json'))
function setup(){
 const calls=[]
 const fetch=(url,options)=>new Promise((resolve,reject)=>calls.push({url,options,resolve,reject}))
 const ui=vm.runInNewContext(script+'\nhistoryBills()',{fetch},{timeout:200})
 const row=view.split('@if($openable) role="button"')[1].split('@else')[0]
 function pick(id,attr='@click'){
  const expr=row.split(attr+'="')[1].split('"')[0].replace('{{ (int) $t->id }}',String(id))
  return vm.runInNewContext('with (ui) { '+expr+' }',{ui})
 }
 function close(attr='@keydown.escape.window'){
  const expr=view.split(attr+'="').slice(1).map(x=>x.split('"')[0]).find(x=>x==='close()')
  assert.ok(expr);vm.runInNewContext('with (ui) { '+expr+' }',{ui})
 }
 return {ui,calls,pick,close}
}
const bill=id=>({success:true,invoice:'fake-'+id,items:[],url:'/fake/'+id})
const success=id=>({ok:true,json:async()=>bill(id)})
test('H1 click, Escape, Enter B, then stale A success',async()=>{
 const {ui,calls,pick,close}=setup()
 const a=pick(1);close();const b=pick(2,'@keydown.enter.prevent')
 calls[1].resolve(success(2));await b;calls[0].resolve(success(1));await a
 assert.equal(ui.bill.invoice,'fake-2');assert.equal(ui.bill.url,'/fake/2');assert.equal(ui.error,'')
})
test('H2 close during JSON decode, reopen, stale JSON before B',async()=>{
 const {ui,calls,pick,close}=setup()
 let finish;const a=pick(1);calls[0].resolve({ok:true,json:()=>new Promise(r=>finish=r)})
 await new Promise(r=>setImmediate(r));close('@click.self');const b=pick(2)
 finish(bill(1));await a
 assert.equal(ui.loading,true);assert.equal(ui.bill.url,'')
 calls[1].resolve(success(2));await b;assert.equal(ui.bill.url,'/fake/2')
})
for(const kind of ['403','network','invalid'])test('H3 late '+kind+' cannot cover B',async()=>{
 const {ui,calls,pick,close}=setup()
 const a=pick(1);close('@click');const b=pick(2)
 calls[1].resolve(success(2));await b
 if(kind==='network')calls[0].reject(Error('fixture'))
 else calls[0].resolve({ok:kind!=='403',json:async()=>({success:false})})
 await a;assert.equal(ui.error,'');assert.equal(ui.bill.url,'/fake/2')
})
test('H4 denied latest keeps full-bill link absent',async()=>{
 const {ui,calls,pick}=setup()
 const a=pick(1),b=pick(2);calls[1].resolve({ok:false,status:403});await b
 calls[0].resolve(success(1));await a
 assert.equal(ui.error,'failed');assert.equal(ui.loading,false);assert.equal(ui.bill.url,'')
})
test('H5 closed modal ignores late result',async()=>{
 const {ui,calls,pick,close}=setup()
 const a=pick(1);close('@click');calls[0].resolve(success(1));await a
 assert.equal(ui.open,false);assert.equal(ui.loading,false);assert.equal(ui.bill.url,'')
})
test('H6 retry same row ignores earlier failure',async()=>{
 const {ui,calls,pick,close}=setup()
 const a=pick(1);close();const b=pick(1);calls[1].resolve(success(1));await b
 calls[0].reject(Error('fixture'));await a;assert.equal(ui.error,'');assert.equal(ui.bill.url,'/fake/1')
})
test('H7 normal failure and retry retain same-origin request',async()=>{
 const {ui,calls,pick}=setup()
 const a=pick(1);calls[0].reject(Error('fixture'));await a;assert.equal(ui.error,'offline')
 const b=pick(2);assert.equal(ui.error,'');assert.equal(ui.bill.url,'')
 assert.equal(calls[1].url,'/pos/customers/history/bill/2');assert.equal(calls[1].options.credentials,'same-origin')
 calls[1].resolve(success(2));await b;assert.equal(ui.loading,false);assert.equal(ui.bill.url,'/fake/2')
})
test('H8 static snapshot gate and conditional link remain',()=>{
 assert.ok(view.includes('!($t->is_spend_snapshot ?? false) && !empty($t->id)'))
 assert.equal(view.match(/@click="close\(\)"/g).length,2)
 assert.ok(view.includes('x-if="bill.url"'));assert.ok(view.includes(':href="bill.url"'))
})
