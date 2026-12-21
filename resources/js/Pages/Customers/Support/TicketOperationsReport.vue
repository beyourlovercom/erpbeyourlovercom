<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3'
import { computed, ref, watch } from 'vue'
import AuthenticatedLayout from '../../../Layouts/AuthenticatedLayout.vue'
import { label } from './ticketWorkbenchLabels'
import TicketOverviewGrid from './TicketOverviewGrid.vue'
const props = defineProps<{view:'overview'|'report';overview?:InstanceType<typeof TicketOverviewGrid>['$props']['overview']|null;report:{
  period:'week'|'month';week:string|null;month:string|null;current_week:string;current_month:string;partial_period:boolean;local_start:string;local_last_day:string;local_cutoff:string;
  tickets_opened:number;tickets_carried:number;tickets_completed:number;tickets_remaining:number;tickets_reopened:number;tickets_history_unknown:number;diagnoses_recorded:number;diagnosis_categories:{key:string;count:number}[];
  factory:{records:number;registered_units:number}|null;
  loss:{recorded:number;completed:number;remaining_at_cutoff:number}|null;
}}>()
const period = ref(props.report.period)
const selectedYear = ref(0)
const selectedNumber = ref(0)
const reportValue = computed(() => props.report.week ?? props.report.month ?? props.report.current_week)
const maxYear = computed(() => Number((period.value === 'week' ? props.report.current_week : props.report.current_month).slice(0,4)))
const maxNumber = computed(() => selectedYear.value === maxYear.value
  ? Number((period.value === 'week' ? props.report.current_week : props.report.current_month).slice(-2))
  : period.value === 'week' ? 53 : 12)
watch(period, next => {
  const value = next === props.report.period ? reportValue.value : next === 'week' ? props.report.current_week : props.report.current_month
  selectedYear.value = Number(value.slice(0,4))
  selectedNumber.value = Number(value.slice(-2))
}, {immediate:true})
watch(maxNumber, max => { if (selectedNumber.value > max) selectedNumber.value = max })
const categories = computed(() => props.report.diagnosis_categories.filter(row => row.count > 0))
const peakCategory = computed(() => Math.max(1, ...categories.value.map(item => item.count)))
const refresh = () => {
  const number = String(selectedNumber.value).padStart(2,'0')
  router.get('/ticket-os/reports', period.value === 'week'
    ? {period:'week',week:selectedYear.value+'-W'+number}
    : {period:'month',month:selectedYear.value+'-'+number})
}
const selectionApplied = computed(() => period.value === props.report.period &&
    selectedYear.value === Number(reportValue.value.slice(0,4)) &&
    selectedNumber.value === Number(reportValue.value.slice(-2)))
const exportQuery = computed(() => 'period='+props.report.period+'&'+props.report.period+'='+encodeURIComponent(reportValue.value))
const exportUrl = computed(() => '/ticket-os/reports/export?'+exportQuery.value)
const factoryExportUrl = computed(() => '/ticket-os/factory-cases/export-csv?'+exportQuery.value)
const lossExportUrl = computed(() => '/ticket-os/lost-parcels/export-csv?'+exportQuery.value)
</script>
<template>
  <Head :title="view==='overview'?'工单总表':'工单报表'"/>
  <AuthenticatedLayout title="工单报表" :breadcrumbs="['BYL ERP','工单中心','工单报表']">
    <div class="erp-form-page"><div class="erp-form-content">
      <div class="erp-form-header-row"><div><h1 class="erp-form-title">{{view==='overview'?'工单总表':'工单报表'}}</h1>
      <p class="erp-form-subtitle">按北京时间统计。仅含有权查看的 ERP 已登记记录；0 不代表历史未发生。</p></div>
        <div class="report-actions"><Link class="erp-btn erp-btn-secondary" href="/ticket-os">返回工单中心</Link><a v-if="view==='report' && selectionApplied" class="erp-btn erp-btn-secondary" :href="exportUrl">导出本期 CSV</a><button v-else-if="view==='report'" disabled class="erp-btn erp-btn-secondary">请先查看所选周期再导出</button></div>
      </div>
      <nav class="report-tabs" aria-label="工单管理报表">
        <Link href="/ticket-os/reports?view=overview" :class="{active:view==='overview'}">工单总表</Link>
        <Link :href="'/ticket-os/reports?view=report&'+exportQuery" :class="{active:view==='report'}">周/月报表</Link>
      </nav>
      <TicketOverviewGrid v-if="view==='overview' && overview" :overview="overview" :report="report"/>
      <template v-else>
      <article class="erp-form-card">
        <form class="report-filters" @submit.prevent="refresh">
          <label for="ticket-report-period">统计方式</label>
          <select id="ticket-report-period" v-model="period" class="erp-select">
            <option value="week">按周</option><option value="month">按月</option>
          </select>
          <label for="ticket-report-year">年份</label>
          <input id="ticket-report-year" v-model.number="selectedYear" class="erp-input" type="number" min="2000" :max="maxYear" required/>
          <label for="ticket-report-number">{{ period === 'week' ? '周次' : '月份' }}</label>
          <select id="ticket-report-number" v-model="selectedNumber" class="erp-select" required>
            <option v-for="n in maxNumber" :key="n" :value="n">{{ period === 'week' ? '第 '+n+' 周' : n+' 月' }}</option>
          </select>
          <button class="erp-btn erp-btn-secondary" type="submit">查看</button>
        </form>
        <p v-if="$page.props.errors?.week" role="alert">{{ $page.props.errors.week }}</p>
        <p v-if="$page.props.errors?.month" role="alert">{{ $page.props.errors.month }}</p>
        <p>{{ reportValue.slice(0,4) }} 年 {{ report.period === 'week' ? '第 '+Number(reportValue.slice(-2))+' 周' : Number(reportValue.slice(-2))+' 月' }}
          （{{ report.local_start.slice(0,10) }} 至 {{ report.local_last_day }}）</p>
        <p v-if="report.partial_period">本期尚未结束，统计截至 {{report.local_cutoff.slice(0,16).replace('T',' ')}}（北京时间）。</p>
      </article>
      <div class="report-grid">
        <article class="erp-form-card">
          <h2 class="erp-form-card-title">客服工单</h2>
          <dl><dt>期初结转</dt><dd>{{report.tickets_carried}}</dd><dt>本期新增</dt><dd>{{report.tickets_opened}}</dd><dt>本期完结（次数）</dt><dd>{{report.tickets_completed}}</dd><dt>期末待办</dt><dd>{{report.tickets_remaining}}</dd><dt v-if="report.tickets_reopened">本期重开（次数）</dt><dd v-if="report.tickets_reopened">{{report.tickets_reopened}}</dd><dt>诊断记录</dt><dd>{{report.diagnoses_recorded}}</dd></dl>
          <p v-if="report.tickets_history_unknown" role="status">{{report.tickets_history_unknown}} 张工单缺少足够状态历史，未计入历史结转、完结及待办；本期新增仍按创建事实统计，暂不可强制对账。</p>
          <p v-else>期初结转 + 本期新增 + 本期重开 = 本期完结 + 期末待办（重开、完结按实际状态转换次数）。</p>
          <p>CSV 每张工单一行。历史状态截至选定周期；主题、负责人及现有有效订单关联以当前记录为准（周期截止前已建立）。无法确认的历史邮件、处理结果等留空。</p>
          <ul v-if="categories.length" class="category-list" aria-label="诊断分类">
            <li v-for="item in categories" :key="item.key">
              <span>{{label(item.key)}}</span><span class="category-track" aria-hidden="true"><span :style="{width: (100 * item.count / peakCategory) + '%'}"></span></span><strong>{{item.count}}</strong>
            </li>
          </ul>
        </article>
        <article class="erp-form-card">
          <h2 class="erp-form-card-title">工厂补产品</h2>
          <dl v-if="report.factory"><dt>本期登记</dt><dd>{{report.factory.records}}</dd><dt>登记需补件数（不代表已补）</dt><dd>{{report.factory.registered_units}}</dd></dl>
          <p v-else>数据源未启用。</p>
          <a v-if="report.factory && selectionApplied" :href="factoryExportUrl" class="erp-btn erp-btn-secondary">下载本期工厂质量总表 CSV</a>
          <p v-if="report.factory">按本期登记汇总，未登记补偿进度留空。</p>
        </article>
        <article class="erp-form-card">
          <h2 class="erp-form-card-title">物流丢件</h2>
          <dl v-if="report.loss"><dt>本期新增</dt><dd>{{report.loss.recorded}}</dd><dt>本期标记已完结（含以前登记）</dt><dd>{{report.loss.completed}}</dd><dt>截至本期仍未完结</dt><dd>{{report.loss.remaining_at_cutoff}}</dd></dl>
          <p v-else>丢件数据源未启用，或当前账号没有物流查看权限。</p>
          <a v-if="report.loss && selectionApplied" :href="lossExportUrl" class="erp-btn erp-btn-secondary">下载本期物流丢件总表 CSV</a>
          <p v-if="report.loss">含期初未完结及本期新增，状态按周期截止计算。</p>
        </article>
      </div>
      </template>
    </div></div>
  </AuthenticatedLayout>
</template>
<style scoped>
.report-tabs{display:flex;gap:12px;border-bottom:1px solid #dce5df;margin-bottom:14px}.report-tabs a{padding:8px 13px;color:#62746a;text-decoration:none;border-bottom:2px solid transparent}.report-tabs a.active{border-color:#17745d;color:#166553;font-weight:650}.report-filters{display:flex;align-items:center;gap:8px;flex-wrap:wrap}.report-filters .erp-input,.report-filters .erp-select{width:auto}.report-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,225px),1fr));gap:12px;margin-top:12px}dl{display:grid;grid-template-columns:1fr auto;gap:10px 14px}dd{margin:0;font-weight:600}
.report-actions{display:flex;flex-wrap:wrap;gap:8px}.category-list{list-style:none;display:grid;gap:9px;padding:10px 0 0;margin:8px 0 0;border-top:1px solid #dfe5e7}.category-list li{display:grid;grid-template-columns:minmax(5em,max-content) minmax(2em,1fr) 2ch;align-items:center;gap:10px}.category-track{height:6px;background:#ece8f7;border-radius:8px;overflow:hidden}.category-track>span{display:block;height:100%;background:#7962b6;border-radius:inherit}</style>
