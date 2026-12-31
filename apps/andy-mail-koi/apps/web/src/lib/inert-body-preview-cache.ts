/** In-memory only, bounded inert body markup. Callers must use verified exact source keys. */
export const BODY_PREVIEW_TTL_MS=60_000
export type BodyPreview={html:string,expiresAt:number}
type Entry=BodyPreview&{bytes:number}
export function bodyPreviewScope(actor:string|null,id:string|null):string|null {
  if(!actor||!id||!(/^[a-f0-9]{32}~[a-f0-9]{32}~(?:inbox|sent)$/).test(id))return null
  return JSON.stringify([actor,id.split('~')[0]])
}
export class InertBodyPreviewCache {
  private rows=new Map<string,Entry>()
  private total=0
  private ttl:number
  private maxEntries:number
  private maxBytes:number
  constructor(ttl=BODY_PREVIEW_TTL_MS,maxEntries=12,maxBytes=2*1024*1024){this.ttl=ttl;this.maxEntries=maxEntries;this.maxBytes=maxBytes}
  clear(){this.rows.clear();this.total=0}
  private remove(key:string){const row=this.rows.get(key);if(row){this.total-=row.bytes;this.rows.delete(key)}}
  private purge(now:number){for(const [key,row] of this.rows)if(row.expiresAt<=now)this.remove(key)}
  get(key:string,now=Date.now()):BodyPreview|null {
    this.purge(now)
    const row=this.rows.get(key)
    if(!row)return null
    this.rows.delete(key);this.rows.set(key,row)
    return {html:row.html,expiresAt:row.expiresAt}
  }
  put(key:string,html:string,now=Date.now()){
    this.purge(now);this.remove(key)
    // Bound actual JS string memory (UTF-16) conservatively.
    const bytes=html.length*2
    if(!html.trim()||bytes>this.maxBytes)return
    this.rows.set(key,{html,bytes,expiresAt:now+this.ttl});this.total+=bytes
    while(this.rows.size>this.maxEntries||this.total>this.maxBytes){const first=this.rows.keys().next().value;if(first===undefined)break;this.remove(first)}
  }
}
