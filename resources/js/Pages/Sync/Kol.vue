<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import GlobalGridTemplates from '../../Components/DataGrid/GlobalGridTemplates.vue'
import type {TemplateRow} from '../../Components/DataGrid/GridTemplateCell'
import type {ColDef} from 'ag-grid-community'
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue'
import { pilotPageLayout } from '../../lib/workspaceKeepAlivePilot'
const PageLayout = pilotPageLayout(AuthenticatedLayout)
const inPilotHost = PageLayout !== AuthenticatedLayout

type Platform = { key: string; label: string; status: string; last_sync_at: string | null }
defineProps<{ platforms: Platform[]; orderRegistryPilotEnabled?:boolean }>()
const col=(colId:string,headerName:string,width:number,read:(r:Platform)=>unknown,extra:Partial<ColDef<TemplateRow>>={}):ColDef<TemplateRow>=>({colId,headerName,width,valueGetter:p=>p.data?read(p.data as unknown as Platform):null,...extra})
const columns=[
 col('label','平台',170,r=>r.label),col('status','连接状态',160,r=>r.status==='not_configured'?'未配置':r.status),
 col('last_sync_at','最后同步',190,r=>r.last_sync_at??'尚未同步'),
 col('policy','数据原则',320,()=> '平台 Snapshot 不直接覆盖人工字段'),
 col('key','平台代码',130,r=>r.key,{initialHide:true}),
]
</script>

<template>
  <Head v-if="!inPilotHost" title="同步网红 · BYL ERP" />
  <PageLayout title="同步网红" :breadcrumbs="['BYL ERP', '同步', '同步网红']">
    <section class="mvp-page">
      <div class="mvp-page-heading"><div><p class="mvp-kicker">KOL SYNC</p><h2>同步网红</h2><p>从外部社交平台同步网红公开资料和平台指标，人工维护字段保持独立。</p></div></div>
      <GlobalGridTemplates v-if="orderRegistryPilotEnabled" namespace="grid.sync.kol.platforms.v2" title="平台连接" :columns="columns" :rows="platforms" :required-column-ids="[]" :default-pinned-right="0" :show-search="false" row-identity-key="key" cell-text-selection/>
      <div v-else class="mvp-table-wrap"><table class="mvp-table">
        <thead><tr><th>平台</th><th>连接状态</th><th>最后同步</th><th>数据原则</th></tr></thead>
        <tbody>
          <tr v-for="platform in platforms" :key="platform.key">
            <td>{{ platform.label }}</td><td><span class="mvp-status">{{ platform.status === 'not_configured' ? '未配置' : platform.status }}</span></td>
            <td>{{ platform.last_sync_at ?? '尚未同步' }}</td><td>平台 Snapshot 不直接覆盖人工字段</td>
          </tr>
        </tbody>
      </table></div>
      <a class="mvp-button" href="/sync">返回同步总览</a>
    </section>
  </PageLayout>
</template>
