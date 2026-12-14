<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3'
import { ref } from 'vue'
import GlobalGridTemplates from '../../../Components/DataGrid/GlobalGridTemplates.vue'
import type { TemplateRow } from '../../../Components/DataGrid/GridTemplateCell'
import type { ColDef } from 'ag-grid-community'
import AuthenticatedLayout from '../../../Layouts/AuthenticatedLayout.vue'
import { pilotPageLayout } from '../../../lib/workspaceKeepAlivePilot'
const PageLayout = pilotPageLayout(AuthenticatedLayout)
const inPilotHost = PageLayout !== AuthenticatedLayout
import StatusBar from '../../../Components/Logistics/StatusBar.vue'

type CurrencyCost = { currency: string; total: number; average: number | null; shipments: number }
type Carrier = { id: number; name: string; display_name: string; aftership_slug?: string; aftership_needs_review?: boolean; is_active: boolean; shipment_count: number; chargeable_weight_kg: number | null; chargeable_weight_coverage: number; costs_by_currency: CurrencyCost[]; this_month_count: number; last_shipped_at: string | null }
const props = defineProps<{ carriers: Carrier[]; canOperate: boolean; orderRegistryPilotEnabled?:boolean; statusBar?: {key:string;label:string;url:string;count:number}[] }>()
const createOpen = ref(false)
const form = useForm({ name: '', aftership_slug: '' })
const createCarrier = () => form.post('/logistics/carriers', { preserveScroll: true, onSuccess: () => { form.reset(); createOpen.value = false } })
const money = (costs: CurrencyCost[]) => costs.length === 0 ? '—' : costs.map((row) => `${row.currency === 'UNSPECIFIED' ? '未标币种' : row.currency} ${row.total.toFixed(2)}`).join(' / ')
const dateTime = (value: string | null) => value ? new Date(value).toLocaleString() : '—'
const col=(colId:string,headerName:string,width:number,read:(c:Carrier)=>unknown,extra:Partial<ColDef<TemplateRow>>={}):ColDef<TemplateRow>=>({colId,headerName,width,valueGetter:p=>p.data?read(p.data as unknown as Carrier):null,...extra})
const carrierColumns=[
 col('name','物流商',210,c=>c.display_name),
 col('aftership_slug','AfterShip Slug',150,c=>(c.aftership_slug ?? 'other')+(c.aftership_needs_review?'（待核查）':'')),
 col('shipment_count','总发货票数',150,c=>c.shipment_count),
 col('weight','总计费重量 kg',165,c=>c.chargeable_weight_kg===null?null:c.chargeable_weight_kg.toFixed(3)),
 col('cost','总物流费用',240,c=>money(c.costs_by_currency),{sortable:false}),
 col('this_month_count','本月发货',135,c=>c.this_month_count),
 col('last_shipped_at','最后发货',200,c=>dateTime(c.last_shipped_at)),
 col('provider_name','标准名称',170,c=>c.name,{initialHide:true}),
 col('active','是否启用',120,c=>c.is_active?'是':'否',{initialHide:true}),
 col('weight_coverage','计费重量覆盖票数',155,c=>c.chargeable_weight_coverage,{initialHide:true}),
 col('actions','操作',110,()=>null,{sortable:false,filter:false,lockVisible:true}),
]
</script>

<template>
  <Head v-if="!inPilotHost" title="物流商 · BYL ERP" />
  <PageLayout title="物流" :breadcrumbs="['BYL ERP', '物流', '物流商']">
    <section class="mvp-page carrier-page">
      <StatusBar :statuses="props.statusBar ?? []" />
      <div class="mvp-page-heading">
        <div><p class="mvp-kicker">Carrier Master</p><h2>物流商</h2><p>Carrier Master 是海外仓发货的物流商事实源；Shipment 仅补充真实发货、重量与费用统计。</p></div>
        <div class="mvp-actions"><Link href="/logistics/carriers/country-rules" class="mvp-button">国家/地区承运商规则</Link><Link href="/logistics/rates" class="mvp-button">物流报价</Link><button v-if="props.canOperate" class="mvp-button mvp-button-primary" type="button" @click="createOpen = !createOpen">＋ 新增物流商</button></div>
      </div>

      <form v-if="props.canOperate && createOpen" class="mvp-card carrier-create" @submit.prevent="createCarrier">
        <label>物流商名称<input v-model="form.name" maxlength="128" required placeholder="例如 UniUni"></label>
        <label>AfterShip Slug<input v-model.trim="form.aftership_slug" maxlength="100" pattern="[a-z0-9][a-z0-9-]*" placeholder="无匹配填 other；留空待核查"><small><a href="https://www.aftership.com/docs/tracking/others/supported-couriers" target="_blank" rel="noopener noreferrer">核对官方目录</a></small></label>
        <div class="mvp-actions"><button class="mvp-button mvp-button-primary" :disabled="form.processing">新增</button><button class="mvp-button" type="button" @click="createOpen = false; form.reset()">取消</button></div>
        <p v-if="form.errors.name || form.errors.aftership_slug" class="mvp-error">{{ form.errors.name || form.errors.aftership_slug }}</p>
      </form>

      <GlobalGridTemplates v-if="props.orderRegistryPilotEnabled" namespace="grid.logistics.carriers.index.v2" title="物流商" :columns="carrierColumns" :rows="props.carriers" :required-column-ids="['actions']" row-identity-key="id" :default-pinned-right="1" cell-text-selection>
        <template #cell-name="{row}"><Link class="carrier-link" :href="'/logistics/carriers/'+encodeURIComponent(String(row.name))">{{row.display_name}}</Link></template>
        <template #cell-actions="{row}"><Link :href="'/logistics/carriers/'+encodeURIComponent(String(row.name))">查看</Link></template>
      </GlobalGridTemplates>
      <div v-else class="mvp-table-wrap">
        <table class="mvp-table">
          <thead><tr><th>物流商</th><th>AfterShip Slug</th><th>总发货票数</th><th>总计费重量</th><th>总物流费用</th><th>本月发货</th><th>最后发货</th></tr></thead>
          <tbody>
            <tr v-for="carrier in props.carriers" :key="carrier.id">
              <td><Link class="carrier-link" :href="`/logistics/carriers/${encodeURIComponent(carrier.name)}`">{{ carrier.display_name }}</Link></td>
              <td>{{ carrier.aftership_slug ?? 'other' }}{{ carrier.aftership_needs_review ? '（待核查）' : '' }}</td><td>{{ carrier.shipment_count }}</td><td>{{ carrier.chargeable_weight_kg === null ? '—' : `${carrier.chargeable_weight_kg.toFixed(3)} kg` }}</td><td>{{ money(carrier.costs_by_currency) }}</td><td>{{ carrier.this_month_count }}</td><td>{{ dateTime(carrier.last_shipped_at) }}</td>
            </tr>
            <tr v-if="props.carriers.length === 0"><td colspan="7" class="mvp-empty">暂无物流商主数据。</td></tr>
          </tbody>
        </table>
      </div>
    </section>
  </PageLayout>
</template>

<style scoped>
.carrier-link { font-weight: 700; text-decoration: none; }
.carrier-link:hover { text-decoration: underline; }
.carrier-create { display: grid; grid-template-columns: minmax(220px, 420px) auto; align-items: end; gap: 16px; }
.carrier-create label { display: grid; gap: 7px; font-weight: 600; }
.carrier-create input { width: 100%; }
@media (max-width: 640px) { .carrier-create { grid-template-columns: 1fr; } }
</style>
