<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import AuthenticatedLayout from '../../../Layouts/AuthenticatedLayout.vue'
import { label } from './ticketWorkbenchLabels'
const props = defineProps<{report:{
  month:string;current_month:string;partial_month:boolean;local_cutoff:string;
  tickets_opened:number;diagnoses_recorded:number;diagnosis_categories:{key:string;count:number}[];
  factory:{records:number;registered_units:number}|null;
  loss:{recorded:number;completed:number;remaining_at_cutoff:number}|null;
}}>()
const selectedMonth = ref(props.report.month)
const categories = computed(() => props.report.diagnosis_categories.filter(row => row.count > 0))
const peakCategory = computed(() => Math.max(1, ...categories.value.map(item => item.count)))
const refresh = () => router.get('/ticket-os/reports',{month:selectedMonth.value})
</script>
<template>
  <Head title="工单月度统计"/>
  <AuthenticatedLayout title="工单月度统计" :breadcrumbs="['BYL ERP','工单中心','月度统计']">
    <div class="erp-form-page"><div class="erp-form-content">
      <div class="erp-form-header-row"><div><h1 class="erp-form-title">工单月度统计</h1>
      <p class="erp-form-subtitle">按北京时间统计。仅含有权查看的 ERP 已登记记录；0 不代表历史未发生。</p></div>
        <div class="report-actions"><Link class="erp-btn erp-btn-secondary" href="/ticket-os">返回工单中心</Link><a class="erp-btn erp-btn-secondary" :href="'/ticket-os/reports/export?month='+report.month">导出本期 XLSX</a></div>
      </div>
      <article class="erp-form-card">
        <form class="report-filters" @submit.prevent="refresh">
          <label for="ticket-report-month">统计月份</label>
          <input id="ticket-report-month" v-model="selectedMonth" class="erp-input" type="month" min="2000-01" :max="report.current_month" required/>
          <button class="erp-btn erp-btn-secondary" type="submit">查看</button>
        </form>
        <p v-if="report.partial_month">当月尚未结束，截止 {{report.local_cutoff.slice(0,16).replace('T',' ')}}（北京时间）。</p>
      </article>
      <div class="report-grid">
        <article class="erp-form-card">
          <h2 class="erp-form-card-title">客服工单</h2>
          <dl><dt>新开工单</dt><dd>{{report.tickets_opened}}</dd><dt>诊断记录</dt><dd>{{report.diagnoses_recorded}}</dd></dl>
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
        </article>
        <article class="erp-form-card">
          <h2 class="erp-form-card-title">物流丢件</h2>
          <dl v-if="report.loss"><dt>本期新增</dt><dd>{{report.loss.recorded}}</dd><dt>本期标记已完结（含以前登记）</dt><dd>{{report.loss.completed}}</dd><dt>截至本期仍未完结</dt><dd>{{report.loss.remaining_at_cutoff}}</dd></dl>
          <p v-else>丢件数据源未启用，或当前账号没有物流查看权限。</p>
        </article>
      </div>
    </div></div>
  </AuthenticatedLayout>
</template>
<style scoped>
.report-filters{display:flex;align-items:center;gap:8px;flex-wrap:wrap}.report-filters .erp-input{width:auto}.report-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,225px),1fr));gap:12px;margin-top:12px}dl{display:grid;grid-template-columns:1fr auto;gap:10px 14px}dd{margin:0;font-weight:600}
.report-actions{display:flex;flex-wrap:wrap;gap:8px}.category-list{list-style:none;display:grid;gap:9px;padding:10px 0 0;margin:8px 0 0;border-top:1px solid #dfe5e7}.category-list li{display:grid;grid-template-columns:minmax(5em,max-content) minmax(2em,1fr) 2ch;align-items:center;gap:10px}.category-track{height:6px;background:#ece8f7;border-radius:8px;overflow:hidden}.category-track>span{display:block;height:100%;background:#7962b6;border-radius:inherit}</style>
