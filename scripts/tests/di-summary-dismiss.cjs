// node scripts/tests/di-summary-dismiss.cjs
const assert = require('node:assert/strict');
const source = require('node:fs').readFileSync('resources/views/invoice/index.blade.php','utf8');
const method = source.match(/(?:async )?dismissBulkSummary\(\) \{[\s\S]*?\n        \},/)[0];
const build = Function('fetch','clearTimeout','return ({'+method+'})');
async function check(mode) {
    const calls=[], cleared=[];
    let finish;
    const response=new Promise(resolve=>{finish=resolve});
    const state=build(async (url,options)=>{
        calls.push([url,options]);
        await response;
        if(mode==='offline') throw Error();
        return {ok:mode!=='reject' && mode!=='late-error',json:async()=>{
            if(mode==='html') throw SyntaxError();
            return mode==='error'?{status:'error'}:mode==='empty'?null:{status:'ok'};
        }};
    },timer=>cleared.push(timer));
    const report={id:8,finished:true,active:false,failures:['synthetic']};
    Object.assign(state,{bulkProgress:report,bulkBatchKey:'8',bulkStarting:false,
        bulkDismissing:false,bulkError:'',bulkPollTimer:11,bulkHeaders:()=>({})});
    const pending=state.dismissBulkSummary();
    state.dismissBulkSummary();
    if(mode==='switched'||mode==='late-error'){
        state.bulkBatchKey='9';
        state.bulkProgress={id:9,active:true};
        state.bulkPollTimer=12;
    }
    finish();
    await pending;
    await new Promise(resolve=>setImmediate(resolve));
    if(mode==='reject') assert.equal(state.bulkProgress,report,'rejected acknowledgement lost summary');
    assert.equal(calls.length,1);
    assert.equal(calls[0][0],'/invoices/bulk-submit-ack');
    assert.equal(calls[0][1].method,'POST');
    assert.equal(state.bulkDismissing,false);
    if(mode==='success'){
        assert.equal(state.bulkProgress,null);
        assert.equal(state.bulkBatchKey,null);
        assert.deepEqual(cleared,[11]);
    } else {
        assert.deepEqual(cleared,[]);
        if(mode==='switched'||mode==='late-error'){
            assert.equal(state.bulkBatchKey,'9');
            assert.equal(state.bulkProgress.id,9);
            assert.equal(state.bulkError,'');
        } else {
            assert.equal(state.bulkProgress,report);
            assert.equal(state.bulkBatchKey,'8');
            assert.match(state.bulkError,/dismiss/i);
        }
    }
}
(async()=>{
    for(const mode of ['reject','error','empty','html','offline','success','switched','late-error']) await check(mode);
    console.log('8 mocked dismissal cases passed');
})().catch(e=>{console.error(e);process.exitCode=1;});
