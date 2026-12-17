<script setup lang="ts">
import FileDropInput from '../../Components/Uploads/FileDropInput.vue'
import { Head, Link, router } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import axios from 'axios'
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue'
type ApiRow = {order_no:string; tracking:string|null; outbound:string|null; shipped_at:string|null; state:string; shipping:string|null; handling:string|null; observed_at:string; historical:boolean}
type DiffRow = {category:string; tracking:string|null; outbound:string|null; transactions:string[]; charge_dates:string[]; api_shipped_at:string|null; bill:string|null; api:string|null; difference:string|null; status:string}
type Invoice = {id:number;invoice_number:string;invoice_date:string;source_hash:string;original_name:string}
const props = defineProps<{
 warehouse:{id:number;name:string;code:string};report:{month:string;rows:ApiRow[];row_count:number;currency:string;shipping:string|null;handling:string|null;known_total:string|null;storage:null;shipping_count:number;handling_count:number;shipped_count:number;review_count:number;run:{id:number;observed_at:string;order_count:number;source_hash:string}|null;coverage:string;date_basis:string};
 invoiceMonth:string;selectedRun:number|null;runs:Array<{id:number;observed_at:string}>;invoices:Invoice[];comparison:{invoice:{id:number;number:string;date:string;hash:string;conflicting_versions:boolean};totals:Record<string,string>;periods:Record<string,unknown>;counts:Record<string,number>;rows:DiffRow[];row_count:number}|null;canWrite:boolean;syncEnabled:boolean
}>()
const base='/accounting/warehouse-billing'
const month=ref(props.report.month),invoiceMonth=ref(props.invoiceMonth),invoice=ref(String(props.comparison?.invoice.id??''))
const run=ref(String(props.selectedRun??''))
const tab=ref<'api'|'compare'>(props.comparison?'compare':'api')
const query=ref(''),statusFilter=ref('')
const busy=ref(false),error=ref(''),file=ref<File|null>(null)
const money=(x:string|null|undefined)=>x==null?'未取得':Number(x).toLocaleString('en-US',{minimumFractionDigits:2,maximumFractionDigits:4})
const label=(s:string)=>({shipped:'已出库',labelled:'已出单号',unverified:'待核验',identity_conflict:'身份冲突',matched:'一致',difference:'金额差异',api_not_covered:'API 未覆盖',storage_api_unavailable:'仓储 API 未开放',duplicate_transaction_review:'交易号重复待核',api_fee_unconfirmed:'API 费用未确认',api_only_period_unverified:'API 有记录 / 账期待核'}[s]??s)
const category=(s:string)=>({shipping:'尾程运费',parcel_outbound:'操作及包材',storage:'仓储'}[s]??s)
const url=computed(()=>base+'/export?'+new URLSearchParams({month:props.report.month,invoice_month:props.invoiceMonth,...(props.report.run?{run:String(props.report.run.id)}:{}),...(props.comparison?{invoice:String(props.comparison.invoice.id)}:{})}))
const apiRows=computed(()=>props.report.rows.filter(r=>[r.order_no,r.tracking,r.outbound].some(v=>String(v??'').toLowerCase().includes(query.value.toLowerCase()))))
const diffRows=computed(()=>(props.comparison?.rows??[]).filter(r=>(!statusFilter.value||r.status===statusFilter.value)&&[r.tracking,r.outbound,...r.transactions].some(v=>String(v??'').toLowerCase().includes(query.value.toLowerCase()))))
function load(resetInvoice=false){if(resetInvoice)invoice.value='';router.get(base,{month:month.value,invoice_month:invoiceMonth.value,...(run.value?{run:run.value}:{}),...(invoice.value?{invoice:invoice.value}:{})},{preserveState:false,replace:true})}
async function sync(){if(busy.value||!props.syncEnabled)return;busy.value=true;error.value='';try{await axios.post(base+'/sync');run.value='';load()}catch(e:any){error.value=e?.response?.data?.message??'同步失败，原快照保留。'}finally{busy.value=false}}
async function upload(){if(!file.value||busy.value)return;busy.value=true;error.value='';try{const data=new FormData();data.append('bill',file.value);const res=await axios.post(base+'/upload',data);invoice.value=String(res.data.id);load()}catch(e:any){error.value=e?.response?.data?.message??'账单校验失败。'}finally{busy.value=false}}
</script>
<template>
 <Head title="仓库月度账单 · BYL ERP"/>
 <AuthenticatedLayout title="仓库月度账单" :breadcrumbs="['BYL ERP','算账','仓库月度账单']">
  <section class="mvp-page wb-page">
   <div class="mvp-page-heading"><div><p class="mvp-kicker">FINANCE / WAREHOUSE BILLING CENTER</p><h2>仓库月度账单及自动对账</h2><p>MorePlus API 费用快照与仓库原账单独立保存；不改变已确认财务成本。</p></div><div class="wb-tabs"><Link class="mvp-button" href="/guides/manuals">操作手册</Link><Link class="mvp-button" href="/accounting/order-costs">返回订单利润</Link></div></div>
   <div class="mvp-card wb-filters">
    <label>仓库<select disabled><option>{{warehouse.name}} · {{warehouse.code}}</option></select></label>
    <label>API 业务月份（出库 UTC）<input v-model="month" type="month"/></label>
    <label>仓库出账月份<input v-model="invoiceMonth" type="month" @change="invoice=''"/></label>
    <label>API 证据版本<select v-model="run"><option value="">最新快照</option><option v-if="selectedRun&&!runs.some(r=>r.id===selectedRun)" :value="String(selectedRun)">#{{selectedRun}}</option><option v-for="r in runs" :key="r.id" :value="String(r.id)">#{{r.id}} · {{r.observed_at}}</option></select></label><button class="mvp-button mvp-button-primary" @click="load()">查询</button>
    <button v-if="canWrite" class="mvp-button" :disabled="busy||!syncEnabled" @click="sync">{{busy?'处理中…':'同步 MorePlus API'}}</button>
    <a class="mvp-button" :href="url">下载月度 Excel</a>
   </div>
   <p class="wb-notice">API 覆盖未认证：历史数据、费用零值、仓储费和正式交易账期可能缺失。空值不是零元；API 金额为待账单校正的费用证据。<span v-if="!syncEnabled"> 自动同步未启用。</span></p>
   <p v-if="error" role="alert" class="wb-error">{{error}}</p>
   <div class="wb-metrics">
    <div v-for="k in [{name:'API 已知费用',v:report.known_total,sub:'USD · 非应付账单'},{name:'尾程运费',v:report.shipping,sub:report.shipping_count+' 笔有效运费'},{name:'出库操作费',v:report.handling,sub:report.handling_count+' 笔正数费用'},{name:'仓储费',v:report.storage,sub:'独立 API 尚不可用'}]" :key="k.name" class="mvp-card"><span>{{k.name}}</span><strong>{{money(k.v)}}</strong><small>{{k.sub}}</small></div>
   </div>
   <div class="mvp-card wb-panel">
    <h3>仓库正式账单原件</h3>
    <div class="wb-filters">
     <label>已归档账单<select v-model="invoice" @change="load()"><option value="">选择 {{invoiceMonth}} 出账原件</option><option v-if="comparison&&!invoices.some(i=>i.id===comparison?.invoice.id)" :value="String(comparison.invoice.id)">{{comparison.invoice.number}}（{{comparison.invoice.date}}）</option><option v-for="i in invoices" :key="i.id" :value="String(i.id)">{{i.invoice_number}} · {{i.invoice_date}} · {{i.source_hash.slice(0,8)}}</option></select></label>
     <a v-if="comparison" class="mvp-button" :href="base+'/original/'+comparison.invoice.id">下载仓库原件</a>
     <template v-if="canWrite"><FileDropInput :files="file?[file]:[]" label="选择独立对账原件" accept=".xlsx" :disabled="busy" @select="files=>file=files[0]??null"/><button class="mvp-button" :disabled="!file||busy" @click="upload">校验并归档</button></template>
    </div>
    <p>上传只建立对账原件，不触发成本入账、付款或冲正。原有正式仓库账单导入流程不变。</p>
    <template v-if="comparison"><p><strong>{{comparison.invoice.number}}</strong> · 出账 {{comparison.invoice.date}} · 正式账单 USD {{money(comparison.totals.total)}}</p><p>Shipping {{money(comparison.totals.shipping)}} · Parcel Outbound {{money(comparison.totals.parcel_outbound)}} · Storage {{money(comparison.totals.storage)}}</p><p v-if="comparison.invoice.conflicting_versions" class="wb-error">同一账单号存在不同版本，请核对原件哈希。</p><p class="wb-small">各类别真实费用日期：{{JSON.stringify(comparison.periods)}}</p></template>
   </div>
   <div class="mvp-card wb-panel">
    <div class="wb-tabs"><button :class="['mvp-button',tab==='api'?'mvp-button-primary':'']" @click="tab='api';query=''">API 出库明细（{{report.row_count}}）</button><button :class="['mvp-button',tab==='compare'?'mvp-button-primary':'']" :disabled="!comparison" @click="tab='compare';query=''">账单差异（{{comparison?.row_count??0}}）</button></div>
    <p v-if="report.run" class="wb-small">最新快照 #{{report.run.id}} · {{report.run.observed_at}} UTC · 本轮可见 {{report.run.order_count}} 个订单；缺失的历史订单保留旧证据。</p><p v-else>尚未采集 API 快照。</p>
    <div class="wb-filters"><label>筛选当前展示明细<input v-model.trim="query" placeholder="订单号 / 运单号 / 出库单号"/></label><label v-if="tab==='compare'&&comparison">对账状态<select v-model="statusFilter"><option value="">全部</option><option v-for="(n,k) in comparison.counts" :key="k" :value="k">{{label(k)}}（{{n}}）</option></select></label></div>
    <div v-if="tab==='api'" class="wb-scroll"><table><thead><tr><th>订单号</th><th>运单号</th><th>出库单</th><th>出库时间 UTC</th><th>运费 USD</th><th>操作费 USD</th><th>证据状态</th></tr></thead><tbody><tr v-for="(r,i) in apiRows" :key="i"><td>{{r.order_no}}</td><td>{{r.tracking}}</td><td>{{r.outbound}}</td><td>{{r.shipped_at}}</td><td>{{money(r.shipping)}}</td><td>{{r.handling!=null&&Number(r.handling)>0?money(r.handling):'未确认'}}</td><td>{{label(r.state)}}<small v-if="r.historical"> · 历史快照</small></td></tr><tr v-if="!apiRows.length"><td colspan="7">本月尚无可见出库费用，不能认定为零。</td></tr></tbody></table></div>
    <template v-else-if="comparison"><p class="wb-small">按唯一运单 + 出库单 + 类别核对，账单日期与出库日期分别保留；API 未覆盖或账期不明不计为差额。</p><div class="wb-scroll"><table><thead><tr><th>费用类别</th><th>运单号 / 出库单</th><th>仓库费用日期</th><th>API 出库日期</th><th>账单 USD</th><th>API USD</th><th>差异 USD</th><th>核对状态</th></tr></thead><tbody><tr v-for="(r,i) in diffRows" :key="i"><td>{{category(r.category)}}</td><td>{{r.tracking??'—'}}<small>{{r.outbound}}</small></td><td>{{r.charge_dates.join(', ')}}</td><td>{{r.api_shipped_at}}</td><td>{{money(r.bill)}}</td><td>{{money(r.api)}}</td><td :class="r.status==='difference'?'wb-error':''">{{r.difference==null?'—':money(r.difference)}}</td><td>{{label(r.status)}}</td></tr><tr v-if="!diffRows.length"><td colspan="8">没有符合筛选的记录。</td></tr></tbody></table></div></template>
    <p v-if="(tab==='api'&&report.row_count>500)||(tab==='compare'&&comparison&&comparison.row_count>1000)" class="wb-small">页面限制展示前 500 条 API / 1000 条对账记录，完整数据请下载 Excel。</p>
   </div>
  </section>
 </AuthenticatedLayout>
</template>
<style scoped>
.wb-page{display:flex;flex-direction:column;gap:14px}.wb-filters{display:flex;flex-wrap:wrap;align-items:end;gap:12px;padding:14px}.wb-filters label{display:flex;flex-direction:column;gap:5px;font-size:13px;font-weight:600}.wb-filters input,.wb-filters select{border:1px solid #cbd5e1;border-radius:6px;padding:7px;background:var(--surface,#fff);color:inherit;max-width:320px}.wb-metrics{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:12px}.wb-metrics>div{padding:16px;display:grid;gap:6px}.wb-metrics strong{font-size:24px}.wb-metrics small,.wb-small,.wb-panel small{font-size:12px;color:#64748b}.wb-panel{padding:16px}.wb-notice{border-left:3px solid #b9892a;padding:8px 12px}.wb-error{color:#b91c1c}.wb-tabs{display:flex;gap:8px}.wb-scroll{overflow:auto;max-height:70vh}.wb-scroll table{border-collapse:collapse;width:100%;font-size:13px}.wb-scroll th,.wb-scroll td{padding:9px 10px;border-bottom:1px solid #e2e8f0;text-align:left;white-space:nowrap}.wb-scroll th{position:sticky;top:0;background:#f1f5f9;color:#334155}.wb-scroll td small{display:block}
</style>
