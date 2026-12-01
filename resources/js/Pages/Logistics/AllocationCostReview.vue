<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3'
import { computed, defineAsyncComponent, ref, watch } from 'vue'
import type { ColDef } from 'ag-grid-community'
import AllocationViewTabs, {allocationTabQuery,type AllocationTab,type AllocationTabCounts} from '../../Components/Logistics/AllocationViewTabs.vue'
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue'
import FulfillmentAllocation from './FulfillmentAllocation.vue'
import GlobalGridCell from '../../Components/DataGrid/GlobalGridCell.vue'
import { gridColumn, type GridListRow } from '../../Components/DataGrid/useGlobalGridListAdapter'
import { currentCsrfHeaders } from '../../lib/csrfHeaders'
import { publishGlobalFeedback } from '../../lib/globalFeedback'
import { useWorkspaceActivity } from '../../lib/workspaceActivity'
const GlobalGrid=defineAsyncComponent(()=>import('../../Components/DataGrid/GlobalGrid.vue'))
const activity=useWorkspaceActivity()

type Settings = {enabled:boolean; threshold_usd:number; revision:number}
type Group={warehouse_name:string;status:string;amount_cny:number|null;carrier?:string|null;service?:string|null}
type Cost = {total_cny:number|null;known_subtotal_cny:number|null;groups?:Group[]}
type Review = {fingerprint:string;reasons:string[];estimated_total_usd:number|null;threshold_usd:number}
type Row = {id:number;order_id:number;order_number:string|null;parent_order_id?:number|null;decision_source?:string;submitter:string|null;submitted_at:string|null;review:Review|null;cost:Cost|null}
type Comparison={selected_estimated_usd:number|null;alternatives:Array<{plan_key:string;label:string;warehouses:string[];estimated_usd:number;estimated_savings_usd:number|null}>;unverified_count:number;unexamined_count:number;message:string}
const props=defineProps<{configuration:Settings;integrationReady:boolean;search?:string;pendingTotal?:number;navigationCounts?:AllocationTabCounts;returnedChildren?:number;reviews:{data:Row[];total:number;current_page:number;last_page:number;per_page:number}}>()
const configuration=ref({...props.configuration})
watch(()=>props.configuration, value=>{configuration.value={...value}})
const saving=ref(false)
const feedback=ref('')
const opened=ref<Row|null>(null)
const note=ref('')
const actual=ref('')
const deciding=ref(false)
type AllocationProps=InstanceType<typeof FulfillmentAllocation>['$props']
type ReviewContext={order:AllocationProps['orders']['data'][number];warehouses:AllocationProps['warehouses'];carrierOptions:AllocationProps['carrierOptions']}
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
  id:row.id,order_number:row.order_number||String(row.order_id),submitter:row.submitter||'未确认',
  submitted_at:row.submitted_at??'',estimated_usd:row.review?.estimated_total_usd??null,
  reasons:reasons(row),warehouse:row.cost?.groups?.map(g=>g.warehouse_name).join(' + ')||'未知',
  known_subtotal:row.cost?.known_subtotal_cny??null,kind:row.decision_source==='child_reallocation'?'子单变更':row.decision_source==='automatic'?'自动分仓':'人工提交',
  order_url:'/customers/orders/'+(row.parent_order_id||row.order_id),
})))
const columns:ColDef<GridListRow>[]=[
  gridColumn({colId:'order_number',field:'order_number',headerName:'订单',width:160,pinned:'left',cellRenderer:GlobalGridCell,cellRendererParams:{mode:'link',hrefFor:(r:GridListRow)=>r.order_url}}),
  gridColumn({field:'warehouse',headerName:'当前方案',width:180}),
  gridColumn({field:'estimated_usd',headerName:'预计 USD',width:120,valueFormatter:p=>usd(p.value)}),
  gridColumn({field:'known_subtotal',headerName:'已知小计 CNY',width:140,valueFormatter:p=>cny(p.value)}),
  gridColumn({field:'reasons',headerName:'审核原因',width:240}),
  gridColumn({field:'kind',headerName:'来源',width:115}),
  gridColumn({field:'submitter',headerName:'提交人',width:130}),
  gridColumn({field:'submitted_at',headerName:'提交时间（北京时间）',width:195}),
  gridColumn({colId:'actions',headerName:'操作',width:110,pinned:'right',cellRenderer:GlobalGridCell,cellRendererParams:{mode:'actions',actionsFor:(r:GridListRow)=>[{label:'审核',onClick:()=>openReview(Number(r.id))}]}}),
]
function selectAllocationTab(tab:AllocationTab){
  if(tab==='review')return
  router.get('/logistics/wait-stock',allocationTabQuery(tab))
}
function navigate(page=1,perPage=props.reviews.per_page,search=props.search??''){
  router.get('/logistics/allocation-cost-review',{page,per_page:perPage,search},{preserveState:true,preserveScroll:true,replace:true})
}
function openReview(id:number){
  const row=props.reviews.data.find(r=>r.id===id)
  if(!row)return
  opened.value=row;note.value='';actual.value='';feedback.value='';comparison.value=null;context.value=null;contextError.value=''
  void loadContext(row)
  void compare(row)
}
function closeReview(){
  if(deciding.value)return
  opened.value=null;compareSequence++;contextSequence++;comparing.value=false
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
  if(!note.value.trim()){feedback.value='请填写审核原因';return}
  deciding.value=true;feedback.value=''
  try{
    const response=await activity.request('/logistics/allocation-cost-review/'+row.order_id+'/decide',{
      method:'POST',credentials:'same-origin',headers:{Accept:'application/json','Content-Type':'application/json',...currentCsrfHeaders()},
      body:JSON.stringify({decision,note:note.value,fingerprint:row.review.fingerprint,actual_usd:actual.value||null}),
    })
    const result=await response.json()
    if(!response.ok)throw new Error(Object.values(result.errors??{}).flat().join('；')||result.message||'审核失败')
    const message=decision==='approve'?'审核通过，进入原有物流流程':result.status==='cost_review_child_returned'?'子单驳回，原仓继续暂停发货，请重新提交':'已驳回，请运营重新分仓'
    publishGlobalFeedback({state:'SUCCESS',title:'分仓费用审核',message})
    opened.value=null;compareSequence++;contextSequence++
    router.reload({only:['reviews','pendingTotal','returnedChildren','navigationCounts']})
  }catch(e){feedback.value=e instanceof Error?e.message:'审核失败'}
  finally{deciding.value=false}
}
async function save(){
  if(saving.value)return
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
    router.reload({only:['configuration','reviews','pendingTotal','returnedChildren','navigationCounts']})
  }catch(e){feedback.value=e instanceof Error?e.message:'设置保存失败'}
  finally{saving.value=false}
}
</script>

<template>
  <Head title="分仓费用审核 · BYL ERP"/>
  <AuthenticatedLayout title="分仓费用审核" :breadcrumbs="['BYL ERP','物流','分仓费用审核']">
    <section class="allocation-review-page" data-testid="allocation-cost-review">
      <header class="allocation-review-heading">
        <div class="allocation-review-title"><h1>待分仓</h1><span class="allocation-review-version">V1.2.1</span></div>
        <div class="allocation-review-settings">
          <label class="flex items-center gap-1 text-sm"><input v-model="configuration.enabled" data-testid="cost-review-enabled" type="checkbox" :disabled="saving||(!integrationReady&&!configuration.enabled)">启用审核</label>
          <label class="flex items-center gap-1 text-sm">阈值 USD <input v-model.number="configuration.threshold_usd" data-testid="cost-review-threshold" type="number" min="0" max="999999" step="0.01" class="w-24 rounded border p-1"></label>
          <button type="button" class="erp-btn erp-btn-primary" data-testid="cost-review-save" :disabled="saving" @click="save">保存</button>
        </div>
      </header>
      <AllocationViewTabs :active="props.configuration.enabled?'review':null"
        :counts="{...navigationCounts,review:pendingTotal??reviews.total}" :show-review="props.configuration.enabled" @select="selectAllocationTab"/>
      <p v-if="feedback&&!opened" role="alert" class="text-sm text-red-700">{{ feedback }}</p>
      <GlobalGrid namespace="grid.logistics.allocation-cost-review.v1" title="分仓费用审核" :rows="rows" :columns="columns"
        :required-column-ids="['order_number','estimated_usd','actions']" :page="reviews" :search="search??''"
        search-placeholder="搜索全部订单号..." :enable-selection="false"
        @search-change="navigate(1,reviews.per_page,$event)" @page-change="navigate($event)"
        @page-size-change="$event!=='all'&&navigate(1,$event)"/>
      <p v-if="returnedChildren" class="text-xs text-amber-700">驳回后仍暂停发货的子单：{{ returnedChildren }}，请运营在原订单履约发货重新提交。</p>
      <p v-if="!integrationReady" class="text-xs text-gray-500">全链路验收前禁止在正式环境开启。</p>
      <p class="text-xs text-gray-500">未知费用不能作为零成本；预估费用不是实际账单。仓库建议、库存待核实、人工处理、礼品待确认的数量按待分仓当前页计算。</p>
    </section>
    <Teleport v-if="opened&&!context" to="body">
      <div class="fixed inset-0 z-[100] flex items-center justify-center bg-black/40 p-4" @click.self="closeReview">
        <section role="dialog" class="rounded bg-white p-5 text-gray-800">
          <p v-if="contextError" role="alert">{{ contextError }}</p><p v-else role="status">正在读取完整履约方案…</p>
          <button class="erp-btn erp-btn-secondary" type="button" @click="closeReview">关闭</button>
        </section>
      </div>
    </Teleport>
    <FulfillmentAllocation v-if="opened&&context" :key="opened.id" review-mode :review-busy="deciding" :review-rate-url="'/logistics/allocation-cost-review/'+opened.order_id+'/rate-preview?fingerprint='+encodeURIComponent(opened.review?.fingerprint??'')"
      :orders="{data:[context.order],current_page:1,last_page:1,per_page:1,total:1}"
      :warehouses="context.warehouses" :carrier-options="context.carrierOptions" :pending-total="1"
      :rejection-count="0" rejection-notice-version="" :rejection-filter="false" :can-operate="false" @review-close="closeReview">
      <template #review-actions>
        <section class="mx-4 my-2 rounded border p-3">
          <h3 class="mb-2 font-semibold">分仓费用审核 · {{ reasons(opened) }}（门槛 {{ usd(opened.review?.threshold_usd) }}）</h3>
          <div class="grid gap-3 md:grid-cols-2">
            <div class="rounded border p-3">
              <p class="text-sm text-gray-600">提交时预计费用</p><strong class="text-xl">{{ usd(opened.review?.estimated_total_usd) }}</strong>
              <div v-for="(group,i) in opened.cost?.groups??[]" :key="i" class="mt-2 border-t pt-2 text-sm">{{ group.warehouse_name }} · {{ cny(group.amount_cny) }}<div class="text-xs text-gray-500">{{ group.carrier||'待选物流商' }} {{ group.service||'' }} · {{ group.status==='estimated'?'完整估算':'费用不完整' }}</div></div>
            </div>
            <div class="rounded border p-3">
              <div class="flex items-center justify-between"><strong class="text-sm">可行低成本方案</strong><button type="button" class="erp-btn erp-btn-secondary" :disabled="comparing" @click="compare(opened)">刷新</button></div>
              <p v-if="comparing" class="text-sm">正在测算…</p>
              <p v-else-if="compareError" role="alert" class="text-sm text-red-700">{{ compareError }}</p>
              <div v-else-if="comparison" data-testid="cost-review-comparison" class="space-y-2 text-sm">
                <p>当前实时估算：{{ usd(comparison.selected_estimated_usd) }}</p>
                <div v-for="alt in comparison.alternatives" :key="alt.plan_key" class="border-t pt-1">{{ alt.warehouses.join(' + ') }} · {{ usd(alt.estimated_usd) }}<strong v-if="alt.estimated_savings_usd!==null&&alt.estimated_savings_usd>0" class="ml-2 text-green-700">预计节省 {{ usd(alt.estimated_savings_usd) }}</strong></div>
                <p v-if="!comparison.alternatives.length">暂无完整可比报价</p>
                <p class="text-xs text-gray-500">未核实 {{ comparison.unverified_count }}；未测算 {{ comparison.unexamined_count }}。{{ comparison.message }}</p>
              </div>
            </div>
          </div>
          <label class="mt-3 block text-sm">审核原因（必填）<textarea v-model="note" data-testid="cost-review-note" maxlength="1000" class="mt-1 block w-full rounded border p-2" rows="2"/></label>
          <label class="mt-2 block text-sm">已核实费用 USD（可选）<input v-model="actual" type="number" min="0" step="0.01" class="ml-2 rounded border p-1"></label>
          <p v-if="feedback" role="alert" class="mt-2 text-sm text-red-700">{{ feedback }}</p>

        </section>
      </template>
      <template #review-footer>
            <button type="button" class="erp-btn erp-btn-secondary" :disabled="deciding" @click="closeReview">关闭</button>
            <button type="button" data-testid="cost-review-reject" class="erp-btn erp-btn-secondary" :disabled="deciding" @click="decide('reject')">驳回重新分仓</button>
            <button type="button" data-testid="cost-review-approve" class="erp-btn erp-btn-primary" :disabled="deciding" @click="decide('approve')">通过审核</button>
      </template>
    </FulfillmentAllocation>
  </AuthenticatedLayout>
</template>

<style scoped>
.allocation-review-page{display:grid;gap:8px;padding:12px 16px 20px;color:#172033;min-width:0}
.allocation-review-heading{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap}
.allocation-review-title{display:flex;align-items:center;gap:9px}.allocation-review-title h1{margin:0;font-size:22px;color:#111827}.allocation-review-version{padding:3px 7px;border-radius:5px;background:#dbeafe;color:#1d4ed8;font-weight:800;font-size:11px}
.allocation-review-settings{display:flex;align-items:center;gap:10px;margin-left:auto;flex-wrap:wrap}
</style>
