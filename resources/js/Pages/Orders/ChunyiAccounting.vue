<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3'
import { ref,computed } from 'vue'
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue'
type Row={order_id:number;erp_order_id:string;external_order_number:string;sku:string;quantity:number;shipped_at:string;warehouse:string;carrier:string;tracking_number:string;goods_cents:number;actual_cents:number|null;api_cents:number|null;estimate_cents:number;operation_cents:number;total_cents:number;fee_source:string}
const props=defineProps<{report:{partner:string;month:string;timezone:string;earliest_order:string|null;placed_count:number;estimate_cents:number;operation_cents:number;as_of:string;rows:Row[];review:{shipment_id:number;erp_order_id:string;tracking_number:string;reason:string}[];totals:{orders:number;quantity:number;goods_cents:number;actual_cents:number;api_cents:number;estimate_cents:number;operation_cents:number;total_cents:number;confirmed_count:number;api_count:number;estimated_count:number;review_count:number}}}>()
const month=ref(props.report.month),timezone=ref(props.report.timezone),estimate=ref(props.report.estimate_cents/100),operation=ref(props.report.operation_cents/100)
const base='/orders/collaboration/cy/accounting'
const params=computed(()=>({month:month.value,timezone:timezone.value,estimate:String(estimate.value),operation:String(operation.value)}))
const exportUrl=computed(()=>base+'/export?'+new URLSearchParams({month:props.report.month,timezone:props.report.timezone,estimate:String(props.report.estimate_cents/100),operation:String(props.report.operation_cents/100)}))
const money=(n:number|null)=>n===null?'—':(n/100).toLocaleString('en-US',{style:'currency',currency:'USD'})
function load(){router.get(base,params.value,{preserveScroll:true})}
</script>
<template>
 <Head title="春意 · 月度财务结算"/>
 <AuthenticatedLayout title="春意 · 月度财务结算" :breadcrumbs="['BYL ERP','合作订单','春意','月度财务结算']">
 <section class="mvp-page cy-accounting">
  <header class="mvp-page-heading"><div><h2>春意 · 月度财务结算</h2><p>复核稿 · 非正式收款凭证</p></div><div class="mvp-actions"><Link href="/orders/collaboration/cy/order" class="mvp-button">订单管理</Link><a :href="exportUrl" class="mvp-button mvp-button-primary">导出财务 Excel</a></div></header>
  <div class="mvp-card filters"><label>账期 <input v-model="month" type="month"></label><label>账期时区 <select v-model="timezone"><option>UTC</option><option>Asia/Shanghai</option></select></label><label>暂估运费 USD/单 <input v-model.number="estimate" type="number" min="0" max="10000" step=".01"></label><label>操作费试算 USD/单 <input v-model.number="operation" type="number" min="0" max="10000" step=".01"></label><button class="mvp-button" @click="load">查询</button></div>
  <div class="mvp-card notice">现存最早订单：{{report.earliest_order??'无'}} · 本月下单 {{report.placed_count}} 笔 · 数据读取 UTC {{report.as_of}}。收费参数仅用于试算，API运费不是最终账单。拆单、补发和证据异常另列待核，不计入金额；未核实付款、税费或折扣。</div>
  <div class="kpis"><div v-for="[label,value] in [['出库纳入',report.totals.orders+' 单'],['货本',money(report.totals.goods_cents)],['正式尾程',money(report.totals.actual_cents)],['API尾程',money(report.totals.api_cents)],['暂估尾程',money(report.totals.estimate_cents)],['操作费',money(report.totals.operation_cents)],['合计试算',money(report.totals.total_cents)],['待复核',report.totals.review_count+' 包裹']]" :key="label" class="mvp-card"><small>{{label}}</small><strong>{{value}}</strong></div></div>
  <div class="mvp-card scroll"><h3>实际出库订单明细</h3><table><thead><tr><th>订单号 / 原始号</th><th>SKU / 数量</th><th>出库 UTC</th><th>仓库 / 物流商</th><th>运单</th><th>货本</th><th>正式尾程</th><th>API尾程</th><th>暂估</th><th>操作费</th><th>合计</th></tr></thead><tbody><tr v-for="r in report.rows" :key="r.order_id"><td><Link :href="'/orders/'+r.order_id">{{r.erp_order_id}}</Link><br><small>{{r.external_order_number}}</small></td><td>{{r.sku}} × {{r.quantity}}</td><td>{{r.shipped_at}}</td><td>{{r.warehouse}} / {{r.carrier}}</td><td>{{r.tracking_number}}</td><td>{{money(r.goods_cents)}}</td><td>{{money(r.actual_cents)}}</td><td>{{money(r.api_cents)}}</td><td>{{money(r.estimate_cents)}}</td><td>{{money(r.operation_cents)}}</td><td>{{money(r.total_cents)}}</td></tr><tr v-if="!report.rows.length"><td colspan="11">该账期没有可纳入的出库记录，不代表完整历史已核实。</td></tr></tbody></table></div>
  <div class="mvp-card scroll"><h3>待核对包裹（未计费）</h3><table><thead><tr><th>订单</th><th>运单</th><th>待核原因</th></tr></thead><tbody><tr v-for="r in report.review" :key="r.shipment_id"><td>{{r.erp_order_id}}</td><td>{{r.tracking_number}}</td><td>{{r.reason}}</td></tr><tr v-if="!report.review.length"><td colspan="3">暂无本期异常包裹</td></tr></tbody></table></div>
 </section>
 </AuthenticatedLayout>
</template>
<style scoped>
.cy-accounting{display:grid;gap:14px}.filters{display:flex;flex-wrap:wrap;gap:14px;align-items:end;padding:14px}.filters label{display:grid;gap:5px;font-size:12px}.filters input,.filters select{padding:7px;border:1px solid #d5d9e2;border-radius:6px;max-width:180px}.notice{padding:12px;font-size:13px;color:#8a5b16}.kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(135px,1fr));gap:10px}.kpis>div{padding:12px;display:grid;gap:8px}.kpis strong{font-size:20px}.scroll{overflow:auto;padding:12px}table{width:100%;border-collapse:collapse;font-size:12px}td,th{padding:9px 7px;text-align:left;border-bottom:1px solid #e8ebf0;white-space:nowrap}th{color:#667085}
</style>
