<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3'
import { computed, nextTick, ref } from 'vue'
import type { ColDef } from 'ag-grid-community'
import GlobalGridTemplates from '../../Components/DataGrid/GlobalGridTemplates.vue'
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue'
import { pilotPageLayout } from '../../lib/workspaceKeepAlivePilot'
import type { TemplateRow } from '../../Components/DataGrid/GridTemplateCell'
const PageLayout=pilotPageLayout(AuthenticatedLayout)
type State='needs_action'|'following'|'healthy_transit'|'resolved'|'paused'|'all'
type Batch={id:string;reference:string;kind:string;quantity:number;uncertain_quantity:number;expected_sellable_on:string|null}
type Forecast={data_valid:boolean;available:number|null;daily_demand:number;days_of_cover:number|null;has_gap:boolean;gap_days:number;shortfall_qty:number;first_gap_on:string|null;forecast_through:string;as_of:string;unknown_eta_qty:number;batches:Record<string,Batch>;review_on?:string|null;demand_basis?:string;factory_demand?:number;factory_sales_90d?:number;factory_demand_manual?:boolean}
type Row={id:number;warehouse_id:number;warehouse_name:string;sku:string;name:string;state:State;reason:string|null;revision:number;current:Forecast;accepted:Forecast|null;plan:string|null;note:string|null;accepted_at:string|null}
const props=defineProps<{recent:{id:number;sku:string;warehouse_name:string;action:string;state:State|null;reason:string|null;created_at:string}[];counts:Record<string,number>;page:{data:Row[];current_page:number;last_page:number;per_page:number;total:number};warehouses:{id:number;name:string}[];filters:{warehouse_id:number|null;state:State;q:string;per_page:number};canOperate:boolean;canConfigure:boolean;embedded?:boolean}>()
const tabs:{id:State;label:string;summary:string}[]=[
{id:'needs_action',label:'需要我处理',summary:'新风险或关键变化'},
{id:'following',label:'已处理 / 跟进中',summary:'保留风险，不重复催办'},
{id:'healthy_transit',label:'正常补货在途',summary:'预计可衔接'},
{id:'resolved',label:'已解除',summary:'已无当前断档风险'},
]
const plans:Record<string,string>={wait:'接受断货，等待上架',factory_direct:'中国工厂临时直发',transfer:'其他海外仓调拨',air:'加急空运补货'}
const reasons:Record<string,string>={multi_sku_excluded:'组合 SKU 不参与备货，已暂停监控',scope_paused:'已暂停监控，保留最后风险快照',scope_resumed:'恢复监控后仍需处理',new_risk:'首次发现断档风险',eta_delayed:'上架日期累计延误',eta_lost:'预计上架日期丢失',supply_missing:'补货批次缺失或取消',supply_reduced:'补货数量减少',shortfall_increased:'缺货量显著扩大',gap_earlier:'预计断货提前',scheduled_review:'计划复核到期',putaway_overdue:'预计上架逾期',data_unverified:'库存数据待核对',unexpected_stockout:'提前实际缺货'}
const selected=ref<Row|null>(null), dialog=ref<HTMLDialogElement|null>(null), rules=ref(false)
const search=ref(props.filters.q), warehouse=ref(props.filters.warehouse_id)
const refreshForm=useForm({warehouse_id:props.filters.warehouse_id})
const decision=useForm({revision:0,plan:'wait',note:'',review_on:'',acknowledged:false})
const eta=useForm({warehouse_id:0,source_key:'',expected_sellable_on:''})
const selectState=(state:State,page=1,perPage=props.filters.per_page)=>router.get(props.embedded?'/inventory/products':'/inventory/restock-gaps',{...(props.embedded?{view:'alerts'}:{}),state,warehouse_id:warehouse.value||undefined,q:search.value||undefined,page,per_page:perPage},{preserveState:true,preserveScroll:true,replace:true})
const refresh=()=>{refreshForm.warehouse_id=warehouse.value;refreshForm.post('/inventory/restock-gaps/refresh',{preserveScroll:true})}
const count=(state:State)=>Number(props.counts[state]||0)
const risk=(r:Row)=>!r.current.data_valid?'库存待核对':r.current.has_gap?(r.current.available===0?'已缺货':'预计断货'):'库存可衔接'
const batchList=(r:Row)=>Object.values(r.current.batches||{}).filter(b=>b.quantity>0)
const nextEta=(r:Row)=>batchList(r).map(b=>b.expected_sellable_on).filter((d):d is string=>!!d).sort()[0]||null
const qty=(r:Row)=>batchList(r).reduce((sum,b)=>sum+b.quantity,0)
const stateLabel=(r:Row)=>r.state==='paused'?'已暂停监控':tabs.find(t=>t.id===r.state)?.label||r.state
const gridRows=computed<TemplateRow[]>(()=>props.page.data.map(r=>({...r,risk_label:risk(r),availability:r.current.data_valid?`${r.current.available} / ${r.current.daily_demand}`:'待核对',gap_label:r.current.data_valid?`${r.current.gap_days} 天 / ${r.current.shortfall_qty} 件`:'—',supply_label:r.current.demand_basis==='factory_two_month'?'工厂两月需求 '+r.current.factory_demand+' 件':`${qty(r)} 件 · ${nextEta(r)||'日期待确认'}`,status_label:stateLabel(r),review_label:r.accepted?.review_on||'—'})))
const columns:ColDef<TemplateRow>[]=[
 {field:'sku',headerName:'SKU',width:155,pinned:'left',lockPinned:true,lockVisible:true,sortable:false},
 {field:'warehouse_name',headerName:'仓库',width:125,sortable:false},
 {field:'name',headerName:'产品',width:185,sortable:false},
 {field:'risk_label',headerName:'库存风险',width:120,sortable:false},
 {field:'availability',headerName:'可售 / 日均需求',width:145,sortable:false},
 {field:'gap_label',headerName:'预计缺货',width:145,sortable:false},
 {field:'supply_label',headerName:'补货 / 最早预计上架',width:210,sortable:false},
 {field:'status_label',headerName:'运营处理状态',width:165,sortable:false},
 {field:'review_label',headerName:'下次复核',width:120,sortable:false},
 {colId:'actions',headerName:'操作',width:112,pinned:'right',lockPinned:true,lockVisible:true,sortable:false},
]
const pageInfo=computed(()=>({current_page:props.page.current_page,last_page:props.page.last_page,total:props.page.total,per_page:props.page.per_page}))
const open=async(r:Row)=>{rules.value=false;selected.value=r;decision.clearErrors();eta.clearErrors();decision.revision=r.revision;decision.plan=r.plan||'wait';decision.note=r.note||'';decision.review_on=r.accepted?.review_on&&r.accepted.review_on>r.current.as_of?r.accepted.review_on:'';decision.acknowledged=false;eta.warehouse_id=r.warehouse_id;eta.source_key='';eta.expected_sellable_on='';await nextTick();dialog.value?.showModal()}
const openRules=async()=>{selected.value=null;rules.value=true;await nextTick();dialog.value?.showModal()}
const close=()=>{dialog.value?.close();selected.value=null;rules.value=false}
const confirm=()=>{if(!selected.value)return;decision.post('/inventory/restock-gaps/'+selected.value.id+'/acknowledge',{preserveScroll:true,onSuccess:()=>{close();selectState('following')}})}
const chooseBatch=()=>{if(!selected.value)return;eta.expected_sellable_on=selected.value.current.batches[eta.source_key]?.expected_sellable_on||''}
const saveEta=()=>eta.post('/inventory/restock-gaps/eta',{preserveScroll:true,onSuccess:close})
</script>

<template>
<Head v-if="!embedded && PageLayout===AuthenticatedLayout" title="库存预警与补货跟进 · BYL ERP"/>
<component :is="embedded?'div':PageLayout" v-bind="embedded?{}:{title:'库存预警与补货跟进',breadcrumbs:[{label:'BYL ERP',href:'/dashboard'},{label:'库存',href:'/inventory'},'补货断档预警']}">
<section class="gap-workspace" :class="{'mvp-page':!embedded}">
  <header class="mvp-page-heading"><div><h2>库存预警与补货跟进</h2></div><div class="mvp-actions"><Link v-if="canConfigure" href="/inventory/restock-gaps/settings" class="mvp-button">预警设置</Link><Link href="/inventory" class="mvp-button">库存概览</Link><button class="mvp-button" type="button" @click="openRules">提醒规则</button><button v-if="canOperate" class="mvp-button mvp-button-primary" type="button" :disabled="refreshForm.processing" @click="refresh">{{refreshForm.processing?'计算中…':'刷新风险'}}</button></div></header>
  <div class="gap-stats">
    <button v-for="tab in tabs" :key="tab.id" type="button" class="mvp-card gap-stat" :class="{active:filters.state===tab.id}" @click="selectState(tab.id)"><small>{{tab.label}}</small><strong :class="{'gap-danger':tab.id==='needs_action'}">{{count(tab.id)}}</strong><span>{{tab.summary}}</span></button>
  </div>
  <section class="mvp-card gap-grid">
    <nav class="gap-tabs" aria-label="风险状态">
      <button v-for="tab in tabs" :key="tab.id" type="button" :class="{active:filters.state===tab.id}" @click="selectState(tab.id)">{{tab.label}} · {{count(tab.id)}}</button><button type="button" :class="{active:filters.state==='all'}" @click="selectState('all')">全部记录</button><button type="button" :class="{active:filters.state==='paused'}" @click="selectState('paused')">已暂停监控 · {{count('paused')}}</button>
    </nav>
    <form class="gap-filters" @submit.prevent="selectState(filters.state)"><input v-model.trim="search" aria-label="搜索 SKU、产品或补货单" placeholder="搜索 SKU / 产品 / 补货单"/><select v-model="warehouse" aria-label="仓库" @change="selectState(filters.state)"><option :value="null">全部监控仓库</option><option v-for="w in warehouses" :key="w.id" :value="w.id">{{w.name}}</option></select><button class="mvp-button" type="submit">搜索</button></form>
    <GlobalGridTemplates namespace="grid.inventory.restock-gaps.v1" title="补货断档预警" :rows="gridRows" :columns="columns" :required-column-ids="['sku','actions']" row-identity-key="id" :default-pinned-right="1" :page="pageInfo" :show-search="false" cell-text-selection @page-change="selectState(filters.state,$event)" @page-size-change="selectState(filters.state,1,typeof $event==='number'?$event:100)">
      <template #cell-actions="{row}"><button type="button" class="gap-link" @click="open(row as unknown as Row)">{{row.state==='needs_action'&&canOperate?'处理预警':'查看详情'}} ›</button></template>
      <template #cell-risk_label="{row}"><span :class="{'gap-danger':row.risk_label==='已缺货'||row.risk_label==='预计断货'}">{{row.risk_label}}</span></template>
    </GlobalGridTemplates>
  </section>
  <section class="mvp-card gap-recent"><h3>最近提醒记录</h3><div v-for="r in recent" :key="r.id" class="gap-log"><strong>{{r.sku}} · {{r.warehouse_name}}</strong><span>{{r.action.endsWith('acknowledge')?'运营确认处理':(tabs.find(t=>t.id===r.state)?.label||'状态变化')}}{{r.reason?' · '+(reasons[r.reason]||r.reason):''}}</span><small>{{r.created_at}}</small></div><p v-if="!recent.length" class="gap-help">暂无提醒记录。</p></section>
  <p class="gap-help">已处理不等于库存正常。海外仓日均需求以近120天真实出货统计估算；中国工厂沿用近90天有效付费销量折算两个月需求（人工需求优先）；未上架数量不计入真实库存。运输期间不重复催办，只有关键变化才重新提醒。缺少明确 ETA 时，使用仓库补货周期或 50 天预测窗口，不代表实际上架承诺。</p>
</section>
<dialog ref="dialog" class="gap-drawer" @cancel.prevent="close">
  <div class="gap-drawer-header"><h3>{{rules?'提醒规则':selected?.sku+' · 补货跟进'}}</h3><button type="button" class="mvp-button" @click="close">关闭</button></div>
  <div v-if="rules" class="gap-drawer-body"><p>相同 SKU × 仓库只保留一个当前风险待办。每日计算不会重复创建通知。</p><p>运营确认后静默；累计 ETA 延误 ≥3 天、缺口扩大 ≥20% 且 ≥5 件、取消或减少补货、丢失 ETA、计划复核到期或未完成上架才重新要求处理。</p><p>默认预计上架前7天复核一次；可自定义复核日期。真实库存风险解除后自动关闭。日期未知时不虚构预计上架日期。</p></div>
  <div v-else-if="selected" class="gap-drawer-body">
    <p>{{selected.warehouse_name}} · {{risk(selected)}} · {{stateLabel(selected)}}</p><p v-if="selected.state==='paused'" class="gap-help">以下为暂停时保留的风险快照，不代表实时库存或风险解除。</p>
    <div class="gap-detail-metrics"><article><small>可售天数</small><strong>{{selected.current.days_of_cover??'—'}}</strong></article><article><small>预计断档</small><strong class="gap-danger">{{selected.current.data_valid?selected.current.gap_days:'—'}} 天</strong></article><article><small>预计缺口</small><strong class="gap-danger">{{selected.current.data_valid?selected.current.shortfall_qty:'—'}} 件</strong></article></div>
    <p>预测截至 {{selected.current.forecast_through}}；首次断档 {{selected.current.first_gap_on||'—'}}</p>
    <div v-if="selected.current.data_valid" class="gap-timeline" aria-label="预测窗口内缺货天数占比"><div :style="{width:Math.min(100,selected.current.gap_days/Math.max(1,(Date.parse(selected.current.forecast_through)-Date.parse(selected.current.as_of))/86400000)*100)+'%'}"></div></div>
    <div v-if="selected.current.demand_basis==='factory_two_month'" class="gap-batch"><strong>中国工厂 · 两个月需求 {{selected.current.factory_demand}} 件</strong><span>近90天有效付费销量 {{selected.current.factory_sales_90d}} 件 · {{selected.current.factory_demand_manual?'人工设定需求':'自动需求'}}</span><small>没有已确认的工厂生产入库批次，不将海外仓补货量当作工厂入库。</small></div><h4 v-else>关联补货单 / 运输批次</h4>
    <div v-for="b in batchList(selected)" :key="b.id" class="gap-batch"><strong>{{b.reference}}</strong><span>{{b.kind==='preparing'?'备货中':'运输批次'}} · {{b.quantity}} 件 · {{b.expected_sellable_on||'预计上架待确认'}}</span><small v-if="b.uncertain_quantity">数量待核实 {{b.uncertain_quantity}} 件（不作为确定到货）</small></div>
    <p v-if="selected.current.demand_basis!=='factory_two_month'&&!batchList(selected).length">暂无已确认补货批次。</p>
    <form v-if="canOperate&&selected.state!=='paused'&&batchList(selected).length" class="gap-form" @submit.prevent="saveEta"><label>维护预计可售上架日期<select v-model="eta.source_key" @change="chooseBatch" required><option value="">选择补货单 / 批次</option><option v-for="b in batchList(selected)" :key="b.id" :value="b.id">{{b.reference}} · {{b.id}}</option></select></label><label>预计可售上架<input v-model="eta.expected_sellable_on" type="date"/></label><small>留空表示日期待确认，并不会增加可售库存。</small><small v-for="e in eta.errors" :key="e" class="gap-danger">{{e}}</small><button class="mvp-button" :disabled="eta.processing||!eta.source_key" type="submit">保存预计上架日期</button></form>
    <p v-if="selected.reason" class="gap-danger">{{reasons[selected.reason]||selected.reason}}</p>
    <form v-if="canOperate&&['needs_action','following'].includes(selected.state)&&selected.current.data_valid" class="gap-form" @submit.prevent="confirm">
      <label>运营处置方案<select v-model="decision.plan"><option v-for="(label,key) in plans" :key="key" :value="key">{{key==='wait'&&selected.current.demand_basis==='factory_two_month'?'等待工厂生产 / 补货':label}}</option></select></label>
      <label>备注（可选）<textarea v-model="decision.note" maxlength="2000" rows="2"/></label>
      <label>下次复核（留空默认上架前7天）<input v-model="decision.review_on" type="date" :min="selected.current.as_of"/></label>
      <label class="gap-check"><input v-model="decision.acknowledged" type="checkbox"/>接受当前预测断档窗口，不再重复提醒；关键变化仍会通知。</label>
      <small v-for="e in decision.errors" :key="e" class="gap-danger">{{e}}</small>
      <button class="mvp-button mvp-button-primary" type="submit" :disabled="!decision.acknowledged||decision.processing">确认方案 · 转入跟进中</button>
    </form>
    <div v-else-if="selected.plan"><p>已确认方案：{{plans[selected.plan]||selected.plan}}</p><p v-if="selected.note">{{selected.note}}</p><p>复核日期：{{selected.accepted?.review_on||'—'}}</p><p v-if="selected.accepted_at">确认时间：{{selected.accepted_at}}</p></div>
  </div>
</dialog>
</component>
</template>

<style scoped>
.gap-workspace{display:flex;flex-direction:column;gap:12px}.gap-stats{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px}.gap-stat{text-align:left;display:flex;flex-direction:column;gap:5px;padding:12px;cursor:pointer;color:var(--byl-color-shell-ink)}.gap-stat.active{border-color:var(--byl-color-shell-accent);box-shadow:0 0 0 1px var(--byl-color-shell-accent)}.gap-stat strong{font-size:26px;font-variant-numeric:tabular-nums;color:var(--byl-color-shell-accent)}.gap-stat span,.gap-stat small,.gap-help{font-size:12px;color:var(--byl-color-shell-text-secondary)}.gap-danger{color:#b64040!important;font-weight:650}.gap-grid{padding:0;min-width:0}.gap-tabs,.gap-filters{display:flex;align-items:center;gap:12px;padding:8px 12px;overflow:auto}.gap-tabs{border-bottom:1px solid var(--byl-color-shell-border-subtle)}.gap-tabs button,.gap-link{border:0;background:transparent;color:var(--byl-color-shell-accent);white-space:nowrap;cursor:pointer}.gap-tabs button{padding:6px;border-bottom:2px solid transparent}.gap-tabs button.active{border-bottom-color:var(--byl-color-shell-accent);font-weight:700}.gap-filters input,.gap-filters select,.gap-form input:not([type=checkbox]),.gap-form select,.gap-form textarea{border:1px solid var(--byl-color-shell-border-control);border-radius:6px;padding:7px;background:white;color:var(--byl-color-shell-ink)}.gap-help{margin:0}.gap-recent h3{margin:0 0 8px;font-size:14px}.gap-log{display:flex;gap:12px;flex-wrap:wrap;padding:6px 0;border-top:1px solid var(--byl-color-shell-border-subtle)}.gap-log small{color:var(--byl-color-shell-text-secondary);margin-left:auto}.gap-drawer{margin:0 0 0 auto;width:min(510px,100%);height:100%;max-height:100%;max-width:100%;border:0;padding:0;color:var(--byl-color-shell-ink);background:white}.gap-drawer::backdrop{background:var(--byl-color-shell-backdrop)}.gap-drawer-header{position:sticky;top:0;background:white;display:flex;align-items:center;justify-content:space-between;gap:12px;padding:16px;border-bottom:1px solid var(--byl-color-shell-border-subtle);z-index:1}.gap-drawer-header h3{margin:0;font-size:18px}.gap-drawer-body{display:flex;flex-direction:column;gap:12px;padding:16px}.gap-drawer-body p,.gap-drawer-body h4{margin:0}.gap-detail-metrics{display:grid;grid-template-columns:repeat(3,1fr);gap:8px}.gap-detail-metrics article{display:flex;flex-direction:column;gap:4px;padding:10px;background:var(--byl-color-shell-readonly-bg);border-radius:6px}.gap-detail-metrics strong{font-size:20px}.gap-timeline{height:8px;background:var(--byl-color-shell-status-bg);border-radius:4px;overflow:hidden;display:flex;justify-content:flex-end}.gap-timeline>div{background:#d78c8c}.gap-batch{display:flex;flex-direction:column;gap:3px;padding:8px;border:1px solid var(--byl-color-shell-border-subtle);border-radius:6px}.gap-form{display:grid;gap:10px;border-top:1px solid var(--byl-color-shell-border-subtle);padding-top:12px}.gap-form label:not(.gap-check){display:grid;gap:5px}.gap-check{display:flex;align-items:flex-start;gap:8px}.gap-form button{justify-self:end}@media(max-width:760px){.gap-stats{grid-template-columns:repeat(2,minmax(0,1fr))}.gap-filters{flex-wrap:wrap}.gap-detail-metrics strong{font-size:17px}}
</style>
