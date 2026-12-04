<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3'
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue'
type Metric = {name:string;data_bytes:number;index_bytes:number;bytes:number}
type Maintenance = {at:string;mode:string;results:{table:string;candidate_batch:number;archived?:number}[]}
const props = defineProps<{health:{driver:string;measured_at:string;data_bytes:number|null;index_bytes:number|null;total_bytes:number|null;table_count:number|null;top_tables:Metric[];daily_growth_bytes:number|null;last_maintenance:Maintenance|null;schedule_enabled:boolean;apply_enabled:boolean;mirror_configured:boolean;retention:Record<string,number>}}>()
const mb=(v:number|null)=>v===null?'—':(v/1000000).toFixed(1)+' MB'
const growth=(v:number|null)=>v===null?'待积累':(v>0?'+':'')+mb(v)
const titles:Record<string,string>={audit_records:'订单自动审计归档',sync_run_items:'自动同步成功明细',warehouse_stock_read_events:'重复正常库存读取',shipout_oms_readbacks:'重复 OMS 读取'}
const date=(v:string)=>new Date(v).toLocaleString('zh-CN',{hour12:false})
const mode=(v:string)=>({preview:'只读预览',apply:'已归档',failed:'失败，需检查'} as Record<string,string>)[v]||v
</script>
<template>
  <Head title="数据库健康管理 · BYL ERP"/>
  <AuthenticatedLayout title="数据库健康管理" :breadcrumbs="['BYL ERP','设置','数据库健康管理']">
    <section class="mvp-page lifecycle-page">
      <div class="mvp-page-heading"><div><p class="mvp-kicker">DATABASE HEALTH</p><h2>数据库健康管理</h2><p>容量、增长及自动归档状态。仅管理员可见，本页不执行删除。</p></div><Link class="erp-btn" href="/settings/backup">数据库备份</Link></div>
      <div class="health-grid">
        <article class="mvp-card metric"><span>当前容量</span><strong>{{ mb(props.health.total_bytes) }}</strong><small>数据 {{ mb(props.health.data_bytes) }} · 索引 {{ mb(props.health.index_bytes) }}</small></article>
        <article class="mvp-card metric"><span>日均容量变化</span><strong>{{ growth(props.health.daily_growth_bytes) }}</strong><small>根据实际历史采样计算</small></article>
        <article class="mvp-card metric"><span>数据库表</span><strong>{{ props.health.table_count ?? '—' }}</strong><small>{{ props.health.driver==='mysql'?'MySQL 数据及索引估算':'SQLite 验收环境 · 文件页估算' }}</small></article>
      </div>
      <article class="mvp-card">
        <h3>容量分布</h3><p class="muted">采样：{{ date(props.health.measured_at) }}</p>
        <div v-if="props.health.top_tables.length" class="table-wrap">
          <table><thead><tr><th>数据表</th><th>数据</th><th>索引</th><th>总占用</th></tr></thead><tbody><tr v-for="row in props.health.top_tables" :key="row.name"><td>{{ row.name }}</td><td>{{ mb(row.data_bytes) }}</td><td>{{ mb(row.index_bytes) }}</td><td><strong>{{ mb(row.bytes) }}</strong><div class="bar"><span :style="{width:Math.min(100,row.bytes/Math.max(1,props.health.total_bytes||1)*100)+'%'}"/></div></td></tr></tbody></table>
        </div><p v-else class="muted">当前数据库不提供 MySQL 逐表容量统计。</p>
      </article>
      <article class="mvp-card">
        <h3>自动维护策略</h3>
        <div class="policy"><span>每日检查</span><strong>{{ props.health.schedule_enabled?'已启用':'已关闭' }}</strong></div>
        <div class="policy"><span>归档后在线清理</span><strong>{{ props.health.apply_enabled?'已授权启用':'未启用（只读预览）' }}</strong></div>
        <div class="policy"><span>第二归档位置</span><strong>{{ props.health.mirror_configured?'已配置（以运行校验为准）':'未配置' }}</strong></div>
        <div v-for="(days,key) in props.health.retention" :key="key" class="policy"><span>{{ titles[key]||key }}</span><strong>{{ days }} 天后按白名单归档</strong></div>
        <p class="muted">订单、财务、员工审计及未解决异常长期保留。库存和 OMS 只归档满足重复证据规则的记录。</p>
        <div v-if="props.health.last_maintenance" class="maintenance"><strong>最近维护：{{ mode(props.health.last_maintenance.mode) }}</strong><small>{{ date(props.health.last_maintenance.at) }}</small><div v-for="result in props.health.last_maintenance.results" :key="result.table" class="policy"><span>{{ titles[result.table]||result.table }}</span><span>候选 {{ result.candidate_batch }} · 已归档 {{ result.archived??0 }}</span></div></div>
        <p v-else class="muted">暂无维护采样，首次调度后显示真实结果。</p>
      </article>
    </section>
  </AuthenticatedLayout>
</template>
<style scoped>
.lifecycle-page{display:grid;gap:var(--byl-space-16)}.health-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:var(--byl-space-12)}.metric{display:grid;gap:8px;align-content:start}.metric span,.muted,.metric small,.maintenance small{color:var(--byl-text-muted)}.metric strong{font-size:clamp(20px,3vw,32px);font-weight:600;letter-spacing:-.03em}.mvp-card h3{margin:0 0 8px}.table-wrap{overflow:auto}table{width:100%;border-collapse:collapse;font-size:13px}th,td{text-align:left;padding:9px 10px;border-bottom:1px solid var(--byl-border-subtle);white-space:nowrap}th{color:var(--byl-text-muted);font-weight:500}.bar{height:5px;margin-top:5px;background:var(--byl-surface-raised,var(--byl-border-subtle));border-radius:8px;overflow:hidden}.bar span{display:block;height:100%;background:#688caa}.policy{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:9px 0;border-bottom:1px solid var(--byl-border-subtle);font-size:13px}.policy strong{font-weight:500}.maintenance{margin-top:16px;display:grid;gap:6px}@media(max-width:780px){.health-grid{grid-template-columns:1fr}.policy{flex-wrap:wrap}}
</style>
