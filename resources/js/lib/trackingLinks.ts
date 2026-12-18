// Only actual carrier identity chooses the destination. No number-prefix guessing.
export type TrackingRule={name:string; aliases:string[]; template:string|null}
const universalTracking='https://t.17track.net/en#nums='
const normal=(s:unknown)=>typeof s==='string'?s.trim().toLowerCase().replace(/[-_\s]+/g,' '):''
export const defaults:TrackingRule[]=[
 {name:'USPS',aliases:['United States Postal Service'],template:'https://tools.usps.com/go/TrackConfirmAction?tLabels={tracking_number}'},
 {name:'DHL',aliases:['DHL Express','DHL API','DHL Paket'],template:'https://www.dhl.de/en/privatkunden/dhl-sendungsverfolgung.html?piececode={tracking_number}'},
 {name:'4PX',aliases:['4PX Express','递四方','速达','4PX / 速达','速达 / 4PX'],template:universalTracking+'{tracking_number}'},
 {name:'UPS',aliases:[],template:'https://www.ups.com/track?tracknum={tracking_number}'},
 {name:'FedEx',aliases:[],template:'https://www.fedex.com/fedextrack/?trknbr={tracking_number}'},
 {name:'Royal Mail',aliases:[],template:'https://www.royalmail.com/track-your-item#/tracking-results/{tracking_number}'},
 {name:'Canada Post',aliases:['CAPOST'],template:'https://www.canadapost-postescanada.ca/track-reperage/en#/details/{tracking_number}'},
]
export const validTracking=(s:unknown):s is string=>typeof s==='string'&&/^[A-Za-z0-9][A-Za-z0-9._:/+\-]{0,127}$/.test(s)
export function safeTrackingUrl(template:string,number:string):string|null{
 if(!validTracking(number)||!template.startsWith('https://')||template.split('{tracking_number}').length!==2||/[\s\\]/.test(template))return null
 const authority=template.slice(8).split(/[/?#]/)[0]
 if(!/^[a-z0-9.-]+$/i.test(authority)||!authority.includes('.')||authority.includes('..'))return null
 try{const u=new URL(template.replace('{tracking_number}',encodeURIComponent(number)));return u.protocol==='https:'&&!u.username&&!u.password&&u.hostname.toLowerCase()===authority.toLowerCase()?u.href:null}catch{return null}
}
function select(carrier:unknown,rules:TrackingRule[]):TrackingRule|undefined{
 const key=normal(carrier);if(!key)return undefined
 const exact=rules.filter(r=>normal(r.name)===key);if(exact.length===1)return exact[0];if(exact.length>1)return undefined
 const alias=rules.filter(r=>r.aliases.some(a=>normal(a)===key));return alias.length===1?alias[0]:undefined
}
const is4px=(carrier:unknown,rules:TrackingRule[])=>normal((select(carrier,rules)??select(carrier,defaults))?.name)==='4px'
const lookupNumber=(number:string,carrier:unknown,rules:TrackingRule[])=>
 is4px(carrier,rules)?number.replace(/[\s\p{White_Space}]+/gu,''):number
const validTrackingFor=(number:unknown,carrier:unknown,rules:TrackingRule[]):number is string=>
 typeof number==='string'&&validTracking(lookupNumber(number,carrier,rules))
export function trackingLink(carrier:unknown,number:string,rules:TrackingRule[]=[]){
 const destinationNumber=lookupNumber(number,carrier,rules)
 if(!validTracking(destinationNumber))return null
 // This is the ERP shortcut only; do not change the master template or displayed number.
 if(is4px(carrier,rules))return {url:universalTracking+encodeURIComponent(destinationNumber),fallback:true}
 const master=select(carrier,rules)
 const rule=master?.template?master:select(master?.name??carrier,defaults)
 const url=rule?.template?safeTrackingUrl(rule.template,number):null
 return url?{url,fallback:false}:{url:universalTracking+encodeURIComponent(number),fallback:true}
}
type Row=Record<string,unknown>
const object=(v:unknown):Row=>v&&typeof v==='object'&&!Array.isArray(v)?v as Row:{}
export function trackingParts(value:unknown,row:Row,registry=false,rules:TrackingRule[]=[]):{number:string;carrier:unknown}[]{
 if(typeof value!=='string'||value.trim()==='—'||!value.trim())return []
 const values=value.split(/\s+\/\s+/).map(v=>v.trim())
 const fields=object(row.__orderRegistryValues)
 const carrier=Object.prototype.hasOwnProperty.call(row,"tracking_carrier")?row.tracking_carrier:row.carrier??object(row.shipment).carrier??fields.of__shipments__carrier
 const raw=fields.of__shipments__tracking_number, carriers=fields.of__shipments__carrier
 if(registry&&Array.isArray(raw)){
  const parts=raw.flatMap(r=>{const n=object(r);const matches=Array.isArray(carriers)?carriers.filter(c=>object(c).record_id===n.record_id):[]
   const matched=matches.length===1?object(matches[0]).value:undefined
   return validTrackingFor(n.value,matched,rules)?[{number:n.value,carrier:matched}]:[]})
  if(values.every((v):boolean=>validTracking(v)))return parts
  // If a displayed number has whitespace, require an exact registry pair to
  // verify that it belongs to 4PX. Never infer a carrier for an aggregate.
  return values.length===parts.length&&values.every((v,i)=>v===parts[i].number.trim()
   &&validTrackingFor(v,parts[i].carrier,rules))?parts:[]
 }
 const singleCarrier=values.length===1?carrier:undefined
 return values.every(number=>validTrackingFor(number,singleCarrier,rules))
  ?values.map(number=>({number,carrier:singleCarrier})):[]
}
export function trackingColumn(id:string,field?:string){
 return ['tracking','tracking_number','tracking_no','of__shipments__tracking_number'].includes(id)
  && (!field||['tracking','tracking_number','tracking_no','tracking_label'].includes(field))
}
