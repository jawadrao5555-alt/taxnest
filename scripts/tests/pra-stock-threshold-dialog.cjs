const test = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const src = require('node:fs').readFileSync('resources/views/pos/inventory/stock.blade.php', 'utf8');
const html = src.slice(src.indexOf('<tr x-data='),src.indexOf('@empty',src.indexOf('<tr x-data=')));
const fixture = branch => {
  const stub = html.replaceAll('{{ $stock->min_stock_level }}','6').replaceAll('@js($stock->min_stock_level)','6')
    .replaceAll('{{ $stock->product_id }}','81').replace(/\{\{ \$stock->branch_id .*? \}\}/g,String(branch));
  const pending = [];
  const sandbox = vm.createContext({
    document:{querySelector:()=>({content:'fixture'})},
    fetch:(url,opts)=>new Promise((resolve,reject)=>pending.push({url,opts,resolve,reject})) });
  const state = sandbox.row = vm.runInContext('('+stub.match(/x-data="([^"]+)"/)[1]+')',sandbox);
  const actions = [...stub.matchAll(/@click="([^"]+)"/g)].map(m=>m[1]);
  assert.equal(actions.length,3);
  const click = index => vm.runInContext('(function(){with(row){'+actions[index]+'}})()',sandbox);
  click(0);
  return {state,pending,click};
};
const tick = () => new Promise(resolve=>setImmediate(resolve));
test('cancel discards draft and makes no request',()=>{
  const {state,pending,click}=fixture(null);
  state.minLevel='22'; click(2); click(0);
  assert.equal(Number(state.minLevel),6);
  assert.equal(pending.length,0);
});
for(const reason of ['403','422','false','missing','mismatch','null','html','offline']) {
  test('retain rejected draft and show failure on '+reason,async()=>{
    const {state,pending,click}=fixture(7);
    state.minLevel='9'; click(1);
    if(reason==='offline') pending[0].reject(Error('offline'));
    else pending[0].resolve({ok: !['403','422'].includes(reason),json:async()=>{
      if(reason==='html') throw Error('not JSON');
      if(reason==='missing') return {};
      return {success:reason!=='false',min_stock_level:reason==='mismatch'?8:reason==='null'?null:9};
    }});
    await tick();
    assert.equal(state.editing,true); assert.equal(state.saving,false);
    assert.equal(state.failed,true); assert.equal(state.minLevel,'9');
    click(2); click(0); assert.equal(Number(state.minLevel),6);
  });
}
for(const branch of [null,7]) test('one matching reply and subsequent cancel for '+branch,async()=>{
  const {state,pending,click}=fixture(branch);
  state.minLevel='0'; click(1); click(1); click(2);
  assert.equal(state.editing,true); assert.equal(pending.length,1);
  const req=pending[0];
  assert.equal(req.url,'/pos/inventory/min-stock');
  assert.equal(req.opts.method,'POST');
  assert.deepEqual(JSON.parse(req.opts.body),{product_id:81,min_stock_level:'0',branch_id:branch});
  req.resolve({ok:true,json:async()=>({success:true,min_stock_level:'0.00'})});
  await tick();
  assert.equal(state.editing,false); assert.equal(state.updated,true);
  click(0); state.minLevel='5'; click(2); click(0);
  assert.equal(Number(state.minLevel),0);
});
