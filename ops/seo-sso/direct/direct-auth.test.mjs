import {test} from 'node:test';
import assert from 'node:assert/strict';
import {generateKeyPairSync,sign} from 'node:crypto';
import {DirectAuth} from './direct-auth.mjs';
const keys=generateKeyPairSync('ed25519'), control=generateKeyPairSync('ed25519');
const HOST='seo.beyourlover.com', ERP='https://erp.beyourlover.com', ORIGIN='https://'+HOST;
const enc=x=>Buffer.from(JSON.stringify(x)).toString('base64url');
const token=(claims,type,kid,key)=>{const h=enc({alg:'EdDSA',typ:type,kid}),p=enc(claims);return h+'.'+p+'.'+sign(null,Buffer.from(h+'.'+p),key).toString('base64url')};
const binding='a'.repeat(64),user={actor:7,binding,site:2,scope:['seo:read','seo:research-draft']};
function fixture(){
 let now=10000;
 const a=new DirectAuth({ticketPublicKey:keys.publicKey,controlPublicKey:control.publicKey,now:()=>now});
 const launch=(overrides={},key=keys.privateKey)=>token({iss:'erp.beyourlover.com',aud:HOST,iat:now,exp:now+60,jti:'1'.repeat(32),...user,floor:0,session_exp:now+7200,...overrides},'andy-seo-ticket-v1','ticket-1',key);
 const projection=(seq,sessions=[user],overrides={})=>token({iss:'erp.beyourlover.com',aud:HOST+':control',iat:now,exp:now+60,seq,sessions,...overrides},'andy-seo-projection-v1','control-1',control.privateKey);
 return {a,launch,projection,time:x=>now=x};
}
test('local bootstrap, exact host/origin, cookie flags, replay prevention and durable projection',()=>{
 const {a,launch,projection,time}=fixture();try{
  const t=launch();assert.equal(a.exchange(t,{host:'evil.test',origin:ERP}),null);assert.equal(a.exchange(t,{host:HOST,origin:'https://evil.test'}),null);
  const login=a.exchange(t,{host:HOST,origin:ERP});assert.ok(login);assert.match(login.header,/Secure; HttpOnly; SameSite=Lax/);assert.ok(!login.header.includes('Domain='));
  assert.equal(a.exchange(t,{host:HOST,origin:ERP}),null);
  assert.deepEqual(a.authorize(login.cookie,{host:HOST,uri:'/andy-content.php?section=opportunities'}),user);
  assert.deepEqual(a.authorize(login.cookie,{host:HOST,uri:'/themes/andy/css/screen.css'}),user);
  assert.equal(a.applyProjection(projection(1),{host:HOST}),true);
  time(10059);assert.ok(a.authorize(login.cookie,{host:HOST}));
  time(10060);assert.equal(a.authorize(login.cookie,{host:HOST}),null);
  assert.equal(a.applyProjection(projection(2),{host:HOST}),true);
  assert.ok(a.authorize(login.cookie,{host:HOST}));assert.equal(a.applyProjection(projection(1),{host:HOST}),false);
 }finally{a.close()}
});
test('full signed revocation snapshot denies immediately and local logout destroys cookie',()=>{
 const {a,launch,projection}=fixture();try{
  const c=a.exchange(launch(),{host:HOST,origin:ERP}).cookie;
  assert.equal(a.applyProjection(projection(1),{host:HOST}),true);
  assert.ok(a.authorize(c,{host:HOST}));assert.equal(a.applyProjection(projection(2,[]),{host:HOST}),true);
  assert.equal(a.authorize(c,{host:HOST}),null);
  assert.equal(a.applyProjection(projection(1),{host:HOST}),false);
  const c2=a.exchange(launch({jti:'2'.repeat(32),floor:2}),{host:HOST,origin:ERP}).cookie;
  assert.ok(a.authorize(c2,{host:HOST}));a.logout(c2);assert.equal(a.authorize(c2,{host:HOST}),null);
 }finally{a.close()}
});
test('bad signer, expired, wrong audience/scope/site, unknown role and altered token fail closed',()=>{
 const {a,launch,time}=fixture();try{
  for(const t of [launch({aud:'erp.beyourlover.com'}), launch({site:3}), launch({scope:['admin']}), launch({actor:0}),launch({exp:9999}),launch({iat:10020}),launch({session_exp:99999}),launch({},control.privateKey),launch().slice(0,-4)+'AAAA']){
   assert.equal(a.exchange(t,{host:HOST,origin:ERP}),null);
  }
  const good=launch();time(10061);assert.equal(a.exchange(good,{host:HOST,origin:ERP}),null);
 }finally{a.close()}
});
test('local request path, cross-site and POST restrictions; no WAN calls',()=>{
 const {a,launch,projection}=fixture();const prior=globalThis.fetch;globalThis.fetch=()=>{throw Error('WAN call forbidden')};try{
  const c=a.exchange(launch({scope:['seo:read']}),{host:HOST,origin:ERP}).cookie;
  assert.ok(a.authorize(c,{host:HOST,uri:'/andy-content.php?andy_website_id=2'}));
  for(const uri of ['/config/db.php','/__andy_dispatch.php','/api/example','/install.php','/themes/andy/.secret.css','/themes/andy/../evil.css','/themes/andy/foo.php','/themes/andy/foo.css/','/rank.php?sec=delete','/rank.php?sec=reports&sec=delete','/andy-content.php?sec=publish','/settings.php?sec=spapi_register'])assert.equal(a.authorize(c,{host:HOST,uri}),null,uri);
  for(const uri of ['/','/rank.php?sec=reports','/andy-content.php?section=opportunities','/css/site.css?v=7','/manifest.json'])assert.ok(a.authorize(c,{host:HOST,uri}),uri);

  for(const uri of ['/andy-content.php?andy_website_id=3','/andy-content.php?website_id=2&website_id=3','//evil.test','/foo%2fbar.php'])assert.equal(a.authorize(c,{host:HOST,uri}),null);
  assert.equal(a.authorize(c,{host:HOST,method:'POST',origin:ORIGIN,uri:'/andy-content.php',action:'save_research'}),null);
  assert.equal(a.authorize(c,{host:HOST,method:'POST',origin:'https://evil.test',uri:'/alerts.php',action:'fetch_alerts'}),null);
  assert.ok(a.authorize(c,{host:HOST,method:'POST',origin:ORIGIN,uri:'/alerts.php',action:'fetch_alerts'}));
  assert.equal(a.applyProjection(projection(1,[user]),{host:HOST}),true);assert.equal(a.authorize(c,{host:HOST}),null);
 }finally{globalThis.fetch=prior;a.close()}
});
