// Offline Node regression. No application boot, devices, storage or HTTP.
const {test}=require('node:test');
const assert=require('node:assert/strict');
const source=require('node:fs').readFileSync('resources/views/fbr-pos/universal.blade.php','utf8');
function extract(start,end){
 const a=source.indexOf(start),b=source.indexOf(end,a+start.length);
 assert(a>=0&&b>a,start);
 return source.slice(a,b);
}
const methods=extract('async printReceipt(onAfterPrint','// Silent KOT print via hidden iframe')+
 extract('runAutoPrintChain(orderId, isFbrHeld, skipReceiptOverride = false','\n        },')+'\n},'+
 extract('\n        printOfflineReceipt(', '// OFFLINE-FIRST BOOT').replace(/^.*json_encode.*$/m,"'' +").replace(/@json\(.*?\)/,"'Fiction'");
const offline=Function('rec','skipReceipt','setTimeout',extract('if (!skipReceipt && this.autoPrintEnabled) {','this.clearCart();'));
const flush=()=>new Promise(r=>setImmediate(r));
function fixture(){
 const jobs=[],frames=[],calls=[],timer=(fn,ms)=>jobs.push({fn,ms});
 const fire=ms=>{const i=jobs.findIndex(j=>j.ms===ms);assert(i>=0,String(ms));jobs.splice(i,1)[0].fn()};
 const doc={createElement:()=>({style:{}}),body:{appendChild:f=>frames.push(f)}};
 const ui=Function('window','document','console','return ({'+methods+'})')({TXT:{}},doc,{log(){}});
 Object.assign(ui,{lastTransactionId:41,lastOrderId:41,autoPrintEnabled:true,autoKotEnabled:true,printConfirmAsk:true,
   $nextTick:f=>f(),queuePrintTimer:timer,openPrintConfirm(yes,no){this.yes=yes;this.no=no},
   fbrPrintGrace(){return new Promise(resolve=>{this.finishGrace=resolve})},
   trySilentPrint(p){calls.push(['bill',p.transaction_id]);return Promise.resolve({success:true})},
   showToast(){},_printViaIframe(id,url,size,done){calls.push(['bill',Number(url.split('/')[3])]);done?.()},
   printKitchenTicket(id,cb,held){calls.push(['slip',id,held])},r2:x=>x});
 return {ui,fire,timer,calls,frames,jobs}
}
for(const point of ['confirm','timer','grace'])for(const silent of [true,false])for(const kot of [true,false]){
 test('online '+[point,silent,kot].join(' '),async()=>{
   const {ui,fire,calls,jobs}=fixture();
   ui.silentBillPrint=silent;ui.autoKotEnabled=kot;
   const change=()=>{ui.lastTransactionId=82;ui.lastOrderId=82};
   ui.runAutoPrintChain(41,false);
   if(point==='confirm')change();
   ui.yes();if(point==='timer')change();
   fire(150);if(point==='grace')change();
   ui.finishGrace?.();await flush();if(kot)fire(80);
   assert.deepEqual(calls,kot?[['bill',41],['slip',41,false]]:[['bill',41]]);
   assert.equal(jobs.length,0);
 });
}
test('held ID and receipt ID stay independent',async()=>{
 const {ui,fire,calls}=fixture();
 ui.runAutoPrintChain(73,true);ui.lastTransactionId=82;ui.yes();fire(150);
 ui.finishGrace?.();await flush();fire(80);
 assert.deepEqual(calls,[['bill',41],['slip',73,true]]);
});
test('decline customer receipt keeps original slip',()=>{
 const {ui,fire,calls}=fixture();ui.runAutoPrintChain(41,false);ui.lastOrderId=82;ui.lastTransactionId=82;
 ui.no();fire(150);assert.deepEqual(calls,[['slip',41,false]]);
});
for(const point of ['beforeYes','afterYes','direct','edited','cleared','declined']){
 test('offline '+point,()=>{
   const {ui,timer,fire,frames,jobs}=fixture();
   const rec={uuid:'aaaaaaaa-1',queued_at:1,customer:'Alpha',method:'cash',total:9,items:[{name:'First',qty:1,price:9}]};
   ui.lastOfflineRec=rec;ui.printConfirmAsk=point!=='direct';
   const change=()=>{ui.lastOfflineRec={...rec,uuid:'bbbbbbbb-2',customer:'Beta',items:[]}};
   offline.call(ui,rec,false,timer);
   if(point==='declined'){assert.equal(jobs.length,0);return}
   if(point==='beforeYes')change();
   if(ui.printConfirmAsk)ui.yes();
   if(point==='afterYes'||point==='direct')change();
   if(point==='edited'){rec.items[0].name='Second';rec.total=99}
   if(point==='cleared')ui.lastOfflineRec=null;
   fire(400);
   if(point==='cleared'){assert.equal(frames.length,0);return}
   assert.equal(frames.length,1);
   const html=frames[0].srcdoc;
   for(const text of ['OFFLINE-AAAAAAAA','First','Alpha','Rs. 9<'])assert.ok(html.includes(text),text);
   assert.doesNotMatch(html,/Second|Beta|BBBBBBBB/);
 });
}
