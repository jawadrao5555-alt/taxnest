// Run from repo root with node scripts/tests/di-bulk-start-response.cjs
const assert = require('node:assert/strict');
const source = require('node:fs').readFileSync('resources/views/invoice/index.blade.php','utf8');
const method = source.match(/startBulkSubmit\(selectAll\) \{[\s\S]*?\n        \},(?=\s*stopBulkSubmit\()/)[0];
const batch = {id:42,active:true,finished:false};
const accepted = {status:'queued',batch_key:'42',batch};
const conflict = {...accepted,status:'already_running'};
async function run(status,data,attach=false,tab='draft',all=false) {
    const sent=[],alerts=[],polls=[];
    const mock = async (url,init)=>{
        sent.push([url,init.method,JSON.parse(init.body)]);
        if(status===0) throw Error('offline');
        return {status,ok:status>=200 && status<300,json:async()=>{
            if(data===undefined) throw SyntaxError();
            return data;
        }};
    };
    const code=method.replaceAll("{{ $tab === 'failed' ? 'failed' : 'draft' }}",tab);
    const state=Function('fetch','alert','return ({'+code+'})')(mock,msg=>alerts.push(msg));
    Object.assign(state,{bulkStarting:false,bulkRunning:()=>false,bulkHeaders:()=>({}),
        bulkSelected:['7'],bulkBatchKey:null,bulkProgress:null,scheduleBulkPoll:n=>polls.push(n)});
    state.startBulkSubmit(all);
    state.startBulkSubmit(all);
    await new Promise(resolve=>setImmediate(resolve));
    const body=all?{select_all_drafts:true,status:tab}:{invoice_ids:[7],status:tab};
    assert.deepEqual(sent,[['/invoices/bulk-submit','POST',body]]);
    assert.equal(state.bulkStarting,false);
    assert.deepEqual(state.bulkSelected,attach?[]:['7'],'selection for '+status+' '+JSON.stringify(data));
    assert.equal(state.bulkBatchKey,attach?'42':null);
    assert.equal(state.bulkProgress,attach?data.batch:null);
    assert.deepEqual(polls,attach?[1200]:[]);
    assert.equal(alerts.length,attach?0:1);
}
(async()=>{
    await run(409,{...conflict,batch_key:'43'},false,'failed');
    await run(409,{...conflict,batch_key:'0'});
    await run(409,{...conflict,batch_key:['42']});
    await run(409,{...conflict,batch:{id:42,active:false,finished:true}});
    await run(409,accepted);
    await run(200,conflict);
    await run(200,{...accepted,status:'error'});
    await run(200,{...accepted,batch:null});
    await run(200,{...accepted,batch:{...batch,finished:true}});
    await run(422,{status:'error',message:'No eligible drafts.'});
    await run(500,accepted);
    await run(200,undefined);
    await run(200,null);
    await run(0,null);
    await run(200,accepted,true);
    await run(409,conflict,true,'failed');
    await run(200,{...accepted,batch:{id:42,active:false,finished:true}},true,'draft',true);
    console.log('17 mock cases passed');
})().catch(e=>{console.error(e);process.exitCode=1;});
