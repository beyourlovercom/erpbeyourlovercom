/**
 * LOCAL synthetic HTTPS proof only. No production host, DNS or mail gateway.
 * Tests a separate cookie-less opaque helper origin with per-target CSP.
 */
import assert from 'node:assert/strict'
import { createServer } from 'node:https'
import { randomBytes,createHash } from 'node:crypto'
import { execFileSync } from 'node:child_process'
import { readFileSync,mkdtempSync,rmSync } from 'node:fs'
import { join } from 'node:path'
import { tmpdir } from 'node:os'
const {chromium}=await import(process.env.PLAYWRIGHT_MODULE||'playwright')
const parent='https://mail-preview.synthetic.example',helper='https://mail-image.synthetic.example',target='https://img.synthetic.example',bad='https://bad.synthetic.example'
const dir=mkdtempSync(join(tmpdir(),'mail-image-isolation-test-'))
const cert=join(dir,'cert.pem'),key=join(dir,'key.pem')
execFileSync('openssl',['req','-x509','-newkey','rsa:2048','-nodes','-keyout',key,'-out',cert,'-days','1','-subj','/CN=mail-preview.synthetic.example','-addext','subjectAltName=DNS:mail-preview.synthetic.example,DNS:mail-image.synthetic.example,DNS:img.synthetic.example,DNS:bad.synthetic.example'],{stdio:'ignore'})
const pub=execFileSync('openssl',['x509','-in',cert,'-pubkey','-noout'])
const spki=execFileSync('openssl',['pkey','-pubin','-outform','DER'],{input:pub})
const pin=createHash('sha256').update(spki).digest('base64')
const image=Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZ8AAAAASUVORK5CYII=','base64')
const requests=[]
function nonce(){return randomBytes(16).toString('base64')}
function reply(res,code,body,headers={}){res.writeHead(code,{'Cache-Control':'no-store','Referrer-Policy':'no-referrer','X-Content-Type-Options':'nosniff',...headers});res.end(body)}
function safeOrigin(raw){try{const u=new URL(raw);return u.protocol==='https:'&&!u.username&&!u.password&&!u.port&&!u.hash&&u.pathname==='/'&&!u.search&&u.origin===raw&&/^[a-z0-9][a-z0-9.-]*\.[a-z]{2,63}$/i.test(u.hostname)&&! /\.(localhost|local|internal|lan|test|invalid)$/i.test(u.hostname)?u.origin:null}catch{return null}}
const server=createServer({key:readFileSync(key),cert:readFileSync(cert)},(req,res)=>{
 const hostname=(req.headers.host||'').split(':')[0],origin='https://'+hostname
 const u=new URL(req.url,origin)
 // Aggregate-only proof; fixture never logs path queries or cookie values.
 requests.push({host:hostname,path:u.pathname,cookie:!!req.headers.cookie,referer:!!req.headers.referer,origin:req.headers.origin||null})
 if(origin===parent){
  const n=nonce(),mode=u.searchParams.get('case')||'ok'
  const scenario={ok:target+'/ok',redirect:target+'/redirect',wrong:bad+'/wrong',mime:target+'/mime',large:target+'/large',csrf:target+'/ok'}[mode]||target+'/ok'
  const script=`const token=crypto.randomUUID();let frame=null;const status=document.getElementById('result');const out=document.getElementById('output');window.addEventListener('message',e=>{if(!frame||e.source!==frame.contentWindow||e.origin!=='null'||e.data?.nonce!==token||e.data?.op!=='result')return;status.textContent=e.data.ok?'loaded':'blocked';if(e.data.ok&&/^data:image\\/(png|jpeg|gif|webp);base64,[A-Za-z0-9+/=]+$/.test(e.data.data)){out.src=e.data.data}else if(e.data.ok)status.textContent='blocked';frame.remove();frame=null});document.getElementById('load').addEventListener('click',()=>{if(frame)return;status.textContent='pending';frame=document.createElement('iframe');frame.setAttribute('sandbox','allow-scripts');frame.referrerPolicy='no-referrer';frame.src=${JSON.stringify(helper+'/loader?origin='+encodeURIComponent(target))};frame.onload=()=>frame?.contentWindow?.postMessage({op:'load',nonce:token,url:${JSON.stringify(scenario)}},'*');document.body.append(frame);});`
  return reply(res,200,`<!doctype html><button id=load>Load external picture</button><p id=result>blocked by default</p><img id=output alt=fixture><script nonce="${n}">${script}</script>`,{'Content-Type':'text/html','Set-Cookie':'__Host-fixture=synthetic; Secure; HttpOnly; Path=/; SameSite=Strict','Content-Security-Policy':`default-src 'none'; script-src 'nonce-${n}'; connect-src 'self'; img-src data:; frame-src ${helper}; frame-ancestors 'none'; base-uri 'none'; form-action 'none'`})
 }
 if(origin===helper&&u.pathname==='/loader'){
  const selected=safeOrigin(u.searchParams.get('origin')||'')
  if(selected!==target)return reply(res,403,'origin denied')
  const n=nonce()
  const script=`let used=false;window.addEventListener('message', async e=>{if(used||e.source!==parent||e.origin!==${JSON.stringify(parent)}||e.data?.op!=='load'||typeof e.data.nonce!=='string'||!/^[a-f0-9-]{36}$/.test(e.data.nonce))return;used=true;const token=e.data.nonce;let ok=false,data='';const abort=new AbortController(),timer=setTimeout(()=>abort.abort(),12000);try{const u=new URL(e.data.url);if(u.origin!==${JSON.stringify(target)}||u.protocol!=='https:'||u.username||u.password||u.port||u.hash||e.data.url.length>2048)throw Error('denied');const r=await fetch(u.href,{credentials:'omit',redirect:'error',referrerPolicy:'no-referrer',mode:'cors',signal:abort.signal,cache:'no-store'});const type=(r.headers.get('content-type')||'').split(';')[0].trim().toLowerCase();const raster={'image/png':[137,80,78,71,13,10,26,10],'image/jpeg':[255,216,255],'image/gif':[71,73,70,56],'image/webp':[82,73,70,70]};const magic=raster[type],limit=512*1024;if(!r.ok||!magic||!r.body||Number(r.headers.get('content-length')||0)>limit)throw Error('unsupported');const reader=r.body.getReader(),parts=[];let size=0;try{while(true){const x=await reader.read();if(x.done)break;size+=x.value.length;if(size>limit)throw Error('large');parts.push(x.value)}}catch(err){await reader.cancel().catch(()=>{});throw err}const bytes=new Uint8Array(size);let at=0;for(const x of parts){bytes.set(x,at);at+=x.length}if(!magic.every((v,i)=>bytes[i]===v)||(type==='image/webp'&&String.fromCharCode(...bytes.slice(8,12))!=='WEBP'))throw Error('magic');let raw='';for(let p=0;p<bytes.length;p+=8192)raw+=String.fromCharCode(...bytes.subarray(p,p+8192));data='data:'+type+';base64,'+btoa(raw);ok=true}catch{}finally{clearTimeout(timer);parent.postMessage({op:'result',nonce:token,ok,data},${JSON.stringify(parent)})}});`
  return reply(res,200,`<!doctype html><script nonce="${n}">${script}</script>`,{'Content-Type':'text/html','Content-Security-Policy':`default-src 'none'; script-src 'nonce-${n}'; connect-src ${selected}; frame-ancestors ${parent}; sandbox allow-scripts; base-uri 'none'; form-action 'none'`})
 }
 if(origin===target){
  const headers={'Access-Control-Allow-Origin':'*','Content-Type':'image/png'}
  if(u.pathname==='/redirect')return reply(res,302,'redirect',{...headers,Location:bad+'/redirected'})
  if(u.pathname==='/mime')return reply(res,200,'<svg/>',{...headers,'Content-Type':'image/svg+xml'})
  if(u.pathname==='/large')return reply(res,200,Buffer.alloc(512*1024+1),{...headers,'Content-Length':String(512*1024+1)})
  if(u.pathname==='/ok')return reply(res,200,image,headers)
 }
 return reply(res,404,'no')
})
await new Promise(resolve=>server.listen(0,'127.0.0.1',resolve))
const port=server.address().port
const map=[parent,helper,target,bad].map(x=>'MAP '+new URL(x).hostname+' 127.0.0.1:'+port).join(',')
let browser
try{
 browser=await chromium.launch({headless:true,...(process.env.CHROME_PATH?{executablePath:process.env.CHROME_PATH}:{}),args:['--host-resolver-rules='+map,'--ignore-certificate-errors-spki-list='+pin,'--no-proxy-server']})
 for(const mode of ['ok','redirect','wrong','mime','large']){
  const p=await browser.newPage(),external=[]
  await p.route('**/*',r=>{const u=new URL(r.request().url());if(u.protocol==='data:'||[parent,helper,target,bad].includes(u.origin))return r.continue();external.push(u.origin);return r.abort()})
  requests.length=0
  await p.goto(parent+'/?case='+mode)
  assert.equal(requests.filter(x=>x.host===new URL(target).hostname).length,0,'no pre-click network')
  assert.equal(await p.locator('#result').textContent(),'blocked by default')
  await p.evaluate(()=>window.postMessage({op:'result',nonce:'spoof',ok:true,data:'data:image/png;base64,eA=='},'*'))
  assert.equal(await p.locator('#result').textContent(),'blocked by default','spoof ignored')
  await p.locator('#load').click()
  await p.waitForFunction(()=>['loaded','blocked'].includes(document.querySelector('#result')?.textContent),null,{timeout:15000})
  assert.equal(await p.locator('#result').textContent(),mode==='ok'?'loaded':'blocked')
  if(mode==='ok')assert.equal(await p.locator('#output').getAttribute('src'),'data:image/png;base64,'+image.toString('base64'))
  const fetched=requests.filter(x=>x.host===new URL(target).hostname)
  assert.equal(fetched.length,mode==='wrong'?0:1)
  assert(fetched.every(x=>!x.cookie&&!x.referer&&x.origin==='null'),'opaque anonymous fetch no cookie/referrer')
  assert(requests.filter(x=>x.host===new URL(helper).hostname).every(x=>!x.cookie&&!x.referer),'separate helper origin sends no mail cookie/referrer')
  assert.equal(requests.filter(x=>x.host===new URL(bad).hostname).length,0,'wrong origin and redirects never followed')
  assert.equal(external.length,0,external.join(','))
  console.log(JSON.stringify({mode,preClickRequests:0,remoteRequests:fetched.length,loaded:mode==='ok',cookie:false,referrer:false,csp:'exact target only',external:0}))
  await p.close()
 }
}finally{await browser?.close();await new Promise(resolve=>server.close(resolve));rmSync(dir,{recursive:true,force:true})}
