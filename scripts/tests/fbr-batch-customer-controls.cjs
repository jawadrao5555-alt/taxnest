// Run the Blade handlers against synthetic inputs. No browser, customer or stock requests.
const { test: regression } = require('node:test');
const assert = require('node:assert/strict');

regression('Batch search invalidates stale product choices and late replies', async () => {
  const vm=require('node:vm');
  const src=require('fs').readFileSync('resources/views/fbr-pos/pharmacy/batches.blade.php','utf8');
  const code=src.slice(src.indexOf('function pharmacyBatches()'),src.indexOf('</script>',src.indexOf('function pharmacyBatches()'))).replace(/\{\{ url\(.*?\}\}/g,'/fbr-pos/pharmacy/batches').replace(/\{\{ route\(.*?\}\}/g,'/mock').replace(/@js\(__\('([^']+)'\)\)/g,"'$1'");
  
  const add=src.slice(src.indexOf('<form',src.indexOf('x-show="showAdd"')),src.indexOf('</form>',src.indexOf('x-show="showAdd"')));
  const edit=add.match(/x-model="productSearch"[^>]*?@input="([^"]+)"/)?.[1];
  const disable=add.match(/type="submit"[^>]*?:disabled="([^"]+)"/)?.[1]||'false';
  const A={id:7,name:'Alpha'},B={id:41,name:'Beta'};
  const tests=[];
  function check(label,value){tests.push(!!value);assert.ok(value,label)}
  function setup(){
   const calls=[],u=vm.runInNewContext(code+';pharmacyBatches()', {fetch:(url,opts)=>new Promise((resolve,reject)=>calls.push({resolve,reject,url,opts}))});
   let draft='';
   u.$refs={};if(add.includes('x-ref="batchForm"'))u.$refs.batchForm={reset(){draft=''}};
   u.openAdd();
   return {u,calls,input(q){u.productSearch=q;if(edit)Function('u','with(u){'+edit+'}')(u)},disabled(){return vm.runInNewContext(disable,{...u})},async hit(i,data){calls[i].resolve({ok:true,json:async()=>data})},draft(v){if(v!==undefined)draft=v;return draft}};
  }
  
   const f=setup(),u=f.u;
   f.input('Al');let p=u.lookupProducts();await f.hit(0,[A]);await p;
   check('lookup',u.productHits[0]?.id===7&&f.calls[0].url==='/mock?q=Al'&&!f.calls[0].opts.method);
   u.pickProduct(u.productHits[0]);check('pick',u.productId===7&&!f.disabled());
   f.input('Be');check('edit before debounce',!u.productId&&!u.productName&&f.disabled());
   p=u.lookupProducts();await f.hit(1,[B]);await p;u.pickProduct(u.productHits[0]);check('repick',u.productId===41&&!f.disabled());
   f.input('');check('clear',!u.productId&&f.disabled());
   u.pickProduct(A);check('obsolete click',!u.productId);
   f.draft('prior batch');u.showAdd=false;u.openAdd();check('cancel reopen',!f.draft()&&!u.productId);
   for(const mode of ['late','reject','short','reopen','invalid']){
    const g=setup();g.input('Al');const a=g.u.lookupProducts();
    if(mode==='short')g.input('A');
    else if(mode==='reopen'){g.u.showAdd=false;g.u.openAdd()}
    else if(mode!=='invalid'){g.input('Be');const b=g.u.lookupProducts();await g.hit(1,[B]);await b}
    if(mode==='reject')g.calls[0].reject(Error('fixture'));else await g.hit(0,mode==='invalid'?{}:[A]);await a;
    const hits=g.u.productHits;
    check(mode,Array.isArray(hits)&&(['late','reject'].includes(mode)?hits[0]?.id===41:hits.length===0));
   }
   assert.equal(tests.length,12); assert.ok(tests.every(Boolean));
});

regression('Only the active batch reason is submitted and each action starts clean', async () => {
  const vm=require('node:vm');
  const src=require('fs').readFileSync('resources/views/fbr-pos/pharmacy/batches.blade.php','utf8');
  const form=src.match(/<form[^>]*:action="actionUrl"[\s\S]*?<\/form>/)[0];
  const code=src.slice(src.indexOf('function pharmacyBatches()'),src.indexOf('</script>',src.indexOf('function pharmacyBatches()'))).replace(/\{\{ url\(.*?\}\}/g,'/fbr-pos/pharmacy/batches').replace(/\{\{ route\(.*?\}\}/g,'/mock').replace(/@js\(__\('([^']+)'\)\)/g,"'$1'");
  const tags=[...form.matchAll(/<div x-show="([^"]+)">\s*<label.*?<\/label>\s*(<(?:select|input)[^>]+>)/g)].map(m=>({when:m[1],name:m[2].match(/name="([^"]+)"/)[1],disabled:m[2].match(/:disabled="([^"]+)"/)?.[1]||'false'}));
  assert.equal((form.match(/PharmacyStockAction::REASONS/g)||[]).length,2);
  assert.match(form,/:required="actionType === 'write_off'"/);
  if(tags.length!==3)throw Error('review markup');
  const reasons=['expired','damaged','recalled','breakage','other'];
  function fixture(){
   const u=vm.runInNewContext(code+';pharmacyBatches()');
   const reset=()=>{tags.forEach(t=>t.value=t.name==='reason'?reasons[0]:'');u.note=''};
   reset();u.$refs={};if(form.includes('x-ref="actionForm"'))u.$refs.actionForm={reset};
   const expr=x=>vm.runInNewContext(x,{actionType:u.actionType});
   u.choose=value=>{for(const t of tags)if(expr(t.when))t.value=t.name==='reason'?value:'Demo';u.note='A'};
   u.body=()=>[...tags.filter(t=>!expr(t.disabled)).map(t=>[t.name,t.value]),['notes',u.note]];
   return u;
  }
  let passed=0,total=0;
  function check(ok,label,body){total++;if(ok)passed++;else if(total<4||total>15)console.log(label,JSON.stringify(body))}
  for(const type of ['write_off','release','quarantine']){
   for(const reason of reasons){
    const u=fixture();u.openAction(11,type,'A');u.choose(reason);
    const pairs=u.body(),p=Object.fromEntries(pairs);
    check(pairs.filter(([k])=>k==='reason').length===1&&p.reason===reason&&p.responsible_name===(type==='write_off'?'Demo':undefined)&&p.notes==='A'&&u.actionUrl.endsWith('/11/action'),type+reason,pairs);
   }
  }
  for(const type of ['write_off','release','quarantine']){
   const u=fixture();u.openAction(11,'write_off','A');u.choose('damaged');u.showAction=false;
   u.openAction(22,type,'B');const pairs=u.body(),p=Object.fromEntries(pairs);
   check(!p.notes&&!p.responsible_name&&p.reason==='expired'&&u.actionUrl.endsWith('/22/action')&&u.actionBatchNo==='B','reopen '+type,pairs);
  }
  assert.equal(total,18);assert.equal(passed,total);
});

regression('Explicit customer edit cancellation restores all saved fields', async () => {
  const source=require('fs').readFileSync('resources/views/fbr-pos/customers.blade.php','utf8');
  const i=source.indexOf("route('fbrpos.customers.update'");
  const form=source.slice(source.lastIndexOf('<form',i),source.indexOf('</form>',i));
  const edit=source.match(/<button @click="(editing = !editing)"/)[1];
  const [,type,cancel]=form.match(/<button type="(button|reset)" @click="([^"]+)"/);
  const fields=Array.from(form.matchAll(/(?:input|select) [^>]*?name="(\w+)"/g),m=>m[1]);
  if(!source.includes('x-show="editing"')||fields.length!==8)throw Error('review form');
  const defaults={name:'Demo',phone:'fixture',city:'Old',cnic:'',ntn:'',type:'registered',email:'',khata_limit:'1250.75'};
  const state={editing:false},values={...defaults};
  function click(expr){Function('s','with(s){'+expr+'}')(state)}
  click(edit);
  Object.assign(values,{phone:'Canceled',type:'unregistered',khata_limit:''});
  click(cancel);
  if(type==='reset')Object.assign(values,defaults);
  if(state.editing)throw Error('did not close');
  click(edit);values.city='OnlyCity';
  const expected={...defaults,city:'OnlyCity'};
  const bad=fields.filter(f=>values[f]!==expected[f]);
  assert.deepEqual(bad,[]);
});

regression('Address failures remain retryable and differ from an empty address list', async () => {
  const vm=require('node:vm');
  const src=require('fs').readFileSync('resources/views/fbr-pos/customers.blade.php','utf8');
  const code=src.slice(src.indexOf('function custRow('),src.indexOf('// Client-side filter')).replace(/@json\(__\('([^']+)'\)\)/g,"'$1'");
  const empty=src.match(/x-if="([^"]*addresses.length === 0)"/)[1];
  const flush=()=>new Promise(r=>setImmediate(r));
  async function test(name,status,body,expected){
   const calls=[];let watch;
   const ui=vm.runInNewContext(code+';custRow(71)',{fetch:(url,opts)=>new Promise(resolve=>calls.push({url,opts,resolve}))});
   ui.$watch=(key,fn)=>{if(key==='editing')watch=fn};ui.init();watch(true);
   const saysEmpty=()=>vm.runInNewContext(empty,{...ui});
   let pass=ui.addrLoading&&!saysEmpty();
   if(name==='fast-reopen'){watch(false);watch(true);pass&&=calls.length===1}
   calls[0].resolve({ok:status===200,json:async()=>{if(body==='bad')throw Error('bad');return body}});
   await flush();
   const error=expected==='error';
   pass&&=!ui.addrLoading&&!!ui.addrError===error&&ui.addrLoaded===!error&&saysEmpty()===(expected==='empty')&&ui.addresses.length===(expected==='list'?1:0);
   const state=[ui.addrLoaded,!!ui.addrError,saysEmpty(),calls.length];
   watch(false);watch(true);
   if(error){
    pass&&=calls.length===2;
    calls[1]?.resolve({ok:true,json:async()=>({addresses:[{id:17}]})});await flush();
    pass&&=ui.addrLoaded&&!ui.addrError&&ui.addresses[0]?.id===17;
   }else pass&&=calls.length===1;
   pass&&=calls.every(c=>c.url==='/fbr-pos/api/customer-addresses?customer_id=71'&&!c.opts.method);
   assert.ok(pass,name+': '+JSON.stringify(state));
  }
  
   for(const s of [403,404,429,500])await test('http'+s,s,{message:'fixture'},'error');
   await test('malformed',200,{addresses:{}},'error');
   await test('parse-error',200,'bad','error');
   await test('empty',200,{addresses:[]},'empty');
   await test('existing',200,{addresses:[{id:17}]},'list');
   await test('fast-reopen',200,{addresses:[{id:17}]},'list');
});
