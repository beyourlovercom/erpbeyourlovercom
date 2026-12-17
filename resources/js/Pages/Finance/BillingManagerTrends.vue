<script setup lang="ts">
import {Head,Link,router} from '@inertiajs/vue3'
import {computed,ref} from 'vue'
import axios from 'axios'
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue'
type DomesticObservation={total_fen:number;customer_fen:number;kol_fen:number;unassigned_fen:number;independent_fen:number;fourpx_fen:number;source_customer_fen:number;source_kol_fen:number;matched_rows:number;source_coded_rows:number;unassigned_rows:number;duplicate_excluded_fen:number;issues:Record<string,number>;warnings:Record<string,number>;complete:boolean;observed_customer_ratio:number|null;observed_at:string}
type Row={domestic_observation?:DomesticObservation|null;month:string;state:string;version_id:number|null;version_no?:number;currency?:string;declared_amount?:string|null;sync_receipt?:{selected_shipments?:number;matched_native?:string;remaining_native?:string;currency?:string;observed_at?:string}|null;ratio_reason?:string|null;native?:Record<string,string>|null;customer_fen:number|null;kol_fen:number|null;head_fen:number|null;independent_fen:number|null;fee_fen:number|null;sales_fen:number|null;ratio_percent:number|null;delta_fen:number|null;delta_percent:number|null;delta_pp:number|null;sales_observed_at?:string|null}
type Warehouse={id:number;code:string;name:string}
type HistoricalMonth={month:string;period_from:string;period_to:string;customer_shipping:number;customer_operation:number;kol_shipping:number;kol_operation:number;storage:number;other:number;invoice_total:number;default_rows:number;default_usd:number;original_approved:boolean}
type HistoricalObservation={months:HistoricalMonth[];covered:number;expected:number}

const p=defineProps<{warehouses:Warehouse[];warehouse:Warehouse;historicalObservation?:HistoricalObservation|null;report:{year:number;mode:string;rows:Row[];summary:{known_fee_fen:number|null;fee_months:number;ratio_months:number;weighted_ratio:number|null;comparable_sales_fen:number|null}}}>()
const base='/accounting/billing-manager/warehouse-trends',warehouse=ref(p.warehouse.id),year=ref(p.report.year),mode=ref(p.report.mode),refreshMonth=ref(p.report.year+'-01'),busy=ref(false),message=ref('')
function go(){router.get(base,{warehouse:warehouse.value,year:year.value,mode:mode.value})}
const query=computed(()=>new URLSearchParams({warehouse:String(p.warehouse.id),year:String(p.report.year),mode:p.report.mode}).toString())
const fmt=(n:number|null|undefined)=>n==null?'待核实':(n/100).toLocaleString('zh-CN',{minimumFractionDigits:2,maximumFractionDigits:2})
const pct=(n:number|null|undefined)=>n==null?'—':n.toFixed(2)+'%'
const reason=(s?:string|null)=>({bill_missing:'未上传账单',bill_pending:'账单待审核',fee_pending:'履约费用待核实',head_pending:'标准头程待核实',sales_incomplete:'官网销售额不完整',sales_missing:'官网销售额未同步',sales_nonpositive:'销售额非正数'} as Record<string,string>)[s??'']??'—'
const nativeAmount=(n?:string|null,c?:string)=>n==null?'—':(c??'')+' '+n
const label=(s:string)=>({empty:'未上传',pending:'待审核',fee_pending:'待核实',verified:'费用已核实'} as Record<string,string>)[s]??s
const amountValues=computed(()=>p.report.rows.map(r=>r.fee_fen).filter((v):v is number=>v!==null))
const ratioValues=computed(()=>p.report.rows.map(r=>r.ratio_percent).filter((v):v is number=>v!==null))
function scale(values:number[]){const hi=Math.max(0,...values),lo=Math.min(0,...values);return {hi:hi===lo?1:hi,lo}}
const moneyScale=computed(()=>scale(amountValues.value)),ratioScale=computed(()=>scale(ratioValues.value))
const y=(v:number,s:{hi:number;lo:number})=>18+(s.hi-v)/(s.hi-s.lo)*140
const x=(i:number)=>48+i*53
async function refresh(){if(busy.value)return;busy.value=true;message.value='';try{const {data}=await axios.post('/accounting/logistics-cost/refresh-sales',{month:refreshMonth.value});message.value=data.complete?'官网净销售额已核实':'已保存读取结果，销售额完整性待核实';router.reload({only:['report']})}catch(e:any){message.value=e?.response?.data?.message??'官网读取失败，未确认新快照。'}finally{busy.value=false}}
const historicalByMonth=computed(()=>new Map((p.historicalObservation?.months??[]).map(r=>[r.month,r])))
const historicalSeries=[{key:'customer',name:'客户',color:'#4e5ccc'},{key:'kol',name:'网红',color:'#267b62'}] as const
const usd4=(n:number|null)=>n===null?'—':(n/10000).toLocaleString('en-US',{minimumFractionDigits:2,maximumFractionDigits:4})
const historicalPoint=(month:string,key:'customer'|'kol')=>{
 const r=historicalByMonth.value.get(month)
 return !r?null:key==='customer'?r.customer_shipping+r.customer_operation:r.kol_shipping+r.kol_operation
}
const historicalScale=computed(()=>scale((p.historicalObservation?.months??[]).flatMap(r=>[r.customer_shipping+r.customer_operation,r.kol_shipping+r.kol_operation])))
function historicalPeriod(r:HistoricalMonth|undefined){if(!r)return '';const start=r.period_from.slice(0,7),end=r.period_to.slice(0,7);return start===end?end:start+' 至 '+end}
function historicAxis(month:string,i:number){const r=historicalByMonth.value.get(month);if(!r||r.period_from.slice(0,7)===r.period_to.slice(0,7))return (i+1)+'月';return Number(r.period_from.slice(5,7))+'–'+Number(r.period_to.slice(5,7))+'月'}
const domesticRows=computed(()=>p.report.rows.filter(r=>r.domestic_observation))
const domesticTotal=computed(()=>domesticRows.value.reduce((sum,r)=>sum+(r.domestic_observation?.total_fen??0),0))
const domesticScale=computed(()=>scale(domesticRows.value.map(r=>r.domestic_observation!.total_fen)))
async function refreshDomestic(){if(busy.value)return;busy.value=true;message.value='';try{const {data}=await axios.post(base+'/refresh-domestic',{year:p.report.year});message.value='已更新 '+data.months+' 个月国内账单分类（非正式入账）';router.reload({only:['report']})}catch(e:any){message.value=e?.response?.data?.message??'国内账单分类刷新失败，保留原有观察记录。'}finally{busy.value=false}}
</script>
<template>
<Head title="仓库费用趋势"/><AuthenticatedLayout title="仓库费用趋势" :breadcrumbs="['BYL ERP','算账','账单管理中心','仓库趋势']"><section class="mvp-page trend">
<div class="mvp-page-heading"><div><p class="mvp-kicker">FINANCE / WAREHOUSE COST TRENDS</p><h2>仓库费用趋势</h2><p>单仓结算月实际履约费 / 同月全站真实净销售额</p></div><div class="filters"><Link href="/guides/help/billing-manager-finance-v13" class="mvp-button">财务操作指南</Link><Link href="/accounting/billing-manager" class="mvp-button">返回账单管理</Link></div></div>
<div class="mvp-card panel filters"><label>仓库 <select v-model="warehouse" @change="go"><option v-for="w in warehouses" :key="w.id" :value="w.id">{{w.name}}</option></select></label><label>年份 <input type="number" min="2001" max="2099" v-model="year"/></label><label>费用口径 <select v-model="mode" @change="go"><option value="actual">实际物流费用（客户＋网红）</option><option value="customer">客户实际物流费用</option><option value="assessment">客户考核费用（含标准头程）</option></select></label><button class="mvp-button" @click="go">查询</button><a :href="base+'/export?'+query" class="mvp-button">导出 CSV</a></div>
<div class="mvp-card panel filters"><label>官网销售额快照 <input type="month" v-model="refreshMonth"/></label><button class="mvp-button" :disabled="busy" @click="refresh">核实官网净销售额</button><span>{{message}}</span></div>
<div v-if="historicalObservation" class="mvp-card panel historical-observation" data-testid="historical-billing-observation">
  <h3>{{p.warehouse.name}} · 历史账单归类（USD）</h3>
  <p class="note">此图按原件账期和已确认的历史归类绘制。账单中无法辨识客户／网红的履约费已按确认归入客户；仓租与其他费用单列，不计入客户或网红履约费。此图不代表财务审核、正式费用率或入账。</p>
  <p v-if="p.warehouse.code==='US-LA'" class="note">按账单结算月绘制，次月开票或记账不移月。未上传月份不计为 0。</p>
  <p v-if="historicalObservation.covered<historicalObservation.expected" class="note">部分当前原件已换版，已隐藏旧归类。显示 {{historicalObservation.covered}} / {{historicalObservation.expected}} 份。</p>
  <template v-if="historicalObservation.months.length">
    <p class="historical-legend"><span class="history-customer">● 客户履约（运费＋操作费）</span><span class="history-kol">● 网红履约（运费＋操作费）</span></p>
    <svg viewBox="0 0 680 195" role="img" :aria-label="p.warehouse.name + '历史账单客户与网红履约费用曲线'">
      <line x1="25" x2="665" :y1="y(0,historicalScale)" :y2="y(0,historicalScale)" stroke="#d4d8df"/>
      <g v-for="(slot,i) in report.rows" :key="slot.month">
        <template v-for="series in historicalSeries" :key="series.key">
          <line v-if="i>0 && historicalPoint(report.rows[i-1].month,series.key)!==null && historicalPoint(slot.month,series.key)!==null"
            :x1="x(i-1)" :x2="x(i)" :y1="y(historicalPoint(report.rows[i-1].month,series.key)!,historicalScale)"
            :y2="y(historicalPoint(slot.month,series.key)!,historicalScale)" :stroke="series.color" stroke-width="2.5"/>
          <circle v-if="historicalPoint(slot.month,series.key)!==null" :cx="x(i)" :cy="y(historicalPoint(slot.month,series.key)!,historicalScale)" r="4" :fill="series.color">
            <title>{{ historicalPeriod(historicalByMonth.get(slot.month)) }} {{series.name}} USD {{usd4(historicalPoint(slot.month,series.key))}}</title>
          </circle>
        </template>
        <text :x="x(i)" y="183" text-anchor="middle" font-size="12" fill="#657187">{{historicAxis(slot.month,i)}}</text>
      </g>
    </svg>
    <div class="scroll"><table><thead><tr><th>原件账期</th><th>客户运费</th><th>客户操作费</th><th>网红运费</th><th>网红操作费</th><th>仓租</th><th>其他</th><th>账单合计</th><th>划入客户</th><th>原件状态</th></tr></thead>
      <tbody><tr v-for="r in historicalObservation.months" :key="r.month">
        <td>{{historicalPeriod(r)}}</td><td>{{usd4(r.customer_shipping)}}</td><td>{{usd4(r.customer_operation)}}</td>
        <td>{{usd4(r.kol_shipping)}}</td><td>{{usd4(r.kol_operation)}}</td><td>{{usd4(r.storage)}}</td><td>{{usd4(r.other)}}</td><td>{{usd4(r.invoice_total)}}</td>
        <td>{{usd4(r.default_usd)}}<small class="block note">{{r.default_rows}} 条</small></td><td>{{r.original_approved?'已审核':'待审核'}}</td>
      </tr></tbody></table></div>
  </template>
</div>
<div v-if="p.warehouse.code==='FACTORY'" class="mvp-card panel">
<div class="filters"><h3>国内007 · 已审核账单费用分类</h3><button class="mvp-button" :disabled="busy" @click="refreshDomestic">刷新国内账单分类</button></div>
<p class="note">按已审核当前账单结算月展示。客户/网红按 ERP 类型或明确 C/K/KOL 编号归类；编号归类不代表具体订单已匹配。独立费用不纳入客户物流考核，未归属不计入客户或网红。以下为管理观察值，不代替财务核实、正式费用率或实际出库件数。</p>
<p v-if="!domesticRows.length">尚无分类结果，点击刷新国内账单分类。</p>
<template v-else>
<p>已识别合计 CNY {{fmt(domesticTotal)}} · {{domesticRows.length}} 个月 · 不含未识别工作表</p>
<svg viewBox="0 0 680 195" role="img" aria-label="国内账单已识别金额趋势"><g v-for="(r,i) in report.rows" :key="r.month"><rect v-if="r.domestic_observation" :x="x(i)-13" :y="Math.min(y(r.domestic_observation.total_fen,domesticScale),y(0,domesticScale))" width="26" :height="Math.max(1,Math.abs(y(r.domestic_observation.total_fen,domesticScale)-y(0,domesticScale)))" rx="3" fill="#7462ce"><title>{{r.month}} 已识别 {{fmt(r.domestic_observation.total_fen)}}</title></rect><text :x="x(i)" y="183" text-anchor="middle" font-size="12" fill="#657187">{{i+1}}月</text></g></svg>
<div class="scroll"><table><thead><tr><th>结算月</th><th>已识别合计</th><th>客户已归类</th><th>网红已归类</th><th>待归属履约</th><th>独立费用</th><th>4PX已识别</th><th>客户已归类 / 净销售额（观察值）</th><th>匹配证据</th><th>解析提示</th></tr></thead><tbody><tr v-for="r in domesticRows" :key="r.month"><td>{{r.month}}</td><td>{{fmt(r.domestic_observation!.total_fen)}}</td><td>{{fmt(r.domestic_observation!.customer_fen)}}<small class="block note">其中编号 {{fmt(r.domestic_observation!.source_customer_fen)}}</small></td><td>{{fmt(r.domestic_observation!.kol_fen)}}<small class="block note">其中编号 {{fmt(r.domestic_observation!.source_kol_fen)}}</small></td><td>{{fmt(r.domestic_observation!.unassigned_fen)}}</td><td>{{fmt(r.domestic_observation!.independent_fen)}}</td><td>{{fmt(r.domestic_observation!.fourpx_fen)}}<small v-if="r.domestic_observation!.fourpx_fen>1500000" class="block note">已识别金额超 ¥15,000</small></td><td>{{pct(r.domestic_observation!.observed_customer_ratio)}}<small class="block note">未含标准头程</small></td><td>{{r.domestic_observation!.matched_rows}} 行 ERP / {{r.domestic_observation!.source_coded_rows}} 行编号 / {{r.domestic_observation!.unassigned_rows}} 行待核</td><td><span v-if="r.domestic_observation!.duplicate_excluded_fen">已去重 {{fmt(r.domestic_observation!.duplicate_excluded_fen)}}；</span>{{Object.keys(r.domestic_observation!.issues).length?'仍有解析问题':'无阻断解析问题'}}<small class="block note">{{r.domestic_observation!.observed_at}}</small></td></tr></tbody></table></div>
</template></div>
<div class="tiles"><div class="mvp-card panel"><small>已核实月份金额合计</small><h2>{{fmt(report.summary.known_fee_fen)}}</h2><small>{{report.summary.fee_months}} / 12 月 · CNY</small></div><div class="mvp-card panel"><small>加权费用率</small><h2>{{pct(report.summary.weighted_ratio)}}</h2><small>{{report.summary.ratio_months}} / 12 个可比月份</small></div><div class="mvp-card panel"><small>可比月份全站销售额</small><h2>{{fmt(report.summary.comparable_sales_fen)}}</h2><small>仅每月分母使用一次</small></div></div>
<div class="charts"><div class="mvp-card panel"><h3>月度物流费用（CNY）</h3><svg viewBox="0 0 680 195" role="img" aria-label="月度物流费用柱状图"><line x1="25" x2="665" :y1="y(0,moneyScale)" :y2="y(0,moneyScale)" stroke="#d4d8df"/><g v-for="(r,i) in report.rows" :key="r.month"><rect v-if="r.fee_fen!==null" :x="x(i)-13" :y="Math.min(y(r.fee_fen,moneyScale),y(0,moneyScale))" width="26" :height="Math.max(1,Math.abs(y(r.fee_fen,moneyScale)-y(0,moneyScale)))" rx="3" fill="#7462ce"><title>{{r.month}} {{fmt(r.fee_fen)}}</title></rect><text v-else :x="x(i)" y="89" text-anchor="middle" fill="#b9bec8" font-size="12">—</text><text :x="x(i)" y="183" text-anchor="middle" font-size="12" fill="#657187">{{i+1}}月</text></g></svg></div>
<div class="mvp-card panel"><h3>物流费用 / 全站销售额（%）</h3><svg viewBox="0 0 680 195" role="img" aria-label="月度物流费用率折线图"><line x1="25" x2="665" :y1="y(0,ratioScale)" :y2="y(0,ratioScale)" stroke="#d4d8df"/><g v-for="(r,i) in report.rows" :key="r.month"><line v-if="i>0&&r.ratio_percent!==null&&report.rows[i-1].ratio_percent!==null" :x1="x(i-1)" :x2="x(i)" :y1="y(report.rows[i-1].ratio_percent!,ratioScale)" :y2="y(r.ratio_percent,ratioScale)" stroke="#399576" stroke-width="2.5"/><circle v-if="r.ratio_percent!==null" :cx="x(i)" :cy="y(r.ratio_percent,ratioScale)" r="4" fill="#399576"><title>{{r.month}} {{pct(r.ratio_percent)}}</title></circle><text v-else :x="x(i)" y="89" text-anchor="middle" fill="#b9bec8" font-size="12">—</text><text :x="x(i)" y="183" text-anchor="middle" font-size="12" fill="#657187">{{i+1}}月</text></g></svg></div></div>
<div class="mvp-card panel"><h3>月度明细</h3><div class="scroll"><table><thead><tr><th>结算月</th><th>状态 / 版本</th><th>原币账单总额</th><th>最近同步覆盖（原币）</th><th>未覆盖履约费（原币）</th><th>客户实际</th><th>网红实际</th><th>独立费用</th><th>所选口径 CNY</th><th>环比金额</th><th>环比 %</th><th>全站净销售</th><th>费用率</th><th>环比百分点</th><th>操作</th></tr></thead><tbody><tr v-for="r in report.rows" :key="r.month"><td>{{r.month}}</td><td>{{label(r.state)}} <span v-if="r.version_no">V{{r.version_no}}</span></td><td>{{nativeAmount(r.declared_amount,r.currency)}}</td><td :title="r.sync_receipt?.observed_at??''">{{nativeAmount(r.sync_receipt?.matched_native,r.sync_receipt?.currency)}} <small v-if="r.sync_receipt">{{r.sync_receipt.selected_shipments}}组</small></td><td>{{nativeAmount(r.sync_receipt?.remaining_native,r.sync_receipt?.currency)}}</td><td>{{fmt(r.customer_fen)}}</td><td>{{fmt(r.kol_fen)}}</td><td>{{fmt(r.independent_fen)}}</td><td>{{fmt(r.fee_fen)}}</td><td>{{fmt(r.delta_fen)}}</td><td>{{pct(r.delta_percent)}}</td><td :title="r.sales_observed_at??''">{{fmt(r.sales_fen)}}</td><td>{{pct(r.ratio_percent)}}<small v-if="r.ratio_reason" class="block note">{{reason(r.ratio_reason)}}</small></td><td>{{r.delta_pp==null?'—':r.delta_pp.toFixed(2)}}</td><td><Link v-if="r.version_id" :href="'/accounting/billing-manager/'+p.warehouse.id+'/'+r.month">账单详情</Link></td></tr></tbody></table></div><p class="note">同步覆盖为最近一次精确运单同步回执，不等于整月财务核实金额；未覆盖履约费不含仓租及其他独立费用。月度实际费用不含仓储、入库及实际海运等独立费用；头程考核仅使用已核实出库件数，未知不算0。年度加权比率只计算费用及销售额均完整的月份。结算月与发货月不混用；缺失月份不连线。</p></div>
</section></AuthenticatedLayout>
</template>
<style scoped>
.trend{display:grid;grid-template-columns:minmax(0,1fr);width:100%;max-width:100%;min-width:0;gap:14px;color:#172238}.panel{padding:16px}.filters{display:flex;align-items:center;gap:12px;flex-wrap:wrap;font-size:13px}.filters input,.filters select{padding:7px;border:1px solid #dfe3e9;border-radius:6px;color:#172238;background:white}.tiles{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px}.tiles h2{font-size:24px;margin:6px 0}.tiles small,.note{font-size:12px;color:#657187}.charts{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}.panel h3{font-weight:650;font-size:16px;margin-bottom:12px}.scroll{overflow:auto}table{width:100%;min-width:1200px;border-collapse:collapse;font-size:12px}th,td{padding:10px 8px;text-align:left;border-bottom:1px solid #e5e8ed}th{background:#f6f7fa}a{color:#6854c8}@media(max-width:900px){.charts,.tiles{grid-template-columns:1fr}}
.historical-legend{display:flex;flex-wrap:wrap;gap:16px;font-size:13px}.history-customer{color:#4e5ccc}.history-kol{color:#267b62}.historical-observation{min-width:0;max-width:100%}.historical-observation svg{width:100%;max-height:260px}</style>
