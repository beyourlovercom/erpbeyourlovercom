<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { router } from '@inertiajs/vue3'
import GlobalGrid from '../../../Components/DataGrid/GlobalGrid.vue'
import TicketQuickView from '../../../Components/Support/TicketQuickView.vue'
import { gridColumn, type GridListRow } from '../../../Components/DataGrid/useGlobalGridListAdapter'
import type { ICellRendererParams, SuppressKeyboardEventParams } from 'ag-grid-community'
import { label } from './ticketWorkbenchLabels'

type TicketRow={id:number;number:string;subject:string;order_number:string;type:string;assignee:string|null;status:string;opened_at:string|null;last_activity_at:string|null;reason:string}
type Overview={tickets:{data:TicketRow[];total:number;current_page:number;last_page:number;per_page:number;[k:string]:unknown};counts:Record<string,number>;assignees:{id:number;name:string}[];filters:{scope?:'all'|'period';q?:string;order_q?:string;type?:string;status?:string;assignee?:number;per_page?:number}}
type Report={period:'week'|'month';week:string|null;month:string|null;current_week:string;current_month:string;local_start:string;local_last_day:string;factory:unknown;loss:unknown}
const props=defineProps<{overview:Overview;report:Report}>()
const q=ref(props.overview.filters.q??''),orderQ=ref(props.overview.filters.order_q??''),kind=ref(props.overview.filters.type??''),status=ref(props.overview.filters.status??''),assignee=ref(String(props.overview.filters.assignee??''))
const scope=ref(props.overview.filters.scope??'all')
const period=ref(props.report.period)
const reportValue=computed(()=>props.report.week??props.report.month??props.report.current_week)
const year=ref(Number(reportValue.value.slice(0,4))),number=ref(Number(reportValue.value.slice(-2)))
const maxYear=computed(()=>Number((period.value==='week'?props.report.current_week:props.report.current_month).slice(0,4)))
const maxNumber=computed(()=>year.value===maxYear.value?Number((period.value==='week'?props.report.current_week:props.report.current_month).slice(-2)):period.value==='week'?53:12)
watch(period,next=>{const value=next===props.report.period?reportValue.value:next==='week'?props.report.current_week:props.report.current_month;year.value=Number(value.slice(0,4));number.value=Number(value.slice(-2))})
watch(maxNumber,max=>{if(number.value>max)number.value=max})
watch(scope,next=>{if(next==='all'&&status.value==='unknown')status.value=''})
const selectedValue=computed(()=>year.value+(period.value==='week'?'-W':'-')+String(number.value).padStart(2,'0'))
const perPage=ref(props.overview.tickets.per_page)
const preview=ref<{id:number;number:string}|null>(null)
const querying=ref(false)
const query=(page=1)=>{if(querying.value)return;preview.value=null;querying.value=true;router.get('/ticket-os/overview',{scope:scope.value,q:q.value||undefined,order_q:orderQ.value||undefined,type:kind.value||undefined,status:status.value||undefined,assignee:assignee.value||undefined,per_page:perPage.value,page,
 ...(scope.value==='period'?{period:period.value,[period.value]:selectedValue.value}:{})},{preserveScroll:true,onFinish:()=>{querying.value=false}})}
const pageSize=(size:number|'all')=>{if(typeof size==='number'&&[20,50,100].includes(size)){perPage.value=size;query()}}
const open=(row:GridListRow|undefined)=>{if(querying.value)return;const id=Number(row?.id);if(Number.isSafeInteger(id)&&id>0)preview.value={id,number:String(row?.number??'')}}
const renderSubject=(p:ICellRendererParams<GridListRow>)=>{const b=document.createElement('button');b.type='button';b.className='overview-subject';b.tabIndex=-1;b.textContent=String(p.value??'—');b.title=b.textContent;b.addEventListener('click',e=>{e.stopPropagation();open(p.data)});return b}
const keyboard=(p:SuppressKeyboardEventParams<GridListRow>)=>{if(p.event.key!=='Enter')return false;open(p.data);return true}
const types:Record<string,string>={order:'订单工单',internal:'内部工单',unbound:'未关联订单'}
const rows=computed(()=>props.overview.tickets.data.map(t=>({...t,type:types[t.type]??'—',status:t.status==='unknown'?'历史待核':label(t.status),assignee:t.assignee??'未分配',order_number:t.order_number||'—',opened_at:t.opened_at??'—',last_activity_at:t.last_activity_at??'—',reason:t.reason||'—'})))
const columns=[
 gridColumn<GridListRow>({hide:false,field:'number',headerName:'工单编号',initialWidth:115}),
 gridColumn<GridListRow>({hide:false,field:'subject',headerName:'工单主题',initialWidth:260,lockVisible:true,cellRenderer:renderSubject,suppressKeyboardEvent:keyboard}),
 gridColumn<GridListRow>({hide:false,field:'order_number',headerName:'官网订单号',initialWidth:170}),
 gridColumn<GridListRow>({hide:false,field:'type',headerName:'类型',initialWidth:110}),
 gridColumn<GridListRow>({hide:false,field:'assignee',headerName:'负责人',initialWidth:110}),
 gridColumn<GridListRow>({hide:false,field:'status',headerName:'状态',initialWidth:110}),
 gridColumn<GridListRow>({hide:false,field:'opened_at',headerName:'创建时间',initialWidth:155}),
 gridColumn<GridListRow>({hide:false,field:'last_activity_at',headerName:'最后处理',initialWidth:155}),
 gridColumn<GridListRow>({hide:false,field:'reason',headerName:'问题原因 / 处理结果',initialWidth:220})
]
const count=(key:string)=>Number(props.overview.counts[key]??0)
const pending=computed(()=>count('open')+count('waiting_customer')+count('waiting_internal'))
</script>
<template>
<section class="overview" aria-label="工单总表">
 <div class="summary-line" aria-label="工单统计">
  <span>总工单 <b>{{overview.tickets.total}}</b></span><i>｜</i>
  <span>未完结 <b>{{pending}}</b></span><i>｜</i>
  <span>已解决 <b>{{count('resolved')}}</b></span><i>｜</i>
  <span>已关闭 <b>{{count('closed')}}</b></span>
  <template v-if="count('unknown')"><i>｜</i><span>历史待核 <b>{{count('unknown')}}</b></span></template>
 </div>
 <article class="erp-form-card overview-filter">
 <form @submit.prevent="query()" class="filters">
   <label>搜索<input v-model="q" class="erp-input" placeholder="工单编号、主题或订单号" maxlength="150"></label>
   <label>官网订单号<input v-model="orderQ" class="erp-input" placeholder="例如 43503" maxlength="100"></label>
   <label>类型<select v-model="kind" class="erp-select"><option value="">全部类型</option><option v-for="(text,key) in types" :key="key" :value="key">{{text}}</option></select></label>
   <label>状态<select v-model="status" class="erp-select"><option value="">全部状态</option><option v-for="k in ['open','waiting_customer','waiting_internal','resolved','closed']" :key="k" :value="k">{{label(k)}}</option><option v-if="scope==='period'" value="unknown">历史待核</option></select></label>
   <label>负责人<select v-model="assignee" class="erp-select"><option value="">全部负责人</option><option v-for="u in overview.assignees" :key="u.id" :value="String(u.id)">{{u.name}}</option></select></label>
   <label>统计范围<select v-model="scope" class="erp-select"><option value="all">全部工单</option><option value="period">指定周期</option></select></label>
   <template v-if="scope==='period'">
    <label>周期<select v-model="period" class="erp-select"><option value="week">按周</option><option value="month">按月</option></select></label>
    <label>年份<input v-model.number="year" type="number" min="2000" :max="maxYear" class="erp-input" required></label>
    <label>{{period==='week'?'周次':'月份'}}<select v-model="number" class="erp-select"><option v-for="n in maxNumber" :key="n" :value="n">{{n}}</option></select></label>
   </template>
   <button type="submit" class="erp-btn erp-btn-primary" :disabled="querying">{{querying?'查询中…':'查询'}}</button>
 </form>
 <p v-if="$page.props.errors?.week" role="alert">{{ $page.props.errors.week }}</p><p v-if="$page.props.errors?.month" role="alert">{{ $page.props.errors.month }}</p>
 </article>
 <div class="grid-wrap" :aria-busy="querying"><GlobalGrid namespace="grid.ticket-os.overview.v1" :column-settings-version="1" title="工单总表" :rows="rows" :columns="columns" :required-column-ids="['number','subject']" :default-pinned-right="0" :page="overview.tickets" :show-search="false" :cell-text-selection="true" :enable-selection="false" @page-change="query" @page-size-change="pageSize"/></div>
 <TicketQuickView v-if="preview" :key="preview.id" :ticket-id="preview.id" :number="preview.number" source="report" @close="preview=null"/>
</section>
</template>
<style scoped>
.overview{display:grid;gap:7px}.summary-line{display:flex;align-items:center;gap:6px;flex-wrap:wrap;font-size:12px;line-height:1.35;color:#64746d;padding:2px 0}.summary-line b{font-size:12px;font-weight:600;color:#33463f}.summary-line i{font-style:normal;color:#b1c0b6}.overview-filter{padding:10px 12px;margin:0}.filters{display:flex;align-items:flex-end;flex-wrap:wrap;gap:8px}.filters label{font-size:12px;display:grid;gap:4px;min-width:100px}.filters .erp-input,.filters .erp-select{width:auto}.grid-wrap{min-width:0;overflow:hidden}.grid-wrap :deep(.overview-subject){color:#3155ad;text-decoration:underline;border:0;background:transparent;padding:0;max-width:100%;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;cursor:pointer;text-align:left}.grid-wrap :deep(.overview-subject:focus-visible){outline:2px solid #3155ad;outline-offset:2px}@media(max-width:600px){.summary-line{font-size:11px;gap:3px}.summary-line b{font-size:11px}.overview-filter{padding:8px}.filters label{min-width:calc(50% - 8px);flex:1}.filters .erp-input,.filters .erp-select{width:100%;min-width:0}}
</style>
