'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const vm = require('node:vm');
const { createRequire } = require('node:module');
const { DiagnosticBuffer, SAMPLE_MS } = require('../src/diagnostic-buffer');
const source = path.resolve(__dirname, '../src/agent.js');
const actualRequire = createRequire(source);
const tick = () => new Promise(resolve => setImmediate(resolve));

function harness(t) {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'pra-beat-evidence-'));
  t.after(() => fs.rmSync(root, {recursive:true, force:true}));
  let clock = Date.parse('2026-11-03T12:00:00Z');
  const requests = [];
  const axios = {get:async()=>({data:{invoices:[]}}), post:(url,body)=>new Promise((resolve,reject)=>requests.push({url,body,resolve,reject}))};
  const box = {module:{exports:{}}, console:{log(){}}, process, Buffer, Date, setTimeout:()=>1, clearTimeout(){}, setInterval:()=>1, clearInterval(){},
    require(name) {
      if(name==='axios')return axios;
      if(name==='./ims-discovery')return {discover:async()=>[]};
      if(name==='./pra-ims-bridge')return {createBridge:()=>async()=>{}};
      if(name==='os')return {...os,homedir:()=>root};
      if(name==='./printer')return {startPrinting(){},stopPrinting(){},getPrintStatus:()=>({}),reportPrinters:async()=>{},nudgePrintPoll(){}};
      if(name==='./diagnostic-buffer')return {DiagnosticBuffer:class extends DiagnosticBuffer {constructor(dir,c){super(dir,c,()=>clock);}}};
      return actualRequire(name);
    }};
  vm.runInNewContext(fs.readFileSync(source,'utf8'),box,{filename:source});
  const agent=box.module.exports;
  const config={serverUrl:'https://synthetic.invalid/api/agent',companyId:1,deviceUid:'device-one',apiKey:'synthetic-key'};
  const buffer=(c=config)=>new DiagnosticBuffer(path.join(root,'.taxnest-pra-agent'),c,()=>clock);
  const reply=(request,accepted)=>request.resolve({data:{company:{id:request.body.company_id},diagnostic_evidence_ack:{version:1,stream_id:request.body.diagnostic_evidence.stream_id,accepted}}});
  t.after(()=>agent.stopAgent());
  agent.setHeartbeatExtraProvider(()=>({agent_diagnostics:{printer:{printing_enabled:true,healthy:false,printers_reported:2},queue:{pending_callbacks:3,last_sync_at:'2026-11-03T12:00:00Z'}}}));
  return {agent,config,requests,buffer,reply,advance:()=>{clock+=SAMPLE_MS;},spool: (text)=> {
    const file=path.join(root,'.taxnest-pra-agent','pending-callbacks.json');
    fs.mkdirSync(path.dirname(file),{recursive:true});
    fs.writeFileSync(file,text);
  }};
}

test('actual heartbeat retains offline samples and only removes server-acknowledged evidence',async t=>{
  const h=harness(t);h.agent.startAgent(h.config);await tick();
  assert.equal(h.requests[0].body.diagnostic_evidence.events.length,0);
  h.reply(h.requests[0],[]);await tick();
  h.advance();h.agent.wakeAgent();await tick();
  const failed=h.requests[1];assert.equal(failed.body.diagnostic_evidence.events[0].pending_callbacks,0);
  failed.reject(new Error('Synthetic network cut'));await tick();
  assert.equal(h.buffer().batch().events.length,1);
  h.advance();h.agent.wakeAgent();await tick();
  assert.equal(h.requests[2].body.diagnostic_evidence.events.length,2);
  h.reply(h.requests[2],[1]);await tick();
  assert.deepEqual(h.buffer().batch().events.map(e=>e.sequence),[2]);
  assert.equal(h.agent.getStatus().connected,true);
});

test('late acknowledgement after company switch cannot consume either pairing buffer',async t=>{
  const h=harness(t);h.agent.startAgent(h.config);await tick();h.reply(h.requests[0],[]);await tick();
  h.advance();h.agent.wakeAgent();await tick();const old=h.requests[1];
  const next={...h.config,companyId:2,deviceUid:'device-two',apiKey:'other-synthetic-key'};
  h.agent.startAgent(next);await tick();
  h.reply(old,[1]);await tick();
  assert.equal(h.buffer().batch().events.length,1);
  assert.equal(h.buffer(next).state.enabled,false);
  h.reply(h.requests[2],[]);await tick();
  assert.equal(h.buffer(next).state.enabled,true);
  assert.equal(h.agent.getStatus().serverInfo.id,2);
});


function assertQueueEvidence(queue, count) {
  // Reject any payload beyond the public diagnostics contract, including nested data.
  assert.deepEqual(Object.keys(queue).sort(), ['last_sync_at', 'pending_callbacks', 'sampled_at']);
  assert.equal(queue.pending_callbacks, count);
  assert.equal(queue.last_sync_at, '2026-11-03T12:00:00Z');
  if (count === null) {
    assert.equal(queue.sampled_at, null);
  } else {
    assert.equal(typeof queue.sampled_at, 'string');
    assert.ok(Number.isFinite(Date.parse(queue.sampled_at)));
    assert.equal(new Date(queue.sampled_at).toISOString(), queue.sampled_at);
  }
}

test('queue evidence accepts timestamp milliseconds and rejects transaction or spool data', () => {
  const clean = {pending_callbacks: 0, sampled_at: '2026-12-21T06:08:52.431Z', last_sync_at: '2026-11-03T12:00:00Z'};
  assertQueueEvidence(clean, 0);
  for (const extra of [{transaction_id: 431}, {raw_spool: '[]'}, {pending_callbacks: {transaction_id: 431}}]) {
    assert.throws(() => assertQueueEvidence({...clean, ...extra}, 0), assert.AssertionError);
  }
});

for (const [name, spool, count] of [
  ['missing spool', null, 0],
  ['explicit empty spool', '[]', 0],
  ['nonempty spool', '[{"transaction_id":431}]', 1],
  ['malformed spool', '{', null],
  ['blank spool', '', null],
  ['non-array spool', '{}', null],
]) {
  test(`actual heartbeat distinguishes ${name} from a legacy zero`,async t=>{
    const h=harness(t);
    if (spool !== null) h.spool(spool);
    h.agent.startAgent(h.config);await tick();
    const q=h.requests[0].body.agent_diagnostics.queue;
    assertQueueEvidence(q, count);
    h.requests[0].reject(new Error('Synthetic network cut'));await tick();
  });
}
