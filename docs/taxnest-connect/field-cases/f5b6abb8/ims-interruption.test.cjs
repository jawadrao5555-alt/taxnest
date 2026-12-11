'use strict';
// From a clean checkout of the selected #521 commit, run
// node --test /path/to/ims-interruption.test.cjs
// Synthetic callbacks only. No provider, printer, pairing or fiscal writes.
const test = require('node:test');
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const path = require('node:path');
const git = (...args) => execFileSync('git', args, {encoding:'utf8'}).trim();
assert.equal(git('rev-parse','HEAD'),'f5b6abb8035a1abfb8a5edfdf451eddc84271698');
assert.equal(git('status','--porcelain','--untracked-files=all','--','pra-agent/src'),'');
const {createConnectReceiptPrinter} = require(path.resolve('pra-agent/src/connect-print-controller'));
const original = 'QA-INTERRUPTION-001';
const receipt = {reference:'28bd21e0-bee3-43c4-b03e-fdb936b75e08',service:'fbr_pos',
    environment:'sandbox',status:'ims_local_accepted',central_verification:'unknown',reported:false,
    fiscal_number:'IMS-123456',qr_payload:'IMS-123456'};
const png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

function fixture(fault) {
    const state = {scope:{},printer:'QA',grant:true,dialogs:0,reads:0,copies:[],fault};
    const abort = new AbortController();
    const handle = createConnectReceiptPrinter({
        getScope:()=>state.scope, getPrinter:()=>state.printer, scopeActive:()=>state.grant,
        printers:async()=>[{name:'QA'}],
        recover:async (scope,id)=>{
            assert.equal(scope,state.scope);
            assert.equal(id,original);
            state.reads++;
            if (state.reads===2) {
                if (fault==='abort') abort.abort();
                if (fault==='scope') state.scope={};
                if (fault==='grant') state.grant=false;
                if (fault==='printer') state.printer='Other';
                if (fault==='timeout') throw Error('simulated recovery timeout');
                if (fault==='reference') return {status:200,body:{...receipt,reference:'38bd21e0-bee3-43c4-b03e-fdb936b75e08'}};
                if (fault==='replacement') return {status:200,body:{...receipt,fiscal_number:'IMS-654321',qr_payload:'IMS-654321'}};
                if (fault==='qr') return {status:200,body:{...receipt,qr_payload:'IMS-654321'}};
            }
            return {status:200,body:receipt};
        },
        confirm:async()=>{state.dialogs++;return true;},
        qr:async value=>{assert.equal(value,receipt.qr_payload);return 'data:image/png;base64,'+png;},
        print:async(html,queue,kind,recheck)=>{
            if (!await recheck(queue)) return {success:false,preSpool:true};
            state.copies.push(html);
            if (state.fault==='driver') throw Error('simulated lost driver reply');
            return {success:true};
        }
    });
    state.request=()=>handle(original,abort.signal,true);
    return state;
}

for (const fault of ['abort','scope','grant','printer','timeout','qr']) {
    test('withhold print on '+fault+' during final recovery',async()=>{
        const s=fixture(fault);
        assert.equal(await s.request(),fault==='qr'?'no_acknowledgement':'unavailable');
        assert.deepEqual([s.dialogs,s.reads,s.copies.length],[1,2,0]);
    });
}
test('lost spool reply remains unknown until a separate attended reprint',async()=>{
    const s=fixture('driver');
    assert.equal(await s.request(),'print_outcome_unknown');
    assert.deepEqual([s.dialogs,s.reads,s.copies.length],[1,2,1]);
    s.fault=null;
    assert.equal(await s.request(),'sent_to_printer');
    assert.deepEqual([s.dialogs,s.reads,s.copies.length],[2,4,2]);
    assert.equal(s.copies[0],s.copies[1]);
    assert.match(s.copies[0],/Central verification: unknown/);
});

for (const fault of ['reference','replacement']) {
    test('reject a valid but different '+fault+' at the spool boundary',async()=>{
        const s=fixture(fault);
        assert.equal(await s.request(),'no_acknowledgement');
        assert.deepEqual([s.dialogs,s.reads,s.copies.length],[1,2,0]);
    });
}

test('overlapping requests cannot open a second dialog or spool twice',async()=>{
    const s=fixture(null);
    const results=await Promise.all([s.request(),s.request()]);
    assert.deepEqual(results,['sent_to_printer','unavailable']);
    assert.deepEqual([s.dialogs,s.reads,s.copies.length],[1,2,1]);
});
