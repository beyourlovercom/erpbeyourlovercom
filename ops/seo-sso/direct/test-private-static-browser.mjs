import assert from 'node:assert/strict';
import {createRequire} from 'node:module';
import {mkdtempSync,readFileSync,rmSync} from 'node:fs';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {execFileSync} from 'node:child_process';
import {createHash,createPublicKey,sign,generateKeyPairSync} from 'node:crypto';
import http from 'node:http';
import https from 'node:https';
import {once} from 'node:events';
import {DirectAuth} from './direct-auth.mjs';
import {createHandler} from './direct-gateway.mjs';
const require=createRequire(import.meta.url);
const {chromium}=require(process.env.DIRECT_PLAYWRIGHT_MODULE||'playwright');
const HOST='seo.beyourlover.com', ERP='https://erp.beyourlover.com', ORIGIN='https://'+HOST;
const dir=mkdtempSync(join(tmpdir(),'andy-seo-direct-fixture-'));
const keys=generateKeyPairSync('ed25519'), control=generateKeyPairSync('ed25519');
const now=()=>Math.floor(Date.now()/1000),proof='b'.repeat(64);
const user={actor:7,binding:'a'.repeat(64),site:2,scope:['seo:read','seo:research-draft']};
const enc=x=>Buffer.from(JSON.stringify(x)).toString('base64url');
const token=(claims,type,kid,key)=>{const h=enc({alg:'EdDSA',typ:type,kid}),p=enc(claims);return h+'.'+p+'.'+sign(null,Buffer.from(h+'.'+p),key).toString('base64url')};
const snapshot=(seq,sessions)=>token({iss:'erp.beyourlover.com',aud:HOST+':control',iat:now(),exp:now()+60,seq,sessions},'andy-seo-projection-v1','control-1',control.privateKey);
const auth=new DirectAuth({ticketPublicKey:keys.publicKey,controlPublicKey:control.publicKey,dbPath:join(dir,'test.sqlite')});
let erpRequests=0,nativeRequests=0,assets=0,browser,front,native;
let css='.fixture { color: #123; }';
const digest=()=>createHash('sha256').update(css).digest('hex');
const asset='/css/bootstrap.min.css';
try{
 execFileSync('openssl',['req','-x509','-newkey','rsa:2048','-nodes','-days','1','-subj','/CN=seo.beyourlover.com','-keyout',join(dir,'key.pem'),'-out',join(dir,'cert.pem')],{stdio:'ignore'});
 // Cross-language provisioning compatibility: actual PHP sodium public PEM
 // validates a PHP signature through Node, without logging any private material.
 execFileSync('php',['ops/seo-sso/direct/generate-key-package.php',join(dir,'keys')],{stdio:'ignore'});
 const phpSig=execFileSync('php',['-r','echo base64_encode(sodium_crypto_sign_detached("fixture",hex2bin(trim(file_get_contents($argv[1])))));',join(dir,'keys','ticket.secret.hex')],{encoding:'utf8'});
 const {verify}=await import('node:crypto');
 assert(verify(null,Buffer.from('fixture'),createPublicKey(readFileSync(join(dir,'keys','ticket.public.pem'))),Buffer.from(phpSig,'base64')));
 native=http.createServer((q,r)=>{
  nativeRequests++;
  assert.equal(q.headers['x-andy-r9-proof'],proof);
  assert.equal(q.headers['x-andy-r9-actor'],'7');
  if(q.url.startsWith('/css/')){assets++;r.writeHead(200,{'content-type':'text/css'});return r.end(css)}
  if(q.url==='/favicon.ico'){r.writeHead(404);return r.end()}
  r.writeHead(200,{'content-type':'text/html','set-cookie':'ANDYSEO_NATIVE=abcdefghijklmnop; Path=/; Secure'});
  r.end('<html><head><link rel="stylesheet" href="'+asset+'?av='+digest()+'"></head><body><main class="fixture" id="fixture">007 native marker</main></body></html>');
 });
 native.listen(0,'127.0.0.1');await once(native,'listening');
 const handler=createHandler({auth,upstream:native.address().port,proof});
 front=https.createServer({key:readFileSync(join(dir,'key.pem')),cert:readFileSync(join(dir,'cert.pem'))},(q,r)=>{
  if(q.headers.host==='erp.beyourlover.com'){
   erpRequests++;
   if(q.url!=='/seo'){r.writeHead(403);return r.end()}
   const t=token({iss:'erp.beyourlover.com',aud:HOST,iat:now(),exp:now()+60,jti:'1'.repeat(32),...user,floor:0,session_exp:now()+7200},'andy-seo-ticket-v1','ticket-1',keys.privateKey);
   r.writeHead(200,{'content-type':'text/html','referrer-policy':'strict-origin','set-cookie':'ERP_FIXTURE=synthetic; Secure; HttpOnly; Path=/','x-andy-fixture':'1'});
   return r.end('<form id="f" method="post" action="'+ORIGIN+'/_andy_sso_exchange"><input name="code" value="'+t+'"></form><script>document.getElementById("f").submit()</script>');
  }
  return handler(q,r);
 });
 front.listen(0,'127.0.0.1');await once(front,'listening');const port=front.address().port;
 browser=await chromium.launch({headless:true,executablePath:process.env.DIRECT_CHROME_EXECUTABLE||undefined,args:['--disable-background-networking','--disable-sync','--no-proxy-server','--host-resolver-rules=MAP erp.beyourlover.com:443 127.0.0.1:'+port+', MAP seo.beyourlover.com:443 127.0.0.1:'+port]});
 const ctx=await browser.newContext({ignoreHTTPSErrors:true,serviceWorkers:'block'});
 // No route interception: Playwright interception disables real browser HTTP cache.
 const page=await ctx.newPage(),errors=[],statuses=[];
 page.on('pageerror',e=>errors.push(e.message));page.on('response',r=>statuses.push({url:r.url(),status:r.status()}));
 await page.goto(ERP+'/seo',{waitUntil:'domcontentloaded'});
 await page.waitForURL(ORIGIN+'/');await page.locator('#fixture').waitFor();await page.waitForLoadState('load');
 assert.equal(await page.evaluate(()=>document.styleSheets.length),1);
 assert.equal(assets,1);assert.equal(erpRequests,1);
 const cookies=await ctx.cookies();assert(cookies.find(c=>c.name==='__Host-andy_seo_session'&&c.secure&&c.httpOnly&&c.domain===HOST));assert(cookies.find(c=>c.name==='ANDYSEO_NATIVE'&&c.secure&&c.httpOnly&&c.domain===HOST));
 assert(auth.applyProjection(snapshot(1,[user]),{host:HOST}));
 const initial=performance.now();const r=await page.goto(ORIGIN+'/andy-content.php?section=opportunities',{waitUntil:'load'});
 assert.equal(r.status(),200);assert.equal(await page.evaluate(()=>document.styleSheets.length),1);assert.equal(erpRequests,1);assert.equal(assets,1);
 const warmMs=Math.round(performance.now()-initial);
 const warmEncoded=await page.evaluate(()=>performance.getEntriesByType('resource').find(x=>x.name.includes('/css/bootstrap.min.css'))?.transferSize);
 assert.equal(warmEncoded,0);
 const oldDigest=digest();css='.fixture { color: #456; }';
 await page.goto(ORIGIN+'/andy-content.php?section=keywords',{waitUntil:'load'});
 assert.equal(assets,2);assert.notEqual(digest(),oldDigest);
 const color=await page.evaluate(()=>getComputedStyle(document.querySelector('#fixture')).color);assert.equal(color,'rgb(68, 85, 102)');
 const invalid=await page.evaluate(async()=>{const q=await fetch('/css/bootstrap.min.css?av='+'0'.repeat(64),{cache:'reload'});return {cache:q.headers.get('cache-control'),status:q.status}});
 assert.equal(invalid.status,200);assert.match(invalid.cache,/no-store/);
 assert(auth.applyProjection(snapshot(2,[]),{host:HOST}));
 const post=await page.evaluate(async()=>{return (await fetch('/alerts.php',{method:'POST',headers:{'content-type':'application/x-www-form-urlencoded'},body:'sec=fetch_alerts&view=0'})).status});
 assert.equal(post,401);assert.equal(await page.evaluate(async()=> (await fetch('/andy-content.php?section=opportunities',{headers:{accept:'application/json'},cache:'no-store'})).status),401);
 assert.equal(erpRequests,1);assert.equal(errors.length,0);
 console.log(JSON.stringify({isolated:true,privateCacheHits:1,warmEncoded,warmMs,assetCalls:assets,versionChanged:true,wrongVersionNoStore:true,revokedPost:post,nativeRequests,erpRequests,jsErrors:errors.length}));
}finally{
 if(browser)await browser.close();
 for(const s of [front,native])if(s){s.closeAllConnections();await new Promise(r=>s.close(r))}
 auth.close();rmSync(dir,{recursive:true,force:true});
}
