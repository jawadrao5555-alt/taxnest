'use strict';
// Synthetic authenticated responses from AgentCoreSnapshotTest only.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const crypto = require('node:crypto');
const {LocalCoreDomain} = require('../../pra-agent/src/local-core/domain');
const {SnapshotSyncClient,canonicalJson} = require('../../pra-agent/src/local-core/snapshot-sync');
const docs = JSON.parse(fs.readFileSync(0,'utf8'));
const scope = docs[0].scope;
const dataDir = fs.mkdtempSync(require('node:path').join(require('node:os').tmpdir(),'counter-import-'));
const domain = new LocalCoreDomain({dataDir,encryptionKey:crypto.randomBytes(32),authorityScope:scope});
const sync = request => new SnapshotSyncClient({
    domain,request,scopeProvider:()=>scope,
    leaseProvider:()=>({scope,lease_id:1,token:'fixture'}),
    heartbeatProvider:()=>({positive:true,at_ms:Date.now()}),
}).sync();

(async()=>{
    try {
        const [first,second,repeat,midnight]=docs;
        assert.equal((await sync(async()=>first)).imported,true);
        assert.equal(domain.snapshot().settings.print.kot_paper,'58mm');
        assert.equal((await sync(async()=>second)).imported,true);
        assert.equal(domain.snapshot().settings.print.kot_paper,'80mm');
        assert.equal((await sync(async()=>repeat)).duplicate,true);
        assert.equal((await sync(async()=>midnight)).imported,true);
        assert.notDeepEqual(first.payload.cash_days,midnight.payload.cash_days);
        assert.deepEqual(domain.snapshot().cash_days,midnight.payload.cash_days);
        await assert.rejects(sync(async()=>first),{code:'stale_snapshot'});
        const changed = {...midnight,payload:second.payload};
        await assert.rejects(sync(async()=>changed),{code:'snapshot_hash_mismatch'});
        const {schema,revision,payload}=changed;
        changed.hash=crypto.createHash('sha256').update(canonicalJson({schema,revision,scope,payload})).digest('hex');
        await assert.rejects(sync(async()=>changed),{code:'snapshot_revision_conflict'});
        console.log('ordered');
    } finally {
        domain.close();
        fs.rmSync(dataDir,{recursive:true,force:true});
    }
})().catch(error=>{console.error(error.code || error.message);process.exitCode=1;});
