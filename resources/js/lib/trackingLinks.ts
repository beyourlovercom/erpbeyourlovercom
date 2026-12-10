// Only actual carrier identity chooses the destination. No number-prefix guessing.
export type TrackingRule={name:string; aliases:string[]; template:string|null}
const normal=(s:unknown)=>typeof s==='string'?s.trim().toLowerCase().replace(/[-_\s]+/g,' '):''
export const defaults:TrackingRule[]=[
 {name:'USPS',aliases:['United States Postal Service'],template:'https://tools.usps.com/go/TrackConfirmAction?tLabels={tracking_number}'},
 {name:'DHL',aliases:['DHL Express','DHL API','DHL Paket'],template:'https://www.dhl.de/en/privatkunden/dhl-sendungsverfolgung.html?piececode={tracking_number}'},
 {name:'4PX',aliases:['4PX Express','递四方'],template:'https://track.4px.com/#/result/0/{tracking_number}'},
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
export function trackingLink(carrier:unknown,number:string,rules:TrackingRule[]=[]){
 if(!validTracking(number))return null
 const master=select(carrier,rules)
 const rule=master?.template?master:select(master?.name??carrier,defaults)
 const url=rule?.template?safeTrackingUrl(rule.template,number):null
 return url?{url,fallback:false}:{url:'https://t.17track.net/en#nums='+encodeURIComponent(number),fallback:true}
}
type Row=Record<string,unknown>
const object=(v:unknown):Row=>v&&typeof v==='object'&&!Array.isArray(v)?v as Row:{}
export function trackingParts(value:unknown,row:Row,registry=false):{number:string;carrier:unknown}[]{
 if(typeof value!=='string'||value.trim()==='—'||!value.trim())return []
 const values=value.split(/\s+\/\s+/).map(v=>v.trim())
 if(!values.every(validTracking))return []
 const fields=object(row.__orderRegistryValues)
 const carrier=Object.prototype.hasOwnProperty.call(row,"tracking_carrier")?row.tracking_carrier:row.carrier??object(row.shipment).carrier??fields.of__shipments__carrier
 const raw=fields.of__shipments__tracking_number, carriers=fields.of__shipments__carrier
 if(registry&&Array.isArray(raw)){
  return raw.flatMap(r=>{const n=object(r);const matches=Array.isArray(carriers)?carriers.filter(c=>object(c).record_id===n.record_id):[]
   return validTracking(n.value)?[{number:n.value,carrier:matches.length===1?object(matches[0]).value:undefined}]:[]})
 }
 return values.map(number=>({number,carrier:values.length===1?carrier:undefined}))
}
export function trackingColumn(id:string,field?:string){
 return ['tracking','tracking_number','tracking_no','of__shipments__tracking_number'].includes(id)
  && (!field||['tracking','tracking_number','tracking_no','tracking_label'].includes(field))
}
