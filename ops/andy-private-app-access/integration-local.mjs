import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import net from 'node:net';
import https from 'node:https';
import http from 'node:http';
import { spawn, execFileSync } from 'node:child_process';
import { createHmac, createHash, randomBytes } from 'node:crypto';
import assert from 'node:assert/strict';
import { AndyAppAccessClient } from './client.mjs';

const root=path.resolve(new URL('../../',import.meta.url).pathname);
const dir=fs.mkdtempSync(path.join(os.tmpdir(),'andy-policy-integration-'));
const wait=ms=>new Promise(r=>setTimeout(r,ms));
const port=async()=>{const s=net.createServer();await new Promise(r=>s.listen(0,'127.0.0.1',r));const n=s.address().port;await new Promise(r=>s.close(r));return n;};
const children=[];
function start(exe,args,env,log){const fd=fs.openSync(path.join(dir,log),'w',0o600);const p=spawn(exe,args,{cwd:root,env,detached:true,stdio:['ignore',fd,fd]});fs.closeSync(fd);children.push(p);return p;}
function exec(exe,args,env){return execFileSync(exe,args,{cwd:root,env,encoding:'utf8',stdio:['ignore','pipe','pipe'],timeout:120000});}
async function ready(test,p){for(let i=0;i<80;i++){if(p.exitCode!==null)throw Error('isolated process exited before ready');try{if(await test())return}catch{}await wait(200)}throw Error('isolated process readiness timeout')}
function req(origin,ca,raw,signature){return new Promise((resolve,reject)=>{const q=https.request(origin+'/internal/andy-app-access/check',{method:'POST',ca,rejectUnauthorized:true,headers:{'Content-Type':'application/json','Content-Length':raw.length,'X-Andy-App-Signature':signature},agent:false},r=>{let a=[];r.on('data',d=>a.push(d));r.on('end',()=>resolve({status:r.statusCode,body:JSON.parse(Buffer.concat(a))}));});q.setTimeout(3000,()=>q.destroy(Error('timeout')));q.on('error',reject);q.end(raw)})}
let tlsServer;try{
 const redisPort=await port(),appPort=await port(),db=path.join(dir,'sandbox.sqlite');fs.closeSync(fs.openSync(db,'wx',0o600));
 const keys={seo:randomBytes(32).toString('hex'),analytics:randomBytes(32).toString('hex')};
 const env={...process.env,APP_ENV:'testing',APP_KEY:'base64:'+randomBytes(32).toString('base64'),DB_CONNECTION:'sqlite',DB_DATABASE:db,DB_URL:'',CACHE_STORE:'redis',SESSION_DRIVER:'array',QUEUE_CONNECTION:'sync',MAIL_MAILER:'array',ERP_LOCAL_ADMIN_BYPASS:'false',REDIS_CLIENT:'phpredis',REDIS_HOST:'127.0.0.1',REDIS_PORT:String(redisPort),REDIS_URL:'',REDIS_PASSWORD:'null',REDIS_DB:'0',REDIS_CACHE_DB:'1',ANDY_APP_ACCESS_ENABLED:'true',ANDY_APP_ACCESS_PRIVATE_TRANSPORT_VERIFIED:'true',ANDY_APP_ACCESS_SEO_ENABLED:'true',ANDY_APP_ACCESS_ANALYTICS_ENABLED:'true',ANDY_APP_ACCESS_SEO_HMAC_KEY:keys.seo,ANDY_APP_ACCESS_ANALYTICS_HMAC_KEY:keys.analytics,ANDY_APP_ACCESS_SEO_SOURCE_IPS:'127.0.0.1',ANDY_APP_ACCESS_ANALYTICS_SOURCE_IPS:'127.0.0.1',ANDY_APP_ACCESS_NONCE_STORE:'redis'};
 assert(!fs.existsSync(path.join(root,'bootstrap/cache/config.php')),'candidate cached configuration not allowed');
 const rp=start('redis-server',['--bind','127.0.0.1','--port',String(redisPort),'--save','','--appendonly','no','--maxmemory','16mb','--maxmemory-policy','noeviction','--dir',dir],env,'redis.log');
 await ready(()=>exec('redis-cli',['-p',String(redisPort),'ping'],env).trim()==='PONG',rp);
 exec('php',['artisan','migrate','--force','--no-interaction'],env);
 const bootstrap='require "vendor/autoload.php"; $a=require "bootstrap/app.php"; $a->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap(); ';
 const create=bootstrap+'$p=App\\Models\\Permission::firstOrCreate(["key"=>"marketing.view"],["label"=>"marketing.view"]); $r=App\\Models\\Role::firstOrCreate(["key"=>"andy-policy-integration"],["label"=>"UAT fixture"]);$r->permissions()->syncWithoutDetaching([$p->id]);$u=App\\Models\\User::factory()->create(["email"=>"policy-owner-uat@example.invalid","is_active"=>true]);$u->roles()->attach($r);echo $u->id;';
 const id=Number(exec('php',['-r',create],env).trim());assert(Number.isSafeInteger(id)&&id>0);
 env.ANDY_APP_ACCESS_SEO_ERP_IDS=String(id);env.ANDY_APP_ACCESS_ANALYTICS_ERP_IDS=String(id);env.PHP_CLI_SERVER_WORKERS='4';
 const ap=start('php',['-S','127.0.0.1:'+appPort,'public/index.php'],env,'erp.log');
 await ready(async()=>{const r=await fetch('http://127.0.0.1:'+appPort+'/up');return r.status===200},ap);
 const key=path.join(dir,'key.pem'),crt=path.join(dir,'cert.pem');exec('openssl',['req','-x509','-newkey','rsa:2048','-nodes','-keyout',key,'-out',crt,'-days','1','-subj','/CN=localhost','-addext','subjectAltName=IP:127.0.0.1,DNS:localhost'],env);
 const ca=fs.readFileSync(crt);tlsServer=https.createServer({key:fs.readFileSync(key),cert:ca},(r,s)=>{
  if(r.method!=='POST'||r.url!=='/internal/andy-app-access/check'){s.writeHead(404);return s.end()}
  const proxy=http.request({host:'127.0.0.1',port:appPort,path:r.url,method:r.method,headers:r.headers},rr=>{s.writeHead(rr.statusCode,rr.headers);rr.pipe(s)});
  proxy.on('error',()=>{s.writeHead(503);s.end()});r.pipe(proxy);
 });
 await new Promise(r=>tlsServer.listen(0,'127.0.0.1',r));
 const origin='https://127.0.0.1:'+tlsServer.address().port;
 const client=app=>new AndyAppAccessClient({origin,app,erpUserId:id,identity:'policy-owner-uat@example.invalid',keyHex:keys[app],ca});
 assert.equal((await client('seo').check()).allow,true);assert.equal((await client('analytics').check()).allow,true);
 const nonce=randomBytes(16).toString('hex'),issued_at=Math.floor(Date.now()/1000),raw=Buffer.from(JSON.stringify({app:'seo',erp_user_id:id,identity:'policy-owner-uat@example.invalid',issued_at,nonce}));
 const canonical=['andy-app-access-v1','POST','/internal/andy-app-access/check','seo',String(issued_at),nonce,createHash('sha256').update(raw).digest('hex')].join('\n');
 const sig=createHmac('sha256',Buffer.from(keys.seo,'hex')).update(canonical).digest('hex');
 const replay=await Promise.all(Array.from({length:16},()=>req(origin,ca,raw,sig)));
 assert.equal(replay.filter(x=>x.status===200&&x.body.allow).length,1);assert.equal(replay.filter(x=>x.status===409&&!x.body.allow).length,15);
 const change=bootstrap+'$u=App\\Models\\User::query()->findOrFail('+id+');$p=App\\Models\\Permission::query()->where("key","marketing.view")->value("id");$r=$u->roles()->firstOrFail();';
 exec('php',['-r',change+'$r->permissions()->detach($p);'],env);assert.equal((await client('seo').check()).allow,false);assert.equal((await client('analytics').check()).allow,false);
 exec('php',['-r',change+'$r->permissions()->syncWithoutDetaching([$p]);'],env);assert.equal((await client('seo').check()).allow,true);
 exec('php',['-r',change+'$u->update(["is_active"=>false]);'],env);assert.equal((await client('seo').check()).allow,false);
 const invalid=new AndyAppAccessClient({origin,app:'seo',erpUserId:id,identity:'policy-owner-uat@example.invalid',keyHex:keys.analytics,ca});assert.equal((await invalid.check()).allow,false);
 const summary={pass:true,realLaravelEndpoint:true,realRedis:true,tlsVerified:true,independentAppKeys:true,concurrentRequests:16,accepted:1,replayRejected:15,liveFixtureRoleRevoke:true,fixtureRestored:true,disabledAccountDenied:true,production:false,actualErpCallback:false};
 if(process.env.ANDY_POLICY_EVIDENCE_FILE)fs.writeFileSync(process.env.ANDY_POLICY_EVIDENCE_FILE,JSON.stringify(summary,null,2),{mode:0o600});console.log(JSON.stringify(summary));
}finally{
 if(tlsServer){tlsServer.closeAllConnections();await new Promise(r=>tlsServer.close(r));}
 for(const child of children.reverse()){try{process.kill(-child.pid,'SIGTERM')}catch{}}
 await wait(500);
 for(const child of children){try{process.kill(-child.pid,'SIGKILL')}catch{}}
 fs.rmSync(dir,{recursive:true,force:true});
}
