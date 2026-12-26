'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const {renewCounter} = require('../src/local-core/counter-renewal');
const crypto = require('crypto');

function fixture(branch_id) {
    const clock = Date.parse('2026-12-23T04:00:00Z');
    const identity = {branch_id, company_id:'11', user_id:'18'};
    const scope = {...identity,device_id:'counter'};
    const lease = {lease_id:9,token:'fixture-only',head_office:branch_id==='0',scope,
        expires_at:new Date(clock+300000).toISOString(),allowed_actions:['order.hold','order.settle'],
        chain:{next_sequence:1,prev_hash:'0'.repeat(64),signing_secret:Buffer.alloc(32,1).toString('base64url')}};
    const sessionBinding = {key:'1'.repeat(64),name:'fixture'};
    const data = {...identity,success:true,desktop_resume:{...sessionBinding},renewed_from:'9',
        lease:{...lease,lease_id:10,scope:{...scope},expires_at:new Date(clock+43200000).toISOString()}};
    const recorded = [];
    const session = {fetch:async (url,opts)=>{
        recorded.push([url,opts.headers]);
        return {ok:true,json:async()=>data};
    }};
    const current = {...identity,lease,device_uid:'counter',sessionBinding,webContents:{session}};
    const actors = [];
    const runtime = {domain:{registerActorSession(actor){actors.push(actor);}}};
    const calls = [];
    return {clock,data,current,runtime,actors,recorded,calls,session,origin:'https://shop.invalid',now:()=>clock,
        stillCurrent:()=>true,invalidate:()=>calls.push('invalidate'),capture:()=>calls.push('capture')};
}

for (const branch of ['0','2']) {
    test('online renewal rotates only the enrolled actor '+branch,async()=>{
        const f=fixture(branch);
        assert.equal(await renewCounter(f),true);
        assert.equal(f.actors[0].head_office,branch==='0');
        assert.equal(f.actors[0].expires_at_ms,f.clock+43200000);
        assert.equal(f.current.lease.lease_id,10);
        assert.deepEqual(f.calls,['capture']);
        assert.equal(f.recorded[0][1]['X-NestPOS-Renew-Proof'],
            crypto.createHmac('sha256',f.current.sessionBinding.key).update('renew:9').digest('hex'));
        assert.equal(await renewCounter(f),false);
        assert.equal(f.recorded.length,1);
    });
    test('renewal keeps queued originals and rotates the real journal signer '+branch,async t=>{
        const f=fixture(branch);
        const fs=require('node:fs');
        const dataDir=fs.mkdtempSync(require('node:path').join(require('node:os').tmpdir(),'rotation-'));
        const {LocalCoreDomain}=require('../src/local-core/domain-engine');
        const old=f.current.lease;
        // Use an already-permitted synthetic journal action to verify chain rotation.
        const scope=old.scope;
        const domain=new LocalCoreDomain({dataDir,encryptionKey:crypto.randomBytes(32),authorityScope:scope,
            now:f.now,authority:{...old,...old.chain,owner:true,allowed_actions:['print.enqueue']}});
        t.after(()=>{domain.close();fs.rmSync(dataDir,{recursive:true,force:true});});
        f.runtime.domain=domain;
        f.data.lease.allowed_actions=['order.settle','print.enqueue'];
        const enqueue=id=>domain.execute({v:1,type:'print.enqueue',id,aggregate_id:id,expected_revision:0,
            at_ms:f.clock,scope,payload:{document:{text:'fixture'}}});
        enqueue('before-rotation');
        const prior=domain.eventStore.pending(10)[0];
        assert.equal(await renewCounter(f),true);
        enqueue('after-rotation');
        const events=domain.eventStore.pending(10);
        assert.deepEqual(events[0],prior);
        assert.deepEqual(events.map(e=>e.scope_lease_id),[9,10]);
        assert.equal(events[1].lease_chain.sequence,1);
    });
    test('WAN hangs, a second heartbeat and logout cannot rotate '+branch,async()=>{
        const f=fixture(branch);
        let release;
        f.session.fetch=()=>new Promise(resolve=>{release=resolve;});
        let current=true;
        f.stillCurrent=()=>current;
        const pending=renewCounter(f);
        assert.equal(await renewCounter(f),false);
        assert.equal(f.current.lease.lease_id,9);
        current=false;
        release({ok:true,json:async()=>f.data});
        assert.equal(await pending,false);
        assert.deepEqual(f.actors,[]);
        assert.deepEqual(f.calls,[]);
    });
    test('expiry, revoked access, different login, tenant, branch or PC never extend '+branch,async()=>{
        const expired=fixture(branch);
        expired.now=()=>expired.clock+300000;
        assert.equal(await renewCounter(expired),false);
        assert.equal(expired.recorded.length,0);
        for (const change of [f=>f.data.desktop_resume.key='other',
            f=>f.session.fetch=async()=>({status:403}),
            ...Object.keys(expired.data.lease.scope).map(k=>f=>f.data.lease.scope[k]='other')]) {
            const f=fixture(branch);
            change(f);
            assert.equal(await renewCounter(f),false);
            assert.deepEqual(f.actors,[]);
            assert.deepEqual(f.calls,['invalidate']);
        }
    });
}
