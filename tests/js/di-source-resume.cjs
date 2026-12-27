// Run from project root with node tests/js/di-source-resume.cjs
const assert = require('node:assert/strict');
const view = require('node:fs').readFileSync('resources/views/invoice/source-import-review.blade.php','utf8');
const handler = view.match(/@click="([^"]+)">Create \/ resume drafts/)[1]
    .replaceAll('{{ $batch->id }}','42').replaceAll('{{ csrf_token() }}','test');
const click = Function('state','fetch','with(state){'+handler+'}');
const good = {success:true,batch_id:42,status:'queued'};
async function check(d,expected,ok=true,twice=false) {
    const state={busy:false,message:'previous'};
    let calls=0;
    const mock = async (url,init)=>{
        calls++;
        assert.equal(url,'/invoices/import/42/process');
        assert.equal(init.method,'POST');
        assert.equal(init.headers['X-CSRF-TOKEN'],'test');
        if (d==='offline') throw Error();
        return {ok,json:async()=>{ if(d==='html') throw SyntaxError(); return d; }};
    };
    click(state,mock);
    assert.equal(state.busy,true);
    if(twice) click(state,mock);
    await new Promise(resolve=>setImmediate(resolve));
    assert.equal(calls,1);
    assert.equal(state.busy,false);
    assert.match(state.message,expected);
}
(async()=>{
    for(const bad of [{},null,{...good,success:false},{...good,success:'true'},
        {...good,batch_id:43},{...good,batch_id:[42]},{...good,batch_id:undefined},
        {...good,status:'validated'},{...good,status:undefined},'html','offline']) {
        await check(bad,/unconfirmed/);
    }
    await check(good,/unconfirmed/,false);
    await check({error:'Already processing'},/^Already processing$/,false);
    await check(good,/queued/,true,true);
    await check({...good,batch_id:'42',status:'processing'},/in progress/);
    await check({...good,status:'completed'},/completed.*failed rows/);
    await check({...good,status:'failed'},/processing failed/);
    const form = view.split('/source-review"')[1].split('</form>')[0];
    assert.deepEqual([...form.matchAll(/name="review_action" value="(\w+)"/g)].map(m=>m[1]),['refresh','approve']);
    assert.match(form,/type="checkbox" name="approve" value="1"/);
    console.log('17 mocked response cases and submitter markup passed');
})().catch(err=>{console.error(err);process.exitCode=1;});
