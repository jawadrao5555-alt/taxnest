'use strict';
const {test}=require('node:test'), assert=require('node:assert/strict'), fs=require('node:fs'),os=require('node:os'),path=require('node:path');
const {execFileSync}=require('node:child_process');
const {packageEvidence}=require('../../pra-agent/scripts/pr-package-evidence');
const {run,manifest}=require('../connect-field-windows-bundle.cjs');
async function fixture(t) {
  const dir=fs.mkdtempSync(path.join(os.tmpdir(),'connect-field-kit-'));t.after(()=>fs.rmSync(dir,{recursive:true,force:true}));
  const src=path.join(dir,'src'),dist=path.join(src,'pra-agent','dist');fs.mkdirSync(dist,{recursive:true});
  const git=(...a)=>execFileSync('git',a,{cwd:src,encoding:'utf8',stdio:['ignore','pipe','ignore']}).trim();
  git('init','--quiet');fs.writeFileSync(path.join(src,'pra-agent','package.json'),'{"version":"1.2.3"}');git('add','pra-agent/package.json');
  git('-c','user.name=QA','-c','user.email=qa@example.invalid','-c','commit.gpgsign=false','commit','--quiet','-m','fixture');
  const sha=git('rev-parse','HEAD'), files=['TaxNest-Agent-Setup-1.2.3.exe','TaxNest-PRA-Agent-Windows.zip'];
  files.forEach((n,i)=>fs.writeFileSync(path.join(dist,n),Buffer.alloc(1000000+i,65+i)));
  fs.writeFileSync(path.join(dist,'unrelated.txt'),'never stage');
  const x=await packageEvidence(src,sha);const approved=path.join(dir,'separate-manifest.json');
  fs.writeFileSync(approved,JSON.stringify({...x,unapproved_note:'PRIVATE_DO_NOT_COPY'}));
  return {dir,src,dist,sha,approved,files,out:path.join(dir,'transfer')};
}
test('stages only two previously approved outputs with a sanitized manifest and independently rechecks them',async t=>{
 const {src,sha,approved,out,files}=await fixture(t);
 await run(['stage',sha,approved,src,out]);
 assert.deepEqual(fs.readdirSync(out).sort(),[...files,'qa-build-manifest.json'].sort());
 assert(!fs.readFileSync(path.join(out,'qa-build-manifest.json'),'utf8').includes('PRIVATE_DO_NOT_COPY'));
 await run(['verify',sha,approved,out]);
 fs.writeFileSync(path.join(out,'unexpected.exe'),'unreviewed');
 await assert.rejects(run(['verify',sha,approved,out]),/only the two/);
 fs.unlinkSync(path.join(out,'unexpected.exe'));
 fs.writeFileSync(path.join(out,files[0]),Buffer.alloc(1000000,98));
 await assert.rejects(run(['verify',sha,approved,out]),/digest mismatch/);
});
test('refuses mismatched SHA, modified tracked source, and altered bytes before transfer',async t=>{
 const {src,sha,approved,out,dist,files}=await fixture(t);
 await assert.rejects(run(['stage','b'.repeat(40),approved,src,out]));
 fs.appendFileSync(path.join(src,'pra-agent','package.json'),' ');
 await assert.rejects(run(['stage',sha,approved,src,out]));assert(!fs.existsSync(out));
 fs.writeFileSync(path.join(src,'pra-agent','package.json'),'{"version":"1.2.3"}');
 fs.writeFileSync(path.join(dist,files[0]),Buffer.alloc(1000000,66));
 await assert.rejects(run(['stage',sha,approved,src,out]));assert(!fs.existsSync(out));
});
test('refuses existing destination, checkout-relative destination and symlink binaries',async t=>{
 const {src,sha,approved,out,dist,files}=await fixture(t);
 fs.mkdirSync(out);fs.writeFileSync(path.join(out,'existing'),'keep');
 await assert.rejects(run(['stage',sha,approved,src,out]));assert.equal(fs.readFileSync(path.join(out,'existing'),'utf8'),'keep');
 await assert.rejects(run(['stage',sha,approved,src,path.join(src,'transfer')]),/outside source/);
 if(process.platform!=='win32') {fs.renameSync(path.join(dist,files[0]),path.join(dist,'alternate'));fs.symlinkSync('alternate',path.join(dist,files[0]));await assert.rejects(run(['stage',sha,approved,src,path.join(path.dirname(out),'other')]),/undersized|Missing/);}
});
test('requires the currently selected SHA and an independent manifest without arbitrary filenames',async t=>{
 const {sha,approved}=await fixture(t);
 assert.throws(()=>manifest('ci-a066',sha));assert.throws(()=>manifest(approved,'b'.repeat(40)));
 assert.equal(manifest(approved,sha).source_sha,sha);
 const x=JSON.parse(fs.readFileSync(approved));x.assets[0].name='../unexpected';fs.writeFileSync(approved,JSON.stringify(x));
 assert.throws(()=>manifest(approved,sha));
});
test('received manifest cannot serve as its own approval, including a hard link',async t=>{
 const {dir,src,sha,approved,out}=await fixture(t);
 await run(['stage',sha,approved,src,out]);
 const received=path.join(out,'qa-build-manifest.json');
 await assert.rejects(run(['verify',sha,received,out]),/independent/);
 const alias=path.join(dir,'alias.json');
 fs.linkSync(received,alias);
 await assert.rejects(run(['verify',sha,alias,out]),/independent/);
 await run(['verify',sha,approved,out]);
});
