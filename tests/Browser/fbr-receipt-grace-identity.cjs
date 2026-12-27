// Offline only. No application boot, browser navigation, credentials or hardware.
const {test}=require('node:test');
const assert=require('node:assert/strict');
const {readFileSync}=require('node:fs');
const source=readFileSync('resources/views/fbr-pos/universal.blade.php','utf8');
function section(first,last){
 const i=source.indexOf(first),j=source.indexOf(last,i+first.length);
 assert(i>=0&&j>i,first);
 return source.slice(i,j);
}
const code={
 methods:section('queuePrintTimer(fn, delay) {','// Hidden-iframe print engine')+
 section('async trySilentPrint(payload','// Print invoice →')+
 section('runAutoPrintChain(orderId, isFbrHeld, skipReceiptOverride = false','\n        },')+'\n},\n'+
 section('async fbrPrintGrace() {','async recallOrder(order)'),
 keys:section('if (this.showReceipt) {\n','// Page Down enters quantity'),
 effect:source.match(/x-show="showReceipt"[^>]*x-effect="([^"]+)"/)[1],
 close:source.match(/<button @click="(showReceipt = false)"/)[1],
 print:source.match(/<button @click="(lastIsOffline \? printOfflineReceipt\(\) : printReceipt\(\))"/)[1],
};
function mount({code,entry,transport}){
 const timers=[],events=[],sent=[],errors=[];
 const fail=()=>{errors.push('unexpected external action');throw Error('blocked')};
 window.open=window.print=window.fetch=fail;
 const timer=(fn,delay)=>{const x={fn,delay};timers.push(x);return x};
 const run=(delay)=>{const i=timers.findIndex(x=>!x.dead&&x.delay===delay);if(i<0)throw Error('missing timer '+delay);timers.splice(i,1)[0].fn()};
 const flush=async()=>{for(let i=0;i<24;i++)await Promise.resolve()};
 const fetchStub=async(url,opts)=>{
   if(url!=='/fbr-pos/api/print-jobs')return fail();
   const data=JSON.parse(opts.body);
   if(!['fbr_bill','fbr_kot'].includes(data.type)||data.restaurant_order_id!=null)return fail();
   sent.push([data.type==='fbr_bill'?'receipt':'kot',data.transaction_id,'queue']);
   return {ok:true,json:async()=>({success:true,job_id:7})};
 };
 const ui=Function('fetch','setTimeout','clearTimeout','return ({'+code.methods+'})')(fetchStub,timer,x=>x.dead=true);
 window.TXT={};
 Object.assign(ui,{showReceipt:true,lastTransactionId:41,lastOrderId:41,lastFbrStatus:'pending',lastIsOffline:false,
   autoPrintEnabled:true,autoKotEnabled:true,printConfirmAsk:false,isRestaurantMode:false,
   silentBillPrint:transport==='queue',silentKotPrint:transport==='queue',
   printSessionId:0,pendingPrintTimers:[],printMessageHandlers:[],stopFbrPoll(){},showToast(){},
   $nextTick:fn=>queueMicrotask(fn),_fetchFbrStatus:fail,printOfflineReceipt:fail,
   _printViaIframe(frame,url,size,done){
    const m=url.match(/^\/fbr-pos\/transaction\/(\d+)\/(receipt|kot-reprint)\?auto_print=1$/);
    if(!m)return fail();
    sent.push([m[2]==='receipt'?'receipt':'kot',Number(m[1]),'frame']);done?.();
   }});
 const original=ui.lastTransactionId;
 const bind=expr=>Function('e','with(this){'+expr+'}').bind(ui);
 const effect=bind(code.effect);
 function handle(e,fn){
   events.push([e.type,e.key||e.target.id,e.isTrusted]);
   const before=ui.showReceipt;fn(e);
   if(before&&!ui.showReceipt)queueMicrotask(effect);
 }
 document.addEventListener('keydown',e=>handle(e,bind(code.keys)));
 document.getElementById('close').onclick=e=>handle(e,bind(code.close));
 document.getElementById('print').onclick=e=>handle(e,bind(code.print));
 document.getElementById('auto').onclick=e=>handle(e,()=>ui.runAutoPrintChain(original,false));
 window.fixture={
   async pause(){await flush();if(entry==='auto')run(150);await flush();
    if(!timers.some(x=>x.delay===1200&&!x.dead)||sent.length)throw Error('grace not reached');
   },
   async finish(mode){
     await flush();
     const closed=!ui.showReceipt,epoch=ui.printSessionId;
     if(mode.includes('switch'))Object.assign(ui,{lastTransactionId:82,lastOrderId:82,showReceipt:true});
     ui.lastFbrStatus='done';
     if(timers.some(x=>x.delay===1200&&!x.dead))run(1200);
     await flush();
     if(timers.some(x=>x.delay===80&&!x.dead))run(80);
     await flush();
     return {original,closed,epoch,sent,events,errors,left:timers.filter(x=>!x.dead).length};
   }
 };
}
function verify(r,mode,entry,transport){
 assert.equal(r.original,41);
 assert.equal(r.closed,mode.startsWith('close'));
 assert.equal(r.epoch,r.closed?1:0);
 assert.equal(r.events.length,r.closed?2:1);
 assert(r.events.every(e=>e[2]));
 assert.deepEqual(r.errors,[]);assert.equal(r.left,0);
 const normal=[['receipt',r.original,transport]];
 if(entry==='auto')normal.push(['kot',r.original,transport]);
 if(mode==='normal')assert.deepEqual(r.sent,normal);
 // A close may cancel or finish. Neither action may retarget the request.
 for(const [kind,id,via] of r.sent){
   assert.equal(id,r.original,JSON.stringify(r.sent));
   assert(normal.some(row=>row[0]===kind));assert.equal(via,transport);
 }
 assert.equal(new Set(r.sent.map(row=>row[0])).size,r.sent.length);
}
test('FBR receipt identity during grace, offline',async t=>{
 const {launchLocalBrowser}=await import('../../scripts/lib/local-browser.mjs');
 const {browser}=await launchLocalBrowser();
 try{
 for(const entry of ['auto','print','p'])for(const transport of ['frame','queue'])
 for(const mode of ['normal','close','switch','close-switch']){
   await t.test([entry,transport,mode].join(' '),async()=>{
    const page=await browser.newPage({serviceWorkers:'block'});
    const blocked=[],faults=[];
    try{
     await page.route('**/*',r=>{blocked.push('request');return r.abort()});
     page.on('pageerror',e=>faults.push(e.message));
     await page.setContent('<button id="auto">Auto fixture</button><button id="print">Print</button><button id="close">Close</button>');
     await page.evaluate(mount,{code,entry,transport});
     if(entry==='p')await page.keyboard.press('p');else await page.click('#'+entry);
     await page.evaluate(()=>window.fixture.pause());
     if(mode.startsWith('close')){
       if(entry==='p')await page.keyboard.press('Escape');else await page.click('#close');
     }
     const result=await page.evaluate(m=>window.fixture.finish(m),mode);
     t.diagnostic(JSON.stringify({entry,transport,mode,result}));
     assert.deepEqual(blocked,[]);assert.deepEqual(faults,[]);
     verify(result,mode,entry,transport);
    }finally{await page.close()}
   });
 }
 }finally{await browser.close()}
});
