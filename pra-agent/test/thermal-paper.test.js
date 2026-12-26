'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const { normalizePaperProfiles, measuredPageSize } = require('../src/thermal-paper');

test('paper profiles preserve supported modes and exact queue names', () => {
  assert.deepEqual(normalizePaperProfiles(null), {});
  assert.deepEqual(normalizePaperProfiles(['58']), {});
  const profiles = {'Kitchen (1)': 58, Counter: 80, Receipt: 'receipt', Office: 'driver'};
  assert.deepEqual(normalizePaperProfiles({...profiles, 'POS-58': '58', A4: 210, Invalid: 'auto', '': 58}), profiles);
  assert.equal(Object.getPrototypeOf(normalizePaperProfiles(JSON.parse('{"__proto__":58}'))), Object.prototype);
});
test('measured page includes footer allowance without imposing multi-metre driver length', () => {
  assert.deepEqual(measuredPageSize(58, 96), {width:58000,height:29000});
  assert.deepEqual(measuredPageSize(80, 960), {width:80000,height:257000});
  assert.deepEqual(measuredPageSize(58, 1), {width:58000,height:20000});
  for (const invalid of [NaN, Infinity, -1, 0, 100000]) assert.throws(() => measuredPageSize(58,invalid));
  assert.throws(() => measuredPageSize(210,96));
});

test('real settings IPC preserves PC profiles across legacy saves and separate companies', async () => {
  const fs=require('node:fs');const vm=require('node:vm');const path=require('node:path');
  const main=fs.readFileSync(path.join(__dirname,'../main.js'),'utf8');
  const source=main.slice(main.indexOf("ipcMain.handle('get-config'"),main.indexOf('// Task 1187: enumerate this PC'));
  const savedProfiles = {Kitchen: 58, 'Offline receipt queue': 'receipt', Office: 'driver'};
  const data={printerPaperProfiles:savedProfiles,config:{companyId:'first',receiptPrinter:'Kitchen'}};
  const handlers = {};
  const startedScopes = [];
  const refreshedScopes = [];
  let active;
  vm.runInNewContext(source,{
    ipcMain:{handle:(name,fn)=>{handlers[name]=fn;}},
    store:{get:(key,fallback)=>data[key]??fallback,set:(key,value)=>{data[key]=value;}},
    normalizePaperProfiles,setPaperProfiles:value=>{active=value;},
    getMigratedAgentConfig:()=>data.config,canonicalAgentServerUrl:value=>value,
    DEFAULT_SERVER_URL:'http://127.0.0.1',stopAgent:()=>{},withAppMeta:value=>value,
    startAgent: scope => { startedScopes.push(scope); },
    refreshConnectLocalCapabilities: scope => { refreshedScopes.push(scope); },
    updateHandoff:false, sendStatusUpdate:()=>{},handleAgentUpdate:()=>{},
  });
  await handlers['save-config'](null,{companyId:'second',receiptPrinter:'Counter'});
  assert.deepEqual(data.printerPaperProfiles, savedProfiles);
  assert.deepEqual(handlers['get-config']().printerPaperProfiles, savedProfiles);
  const updatedProfiles = {...savedProfiles, Kitchen: 80};
  await handlers['save-config'](null,{companyId:'second',receiptPrinter:'Counter',printerPaperProfiles:updatedProfiles});
  assert.deepEqual(data.printerPaperProfiles, updatedProfiles);
  assert.deepEqual(handlers['get-config']().printerPaperProfiles, updatedProfiles);
  assert.deepEqual(active, updatedProfiles);
  assert.equal(Object.hasOwn(data.config,'printerPaperProfiles'),false,'never store physical queue settings in company configuration');
  await handlers['save-config'](null,{companyId:'second',receiptPrinter:'Counter',printerPaperProfiles:{}});
  assert.deepEqual(data.printerPaperProfiles,{});
  assert.equal(startedScopes.length, 3);
  assert.equal(refreshedScopes.length, startedScopes.length);
  for (const [index, scope] of startedScopes.entries()) {
    assert.equal(scope.companyId, 'second');
    assert.strictEqual(refreshedScopes[index], scope);
  }
});
