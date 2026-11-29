import type { ColDef } from 'ag-grid-community'
import type { FieldGroups } from './gridFieldCatalog'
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
// Preserve each existing renderer and column ID. Canonical extras are hidden by
// default only; the employee owns visibility. A later mapping pass removes
// duplicate semantic aliases without breaking saved preferences.
export function orderRegistryColumns(base:ColDef<Row>[],projection?:OrderFieldRegistryProjection|null):ColDef<Row>[] {
 if(!projection)return base
 const seen=new Set(base.map(c=>c.colId??c.field))
 return [
  ...base.map(c=>{const id=c.colId??c.field;return id==='actions'||id==='line'?c:{...c,initialHide:c.hide??c.initialHide,hide:undefined,lockVisible:false,lockPinned:false}}),
  ...projection.catalog.filter(f=>!seen.has(f.id)).map(f=>({
   colId:f.id,headerName:f.label,initialHide:true,width:180,sortable:false,filter:false,floatingFilter:false,
   valueGetter:p=>registryText((p.data?.__orderRegistryValues as OrderFieldRegistryProjection['values'][string]|undefined)?.[f.id]),
   tooltipValueGetter:p=>registryText((p.data?.__orderRegistryValues as OrderFieldRegistryProjection['values'][string]|undefined)?.[f.id]),
  } satisfies ColDef<Row>)),
 ]
}
export function orderRegistryGroups(base:FieldGroups|undefined,projection?:OrderFieldRegistryProjection|null):FieldGroups {
 if(!projection)return base??{}
 const result:Record<string,string[]>={}
 for(const [group,ids] of Object.entries(base??{}))result[group]=[...ids]
 for(const f of projection.catalog)(result[f.group]??=[]).push(f.id)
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
