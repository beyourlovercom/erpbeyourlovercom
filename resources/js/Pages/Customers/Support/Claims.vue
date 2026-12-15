<script setup lang="ts">
import { Head,Link,router } from '@inertiajs/vue3'
import { computed,ref } from 'vue'
import GlobalGrid from '../../../Components/DataGrid/GlobalGrid.vue'
import GlobalGridCell from '../../../Components/DataGrid/GlobalGridCell.vue'
import { gridColumn,type GridListRow } from '../../../Components/DataGrid/useGlobalGridListAdapter'
import AuthenticatedLayout from '../../../Layouts/AuthenticatedLayout.vue'
import { claimKind,claimState,money } from './claimLabels'
type Claim={id:number;kind:string;counterparty_name:string;root_number:string;state:string;currency:string|null;requested_minor:number;confirmed_minor:number;received_minor:number;deadline:string|null}
const props=defineProps<{claims:{data:Claim[];per_page:number;total:number;current_page:number;last_page:number};filters:{kind?:string;state?:string;q?:string;overdue?:boolean;warehouse_id?:number};today:string}>()
const kind=ref(props.filters.kind??'')
const state=ref(props.filters.state??'')
const q=ref(props.filters.q??'')
const overdue=ref(!!props.filters.overdue)
const title=computed(()=>kind.value?claimKind(kind.value):'费用追偿台账')
const states=['draft','ready','submitted','acknowledged','disputed','confirmed','partial','settled','rejected']
const search=(page=1)=>router.get('/ticket-os/claims',{kind:kind.value,state:state.value,q:q.value,overdue:overdue.value?1:0,warehouse_id:props.filters.warehouse_id,page},{preserveState:true,replace:true})
const rows=computed(()=>props.claims.data.map(c=>({...c,number:'CLM-'+c.id,state:claimState(c.state),counterparty_name:c.counterparty_name+' · '+claimKind(c.kind),requested:money(c.requested_minor,c.currency),confirmed:money(c.confirmed_minor,c.currency),received:money(c.received_minor,c.currency),due:money(c.confirmed_minor-c.received_minor,c.currency),deadline:c.deadline??'未核实'})))
const columns=[
 gridColumn<GridListRow>({hide:true,field:'number',headerName:'追偿编号',width:135,cellRenderer:GlobalGridCell,cellRendererParams:{mode:'link',hrefFor:(r:GridListRow)=>'/ticket-os/claims/'+r.id}}),
 ...[['root_number','原订单',160],['counterparty_name','追偿对象',240],['state','状态',120],['requested','申请',125],['confirmed','确认',125],['received','已赔付',125],['due','已确认未赔付',155],['deadline','截止日',125]].map(([field,headerName,width])=>gridColumn<GridListRow>({hide:true,field:String(field),headerName:String(headerName),width:Number(width)}))
]
</script>
<template>
<Head :title="title+' · BYL ERP'"/><AuthenticatedLayout :title="title" :breadcrumbs="['BYL ERP','工单中心',title]"><div class="erp-form-page"><div class="erp-form-content">
<div class="erp-form-header-row"><div><h1 class="erp-form-title">{{title}}</h1><p class="erp-form-subtitle">各币种分别列账；已确认未赔付 ≠ 未确认申请。新建追偿请先进入关联工单。</p></div><div class="erp-form-header-actions page-header-actions"><Link href="/ticket-os" class="erp-btn erp-btn-secondary">全部工单</Link></div></div>
<article class="erp-form-card"><form class="filters" @submit.prevent="search()"><select v-model="kind" class="erp-select"><option value="">全部类型</option><option value="factory">工厂追偿</option><option value="logistics">物流丢件追偿</option></select><select v-model="state" class="erp-select"><option value="">全部状态</option><option v-for="s in states" :key="s" :value="s">{{claimState(s)}}</option></select><input v-model="q" class="erp-input" placeholder="订单号 / 工厂 / 仓库"/><label><input v-model="overdue" type="checkbox"/> 已超过索赔截止日</label><button class="erp-btn erp-btn-secondary">筛选</button></form>
<GlobalGrid :namespace="'grid.ticket-os.claims.'+(props.filters.kind||'all')+'.v1'" :column-settings-version="2" title="追偿台账" :rows="rows" :columns="columns" :required-column-ids="['number']" :default-pinned-right="0" :page="claims" :server-page-size-locked="true" :show-search="false" :cell-text-selection="true" @page-change="search"/>
</article>
</div></div></AuthenticatedLayout>
</template>
<style scoped>.filters{display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin:8px 0}.table-wrap{overflow:auto}table{width:100%;border-collapse:collapse;white-space:nowrap;font-size:13px;text-align:left}th,td{padding:10px 8px;border-bottom:1px solid #dfe5e7}small{display:block;color:#667980}.overdue{color:#b53c34;font-weight:600}</style>
