const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict'),test=require('node:test');
const v=fs.readFileSync('resources/views/fbr-pos/pharmacy/claims.blade.php','utf8');
const script=v.split('<script>')[1].split('</script>')[0];
function fixture(n=2) {
 const master={checked:false,indeterminate:false},rows=Array.from({length:n},(_,i)=>({value:11*(1+i),checked:false}));
 const form={querySelectorAll:s=>{assert.equal(s,'.ph-claim-box');return rows},querySelector:s=>{assert.equal(s,'[data-claim-all]');return master}};
 const other={checked:false};
 const ui=vm.runInNewContext(script+';pharmacyClaims()', {document:{querySelectorAll:()=>[...rows,other]}});
 const masterTag=v.split('\n').find(line=>line.includes('@change="toggleAll'));
 const rowTag=v.match(/<input[^>]*name="batch_ids\[\]"[^>]*>/)[0];
 function change(target,checked,tag){
  target.form=form;target.checked=checked;target.indeterminate=false;
  const expression=tag.match(/@change="([^"]+)"/)?.[1];
  if(expression)vm.runInNewContext(expression,{...ui,toggleAll:ui.toggleAll.bind(ui),syncAll:ui.syncAll?.bind(ui),$event:{target}});
 }
 return {master,other,rows,all:c=>change(master,c,masterTag),pick:(i,c)=>change(rows[i],c,rowTag),ids:()=>rows.filter(r=>r.checked).map(r=>r.value)};
}
test('header selects and clears displayed IDs',()=>{const f=fixture();f.all(true);assert.deepEqual(f.ids(),[11,22]);f.all(false);assert.deepEqual(f.ids(),[])});
test('one removed after all',()=>{const f=fixture();f.all(true);f.pick(0,false);assert.deepEqual(f.ids(),[22]);assert.equal(f.master.checked,false);assert.equal(f.master.indeterminate,true)});
test('manual none, partial, all and none',()=>{const f=fixture();f.pick(1,true);assert.equal(f.master.indeterminate,true);f.pick(0,true);assert.equal(f.master.checked,true);assert.equal(f.master.indeterminate,false);f.pick(0,false);f.pick(1,false);assert.equal(f.master.checked,false);assert.equal(f.master.indeterminate,false)});
test('single row',()=>{const f=fixture(1);f.pick(0,true);assert.equal(f.master.checked,true);assert.equal(f.master.indeterminate,false)});
test('300 displayed rows',()=>{const f=fixture(300);f.all(true);f.pick(299,false);assert.equal(f.ids().length,299);assert.equal(f.master.indeterminate,true)});
test('scope stays in one form',()=>{const f=fixture();f.all(true);assert.equal(f.other.checked,false)});
