<script setup lang="ts">
import { Head,Link,router,useForm } from '@inertiajs/vue3'
import { computed,ref } from 'vue'
import AuthenticatedLayout from '../../../Layouts/AuthenticatedLayout.vue'
import { label } from './ticketWorkbenchLabels'
import { claimKind,claimState,money } from './claimLabels'
type Period={mode:string;from:string;to:string;timezone:string}
type Staff={user_id:number;name:string;handled:number;created:number;resolved:number;closed:number;reopened:number;notes:number;diagnoses:number;avg_resolution_hours:number|null}
type Quality={sku:string|null;category:string;responsibility:string;events:number;tickets:number}
type MoneyRow={currency:string;count:number;opening_confirmed_due:number;opening_unconfirmed:number;period_prepared:number;period_submitted:number;period_confirmed:number;period_received:number;cash_received:number;offset_received:number;ending_confirmed_due:number;ending_unconfirmed:number}
type ClaimRow={id:number;kind:string;target:string;root_number:string;replacement_number:string;sku:string|null;tracking:string|null;state:string;currency:string|null;carry:boolean;requested:number;confirmed:number;received:number;ending_confirmed_due:number;ending_unconfirmed:number}
const props=defineProps<{operations:{period:Period;summary:{new:number;resolved:number;closed:number;reopened:number;diagnoses:number};staff:Staff[];quality:Quality[]};claims:{rows:ClaimRow[];row_count:number;totals:MoneyRow[];snapshot_id?:number;snapshot_created_at?:string}|null;targets:{kind:string;id:number;name:string}[];options:{kind?:string;target_id?:number;snapshot_id?:number};canFreeze:boolean;snapshot:{id:number;month:string;created_at:string}|null}>()
const mode=ref(props.operations.period.mode)
const from=ref(props.operations.period.from)
const to=ref(props.operations.period.to)
const kind=ref(props.options.kind??'all')
const target=ref(props.options.target_id??0)
const snap=ref(props.options.snapshot_id??0)
const targets=computed(()=>props.targets.filter(t=>t.kind===kind.value))
const applied=computed(()=>({mode:props.operations.period.mode,from:props.operations.period.from,to:props.operations.period.to,kind:props.options.kind??'all',target_id:props.options.target_id??0,snapshot_id:props.options.snapshot_id??0}))
const params=(o:Record<string,string|number>)=>new URLSearchParams(Object.entries(o).filter(([,v])=>v!==0&&v!=='').map(([k,v])=>[k,String(v)])).toString()
const query=()=>({mode:mode.value,from:from.value,to:to.value,kind:kind.value,target_id:target.value,snapshot_id:snap.value})
const load=()=>router.get('/ticket-os/reports',Object.fromEntries(Object.entries(query()).filter(([,v])=>v!==0)),{preserveState:false})
const exportUrl=(report:string)=>'/ticket-os/reports/export?'+params({...applied.value,report})
const canExportExternal=computed(()=>applied.value.kind!=='all'&&applied.value.target_id>0)
const freeze=useForm({mode:'month',from:props.operations.period.from})
const confirmFreeze=ref(false)
const saveFreeze=()=>freeze.post('/ticket-os/reports/freeze',{onSuccess:()=>{confirmFreeze.value=false}})
</script>
<template>
<Head title="工单统计与月度对账"/>
<AuthenticatedLayout title="工单统计与月度对账" :breadcrumbs="['BYL ERP','工单中心','工单统计与月度对账']"><div class="erp-form-page"><div class="erp-form-content">
<div class="erp-form-header-row"><div><h1 class="erp-form-title">工单统计与月度对账</h1><p class="erp-form-subtitle">北京时间 · 按 ERP 登记时间统计 · 实际赔付发生日期另列</p></div><div class="erp-form-header-actions page-header-actions"><Link href="/ticket-os" class="erp-btn erp-btn-secondary">全部工单</Link><a :href="exportUrl('operations')" class="erp-btn erp-btn-secondary">导出工单统计 Excel</a></div></div>
<article class="erp-form-card"><form class="filters" @submit.prevent="load"><label>统计周期<select v-model="mode" aria-label="统计周期" class="erp-select" @change="snap=0"><option value="week">周报（周一至周日）</option><option value="month">自然月</option><option value="custom">自定义日期</option></select></label><label>起始日期 / 所在周期<input v-model="from" type="date" class="erp-input" required @change="snap=0"/></label><label v-if="mode==='custom'">结束日期<input v-model="to" type="date" class="erp-input" required @change="snap=0"/></label><template v-if="claims"><label>追偿类型<select v-model="kind" aria-label="追偿类型" class="erp-select" @change="target=0"><option value="all">内部全部</option><option value="factory">工厂费用追偿</option><option value="logistics">物流丢件追偿</option></select></label><label v-if="kind!=='all'">指定工厂或原仓库<select v-model.number="target" aria-label="指定追偿对象" class="erp-select"><option :value="0">内部全部对象</option><option v-for="t in targets" :key="t.id" :value="t.id">{{t.name}}</option></select></label><label v-if="snapshot">报表版本<select v-model.number="snap" aria-label="报表版本" class="erp-select"><option :value="0">实时重算</option><option :value="snapshot.id">已冻结月度快照 #{{snapshot.id}}</option></select></label></template><button class="erp-btn erp-btn-primary">查询报表</button></form>
<p>当前报表期间：{{operations.period.from}} 至 {{operations.period.to}}。当前周/月仅统计截至今日；修改条件后请先查询再下载。</p></article>
<div class="stats"><article v-for="(n,k) in {'新增工单':operations.summary.new,'发生解决':operations.summary.resolved,'发生关闭':operations.summary.closed,'发生重开':operations.summary.reopened,'归因记录':operations.summary.diagnoses}" :key="k" class="erp-form-card"><small>{{k}}</small><strong>{{n}}</strong></article></div>
<article class="erp-form-card"><h2 class="erp-form-card-title">员工处理统计</h2><p>按审计操作人归属；解决/关闭/重开为操作次数，处理工单数去重。平均解决小时为创建至该次解决，不代表首次响应。</p><div class="wrap"><table><thead><tr><th>员工</th><th>处理工单数</th><th>创建</th><th>解决</th><th>关闭</th><th>重开</th><th>备注</th><th>归因</th><th>平均解决小时</th></tr></thead><tbody><tr v-for="s in operations.staff" :key="s.user_id"><td>{{s.name}}</td><td>{{s.handled}}</td><td>{{s.created}}</td><td>{{s.resolved}}</td><td>{{s.closed}}</td><td>{{s.reopened}}</td><td>{{s.notes}}</td><td>{{s.diagnoses}}</td><td>{{s.avg_resolution_hours??'—'}}</td></tr><tr v-if="!operations.staff.length"><td colspan="9">暂无记录</td></tr></tbody></table></div></article>
<article class="erp-form-card"><h2 class="erp-form-card-title">SKU 质量及责任统计</h2><p>记录数及涉及工单数，不等于销量故障率；尚未接入销售分母。</p><div class="wrap"><table><thead><tr><th>SKU</th><th>分类</th><th>责任方</th><th>归因记录数</th><th>涉及工单数</th></tr></thead><tbody><tr v-for="(r,i) in operations.quality" :key="i"><td>{{r.sku??'未定位'}}</td><td>{{label(r.category)}}</td><td>{{label(r.responsibility)}}</td><td>{{r.events}}</td><td>{{r.tickets}}</td></tr><tr v-if="!operations.quality.length"><td colspan="5">暂无记录</td></tr></tbody></table></div></article>
<template v-if="claims">
<article class="erp-form-card"><div class="report-header"><h2 class="erp-form-card-title">分币种追偿对账</h2><a :href="exportUrl('claims')" class="erp-btn erp-btn-secondary">导出内部对账 Excel</a><a v-if="canExportExternal" :href="exportUrl('external')" class="erp-btn erp-btn-primary">导出指定对象 Excel</a></div>
<p v-if="!canExportExternal">对外清单必须先选择一个工厂或原发货仓库并查询。待核定记录不会进入对外文件。</p>
<p v-if="claims.snapshot_id">当前为冻结快照 #{{claims.snapshot_id}} · {{claims.snapshot_created_at}}；工单统计仍为实时重算。</p>
<p v-else>当前为实时重算；历史余额根据登记事件重放，不使用今天的赔付状态。</p>
<div v-if="canFreeze&&!snapshot"><label><input v-model="confirmFreeze" type="checkbox"/> 已核对完整自然月，确认冻结内部追偿快照（不可覆盖）</label> <button class="erp-btn erp-btn-secondary" :disabled="!confirmFreeze||freeze.processing" @click="saveFreeze">冻结月度快照</button></div>
<div class="wrap"><table><thead><tr><th>币种</th><th>期初已确认未赔</th><th>期初待确认</th><th>本期核定</th><th>本期已提交</th><th>本期确认</th><th>本期登记赔付</th><th>现金</th><th>抵扣</th><th>期末已确认未赔</th><th>期末待确认</th></tr></thead><tbody><tr v-for="t in claims.totals" :key="t.currency"><td>{{t.currency==='UNVERIFIED'?'待核定币种':t.currency}}</td><td v-for="(v,i) in [t.opening_confirmed_due,t.opening_unconfirmed,t.period_prepared,t.period_submitted,t.period_confirmed,t.period_received,t.cash_received,t.offset_received,t.ending_confirmed_due,t.ending_unconfirmed]" :key="i">{{money(v,t.currency==='UNVERIFIED'?null:t.currency)}}</td></tr><tr v-if="!claims.totals.length"><td colspan="11">暂无追偿数据</td></tr></tbody></table></div></article>
<article class="erp-form-card"><h2 class="erp-form-card-title">追偿明细与历史结转</h2><p>预览最多100条；共 {{claims.row_count}} 条。Excel 包含当前范围全部记录（超过安全上限会要求缩小范围，不截断）。</p><div class="wrap"><table><thead><tr><th>追偿编号</th><th>类型</th><th>对象</th><th>原单号</th><th>SKU/原运单</th><th>期末状态</th><th>结转</th><th>申请</th><th>确认</th><th>累计赔付</th><th>期末已确认未赔</th></tr></thead><tbody><tr v-for="c in claims.rows" :key="c.id"><td><Link :href="'/ticket-os/claims/'+c.id">CLM-{{c.id}}</Link></td><td>{{claimKind(c.kind)}}</td><td>{{c.target}}</td><td>{{c.root_number}}</td><td>{{c.sku??c.tracking??'—'}}</td><td>{{claimState(c.state)}}</td><td>{{c.carry?'是':'否'}}</td><td>{{money(c.requested,c.currency)}}</td><td>{{money(c.confirmed,c.currency)}}</td><td>{{money(c.received,c.currency)}}</td><td>{{money(c.ending_confirmed_due,c.currency)}}</td></tr><tr v-if="!claims.rows.length"><td colspan="11">暂无记录</td></tr></tbody></table></div></article>
</template>
</div></div></AuthenticatedLayout>
</template>
<style scoped>.filters,.report-header{display:flex;align-items:end;gap:12px;flex-wrap:wrap}.filters label{display:grid;gap:5px}.report-header{align-items:center}.report-header h2{flex:1}.stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(120px,1fr));gap:8px}.stats article{display:grid;gap:5px}.stats strong{font-size:23px}.wrap{overflow:auto}table{border-collapse:collapse;width:100%;font-size:13px;text-align:left;white-space:nowrap}th,td{border-bottom:1px solid #dfe5e7;padding:9px 8px}</style>
