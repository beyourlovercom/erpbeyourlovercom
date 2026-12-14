import type { ColDef } from 'ag-grid-community'
import type { FieldGroups } from './gridFieldCatalog'
import { registryDefaultVisibleBaseline } from './registryDefaultVisibleBaseline'
type Row=Record<string,unknown>
type Scalar=string|number|boolean|null
export type OrderFieldRegistryProjection={
 catalog:{id:string;label:string;group:string}[]
 catalogRevision?:string
 selected:string[]
 values:Record<string,Record<string,Scalar|{record_id:number|string;value:Scalar}[]>>
}
export function registryText(value:Scalar|{record_id:number|string;value:Scalar}[]|undefined):string {
 const display=(v:Scalar|undefined)=>v===null||v===undefined?'—':typeof v==='boolean'?(v?'是':'否'):String(v)
 return Array.isArray(value)?value.map(v=>display(v.value)).join(' / ')||'—':display(value)
}
// Match only explicitly audited semantics in each surface. Never deduplicate
// on translated header text: raw SKU, display SKU and stock name are distinct.
export function registryAliases(namespace:string,base:ColDef<Row>[],projection?:OrderFieldRegistryProjection|null):Record<string,string>{
 if(!projection)return {}
 const orderNamespaces=['grid.orders.master.v1','grid.orders.customer.global.v1','grid.orders.collaboration.global.v1','grid.orders.kol.global.v1','grid.orders.procurement.global.v1']
 const candidates:Record<string,string>=orderNamespaces.includes(namespace)?{
  of__orders__external_order_number:'external_number',
  of__order_addresses__recipient_name:'recipient',
  of__derived__effective_contact_name:'contact',
  of__derived__sku_display:'sku',
 }:['grid.sync.orders.global.v2','grid.sync.orders.global.mobile.v2'].includes(namespace)?{
  of__orders__erp_order_id:'order_number',
  of__orders__external_order_number:'original_number',
  of__orders__order_date:'date',
  of__orders__source_type:'source',
  of__order_addresses__recipient_name:'recipient',
  of__shipments__carrier:'carrier',
  of__shipments__tracking_number:'tracking',
  of__shipments__shipment_status:'shipment_status',
 }:namespace==='grid.logistics.allocation-cost-review.v1'?{
  of__orders__erp_order_id:'order_number',
  of__orders__external_order_number:'original_number',
  of__orders__order_date:'order_date',
  of__orders__order_kind:'order_kind',
  of__orders__source_type:'source_type',
  of__order_addresses__country:'country',
  of__order_addresses__recipient_name:'recipient',
  of__derived__effective_contact_name:'contact',
  of__derived__warehouse_sku:'sku',
  of__order_items__quantity:'quantity',
 }:namespace==='grid.logistics.carriers.ledger.v2'?{
  of__orders__erp_order_id:'order_number',
  of__derived__effective_contact_name:'contact',
  of__order_addresses__recipient_name:'recipient',
  of__shipments__tracking_number:'tracking',
 }:namespace.startsWith('grid.logistics.l2.')&&namespace.endsWith('.global.v1')?{
  of__derived__effective_contact_name:'contact',
  of__order_addresses__recipient_name:'recipient',
  of__shipments__tracking_number:'tracking_number',
 }:namespace==='grid.procurement.orders.global.v1'?{
  of__orders__erp_order_id:'order_number',
  of__procurement_orders__procurement_number:'procurement',
 }:namespace==='grid.logistics.domestic.outsource.global.v1'?{
  of__orders__erp_order_id:'erp_order_id',
 }:namespace.startsWith('grid.logistics.domestic.')&&namespace.endsWith('.global.v1')?{
  of__orders__erp_order_id:'order',
  of__derived__effective_contact_name:'contact',
  of__order_addresses__recipient_name:'recipient',
  of__order_addresses__phone:'phone',
  of__derived__sku_display:'sku',
 }:namespace==='grid.orders.archive.v2'?{
  of__derived__effective_contact_name:'contact',
 }:namespace==='grid.orders.trash.v2'?{
  of__derived__effective_contact_name:'contact_label',
 }:namespace==='grid.logistics.cancelled.v2'?{
  of__orders__erp_order_id:'number',
  of__derived__effective_contact_name:'contact',
  of__order_addresses__recipient_name:'recipient_name',
 }:namespace==='grid.orders.kol.logistics.v2'?{
  of__orders__erp_order_id:'erp_order_id',
  of__orders__external_order_number:'external_order_number',
  of__orders__order_date:'order_date',
  of__derived__effective_contact_name:'contact_user_name',
  of__shipments__carrier:'carrier',
  of__shipments__tracking_number:'tracking_number',
  of__shipments__shipped_at:'shipped_at',
 }:{}
 const existing=new Set(base.map(c=>c.colId??c.field))
 const allowed=new Set(projection.catalog.map(f=>f.id))
 return Object.fromEntries(Object.entries(candidates).filter(([id,alias])=>allowed.has(id)&&existing.has(alias)))
}
// Preserve each existing renderer and column ID. Canonical extras are hidden by
// default only; the employee owns visibility. A later mapping pass removes
// duplicate semantic aliases without breaking saved preferences.
export function orderRegistryColumns(base:ColDef<Row>[],projection?:OrderFieldRegistryProjection|null,aliases:Record<string,string>={},defaultVisible=false):ColDef<Row>[] {
 if(!projection)return base
 const seen=new Set(base.map(c=>c.colId??c.field))
 return [
  ...base.map(c=>{const id=c.colId??c.field;return id==='actions'||id==='line'?c:{...c,initialHide:c.hide??c.initialHide,hide:undefined,lockVisible:false,lockPinned:false}}),
  ...projection.catalog.filter(f=>!seen.has(f.id)&&!aliases[f.id]).map(f=>({
   colId:f.id,headerName:f.label,initialHide:!defaultVisible||!registryDefaultVisibleBaseline.has(f.id),width:180,sortable:false,filter:false,floatingFilter:false,
   valueGetter:p=>registryText((p.data?.__orderRegistryValues as OrderFieldRegistryProjection['values'][string]|undefined)?.[f.id]),
   tooltipValueGetter:p=>registryText((p.data?.__orderRegistryValues as OrderFieldRegistryProjection['values'][string]|undefined)?.[f.id]),
  } satisfies ColDef<Row>)),
 ]
}
export function orderRegistryGroups(base:FieldGroups|undefined,projection?:OrderFieldRegistryProjection|null,aliases:Record<string,string>={}):FieldGroups {
 if(!projection)return base??{}
 const result:Record<string,string[]>={}
 for(const [group,ids] of Object.entries(base??{}))result[group]=[...ids]
 for(const f of projection.catalog)if(!aliases[f.id])(result[f.group]??=[]).push(f.id)
 return result
}

// Only catalog IDs are encoded. Server validates the catalogue digest and
// intersects selected positions with the current permission-filtered catalog.
export function encodeRegistrySelection(projection:OrderFieldRegistryProjection,selected:string[]):string{
 if(!projection.catalogRevision)return selected.join(',')
 const chosen=new Set(selected)
 const digits=Array(Math.ceil(projection.catalog.length/4)).fill(0) as number[]
 projection.catalog.forEach((field,index)=>{if(chosen.has(field.id))digits[Math.floor(index/4)]|=1<<(index%4)})
 return 'b1.'+projection.catalogRevision+'.'+digits.map(n=>n.toString(16)).join('')
}
