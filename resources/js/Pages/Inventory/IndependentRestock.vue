<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue'
import type { ColDef } from 'ag-grid-community'
import GlobalGrid from '../../Components/DataGrid/GlobalGrid.vue'
import GlobalGridCell from '../../Components/DataGrid/GlobalGridCell.vue'
import { Head, Link, router } from '@inertiajs/vue3'
import axios from 'axios'
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue'
import RestockPackingGrid from './RestockPackingGrid.vue'
import CanadaRestockDocuments from './CanadaRestockDocuments.vue'
import MorePlusRestockDocuments from './MorePlusRestockDocuments.vue'
import DeRestockDocuments from './DeRestockDocuments.vue'
import { buildRestockAiPrompt } from './restockAiPrompt'

type Parameters=Record<string,number|null>
type Product = { id:number; sku:string|null; name:string; units_per_carton?:number|null; reference_parameters?:Parameters; description?:string; inventory_description?:string|null; warehouse_sku?:string; code?:string|null; restock_warning?:string|null }
type Line = { product_id:number; sku:string|null; requested_qty:number; units_per_carton:number|null; rounding:'up'|'down'|'exact'; actual_qty:number; code:string|null; name?:string; description?:string; warehouse_sku?:string; suggested_qty?:number; carryover_requested_qty?:number|null;carryover_warehouse_id?:number|null; reference_parameters?:Parameters; parameter_edits?:{units_per_carton?:number|null;code?:string|null} }
type Box = { carton_no:number; lines:{product_id:number; qty:number}[]; weight_kg:number|null; length_cm:number|null; width_cm:number|null; height_cm:number|null }
type DiffRow={product_id:number;sku:string;planned:number;actual:number;delta:number;shortfall:number;excess:number}
type Review={token:string;rows:DiffRow[];planned:number;actual:number;shortfall:number;excess:number;uncertain_fields:string[]}
type Shortfall={id:number;source_order_id:number;reference:string;product_id:number;sku:string;name:string;quantity:number;fulfilled:number;cancelled:number;remaining:number;reserved:number;available:number}
type Payload = {reference:string; warehouse_id:number|null; transport_mode:string|null; lines:Line[]; cartons:Box[];v1_revision?:number;v1_updated_at?:string;v2_carton_first?:boolean;uncertain_fields?:string[];reconciliation?:Omit<Review,'token'>&{confirmed_at:string;confirmed_by:number;carryover?:{new_shortfalls:Record<string,number>;fulfilled:Record<string,number>}}}
type Detail = {de_inbound_available?:boolean;moreplus_inbound_available?:boolean;ca_inbound_available?:boolean;ca_test_download_available?:boolean;inventory_names?:Record<number,string|null>;order:{id:number; status:string; current_revision:number; draft_payload:Payload}; versions:{version:number; payload:Payload; created_at:string; pl_rows:GridRow[]}[]}
type Row = {id:number;reference:string;status:string;current_revision:number;updated_at:string;warehouse_name:string}
type Page = {data:Row[]; links:{url:string|null;label:string;active:boolean}[]; current_page?:number; last_page?:number; per_page?:number; total?:number}
const props=defineProps<{orders:Page|null; detail:Detail|null; warehouses:{id:number;name:string}[]; canOperate:boolean}>()
const base='/logistics/independent-restock'
const editing=ref(!!props.detail), detail=ref(props.detail), busy=ref(false), error=ref(''), notice=ref('')
const review=ref<Review|null>(null),reviewAccepted=ref(false),reviewOnlyDiff=ref(false),reviewLoading=ref(false)
const confirmation=ref<{message:string;label:string}|null>(null)
const confirmCancel=ref<HTMLButtonElement|null>(null)
let resolveConfirmation:((value:boolean)=>void)|null=null
let previousFocus:HTMLElement|null=null
function confirmAction(message:string,label='确认继续'):Promise<boolean>{
 if(resolveConfirmation)return Promise.resolve(false)
 previousFocus=document.activeElement instanceof HTMLElement?document.activeElement:null
 return new Promise(resolve=>{resolveConfirmation=resolve;confirmation.value={message,label};void nextTick(()=>confirmCancel.value?.focus())})
}
function finishConfirmation(accepted:boolean){
 const resolve=resolveConfirmation;resolveConfirmation=null;confirmation.value=null
 if(resolve)resolve(accepted)
 const focus=previousFocus;previousFocus=null;if(!accepted)void nextTick(()=>focus?.focus())
}
onBeforeUnmount(()=>finishConfirmation(false))
function newReference():string {
 const parts=new Intl.DateTimeFormat('en-CA',{timeZone:'Asia/Shanghai',year:'numeric',month:'2-digit',day:'2-digit'}).formatToParts(new Date())
 const date=['year','month','day'].map(k=>parts.find(p=>p.type===k)?.value??'').join('')
 const suffix=Array.from(crypto.getRandomValues(new Uint8Array(5)),n=>n.toString(16).padStart(2,'0')).join('').toUpperCase()
 return '007-BH-'+date+'-'+suffix
}
const empty=():Payload=>({reference:newReference(),warehouse_id:null,transport_mode:null,lines:[],cartons:[]})
const clone=(p:Payload):Payload=>JSON.parse(JSON.stringify(p)) as Payload
const editMode=ref<'v1'|'v2'>('v1')
function displayedForm(d:Detail|null):Payload {
 if(!d)return empty()
 const v1=d.versions.find(v=>v.version===1)?.payload
 if(d.order.status!=='arranged'||!v1)return clone(d.order.draft_payload)
 if(editMode.value==='v1')return clone(v1)
 const draft=d.order.draft_payload
 const hasActual=draft.v2_carton_first||JSON.stringify(draft.cartons)!==JSON.stringify(v1.cartons)||JSON.stringify(draft.lines)!==JSON.stringify(v1.lines)
 const out=clone(hasActual?draft:v1)
 if(!hasActual)out.cartons=[]
 const saved=new Map(out.lines.map(l=>[l.product_id,l]))
 out.lines=[...clone(v1).lines,...out.lines.filter(l=>!v1.lines.some(x=>x.product_id===l.product_id))].map(l=>({...l,description:d.inventory_names?.[l.product_id]??saved.get(l.product_id)?.description??l.description}))
 out.v2_carton_first=true
 out.uncertain_fields=draft.uncertain_fields??[]
 return out
}
const form=ref<Payload>(displayedForm(props.detail))
async function changeMode(mode:'v1'|'v2'){if(!detail.value||mode===editMode.value||busy.value)return;if(!await confirmAction('切换编辑阶段？本页未保存的修改将丢失。',mode==='v2'?'进入 V2':'返回 V1'))return;editMode.value=mode;form.value=displayedForm(detail.value);results.value=[];query.value='';error.value='';notice.value=mode==='v2'?'已进入 V2 工厂校对，请根据工厂返图录入实际箱明细。':'已返回 V1 需求编辑。'}
const statusLabel:Record<string,string>={draft:'草稿',arranged:'已安排',final:'最终出货版已确认',cancelled:'已取消'}
type GridRow=Record<string,unknown>
const gridRows=computed<GridRow[]>(()=> (props.orders?.data??[]).map(r=>({...r,status_label:statusLabel[r.status]??r.status})))
const gridPager=computed(()=>props.orders?{current_page:props.orders.current_page??1,last_page:props.orders.last_page??1,per_page:props.orders.per_page??50,total:props.orders.total??props.orders.data.length}:null)
const gridCols:ColDef<GridRow>[]=[
 {colId:'reference',field:'reference',headerName:'备货单号',width:250,cellRenderer:GlobalGridCell,cellRendererParams:{mode:'link',hrefFor:(r:GridRow)=>base+'/'+r.id}},
 {colId:'warehouse',field:'warehouse_name',headerName:'仓库',width:180},
 {colId:'status',field:'status_label',headerName:'状态',width:120,cellRenderer:GlobalGridCell,cellRendererParams:{mode:'badge'}},
 {colId:'revision',field:'current_revision',headerName:'修订',width:90},
 {colId:'updated_at',field:'updated_at',headerName:'更新时间',width:190},
]
const gridPage=(page:number)=>router.get(base,{page},{preserveState:false})
watch(()=>props.detail,(value)=>{if(value?.order.id!==detail.value?.order.id||value?.order.status!=='arranged')editMode.value='v1';detail.value=value;editing.value=!!value;form.value=displayedForm(value);error.value='';notice.value='';results.value=[];query.value=''})
const status=computed(()=>detail.value?.order.status??'draft')
const editingV1=computed(()=>status.value==='draft'||(status.value==='arranged'&&editMode.value==='v1'))
const editingV2=computed(()=>status.value==='arranged'&&editMode.value==='v2')
const showV2=computed(()=>editingV2.value||status.value==='final')
const editable=computed(()=>props.canOperate&&['draft','arranged'].includes(status.value))
const query=ref(''), results=ref<Product[]>([]), searching=ref(false)
let searchSeq=0
async function search(){const seq=++searchSeq; if(!query.value.trim()){results.value=[];return} searching.value=true;try{const {data}=await axios.get<Product[]>(base+'/products',{params:{q:query.value.trim(),warehouse_id:form.value.warehouse_id},headers:{Accept:'application/json'}});if(seq===searchSeq)results.value=data}catch{if(seq===searchSeq)error.value='商品搜索失败，请重试。'}finally{if(seq===searchSeq)searching.value=false}}
function addProduct(p:Product){if(p.sku?.includes('&')){error.value='组合 SKU 不参与备货，请选择独立 SKU。';return;}if(form.value.lines.some(l=>l.product_id===p.id)){results.value=[];query.value='';return;}if(p.restock_warning)notice.value=p.restock_warning;form.value.lines.push({product_id:p.id,sku:p.sku,requested_qty:0,units_per_carton:p.units_per_carton??null,rounding:'exact',actual_qty:0,code:p.code??null,name:p.name,description:(editingV2.value?p.inventory_description:p.description)??p.name,warehouse_sku:p.warehouse_sku??p.sku??undefined,reference_parameters:p.reference_parameters??{}});results.value=[];query.value=''}
const importing=ref(false)
async function importSuggestions(){
 if(!form.value.warehouse_id||importing.value||status.value!=='draft')return
 const warehouse=form.value.warehouse_id;importing.value=true;error.value=''
 try{const {data}=await axios.get(base+'/suggestions',{params:{warehouse_id:warehouse},headers:{Accept:'application/json'}})
 if(form.value.warehouse_id!==warehouse||status.value!=='draft')return
 let added=0,updated=0
 const latest=new Map<number,any>(data.map((r:any)=>[r.product_id,r]))
 for(const l of form.value.lines){
  if(!(Number(l.carryover_requested_qty)>0))continue
  const r=latest.get(l.product_id)
  if(Number(l.requested_qty)===Number(l.suggested_qty)){
   const qty=Number(r?.final_restock_qty??0)
   if(l.requested_qty!==qty){l.requested_qty=qty;updated++}
  }
  l.carryover_requested_qty=Number(r?.carryover_available_qty??0);l.carryover_warehouse_id=warehouse
  l.suggested_qty=Number(r?.final_restock_qty??0)
 }
 for(const r of data){const existing=form.value.lines.find(l=>l.product_id===r.product_id);if(existing){existing.suggested_qty=r.final_restock_qty;existing.carryover_requested_qty=r.carryover_available_qty??0;existing.carryover_warehouse_id=warehouse;continue}
 form.value.lines.push({product_id:r.product_id,sku:r.sku,name:r.name,description:r.description??r.name,warehouse_sku:r.warehouse_sku??r.sku,requested_qty:r.final_restock_qty,suggested_qty:r.final_restock_qty,carryover_requested_qty:r.carryover_available_qty??0,carryover_warehouse_id:warehouse,units_per_carton:r.units_per_carton??null,rounding:'exact',actual_qty:r.final_restock_qty,code:r.code??null,reference_parameters:r.reference_parameters??{}});added++}
 notice.value='已导入 '+added+' 个新 SKU；更新 '+updated+' 个未人工修改的结转建议，其余人工需求保持不变。'
 }catch{error.value='读取备货建议失败，请重试。'}finally{importing.value=false}
}
watch(()=>form.value.warehouse_id,async(warehouse,previous)=>{if(!warehouse||warehouse===previous||status.value!=='draft'||!form.value.lines.length)return;for(const l of form.value.lines){if(l.carryover_warehouse_id&&l.carryover_warehouse_id!==warehouse){if(Number(l.carryover_requested_qty)>0&&Number(l.requested_qty)===Number(l.suggested_qty))l.requested_qty=0;l.carryover_requested_qty=null;l.carryover_warehouse_id=null}}const ids=form.value.lines.map(l=>l.product_id);try{const {data}=await axios.get<Product[]>(base+'/products',{params:{warehouse_id:warehouse,ids},headers:{Accept:'application/json'}});if(form.value.warehouse_id!==warehouse||status.value!=='draft')return;for(const l of form.value.lines){const p=data.find(p=>p.id===l.product_id);if(p){l.warehouse_sku=p.warehouse_sku??p.sku??undefined;l.description=p.description??p.name}}}catch{error.value='读取新仓库 SKU 映射失败，保存时将重新读取。'}})
const backlogWarehouse=ref<number|null>(null),backlogRows=ref<Shortfall[]>([]),backlogBusy=ref(false),backlogError=ref(''),backlogPendingOnly=ref(true)
let backlogSeq=0
async function loadBacklog(){
 const warehouse=editing.value?form.value.warehouse_id:backlogWarehouse.value
 const seq=++backlogSeq;backlogRows.value=[];backlogError.value=''
 if(!warehouse){backlogBusy.value=false;return}
 backlogBusy.value=true
 try{const {data}=await axios.get<Shortfall[]>(base+'/shortfalls',{params:{warehouse_id:warehouse},headers:{Accept:'application/json'}});if(seq===backlogSeq)backlogRows.value=Array.isArray(data)?data:[]}
 catch{if(seq===backlogSeq)backlogError.value='待补备货读取失败，请重试。'}
 finally{if(seq===backlogSeq)backlogBusy.value=false}
}
watch(()=>[editing.value,form.value.warehouse_id,backlogWarehouse.value,detail.value?.order.current_revision],loadBacklog,{immediate:true})
async function cancelShortfall(r:Shortfall){
 const warehouse=editing.value?form.value.warehouse_id:backlogWarehouse.value
 if(!warehouse||!props.canOperate||!r.available||backlogBusy.value||!await confirmAction('确认取消 '+r.sku+' 未占用待补 '+r.available+' 件？保留历史。'))return
 backlogBusy.value=true
 try{await axios.post(base+'/shortfalls/'+r.id+'/cancel',{warehouse_id:warehouse,available:r.available,acknowledged:true});await loadBacklog()}
 catch(e){backlogError.value=axios.isAxiosError(e)?e.response?.data?.message||'取消失败，请刷新':'取消失败'}finally{backlogBusy.value=false}
}
async function autoCarryover(warehouse:number|null,previous:number|null){
 if(!warehouse||previous||detail.value||!editing.value||status.value!=='draft'||form.value.lines.length)return
 try{
  const {data}=await axios.get(base+'/suggestions',{params:{warehouse_id:warehouse},headers:{Accept:'application/json'}})
  if(form.value.warehouse_id!==warehouse||detail.value||status.value!=='draft')return
  for(const r of Array.isArray(data)?data:[]){
   if(!(r.carryover_available_qty>0)||form.value.lines.some(l=>l.product_id===r.product_id))continue
   form.value.lines.push({product_id:r.product_id,sku:r.sku,name:r.name,description:r.description??r.name,warehouse_sku:r.warehouse_sku??r.sku,requested_qty:r.final_restock_qty,suggested_qty:r.final_restock_qty,carryover_requested_qty:r.carryover_available_qty??0,carryover_warehouse_id:warehouse,units_per_carton:r.units_per_carton??null,rounding:'exact',actual_qty:r.final_restock_qty,code:r.code??null,reference_parameters:r.reference_parameters??{}})
  }
 }catch{backlogError.value='自动读取待补建议失败，可点击读取仓库备货建议重试。'}
}
watch(()=>form.value.warehouse_id,autoCarryover)
const cartonQuantities=computed(()=>{const totals=new Map<number,number>();for(const b of form.value.cartons)for(const x of b.lines)totals.set(x.product_id,(totals.get(x.product_id)??0)+(Number(x.qty)||0));return totals})
function actual(l:Line){if(editingV2.value)return cartonQuantities.value.get(l.product_id)??0;if(!editingV1.value)return Number(l.actual_qty);const n=Number(l.requested_qty),p=Number(l.units_per_carton);if(!p||l.rounding==='exact')return n;return (l.rounding==='up'?Math.ceil(n/p):Math.floor(n/p))*p}
function removeLine(id:number){form.value.lines=form.value.lines.filter(l=>l.product_id!==id);form.value.cartons.forEach(b=>b.lines=b.lines.filter(l=>l.product_id!==id));form.value.cartons=form.value.cartons.filter(b=>b.lines.length);form.value.cartons.forEach((b,i)=>b.carton_no=i+1)}
const emptyBoxFields=()=>({weight_kg:null,length_cm:null,width_cm:null,height_cm:null})
function boxDefaults(l:Line,qty:number){const p=l.reference_parameters??{};if(!p.units_per_carton||Number(p.units_per_carton)!==Number(l.units_per_carton)||qty!==Number(l.units_per_carton))return emptyBoxFields();return {weight_kg:p.carton_gross_weight_kg??null,length_cm:p.carton_length_cm??null,width_cm:p.carton_width_cm??null,height_cm:p.carton_height_cm??null}}
function plRows(payload:Payload,current=false):GridRow[]{const rows:GridRow[]=[];const allocated=new Map<number,number>();const lines=new Map(payload.lines.map(l=>[l.product_id,l]));for(const b of payload.cartons){const entries=b.lines;const mixed=entries.length>1;let qty=0;const skus:string[]=[],names:string[]=[];for(const e of entries){const l=lines.get(e.product_id);const n=Number(e.qty)||0;qty+=n;allocated.set(e.product_id,(allocated.get(e.product_id)??0)+n);const suffix=mixed?' × '+n:'';skus.push((l?.warehouse_sku??l?.sku??'')+suffix);names.push((l?.description??l?.name??'')+suffix)}const d=[b.length_cm,b.width_cm,b.height_cm];rows.push({id:'box-'+b.carton_no,carton_no:b.carton_no,sku:skus.join('；'),description:names.join('；'),boxes:1,per_carton:qty,qty,weight_kg:b.weight_kg||null,length_cm:b.length_cm||null,width_cm:b.width_cm||null,height_cm:b.height_cm||null,cbm:d.every(v=>Number(v)>0)?d.reduce<number>((a,v)=>a*Number(v),1)/1000000:null})}for(const l of payload.lines){const n=(current?actual(l):l.actual_qty)-(allocated.get(l.product_id)??0);if(n>0)rows.push({id:'unassigned-'+l.product_id,carton_no:null,sku:l.warehouse_sku??l.sku,description:l.description??l.name,boxes:null,per_carton:null,qty:n,weight_kg:null,length_cm:null,width_cm:null,height_cm:null,cbm:null})}return rows}
const packingRows=computed(()=>plRows(form.value,true))
const boxEdit=ref<Box|null>(null),boxIndex=ref<number|null>(null)
const boxError=ref('')
function editBox(no:number){if(!editable.value)return;boxError.value='';const i=form.value.cartons.findIndex(b=>b.carton_no===no);if(i<0)return;boxIndex.value=i;boxEdit.value=JSON.parse(JSON.stringify(form.value.cartons[i])) as Box}
function startBox(){if(!editable.value)return;boxError.value='';boxIndex.value=null;boxEdit.value=newBox();addBoxLine(boxEdit.value)}
function commitBox(){if(!boxEdit.value||!editable.value||!boxEdit.value.lines.length)return;
 if(!Number.isSafeInteger(Number(boxEdit.value.carton_no))||Number(boxEdit.value.carton_no)<1||form.value.cartons.some((b,i)=>i!==boxIndex.value&&b.carton_no===Number(boxEdit.value?.carton_no))||boxEdit.value.lines.some(x=>!Number.isSafeInteger(Number(x.qty))||Number(x.qty)<1)||new Set(boxEdit.value.lines.map(x=>x.product_id)).size!==boxEdit.value.lines.length){boxError.value='请核对箱号、重复 SKU 及正整数数量。';return}
 boxEdit.value.carton_no=Number(boxEdit.value.carton_no);for(const field of ['weight_kg','length_cm','width_cm','height_cm'] as const){const v=boxEdit.value[field];if(v==null||String(v)==='')boxEdit.value[field]=null;else if(!Number.isFinite(Number(v))||Number(v)<=0){boxError.value='重量和尺寸须为正数或留空。';return}}
const old=boxIndex.value===null?null:form.value.cartons[boxIndex.value];if(!editingV2.value&&old&&JSON.stringify(old.lines)!==JSON.stringify(boxEdit.value.lines)){for(const k of ['weight_kg','length_cm','width_cm','height_cm'] as const)if(boxEdit.value[k]===old[k])boxEdit.value[k]=null}if(!editingV2.value&&boxEdit.value.lines.length===1){const item=boxEdit.value.lines[0];const line=form.value.lines.find(l=>l.product_id===item?.product_id);if(line&&item){const d=boxDefaults(line,item.qty);for(const k of ['weight_kg','length_cm','width_cm','height_cm'] as const)if(boxEdit.value[k]==null||Number(boxEdit.value[k])<=0)boxEdit.value[k]=d[k]}}if(boxIndex.value===null)form.value.cartons.push(boxEdit.value);else form.value.cartons[boxIndex.value]=boxEdit.value;form.value.cartons.sort((a,b)=>a.carton_no-b.carton_no);boxEdit.value=null;boxError.value=''}
async function deleteBox(no:number){const i=form.value.cartons.findIndex(b=>b.carton_no===no);if(editable.value&&i>=0&&await confirmAction('删除该箱？'))removeBox(i)}
const paramLine=ref<Line|null>(null),paramDraft=ref<Parameters>({})
const paramFields=[['unit_length_cm','单件长 cm'],['unit_width_cm','单件宽 cm'],['unit_height_cm','单件高 cm'],['unit_weight_kg','单件毛重 kg'],['carton_length_cm','整箱长 cm'],['carton_width_cm','整箱宽 cm'],['carton_height_cm','整箱高 cm'],['carton_gross_weight_kg','整箱毛重 kg']] as const
type DesignReference={revision:number;input:Record<string,string|number|null>;derived:Record<string,number|boolean|null>}
type Shared={parameters:Parameters & {sources:Record<string,string>};master:Record<string,string|number|null>;design_reference?:DesignReference|null}
const designReference=ref<DesignReference|null>(null)
function useDesignPlanCount(){const l=paramLine.value;const count=Number(designReference.value?.derived.units_per_carton);if(!l||editingV2.value||!editable.value||l.units_per_carton||!Number.isSafeInteger(count)||count<=0)return;l.units_per_carton=count;notice.value='已将设计每箱数量作为本次计划参考，未保存为产品实际参数。';closeParams()}
const paramLoading=ref(false),paramSaving=ref(false),paramError=ref(''),paramSources=ref<Record<string,string>>({}),masterFacts=ref<Record<string,string|number|null>>({})
let paramSeq=0
const paramOriginal=ref<Parameters>({})
function convertCartonMm(){for(const k of ['carton_length_cm','carton_width_cm','carton_height_cm'] as const){const v=paramDraft.value[k];if(v!=null&&Number(v)>0)paramDraft.value[k]=Math.round(Number(v)*100)/1000}}
function resetModalCarton(){if(Number(paramDraft.value.units_per_carton)!==Number(paramOriginal.value.units_per_carton))for(const k of ['carton_length_cm','carton_width_cm','carton_height_cm','carton_gross_weight_kg'] as const)paramDraft.value[k]=null}

function markParam(l:Line,key:'units_per_carton'|'code'){
 if(key==='units_per_carton'){
   l.parameter_edits={...l.parameter_edits,units_per_carton:l.units_per_carton}
   if(Number(l.reference_parameters?.units_per_carton)!==Number(l.units_per_carton)) l.reference_parameters={...l.reference_parameters,units_per_carton:l.units_per_carton,carton_length_cm:null,carton_width_cm:null,carton_height_cm:null,carton_gross_weight_kg:null}
 }else l.parameter_edits={...l.parameter_edits,code:l.code}
}
function setShared(data:Shared){const {sources,...raw}=data.parameters;const values=Object.fromEntries(Object.entries(raw).filter(([k])=>k!=='code')) as Parameters;paramDraft.value=values;paramOriginal.value={...values};paramSources.value=sources??{};masterFacts.value=data.master;designReference.value=data.design_reference??null}
async function openParams(l:Line){const seq=++paramSeq;paramLine.value=l;paramDraft.value={};paramSources.value={};masterFacts.value={};designReference.value=null;paramError.value='';paramLoading.value=true;try{const {data}=await axios.get<Shared>(base+'/products/'+l.product_id+'/parameters',{headers:{Accept:'application/json'}});if(seq===paramSeq){setShared(data);if(l.parameter_edits?.units_per_carton!=null){paramDraft.value.units_per_carton=l.parameter_edits.units_per_carton;resetModalCarton()}else if(paramDraft.value.units_per_carton==null&&l.units_per_carton) paramDraft.value.units_per_carton=l.units_per_carton}}catch{if(seq===paramSeq)paramError.value='读取产品参数失败，请关闭后重试。'}finally{if(seq===paramSeq)paramLoading.value=false}}
function closeParams(){if(paramSaving.value)return;++paramSeq;paramLine.value=null;paramLoading.value=false}
async function applyParams(){const l=paramLine.value;if(!l||!editable.value||paramLoading.value||paramSaving.value)return;paramError.value='';paramSaving.value=true;try{
 const values=Object.fromEntries(Object.entries(paramDraft.value).filter(([k,v])=>v!=null&&String(v)!==''&&Number(v)!==Number(paramOriginal.value[k as keyof Parameters]??0)));
 const previous=l.reference_parameters??{};
 const {data}=await axios.put<Shared>(base+'/products/'+l.product_id+'/parameters',{parameters:values,expected_units_per_carton:paramOriginal.value.units_per_carton??null},{headers:{Accept:'application/json'}});
 setShared(data);if(l.parameter_edits)delete l.parameter_edits.units_per_carton;l.reference_parameters={...paramDraft.value};if(paramDraft.value.units_per_carton!=null)l.units_per_carton=Number(paramDraft.value.units_per_carton);
 for(const b of form.value.cartons){if(b.lines.length!==1||b.lines[0]?.product_id!==l.product_id)continue;const defaults=boxDefaults(l,b.lines[0].qty);const map={weight_kg:'carton_gross_weight_kg',length_cm:'carton_length_cm',width_cm:'carton_width_cm',height_cm:'carton_height_cm'} as const;for(const field of ['weight_kg','length_cm','width_cm','height_cm'] as const)if(b[field]==null||Number(b[field])<=0||Number(b[field])===Number(previous[map[field]]))b[field]=defaults[field]}
 notice.value='产品参数已保存，产品详情页同步读取。';paramLine.value=null
 }catch(e){paramError.value=axios.isAxiosError(e)?Object.values(e.response?.data?.errors??{}).flat().join('；')||e.response?.data?.message||'保存失败':'保存失败'}finally{paramSaving.value=false}}

function newBox():Box{return {carton_no:Math.max(0,...form.value.cartons.map(b=>b.carton_no))+1,lines:[],weight_kg:null,length_cm:null,width_cm:null,height_cm:null}}
function addBox(){form.value.cartons.push(newBox())}
function copyBox(no:number){
 if(!editingV2.value||!editable.value||busy.value)return
 const cartons=form.value.cartons;const source=cartons.find(b=>b.carton_no===no)
 if(!source)return
 if(cartons.length>=10000||cartons.some(b=>b.carton_no>=1000000&&b.carton_no>=no)){error.value='复制后将超过箱数或箱号上限。';return}
 const duplicate={...JSON.parse(JSON.stringify(source)) as Box,carton_no:no+1}
 form.value.cartons=[...cartons.map(b=>b.carton_no>no?{...b,carton_no:b.carton_no+1}:b),duplicate].sort((a,b)=>a.carton_no-b.carton_no)
}
function removeBox(i:number){form.value.cartons.splice(i,1);if(!editingV2.value)form.value.cartons.forEach((b,n)=>b.carton_no=n+1)}
function addBoxLine(b:Box){const line=form.value.lines.find(l=>!b.lines.some(x=>x.product_id===l.product_id));if(line)b.lines.push({product_id:line.product_id,qty:1})}
async function generate(){if(form.value.cartons.length&&!await confirmAction('自动生成会替换当前箱明细，确认继续？'))return;const boxes:Box[]=[];for(const l of form.value.lines){const p=Number(l.units_per_carton);let remaining=actual(l);if(!Number.isSafeInteger(p)||p<1||!Number.isSafeInteger(remaining)||remaining<0)continue;if(boxes.length+Math.ceil(remaining/p)>10000){error.value='自动生成超过 10000 箱，请调整数量。';return}while(remaining>0){const qty=Math.min(p,remaining);boxes.push({carton_no:boxes.length+1,lines:[{product_id:l.product_id,qty}],...boxDefaults(l,qty)});remaining-=qty}}form.value.cartons=boxes}
const totalQty=computed(()=>form.value.lines.reduce((n,l)=>n+actual(l),0))
const mismatch=computed(()=>form.value.lines.flatMap(l=>{const entries=form.value.cartons.flatMap(b=>b.lines).filter(x=>Number(x.product_id)===l.product_id);const sum=entries.reduce((n,x)=>n+Number(x.qty||0),0);return entries.length&&sum!==actual(l)?[`${l.sku||l.product_id}: 箱内 ${sum} / 实际 ${actual(l)}`]:[]}))
function actualInput(){return {...form.value,revision:detail.value?.order.current_revision,v2_carton_first:true,allow_empty_actual:form.value.cartons.length===0}}
const reviewSignature=ref('')
function currentReviewSignature(){return JSON.stringify(actualInput())}
async function requestReview(){
 if(!detail.value||busy.value||reviewLoading.value||!editingV2.value)return
 reviewLoading.value=true;error.value='';reviewAccepted.value=false;reviewOnlyDiff.value=false;review.value=null
 const signature=currentReviewSignature()
 try{
  const {data}=await axios.post<Review>(base+'/'+detail.value.order.id+'/reconciliation',actualInput(),{headers:{Accept:'application/json'}})
  if(signature!==currentReviewSignature()){error.value='装箱内容已改变，请重新校对。';return}
  reviewSignature.value=signature;review.value=data
 }catch(e){error.value=axios.isAxiosError(e)?Object.values(e.response?.data?.errors??{}).flat().join('；')||e.response?.data?.message||'自动校对失败':'自动校对失败'}finally{reviewLoading.value=false}
}
watch(()=>currentReviewSignature(),()=>{if(review.value&&reviewSignature.value!==currentReviewSignature()){review.value=null;reviewAccepted.value=false}})
async function submit(action:'save'|'arrange'|'revise_v1'|'finalize'){
 if(busy.value||!editable.value)return false
 if(action==='finalize'&&(!review.value||!reviewAccepted.value||reviewSignature.value!==currentReviewSignature())){await requestReview();return false}
 if(action!=='save'&&action!=='finalize'&&!await confirmAction(action==='arrange'?'确认安排备货并生成 V1？':'确认更新 V1？最新需求将替换旧 V1，并以此重新计算预计供货；未确认的 V2 草稿也会重置。',action==='revise_v1'?'确认更新 V1':'确认生成 V1'))return false
 busy.value=true;error.value='';notice.value=''
 try{
  const payload={...form.value,action,revision:detail.value?.order.current_revision,...(editingV2.value?{v2_carton_first:true,uncertainties_reviewed:action==='finalize',allow_empty_actual:form.value.cartons.length===0}:{}),...(action==='finalize'?{differences_confirmed:true,reconciliation_token:review.value?.token}:{})}
  const response=detail.value?await axios.put(base+'/'+detail.value.order.id,payload,{headers:{Accept:'application/json'}}):await axios.post(base,payload,{headers:{Accept:'application/json'}})
  review.value=null;reviewAccepted.value=false
  await new Promise<void>(resolve=>router.visit(base+'/'+response.data.id,{preserveState:true,onSuccess:async()=>{await nextTick();notice.value=action==='revise_v1'?'V1 已更新，可以下载最新 PI / PL。':action==='arrange'?'V1 已生成，可以继续修改或下载。':action==='finalize'?'差异已确认，正式 PI 已按 PL 更新，未完成需求已结转。':'草稿已保存。'},onFinish:()=>resolve()}))
  return true
 }catch(e){if(axios.isAxiosError(e)){const data=e.response?.data;error.value=Object.values(data?.errors??{}).flat().join('；')||data?.message||'保存失败，请重试。'}else error.value='保存失败，请重试。';review.value=null;reviewAccepted.value=false;return false}finally{busy.value=false}
}
const v1Lines=computed(()=>detail.value?.versions.find(v=>v.version===1)?.payload.lines??[])
const differences=computed(()=>{const ids=new Set([...v1Lines.value.map(l=>l.product_id),...form.value.cartons.flatMap(b=>b.lines.map(x=>x.product_id))]);return [...ids].map(id=>{const before=v1Lines.value.find(l=>l.product_id===id),line=form.value.lines.find(l=>l.product_id===id);const qty=cartonQuantities.value.get(id)??0;return {id,sku:line?.sku??before?.sku??id,before:before?.actual_qty??0,qty,delta:qty-(before?.actual_qty??0)}})})
const aiOpen=ref(false),aiText=ref(''),aiError=ref(''),aiBusy=ref(false)
type ReviewItem={sku:string;raw_text:string;qty:number|null;issue:string;product_id?:number|null}
type ReviewBox=Omit<Box,'lines'>&{items:ReviewItem[]}
const aiReview=ref<ReviewBox[]|null>(null),aiWarnings=ref<string[]>([])
function reviewAdd(b:ReviewBox){b.items.push({sku:'',raw_text:'人工补录',qty:null,issue:'待补录'})}
function reviewNewBox(){if(!aiReview.value)return;const b:ReviewBox={carton_no:Math.max(0,...aiReview.value.map(x=>x.carton_no))+1,...emptyBoxFields(),items:[]};reviewAdd(b);aiReview.value.push(b)}
function openWarningBox(w:string){const match=w.match(/第\s*(\d+)\s*箱/);if(!match)return;const no=Number(match[1]);if(form.value.cartons.some(b=>b.carton_no===no))editBox(no);else{startBox();if(boxEdit.value)boxEdit.value.carton_no=no}}
function warningBoxNo(w:string){return w.match(/第\s*(\d+)\s*箱/)?.[1]??null}

const aiPrompt=computed(()=>buildRestockAiPrompt(form.value.reference,v1Lines.value))
async function copyPrompt(){try{await navigator.clipboard.writeText(aiPrompt.value);notice.value='AI 指令 V2.1 已复制。请粘贴到 GPT / Gemini，同时上传 V1 PI Excel 和工厂手写装箱返图。'}catch{aiOpen.value=true;aiError.value='浏览器未授权剪贴板，请手动复制下方指令。'}}
function openAi(){aiOpen.value=true;aiError.value='';aiText.value='';aiReview.value=null;aiWarnings.value=[]}
async function importAi(){if(!detail.value||aiBusy.value)return;aiBusy.value=true;aiError.value='';try{
 const result=aiReview.value?JSON.stringify({schema_version:'1.0',reference:form.value.reference,cartons:aiReview.value.map(b=>({...b,items:b.items.map(i=>({sku:i.sku.trim()||null,qty:i.qty==null||String(i.qty)===''?null:Number(i.qty),raw_text:i.raw_text}))})),uncertain_fields:aiWarnings.value}):aiText.value
 const {data}=await axios.post(base+'/'+detail.value.order.id+'/actual-preview',{revision:detail.value.order.current_revision,result},{headers:{Accept:'application/json'}});if(data.needs_review){aiReview.value=data.review_cartons;aiWarnings.value=data.uncertain_fields??[];aiError.value='请在下面补齐未匹配 SKU 或数量，再点击确认导入。已识别数据已保留。';return}if(form.value.cartons.length){aiOpen.value=false;if(!await confirmAction('用解析后的实际箱明细替换当前 V2 草稿？')){aiOpen.value=true;return}}const actualLines=new Map<number,Line>((data.lines as Line[]).map(l=>[l.product_id,l]));form.value.lines=[...v1Lines.value.map(l=>({...l,description:actualLines.get(l.product_id)?.description??detail.value?.inventory_names?.[l.product_id]??l.description})),...data.lines.filter((l:Line)=>!v1Lines.value.some(x=>x.product_id===l.product_id))];form.value.cartons=data.cartons;form.value.uncertain_fields=data.uncertain_fields??[];aiReview.value=null;aiOpen.value=false;notice.value='已导入 '+data.cartons.length+' 个实际箱，请人工校对并保存草稿。'}catch(e){aiError.value=axios.isAxiosError(e)?Object.values(e.response?.data?.errors??{}).flat().join('；')||e.response?.data?.message||'导入失败':'导入失败'}finally{aiBusy.value=false}}
const batchOpen=ref(false),batchFrom=ref<number|null>(null),batchCount=ref(1)
function batchAdd(){const source=form.value.cartons.find(b=>b.carton_no===batchFrom.value);const count=Number(batchCount.value);if(!source||!Number.isSafeInteger(count)||count<1||form.value.cartons.length+count>10000){error.value='请选择原箱及有效复制数量。';return}const start=Math.max(0,...form.value.cartons.map(b=>b.carton_no));for(let i=1;i<=count;i++)form.value.cartons.push({...JSON.parse(JSON.stringify(source)),carton_no:start+i});batchOpen.value=false}
async function downloadDraft(){if(!detail.value||busy.value||!form.value.cartons.length)return;if(await submit('save')){const a=document.createElement('a');a.href=base+'/'+detail.value.order.id+'/actual-draft/download';a.download=form.value.reference+'-V2-DRAFT-PI-PL.xlsx';a.click()}}
type ScmBatch={id:string;tracking:string;warehouse:string;ship:string;qty:number;arrived:string|null;closed:boolean}
const scm=ref<{bound:ScmBatch[];candidates:ScmBatch[]}|null>(null),batchId=ref(''),scmBusy=ref(false),scmError=ref('')
let scmSeq=0
async function loadScm(){const seq=++scmSeq;scm.value=null;batchId.value='';scmError.value='';const id=detail.value?.order.id;if(!id){scmBusy.value=false;return}scmBusy.value=true;try{const {data}=await axios.get(base+'/'+id+'/scm',{headers:{Accept:'application/json'}});if(seq===scmSeq)scm.value=data}catch{if(seq===scmSeq)scmError.value='无法读取 SCM 批次，请刷新重试。'}finally{if(seq===scmSeq)scmBusy.value=false}}
watch(()=>[detail.value?.order.id,detail.value?.order.status],loadScm,{immediate:true})
async function bindScm(){if(!detail.value||!batchId.value||scmBusy.value||!await confirmAction('确认关联此真实 SCM 运输批次？同一批次只计一次。'))return;scmBusy.value=true;scmError.value='';try{const {data}=await axios.post(base+'/'+detail.value.order.id+'/scm',{batch_id:batchId.value},{headers:{Accept:'application/json'}});scm.value=data;batchId.value=''}catch(e){scmError.value=axios.isAxiosError(e)?Object.values(e.response?.data?.errors??{}).flat().join('；')||e.response?.data?.message||'关联失败':'关联失败'}finally{scmBusy.value=false}}
async function cancelOrder(){if(!detail.value||scmBusy.value||!await confirmAction('仅确认未发出、无需继续备货时取消。取消后不再计入预计供货，历史文件保留。'))return;scmBusy.value=true;scmError.value='';try{const id=detail.value.order.id;await axios.post(base+'/'+id+'/cancel',{revision:detail.value.order.current_revision,acknowledged:true},{headers:{Accept:'application/json'}});router.visit(base+'/'+id)}catch(e){scmError.value=axios.isAxiosError(e)?e.response?.data?.message||'取消失败':'取消失败'}finally{scmBusy.value=false}}
function create(){editMode.value='v1';detail.value=null;form.value=empty();editing.value=true;error.value=''}
</script>
<template>
<Head title="独立备货单"/><AuthenticatedLayout title="独立备货单" :breadcrumbs="['物流','备货','独立备货单']">
<div class="workspace">
 <div class="head"><h1>独立备货单</h1><div class="actions"><a class="mvp-button" href="/guides/independent-restock-v1-v2" target="_blank" rel="noopener noreferrer">备货操作教程 ↗</a><Link href="/logistics/restock">返回备货跟踪</Link><button v-if="!editing&&canOperate" class="mvp-button mvp-button-primary" @click="create">新建备货单</button><Link v-if="editing" :href="base">返回列表</Link><button v-if="canOperate&&detail&&scm&&status!=='cancelled'&&status!=='final'&&!scm.bound.length" class="mvp-button cancel-action" :disabled="scmBusy" @click="cancelOrder">取消未发出备货</button><template v-if="detail&&status!=='final'"><a v-if="status==='final'&&form.reconciliation" class="mvp-button mvp-button-primary" :href="base+'/'+detail.order.id+'/versions/1/download'">下载校正后的正式 PI</a><a v-for="v in detail.versions" :key="v.version" class="mvp-button" :download="(v.payload.reference.replace(/[^A-Za-z0-9._-]+/g,'-').replace(/^[.-]+|[.-]+$/g,'')||('restock-'+detail.order.id))+'-V'+v.version+(v.version===1&&(v.payload.v1_revision??1)>1?'-R'+v.payload.v1_revision:'')+'-PI-PL.xlsx'" :href="base+'/'+detail.order.id+'/versions/'+v.version+'/download'+(v.version===1&&status==='final'?'?original=1':'')">下载 {{v.version===1?(status==='final'?'原始 V1 需求（历史）':'V1 初始备货需求版'):'最终 PI / PL（实际装箱）'}} PI / PL</a></template><template v-if="editing&&editable"><button v-if="status==='draft'||editMode==='v2'" :class="detail?'mvp-button':'mvp-button mvp-button-primary'" :disabled="busy" @click="submit('save')">保存草稿</button><button v-if="status==='arranged'&&editMode==='v1'" class="mvp-button mvp-button-primary" :disabled="busy" @click="submit('revise_v1')">保存并更新 V1</button><button v-if="status==='arranged'&&editMode==='v1'" class="mvp-button" :disabled="busy" @click="changeMode('v2')">进入 V2 工厂校对</button><button v-if="status==='arranged'&&editMode==='v2'" class="mvp-button" :disabled="busy" @click="changeMode('v1')">返回编辑 V1</button><button v-if="detail && status==='draft'" class="mvp-button mvp-button-primary" :disabled="busy" @click="submit('arrange')">确认安排并生成 V1</button><button v-if="status==='arranged'&&editMode==='v2'" class="mvp-button mvp-button-primary" :disabled="reviewLoading||busy" @click="requestReview">自动校对 PI / PL</button></template></div></div>
 <p v-if="error" class="error" role="alert">{{error}}</p><p v-if="notice" role="status">{{notice}}</p>
 <Teleport to="body"><div v-if="confirmation" class="restock-modal" @keydown.esc.stop.prevent="finishConfirmation(false)"><section class="restock-dialog restock-confirmation" role="alertdialog" aria-modal="true" aria-labelledby="restock-confirm-title" aria-describedby="restock-confirm-message"><h2 id="restock-confirm-title">请确认操作</h2><p id="restock-confirm-message">{{confirmation.message}}</p><div class="actions"><button ref="confirmCancel" type="button" @click="finishConfirmation(false)">取消</button><button type="button" class="mvp-button mvp-button-primary" @click="finishConfirmation(true)">{{confirmation.label}}</button></div></section></div></Teleport>
 <GlobalGrid v-if="!editing && orders" namespace="grid.logistics.independent-restock.v1" title="备货单列表" :rows="gridRows" :columns="gridCols" :required-column-ids="['reference','warehouse','status']" :page="gridPager" :show-search="false" :server-page-size-locked="true" :default-pinned-right="0" @page-change="gridPage" />
 <section v-if="!editing||status==='draft'" class="mvp-card"><div class="head"><h2>待补备货（{{backlogRows.reduce((n,r)=>n+r.remaining,0)}} 件）</h2><label v-if="!editing">目标仓库 <select v-model="backlogWarehouse"><option :value="null">请选择</option><option v-for="w in warehouses" :key="w.id" :value="w.id">{{w.name}}</option></select></label><button type="button" :disabled="backlogBusy" @click="loadBacklog">刷新</button></div>
 <p v-if="backlogError" class="error">{{backlogError}}</p><p v-if="backlogBusy">读取中…</p>
 <template v-if="editing?form.warehouse_id:backlogWarehouse"><label><input v-model="backlogPendingOnly" type="checkbox"> 仅显示未完成</label><div class="scroll"><table><thead><tr><th>来源备货单</th><th>SKU</th><th>初始缺货</th><th>已补</th><th>待补</th><th>已占用</th><th>可结转</th><th>操作</th></tr></thead><tbody><tr v-for="r in backlogRows.filter(r=>!backlogPendingOnly||r.remaining>0)" :key="r.id"><td><Link :href="base+'/'+r.source_order_id">{{r.reference}}</Link></td><td>{{r.sku}}</td><td>{{r.quantity}}</td><td>{{r.fulfilled}}</td><td>{{r.remaining}}</td><td>{{r.reserved}}</td><td>{{r.available}}</td><td><button v-if="canOperate&&r.available" type="button" :disabled="backlogBusy" @click="cancelShortfall(r)">取消待补</button><span v-else>—</span></td></tr></tbody></table></div><p v-if="!backlogRows.some(r=>!backlogPendingOnly||r.remaining>0)">暂无对应待补需求。</p></template>
 </section>
 <template v-if="editing"><p>状态：{{statusLabel[status]??status}} · 修订 {{detail?.order.current_revision ?? 0}}</p><p v-if="status==='arranged'">{{editMode==='v1'?'正在编辑 V1 需求：可增删 SKU、调整数量；保存后下载最新 V1。':'正在编辑 V2 工厂实际出货：保存草稿不改变已确认 V1，确认差异后更新正式 PI，缺货自动结转。'}}</p>
 <section v-if="status==='final'&&detail" class="mvp-card restock-summary">
  <div class="head"><h2>{{form.reference}}</h2><span class="summary-status">装箱已确认</span></div>
  <p>{{warehouses.find(w=>w.id===form.warehouse_id)?.name??'目标仓库'}} · 运输方式：{{form.transport_mode==='sea'?'海运':form.transport_mode==='air'?'空运':form.transport_mode==='other'?'其他':'未填写'}}</p>
  <div class="summary-metrics"><div><small>箱数</small><strong>{{form.cartons.length}}</strong></div><div><small>SKU</small><strong>{{form.lines.filter(l=>actual(l)>0).length}}</strong></div><div><small>数量</small><strong>{{totalQty}}</strong></div><div><small>毛重</small><strong>{{form.cartons.every(b=>b.weight_kg!=null)?form.cartons.reduce((n,b)=>n+Number(b.weight_kg),0).toFixed(3)+' kg':'待核实'}}</strong></div></div>
  <div class="summary-steps"><span>✓ 备货需求</span><span>✓ 实际装箱</span><span>仓库入库 / 资料下载 ↓</span></div>
 </section>
 <CanadaRestockDocuments v-if="detail?.ca_inbound_available&&status==='final'" :key="detail.order.id" :order-id="detail.order.id" :can-operate="canOperate" :transport-mode="form.transport_mode" :test-available="detail.ca_test_download_available" />
 <DeRestockDocuments v-else-if="detail?.de_inbound_available&&status==='final'" :key="detail.order.id" :order-id="detail.order.id" :can-operate="canOperate" />
 <MorePlusRestockDocuments v-else-if="detail?.moreplus_inbound_available&&status==='final'" :key="detail.order.id" :order-id="detail.order.id" :can-operate="canOperate" />
 <section v-else-if="status==='final'&&detail" class="mvp-card restock-summary"><h2>备货资料下载</h2><a class="mvp-button mvp-button-primary" :href="base+'/'+detail.order.id+'/versions/2/download'">下载最终 PI / PL</a></section>
 <fieldset v-if="status!=='final'" class="mvp-card editor" :disabled="!editable||busy"><div class="fields"><label title="ERP 内部编号，自动生成；不是物流运输单号">备货单号 <input v-model="form.reference" maxlength="96" placeholder="自动生成，可修改" :disabled="status!=='draft'"></label><label>目标仓库 <select v-model="form.warehouse_id" :disabled="status!=='draft'"><option :value="null">请选择</option><option v-for="w in warehouses" :key="w.id" :value="w.id">{{w.name}}</option></select></label><label>运输方式 <select v-model="form.transport_mode"><option :value="null">未填写</option><option value="sea">海运</option><option value="air">空运</option><option value="other">其他</option></select></label><button v-if="editable&&status==='draft'" type="button" :disabled="!form.warehouse_id||importing" @click="importSuggestions">读取仓库备货建议</button></div>
 <template v-if="!showV2"><h2>商品（实际备货 {{totalQty}} 件）</h2><div v-if="editable" class="search"><label>搜索 SKU / 商品名称 <input v-model="query" @keyup.enter.prevent="search"></label><button type="button" @click="search">{{searching?'搜索中…':'搜索'}}</button><div v-if="results.length" class="results"><button v-for="p in results" :key="p.id" type="button" @click="addProduct(p)">{{p.sku || '无 SKU'}} · {{p.name}}<small v-if="p.restock_warning"> · {{p.restock_warning}}</small></button></div></div>
 <div class="scroll"><table><thead><tr><th>SKU</th><th>建议数量</th><th>待补需求</th><th>需求数量</th><th>每箱数量</th><th>取整</th><th>实际数量</th><th>代码（可选）</th><th>包装参数</th><th></th></tr></thead><tbody><tr v-for="l in form.lines" :key="l.product_id"><td>{{l.sku||'无 SKU'}} (#{{l.product_id}})</td><td>{{l.suggested_qty??"—"}}</td><td>{{Math.min(l.carryover_requested_qty??0,Number(l.requested_qty)||0)}}</td><td><input v-model.number="l.requested_qty" type="number" min="0"></td><td><input v-model.number="l.units_per_carton" @change="markParam(l,'units_per_carton')" type="number" min="1" placeholder="未知"></td><td><select v-model="l.rounding"><option value="up">向上</option><option value="down">向下</option><option value="exact">精确</option></select></td><td><input v-if="status==='arranged'&&editMode==='v2'" v-model.number="l.actual_qty" type="number" min="0"><span v-else>{{actual(l)}}</span></td><td><input v-model="l.code" @change="markParam(l,'code')"></td><td><button v-if="editable" type="button" @click="openParams(l)">参数</button><span v-else>{{l.reference_parameters?.unit_weight_kg??"—"}} kg</span></td><td><button v-if="editable" type="button" @click="removeLine(l.product_id)">移除</button></td></tr></tbody></table></div><p>保存备货单时，人工修改的每箱数量及代码将同步保存到对应产品，供后续备货读取。</p><p v-if="form.lines.some(l=>!l.units_per_carton)">未填写每箱数量的商品箱数未知，可稍后手工填写。</p>
 </template><div v-if="!showV2" class="head"><h2>箱明细（{{form.cartons.length}} 箱）</h2><div v-if="editable" class="actions"><button type="button" @click="generate">按每箱数量自动生成</button><button type="button" @click="startBox">添加箱</button></div></div><p v-if="!editingV2&&mismatch.length" class="error">箱内数量与实际数量不一致：{{mismatch.join('；')}}</p>
 </fieldset>
 <details class="mvp-card pl-section" :open="status!=='final'"><summary>工厂实际装箱 / Packing List（{{form.cartons.length}} 箱 · {{totalQty}} 件）</summary>
 <template v-if="showV2"><div class="head"><h2>V2 工厂实际装箱（{{form.cartons.length}} 箱 · {{totalQty}} 件）</h2><div class="actions" v-if="editable"><button class="mvp-button mvp-button-primary" @click="copyPrompt">复制 AI 指令</button><button class="mvp-button mvp-button-primary" @click="openAi">导入 AI 结果</button><button @click="startBox">添加箱子</button><button :disabled="!form.cartons.length" @click="batchOpen=true;batchFrom=form.cartons[0]?.carton_no??null">批量添加箱子</button><button :disabled="busy||!form.cartons.length" @click="downloadDraft">下载 Excel 校对稿</button></div></div><p v-if="editable">AI 辅助录入：复制指令，同时上传 V1 PI Excel 和工厂手写装箱返图至 GPT / Gemini，再导入结果。按实际箱号人工校对；PI 自动汇总，确认差异后更新正式 PI，保留原始 V1。</p><details v-if="form.uncertain_fields?.length" :open="status!=='final'" :class="{error:status!=='final'}"><summary>{{status==='final'?'AI 识别及历史核对记录':'AI 待人工核实'}}（{{form.uncertain_fields.length}} 条）</summary><p v-for="(w,i) in form.uncertain_fields" :key="i">{{w}} <button v-if="editingV2&&warningBoxNo(w)" type="button" @click="openWarningBox(w)">编辑第 {{warningBoxNo(w)}} 箱</button></p></details></template>
 <RestockPackingGrid :key="showV2?'actual-cartons':'planned-cartons'" :namespace="showV2?'grid.logistics.restock-pl.v2.actual':'grid.logistics.restock-pl.v2'" :rows="packingRows" :editable="editable&&!busy" :copyable="editingV2" @edit="editBox" @copy="copyBox" @remove="deleteBox"/>
 <details v-if="showV2" class="mvp-card history" :open="status!=='final'"><summary>PI 自动汇总 / V1 差异</summary><table><thead><tr><th>SKU</th><th>V1 计划</th><th>V2 实际</th><th>差异</th><th>待补备货</th></tr></thead><tbody><tr v-for="r in differences" :key="r.id"><td>{{r.sku}}</td><td>{{r.before}}</td><td>{{r.qty}}</td><td :class="{error:r.delta!==0}">{{r.delta>0?'+'+r.delta:r.delta}}</td></tr></tbody></table></details>
 <Teleport to="body"><div v-if="review" class="restock-modal" role="dialog" aria-modal="true" aria-label="PI / PL 差异确认"><div class="restock-dialog">
 <h2>PI / PL 自动校对与确认</h2><p>V1 计划 {{review.planned}} 件 · V2 实际 {{review.actual}} 件 · 多装 {{review.excess}} 件 · 待补 {{review.shortfall}} 件</p>
 <p v-if="!review.actual" class="error">本次没有实际装箱，确认后仅结转缺货，不代表已经发货。</p>
 <label><input v-model="reviewOnlyDiff" type="checkbox"> 仅显示有差异的 SKU</label>
 <div class="scroll"><table><thead><tr><th>SKU</th><th>V1 计划</th><th>V2 实际</th><th>差异</th><th>待补备货</th><th>结果</th></tr></thead><tbody><tr v-for="r in review.rows.filter(r=>!reviewOnlyDiff||r.delta!==0)" :key="r.product_id"><td>{{r.sku}}</td><td>{{r.planned}}</td><td>{{r.actual}}</td><td :class="{error:r.delta<0}">{{r.delta>0?'+':''}}{{r.delta}}</td><td>{{r.shortfall}}</td><td>{{r.planned===0?'新增':r.actual===0?'未装箱':r.delta>0?'多装':r.delta<0?'少装':'一致'}}</td></tr></tbody><tfoot><tr><th>合计</th><th>{{review.planned}}</th><th>{{review.actual}}</th><th>{{review.actual-review.planned}}</th><th>{{review.shortfall}}</th><th></th></tr></tfoot></table></div>
 <div v-if="review.uncertain_fields.length" class="error"><strong>待人工核实</strong><p v-for="(w,i) in review.uncertain_fields" :key="i">{{w}}</p></div>
 <p>缺货按仓库与 SKU 结转，下次安排时自动占用，实际补足后核销，不重复累计。</p>
 <label><input v-model="reviewAccepted" type="checkbox" :disabled="busy"> 我已核对实际装箱和全部差异，确认更新正式 PI 并结转未完成需求。</label>
 <div class="actions"><button :disabled="busy" @click="review=null;reviewAccepted=false">返回修改 PL</button><button class="mvp-button mvp-button-primary" :disabled="!reviewAccepted||busy" @click="submit('finalize')">确认差异、更新 PI 并结转缺货</button></div>
 </div></div></Teleport>
 <Teleport to="body"><div v-if="aiOpen" class="restock-modal" role="dialog" aria-modal="true" aria-label="导入 AI 结果"><div class="restock-dialog"><h2>导入 AI 结果</h2><details><summary>AI 指令 V2.1（可手动复制）</summary><textarea readonly :value="aiPrompt" rows="8"></textarea></details><template v-if="!aiReview"><p>请将 AI 指令、V1 PI Excel 和工厂手写装箱返图一起交给 GPT / Gemini，再粘贴完整识别结果。合理推断的数据可导入，需人工核对；不会直接确认发货。</p><textarea v-model="aiText" aria-label="AI 装箱 JSON" rows="10" placeholder="粘贴 AI 结果"></textarea></template><template v-else><p>以下是读取出的实际箱明细。直接选择或输入 ERP 的 SKU，填写数量；不需要修改代码。</p><datalist id="ai-review-skus"><option v-for="l in v1Lines" :key="l.product_id" :value="l.sku??''">{{l.description}}</option></datalist><div class="ai-review-scroll"><section v-for="(b,bi) in aiReview" :key="bi" class="ai-review-box"><strong>箱号 {{b.carton_no}}</strong><div v-for="(i,j) in b.items" :key="j" class="ai-review-line"><span>{{i.raw_text||'待补录'}} <small v-if="i.issue" class="error">{{i.issue}}</small></span><label>SKU <input v-model="i.sku" list="ai-review-skus" placeholder="选择或输入 SKU"></label><label>数量 <input v-model.number="i.qty" type="number" min="1" step="1"></label><button type="button" @click="b.items.splice(j,1)">移除</button></div><button type="button" @click="reviewAdd(b)">添加箱内商品</button></section></div><button type="button" @click="reviewNewBox">补录箱子</button><div v-if="aiWarnings.length"><strong>图片待核实事项（导入后仍可编辑）</strong><p v-for="(w,i) in aiWarnings" :key="i">{{w}}</p></div></template><p v-if="aiError" class="error" role="alert">{{aiError}}</p><div class="actions"><button :disabled="aiBusy" @click="aiOpen=false">取消</button><button class="mvp-button mvp-button-primary" :disabled="aiBusy||(!aiReview&&!aiText.trim())" @click="importAi">{{aiReview?'确认导入':'解析并导入'}}</button></div></div></div></Teleport>
 <Teleport to="body"><div v-if="batchOpen" class="restock-modal" role="dialog" aria-label="批量添加箱子"><div class="restock-dialog"><h2>复制相同箱子</h2><label>原箱号 <select v-model.number="batchFrom"><option v-for="b in form.cartons" :key="b.carton_no" :value="b.carton_no">{{b.carton_no}}</option></select></label><label>新增箱数 <input v-model.number="batchCount" type="number" min="1"></label><div class="actions"><button @click="batchOpen=false">取消</button><button @click="batchAdd">确认复制</button></div></div></div></Teleport>
 <Teleport to="body"><div v-if="boxEdit" class="restock-modal" role="dialog" aria-modal="true" aria-label="编辑箱"><div class="restock-dialog"><h2>第 {{boxEdit.carton_no}} 箱</h2><template v-if="editingV2"><label>实际箱号 <input v-model.number="boxEdit.carton_no" type="number" min="1"></label><div class="search"><label>搜索新增 SKU <input v-model="query" @keyup.enter.prevent="search"></label><button @click="search">搜索</button><div class="results"><button v-for="p in results" :key="p.id" @click="addProduct(p);if(!boxEdit.lines.some(x=>x.product_id===p.id))boxEdit.lines.push({product_id:p.id,qty:1})">{{p.sku}} · {{p.name}}</button></div></div></template><p v-if="boxError" class="error">{{boxError}}</p><div v-for="(item,j) in boxEdit.lines" :key="j" class="boxline"><select v-model.number="item.product_id"><option v-for="l in form.lines" :key="l.product_id" :value="l.product_id">{{l.sku||l.product_id}}</option></select><label>数量 <input v-model.number="item.qty" type="number" min="1"></label><button type="button" @click="boxEdit.lines.splice(j,1)">移除商品</button></div><button type="button" @click="addBoxLine(boxEdit)">添加箱内商品</button><div class="fields"><label>重量 kg <input v-model.number="boxEdit.weight_kg" type="number" min="0.01" step="any"></label><label>长 cm <input v-model.number="boxEdit.length_cm" type="number" min="0.01" step="any"></label><label>宽 cm <input v-model.number="boxEdit.width_cm" type="number" min="0.01" step="any"></label><label>高 cm <input v-model.number="boxEdit.height_cm" type="number" min="0.01" step="any"></label></div><p>缺失可留空。拼箱、非满箱仅记录本箱参数。</p><div class="actions"><button @click="boxEdit=null">取消</button><button class="mvp-button mvp-button-primary" @click="commitBox">保存箱明细</button></div></div></div></Teleport>
 <Teleport to="body"><div v-if="paramLine" class="restock-modal" role="dialog" aria-modal="true" aria-label="产品包装参数"><div class="restock-dialog"><h2>{{paramLine.sku}} · 产品包装参数</h2><p v-if="paramLoading">读取产品详情页现行参数中…</p><template v-else><p class="master-facts">产品主档尺寸：{{[masterFacts.length_cm,masterFacts.width_cm,masterFacts.height_cm].map(v=>v??'—').join(' × ')}} cm · 运输参考重量：{{masterFacts.shipping_weight_kg??'—'}} kg。主档尺寸及运输参考重量不自动作为包装实测值。</p><div v-if="designReference" class="master-facts"><strong>设计参考（非实测）</strong> · 每箱 {{designReference.derived.units_per_carton??'—'}} PCS · 预估 {{designReference.derived.carton_gross_weight_kg??'—'}} kg · 外箱 {{[designReference.input.carton_length_mm,designReference.input.carton_width_mm,designReference.input.carton_height_mm].map(v=>v??'—').join(' × ')}} mm。<button v-if="!editingV2&&editable&&!paramLine.units_per_carton&&designReference.derived.units_per_carton" type="button" @click="useDesignPlanCount">仅采用每箱数量作为本次计划</button><p>设计值不自动进入实际装箱重量、尺寸或正式产品参数。</p></div><div class="parameter-grid"><label>每箱数量<input v-model.number="paramDraft.units_per_carton" @change="resetModalCarton" :disabled="paramSaving" type="number" min="1" step="1" placeholder="未知" @input="paramError=''"></label><label v-for="[key,label] in paramFields" :key="key">{{label}}<input v-model.number="paramDraft[key]" :disabled="paramSaving" type="number" min="0.01" step="any" placeholder="未知" @input="paramError=''"></label></div><p v-if="['carton_length_cm','carton_width_cm','carton_height_cm'].some(k=>Number(paramDraft[k as keyof Parameters])>=300)" class="param-error">整箱尺寸达到 300 cm，请核对是否误填毫米（mm）。 <button type="button" :disabled="paramSaving" @click="convertCartonMm">确认整箱三边原单位为 mm，转为 cm</button></p><p>应用后立即保存到产品参数库。有权限的员工可直接修正实际备货参数，保留原始记录；空值不覆盖旧值。尺寸使用 cm（毫米数值请除以 10 后填写）。</p></template><p v-if="paramError" role="alert" class="param-error">{{paramError}}</p><div class="actions"><button :disabled="paramSaving" @click="closeParams">取消</button><button class="mvp-button mvp-button-primary" :disabled="paramLoading||paramSaving||!!paramError" @click="applyParams">{{paramSaving?'保存中…':'应用参数'}}</button></div></div></div></Teleport>
 </details>

 <details v-if="detail" class="mvp-card history" :open="status!=='final'"><summary>SCM 物流关联</summary><button v-if="canOperate&&detail&&scm&&status==='final'&&!scm.bound.length" class="mvp-button cancel-action" :disabled="scmBusy" @click="cancelOrder">取消未发出备货</button>
 <div class="head"><Link href="/logistics/restock">打开现有备货物流跟踪</Link></div>
 <p v-if="scmError" class="error" role="alert">{{scmError}}</p>
 <p v-if="scmBusy">处理中…</p>
 <p v-if="status==='arranged'">已确认备货，按 V1 预计数量计入未来供货。确认 V2 后关联实际运输批次。</p>
 <template v-if="scm"><div v-for="b in scm.bound" :key="b.id" class="box"><strong>{{b.warehouse}} · {{b.qty}} 件</strong><p>{{b.tracking}} · {{b.ship}}</p><p>{{b.closed?'已结案':b.arrived?'已到仓':'运输批次'}} · 详细进度在现有 SCM 查看</p></div>
 <p v-if="!scm.bound.length">尚未关联 SCM 运输批次。</p>
 <div v-if="canOperate&&status==='final'" class="actions"><label>关联已有批次 <select v-model="batchId"><option value="">请选择符合 V2 数量的批次</option><option v-for="b in scm.candidates" :key="b.id" :value="b.id">{{b.ship}} · {{b.tracking}} · {{b.qty}}件</option></select></label><button class="mvp-button mvp-button-primary" :disabled="!batchId||scmBusy" @click="bindScm">关联运输批次</button></div>

 </template>
 </details><details v-if="detail?.versions.length" class="mvp-card history" :open="status!=='final'"><summary>历史版本及下载</summary><template v-if="status==='final'"><a v-if="form.reconciliation" class="mvp-button" :href="base+'/'+detail.order.id+'/versions/1/download'">下载校正后的正式 PI</a><a class="mvp-button" :href="base+'/'+detail.order.id+'/versions/1/download?original=1'">下载原始 V1 需求（历史） PI / PL</a></template><details v-for="v in detail.versions" :key="v.version"><summary>V{{v.version}} · {{v.version===1?'安排':'完成'}} · {{v.payload.v1_updated_at??v.created_at}}<span v-if="v.version===1"> · 第 {{v.payload.v1_revision??1}} 版</span></summary><p>{{v.payload.reference}} · {{v.payload.lines.length}} 个商品 · {{v.payload.cartons.length}} 箱</p><table><thead><tr><th>SKU</th><th>需求</th><th>实际</th><th>每箱</th></tr></thead><tbody><tr v-for="l in v.payload.lines" :key="l.product_id"><td>{{l.sku}}</td><td>{{l.requested_qty}}</td><td>{{l.actual_qty}}</td><td>{{l.units_per_carton??'未知'}}</td></tr></tbody></table><RestockPackingGrid :namespace="'grid.logistics.restock-pl.v2.history'+v.version" :rows="v.pl_rows??plRows(v.payload)"/></details></details>
 </template>
</div></AuthenticatedLayout>
</template>
<style scoped>
.workspace{min-width:0;color:var(--byl-text);font-family:var(--byl-font-sans)}
.head,.actions,.fields,.boxline,.search{display:flex;align-items:center;gap:var(--byl-space-12);flex-wrap:wrap}
.head{justify-content:space-between;margin-bottom:var(--byl-space-12)}
h1{font-size:var(--byl-font-size-20);font-weight:var(--byl-font-weight-semibold)}
h2{font-size:var(--byl-font-size-18);font-weight:var(--byl-font-weight-semibold);margin:var(--byl-space-16) 0 var(--byl-space-8)}
button:not(.mvp-button),input,select{min-height:var(--byl-control-min-height);border:1px solid var(--byl-border-control);border-radius:var(--byl-radius-md);padding:var(--byl-space-6) var(--byl-space-8);background:var(--byl-surface);color:var(--byl-text)}
button{cursor:pointer}button:disabled,fieldset:disabled{opacity:.7;cursor:not-allowed}
label{display:inline-flex;align-items:center;gap:var(--byl-space-6);flex-wrap:wrap}
fieldset{min-width:0;margin:0;padding:var(--byl-space-16)}
table{width:100%;border-collapse:collapse;background:var(--byl-surface)}
th,td{padding:var(--byl-space-8);border-bottom:1px solid var(--byl-border-subtle);text-align:left}
td input{width:100px}td select{max-width:120px}.scroll{overflow-x:auto}
.box{background:var(--byl-surface);border:1px solid var(--byl-border-subtle);border-radius:var(--byl-radius-md);padding:var(--byl-space-12);margin:var(--byl-space-8) 0}
.boxline,.box .fields{margin:var(--byl-space-8) 0}.box input{width:90px}
.cancel-action{color:#b91c1c}.error{color:#b91c1c}.results{display:flex;flex-direction:column;align-items:stretch}
.restock-modal{position:fixed;inset:0;z-index:14000;background:#0005;display:flex;align-items:center;justify-content:center}.restock-dialog{background:#fff;color:#111;padding:24px;border-radius:8px;max-width:760px;max-height:85vh;overflow:auto;width:90%}.parameter-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}.restock-dialog h2,.restock-dialog p,.restock-dialog label,.restock-dialog input,.restock-dialog select{color:#111}.restock-dialog input,.restock-dialog textarea{background:#fff;color:#111}.restock-dialog textarea{width:100%;border:1px solid #999;padding:8px;font-family:monospace}.restock-dialog input::placeholder{color:#667085;opacity:1}.ai-review-box{border:1px solid #d5dce1;padding:10px;margin:8px 0;border-radius:6px}.ai-review-line{display:grid;grid-template-columns:minmax(110px,1fr) minmax(140px,1.3fr) 85px auto;gap:8px;align-items:end;margin:8px 0}.ai-review-line input{width:100%;min-width:0}.ai-review-line small{display:block}.restock-confirmation{max-width:520px}.restock-confirmation h2{margin-top:0}.restock-confirmation p{line-height:1.7;white-space:normal}.restock-dialog .param-error{color:#b91c1c}.restock-dialog .master-facts{background:#f4f6f7;padding:8px;border-radius:4px}.parameter-grid label{display:flex;justify-content:space-between}.parameter-grid input{width:100px}.restock-dialog .actions{justify-content:flex-end;margin-top:16px}.pl-section{margin-top:12px;min-width:0;padding:8px}.history{margin-top:var(--byl-space-16)}
details{padding:var(--byl-space-12);margin:var(--byl-space-8) 0;border:1px solid var(--byl-border-subtle);border-radius:var(--byl-radius-md)}
.restock-summary{padding:16px;margin:12px 0}.summary-metrics{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin:16px 0}.summary-metrics div{background:#f6f8f9;padding:12px;border-radius:6px;min-width:0}.summary-metrics small,.summary-metrics strong{display:block}.summary-metrics strong{font-size:1.35rem;margin-top:4px;overflow-wrap:anywhere}.summary-status{color:#17665c;font-weight:600}.summary-steps{display:flex;flex-wrap:wrap;gap:12px;color:#52666e;font-size:13px}.restock-summary h2{overflow-wrap:anywhere}details.mvp-card>summary{cursor:pointer;font-weight:600;padding:8px 0}@media(max-width:600px){.summary-metrics{grid-template-columns:repeat(2,minmax(0,1fr))}}
</style>
