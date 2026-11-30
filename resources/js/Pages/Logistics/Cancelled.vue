<script setup lang="ts">
import {computed} from 'vue'
import type {ColDef} from 'ag-grid-community'
import GlobalGridTemplates from '../../Components/DataGrid/GlobalGridTemplates.vue'
import type {OrderFieldRegistryProjection} from '../../Components/DataGrid/orderFieldRegistry'
import { orderSkuLabel } from '../../lib/orderSkuLabel'
import { orderCountryLabel } from '../../lib/countryStandard'
import { currentContactQuery } from '../../Components/Orders/orderContactQuery'
import { Head, Link, router } from '@inertiajs/vue3'
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue'
import { pilotPageLayout } from '../../lib/workspaceKeepAlivePilot'
const PageLayout = pilotPageLayout(AuthenticatedLayout)
const inPilotHost = PageLayout !== AuthenticatedLayout
import StatusBar from '../../Components/Logistics/StatusBar.vue'
import ColumnSettingsHeader from '../../Components/DataGrid/ColumnSettingsHeader.vue'
import { useAccountGridPreferences, type GridColumnDefinition } from '../../Composables/useAccountGridPreferences'

type Item = { sku: string | null; product_summary: string | null; product_url: string | null; quantity: number }
type Row = { id?:number; order_id?:number; contact_user_name?: string | null; order_url: string | null; erp_order_id: string | null; order_date: string | null; recipient_name: string | null; country: string | null; items: Item[] }
type Paginated<T> = { data: T[]; current_page: number; last_page: number; per_page: number; total: number }

const props = defineProps<{ orderFields?:OrderFieldRegistryProjection|null; orders: Paginated<Row>; statusBar: { key: string; label: string; url: string; count: number }[] }>()
type ColumnKey = 'order_number' | 'contact' | 'order_date' | 'recipient' | 'country' | 'items'
const definitions: GridColumnDefinition<ColumnKey>[] = [
  { key: 'order_number', label: '订单号' }, { key: 'contact', label: '订单联络人' },
  { key: 'order_date', label: '订单日期' },
  { key: 'recipient', label: '收件人' },
  { key: 'country', label: '国家' },
  { key: 'items', label: '商品 / SKU' },
]
const { columns, visibleColumns, syncState, toggle, startDrag, drop, reset } = useAccountGridPreferences<ColumnKey>({ namespace: 'grid.logistics.cancelled.v2', definitions, requiredKeys: ['order_number'] })
const goToPage = (page: number) => router.get('/logistics/cancelled', { ...currentContactQuery(), page }, { preserveState: true, replace: true })
const cancelledRows=computed(()=>props.orders.data.map(row=>({...row,id:row.order_id??row.id,number:row.erp_order_id??'—',contact:row.contact_user_name??'未分配',country_label:orderCountryLabel(row.country),sku_label:row.items.map(item=>orderSkuLabel(item)+' × '+item.quantity).join(' · ')})))
const cancelledColumns:ColDef<Record<string,unknown>>[]=[
 {field:'number',headerName:'订单号',width:190},{field:'contact',headerName:'订单联络人',width:145},
 {field:'order_date',headerName:'订单日期',width:140},{field:'recipient_name',headerName:'收件人',width:145},
 {field:'country_label',headerName:'国家',width:150},{field:'sku_label',headerName:'商品 / SKU',width:310},
 {colId:'actions',headerName:'操作',width:140,pinned:'right',lockPinned:true,lockVisible:true},
]
</script>

<template>
  <Head v-if="!inPilotHost" title="已取消 · BYL ERP" />
  <PageLayout title="物流" :breadcrumbs="['BYL ERP', '物流', '已取消']">
    <section class="mvp-page">
      <StatusBar :statuses="statusBar" />
      <div class="mvp-page-heading">
        <div>
          <p class="mvp-kicker">Logistics OS V1</p>
          <h2>已取消</h2>
          <p>已取消订单归档。订单取消状态不等同于退款结果；退款请以财务 / 支付记录为准。</p>
        </div>
      </div>
      <GlobalGridTemplates v-if="orderFields" namespace="grid.logistics.cancelled.v2" title="已取消"
        :order-fields="orderFields" :rows="cancelledRows" :columns="cancelledColumns" :page="orders" :required-column-ids="['actions']"
        :show-search="false" server-page-size-locked cell-text-selection @page-change="goToPage">
        <template #cell-number="{row}"><Link v-if="row.order_url" :href="String(row.order_url)">{{ row.number }}</Link><span v-else>{{ row.number }}</span></template>
        <template #cell-sku_label="{row}"><template v-for="(item,index) in (row.items as Item[])" :key="index"><Link v-if="item.product_url" :href="item.product_url">{{ orderSkuLabel(item) }}</Link><span v-else>{{ orderSkuLabel(item) }}</span><small> × {{ item.quantity }}</small><span v-if="index < (row.items as Item[]).length - 1"> · </span></template></template>
        <template #cell-actions="{row}"><Link v-if="row.order_url" :href="String(row.order_url)">查看订单</Link><span v-else>—</span></template>
      </GlobalGridTemplates>
      <div v-else class="mvp-table-wrap"><table class="mvp-table"><thead><tr>
        <th v-for="column in visibleColumns" :key="column.key">{{ column.label }}</th>
        <th>操作</th>
        <ColumnSettingsHeader :columns="columns" :required-keys="['order_number']" :sync-state="syncState" @toggle="toggle" @start-drag="startDrag" @drop="drop" @reset="reset" />
      </tr></thead><tbody>
        <tr v-for="row in orders.data" :key="row.erp_order_id ?? row.order_url ?? 'cancelled-row'">
          <td v-for="column in visibleColumns" :key="column.key">
            <template v-if="column.key === 'order_number'"><Link v-if="row.order_url" :href="row.order_url" class="mvp-link">{{ row.erp_order_id ?? '—' }}</Link><span v-else>{{ row.erp_order_id ?? '—' }}</span></template><template v-else-if="column.key === 'contact'">{{ row.contact_user_name ?? '未分配' }}</template>
            <template v-else-if="column.key === 'order_date'">{{ row.order_date ?? '—' }}</template>
            <template v-else-if="column.key === 'recipient'">{{ row.recipient_name ?? '—' }}</template>
            <template v-else-if="column.key === 'country'">{{ orderCountryLabel(row.country) }}</template>
            <template v-else><span v-for="(item, index) in row.items" :key="`${item.product_url ?? item.sku ?? 'item'}-${index}`"><Link v-if="item.product_url" :href="item.product_url" class="mvp-link">{{ orderSkuLabel(item) }}</Link><span v-else>{{ orderSkuLabel(item) }}</span><small> × {{ item.quantity }}</small><template v-if="index < row.items.length - 1"> · </template></span></template>
          </td>
          <td><Link v-if="row.order_url" :href="row.order_url" class="mvp-link">查看订单</Link><span v-else>—</span></td>
          <td aria-hidden="true"></td>
        </tr>
        <tr v-if="orders.data.length === 0"><td :colspan="visibleColumns.length + 2" class="mvp-empty">暂无已取消订单</td></tr>
      </tbody></table></div>
      <div v-if="!orderFields && orders.last_page > 1" class="mvp-pagination">
        <button class="mvp-button" type="button" :disabled="orders.current_page <= 1" @click="goToPage(orders.current_page - 1)">上一页</button>
        <span>第 {{ orders.current_page }} / {{ orders.last_page }} 页 · 共 {{ orders.total }} 条</span>
        <button class="mvp-button" type="button" :disabled="orders.current_page >= orders.last_page" @click="goToPage(orders.current_page + 1)">下一页</button>
      </div>
    </section>
  </PageLayout>
</template>
