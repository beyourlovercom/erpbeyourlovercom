import {createHmac} from 'node:crypto';
export function makeNativeMint({origin,key}) {
 if(!/^http:\/\/127\.0\.0\.1:\d+$/.test(origin)||!/^[a-f0-9]{64}$/.test(key)) throw Error('native mint scope');
 return async payload=>{
  const raw=JSON.stringify(payload), signature=createHmac('sha256',Buffer.from(key,'hex')).update('andy-native-launch-v1\n'+raw).digest('hex');
  const r=await fetch(origin+'/api/auth/andy-launch',{method:'POST',headers:{'content-type':'application/json','x-andy-native-launch-signature':signature},body:raw,redirect:'error',signal:AbortSignal.timeout(5000)});
  if(!r.ok)throw Error('native mint denied');
  return await r.json();
 }
}
export async function handleNativeLaunch(req,res,{consumer,peerVerified,destination}) {
 const deny=status=>{res.writeHead(status,{'cache-control':'no-store','x-robots-tag':'noindex,nofollow'});res.end();};
 if(req.url!=='/andy-native-launch'||req.method!=='POST'||!peerVerified||!/^application\/x-www-form-urlencoded(?:;|$)/i.test(req.headers['content-type']||''))return deny(403);
 let b='';for await(const x of req){b+=x;if(b.length>4096)return deny(413)}
 const f=new URLSearchParams(b);if(Array.from(f.keys()).join(',')!=='ticket')return deny(403);
 const out=await consumer.consume({ticket:f.get('ticket'),origin:req.headers.origin,peerVerified});
 if(out.status!==200){if(out.location){res.writeHead(out.status,{location:out.location,'cache-control':'no-store'});res.end();return;}return deny(out.status);}
 const h=nativeLaunchHtml(out.token,destination);res.writeHead(200,h.headers);return res.end(h.html);
}
import {nativeLaunchHtml} from './launch-ticket.mjs';
