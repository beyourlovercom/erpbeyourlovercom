<script setup lang="ts">
import { existingGridAction as historical, useGridActions } from '../../../Components/DataGrid/useGridActions'
import { Head, Link, router } from '@inertiajs/vue3'
import { computed, defineAsyncComponent, ref, watch } from 'vue'
import type { ColDef } from 'ag-grid-community'
import GlobalGridCell from '../../../Components/DataGrid/GlobalGridCell.vue'
import type {OrderFieldRegistryProjection} from '../../../Components/DataGrid/orderFieldRegistry'
const GlobalGrid = defineAsyncComponent(() => import('../../../Components/DataGrid/GlobalGrid.vue'))
import AuthenticatedLayout from '../../../Layouts/AuthenticatedLayout.vue'
import { pilotPageLayout } from '../../../lib/workspaceKeepAlivePilot'
const PageLayout = pilotPageLayout(AuthenticatedLayout)
const inPilotHost = PageLayout !== AuthenticatedLayout
import ColumnSettingsHeader from '../../../Components/DataGrid/ColumnSettingsHeader.vue'
import { useAccountGridPreferences, type GridColumnDefinition } from '../../../Composables/useAccountGridPreferences'

type ProcurementRow = {
  id: number
  procurement_number: string
  status: string
  status_label: string
  source_order_id: number
  source_order_number: string | null
  source_order_erp_id?: string | null
  source_order_external_number?: string | null
  item_summary: string
  item_count: number
  purchase_quantity: number
  carrier: string | null
  tracking_number: string | null
  updated_at: string | null
}
type StatusOption = { value: string; label: string }
type Filters = { search?: string; status?: string }
type ColumnKey = 'procurement' | 'order_number' | 'items' | 'quantity' | 'status' | 'logistics' | 'updated'
const definitions: GridColumnDefinition<ColumnKey>[] = [
  { key: 'procurement', label: '采购单' }, { key: 'order_number', label: 'ERP订单号' }, { key: 'items', label: '商品' },
  { key: 'quantity', label: '数量' }, { key: 'status', label: '状态' }, { key: 'logistics', label: '采购物流' }, { key: 'updated', label: '更新' },
]
const { columns, visibleColumns, syncState, toggle, startDrag, drop, reset } = useAccountGridPreferences<ColumnKey>({ namespace: 'grid.procurement.orders.index.v1', definitions, requiredKeys: ['order_number'] })

const props = defineProps<{
  orders: ProcurementRow[]
  filters: Filters
  statusOptions: StatusOption[]
  canOperate: boolean
  gridOrders?: {data:ProcurementRow[];current_page:number;last_page:number;per_page:number;total:number}|null
  orderFields?:OrderFieldRegistryProjection|null
  orderRegistryPilotEnabled?:boolean
  globalGridPilotAvailable?:boolean
  globalGridPilotEnabled?:boolean
}>()
const search = ref(props.filters.search || '')
watch(() => props.filters.search, value => { search.value = value || '' })
const globalGridSearch = (value:string) => {
  search.value = value
  router.get('/purchase', {
    search:value || undefined, status:status.value || undefined,
    global_grid:'1', per_page:String(props.gridOrders?.per_page??50), page:1,
  }, {preserveState:true,replace:true})
}
const status = ref(props.filters.status || '')

const apply = () => router.get('/purchase', {
  search: search.value || undefined,
  status: status.value || undefined,
  ...(props.globalGridPilotEnabled ? {global_grid:'1',per_page:String(props.gridOrders?.per_page??50)} : {}),
}, { preserveState: true, replace: true })
const clear = () => {
  search.value = ''
  status.value = ''
  apply()
}

const visibleOrders = computed(() => props.globalGridPilotEnabled
  ? (props.gridOrders?.data ?? []) : props.orders)
const toggleGlobalPilot = () => router.get('/purchase', {
  search:search.value || undefined,status:status.value || undefined,
  global_grid:props.globalGridPilotEnabled ? '0':'1',
}, {preserveState:true,replace:true})
const globalGridPage = (page:number) => router.get('/purchase', {
  search:search.value || undefined,status:status.value || undefined,
  global_grid:'1',per_page:String(props.gridOrders?.per_page??50),page,
}, {preserveState:true,replace:true})
const globalGridPageSize = (size:number|'all') => {
  if(size==='all')return
  router.get('/purchase',{
    search:search.value||undefined,status:status.value||undefined,global_grid:'1',
    per_page:String(size),page:1,
  },{preserveState:true,replace:true})
}
type GridRow = Record<string,unknown>
const globalRows = computed<GridRow[]>(() => visibleOrders.value.map(order => ({
  ...order,
  display_items:order.item_summary + (order.item_count>2 ? ' 等 '+order.item_count+' 项' : ''),
  display_logistics:[order.carrier,order.tracking_number].filter(Boolean).join(' · ') || '—',
  display_updated:order.updated_at ? new Date(order.updated_at).toLocaleString('zh-CN') : '—',
})))
const rowActions = useGridActions(() => [historical('view_purchase','查看'),...(props.orderFields?[historical('view_source_order','源订单')]:[])])
const globalColumns: ColDef<GridRow>[] = [
  {colId:'procurement',field:'procurement_number',headerName:'采购单',width:194,
    cellRenderer:GlobalGridCell,cellRendererParams:{mode:'link',hrefFor:(r:GridRow)=>'/purchase/orders/'+r.id}},
  {colId:'order_number',field:'source_order_erp_id',headerName:'ERP订单号',width:194,
    cellRenderer:GlobalGridCell,cellRendererParams:{mode:'link',hrefFor:(r:GridRow)=>r.source_order_erp_id?'/customers/orders/'+r.source_order_id:null}},
  {colId:'items',field:'display_items',headerName:'商品',width:245},
  {colId:'quantity',field:'purchase_quantity',headerName:'数量',width:98},
  {colId:'status',field:'status_label',headerName:'状态',width:128,
    cellRenderer:GlobalGridCell,cellRendererParams:{mode:'badge'}},
  {colId:'logistics',field:'display_logistics',headerName:'采购物流',width:205},
  {colId:'updated',field:'display_updated',headerName:'更新',width:185},
  {colId:'actions',field:'id',headerName:'操作',width:155,
    cellRenderer:GlobalGridCell,cellRendererParams:{
      mode:'actions',...rowActions.renderer,actionsFor:(r:GridRow)=>[{id:'view_purchase',label:'查看',href:'/purchase/orders/'+r.id},...(props.orderFields&&r.source_order_erp_id?[{id:'view_source_order',label:'源订单',href:'/orders/'+r.source_order_id}]:[])],
    }},
]
const gridPager = computed(() => props.gridOrders ? ({
  current_page:props.gridOrders.current_page,last_page:props.gridOrders.last_page,
  per_page:props.gridOrders.per_page,total:props.gridOrders.total,
}) : null)

const formatDate = (value: string | null) => value ? new Date(value).toLocaleString('zh-CN') : '—'
const logistics = (order: ProcurementRow) => {
  if (!order.carrier && !order.tracking_number) return '—'
  return [order.carrier, order.tracking_number].filter(Boolean).join(' · ')
}
</script>

<template>
  <Head v-if="!inPilotHost" title="采购订单 · BYL ERP" />
  <PageLayout title="采购" :breadcrumbs="[{ label: '采购', href: '/purchase' }]">
    <section class="mvp-page procurement-index" :class="{'global-grid-active':globalGridPilotEnabled}">
      <div class="mvp-page-heading">
        <div>
          <p class="mvp-kicker">Purchase OS</p>
          <h2>采购订单</h2>
          <a class="erp-btn erp-btn-secondary" href="/purchase/external">国内发货 · 外采单</a>
          <p>跟进真实缺货订单的采购状态与采购物流。</p>
          <button v-if="globalGridPilotAvailable" type="button" class="erp-btn erp-btn-secondary"
            data-testid="procurement-global-toggle" @click="toggleGlobalPilot">{{globalGridPilotEnabled?'返回原列表':'Dev · Global Grid'}}</button>
        </div>
      </div>

      <form class="mvp-card purchase-filters" @submit.prevent="apply">
        <label v-if="!globalGridPilotEnabled">
          <span>搜索</span>
          <input v-model="search" class="erp-input" placeholder="采购单 / 订单 / SKU / 商品" />
        </label>
        <label>
          <span>状态</span>
          <select v-model="status" class="erp-input">
            <option value="">全部状态</option>
            <option v-for="option in props.statusOptions" :key="option.value" :value="option.value">
              {{ option.label }}
            </option>
          </select>
        </label>
        <div class="filter-actions">
          <button class="erp-btn erp-btn-primary" type="submit">筛选</button>
          <button class="erp-btn erp-btn-secondary" type="button" @click="clear">清除</button>
        </div>
      </form>

      <div v-if="globalGridPilotEnabled" class="desktop-list">
        <GlobalGrid :action-definitions="rowActions.definitions.value" @action-choices-change="rowActions.setChoices" namespace="grid.procurement.orders.global.v1" title="采购订单 · Global Grid V1"
          :columns="globalColumns" :rows="globalRows" :page="gridPager"
          :order-fields="orderFields" order-field-row-key="source_order_id" :column-settings-version="orderRegistryPilotEnabled?2:1"
          :search="filters.search ?? ''" search-placeholder="搜索全部采购单 / 订单号 / SKU / 商品..."
          :required-column-ids="['procurement','order_number']"
          @page-change="globalGridPage" @page-size-change="globalGridPageSize" @search-change="globalGridSearch"/>
      </div>
      <div v-else class="mvp-card purchase-table-wrap desktop-list">
        <table class="mvp-table">
          <thead>
            <tr><th v-for="column in visibleColumns" :key="column.key">{{ column.label }}</th><th>操作</th><ColumnSettingsHeader :columns="columns" :required-keys="['order_number']" :sync-state="syncState" @toggle="toggle" @start-drag="startDrag" @drop="drop" @reset="reset" /></tr>
          </thead>
          <tbody>
            <tr v-for="order in props.orders" :key="order.id">
              <td v-for="column in visibleColumns" :key="column.key"><template v-if="column.key === 'procurement'"><strong>{{ order.procurement_number }}</strong></template><template v-else-if="column.key === 'order_number'"><Link v-if="order.source_order_erp_id" :href="`/customers/orders/${order.source_order_id}`">{{ order.source_order_erp_id }}</Link><span v-else>—</span></template><template v-else-if="column.key === 'items'">{{ order.item_summary || '—' }}<span v-if="order.item_count > 2"> 等 {{ order.item_count }} 项</span></template><template v-else-if="column.key === 'quantity'">{{ order.purchase_quantity }}</template><template v-else-if="column.key === 'status'"><span class="mvp-status">{{ order.status_label }}</span></template><template v-else-if="column.key === 'logistics'" class="logistics-cell">{{ logistics(order) }}</template><template v-else>{{ formatDate(order.updated_at) }}</template></td>
              <td><Link :href="`/purchase/orders/${order.id}`">查看</Link></td>
            </tr>
            <tr v-if="props.orders.length === 0"><td :colspan="visibleColumns.length + 1" class="mvp-empty">暂无匹配的采购订单</td></tr>
          </tbody>
        </table>
      </div>

      <div class="mobile-list">
        <article v-for="order in visibleOrders" :key="order.id" class="mvp-card purchase-card">
          <div class="purchase-card-head">
            <strong>{{ order.procurement_number }}</strong>
            <span class="mvp-status">{{ order.status_label }}</span>
          </div>
          <dl>
            <dt>源订单</dt><dd><Link :href="`/customers/orders/${order.source_order_id}`">{{ order.source_order_erp_id ?? '—' }}</Link></dd>
            <dt>商品</dt><dd>{{ order.item_summary || '—' }}<span v-if="order.item_count > 2"> 等 {{ order.item_count }} 项</span></dd>
            <dt>采购数量</dt><dd>{{ order.purchase_quantity }}</dd>
            <dt>采购物流</dt><dd>{{ logistics(order) }}</dd>
            <dt>更新时间</dt><dd>{{ formatDate(order.updated_at) }}</dd>
          </dl>
          <Link class="erp-btn erp-btn-secondary" :href="`/purchase/orders/${order.id}`">查看采购订单</Link>
        </article>
        <div v-if="visibleOrders.length === 0" class="mvp-card mvp-empty">暂无匹配的采购订单</div>
      </div>
    </section>
  </PageLayout>
</template>

<style scoped>
.global-grid-active .purchase-filters{grid-template-columns:minmax(180px,260px) auto;max-width:620px}.purchase-filters{display:grid;grid-template-columns:minmax(220px,1fr) 200px auto;gap:12px;align-items:end;padding:14px;margin-bottom:14px}.purchase-filters label{display:grid;gap:6px;font-size:12px;color:#64748b}.filter-actions{display:flex;gap:8px}.purchase-table-wrap{overflow:auto}.purchase-table-wrap table{width:100%;border-collapse:collapse}.purchase-table-wrap th,.purchase-table-wrap td{padding:12px;border-bottom:1px solid #e5e7eb;text-align:left;white-space:nowrap}.purchase-table-wrap th{font-size:12px;color:#64748b}.logistics-cell{max-width:220px;overflow:hidden;text-overflow:ellipsis}.mobile-list{display:none}.purchase-card{padding:14px;display:grid;gap:12px}.purchase-card-head{display:flex;align-items:center;justify-content:space-between;gap:12px}.purchase-card dl{display:grid;grid-template-columns:86px 1fr;gap:8px;margin:0}.purchase-card dt{color:#7a8c94}.purchase-card dd{margin:0;min-width:0;overflow-wrap:anywhere}
@media(max-width:767px){.purchase-filters{grid-template-columns:1fr}.filter-actions{display:grid;grid-template-columns:1fr 1fr}.desktop-list{display:none}.mobile-list{display:grid;gap:10px}.purchase-card .erp-btn{width:100%}}
</style>
