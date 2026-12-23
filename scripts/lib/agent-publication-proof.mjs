// Packaging can overlap deployment. Publication requires the protected run's
// original attempt, exact live verification and acknowledged relay callback.
const repository = 'jawadrao5555-alt/taxnest';
const title = /^Deploy Production — approval ([0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}) — nonce [0-9a-f]{32}$/;
const required = [
    ['Refuse stale / non-tip SHA','Verify relay provenance (OIDC-bound registered run)'],
    ['Deploy main commit to production','Deploy exact commit over SSH','Post-deploy live verification (SHA + NestPOS markers)'],
    ['Report deployment outcome to approval relay','POST outcome callback'],
];
const success = row => row?.status === 'completed' && row.conclusion === 'success';
function check(value) {
    if (!value) throw Error('Agent publication refused: missing or inconsistent protected deployment evidence');
}
export async function authorize(env,read,pause,attempts=90) {
    const sha=env.SOURCE_SHA;
    const manual=env.GITHUB_EVENT_NAME==='workflow_dispatch';
    check(env.GITHUB_REPOSITORY===repository && env.GITHUB_REF==='refs/heads/main' &&
        /^[0-9a-f]{40}$/.test(sha) && sha===env.GITHUB_SHA &&
        (manual ? !!env.APPROVAL_ID : env.GITHUB_EVENT_NAME==='push'));
    for (let i=0;i<attempts;i++) {
        const response=await read('actions/workflows/deploy-production.yml/runs?branch=main&event=workflow_dispatch&head_sha='+sha+'&per_page=100');
        check(Array.isArray(response.workflow_runs));
        const run=response.workflow_runs.find(row=>row.head_sha===sha &&
            (!manual || title.exec(row.display_title)?.[1]===env.APPROVAL_ID));
        if (!run || ['queued','waiting','pending','requested','in_progress'].includes(run.status)) {
            if (i+1<attempts) await pause();
            continue;
        }
        check(success(run) && run.run_attempt===1 && run.head_branch==='main' &&
            run.repository?.full_name===repository && run.head_repository?.full_name===repository &&
            run.event==='workflow_dispatch' && run.path==='.github/workflows/deploy-production.yml' &&
            title.test(run.display_title) && Number.isSafeInteger(run.id));
        const {jobs}=await read('actions/runs/'+run.id+'/attempts/1/jobs?per_page=100');
        for (const [name,...steps] of required) {
            const matches=jobs.filter(job=>job.name===name);
            const job=matches[0];
            check(matches.length===1 && success(job) && job.run_id===run.id && job.head_sha===sha &&
                steps.every(step=>job.steps.some(s=>s.name===step && success(s))));
        }
        const current=await read('actions/runs/'+run.id);
        check(current.id===run.id && current.run_attempt===1 && current.head_sha===sha && success(current));
        check((await read('commits/main')).sha===sha);
        return run.id;
    }
    throw Error('Agent publication withheld while protected deployment is pending or missing');
}
export async function requireDeployment() {
    const read=async path=>{
        const reply=await fetch('https://api.github.com/repos/'+repository+'/'+path,{
            redirect:'error',signal:AbortSignal.timeout(20000),
            headers:{Authorization:'Bearer '+process.env.GH_TOKEN,Accept:'application/vnd.github+json'}
        });
        if (!reply.ok) throw Error('Deployment evidence unavailable, HTTP '+reply.status);
        return reply.json();
    };
    const id=await authorize(process.env,read,()=>new Promise(r=>setTimeout(r,20000)));
    console.log('Production verified for '+process.env.SOURCE_SHA+' by protected run '+id);
}
