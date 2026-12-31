// Independent loopback HTTP origin. No credentials, mail data, DB, outbound fetch, or request logs.
import http from 'node:http'
import { randomBytes } from 'node:crypto'
export const PARENT='https://mail.beyourlover.com'
export const HELPER='https://mail-images.beyourlover.com'
export function safeOrigin(raw){
 try{
  const u=new URL(raw),h=u.hostname
  if(u.origin!==raw||u.protocol!=='https:'||u.username||u.password||u.port||u.pathname!=='/'||u.search||u.hash)return null
  if(!/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/.test(h)||h.length>253)return null
  if(/\.(?:localhost|local|internal|lan|test|invalid|home|corp)$/i.test(h)||h==='beyourlover.com'||h.endsWith('.beyourlover.com'))return null
  return u.origin
 }catch{return null}
}
const script=(target,parent)=>`let used=false;
addEventListener('message',async e=>{
 if(used||e.source!==window.parent||e.origin!==${JSON.stringify(parent)}||e.data?.op!=='load'||typeof e.data.nonce!=='string'||!/^[a-f0-9-]{36}$/.test(e.data.nonce))return;
 used=true;const token=e.data.nonce;let data='',ok=false;const ctrl=new AbortController();const timer=setTimeout(()=>ctrl.abort(),10000);
 try{
  if(typeof e.data.url!=='string'||e.data.url.length>2048)throw Error('url');const u=new URL(e.data.url);
  if(u.origin!==${JSON.stringify(target)}||u.username||u.password||u.hash)throw Error('origin');
  const r=await fetch(u.href,{mode:'cors',credentials:'omit',redirect:'error',referrerPolicy:'no-referrer',cache:'no-store',signal:ctrl.signal});
  if(!r.ok||!r.body)throw Error('fetch');const type=(r.headers.get('content-type')||'').split(';')[0].toLowerCase().trim();
  if(!['image/png','image/jpeg','image/gif','image/webp'].includes(type))throw Error('mime');
  const max=524288;const len=Number(r.headers.get('content-length')||0);if(len>max)throw Error('size');
  const reader=r.body.getReader();let n=0;const chunks=[];while(true){const v=await reader.read();if(v.done)break;n+=v.value.length;if(n>max){await reader.cancel();throw Error('size')}chunks.push(v.value)}
  const b=new Uint8Array(n);let p=0;for(const c of chunks){b.set(c,p);p+=c.length}
  const ascii=(a,z)=>String.fromCharCode(...b.slice(a,z));const png=n>=24&&[137,80,78,71,13,10,26,10].every((x,i)=>b[i]===x);
  if(!(type==='image/png'&&png||type==='image/jpeg'&&n>=4&&b[0]===255&&b[1]===216&&b[2]===255||type==='image/gif'&&n>=10&&/^GIF8[79]a$/.test(ascii(0,6))||type==='image/webp'&&n>=16&&ascii(0,4)==='RIFF'&&ascii(8,12)==='WEBP'))throw Error('magic');
  let binary='';for(let i=0;i<n;i+=8192)binary+=String.fromCharCode(...b.slice(i,i+8192));data='data:'+type+';base64,'+btoa(binary);ok=true;
 }catch{}finally{clearTimeout(timer);window.parent.postMessage({op:'result',nonce:token,ok,data},${JSON.stringify(parent)})}
});window.parent.postMessage({op:'ready'},${JSON.stringify(parent)});`
export function handler(req,res){
 const headers={'Cache-Control':'no-store, private','Referrer-Policy':'no-referrer','X-Content-Type-Options':'nosniff','Permissions-Policy':'camera=(), microphone=(), geolocation=(), payment=()','Cross-Origin-Resource-Policy':'same-site'}
 function reply(code,b,h={}){res.writeHead(code,{...headers,...(code!==200?{'Content-Type':'text/plain; charset=utf-8','Content-Security-Policy':"default-src 'none'; frame-ancestors 'none'; base-uri 'none'"}:{}),...h});res.end(b)}
 if(req.method!=='GET'||req.url.length>600||req.headers.cookie||req.headers.authorization||req.headers.host!=='mail-images.beyourlover.com')return reply(400,'Denied')
 const u=new URL(req.url,HELPER)
 if(u.pathname!=='/loader'||Array.from(u.searchParams.keys()).length!==1||!u.searchParams.has('origin'))return reply(404,'Not found')
 const target=safeOrigin(u.searchParams.get('origin'));if(!target)return reply(403,'Origin denied')
 const nonce=randomBytes(18).toString('base64')
 return reply(200,'<!doctype html><meta charset=utf-8><script nonce="'+nonce+'">'+script(target,PARENT)+'</script>',{'Content-Type':'text/html; charset=utf-8','Content-Security-Policy':"default-src 'none'; script-src 'nonce-"+nonce+"'; connect-src "+target+"; frame-ancestors "+PARENT+"; sandbox allow-scripts; base-uri 'none'; form-action 'none'"})
}
if(process.argv[1]&&new URL(import.meta.url).pathname===process.argv[1]){const server=http.createServer({requestTimeout:5000,headersTimeout:4000,keepAliveTimeout:2000,maxHeaderSize:8192},handler);server.maxConnections=64;server.listen(46231,'127.0.0.1')}
