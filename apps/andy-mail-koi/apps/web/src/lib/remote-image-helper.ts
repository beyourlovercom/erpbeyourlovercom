// Only used after an explicit click in an already verified original body.
export const helperEnabled=import.meta.env.VITE_BYL_REMOTE_IMAGE_HELPER_ENABLED==='true'
const helper='https://mail-images.beyourlover.com'
export function externalImageUrl(raw:string):URL|null{
 try{
  if(raw.length>2048)return null
  const u=new URL(raw),h=u.hostname
  if(u.protocol!=='https:'||u.username||u.password||u.port||u.hash||h.length>253)return null
  if(!/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/.test(h))return null
  if(/\.(?:localhost|local|internal|lan|test|invalid|home|corp)$/i.test(h)||h==='beyourlover.com'||h.endsWith('.beyourlover.com'))return null
  return u
 }catch{return null}
}
export function loadExternalImage(url:URL,signal:AbortSignal):Promise<string|null>{
 return new Promise(resolve=>{
  if(signal.aborted){resolve(null);return}
  const nonce=crypto.randomUUID()
  const frame=document.createElement('iframe')
  frame.sandbox.add('allow-scripts');frame.referrerPolicy='no-referrer'
  frame.setAttribute('credentialless','')
  frame.hidden=true;frame.setAttribute('aria-hidden','true')
  let done=false,sent=false
  const finish=(data:string|null)=>{
   if(done)return;done=true;clearTimeout(timer);window.removeEventListener('message',onMessage);signal.removeEventListener('abort',cancel);frame.remove();resolve(data)
  }
  const cancel=()=>finish(null)
  const onMessage=(e:MessageEvent)=>{
   if(e.source!==frame.contentWindow||e.origin!=='null'||signal.aborted)return
   if(e.data?.op==='ready'&&!sent){sent=true;frame.contentWindow?.postMessage({op:'load',nonce,url:url.href},'*');return}
   if(e.data?.op!=='result'||e.data?.nonce!==nonce||!sent)return
   const x=e.data?.data
   if(e.data?.ok===true&&typeof x==='string'&&x.length<=699100&&/^data:image\/(?:png|jpeg|gif|webp);base64,[A-Za-z0-9+/=]+$/.test(x))finish(x)
   else finish(null)
  }
  const timer=window.setTimeout(cancel,12000)
  window.addEventListener('message',onMessage);signal.addEventListener('abort',cancel,{once:true})
  frame.src=helper+'/loader?origin='+encodeURIComponent(url.origin)
  document.body.append(frame)
 })
}
