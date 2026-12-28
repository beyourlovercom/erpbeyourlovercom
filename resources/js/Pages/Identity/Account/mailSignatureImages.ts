import cached from '../../../../../apps/byl-mail-center/signature_icons.json'

const icons:Record<string,string> = cached
const prefix='byl-signature-', suffix='@signature.local'
const path='/wp-content/uploads/2025/08/'
export function knownSignatureIcon(src:string):string|undefined {
    if(src.startsWith('cid:'+prefix)&&src.endsWith(suffix)){
        const name=src.slice(4+prefix.length,-suffix.length)
        return Object.hasOwn(icons,name)?name:undefined
    }
    for(const host of ['www.beyourlover.com','beyourlover.com'])for(const scheme of ['https','http']){
        const p=scheme+'://'+host+path
        if(src.startsWith(p)&&Object.hasOwn(icons,src.slice(p.length)))return src.slice(p.length)
    }
    return Object.keys(icons).find(name=>icons[name]===src)
}
export function signatureIconCid(name:string){return 'cid:'+prefix+name+suffix}
export function signatureIconData(name:string){return Object.hasOwn(icons,name)?icons[name]:''}
export function permittedRemoteImage(raw:string):string|undefined{
    if(raw.length>2048||/[\u0000-\u0020\u007f\\]/.test(raw))return
    try{
        const u=new URL(raw),h=u.hostname
        if(u.protocol!=='https:'||u.username||u.password||u.port||u.hash||!/^([a-z0-9][a-z0-9.-]*)\.[a-z]{2,63}$/i.test(h)||/\.(localhost|local|internal|lan|test|invalid)$/i.test(h))return
        return raw
    }catch{return}
}
const maxImage=512*1024
const raster:Record<string,number[]>={'image/png':[137,80,78,71,13,10,26,10],'image/jpeg':[255,216,255],'image/gif':[71,73,70,56],'image/webp':[82,73,70,70]}
export async function explicitRemoteImage(url:string,signal:AbortSignal,budget:number):Promise<{data:string;size:number}>{
    if(!permittedRemoteImage(url))throw Error('remote image rejected')
    // Browser-only anonymous CORS. No ERP proxy, cookies, referrer or redirects.
    const r=await fetch(url,{credentials:'omit',redirect:'error',referrerPolicy:'no-referrer',mode:'cors',signal,cache:'no-store'})
    const kind=(r.headers.get('content-type')||'').split(';')[0].trim().toLowerCase(),sig=raster[kind]
    const limit=Math.min(maxImage,budget),declared=Number(r.headers.get('content-length')||0)
    if(!r.ok||!sig||!r.body||declared>limit||limit<=0)throw Error('unsupported image response')
    const reader=r.body.getReader(),chunks:Uint8Array[]=[]
    let size=0
    try{
        while(true){const item=await reader.read();if(item.done)break;size+=item.value.length;if(size>limit)throw Error('image size exceeded');chunks.push(item.value)}
    }catch(e){await reader.cancel().catch(()=>{});throw e}
    const bytes=new Uint8Array(size);let i=0;for(const chunk of chunks){bytes.set(chunk,i);i+=chunk.length}
    if(!sig.every((n,j)=>bytes[j]===n)||(kind==='image/webp'&&String.fromCharCode(...bytes.slice(8,12))!=='WEBP'))throw Error('invalid raster')
    let raw='';for(let start=0;start<bytes.length;start+=8192)raw+=String.fromCharCode(...bytes.subarray(start,start+8192))
    return {data:'data:'+kind+';base64,'+btoa(raw),size}
}
export function remoteImageUrls(html:string):string[]{
    const t=document.createElement('template');t.innerHTML=html
    return [...new Set(Array.from(t.content.querySelectorAll('span[data-byl-remote-image]')).map(el=>permittedRemoteImage(el.getAttribute('data-byl-remote-image')||'')).filter((v):v is string=>Boolean(v)))].slice(0,8)
}
export function localMailImages(html:string,loaded:Record<string,string>={}):string{
    const t=document.createElement('template');t.innerHTML=html
    for(const img of t.content.querySelectorAll('img')){
        const src=img.getAttribute('src')||'',marker=img.getAttribute('data-byl-signature-icon')||'',name=Object.hasOwn(icons,marker)?marker:knownSignatureIcon(src)
        img.removeAttribute('data-byl-signature-icon')
        if(name)img.setAttribute('src',signatureIconData(name))
        else if(!/^data:image\/(png|jpeg|gif|webp);base64,[A-Za-z0-9+/=]+$/.test(src))img.removeAttribute('src')
        img.removeAttribute('srcset')
    }
    for(const el of t.content.querySelectorAll('[data-byl-remote-image]')){
        const url=permittedRemoteImage(el.getAttribute('data-byl-remote-image')||'')
        el.removeAttribute('data-byl-remote-image')
        if(url&&loaded[url]){
            const img=document.createElement('img');img.src=loaded[url];img.alt=el.textContent||'';el.replaceWith(img)
        }
    }
    return t.innerHTML
}
