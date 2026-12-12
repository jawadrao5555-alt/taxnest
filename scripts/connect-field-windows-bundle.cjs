'use strict';

// Stage or verify existing private QA bytes. Never installs, signs, builds, publishes, or contacts a host.
const fs = require('node:fs');
const path = require('node:path');
const crypto = require('node:crypto');
const { execFileSync } = require('node:child_process');
const { packageEvidence } = require('../pra-agent/scripts/pr-package-evidence');

function requireTrue(v, message) { if (!v) throw Error(message); }
function manifest(source, sha) {
  const st=fs.lstatSync(source);
  requireTrue(st.isFile() && st.size <= 8192,'Approved manifest must be a small regular file.');
  const x=JSON.parse(fs.readFileSync(source,'utf8'));
  requireTrue(typeof sha==='string' && /^[0-9a-f]{40}$/.test(sha) && x?.source_sha===sha &&
    x.schema_version===1 && x.product==='taxnest-pra-agent' && x.purpose==='disposable_pr_verification' &&
    typeof x.version==='string' && /^\d+\.\d+\.\d+$/.test(x.version) && Array.isArray(x.assets) &&
    x.assets.length===2,'Wrong source or unrecognized QA manifest.');
  const names=[`TaxNest-Agent-Setup-${x.version}.exe`,'TaxNest-PRA-Agent-Windows.zip'];
  requireTrue(x.assets.every((a,i)=>a?.name===names[i] && Number.isSafeInteger(a.size) && a.size>=1000000 &&
    /^[0-9a-f]{64}$/.test(a.sha256)),'Unrecognized package inventory.');
  // Reconstruct allowed fields. Never copy optional private data in a custodian manifest.
  return {schema_version:1,purpose:x.purpose,product:x.product,version:x.version,source_sha:sha,
    assets:x.assets.map(({name,size,sha256})=>({name,size,sha256}))};
}
async function verifyBytes(folder, expected) {
  for (const a of expected.assets) {
    const file=path.join(folder,a.name), st=fs.lstatSync(file);
    requireTrue(st.isFile() && st.size===a.size,'Package size or type mismatch.');
    const h=crypto.createHash('sha256'); let n=0;
    for await (const chunk of fs.createReadStream(file)) {h.update(chunk);n+=chunk.length;}
    requireTrue(n===a.size && h.digest('hex')===a.sha256,'Package digest mismatch.');
  }
}
async function run(argv) {
  const [mode,sha,approval,target,output]=argv;
  requireTrue((mode==='verify' && argv.length===4)||(mode==='stage' && argv.length===5),'Unexpected CLI arguments.');
  const x=manifest(approval,sha);
  if(mode==='verify') {
    const allowed=[...x.assets.map(a=>a.name), 'qa-build-manifest.json'].sort();
    requireTrue(fs.lstatSync(target).isDirectory() && JSON.stringify(fs.readdirSync(target).sort())===JSON.stringify(allowed),
      'Expected only the two approved files and transfer manifest.');
    const received=path.join(target,'qa-build-manifest.json');
    // Reject self-comparison even through a hard link or an aliased parent.
    // A distinct file still requires independent custodian approval.
    const a=fs.statSync(approval,{bigint:true}), b=fs.statSync(received,{bigint:true});
    requireTrue(a.dev!==b.dev || a.ino!==b.ino,'Use an independent approved manifest.');
    const transfer=manifest(received,sha);
    requireTrue(JSON.stringify(transfer)===JSON.stringify(x),'Transfer manifest differs from independent approval.');
    await verifyBytes(target,x);return;
  }
  const src=fs.realpathSync(target), dest=path.join(fs.realpathSync(path.dirname(path.resolve(output))),path.basename(output));
  const rel=path.relative(src,dest);requireTrue(rel==='..'||rel.startsWith('..'+path.sep)||path.isAbsolute(rel),'Destination must be outside source checkout.');
  execFileSync('git',['diff','--quiet','HEAD','--'],{cwd:src,stdio:'ignore'});
  const measured=await packageEvidence(src,sha);
  requireTrue(JSON.stringify(x)===JSON.stringify(measured),'Private build differs from the separately approved manifest.');
  fs.mkdirSync(dest,{mode:0o700}); // never replace or merge into an existing destination
  try {
    for (const a of x.assets) fs.copyFileSync(path.join(src,'pra-agent','dist',a.name),path.join(dest,a.name),fs.constants.COPYFILE_EXCL);
    await verifyBytes(dest,x);
    fs.writeFileSync(path.join(dest,'qa-build-manifest.json'),JSON.stringify(x,null,2)+'\n',{flag:'wx',mode:0o600});
  } catch(e) {fs.rmSync(dest,{recursive:true,force:true}); throw e;}
}
if(require.main===module) {
  if(process.argv[2]==='--help') {
    console.log('stage <candidate-sha> <independently-approved-manifest-path> <source-checkout> <new-private-folder>\nverify <candidate-sha> <independently-approved-manifest-path> <received-folder>');
  } else {
    run(process.argv.slice(2)).then(()=>console.log('Private QA package bytes match the approved manifest. No installation or release action performed.'))
      .catch(()=>{console.error('Private QA package check failed. Verify source SHA, independent manifest, bytes, and paths.');process.exitCode=2;});
  }
}
module.exports={run,manifest};
