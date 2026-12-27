const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict'),test=require('node:test');
const blade=fs.readFileSync('resources/views/fbr-pos/khata.blade.php','utf8');
function setup(){
 const calls=[];
 const fetch=(url,opts)=>new Promise((resolve,reject)=>calls.push({url,opts,resolve,reject}));
 const start=blade.includes('        closeLedger() {')?'        closeLedger() {':'        async openLedger(id)';
 const s=vm.runInNewContext('({'+blade.slice(blade.indexOf('        showLedger: false,'),blade.indexOf('        toggleBucket('))+blade.slice(blade.indexOf(start),blade.indexOf('\n    };',blade.indexOf(start)))+'})',{fetch});
 return {s,calls,close:()=>s.closeLedger?s.closeLedger():s.showLedger=false};
}
const body=id=>({success:true,customer:{id,khata_balance:0},entries:[{id:id*10}]});
const ok=id=>({ok:true,json:async()=>body(id)});
test('late first ledger cannot replace second',async()=>{
 const {s,calls,close}=setup(),a=s.openLedger(11); close();const b=s.openLedger(22);
 calls[1].resolve(ok(22));await b;calls[0].resolve(ok(11));await a;
 assert.equal(s.ledgerCustomer.id,22);assert.equal(s.ledgerEntries[0].id,220);
});
test('stale parsed response cannot end newer loading',async()=>{
 const {s,calls,close}=setup();let release,ready;
 const started=new Promise(r=>ready=r),a=s.openLedger(11);
 calls[0].resolve({ok:true,json:()=>new Promise(r=>{release=r;ready()})});await started;
 close(); const b=s.openLedger(11); release(body(11));await a;assert.equal(s.ledgerLoading,true);
 calls[1].resolve(ok(11));await b;assert.equal(s.ledgerCustomer.id,11);
});
test('dismiss invalidates hidden state',async()=>{
 const {s,calls,close}=setup(),a=s.openLedger(11);close();calls[0].resolve(ok(11));await a;
 assert.equal(s.showLedger,false);assert.equal(s.ledgerEntries.length,0);assert.equal(s.ledgerLoading,false);
});
test('HTTP error, retry same customer and empty success',async()=>{
 const {s,calls}=setup(),a=s.openLedger(11);calls[0].resolve({ok:false,json:async()=>({success:false})});await a;
 assert.equal(s.ledgerFailed,true);assert.equal(s.ledgerLoading,false);
 const b=s.openLedger(s.ledgerRequestedId);assert.equal(calls[0].url,calls[1].url);
 calls[1].resolve({ok:true,json:async()=>({...body(11),entries:[]})});await b;
 assert.equal(s.ledgerFailed,false);assert.equal(s.ledgerEntries.length,0);assert.equal(s.ledgerCustomer.id,11);
});
test('wrong customer rejected',async()=>{
 const {s,calls}=setup(),a=s.openLedger(11);calls[0].resolve(ok(22));await a;
 assert.equal(s.ledgerEntries.length,0);assert.equal(s.ledgerFailed,true);
});
test('late rejection cannot end newer loading',async()=>{
 const {s,calls,close}=setup(),a=s.openLedger(11);close();const b=s.openLedger(22);calls[0].reject(Error());await a;
 assert.equal(s.ledgerLoading,true);calls[1].resolve(ok(22));await b;assert.equal(s.ledgerFailed,false);
});
test('ordinary GET id, zero balance and rows',async()=>{
 const {s,calls}=setup(),a=s.openLedger(11);assert.ok(calls[0].url.endsWith('/11/ledger'));assert.equal(calls[0].opts.method,undefined);
 calls[0].resolve(ok(11));await a;assert.equal(s.ledgerCustomer.khata_balance,0);assert.equal(s.ledgerEntries[0].id,110);
});
