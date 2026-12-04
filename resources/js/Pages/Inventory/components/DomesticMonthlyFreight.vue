<script setup lang="ts">
import {computed, ref, watch, nextTick} from 'vue'
import {router,useForm} from '@inertiajs/vue3'
import HistoricalBillReview from './HistoricalBillReview.vue'
import WarehouseBillBatchImport from './WarehouseBillBatchImport.vue'
import GlobalGridTemplates from '../../../Components/DataGrid/GlobalGridTemplates.vue'
import type {ColDef} from 'ag-grid-community'
import type {TemplateRow} from '../../../Components/DataGrid/GridTemplateCell'
type Carrier={carrier:string;amount:string;row_count:number}
type Batch={id:number;month:string;filename:string;currency:string;amount:string;row_count:number;carriers:Carrier[]}
type Preview={batch_id:number;source_checksum:string;plan_checksum:string;apply_enabled?:boolean;shipping:{ready:number;review:number;skip:number;excluded:number}}
const props=defineProps<{warehousePath:string;warehouseName:string;bills:Batch[];preview:Preview|null;canManage:boolean;canReview:boolean}>()
const now=new Date();const current=now.getFullYear()+'-'+String(now.getMonth()+1).padStart(2,'0')
const month=ref(props.bills.map(b=>b.month).sort().at(-1)||current)
const months=computed(()=>[...new Set([...props.bills.map(b=>b.month),...Array.from({length:4},(_,i)=>{const d=new Date(now.getFullYear(),now.getMonth()-i,1);return d.getFullYear()+'-'+String(d.getMonth()+1).padStart(2,'0')})])].sort())
const selected=computed(()=>props.bills.filter(b=>b.month===month.value))
const label=(m:string)=>m.slice(0,4)+'年'+Number(m.slice(5))+'月'
const money=(n:number|string)=>'¥'+Number(n).toLocaleString('zh-CN',{minimumFractionDigits:2,maximumFractionDigits:2})
const total=computed(()=>selected.value.reduce((s,b)=>s+Number(b.amount),0))
const count=computed(()=>selected.value.reduce((s,b)=>s+b.row_count,0))
const carriers=computed(()=>{const map=new Map<string,{carrier:string;month:string;amount:number;row_count:number}>();for(const b of selected.value)for(const c of b.carriers){const r=map.get(c.carrier)||{carrier:c.carrier,month:label(month.value),amount:0,row_count:0};r.amount+=Number(c.amount);r.row_count+=c.row_count;map.set(c.carrier,r)}return [...map.values()].sort((a,b)=>['速达','纬狮','唐歌','佰事达'].indexOf(a.carrier)-['速达','纬狮','唐歌','佰事达'].indexOf(b.carrier))})
const columns:ColDef<TemplateRow>[]=[{field:'carrier',headerName:'物流商',flex:1,minWidth:130},{field:'month',headerName:'结算月份',minWidth:125},{field:'amount',headerName:'实际运费（CNY）',minWidth:150,valueFormatter:p=>money(Number(p.value)),type:'numericColumn'},{field:'row_count',headerName:'收费明细',minWidth:105},{colId:'status',headerName:'同步状态',minWidth:110},{colId:'action',headerName:'操作',minWidth:105}]
const dialog=ref<HTMLDialogElement|null>(null), mode=ref<'upload'|'review'|'sync'>('review'), carrier=ref(''), refreshKey=ref(0), imported=ref(false), dialogOpen=ref(false), childBusy=ref(false)
const verified=ref<Record<string,number[]>>({}), reviewed=computed(()=>verified.value[month.value]||[])
const confirmedAny=ref<Record<string,boolean>>({})
const record=(ids:number[])=>{verified.value[month.value]=[...new Set([...(verified.value[month.value]||[]),...ids])];confirmedAny.value[month.value]=true}
const bridgeForm=useForm({expected_source_checksum:'',expected_plan_checksum:''})
const previewForm=useForm({})
const busy=computed(()=>bridgeForm.processing||previewForm.processing||childBusy.value)
const bridgeError=computed(()=>String((bridgeForm.errors as Record<string,string>).reconciliation||(previewForm.errors as Record<string,string>).reconciliation||''))
const selectedPreview=computed(()=>props.preview&&selected.value.some(b=>b.id===props.preview?.batch_id)?props.preview:null)
const reviewTitle=computed(()=>mode.value==='upload'?'上传物流账单':mode.value==='sync'?'同步本月实际运费':carrier.value?carrier.value+' · 匹配明细':'本月匹配明细')
async function open(m:'upload'|'review'|'sync',c=''){mode.value=m;carrier.value=c;imported.value=false;refreshKey.value++;dialogOpen.value=true;await nextTick();dialog.value?.showModal()}
function close(){if(!busy.value){dialog.value?.close();dialogOpen.value=false}}
function onImport(){imported.value=true;router.reload({only:['domesticMonthlyBills','billReconciliationHistory','billReconciliationDashboard','costCenter'],onSuccess:()=>{const latest=props.bills.map(b=>b.month).sort().at(-1);if(!selected.value.length&&latest)month.value=latest}})}
function previewBatch(id:number){previewForm.post(props.warehousePath+'/costs/reconciliation/'+id+'/preview',{preserveScroll:true,preserveState:true})}
function confirmBatch(){const p=selectedPreview.value;if(!p)return;bridgeForm.expected_source_checksum=p.source_checksum;bridgeForm.expected_plan_checksum=p.plan_checksum;bridgeForm.post(props.warehousePath+'/costs/reconciliation/'+p.batch_id+'/apply',{preserveScroll:true,preserveState:true,onSuccess:()=>refreshKey.value++})}
watch(month,()=>{carrier.value='';refreshKey.value++})
const rowCarrier=(r:TemplateRow)=>String((r as unknown as Carrier).carrier)
</script>
<template>
<section class="monthly-freight">
 <div class="monthly-heading"><div><h3>月度物流账单</h3><p>按月上传结算账单，将实际运费同步至对应订单。</p></div><button v-if="canManage" type="button" class="mf-btn primary" @click="open('upload')">↑ 上传物流账单</button></div>
 <div class="mf-panel">
  <div class="mf-filters"><b>结算月份</b><div class="mf-months"><button v-for="m in months" :key="m" type="button" :class="{selected:month===m}" @click="month=m">{{label(m)}}</button></div><small>仓库：{{warehouseName}}</small></div>
  <div class="mf-stats"><div><span>账单总金额</span><strong>{{selected.length?money(total):'—'}}</strong><small>人民币 · 原始账单</small></div><div><span>账单明细</span><strong>{{selected.length?count:'—'}}</strong><small>物流收费记录</small></div><div><span>已同步订单</span><strong class="mf-green">{{confirmedAny[month]?reviewed.length:'—'}}</strong><small>{{confirmedAny[month]?'本次核对已确认数量':'核对后显示已确认数量'}}</small></div><div><span>本月同步状态</span><strong class="mf-status">{{!selected.length?'暂无账单':confirmedAny[month]?(reviewed.length?'部分费用已确认':'已核对，待同步'):'待核对'}}</strong><small>以实际入账结果为准</small></div></div>
  <div class="mf-section"><b>账单记录 <small v-if="carriers.length">· {{carriers.length}} 家物流商</small></b><small class="mf-filename">{{selected.map(b=>b.filename).join('、')}}</small></div>
  <GlobalGridTemplates v-if="carriers.length" namespace="grid.inventory.factory.monthly-freight.v1" title="账单记录" :rows="carriers" :columns="columns" row-identity-key="carrier" :required-column-ids="['carrier','amount','action']" :show-search="false" :page="{current_page:1,last_page:1,per_page:20,total:carriers.length}" cell-text-selection>
   <template #cell-status><span class="mf-pill">{{confirmedAny[month]?'查看核对结果':'待核对'}}</span></template>
   <template #cell-action="{row}"><button v-if="canReview" type="button" class="mf-link" @click="open('review',rowCarrier(row))">查看明细</button><span v-else>—</span></template>
  </GlobalGridTemplates>
  <div v-else class="mf-empty">本月暂无已导入账单。{{canManage?'请点击右上角「上传物流账单」。':''}}</div>
  <div v-if="selected.length" class="mf-total"><b>合计</b><strong>{{money(total)}}</strong></div>
  <div class="mf-footer"><span>{{selected.length?'核对账单后，同步本月可匹配的订单。':'等待上传本月账单。'}}</span><div><button class="mf-btn" type="button" :disabled="!selected.length||!canReview" @click="open('review')">查看匹配明细</button><button class="mf-btn primary" type="button" :disabled="!selected.length||!canReview" @click="open('sync')">↻ 同步实际运费至订单</button></div></div>
 </div>
 <div class="mf-workflow"><div><b>1</b><strong>上传账单</strong><span>原始 Excel</span></div><i>→</i><div><b>2</b><strong>核对匹配</strong><span>检查对应订单</span></div><i>→</i><div><b>3</b><strong>同步运费</strong><span>写入订单成本</span></div></div>
 <p class="mf-note">仅更新订单物流费用，不影响日常发货。无法匹配的费用保留待核对，不重复计费。</p>
 <dialog ref="dialog" class="mf-dialog" @cancel.prevent="close">
  <div class="mf-dialog-head"><div><h3>{{reviewTitle}}</h3><p>{{mode==='upload'?'选择物流商提供的原始 Excel 文件，核对后导入。':label(month)+' · 只同步已确认匹配的费用，不改变发货状态。'}}</p></div><button type="button" class="mf-link" :disabled="busy" @click="close">关闭</button></div>
  <template v-if="dialogOpen"><div v-if="mode==='upload'" class="mf-dialog-body"><WarehouseBillBatchImport v-if="canManage" :key="refreshKey" :warehouse-path="warehousePath" warehouse-code="FACTORY" expanded @busy="childBusy=$event" @imported="onImport"/><p v-if="imported" class="mf-success">账单已导入，请关闭窗口并选择相应结算月份。</p></div>
  <div v-else class="mf-dialog-body">
   <div v-if="mode==='sync'&&canManage" class="mf-bridge"><b>第一步：核对已有运单</b><p>按账单确认运单费用；完成后在下方同步订单成本。</p><div v-for="b in selected" :key="b.id" class="mf-batch"><span>{{b.filename||label(b.month)+' 国内物流账单'}}</span><button type="button" class="mf-btn" :disabled="busy" @click="previewBatch(b.id)">计算匹配预览</button></div><p v-if="bridgeError" role="alert" class="mf-error">核对未完成，请重新计算匹配预览。</p><div v-if="selectedPreview" class="mf-preview"><span>可确认 {{selectedPreview.shipping.ready}} 条 · 已确认 {{selectedPreview.shipping.skip}} 条 · 待核对 {{selectedPreview.shipping.review}} 条 · 独立费用 {{selectedPreview.shipping.excluded}} 条</span><button class="mf-btn primary" type="button" :disabled="busy||selectedPreview.apply_enabled===false||!selectedPreview.shipping.ready" @click="confirmBatch">确认运单费用</button><small v-if="selectedPreview.apply_enabled===false">正式核销授权未开启</small></div></div>
   <b v-if="mode==='sync'">第二步：同步订单实际运费</b>
   <HistoricalBillReview v-if="canReview" :key="month+'-'+carrier+'-'+refreshKey" :warehouse-path="warehousePath" warehouse-code="FACTORY" :month="month" :carrier="carrier" expanded auto-load :read-only="mode==='review'" @busy="childBusy=$event" @checked="record" @posted="record"/>
  </div>
  </template><div class="mf-dialog-foot"><button type="button" class="mf-btn" :disabled="busy" @click="close">返回月度账单</button><button v-if="mode==='review'&&canReview" class="mf-btn primary" type="button" :disabled="busy" @click="mode='sync';carrier='';refreshKey++">进入同步确认</button></div>
 </dialog>
</section>
</template>
<style scoped>
.monthly-freight{color:#202d29;display:grid;gap:12px}.monthly-heading{display:flex;justify-content:space-between;align-items:center;gap:14px}.monthly-heading h3,.mf-dialog-head h3{font-size:20px;line-height:1.3;margin:0 0 3px;font-weight:750}.monthly-heading p,.mf-dialog-head p,.mf-note,.mf-bridge p{margin:0;color:#728078;font-size:12px}.mf-btn{border:1px solid #d7e0da;background:white;color:#34453b;border-radius:7px;padding:8px 13px;font-weight:600;white-space:nowrap;cursor:pointer}.mf-btn.primary{background:#075c43;color:white;border-color:#075c43}.mf-btn:disabled,.mf-link:disabled{opacity:.45;cursor:not-allowed}.mf-panel :deep(.oms-grid.is-auto-height){height:auto;min-height:0}.mf-panel :deep(.ag-grid-scrolling-rows){min-height:0}.mf-panel{border:1px solid #e0e7e2;border-radius:10px;overflow:hidden;background:white}.mf-filters{display:flex;align-items:center;gap:10px;padding:12px 16px;border-bottom:1px solid #e5ebe7;flex-wrap:wrap}.mf-months{display:flex;gap:5px;flex-wrap:wrap}.mf-months button{background:transparent;border:1px solid transparent;color:#64756c;border-radius:6px;padding:6px 11px;cursor:pointer}.mf-months .selected{background:#e8f3ed;border-color:#cfe4d7;color:#075c43;font-weight:700}.mf-filters>small{margin-left:auto;color:#728078}.mf-stats{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));padding:16px 0;margin:0 16px;border-bottom:1px solid #e5ebe7}.mf-stats>div{padding:2px 16px;border-left:1px solid #e8eeea;display:grid;gap:5px}.mf-stats>div:first-child{padding-left:0;border:0}.mf-stats span,.mf-stats small{font-size:12px;color:#75837b}.mf-stats strong{font-size:25px;line-height:1.2;font-variant-numeric:tabular-nums}.mf-stats .mf-status{font-size:20px;color:#9a6719}.mf-green{color:#08734e}.mf-section{display:flex;justify-content:space-between;gap:12px;padding:13px 16px 8px}.mf-section small{font-size:12px;color:#75837b;font-weight:400}.mf-filename{overflow-wrap:anywhere;text-align:right}.mf-pill{display:inline-block;background:#fbf4e6;color:#946318;border-radius:5px;font-size:12px;padding:4px 8px}.mf-link{border:0;background:none;color:#076343;font-weight:650;cursor:pointer}.mf-empty{padding:44px;text-align:center;color:#77857d}.mf-total,.mf-footer{display:flex;justify-content:space-between;align-items:center;gap:10px;padding:12px 16px;border-top:1px solid #e5ebe7}.mf-total{background:#fafcfb}.mf-footer{background:#fcfdfc;color:#728078;font-size:12px;flex-wrap:wrap}.mf-footer>div{display:flex;gap:8px;flex-wrap:wrap}.mf-workflow{display:flex;align-items:center;gap:12px;border:1px solid #e2e9e4;background:white;border-radius:9px;padding:12px 16px}.mf-workflow>div{display:flex;flex:1;gap:8px;align-items:center;flex-wrap:wrap}.mf-workflow b{width:24px;height:24px;display:grid;place-items:center;border-radius:50%;background:#e6f1eb;color:#075c43}.mf-workflow span,.mf-workflow i{font-size:12px;color:#728078}.mf-dialog{width:min(1120px,calc(100vw - 36px));max-height:86vh;border:1px solid #e0e7e2;border-radius:12px;padding:0;background:white;color:#202d29;box-shadow:0 16px 80px #18271e30;overflow:auto}.mf-dialog::backdrop{background:#17241d55}.mf-dialog-head,.mf-dialog-foot{display:flex;justify-content:space-between;align-items:center;gap:12px;padding:16px 20px;border-bottom:1px solid #e5ebe7;background:white}.mf-dialog-head{position:sticky;top:0;z-index:3}.mf-dialog-foot{position:sticky;bottom:0;border-top:1px solid #e5ebe7;border-bottom:0;justify-content:flex-end;z-index:3}.mf-dialog-body{padding:16px 20px;display:grid;gap:12px}.mf-bridge{border:1px solid #e0e7e2;border-radius:8px;padding:12px;display:grid;gap:8px}.mf-batch,.mf-preview{display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap}.mf-preview{padding:10px;background:#f6faf7;border-radius:6px}.mf-success{color:#08734e}.mf-error{color:#b91c1c}.mf-dialog :deep(.cost-import-panel),.mf-dialog :deep(.batch-bill){margin:0;border:1px solid #e0e7e2;border-radius:8px}.mf-dialog :deep(.expanded-summary){font-size:14px;color:#202d29}.mf-dialog :deep(.historical-bill-toolbar){gap:8px}.mf-dialog :deep(.historical-bill-body){padding:10px}.mf-dialog :deep(.historical-bill-plan){overflow-wrap:anywhere}@media(max-width:760px){.mf-stats{grid-template-columns:1fr 1fr;gap:12px}.mf-stats>div:nth-child(3){border:0;padding-left:0}.mf-stats strong{font-size:21px}.mf-workflow{flex-direction:column;align-items:flex-start}.mf-workflow i{display:none}.mf-heading{flex-wrap:wrap}}
</style>
