<script setup lang="ts">
import { existingGridAction as historical, useGridActions } from '../../Components/DataGrid/useGridActions'
import { Head, Link, router } from '@inertiajs/vue3'
import { computed, defineAsyncComponent, ref, watch } from 'vue'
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
type Comparison={selected_estimated_usd:number|null;alternatives:Array<{plan_key:string;label:string;warehouses:string[];estimated_usd:number;estimated_savings_usd:number|null}>;unverified_count:number;unexamined_count:number;message:string}
const props=defineProps<{configuration:Settings;integrationReady:boolean;orderFields?:OrderFieldRegistryProjection|null;search?:string;pendingTotal?:number;returnedChildren?:number;reviews:{data:Row[];total:number;current_page:number;last_page:number;per_page:number}}>()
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
  warehouseChanges.value=changes;warehousePreview.value=null;warehousePreviewError.value='';warehousePreviewBusy.value=false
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
const batchResults=ref<{succeeded:number; failures:string[]}|null>(null)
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
async function requestDecision(row:Row,decision:'approve'|'reject'|'preview',reason:string,actualUsd:string|null=null,changes:WarehouseChange[]=[]){
  if(!row.review?.fingerprint)throw new Error('审核方案已变化，请刷新后重试')
  const response=await activity.request('/logistics/allocation-cost-review/'+row.order_id+'/decide',{
    method:'POST',credentials:'same-origin',headers:{Accept:'application/json','Content-Type':'application/json',...currentCsrfHeaders()},
    body:JSON.stringify({decision,...(decision==='reject'?{note:reason.trim()}:{}),fingerprint:row.review.fingerprint,actual_usd:actualUsd,...(decision!=='reject'&&changes.length?{warehouse_changes:changes}:{})}),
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
  batchBusy.value=true;batchResults.value=null
  const failedIds:number[]=[]
  const failures:string[]=[]
  let succeeded=0
  try{
    for(const row of pending){
      try{await requestDecision(row,decision,reason);succeeded++}
      catch(e){failedIds.push(row.id);failures.push((row.order_number||'订单 '+row.order_id)+'：'+(e instanceof Error?e.message:'审核结果未确认，请刷新核对'))}
    }
    selectedReviewIds.value=failedIds
    batchResults.value={succeeded,failures}
    if(!failures.length)publishGlobalFeedback({state:'SUCCESS',title:'分仓费用审核',message:'批量处理成功 '+succeeded+' 条'})
    router.reload({only:['reviews','pendingTotal','returnedChildren','orderFields'],onFinish:()=>{batchBusy.value=false}})
  }catch(e){batchBusy.value=false;feedback.value=e instanceof Error?e.message:'批量审核失败，请刷新核对'}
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
  void onReviewWarehouseChange([]);opened.value=row;note.value='';rejecting.value=false;actual.value='';feedback.value='';comparison.value=null;context.value=null;contextError.value=''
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
  if(deciding.value||!row?.review?.fingerprint||!context.value)return
  if(decision==='approve'&&warehouseChanges.value.length&&(warehousePreviewBusy.value||!warehousePreview.value))return
  if(decision==='reject'){
    if(!rejecting.value){rejecting.value=true;feedback.value='';return}
    if(!note.value.trim()){feedback.value='请填写驳回原因';return}
  }
  deciding.value=true;feedback.value=''
  try{
    const result=await requestDecision(row,decision,note.value,actual.value||null,decision==='approve'?warehouseChanges.value:[])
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
      <section v-if="batchResults" data-testid="cost-review-batch-result" class="rounded border p-2 text-sm" role="status">
        已处理成功 {{ batchResults.succeeded }} 条；失败或待核实 {{ batchResults.failures.length }} 条。
        <p v-for="(failure,i) in batchResults.failures" :key="i" class="text-red-700">{{ failure }}</p>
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
            <button type="button" data-testid="cost-review-approve" class="erp-btn erp-btn-primary" :disabled="deciding||(warehouseChanges.length>0&&(warehousePreviewBusy||!warehousePreview))" @click="decide('approve')">{{ warehouseChanges.length?'改仓并通过审核':'通过审核' }}</button>
      </template>
    </FulfillmentAllocation>
  </AuthenticatedLayout>
</template>
