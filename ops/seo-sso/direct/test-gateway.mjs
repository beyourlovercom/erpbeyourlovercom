import {test} from 'node:test';
import assert from 'node:assert/strict';
import http from 'node:http';
import {generateKeyPairSync,sign} from 'node:crypto';
import {DirectAuth} from './direct-auth.mjs';
import {createHandler,startControl} from './direct-gateway.mjs';
import {once} from 'node:events';

const HOST='seo.beyourlover.com', ERP='https://erp.beyourlover.com', ORIGIN='https://'+HOST;
const keys=generateKeyPairSync('ed25519'), control=generateKeyPairSync('ed25519');
const enc=x=>Buffer.from(JSON.stringify(x)).toString('base64url');
const token=(claims,type,kid,key)=>{const h=enc({alg:'EdDSA',typ:type,kid}),p=enc(claims);return h+'.'+p+'.'+sign(null,Buffer.from(h+'.'+p),key).toString('base64url')};
const user={actor:7,binding:'a'.repeat(64),site:2,scope:['seo:read','seo:research-draft']};
const proof='b'.repeat(64);
async function listen(server){server.listen(0,'127.0.0.1');await once(server,'listening');return server.address().port;}
async function close(server){server.closeAllConnections();await new Promise(r=>server.close(r));}
function request(port,path,{method='GET',headers={},body=''}={}){
 return new Promise((resolve,reject)=>{const q=http.request({hostname:'127.0.0.1',port,path,method,headers:{host:HOST,...headers,...(body?{'content-length':Buffer.byteLength(body)}:{})}},r=>{const chunks=[];r.on('data',x=>chunks.push(x));r.on('end',()=>resolve({status:r.statusCode,headers:r.headers,body:Buffer.concat(chunks).toString()}));});q.on('error',reject);q.end(body)});
}

test('direct HTTP exchange, native proof, eight local assets, post and logout without per-request control',async()=>{
 let now=10000;
 const auth=new DirectAuth({ticketPublicKey:keys.publicKey,controlPublicKey:control.publicKey,now:()=>now});
 const t=token({iss:'erp.beyourlover.com',aud:HOST,iat:now,exp:now+60,jti:'1'.repeat(32),...user,floor:0,session_exp:now+7200},'andy-seo-ticket-v1','ticket-1',keys.privateKey);
 const seen=[];
 const native=http.createServer((req,res)=>{seen.push({url:req.url,headers:req.headers,method:req.method});assert.equal(req.headers['x-andy-r9-proof'],proof);assert.equal(req.headers['x-andy-r9-actor'],'7');
  if(req.url==='/archive.php'){res.writeHead(302,{location:'https://evil.test/'});return res.end()}
  res.writeHead(200,{'content-type':req.url.endsWith('.css')?'text/css':'text/html','set-cookie':['ANDYSEO_NATIVE=abcdefghijklmnop; Path=/; Secure','bad=123; Domain=.beyourlover.com']});res.end('native');
 });
 const upstream=await listen(native),gw=http.createServer(createHandler({auth,upstream,proof}));const port=await listen(gw);
 try{
  assert.equal((await request(port,'/css/1.css')).status,401);
  assert.equal((await request(port,'/_andy_local_health')).status,401);
  assert.equal((await request(port,'/_andy_local_health',{headers:{host:'127.0.0.1:'+port}})).status,503);
  assert.equal((await request(port,'/',{headers:{accept:'text/html','sec-fetch-mode':'navigate'}})).headers.location,ERP+'/seo');
  assert.equal((await request(port,'/_andy_sso_exchange',{method:'POST',headers:{origin:'https://evil.test','content-type':'application/x-www-form-urlencoded'},body:'code='+t})).status,403);
  const login=await request(port,'/_andy_sso_exchange',{method:'POST',headers:{origin:ERP,'content-type':'application/x-www-form-urlencoded'},body:'code='+t});
  assert.equal(login.status,303);assert.equal(login.headers.location,'/');
  const cookie=login.headers['set-cookie'][0].split(';')[0];assert.match(login.headers['set-cookie'][0],/Secure; HttpOnly; SameSite=Lax/);
  const replay=await request(port,'/_andy_sso_exchange',{method:'POST',headers:{origin:ERP,'content-type':'application/x-www-form-urlencoded'},body:'code='+t});assert.equal(replay.status,403);
  assert.equal((await request(port,'/',{headers:{cookie,host:'evil.test'}})).status,403);
  const page=await request(port,'/andy-content.php?section=opportunities',{headers:{cookie,'x-andy-r9-proof':'fake','x-andy-r9-actor':'99'}});
  assert.equal(page.status,200);assert.equal(page.headers['set-cookie'].length,1);
  assert.match(page.headers['set-cookie'][0],/ANDYSEO_NATIVE=.*Secure; HttpOnly/);
  const nCookie=page.headers['set-cookie'][0].split(';')[0];
  const assets=await Promise.all(Array.from({length:8},(_,i)=>request(port,'/css/'+(i+1)+'.css',{headers:{cookie:cookie+'; '+nCookie+'; ERP_SESSION=should-not-forward'}})));
  assert(assets.every(x=>x.status===200&&x.body==='native'));assert(seen.slice(-8).every(x=>x.headers.cookie===nCookie));
  assert.equal((await request(port,'/andy-content.php?andy_website_id=3',{headers:{cookie}})).status,403);
  assert.equal((await request(port,'/config/private.php',{headers:{cookie}})).status,403);
  assert.equal((await request(port,'/archive.php',{headers:{cookie}})).status,502);
  const draft={method:'POST',headers:{origin:ORIGIN,'content-type':'application/x-www-form-urlencoded',cookie},body:'andy_action=save_research'};
  assert.equal((await request(port,'/andy-content.php',draft)).status,200);
  assert.equal((await request(port,'/andy-content.php',{...draft,body:'andy_action=save_research&andy_action=publish'})).status,403);
  const snapshot=token({iss:'erp.beyourlover.com',aud:HOST+':control',iat:now,exp:now+60,seq:1,sessions:[user]},'andy-seo-projection-v1','control-1',control.privateKey);
  assert(auth.applyProjection(snapshot,{host:HOST}));
  now+=60;assert.equal((await request(port,'/css/1.css',{headers:{cookie}})).status,503);
  now-=1;
  assert.equal((await request(port,'/login.php?sec=logout',{headers:{cookie}})).status,303);
  assert.equal((await request(port,'/css/1.css',{headers:{cookie}})).status,401);
 }finally{await close(gw);await close(native);auth.close()}
});

test('asynchronous signed projection polling retry, fresh then revoke, no untrusted renewal',async()=>{
 let now=20000,seq=0,attempt=0;const logs=[];
 const auth=new DirectAuth({ticketPublicKey:keys.publicKey,controlPublicKey:control.publicKey,now:()=>now});
 const fetcher=async(url,opt)=>{
  assert.equal(url,ERP+'/internal/seo-direct/projection');assert.equal(opt.redirect,'error');
  assert.equal(opt.headers.authorization,'Bearer '+'c'.repeat(64));
  attempt++;
  if(attempt===2)throw Error('transient');
  const sessions=attempt>=3?[]:[user];const snap=token({iss:'erp.beyourlover.com',aud:HOST+':control',iat:now,exp:now+60,seq:++seq,sessions},'andy-seo-projection-v1','control-1',control.privateKey);
  return new Response(snap,{status:200});
 };
 const p=startControl({auth,bearer:'c'.repeat(64),fetcher,successMs:25,retryMs:10,timeoutMs:8,log:x=>logs.push(x)});
 try{
  const deadline=Date.now()+2000;
  while(attempt<3||logs.length<3){if(Date.now()>deadline)throw Error('poll timeout');await new Promise(r=>setTimeout(r,5));}
  assert.equal(p.status().accepted,2);assert.equal(p.status().failures,1);assert.equal(p.status().attempts,3);assert(p.status().maxAcceptedGapMs>=20);assert.equal(p.status().transportFailures,1);
  assert.equal(logs[0],'control accepted');assert.equal(logs[1],'control unavailable or invalid');assert.equal(logs[2],'control accepted');assert(auth.controlHealthy());
  now+=60;assert.equal(auth.controlHealthy(),false);
 }finally{p.stop();await new Promise(r=>setTimeout(r,15));auth.close()}
});

test('production cadence: two consecutive timed-out WAN attempts recover under 30s with one flight and revoke immediately', {timeout:35000}, async()=>{
 let seq=0,attempt=0,inFlight=0,maxInFlight=0;const starts=[],logs=[];
 const now=()=>Math.floor(Date.now()/1000);
 const auth=new DirectAuth({ticketPublicKey:keys.publicKey,controlPublicKey:control.publicKey,now});
 const n=now(),launch=token({iss:'erp.beyourlover.com',aud:HOST,iat:n,exp:n+60,jti:'2'.repeat(32),...user,floor:0,session_exp:n+7200},'andy-seo-ticket-v1','ticket-1',keys.privateKey);
 const cookie=auth.exchange(launch,{host:HOST,origin:ERP}).cookie;
 const fetcher=async(url,opt)=>{
  assert.equal(url,ERP+'/internal/seo-direct/projection');
  attempt++;inFlight++;maxInFlight=Math.max(maxInFlight,inFlight);starts.push(performance.now());
  try{
   if(attempt===2||attempt===3){await new Promise((_,reject)=>opt.signal.addEventListener('abort',()=>reject(new Error('injected timeout')),{once:true}));}
   const at=now(),snap=token({iss:'erp.beyourlover.com',aud:HOST+':control',iat:at,exp:at+60,seq:++seq,sessions:attempt===1?[user]:[]},'andy-seo-projection-v1','control-1',control.privateKey);
   return new Response(snap,{status:200});
  }finally{inFlight--}
 };
 const p=startControl({auth,bearer:'d'.repeat(64),fetcher,log:x=>logs.push(x)});
 try{
  const deadline=Date.now()+30000;
  while(logs.length<1){await new Promise(r=>setTimeout(r,5));if(Date.now()>deadline)throw Error('initial timeout')}
  assert.ok(auth.authorize(cookie,{host:HOST,uri:'/andy-content.php'}));
  const firstExpiry=auth.controlLease().expires;
  while(logs.length<3){await new Promise(r=>setTimeout(r,50));if(Date.now()>deadline)throw Error('retry timeout')}
  assert.equal(auth.controlLease().expires,firstExpiry,'failed requests must not renew signed lease');
  assert.ok(auth.authorize(cookie,{host:HOST,uri:'/andy-content.php'}),'valid unexpired old projection remains usable');
  while(logs.length<4){await new Promise(r=>setTimeout(r,50));if(Date.now()>deadline)throw Error('recovery timeout')}
  const m=p.status();
  assert.equal(maxInFlight,1);assert.equal(m.attempts,4);assert.equal(m.accepted,2);assert.equal(m.failures,2);assert.equal(m.timeoutFailures,2);
  assert.equal(m.transportFailures+m.httpFailures+m.invalidFailures,0);
  assert(m.maxAcceptedGapMs<30000,'actual accepted gap '+m.maxAcceptedGapMs);
  assert(starts[1]-starts[0]>=9500&&starts[1]-starts[0]<11500);
  assert(starts[2]-starts[1]>=4700&&starts[2]-starts[1]<6500);
  assert(starts[3]-starts[2]>=4700&&starts[3]-starts[2]<6500);
  assert.equal(auth.authorize(cookie,{host:HOST,uri:'/andy-content.php'}),null,'new signed revoke takes effect immediately');
  console.log(JSON.stringify({injectedTimeouts:2,maxInFlight,maxAcceptedGapMs:m.maxAcceptedGapMs,maxAttemptDurationMs:m.maxAttemptDurationMs,revoked:true}));
 }finally{p.stop();await new Promise(r=>setTimeout(r,20));auth.close()}
});

test('malformed, replayed and unauthorized projection responses cannot extend lease and are classified',async()=>{
 let now=30000,attempt=0;const logs=[];
 const auth=new DirectAuth({ticketPublicKey:keys.publicKey,controlPublicKey:control.publicKey,now:()=>now});
 const good=token({iss:'erp.beyourlover.com',aud:HOST+':control',iat:now,exp:now+60,seq:1,sessions:[user]},'andy-seo-projection-v1','control-1',control.privateKey);
 const fetcher=async()=>{
  attempt++;
  if(attempt===1||attempt===2)return new Response(good,{status:200});
  if(attempt===3)return new Response('invalid.signature',{status:200});
  return new Response(null,{status:403});
 };
 const p=startControl({auth,bearer:'e'.repeat(64),fetcher,successMs:30,retryMs:15,timeoutMs:10,log:x=>logs.push(x)});
 try{
  const deadline=Date.now()+2000;
  while(logs.length<4){await new Promise(r=>setTimeout(r,5));if(Date.now()>deadline)throw Error('timeout')}
  const m=p.status();assert.equal(m.accepted,1);assert.equal(m.invalidFailures,2);assert.equal(m.httpFailures,1);
  assert.equal(auth.controlLease().expires,30060);now=30060;assert.equal(auth.controlHealthy(),false);
 }finally{p.stop();await new Promise(r=>setTimeout(r,15));auth.close()}
});
