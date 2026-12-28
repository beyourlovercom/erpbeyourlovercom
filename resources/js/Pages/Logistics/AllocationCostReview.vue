<script setup lang="ts">
import { existingGridAction as historical, useGridActions } from '../../Components/DataGrid/useGridActions'
import { Head, Link, router } from '@inertiajs/vue3'
import { computed, defineAsyncComponent, ref, watch, onMounted, onBeforeUnmount, onActivated, onDeactivated } from 'vue'
import type { ColDef } from 'ag-grid-community'
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue'
import FulfillmentAllocation from './FulfillmentAllocation.vue'
import GridBatchFooterControls from '../../Components/DataGrid/GridBatchFooterControls.vue'
import GlobalGridCell from '../../Components/DataGrid/GlobalGridCell.vue'
import { gridColumn, type GridListRow } from '../../Components/DataGrid/useGlobalGridListAdapter'
import type { OrderFieldRegistryProjection } from '../../Components/DataGrid/orderFieldRegistry'
import { allocationCostReason, allocationCostStatusLabels, type CostGroup } from '../../lib/allocationCostConfirmation'
import { currentCsrfHeaders } from '../../lib/csrfHeaders'
import { publishGlobalFeedback } from '../../lib/globalFeedback'
import { useWorkspaceActivity } from '../../lib/workspaceActivity'
const GlobalGrid=defineAsyncComponent(()=>import('../../Components/DataGrid/GlobalGrid.vue'))
const activity=useWorkspaceActivity()

type Settings = {enabled:boolean; threshold_usd:number; revision:number}
type Group=Pick<CostGroup,'warehouse_name'|'status'|'amount_cny'> & Partial<CostGroup>
type Cost = {total_cny:number|null;known_subtotal_cny:number|null;groups?:Group[]}
type Review = {fingerprint:string;reasons:string[];estimated_total_usd:number|null;threshold_usd:number}
type Row = {id:number;order_id:number;order_number:string|null;original_number?:string|null;order_date?:string|null;order_kind?:string|null;source_type?:string|null;sku?:string|null;material_full_name?:string|null;quantity?:string|null;amount?:string|null;amount_currency?:string|null;country?:string|null;recipient?:string|null;contact?:string|null;parent_order_id?:number|null;decision_source?:string;submitter:string|null;submitted_at:string|null;review:Review|null;cost:Cost|null}
type BatchItem={order_id:number;allocation_id:number;order_number:string|null;state:'pending'|'succeeded'|'already_processed'|'conflict'|'blocked'|'uncertain';message:string|null}
type BatchReceipt={id:string;state:'pending'|'complete';decision:'approve'|'reject';items:BatchItem[]}
type BatchPayload={id:string;decision:'approve'|'reject';note?:string;items:Array<{order_id:number;allocation_id:number;fingerprint:string}>}
type RefreshEvidence={requires_confirmation:boolean;changed_fields:string[];current_address:Record<string,string|null>;stock_changed:boolean;stock_warnings:Array<{sku?:string;warehouse_name?:string;required_quantity?:number;available_quantity?:number|null}>;gift_stock_warnings:Array<{resolved_fulfillment_sku?:string;warehouse_code?:string;required_quantity?:number;available_quantity?:number|null}>;quote:Cost;submitted_total_cny:number|null;segments:Array<{warehouse_name:string;carrier?:string;service?:string}>;confirmation_token:string}
type Comparison={selected_estimated_usd:number|null;alternatives:Array<{plan_key:string;label:string;warehouses:string[];estimated_usd:number;estimated_savings_usd:number|null}>;unverified_count:number;unexamined_count:number;message:string}
const props=defineProps<{configuration:Settings;activeBatch?:BatchReceipt|null;batchActorScope?:string;integrationReady:boolean;orderFields?:OrderFieldRegistryProjection|null;search?:string;pendingTotal?:number;returnedChildren?:number;reviews:{data:Row[];total:number;current_page:number;last_page:number;per_page:number}}>()
const configuration=ref({...props.configuration})
watch(()=>props.configuration, value=>{configuration.value={...value}})
const saving=ref(false)
const feedback=ref('')
const opened=ref<Row|null>(null)
const note=ref('')
const rejecting=ref(false)
const actual=ref('')
const deciding=ref(false)
type WarehouseChange={order_item_id:number;source_code:string}
const warehouseChanges=ref<WarehouseChange[]>([])
const warehousePreview=ref<{quote:Cost;segments:Array<{warehouse_name:string;carrier?:string;service?:string}>;stock_warnings:unknown[]}|null>(null)
const warehousePreviewBusy=ref(false)
const warehousePreviewError=ref('')
let warehousePreviewSeq=0
async function onReviewWarehouseChange(changes:WarehouseChange[]){
  const row=opened.value
  const sequence=++warehousePreviewSeq
  warehouseChanges.value=changes;refreshEvidence.value=null;warehousePreview.value=null;warehousePreviewError.value='';warehousePreviewBusy.value=false
  if(!row||!changes.length)return
  actual.value=''
  warehousePreviewBusy.value=true
  try{
    const result=await requestDecision(row,'preview','',null,changes)
    if(sequence===warehousePreviewSeq&&opened.value?.id===row.id)warehousePreview.value=result
  }catch(e){if(sequence===warehousePreviewSeq)warehousePreviewError.value=e instanceof Error?e.message:'改仓方案预览失败'}
  finally{if(sequence===warehousePreviewSeq)warehousePreviewBusy.value=false}
}

const selectedReviewIds=ref<number[]>([])
const batchBusy=ref(false)
const batchResults=ref<BatchReceipt|null>(null)
const batchStatusError=ref('')
const batchId=ref<string|null>(null)
const batchPayload=ref<BatchPayload|null>(null)
const batchLabels:Record<BatchItem['state'],string>={pending:'待处理',succeeded:'已成功',already_processed:'已有结果',conflict:'需人工核对',blocked:'已阻止',uncertain:'结果待核实'}
const batchCounts=computed(()=>Object.fromEntries(Object.keys(batchLabels).map(state=>[state,batchResults.value?.items.filter(item=>item.state===state).length??0])))
const storageKey=()=>props.batchActorScope?'erp.allocation-review.batch.'+props.batchActorScope:null
let batchTimer:ReturnType<typeof setTimeout>|null=null
let batchPollActive=true
let batchPolling=false
let completedReloaded=false
const missingReadbacks=ref(0)
function rememberBatch(id:string){
  batchId.value=id
  const key=storageKey();if(key)try{sessionStorage.setItem(key,id)}catch{}
}
function scheduleBatchPoll(){
  if(batchTimer)clearTimeout(batchTimer)
  if(batchPollActive&&batchId.value)batchTimer=setTimeout(()=>void pollBatch(),2000)
}
async function acceptBatch(result:BatchReceipt){
  if(!result?.id||!Array.isArray(result.items)||result.id!==batchId.value)throw new Error('审核回执未确认')
  batchResults.value=result;batchStatusError.value='';batchPayload.value=null;missingReadbacks.value=0
  if(result.state==='complete'){
    batchBusy.value=false
    const key=storageKey();if(key)try{sessionStorage.removeItem(key)}catch{}
    selectedReviewIds.value=[]
    if(batchPollActive){completedReloaded=true;router.reload({only:['reviews','pendingTotal','returnedChildren','orderFields']})}
  }else{
    batchBusy.value=true;scheduleBatchPoll()
  }
}
async function pollBatch(){
  if(!batchPollActive||batchPolling||!batchId.value)return
  const id=batchId.value
  batchPolling=true
  try{
    const response=await activity.request('/logistics/allocation-cost-review/batches/'+encodeURIComponent(id),{credentials:'same-origin',headers:{Accept:'application/json'}})
    if(!response.ok){missingReadbacks.value=response.status===404?missingReadbacks.value+1:0;throw new Error('尚未确认后台回执；不会重复创建审核操作。')}
    const result=await response.json()
    if(batchId.value===id)await acceptBatch(result)
  }catch(e){
    if(batchId.value===id){batchBusy.value=true;batchStatusError.value=e instanceof Error?e.message:'暂时无法读取审核回执';scheduleBatchPoll()}
  } finally{batchPolling=false}
}
async function submitBatch(payload:BatchPayload){
  rememberBatch(payload.id);batchPayload.value=payload;batchBusy.value=true;batchStatusError.value='';missingReadbacks.value=0
  try{
    const response=await activity.request('/logistics/allocation-cost-review/batches',{
      method:'POST',credentials:'same-origin',headers:{Accept:'application/json','Content-Type':'application/json',...currentCsrfHeaders()},body:JSON.stringify(payload),
    })
    if(!response.ok){
      if([401,403,419,422].includes(response.status)){
        const data=await response.json().catch(()=>({}))
        batchBusy.value=false;batchId.value=null;batchPayload.value=null
        const key=storageKey();if(key)try{sessionStorage.removeItem(key)}catch{}
        batchStatusError.value=data.message||'审核请求未受理，请刷新页面后核对。'
        return
      }
      throw new Error('审核受理尚未确认；正在查询原操作。')
    }
    await acceptBatch(await response.json())
  }catch{
    batchStatusError.value='连接中断，正在核对原操作。请勿重复创建批次。'
    await pollBatch()
  }
}
function stopWaiting(){
  if(missingReadbacks.value<3||batchResults.value||!window.confirm('后台连续未发现这次操作。停止本地等待不会取消任何已受理任务，先刷新订单真实状态再选择。确认？'))return
  if(batchTimer)clearTimeout(batchTimer)
  batchId.value=null;batchPayload.value=null;batchBusy.value=false;batchStatusError.value='';missingReadbacks.value=0
  const key=storageKey();if(key)try{sessionStorage.removeItem(key)}catch{}
  selectedReviewIds.value=[];router.reload({only:['reviews','pendingTotal','returnedChildren','orderFields','activeBatch']})
}
function resumeBatch(){
  batchPollActive=true
  if(batchResults.value?.state==='complete'){if(!completedReloaded){completedReloaded=true;router.reload({only:['reviews','pendingTotal','returnedChildren','orderFields']})}return}
  let remembered:string|null=null
  const key=storageKey();if(key)try{remembered=sessionStorage.getItem(key)}catch{}
  if(batchId.value||remembered||props.activeBatch){
    rememberBatch(batchId.value||remembered||props.activeBatch!.id)
    batchBusy.value=true;void pollBatch()
  }
}
function pauseBatch(){batchPollActive=false;if(batchTimer)clearTimeout(batchTimer)}
onMounted(resumeBatch);onActivated(resumeBatch);onDeactivated(pauseBatch);onBeforeUnmount(pauseBatch)
watch(()=>props.activeBatch,active=>{if(active&&!batchId.value)resumeBatch()})
const refreshEvidence=ref<RefreshEvidence|null>(null)
const refreshBusy=ref(false)
const refreshError=ref('')
const changedFieldLabels:Record<string,string>={recipient_name:'收件人',phone:'电话',email:'邮箱',company:'公司',country:'国家',province_state:'省州',city:'城市',address_line_1:'地址第一行',address_line_2:'地址第二行',postal_code:'邮编',recipient_customs_id:'清关资料',legacy_order_fields:'旧审核订单资料（未保存字段级快照）'}
async function refreshOriginalPlan(){
  const row=opened.value;if(!row||refreshBusy.value)return
  refreshBusy.value=true;refreshError.value='';refreshEvidence.value=null
  try{
    const result=await requestDecision(row,'revalidate','')
    if(opened.value?.id===row.id)refreshEvidence.value=result
  } catch(e){if(opened.value?.id===row.id)refreshError.value=e instanceof Error?e.message:'核对实时资料失败'}
  finally{refreshBusy.value=false}
}
const batchOptions=[{value:'approve',label:'批量审核通过'},{value:'reject',label:'批量驳回',reasonRequired:true}]
function selectReviews(selected:GridListRow[]){
  if(batchBusy.value)return
  const allowed=new Set(props.reviews.data.map(row=>row.id))
  selectedReviewIds.value=[...new Set(selected.map(row=>Number(row.id)).filter(id=>allowed.has(id)))]
}
watch(()=>props.reviews.data, data=>{
  const allowed=new Set(data.map(row=>row.id))
  selectedReviewIds.value=selectedReviewIds.value.filter(id=>allowed.has(id))
})
async function requestDecision(row:Row,decision:'approve'|'reject'|'preview'|'revalidate',reason:string,actualUsd:string|null=null,changes:WarehouseChange[]=[],refreshToken?:string){
  if(!row.review?.fingerprint)throw new Error('审核方案已变化，请刷新后重试')
  const response=await activity.request('/logistics/allocation-cost-review/'+row.order_id+'/decide',{
    method:'POST',credentials:'same-origin',headers:{Accept:'application/json','Content-Type':'application/json',...currentCsrfHeaders()},
    body:JSON.stringify({decision,...(decision==='reject'?{note:reason.trim()}:{}),fingerprint:row.review.fingerprint,actual_usd:actualUsd,...(refreshToken?{refresh_token:refreshToken}:{}),...(decision!=='reject'&&changes.length?{warehouse_changes:changes}:{})}),
  })
  const result=await response.json()
  if(!response.ok)throw new Error(Object.values(result.errors??{}).flat().join('；')||result.message||'审核失败')
  return result
}
async function executeBatch(payload:{action:string;reason:string}){
  if(batchBusy.value||deciding.value||saving.value||opened.value)return
  if(payload.action!=='approve'&&payload.action!=='reject')return
  const decision=payload.action
  const reason=payload.reason.trim()
  if(decision==='reject'&&(!reason||reason.length>1000))return
  const ids=new Set(selectedReviewIds.value)
  const pending=props.reviews.data.filter(row=>ids.has(row.id))
  if(!pending.length)return
  if(!window.confirm('确认'+(decision==='approve'?'审核通过':'驳回')+' '+pending.length+' 条订单？'))return
  batchBusy.value=true;batchResults.value=null;completedReloaded=false
  const operation:BatchPayload={id:crypto.randomUUID(),decision,
    ...(decision==='reject'?{note:reason}:{}),
    items:pending.map(row=>({order_id:row.order_id,allocation_id:row.id,fingerprint:row.review?.fingerprint??''})),
  }
  await submitBatch(operation)
}
type AllocationProps=InstanceType<typeof FulfillmentAllocation>['$props']
type ReviewContext={canEditReviewWarehouse:boolean;order:AllocationProps['orders']['data'][number];warehouses:AllocationProps['warehouses'];carrierOptions:AllocationProps['carrierOptions']}
const context=ref<ReviewContext|null>(null)
const contextError=ref('')
const comparison=ref<Comparison|null>(null)
const comparing=ref(false)
const compareError=ref('')
let compareSequence=0
let contextSequence=0
const labels:Record<string,string>={above_threshold:'预计运费超标',multiple_warehouses:'多仓分仓',incomplete_cost:'运费无法完整估算',usd_fx_unavailable:'美元汇率缺失',partial_reallocation:'子单变更分仓'}
const reasons=(row:Row)=>row.review?.reasons.map(r=>labels[r]||r).join(' / ')||'需核实'
const usd=(n:number|null|undefined)=>n==null?'未知':'$'+n.toFixed(2)
const cny=(n:number|null|undefined)=>n==null?'未知':'¥'+n.toFixed(2)
const rows=computed<GridListRow[]>(()=>props.reviews.data.map(row=>({
  id:row.id,order_id:row.order_id,order_number:row.order_number||'—',
  original_number:row.original_number??'—',order_date:row.order_date??'—',order_kind:row.order_kind??'—',
  source_type:row.source_type??'—',sku:row.sku||'—',material_full_name:row.material_full_name||'—',
  quantity:row.quantity||'—',amount:row.amount==null?'—':row.amount+' '+(row.amount_currency??''),
  country:row.country??'—',recipient:row.recipient??'—',contact:row.contact??'—',
  channel:row.cost?.groups?.map(g=>[g.carrier,g.service].filter(Boolean).join(' ')||'待确认').join(' / ')||'未知',
  cost_detail:row.cost?.groups?.map(g=>allocationCostReason(g.reason)||allocationCostStatusLabels[g.status]||g.status).join(' / ')||'费用未知',
  submitter:row.submitter||'未确认',
  submitted_at:row.submitted_at??'',estimated_usd:row.review?.estimated_total_usd??null,
  reasons:reasons(row),warehouse:row.cost?.groups?.map(g=>g.warehouse_name).join(' + ')||'未知',
  known_subtotal:row.cost?.known_subtotal_cny??null,kind:row.decision_source==='child_reallocation'?'子单变更':row.decision_source==='automatic'?'自动分仓':'人工提交',
  order_url:'/customers/orders/'+(row.parent_order_id||row.order_id),
})))
const rowActions = useGridActions(() => [historical('open_review','审核')])
const columns:ColDef<GridListRow>[]=[
  gridColumn({colId:'order_number',field:'order_number',headerName:'订单号',width:160,pinned:'left',cellRenderer:GlobalGridCell,cellRendererParams:{mode:'link',hrefFor:(r:GridListRow)=>r.order_url}}),
  gridColumn({field:'sku',headerName:'SKU',width:180}),
  gridColumn({field:'material_full_name',headerName:'库存表名称',width:185}),
  gridColumn({field:'quantity',headerName:'数量',width:90}),
  gridColumn({field:'amount',headerName:'订单金额',width:125}),
  gridColumn({field:'country',headerName:'国家',width:100}),
  gridColumn({field:'warehouse',headerName:'当前方案',width:180}),
  gridColumn({field:'channel',headerName:'实际选择渠道',width:180}),
  gridColumn({field:'estimated_usd',headerName:'预计 USD',width:120,valueFormatter:p=>usd(p.value)}),
  gridColumn({field:'known_subtotal',headerName:'已知小计 CNY',width:140,valueFormatter:p=>cny(p.value)}),
  gridColumn({field:'reasons',headerName:'审核原因',width:240}),
  gridColumn({field:'cost_detail',headerName:'费用依据 / 缺失原因',width:240,tooltipField:'cost_detail'}),
  gridColumn({field:'kind',headerName:'分仓方式',width:115}),
  gridColumn({field:'original_number',headerName:'原始订单号',width:185,hide:true}),
  gridColumn({field:'order_date',headerName:'订单日期',width:125,hide:true}),
  gridColumn({field:'order_kind',headerName:'订单类型',width:135,hide:true}),
  gridColumn({field:'source_type',headerName:'订单来源',width:120,hide:true}),
  gridColumn({field:'recipient',headerName:'收件人',width:145,hide:true}),
  gridColumn({field:'contact',headerName:'订单联络人',width:135,hide:true}),
  gridColumn({field:'submitter',headerName:'提交人',width:130}),
  gridColumn({field:'submitted_at',headerName:'提交时间（北京时间）',width:195}),
  gridColumn({colId:'actions',headerName:'操作',width:110,pinned:'right',cellRenderer:GlobalGridCell,cellRendererParams:{mode:'actions',...rowActions.renderer,actionsFor:(r:GridListRow)=>[{id:'open_review',label:'审核',onClick:()=>openReview(Number(r.id))}]}}),
]
function navigate(page=1,perPage=props.reviews.per_page,search=props.search??''){
  if(batchBusy.value)return
  selectedReviewIds.value=[]
  router.get('/logistics/allocation-cost-review',{page,per_page:perPage,search},{preserveState:true,preserveScroll:true,replace:true})
}
function openReview(id:number){
  if(batchBusy.value)return
  const row=props.reviews.data.find(r=>r.id===id)
  if(!row)return
  void onReviewWarehouseChange([]);opened.value=row;refreshEvidence.value=null;refreshError.value='';note.value='';rejecting.value=false;actual.value='';feedback.value='';comparison.value=null;context.value=null;contextError.value=''
  void loadContext(row)
  void compare(row)
}
function closeReview(){
  if(deciding.value)return
  opened.value=null;warehousePreviewSeq++;compareSequence++;contextSequence++;comparing.value=false
}
async function loadContext(row:Row){
  if(!row.review?.fingerprint)return
  const sequence=++contextSequence
  try{
    const response=await activity.request('/logistics/allocation-cost-review/'+row.order_id+'/context?fingerprint='+encodeURIComponent(row.review.fingerprint),{credentials:'same-origin',headers:{Accept:'application/json'}})
    const result=await response.json()
    if(!response.ok)throw new Error(result.message||'履约方案读取失败')
    if(sequence===contextSequence&&opened.value?.id===row.id)context.value=result
  }catch(e){if(sequence===contextSequence&&opened.value?.id===row.id)contextError.value=e instanceof Error?e.message:'履约方案读取失败'}
}
async function compare(row:Row){
  if(!row.review?.fingerprint)return
  const sequence=++compareSequence
  comparing.value=true;compareError.value=''
  try{
    const response=await activity.request('/logistics/allocation-cost-review/'+row.order_id+'/alternatives?fingerprint='+encodeURIComponent(row.review.fingerprint),{credentials:'same-origin',headers:{Accept:'application/json'}})
    const result=await response.json()
    if(!response.ok)throw new Error(result.message||'费用比较失败')
    if(sequence===compareSequence)comparison.value=result
  }catch(e){if(sequence===compareSequence)compareError.value=e instanceof Error?e.message:'费用比较失败'}
  finally{if(sequence===compareSequence)comparing.value=false}
}
async function decide(decision:'approve'|'reject'){
  const row=opened.value
  if(deciding.value||refreshBusy.value||!row?.review?.fingerprint||!context.value)return
  if(decision==='approve'&&warehouseChanges.value.length&&(warehousePreviewBusy.value||!warehousePreview.value))return
  if(decision==='reject'){
    if(!rejecting.value){rejecting.value=true;feedback.value='';return}
    if(!note.value.trim()){feedback.value='请填写驳回原因';return}
  }
  deciding.value=true;feedback.value=''
  try{
    const result=await requestDecision(row,decision,note.value,actual.value||null,decision==='approve'?warehouseChanges.value:[],decision==='approve'&&!warehouseChanges.value.length?refreshEvidence.value?.confirmation_token:undefined)
    const message=decision==='approve'?'审核通过，进入原有物流流程':result.status==='cost_review_child_returned'?'子单驳回，原仓继续暂停发货，请重新提交':'已驳回，请运营重新分仓'
    publishGlobalFeedback({state:'SUCCESS',title:'分仓费用审核',message})
    opened.value=null;compareSequence++;contextSequence++
    router.reload({only:['reviews','pendingTotal','returnedChildren','orderFields']})
  }catch(e){feedback.value=e instanceof Error?e.message:'审核失败'}
  finally{deciding.value=false}
}
async function save(){
  if(saving.value||batchBusy.value)return
  const returnPending=!configuration.value.enabled&&((props.pendingTotal??props.reviews.total)+(props.returnedChildren??0)>0)
  if(returnPending&&!window.confirm('关闭审核将撤回待审核方案：母订单退回待分仓，子单取消变更申请并恢复此前真实履约状态；不会直接执行仓库发货。确认关闭？'))return
  saving.value=true;feedback.value=''
  try{
    const response=await activity.request('/logistics/allocation-cost-review/settings',{
      method:'PATCH',credentials:'same-origin',headers:{Accept:'application/json','Content-Type':'application/json',...currentCsrfHeaders()},
      body:JSON.stringify({enabled:configuration.value.enabled,threshold_usd:configuration.value.threshold_usd,expected_revision:configuration.value.revision,return_pending:returnPending}),
    })
    const result=await response.json()
    if(!response.ok)throw new Error(Object.values(result.errors??{}).flat().join('；')||result.message||'设置保存失败')
    configuration.value=result
    publishGlobalFeedback({state:'SUCCESS',title:'已保存审核配置',message:result.enabled?'分仓费用审核已开启':'分仓费用审核已关闭'})
    router.reload({only:['configuration','reviews','pendingTotal','returnedChildren','orderFields']})
  }catch(e){feedback.value=e instanceof Error?e.message:'设置保存失败'}
  finally{saving.value=false}
}
</script>

<template>
  <Head title="分仓费用审核 · BYL ERP"/>
  <AuthenticatedLayout title="分仓费用审核" :breadcrumbs="['BYL ERP','物流','分仓费用审核']">
    <section class="space-y-2 p-3" data-testid="allocation-cost-review">
      <header class="flex flex-wrap items-center gap-3">
        <Link href="/logistics/wait-stock" class="erp-btn erp-btn-secondary">待分仓</Link>
        <h1 class="font-semibold">分仓费用审核 ({{ pendingTotal??reviews.total }})</h1>
        <label class="flex items-center gap-1 text-sm"><input v-model="configuration.enabled" data-testid="cost-review-enabled" type="checkbox" :disabled="saving||batchBusy||(!integrationReady&&!configuration.enabled)">启用审核</label>
        <label class="flex items-center gap-1 text-sm">阈值 USD <input v-model.number="configuration.threshold_usd" data-testid="cost-review-threshold" type="number" min="0" max="999999" step="0.01" class="w-24 rounded border p-1"></label>
        <button type="button" class="erp-btn erp-btn-primary" data-testid="cost-review-save" :disabled="saving||batchBusy" @click="save">保存</button>
      </header>
      <p v-if="feedback&&!opened" role="alert" class="text-sm text-red-700">{{ feedback }}</p>
      <GlobalGrid :action-definitions="rowActions.definitions.value" @action-choices-change="rowActions.setChoices" :order-fields="orderFields" order-field-row-key="order_id" :column-settings-version="orderFields?2:1"
        :field-groups="{'订单信息':['order_number','original_number','order_date','order_kind','source_type','sku','material_full_name','quantity','amount','country','recipient','contact'],'费用审核':['warehouse','channel','estimated_usd','known_subtotal','reasons','cost_detail','kind','submitter','submitted_at'],'操作':['actions']}"
        namespace="grid.logistics.allocation-cost-review.v1" title="分仓费用审核" :rows="rows" :columns="columns"
        :required-column-ids="['order_number','estimated_usd','actions']" :page="reviews" :search="search??''"
        search-placeholder="搜索全部订单号..." :enable-selection="true" :selected-order-ids="selectedReviewIds"
        @selection-change="selectReviews"
        @search-change="navigate(1,reviews.per_page,$event)" @page-change="navigate($event)"
        @page-size-change="$event!=='all'&&navigate(1,$event)">
        <template #footer-left>
          <GridBatchFooterControls :selected-count="selectedReviewIds.length" :options="batchOptions"
            :busy="batchBusy||deciding||saving||!!opened" action-label="批量执行" :reason-min-length="1" :reason-max-length="1000"
            @apply="executeBatch"/>
        </template>
      </GlobalGrid>
      <section v-if="batchResults||batchStatusError" data-testid="cost-review-batch-result" class="rounded border p-2 text-sm" role="status">
        <p v-if="batchResults">已处理成功 {{ batchCounts.succeeded }} 条；已有结果 {{ batchCounts.already_processed }}；待处理 {{ batchCounts.pending }}；需人工核对 {{ batchCounts.conflict }}；已阻止 {{ batchCounts.blocked }}；结果待核实 {{ batchCounts.uncertain }}。</p>
        <p v-if="batchResults?.state==='pending'">后台处理中，可离开本页，返回后继续读取同一批次回执。</p>
        <p v-if="batchStatusError" class="text-amber-700">{{ batchStatusError }}</p>
        <button v-if="batchStatusError&&batchId" class="erp-btn erp-btn-secondary" type="button" @click="pollBatch">查询原操作</button>
        <button v-if="batchStatusError&&batchPayload" class="erp-btn erp-btn-secondary" type="button" @click="submitBatch(batchPayload)">恢复受理（同一操作编号）</button>
        <button v-if="missingReadbacks>=3&&!batchPayload&&!batchResults" class="erp-btn erp-btn-secondary" type="button" @click="stopWaiting">停止本地等待并刷新</button>
        <p v-for="item in batchResults?.items.filter(x=>x.state!=='succeeded')??[]" :key="item.order_id" :class="item.state==='conflict'||item.state==='blocked'?'text-amber-700':''">{{ item.order_number||'订单 '+item.order_id }}：{{ batchLabels[item.state] }}{{ item.message?' · '+item.message:'' }}</p>
      </section>
      <p v-if="returnedChildren" class="text-xs text-amber-700">驳回后仍暂停发货的子单：{{ returnedChildren }}，请运营在原订单履约发货重新提交。</p>
      <p v-if="!integrationReady" class="text-xs text-gray-500">全链路验收前禁止在正式环境开启。</p>
      <p class="text-xs text-gray-500">启用后：多仓拆分、实际选定方案预计运费超过门槛、费用或汇率不明确，任一条件成立即进入审核；子单换仓亦需审核。未知费用不能作为零成本。</p>
    </section>
    <Teleport v-if="opened&&!context" to="body">
      <div class="fixed inset-0 z-[100] flex items-center justify-center bg-black/40 p-4" @click.self="closeReview">
        <section role="dialog" class="rounded bg-white p-5 text-gray-800">
          <p v-if="contextError" role="alert">{{ contextError }}</p><p v-else role="status">正在读取完整履约方案…</p>
          <button class="erp-btn erp-btn-secondary" type="button" @click="closeReview">关闭</button>
        </section>
      </div>
    </Teleport>
    <FulfillmentAllocation v-if="opened&&context" :key="opened.id" review-mode :review-warehouse-edit="context.canEditReviewWarehouse" :review-busy="deciding" @review-warehouse-change="onReviewWarehouseChange" :review-rate-url="'/logistics/allocation-cost-review/'+opened.order_id+'/rate-preview?fingerprint='+encodeURIComponent(opened.review?.fingerprint??'')"
      :orders="{data:[context.order],current_page:1,last_page:1,per_page:1,total:1}"
      :warehouses="context.warehouses" :carrier-options="context.carrierOptions" :pending-total="1"
      :rejection-count="0" rejection-notice-version="" :rejection-filter="false" :can-operate="false" @review-close="closeReview">
      <template #review-actions>
        <section class="mx-4 my-2 space-y-2" data-testid="review-auxiliary">
          <section v-if="opened.decision_source==='manual'&&context.canEditReviewWarehouse&&!warehouseChanges.length" class="rounded border p-2 text-sm" data-testid="review-original-refresh">
            <button type="button" class="erp-btn erp-btn-secondary" :disabled="refreshBusy||deciding" @click="refreshOriginalPlan">{{ refreshBusy?'核对中…':'保持原仓，核对实时资料' }}</button>
            <p v-if="refreshError" role="alert" class="text-amber-700">{{ refreshError }}</p>
            <template v-if="refreshEvidence">
              <p>原选仓不变：{{ refreshEvidence.segments.map(s=>s.warehouse_name).join(' + ') }}。</p>
              <p v-if="refreshEvidence.changed_fields.length">变更字段：{{ refreshEvidence.changed_fields.map(x=>changedFieldLabels[x]||x).join('、') }}。请核对当前订单资料。</p>
              <p v-if="refreshEvidence.changed_fields.length">现地址：{{ ['address_line_1','address_line_2','city','province_state','postal_code','country'].map(k=>refreshEvidence?.current_address[k]).filter(Boolean).join(', ') }}</p>
              <p v-for="field in refreshEvidence.changed_fields.filter(f=>['recipient_name','phone','email','company'].includes(f))" :key="field">{{ changedFieldLabels[field] }}：{{ refreshEvidence.current_address[field]||'—' }}</p>
              <p v-if="refreshEvidence.changed_fields.includes('recipient_customs_id')">清关资料已变化，请在订单详情中核对。</p>
              <p>提交时预估 {{ cny(refreshEvidence.submitted_total_cny) }}；现在预估 {{ cny(refreshEvidence.quote.total_cny) }}。</p>
              <p v-if="refreshEvidence.stock_changed" class="text-amber-700">库存证据已变化，本次只确认分仓，实际发货仍需库存核实。</p>
              <p v-for="(warning,i) in refreshEvidence.stock_warnings" :key="i">{{ warning.warehouse_name }} {{ warning.sku }}：需 {{ warning.required_quantity }}，可用 {{ warning.available_quantity??'未知' }}</p>
              <p v-for="(warning,i) in refreshEvidence.gift_stock_warnings" :key="'gift'+i">赠品 {{ warning.warehouse_code }} {{ warning.resolved_fulfillment_sku }}：需 {{ warning.required_quantity }}，可用 {{ warning.available_quantity??'未知' }}</p>
              <p>点击“确认原仓并通过”即确认当前资料与提示，不会执行仓库发货。</p>
            </template>
          </section>
          <section v-if="warehouseChanges.length" class="rounded border border-amber-300 bg-amber-50 p-3 text-sm" data-testid="review-warehouse-preview">
            <strong>改仓后的履约与运费</strong>
            <p v-if="warehousePreviewBusy">正在重新核算新仓费用…</p>
            <p v-else-if="warehousePreviewError" role="alert">{{ warehousePreviewError }}</p>
            <template v-else-if="warehousePreview">
              <p>新仓预估费用：{{ warehousePreview.quote.total_cny===null?'未核实':'¥ '+warehousePreview.quote.total_cny }}；未知费用不会按零处理。</p>
              <p v-for="(segment,i) in warehousePreview.segments" :key="i">{{ segment.warehouse_name }} · {{ segment.carrier||'待确认' }} {{ segment.service||'' }}</p>
              <p v-if="warehousePreview.stock_warnings.length">库存提示 {{ warehousePreview.stock_warnings.length }} 项，仅供人工判断。</p>
              <p>点击通过审核后一次性应用新仓及审核结果，不触发实际发货。</p>
            </template>
            <button v-if="warehousePreviewError" type="button" class="erp-btn erp-btn-secondary" @click="onReviewWarehouseChange(warehouseChanges)">重新核算</button>
          </section>
          <details class="rounded border px-3 py-2 text-sm" data-testid="review-comparison-disclosure">
            <summary class="cursor-pointer text-gray-600">低成本方案参考</summary>
            <div class="mt-2 space-y-2">
              <div class="flex flex-wrap items-center justify-between gap-2"><span>审核原因：{{ reasons(opened) }} · 门槛 {{ usd(opened.review?.threshold_usd) }}</span><button type="button" class="erp-btn erp-btn-secondary" :disabled="comparing" @click="compare(opened)">刷新</button></div>
              <p>提交时所选方案预计费用：{{ usd(opened.review?.estimated_total_usd) }}</p>
              <p v-if="comparing">正在测算…</p>
              <p v-else-if="compareError" role="alert" class="text-red-700">{{ compareError }}</p>
              <div v-else-if="comparison" data-testid="cost-review-comparison" class="space-y-2">
                <p>实际选定方案实时完整估算：{{ usd(comparison.selected_estimated_usd) }}</p>
                <div v-for="alt in comparison.alternatives" :key="alt.plan_key" class="border-t pt-1">{{ alt.warehouses.join(' + ') }} · {{ usd(alt.estimated_usd) }}<strong v-if="alt.estimated_savings_usd!==null&&alt.estimated_savings_usd>0" class="ml-2 text-green-700">预计节省 {{ usd(alt.estimated_savings_usd) }}</strong></div>
                <p v-if="!comparison.alternatives.length">暂无完整可比报价</p>
                <p class="text-xs text-gray-500">未核实 {{ comparison.unverified_count }}；未测算 {{ comparison.unexamined_count }}。{{ comparison.message }}</p>
              </div>
              <p class="text-xs text-gray-500">各仓报价仅供渠道对比，不等于本次所选服务的实际费用。</p>
            </div>
          </details>
          <details class="rounded border px-3 py-2 text-sm" data-testid="review-actual-disclosure">
            <summary class="cursor-pointer text-gray-600">已核实费用（可选）</summary>
            <label class="mt-2 block">USD <input v-model="actual" aria-label="已核实费用 USD" type="number" min="0" step="0.01" class="ml-2 rounded border p-1"></label>
          </details>
          <label v-if="rejecting" class="mt-3 block text-sm">驳回原因（必填）<textarea v-model="note" data-testid="cost-review-note" maxlength="1000" class="mt-1 block w-full rounded border p-2" rows="2"/></label>
          <p v-if="feedback" role="alert" class="mt-2 text-sm text-red-700">{{ feedback }}</p>

        </section>
      </template>
      <template #review-footer>
            <button type="button" class="erp-btn erp-btn-secondary" :disabled="deciding" @click="closeReview">关闭</button>
            <button type="button" data-testid="cost-review-reject" class="erp-btn erp-btn-secondary" :disabled="deciding" @click="decide('reject')">{{ rejecting?'确认驳回':'驳回重新分仓' }}</button>
            <button type="button" data-testid="cost-review-approve" class="erp-btn erp-btn-primary" :disabled="deciding||refreshBusy||(warehouseChanges.length>0&&(warehousePreviewBusy||!warehousePreview))" @click="decide('approve')">{{ warehouseChanges.length?'改仓并通过审核':refreshEvidence?'确认原仓并通过':'通过审核' }}</button>
      </template>
    </FulfillmentAllocation>
  </AuthenticatedLayout>
</template>
