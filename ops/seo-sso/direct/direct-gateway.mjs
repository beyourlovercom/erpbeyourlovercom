import http from 'node:http';
import {readFileSync} from 'node:fs';
import {createPublicKey} from 'node:crypto';
import {DirectAuth} from './direct-auth.mjs';
import {versionedStaticCode,privateStaticHeaders} from './static-cache.mjs';

const HOST='seo.beyourlover.com', ORIGIN='https://'+HOST, ERP='https://erp.beyourlover.com';
const CONTROL=ERP+'/internal/seo-direct/projection';
const COOKIE='__Host-andy_seo_session', NATIVE='ANDYSEO_NATIVE';
const HEX=/^[a-f0-9]{64}$/, NATIVE_TOKEN=/^[A-Za-z0-9,-]{16,128}$/;
const BASE={'cache-control':'private, no-store, max-age=0','referrer-policy':'no-referrer','x-robots-tag':'noindex, nofollow','x-content-type-options':'nosniff','x-frame-options':'DENY',
 'content-security-policy':"default-src 'self'; script-src 'self' 'unsafe-inline' 'unsafe-eval' blob:; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; font-src 'self' data:; connect-src 'self'; frame-src 'self'; object-src 'none'; form-action 'self'; frame-ancestors 'none'; base-uri 'self'"};
const FORM=/^application\/x-www-form-urlencoded(?:;\s*charset=UTF-8)?$/i;
const safeUri=v=>typeof v==='string'&&v.length<=4096&&v.startsWith('/')&&!v.startsWith('//')&&!/[\x00-\x20\x7f\\#]/.test(v)&&/^\/[A-Za-z0-9_./-]*$/.test(v.split('?')[0])&&!/(?:^|\/)\.{1,2}(?:\/|$)|\/\/|\/\./.test(v.split('?')[0]);
const clear=name=>name+'=; Path=/; Secure; HttpOnly; SameSite=Lax; Max-Age=0';
const nativeCookie=v=>NATIVE+'='+v+'; Path=/; Secure; HttpOnly; SameSite=Lax';
function cookieValue(header,name,pattern){
 if(typeof header!=='string'||header.length>8192)return null;
 const vals=header.split(';').map(x=>x.trim()).filter(x=>x.startsWith(name+'=')).map(x=>x.slice(name.length+1));
 return vals.length===1&&pattern.test(vals[0])?vals[0]:null;
}
function result(res,status,extra={},body=''){
 if(res.headersSent){res.destroy();return}
 res.writeHead(status,{...BASE,'content-type':'text/plain; charset=utf-8',...extra});res.end(body);
}
function deny(res,status){result(res,status,{},'Andy SEO OS: '+status)}
async function bodyOf(req,limit){
 const len=req.headers['content-length'];if(len!==undefined&&(!/^\d+$/.test(len)||Number(len)>limit))throw new Error('size');
 let n=0,chunks=[];
 for await(const b of req){n+=b.length;if(n>limit)throw new Error('size');chunks.push(b)}
 return Buffer.concat(chunks);
}
const field=(p,k)=>p.getAll(k).length===1?p.get(k):null;
export function createHandler({auth,upstream,proof,controlStatus=()=>({})}){
 if(!Number.isInteger(upstream)||upstream<1024||!HEX.test(proof))throw Error('fixed local upstream required');
 return async(req,res)=>{
  try{
   if(req.socket.remoteAddress!=='127.0.0.1')return deny(res,403);
   // Local monitor is not reachable through the public hostname.
   if(req.url==='/_andy_local_health'&&req.headers.host==='127.0.0.1:'+req.socket.localPort&&req.method==='GET'){
    const lease=auth.controlLease();return result(res,lease.ready?200:503,{'content-type':'application/json'},JSON.stringify({...lease,...controlStatus()}));
   }
   if(req.headers.host!==HOST||!safeUri(req.url)||!['GET','HEAD','POST'].includes(req.method))return deny(res,403);
   const method=req.method,raw=req.url,path=raw.split('?')[0],origin=req.headers.origin;
   const grant=cookieValue(req.headers.cookie,COOKIE,HEX);
   let body;
   try{body=await bodyOf(req,raw==='/_andy_sso_exchange'?4096:1048576)}catch{return deny(res,413)}
   if(method!=='POST'&&body.length)return deny(res,400);
   if(raw==='/_andy_sso_exchange'){
    if(method!=='POST'||origin!==ERP||!FORM.test(req.headers['content-type']??''))return deny(res,403);
    const p=new URLSearchParams(body.toString('utf8')),code=field(p,'code');
    if(!code||[...p.keys()].length!==1)return deny(res,403);
    const login=auth.exchange(code,{host:HOST,origin});
    if(!login)return deny(res,403);
    return result(res,303,{location:'/','set-cookie':[login.header,clear(NATIVE)]});
   }
   if(path==='/login.php'){
    if(raw!=='/login.php?sec=logout'||method!=='GET')return deny(res,403);
    auth.logout(grant);return result(res,303,{location:ERP+'/','set-cookie':[clear(COOKIE),clear(NATIVE)]});
   }
   let action=null;
   if(method==='POST'){
    if(origin!==ORIGIN||!FORM.test(req.headers['content-type']??''))return deny(res,403);
    const p=new URLSearchParams(body.toString('utf8'));
    if(path==='/andy-content.php'&&field(p,'andy_action')==='save_research')action='save_research';
    if(path==='/alerts.php'&&field(p,'sec')==='fetch_alerts'&&['0',''].includes(field(p,'view')))action='fetch_alerts';
    if(!action)return deny(res,403);
   }
   const actor=auth.authorize(grant,{host:HOST,method,origin,uri:raw,action});
   if(!actor){
    // Never send static or AJAX requests through ERP. A stale control lease is
    // an explicit temporary error instead of a redirect/login loop.
    const state=auth.sessionState(grant);
    if(state==='stale')return deny(res,503);
    if(['missing','revoked'].includes(state)&&method==='GET'&&/text\/html/i.test(req.headers.accept??'')&&req.headers['sec-fetch-mode']==='navigate')
     return result(res,302,{location:ERP+'/seo','set-cookie':[clear(COOKIE),clear(NATIVE)]});
    return deny(res,['active','boot'].includes(state)?403:401);
   }
   const headers={host:HOST,'x-andy-r9-proof':proof,'x-andy-r9-actor':String(actor.actor),'x-andy-r9-binding':actor.binding,'x-forwarded-proto':'https','accept-encoding':'identity'};
   const native=cookieValue(req.headers.cookie,NATIVE,NATIVE_TOKEN);if(native)headers.cookie=NATIVE+'='+native;
   if(method==='POST'){headers.origin=ORIGIN;headers['content-type']=req.headers['content-type'];headers['content-length']=String(body.length)}
   const target=http.request({hostname:'127.0.0.1',port:upstream,path:raw,method,headers,timeout:25000},r=>{
    const status=r.statusCode??502,h={};
    if(status>=500){r.resume();return deny(res,502)}
    const type=r.headers['content-type'];if(type)h['content-type']=type;
    if(status>=300&&status<400&&status!==304){
     let loc=r.headers.location??'';if(loc.startsWith(ORIGIN+'/'))loc=loc.slice(ORIGIN.length);
     if(!safeUri(loc)){r.resume();return deny(res,502)}h.location=loc;
    }
    const cookies=(r.headers['set-cookie']??[]).map(x=>/^ANDYSEO_NATIVE=([A-Za-z0-9,-]{16,128})(?:;|$)/.exec(x)).filter(Boolean).map(m=>nativeCookie(m[1]));
    if(cookies.length===1)h['set-cookie']=cookies;
    const len=r.headers['content-length'];if(len&&(!/^\d+$/.test(len)||Number(len)>12*1024*1024)){r.resume();return deny(res,502)}
    if(len)h['content-length']=len;
    // Only a trusted, authorized GET to an exact versioned static code file may
    // be privately cached. Hash the delivered bytes, not merely the URL.
    const version=versionedStaticCode(raw,method,status,r.headers);
    if(version){
     let size=0;const chunks=[];
     r.on('data',b=>{size+=b.length;if(size>2*1024*1024){r.destroy();deny(res,502)}else chunks.push(b)});
     r.on('error',()=>{if(!res.writableEnded)deny(res,502)});
     r.on('end',()=>{if(res.writableEnded)return;const bytes=Buffer.concat(chunks);
      res.writeHead(status,{...BASE,...h,...privateStaticHeaders(version,bytes)});res.end(bytes)});
     return;
    }
    res.writeHead(status,{...BASE,...h});
    let size=0;r.on('data',b=>{size+=b.length;if(size>12*1024*1024){r.destroy();res.destroy()}});
    r.on('error',()=>res.destroy());r.pipe(res);
   });
   target.on('error',()=>deny(res,502));target.on('timeout',()=>target.destroy());res.on('close',()=>{if(!res.writableEnded)target.destroy()});target.end(body);
  }catch{deny(res,503)}
 };
}

/** Single serial, bounded control-plane poller. No request handler calls this. */
export function startControl({auth,bearer,fetcher=fetch,successMs=10000,retryMs=5000,timeoutMs=4500,log=()=>{}}){
 if(!HEX.test(bearer))throw Error('invalid control credential');
 if(![successMs,retryMs,timeoutMs].every(x=>Number.isInteger(x)&&x>0)||successMs<retryMs||timeoutMs>=retryMs)throw Error('invalid bounded control cadence');
 let timer,stopped=false,active=null,previousStart=null;
 const metrics={attempts:0,accepted:0,failures:0,lastAcceptedAt:null,lastAttemptAt:null,maxAcceptedGapMs:0,
  lastAttemptDurationMs:0,maxAttemptDurationMs:0,maxAttemptStartGapMs:0,timeoutFailures:0,transportFailures:0,httpFailures:0,invalidFailures:0,lastOutcome:null};
 const run=async()=>{
  if(stopped||active)return;
  // Monotonic start-to-start cadence, not delay after response. A slow/failing
  // WAN request cannot stack its full duration on top of the retry interval.
  const started=performance.now();if(previousStart!==null)metrics.maxAttemptStartGapMs=Math.max(metrics.maxAttemptStartGapMs,Math.round(started-previousStart));previousStart=started;
  metrics.attempts++;metrics.lastAttemptAt=Date.now();
  let outcome='transport',controller=new AbortController();active=controller;
  const timeout=setTimeout(()=>controller.abort(),timeoutMs);
  try{
   const res=await fetcher(CONTROL,{headers:{authorization:'Bearer '+bearer,accept:'text/plain','cache-control':'no-store'},redirect:'error',cache:'no-store',signal:controller.signal});
   if(res.status===200){
    const reader=res.body.getReader();let n=0,chunks=[];for(;;){const {done,value}=await reader.read();if(done)break;n+=value.length;if(n>128*1024){await reader.cancel();outcome='invalid';throw Error('oversize')}chunks.push(Buffer.from(value))}
    outcome=auth.applyProjection(Buffer.concat(chunks).toString('utf8'),{host:HOST})?'accepted':'invalid';
   }else{outcome='http';await res.body?.cancel()}
  }catch{if(controller.signal.aborted)outcome='timeout' /* never log token, bearer or raw errors */}
  finally{clearTimeout(timeout);active=null}
  const duration=performance.now()-started;
  if(stopped)return;
  metrics.lastAttemptDurationMs=Math.round(duration);metrics.maxAttemptDurationMs=Math.max(metrics.maxAttemptDurationMs,metrics.lastAttemptDurationMs);metrics.lastOutcome=outcome;
  const ok=outcome==='accepted';
  if(ok){const n=Date.now();if(metrics.lastAcceptedAt)metrics.maxAcceptedGapMs=Math.max(metrics.maxAcceptedGapMs,n-metrics.lastAcceptedAt);metrics.lastAcceptedAt=n;metrics.accepted++}
  else{metrics.failures++;metrics[outcome+'Failures']++}
  log(ok?'control accepted':'control unavailable or invalid');
  // One in-flight request only. If OS scheduling is delayed, resume once; never
  // burst/catch-up or extend signed expiry. Healthy 6/min, failures <=12/min.
  timer=setTimeout(run,Math.max(0,(ok?successMs:retryMs)-duration));
 };
 void run();
 return{status(){return {...metrics}},stop(){stopped=true;clearTimeout(timer);active?.abort()}};
}

export function serve(config){
 const {port=4368,upstream=4351,ticketPublicFile,controlPublicFile,bearerFile,proofFile,dbPath}=config;
 if(!Number.isInteger(port)||port!==4368||!dbPath||dbPath===':memory:')throw Error('fixed isolated port and persistent replay store required');
 const proof=readFileSync(proofFile,'utf8').trim(),bearer=readFileSync(bearerFile,'utf8').trim();
 const ticketPublicKey=createPublicKey(readFileSync(ticketPublicFile)),controlPublicKey=createPublicKey(readFileSync(controlPublicFile));
 if(ticketPublicKey.asymmetricKeyType!=='ed25519'||controlPublicKey.asymmetricKeyType!=='ed25519'||ticketPublicKey.export({type:'spki',format:'der'}).equals(controlPublicKey.export({type:'spki',format:'der'}))||proof===bearer)throw Error('isolated credentials required');
 const auth=new DirectAuth({ticketPublicKey,controlPublicKey,dbPath,leaseSeconds:60});
 const control=startControl({auth,bearer,log:x=>console.log(new Date().toISOString(),x)});
 const server=http.createServer(createHandler({auth,upstream,proof,controlStatus:()=>control.status()}));server.requestTimeout=30000;server.headersTimeout=10000;server.maxHeadersCount=40;
 server.listen(port,'127.0.0.1');
 let closing=false;function stop(){if(closing)return;closing=true;control.stop();server.close(()=>auth.close());server.closeAllConnections()}
 process.once('SIGINT',stop);process.once('SIGTERM',stop);return {server,stop};
}
