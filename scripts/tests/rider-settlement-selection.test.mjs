import test from 'node:test';import assert from 'node:assert/strict';import fs from 'node:fs';import vm from 'node:vm';
const sandbox={module:{exports:{}}};vm.runInNewContext(fs.readFileSync(new URL('../../public/js/rider-settlement-selection.js',import.meta.url),'utf8'),sandbox);const api=sandbox.module.exports;
const fixture=()=>{const items=[{checked:false},{checked:false},{checked:false},{checked:true,disabled:true}];return{items,form:{querySelectorAll:()=>items}}};
test('select all then omit a bill submits only intended enabled selections',()=>{const {items,form}=fixture();api.selectAll(form,true);assert.deepEqual({...api.selection(form)},{count:3,selected:3});items[1].checked=false;assert.deepEqual({...api.selection(form)},{count:3,selected:2});assert.equal(items[3].checked,true);api.selectAll(form,false);assert.deepEqual({...api.selection(form)},{count:3,selected:0});});
test('confirmation states count/cash; cancellation prevents submit without changing selection',()=>{const {form}=fixture();api.selectAll(form,true);let message;assert.equal(api.confirmSelection(form,900,1500,false,text=>{message=text;return false;},'Receive :amount for :count bills'),false);assert.equal(message,'Receive 900 for 3 bills');assert.equal(api.selection(form).selected,3);assert.equal(api.confirmSelection(form,1500,1500,false,()=>true,'Confirm :count :amount'),true);});
test('empty, invalid, over-received and prepaid-pending states cannot confirm',()=>{const {form}=fixture();let calls=0;const confirm=()=>{calls++;return true;};api.confirmSelection(form,100,100,false,confirm,'test');api.selectAll(form,true);for(const [amount,total,pending]of [[0,100,false],[101,100,false],['invalid',100,false],[100,100,true]])assert.equal(api.confirmSelection(form,amount,total,pending,confirm,'test'),false);assert.equal(calls,0);});

test('native form data packs more than a thousand bill IDs without individual PHP form inputs', () => {
  const items = Array.from({ length: 1001 }, (_, i) => ({ checked: true, value: String(i + 1) }));
  items.push({ checked: true, disabled: true, value: 'not-eligible' });
  const form = { querySelectorAll: () => items };
  const data = new Map([['bill_ids[]', '1']]);
  api.packSelection(form, data, 125625.5);
  assert.equal(data.has('bill_ids[]'), false);
  assert.equal(data.get('expected_outstanding'), '125625.50');
  assert.deepEqual(JSON.parse(data.get('bill_selection')), items.slice(0, 1001).map(item => item.value));
});
