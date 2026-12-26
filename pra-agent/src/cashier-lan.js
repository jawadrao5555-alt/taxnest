'use strict';

// A satellite has no EventStore or signing authority. Only the primary appends.
// Keep the one-use invitation separate from the Waiter /pair protocol.
const crypto = require('crypto');
const https = require('https');
const {isIPv4} = require('net');
const {isPrivateAddress} = require('./lan-server');
const {sharedRestaurantCounter} = require('./shared-restaurant-counter');
const hash = value => crypto.createHash('sha256').update(value).digest('hex');
const secret = () => crypto.randomBytes(32).toString('hex');
const validSecret = value => typeof value === 'string' && /^[a-f0-9]{64}$/.test(value);
const ttl = 12 * 3600000;
const denied = () => { throw new Error('Cashier LAN unavailable. Check the original on the host PC.'); };
const blocked = () => ({selected:true,ready:false,ok:false,success:false,local:true,
  error:'cashier_unavailable',message:'Check the original on the host PC. Do not enter it again.'});

function vault(store, storage) {
  function requireProtection() {
    if (!storage.isEncryptionAvailable() || storage.getSelectedStorageBackend?.()==='basic_text') denied();
  }
  return {
    read(key) {
      const value=store.get(key);
      if (!value) return null;
      requireProtection();
      return JSON.parse(storage.decryptString(Buffer.from(value,'base64')));
    },
    save(key, value) {
      if (value===null) return store.delete(key);
      requireProtection();
      store.set(key,storage.encryptString(JSON.stringify(value)).toString('base64'));
    },
  };
}
function validate(link) {
  if (link?.v!=='cashier-lan-1' || !validSecret(link.nonce) || !isIPv4(link.ip) ||
      !isPrivateAddress(link.ip) || !Number.isInteger(link.port) || link.port<1 || link.port>65535 ||
      !/^[a-zA-Z0-9._-]{1,64}$/.test(link.host) || !/^[0-9a-f-]{36}$/.test(link.journal) ||
      !/^\d{0,16}$/.test(link.terminal) || !Number.isSafeInteger(link.until) ||
      typeof link.cert!=='string' || link.cert.length>4096) denied();
  return new crypto.X509Certificate(link.cert);
}
function decode(code) {
  if (typeof code!=='string'||code.length>8000) denied();
  const link=JSON.parse(Buffer.from(code.trim(),'base64url').toString('utf8'));
  validate(link);
  if (link.until<=Date.now() || link.until>Date.now()+300000) denied();
  return link;
}
function send(link, key, action, input) {
  const cert=validate(link);
  if (!validSecret(key)) denied();
  return new Promise((resolve,reject)=>{
    // Trust only the certificate transferred in person. Default chain and
    // validity checks stay enabled. The private IP is not a DNS identity.
    const req=https.request({host:link.ip,port:link.port,agent:false,method:'POST',path:'/cashier/v1',
      ca:cert.toString(),checkServerIdentity:(_,peer)=>peer.fingerprint256===cert.fingerprint256?
        undefined:new Error('Host certificate changed'),
      headers:{'Content-Type':'application/json','Authorization':'Cashier '+key},
      signal:AbortSignal.timeout(action==='pair'?15000:4500)},res=>{
        const chunks=[];let size=0;
        res.on('data',b=>{size+=b.length;if(size>4*1024*1024) res.destroy(new Error('Response too large'));else chunks.push(b);});
        res.on('error',reject);
        res.on('end',()=>{
          try {
            if(res.statusCode!==200) denied();
            resolve(JSON.parse(Buffer.concat(chunks).toString('utf8')));
          } catch(e) {reject(e);}
        });
      });
    req.on('error',reject);
    req.end(JSON.stringify({action,input}));
  });
}
function headers(link,credential) {
  return {'X-NestPOS-Host':link.host,'X-NestPOS-Journal':link.journal,
    'X-NestPOS-Invitation':link.nonce,'X-NestPOS-Credential':credential,'X-NestPOS-Drawer':link.terminal};
}
async function cloud(session,origin,uid,mode,extra) {
  if(!origin.startsWith('https://')) denied();
  const response=await session.fetch(origin+'/pos/desktop/local-core-scope',{
    headers:{Accept:'application/json','X-NestPOS-Device-Uid':uid,'X-NestPOS-Head-Office':'1',
      'X-NestPOS-Counter-Resume':'1','X-NestPOS-Cashier':mode,...extra},
    cache:'no-store',redirect:'manual',signal:AbortSignal.timeout(10000)});
  if (!response.ok) {
    const err=new Error('Cashier online authorization unavailable');
    err.denied=[401,403,419,422].includes(response.status)||response.status===0;
    throw err;
  }
  const result=await response.json();
  if(result?.success!==true) denied();
  return result;
}
function host({storage,context,wake}) {
  let offer=null, generation=0, checking=false, nextCheck=0;
  const slot='cashierLanHost';
  // One protected vault entry, one journal. Read the earlier single grant
  // without copying a lease to a client or invalidating a pending receipt.
  const read=()=>{
    const saved=storage.read(slot);
    return !saved ? [] : Array.isArray(saved) ? saved : [saved];
  };
  const active=()=>read().filter(r=>r.expires>Date.now());
  const lookup=credential=>active().find(r=>r.credential===credential);
  function remove(record) {
    // An invitation for a different drawer may have changed generation while
    // the check ran. Remove only this exact enrollment, never its successor.
    const records=read();
    const kept=records.filter(r=>r.credential!==record.credential || r.lease.lease_id!==record.lease.lease_id ||
      r.company!==record.company || r.link.journal!==record.link.journal || r.ticket!==record.ticket);
    if(kept.length===records.length) return;
    storage.save(slot,kept.length ? kept : null);
  }
  function revoke() {
    generation++; offer=null;
    storage.save(slot,null);
  }
  function invite(status,cert,terminal='') {
    const ctx=context(), current=active();
    if (!ctx || !status.running || !status.urls[0] || current.some(r=>r.link.terminal===terminal)) denied();
    const fence=ctx.runtime.domain.snapshot().settings.counter_fence;
    if(current.some(r=>r.link.journal!==fence?.journal) || !fence?.restaurant || fence.closed || fence.requests[fence.day] ||
        (fence.open_terminals===null ? terminal!=='' : !fence.open_terminals.includes(terminal))) denied();
    const link={v:'cashier-lan-1',nonce:secret(),journal:fence.journal,host:ctx.primary.device_id,terminal,
      until:Date.now()+180000,ip:new URL(status.urls[0]).hostname,port:status.port,cert:String(cert)};
    validate(link);
    generation++;
    offer={link,owner:ctx.primary.user_id,company:ctx.primary.company_id};
    return Buffer.from(JSON.stringify(link)).toString('base64url');
  }
  async function authorize(ctx,record,mode) {
    const previous=mode==='check'?String(record.lease.lease_id):'';
    const proof=crypto.createHmac('sha256',ctx.lease.chain.signing_secret)
      .update(['cashier-v1',mode,record.ticket,previous].join('|')).digest('hex');
    return cloud(ctx.session,ctx.origin,ctx.primary.device_id,mode,{
      ...headers(record.link,record.credential),'X-NestPOS-Ticket':record.ticket,
      'X-NestPOS-Previous':previous,'X-NestPOS-Primary':String(ctx.lease.lease_id),'X-NestPOS-Host-Proof':proof});
  }
  function getView(ctx,record) {
    if(!ctx || !record || !Number.isSafeInteger(record.expires) || record.expires<=Date.now() || record.expires>Date.now()+ttl ||
        record.owner!==ctx.primary.user_id || record.company!==ctx.primary.company_id ||
        record.link.host!==ctx.primary.device_id || record.link.journal!==record.descriptor.journal ||
        !(Date.parse(ctx.lease.expires_at)>Date.now())) denied();
    const epoch=generation;
    return sharedRestaurantCounter(ctx.runtime,ctx.primary,record.lease,{...record.descriptor,clientUid:record.client,clientDrawer:record.link.terminal},()=>epoch===generation) || denied();
  }
  async function route(key,{action,input}) {
    if(!validSecret(key)) denied();
    const credential=hash(key), ctx=context();
    if (!ctx) denied();
    if(action==='pair') {
      // Only the identical one-use request may read back a lost pairing ACK.
      // Do not issue a lease here, or return even this receipt without an
      // authenticated online check of the original grant.
      const prior=lookup(credential);
      if(prior && prior.credential===credential && prior.link.nonce===input?.nonce &&
          prior.ticket===input.ticket && prior.link.until>Date.now()) {
        const epoch=generation;
        getView(ctx,prior);
        if(!await verify(ctx,prior) || epoch!==generation || prior.link.until<=Date.now() ||
            lookup(credential)?.lease.lease_id!==prior.lease.lease_id) denied();
        getView(context(),prior);
        return {ok:true,client:prior.client,expires:prior.expires,scope:prior.lease.scope};
      }
      if(!offer || offer.link.until<=Date.now() || input?.nonce!==offer.link.nonce ||
          typeof input.ticket!=='string' || !input.ticket || input.ticket.length>4096) denied();
      const record={...offer,credential,ticket:input.ticket};
      const epoch=generation;
      offer=null; // single use even on an ambiguous reply
      const result=await authorize(ctx,record,'redeem');
      const fresh=context();
      if(epoch!==generation || !fresh || fresh.runtime!==ctx.runtime || fresh.lease!==ctx.lease ||
          record.link.until<=Date.now() || result.client_uid===record.link.host ||
          !result.client_uid || result.shared_counter?.role!=='pos_cashier') denied();
      Object.assign(record,{client:result.client_uid,lease:result.lease,descriptor:result.shared_counter,
        expires:Date.parse(result.lease.expires_at)});
      getView(fresh,record);
      const peers=active();
      if(peers.some(r=>r.client===record.client || r.lease.scope.user_id===record.lease.scope.user_id ||
          r.link.terminal===record.link.terminal || r.link.journal!==record.link.journal ||
          r.credential===credential)) denied();
      storage.save(slot,[...peers,record]);
      return {ok:true,client:record.client,expires:record.expires,scope:record.lease.scope};
    }
    const record=lookup(credential);
    if(!record || record.credential!==credential) denied();
    const view=getView(ctx,record);
    if(action==='admission') return view.admission(input);
    if(action==='query' && input?.v===1 && ['orders','revisions','catalog','tables'].includes(input.projection)) {
      return view.queryReply(input.projection,input.id) || denied();
    }
    if(action!=='command' || input?.v!==1 || !['order.hold','order.settle'].includes(input.type)) denied();
    const doc=input.type==='order.hold'?input.payload?.order_snapshot:input.payload?.sale_snapshot;
    if(!doc || String(doc.terminal_id??'')!==record.link.terminal) return {...blocked(),state:'rejected'};
    let result;
    try { result=view.execute(input); }
    catch (_) { return {...blocked(),state:'rejected'}; }
    wake();
    return {ok:true,success:true,local:true,pending:true,state:'pending',duplicate:result.duplicate};
  }
  function matches(result,record) {
    return result.current_lease===record.lease.lease_id &&
      ['journal','role','billing_scope','pra_reporting_enabled'].every(k=>result.shared_counter?.[k]===record.descriptor[k]);
  }
  async function verify(ctx,record) {
    try {
      if(matches(await authorize(ctx,record,'check'),record)) return true;
    } catch(e) {
      if(!e.denied) return false; // No new enrollment receipt during a WAN outage.
    }
    remove(record);
    return false;
  }
  async function check() {
    if(checking || Date.now()<nextCheck) return;
    const records=active(), ctx=context();
    if(!records.length || !ctx) return;
    checking=true;nextCheck=Date.now()+60000;
    try {
      await Promise.all(records.map(record=>verify(ctx,record)));
    } finally {checking=false;}
  }
  return {route,invite,revoke,check,paired:()=>read().length>0};
}

async function prepare(link, session, origin, config) {
  const key=secret();
  if(config.deviceUid===link.host || link.until<=Date.now()) denied();
  const result=await cloud(session,origin,config.deviceUid,'request',headers(link,hash(key)));
  if(!result.cashier_ticket || !result.desktop_resume || String(config.companyId)!==result.company_id) denied();
  return {link,key,result,client:config.deviceUid};
}
async function redeem({link,key,result,client},config) {
  if(link.until<=Date.now() || client!==config.deviceUid || String(config.companyId)!==result.company_id) denied();
  const answer=await send(link,key,'pair',{ticket:result.cashier_ticket,nonce:link.nonce});
  if(!answer?.ok || answer.client!==config.deviceUid || answer.scope?.device_id!==link.host ||
      !['company_id','branch_id','user_id'].every(k=>result[k]===answer.scope[k]) ||
      !Number.isSafeInteger(answer.expires) || answer.expires<=Date.now() || answer.expires>Date.now()+ttl) denied();
  return {link,key,scope:answer.scope,client:answer.client,expires:answer.expires,sessionBinding:result.desktop_resume};
}
async function pair(link,session,origin,config) {
  return redeem(await prepare(link,session,origin,config),config);
}
async function request(record,action,input) {
  try {
    if(!record || record.expires<=Date.now() || record.expires>Date.now()+ttl) denied();
    return await send(record.link,record.key,action,input);
  } catch (_) {return blocked();}
}
module.exports={vault,host,pair,prepare,redeem,decode,request,blocked};
