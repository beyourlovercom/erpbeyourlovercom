<script setup lang="ts">
import axios from 'axios'
import { computed, ref, onMounted, watch } from 'vue'
import type { ColDef } from 'ag-grid-community'
import GlobalGridTemplates from '../../../Components/DataGrid/GlobalGridTemplates.vue'
import type { TemplateRow } from '../../../Components/DataGrid/GridTemplateCell'
type Leg={carriers?:string[];tracking:string;invoice:string;currency:string;shipping:string;handling:string;other?:string;known_charge_total:string;fee_categories:string[];match_status:string;reason:string}
type BillRow={id:string;order_id:number|null;order_number:string;evidence_key:string;match_status:string;reason:string;accounting_scope:string;packages:number;invoice:string;native_total:string;order_currency:string|null;eligible_for_preview:boolean;legs:Leg[]}
type Candidate={cost_type:string;amount?:string;currency?:string;source_amount?:string;source_currency?:string;materialization_status:string;blocker?:string;posting_fx?:{source_to_transaction_rate:string;source_exchange_rate_date:string;source_exchange_rate_source:string}}
type Plan={order_id:number;order_number:string;evidence_key:string;plan_checksum:string|null;blocker:string|null;packages:number;candidates:Candidate[];can_apply:boolean}
type Result={order_id:number;status:string;reason?:string;applied_count?:number;blocked_count?:number}
const props=defineProps<{warehousePath:string;warehouseCode:string;month?:string;carrier?:string;expanded?:boolean;autoLoad?:boolean;readOnly?:boolean}>()
const emit=defineEmits<{checked:[number[]];posted:[number[]];busy:[boolean]}>()
const base=computed(()=>props.warehousePath+'/costs/historical-review')
const rows=ref<BillRow[]>([]), selected=ref<string[]>([]), plans=ref<Plan[]>([]), results=ref<Result[]>([])
const loaded=ref(false), busy=ref(false), enabled=ref(false), accepted=ref(false), error=ref('')
watch(busy,v=>emit('busy',v))
const detail=ref<BillRow|null>(null), scope=ref('all'), settled=ref<number[]>([])
const reasonLabels:Record<string,string>={
 unique_order_reference_no_shipment:'唯一订单匹配，无物流记录',tracking_and_warehouse_match:'运单与仓库一致（走原核销流程）',
 order_reference_missing_or_unmatched:'订单编号未匹配',existing_shipment_without_matching_tracking:'已有物流记录，但运单不同',
 fulfillment_family_scope_unverified:'拆单或补发归属待核对',ambiguous_identity:'编号或运单不唯一',warehouse_mismatch:'仓库不一致',
 reference_tracking_conflict:'订单与运单冲突',routing_warehouse_conflict:'分仓记录冲突',bill_charge_scope_unverified:'费用明细范围待核对',
 invoice_source_conflict:'相同账单编号来源不同',multiple_bill_groups_same_tracking:'跨账单重复运单',prior_bill_tracking_conflict:'已有其他账单记录同运单',
 tracking_missing:'缺物流单号',order_deleted_or_missing:'订单已删除或不存在',
 historical_bill_fx_review_required:'汇率快照缺失或过期，请核对 ERP 汇率',
 historical_bill_domestic_shipment_scope_unverified:'先确认本批全部运单核销及费用归属',
 historical_bill_existing_fx_snapshot_review_required:'已有汇率快照，需核对后处理',
 multiple_order_bill_groups_require_review:'多个费用组存在范围或仓库差异',stronger_or_different_existing_fact:'已有人工确认或实际费用，请核对',
 historical_order_evidence_unverified:'订单费用归属未确认',existing_order_financials_required:'缺少财务记录',
 historical_bill_preflight_mismatch_or_not_applicable:'预览已变化或无可入账费用',historical_bill_production_apply_disabled:'正式核销授权未开启',
 historical_bill_selection_scope_mismatch:'所选订单与仓库或费用证据不一致',historical_bill_apply_failed:'本订单核销失败，请重新预览'
}
const reason=(v?:string|null)=>v?(reasonLabels[v]||'待人工核对'):'—'
const status=(r:BillRow)=>props.month&&!r.legs.every(monthMatches)?'跨月费用 · 待核对':props.month&&r.order_id!==null&&settled.value.includes(r.order_id)?'已同步':r.accounting_scope==='historical_or_collaboration'?'合作/历史费用（独立展示）':({order_only:'订单级匹配',shipment_match:r.eligible_for_preview?'运单已核销，可同步成本':'运单匹配',review:'待复核',unmatched:'未匹配'}[r.match_status]||r.match_status)
const monthMatches=(leg:Leg)=>!props.month||leg.invoice==='settlement:B007:domestic-parcel:'+props.month
const monthlyRows=computed(()=>rows.value.filter(r=>r.legs.some(l=>monthMatches(l)&&(!props.carrier||l.carriers?.includes(props.carrier)))).map(r=>({
 ...r,eligible_for_preview:r.eligible_for_preview&&r.legs.every(monthMatches)&&!props.carrier
})))
const displayRows=computed(()=>monthlyRows.value.filter(r=>scope.value==='all'||(scope.value==='collaboration'?r.accounting_scope==='historical_or_collaboration':scope.value==='eligible'?r.eligible_for_preview:!r.eligible_for_preview)))
const cols:ColDef<TemplateRow>[]=[
 {colId:'choose',headerName:'选择',width:68,sortable:false,filter:false},
 {field:'order_number',headerName:'订单号',width:164},{field:'invoice',headerName:'账单月份 / 编号',width:180,valueFormatter:p=>props.month?String(p.value||'').replaceAll('settlement:B007:domestic-parcel:',''):String(p.value||'')},{field:'packages',headerName:'包裹',width:80},
 {field:'native_total',headerName:'原币已知费用',width:140},{field:'order_currency',headerName:'订单币种',width:100},
 {colId:'status',headerName:'匹配状态',width:200},{colId:'reason',headerName:'原因',width:240},{colId:'details',headerName:'费用明细',width:100}
]
const asBill=(r:TemplateRow)=>r as unknown as BillRow
const eligibleVisible=computed(()=>displayRows.value.filter(r=>r.eligible_for_preview&&!(props.month&&r.order_id!==null&&settled.value.includes(r.order_id))).map(r=>r.id))
const resetPlan=()=>{plans.value=[];accepted.value=false;results.value=[]}
function toggle(r:BillRow,checked:boolean){if(props.readOnly||busy.value||!r.eligible_for_preview)return;resetPlan();selected.value=checked?[...selected.value.filter(k=>k!==r.id),...(selected.value.length<100?[r.id]:[])]:selected.value.filter(k=>k!==r.id)}
function chooseVisible(){if(props.readOnly)return;resetPlan();selected.value=eligibleVisible.value.slice(0,100)}
function message(e:unknown){if(axios.isAxiosError(e)){const d=e.response?.data;return [d?.message||'操作失败，请重新预览。',d?.code?reason(d.code):''].filter(Boolean).join(' · ')}return '操作失败，请重试。'}
async function load(){busy.value=true;error.value='';resetPlan();selected.value=[];try{const {data}=await axios.get(base.value);rows.value=data.rows;enabled.value=data.production_apply_enabled;loaded.value=true}catch(e){error.value=message(e)}finally{busy.value=false}}
async function preview(){if(props.readOnly)return;busy.value=true;error.value='';resetPlan();try{const items=monthlyRows.value.filter(r=>r.eligible_for_preview&&selected.value.includes(r.id)).map(r=>({order_id:r.order_id,evidence_key:r.evidence_key}));const {data}=await axios.post(base.value+'/preview',{selected:items});plans.value=data.rows;enabled.value=data.production_apply_enabled;const ids=plans.value.filter(p=>p.candidates.some(c=>c.cost_type==='last_mile_cost'&&c.materialization_status==='noop')).map(p=>p.order_id);settled.value=[...new Set([...settled.value,...ids])];emit('checked',ids)}catch(e){error.value=message(e)}finally{busy.value=false}}
const applyPlans=computed(()=>plans.value.filter(r=>r.can_apply&&r.plan_checksum))
async function apply(){if(props.readOnly||!accepted.value||!enabled.value||!applyPlans.value.length)return;busy.value=true;error.value='';try{const {data}=await axios.post(base.value+'/apply',{selected:applyPlans.value.map(r=>({order_id:r.order_id,evidence_key:r.evidence_key,plan_checksum:r.plan_checksum})),confirm_complete_fee_scope:true});results.value=data.rows;const ids=results.value.filter(r=>r.status==='applied').map(r=>r.order_id);settled.value=[...new Set([...settled.value,...ids])];emit('posted',ids);plans.value=[];accepted.value=false;selected.value=[]}catch(e){error.value=message(e)}finally{busy.value=false}}
onMounted(()=>{if(props.autoLoad)void load()})
</script>
<template>
 <details class="cost-import-panel" :open="expanded||undefined">
  <summary v-if="!expanded"><div><strong>历史订单实际费用 · 批量核对</strong><small>已导入账单 → 订单匹配 → 按完整费用范围确认</small></div><span>展开</span></summary><summary v-else class="expanded-summary">本月订单匹配明细</summary>
  <div class="historical-bill-body">
   <p v-if="carrier" class="review-note">物流商明细仅供核对；同步请返回本月全部账单，避免遗漏同一订单的其他包裹。</p>
   <div class="historical-bill-toolbar">
    <button type="button" class="button ghost" :disabled="busy" @click="load">{{loaded?'刷新账单匹配':'读取已导入账单'}}</button>
    <template v-if="loaded"><select v-model="scope"><option value="all">全部费用</option><option value="eligible">可生成核销预览</option><option value="review">待核对 / 原核销路径</option><option value="collaboration">合作及历史订单</option></select><span>{{displayRows.length}} 组<span v-if="!readOnly"> · 已选 {{selected.length}} / 100</span></span><template v-if="!readOnly"><button type="button" class="button ghost" :disabled="busy||!eligibleVisible.length" @click="chooseVisible">选中当前前100组</button><button type="button" class="button primary" :disabled="busy||!selected.length" @click="preview">批量核销预览</button></template></template>
   </div>
   <p v-if="error" role="alert" class="import-error">{{error}}</p>
   <GlobalGridTemplates v-if="loaded" :namespace="'grid.inventory.warehouse.historical-bill.v1.'+warehouseCode.toLowerCase()" title="历史订单账单证据" :rows="displayRows" :columns="cols" :required-column-ids="['choose','order_number','status','details']" row-identity-key="id" cell-text-selection>
    <template #cell-choose="{row}"><input type="checkbox" :aria-label="'选择 '+asBill(row).order_number" :checked="selected.includes(asBill(row).id)" :disabled="readOnly||busy||!asBill(row).eligible_for_preview||(!!month&&asBill(row).order_id!==null&&settled.includes(asBill(row).order_id!))||(!selected.includes(asBill(row).id)&&selected.length>=100)" @change="toggle(asBill(row),($event.target as HTMLInputElement).checked)"></template>
    <template #cell-status="{row}">{{status(asBill(row))}}</template>
    <template #cell-reason="{row}">{{reason(asBill(row).reason)}}</template>
    <template #cell-details="{row}"><button class="text-button" type="button" @click="detail=asBill(row)">查看</button></template>
   </GlobalGridTemplates>
   <div v-if="detail" class="historical-bill-detail"><div class="historical-bill-toolbar"><strong>{{detail.order_number}} · {{status(detail)}}</strong><button class="text-button" type="button" @click="detail=null">关闭</button></div><div v-for="(leg,i) in detail.legs" :key="i">{{month?leg.invoice.replace('settlement:B007:domestic-parcel:',''):leg.invoice}} · {{leg.tracking||'无运单'}} · 运费 {{leg.currency}} {{leg.shipping}} · 操作费 {{leg.fee_categories.includes('parcel_outbound')?leg.handling:'未列明'}} · 其他费用 {{leg.other||'0.0000'}} · 已知合计 {{leg.known_charge_total}}</div><small>只展示来源账单费用；合作履约不计入客户销售利润。</small></div>
   <div v-if="!readOnly&&plans.length" class="historical-bill-detail">
    <strong>本次核销预览：{{plans.length}} 个订单，{{applyPlans.length}} 个可处理</strong>
    <div v-for="p in plans" :key="p.order_id" class="historical-bill-plan"><b>{{p.order_number}}</b> · {{p.packages}} 个包裹 <span v-if="p.blocker">{{reason(p.blocker)}}</span><div v-for="c in p.candidates" :key="c.cost_type">{{c.cost_type==='last_mile_cost'?'实际运费':'实际操作费'}}：{{c.source_currency}} {{c.source_amount}} → {{c.currency}} {{c.amount}} · {{c.materialization_status==='apply'?'可入账':c.materialization_status==='noop'?'已入账':reason(c.blocker)}}<small v-if="c.posting_fx"> · ERP 汇率 {{c.posting_fx.source_to_transaction_rate}} / {{c.posting_fx.source_exchange_rate_date}}（入账快照）</small></div></div>
    <label><input v-model="accepted" type="checkbox"> 已核对所选订单的全部运输费用范围、包裹及汇率；不把未列明费用视为零。</label>
    <button type="button" class="button primary" :disabled="busy||!enabled||!accepted||!applyPlans.length" @click="apply">确认批量入账（{{applyPlans.length}}）</button>
    <small v-if="!enabled">正式核销授权未开启，可继续预览，不会写入财务。</small>
   </div>
   <div v-if="results.length" class="historical-bill-detail" role="status"><strong>执行结果：{{results.length}} 个订单</strong><div v-for="r in results" :key="r.order_id">ERP #{{r.order_id}} · {{({applied:'已入账',applied_with_review:'部分入账 / 需复核',noop:'无须重复入账',review:'待复核'} as Record<string,string>)[r.status]||r.status}} · {{r.reason?reason(r.reason):'入账 '+(r.applied_count||0)+' 项 / 待核 '+(r.blocked_count||0)+' 项'}}</div></div>
   <small>此处不会创建物流记录、改变发货状态或覆盖已有人工确认费用。国内已核销运单可在此同步实际运费；其他仓库运单仍使用原核销入口。</small>
  </div>
 </details>
</template>
<style scoped>
.expanded-summary{list-style:none;pointer-events:none;font-weight:650;padding:8px 12px}.expanded-summary::-webkit-details-marker{display:none}.review-note{margin:0;color:#64748b;font-size:12px}
.historical-bill-body{display:grid;gap:8px;padding:8px 12px}.historical-bill-toolbar{display:flex;align-items:center;flex-wrap:wrap;gap:8px}.historical-bill-toolbar select{padding:4px 8px;border:1px solid #cbd5e1;border-radius:4px}.historical-bill-detail{padding:8px;border:1px solid #dce3ec;border-radius:6px;display:grid;gap:5px;max-height:440px;overflow:auto}.historical-bill-plan{border-bottom:1px solid #e2e8f0;padding:4px 0}.historical-bill-detail small,.historical-bill-body>small{color:#64748b}.import-error{color:#b91c1c}
</style>
