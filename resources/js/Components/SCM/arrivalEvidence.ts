import type {Events,Milestone} from './restockWorkflow'
export type ItemEvidence={name:string;qty:number;received?:number;putaway?:number}
export type ArrivalBatch={id:string;qty:number;arrived:string;received:number;putaway:number;events:Events;sku:ItemEvidence[]}
export type QuantityRow={name:string;received:number;putaway:number}
export const localDay=()=>{const d=new Date();return [d.getFullYear(),String(d.getMonth()+1).padStart(2,'0'),String(d.getDate()).padStart(2,'0')].join('-')}
export function deadline(arrived:string,days:number){if(!arrived)return '';const d=new Date(arrived+'T00:00:00Z');d.setUTCDate(d.getUTCDate()+days);return d.toISOString().slice(0,10)}
export function reminder(b:ArrivalBatch,days:number,today=localDay()){if(!b.arrived)return '未确认到仓';if(b.events.closed)return '已结案';const diff=Math.round((Date.parse(deadline(b.arrived,days))-Date.parse(today))/86400000);return diff<0?'上架超期 '+(-diff)+' 天':diff===0?'今日应上架':'距离预计上架 '+diff+' 天'}
export function confirmArrival(b:ArrivalBatch,event:Milestone){
 if(!event.date||!event.note.trim()||event.date>localDay())return '请输入有效的实际到仓日期与签收凭证'
 if(b.events.closed)return '已结案批次不可直接改写'
 b.arrived=event.date;b.events.delivered=event;return ''
}
export function applyQuantities(b:ArrivalBatch,rows:QuantityRow[],event:Milestone){
 if(!b.arrived)return '请先确认送达海外仓'
 if(b.events.closed)return '已结案批次不可直接改写'
 if(!event.date||event.date<b.arrived||event.date>localDay()||!event.note.trim())return '请输入不早于到仓日期的有效日期与仓库凭证'
 if(rows.length!==b.sku.length||new Set(rows.map(r=>r.name)).size!==rows.length)return 'SKU 明细不完整'
 for(const s of b.sku){const r=rows.find(x=>x.name===s.name);if(!r||!Number.isInteger(r.received)||!Number.isInteger(r.putaway)||r.putaway<0||r.received<r.putaway||r.received>s.qty||r.received<(s.received??0)||r.putaway<(s.putaway??0))return '数量必须逐 SKU 核验，且不得超过发货数量或减少已确认数量'}
 for(const s of b.sku){const r=rows.find(x=>x.name===s.name)!;s.received=r.received;s.putaway=r.putaway}
 b.received=b.sku.reduce((n,s)=>n+(s.received??0),0);b.putaway=b.sku.reduce((n,s)=>n+(s.putaway??0),0)
 if(b.received===b.qty&&!b.events.received)b.events.received=event
 if(b.putaway===b.qty&&b.received===b.qty&&b.sku.every(s=>s.putaway===s.qty&&s.received===s.qty)){
  b.events.putaway=event;b.events.closed={...event,actor:'ERP（演示）',source:'模拟自动结案',note:'全部 SKU 收货及上架数量一致；'+event.note}
 }
 return ''
}
