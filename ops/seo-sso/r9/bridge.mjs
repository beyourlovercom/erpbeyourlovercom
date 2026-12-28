import http from 'node:http';
import https from 'node:https';
import {createHmac,createHash,timingSafeEqual} from 'node:crypto';
import {DatabaseSync} from 'node:sqlite';
import {readFileSync} from 'node:fs';
const hash=v=>createHash('sha256').update(v).digest('hex');
const hex=(v,n)=>typeof v==='string'&&new RegExp('^[a-f0-9]{'+n+'}$').test(v);
const safeUri=v=>typeof v==='string'&&v.length<=4096&&v.startsWith('/')&&!v.startsWith('//')&&!/[\x00-\x20\x7f\\#]/.test(v)&&/^\/[A-Za-z0-9_./-]*$/.test(v.split('?')[0])&&!/(?:^|\/)\.{1,2}(?:\/|$)|\/\//.test(v.split('?')[0]);
export function nonceStore(path=':memory:'){
 const db=new DatabaseSync(path);
 db.exec('PRAGMA busy_timeout=2000; CREATE TABLE IF NOT EXISTS nonce (id TEXT PRIMARY KEY,expires INTEGER NOT NULL)');
 return {consume(id,now){
 try {db.exec('BEGIN IMMEDIATE');db.prepare('DELETE FROM nonce WHERE expires < ?').run(now);
 let r=db.prepare('INSERT OR IGNORE INTO nonce VALUES (?,?)').run(id,now+90);db.exec('COMMIT');return r.changes===1;}
 catch {try{db.exec('ROLLBACK')}catch{}return false}
 },close(){db.close()}};
}
export function verify({method,url,headers,body,peer,expectedPeer,key,nonces,now=Math.floor(Date.now()/1000)}){
 if(peer!==expectedPeer||!Buffer.isBuffer(key)||key.length!==32||!Buffer.isBuffer(body)||body.length>1048576||!['GET','HEAD','POST'].includes(method)||!safeUri(url)||(method!=='POST'&&body.length))return null;
 const actor=headers['x-andy-seo-actor'],binding=headers['x-andy-seo-binding'],stamp=headers['x-andy-seo-timestamp'],nonce=headers['x-andy-seo-nonce'],sig=headers['x-andy-seo-signature'];
 if(typeof actor!=='string'||!/^[1-9][0-9]{0,9}$/.test(actor)||!hex(binding,64)||typeof stamp!=='string'||!/^[0-9]{10}$/.test(stamp)||Math.abs(now-Number(stamp))>30||!hex(nonce,32)||!hex(sig,64))return null;
 const canonical=['andy-seo-sso-r9',method,url,actor,binding,stamp,nonce,hash(body)].join('\n');
 const expected=createHmac('sha256',key).update(canonical).digest();
 if(!timingSafeEqual(expected,Buffer.from(sig,'hex'))||!nonces.consume(nonce,now))return null;
 return {actor,binding};
}
export function createHandler({key,nonces,expectedPeer,upstream,proof}){
 if(!hex(proof,64)||!Number.isInteger(upstream)||upstream<1024||!expectedPeer)throw Error('invalid fixed transport config');
 const deny=(res,status)=>{if(res.headersSent){res.destroy();return}res.writeHead(status,{'content-type':'text/plain','cache-control':'private,no-store','x-robots-tag':'noindex,nofollow'});res.end('SEO private transport '+status)};
 return async(req,res)=>{
 try{
  if(req.socket.remoteAddress!==expectedPeer||!safeUri(req.url))return deny(res,403);
  let chunks=[],size=0;
  for await(const c of req){size+=c.length;if(size>1048576){deny(res,413);req.destroy();return}chunks.push(c)}
  const body=Buffer.concat(chunks),identity=verify({method:req.method,url:req.url,headers:req.headers,body,peer:req.socket.remoteAddress,expectedPeer,key,nonces});
  if(!identity)return deny(res,403);
  let headers={host:'seo.beyourlover.com','x-andy-r9-proof':proof,'x-andy-r9-actor':identity.actor,'x-andy-r9-binding':identity.binding,'x-forwarded-proto':'https','accept-encoding':'identity'};
  const cookie=req.headers.cookie;
  if(typeof cookie==='string'&&/^ANDYSEO_NATIVE=[A-Za-z0-9,-]{16,128}$/.test(cookie))headers.cookie=cookie;
  if(req.method==='POST'){
    if(req.headers.origin!=='https://seo.beyourlover.com'||typeof req.headers['content-type']!=='string'||!/^application\/x-www-form-urlencoded(?:;\s*charset=UTF-8)?$/i.test(req.headers['content-type']))return deny(res,403);
    headers.origin='https://seo.beyourlover.com';headers['content-type']=req.headers['content-type'];headers['content-length']=String(body.length);
  }
  const target=http.request({hostname:'127.0.0.1',port:upstream,path:req.url,method:req.method,headers,timeout:25000},r=>{
    const h={};for(const k of ['content-type','content-length','location','set-cookie'])if(r.headers[k]!==undefined)h[k]=r.headers[k];
    h['cache-control']='private,no-store';h['x-robots-tag']='noindex,nofollow';res.writeHead(r.statusCode||502,h);r.pipe(res);
  });
  target.on('error',()=>deny(res,502));target.on('timeout',()=>target.destroy());req.on('aborted',()=>target.destroy());target.end(body);
 }catch{deny(res,503)}
 };
}
export function serve({address,port=10447,expectedPeer,keyPath,proofPath,certPath,certKeyPath,sqlitePath,upstream}){
 if(!/^100\.(?:6[4-9]|[7-9]\d|1[01]\d|12[0-7])\.\d{1,3}\.\d{1,3}$/.test(address)||!/^100\.(?:6[4-9]|[7-9]\d|1[01]\d|12[0-7])\.\d{1,3}\.\d{1,3}$/.test(expectedPeer)||address===expectedPeer||port!==10447)throw Error('private addresses only');
 const key=readFileSync(keyPath,'utf8').trim(),proof=readFileSync(proofPath,'utf8').trim();
 if(!hex(key,64)||!hex(proof,64)||key===proof)throw Error('invalid isolated bridge key');
 const server=https.createServer({cert:readFileSync(certPath),key:readFileSync(certKeyPath),minVersion:'TLSv1.2'},createHandler({key:Buffer.from(key,'hex'),proof,expectedPeer,nonces:nonceStore(sqlitePath),upstream}));
 server.requestTimeout=30000;server.headersTimeout=10000;server.maxHeadersCount=40;server.listen(port,address);return server;
}
