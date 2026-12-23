import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import {authorize} from '../lib/agent-publication-proof.mjs';
const sha='a'.repeat(40), approval='12345678-1234-1234-1234-123456789abc';
const repo={full_name:'jawadrao5555-alt/taxnest'};
function fixture(event) {
    const env={GITHUB_REPOSITORY:repo.full_name,GITHUB_EVENT_NAME:event,GITHUB_REF:'refs/heads/main',
        SOURCE_SHA:sha,GITHUB_SHA:sha,APPROVAL_ID:event==='push'?'':approval};
    const ok={conclusion:'success',status:'completed'};
    const run={...ok,id:75,run_attempt:1,head_sha:sha,head_branch:'main',repository:repo,head_repository:repo,
        event:'workflow_dispatch',path:'.github/workflows/deploy-production.yml',
        display_title:'Deploy Production — approval '+approval+' — nonce '+'1'.repeat(32)};
    const jobs=[
        ['Refuse stale / non-tip SHA','Verify relay provenance (OIDC-bound registered run)'],
        ['Deploy main commit to production','Deploy exact commit over SSH','Post-deploy live verification (SHA + NestPOS markers)'],
        ['Report deployment outcome to approval relay','POST outcome callback']
    ].map(([name,...steps])=>({...ok,name,head_sha:sha,run_id:75,steps:steps.map(name=>({...ok,name}))}));
    const tip={sha};
    const read=async path=>path.startsWith('actions/workflows/')?{workflow_runs:[run]}:
        path.includes('/attempts/')?{jobs}:path==='commits/main'?tip:run;
    return {env,run,jobs,tip,read};
}
for (const event of ['push','workflow_dispatch']) {
    test(event+' must wait for protected callback and exact tip',async()=>{
        const f=fixture(event);
        f.run.status='in_progress';
        await assert.rejects(authorize(f.env,f.read,async()=>{},1));
        assert.equal(await authorize(f.env,f.read,async()=>{f.run.status='completed';},2),75);
        for(const change of [f=>f.run.head_sha='b'.repeat(40),f=>f.tip.sha='other',f=>f.run.run_attempt=2,
            f=>f.run.conclusion='failure',f=>f.jobs[0].steps[0].conclusion='skipped',
            f=>f.jobs[1].steps.pop(),f=>f.jobs[2].steps[0].conclusion='failure',f=>f.run.display_title='manual',
            f=>f.env.GITHUB_REF='refs/heads/topic',f=>f.jobs[2].head_sha='wrong',f=>f.env.GITHUB_SHA='wrong',
            ...(event==='workflow_dispatch'?[f=>f.env.APPROVAL_ID='',f=>f.env.APPROVAL_ID='other']:[])]) {
            const b=fixture(event);change(b);await assert.rejects(authorize(b.env,b.read,async()=>{},1));
        }
    });
}
test('both build triggers share one mandatory gate before the only uploader',()=>{
    const source=fs.readFileSync(new URL('../../.github/workflows/build-agent.yml',import.meta.url),'utf8');
    assert.match(source,/\n  push:/);assert.match(source,/\n  workflow_dispatch:/);
    assert.equal(source.match(/action-gh-release/g)?.length,1);
    assert.match(source,/node \.\.\/scripts\/agent-publication-gate\.mjs\n      - name: Upload to release/);
    assert.match(source,/steps\.production-proof\.outcome == 'success'/);
    assert.doesNotMatch(source,/continue-on-error/);
});
