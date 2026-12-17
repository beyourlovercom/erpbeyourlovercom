<script setup lang="ts">
import { existingGridAction as historical, useGridActions } from '../../Components/DataGrid/useGridActions'
import ChunyiMinimalLayout from "../../Components/Orders/ChunyiMinimalLayout.vue"
import { useWorkspaceNavigation } from '../../lib/workspaceNavigation'
const {warm: warmWorkspace, cancelWarm: cancelWorkspaceWarm, cachedClick: cachedWorkspaceClick}=useWorkspaceNavigation()
import type {OrderFieldRegistryProjection} from '../../Components/DataGrid/orderFieldRegistry'
import { orderSkuLabel } from '../../lib/orderSkuLabel'
import { orderCountryLabel } from '../../lib/countryStandard'
import { Head, Link, router } from '@inertiajs/vue3'
import axios from 'axios'
import { publishGlobalFeedback } from '../../lib/globalFeedback'
import { currentCsrfHeaders } from '../../lib/csrfHeaders'
import { computed, defineAsyncComponent, reactive, ref, watch } from 'vue'
import type { ColDef } from 'ag-grid-community'
import GlobalGridCell from '../../Components/DataGrid/GlobalGridCell.vue'
import { gridColumn, type GridListRow } from '../../Components/DataGrid/useGlobalGridListAdapter'
const GlobalGrid = defineAsyncComponent(() => import('../../Components/DataGrid/GlobalGrid.vue'))
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue'
import { pilotPageLayout } from '../../lib/workspaceKeepAlivePilot'
const PageLayout = pilotPageLayout(AuthenticatedLayout)
const inPilotHost = PageLayout !== AuthenticatedLayout
import ColumnSettingsHeader from '../../Components/DataGrid/ColumnSettingsHeader.vue'
import { useAccountGridPreferences, type GridColumnDefinition } from '../../Composables/useAccountGridPreferences'
import OrderWorkflowStatusPill from '../../Components/Orders/OrderWorkflowStatusPill.vue'
import OrderWorkflowGridCell from '../../Components/Orders/OrderWorkflowGridCell.vue'
import OrderWarehouseRouteSelect from '../../Components/Orders/OrderWarehouseRouteSelect.vue'
import OrderWarehouseRouteGridCell from '../../Components/Orders/OrderWarehouseRouteGridCell.vue'
import OrderOmsTransfer from '../../Components/Orders/OrderOmsTransfer.vue'
const OrderOmsGrid = defineAsyncComponent(() => import('../../Components/Orders/OrderOmsGrid.vue'))

type Order = { id: number; collaboration_tracking?: { tracking_number: string | null; carrier: string | null; carriers: string[] } | null; shipment_notification_status?: string; tracking_sync_status?: string | null; tracking_sync_reason?: string | null; tracking_sync_label?: string | null; tracking_sync_verified_at?: string | null; erp_order_id: string | null; external_order_number: string; internal_order_number: string; source_label: string; collaboration_partner?: { id: number; code: string; name: string } | null; order_kind?: string; order_date: string; order_status_label: string; workflow_status_projection?: { code:string; en:string; zh:string; color:string; source:string; mutable?:boolean }; workflow_revision?: number; can_edit_workflow_status?: boolean; workflow_status_options?: { code:string; en:string; zh:string; color:string; mutable:boolean }[]; routing_warehouse?:{code:string;name:string;source:string;revision:number}; latest_order_note?: string | null; customer_email?: string | null; address?: { recipient_name: string; country: string; city?: string; postal_code?: string }; items?: { sku?: string | null; product_summary?: string | null; quantity?: number }[]; shipment?: { warehouse_name?: string | null; carrier?: string | null; tracking_number?: string | null } | null; owner?: { name: string }; owner_label?: string | null; contact_user_name?: string | null }
type Paginated<T> = { data: T[]; current_page: number; last_page: number; per_page: number; total: number }
type SavedView = { id: number; name: string; filters_json: Record<string, string>; is_pinned: boolean; created_by: number }
type ColumnKey = 'contact' | 'order_number' | 'warehouse_route' | 'note' | 'partner' | 'source' | 'date' | 'recipient' | 'country' | 'status' | 'owner' | 'shipment_notification'

const props = defineProps<{orderFields?:OrderFieldRegistryProjection|null; orderRegistryPilotEnabled?:boolean;
  orderKind: string
  carrierLabels?: Record<string,string>
  orderScope: string
  orders: Paginated<Order>
  filters: Record<string, string>
  sourceTypes: { value: string; label: string }[]
  collaborationPartners?: { id: number; code: string; name: string }[]
  collaborationUnnotifiedCount?: number | null
  canManageShipmentNotifications?: boolean
  canPartnerPricing?: boolean
  canChunyiPricing?: boolean
  fixedCollaborationPartner?: string|null
  canCollaborationAccounting?: boolean
  savedViews: SavedView[]
  canAmazonFbm?: boolean
  canExport: boolean
  omsGridAvailable?: boolean
  omsGridEnabled?: boolean
  customerGlobalGridEnabled?: boolean
  canImportOmsOrders?: boolean
  canConfirmOmsOrders?: boolean
  canExportOmsOrders?: boolean
  canPreviewKolLinks?: boolean
  canManageTrash?: boolean
  canResolveException?: boolean
  canEditWorkflowStatus?: boolean
  workflowStatusOptions?: { code: string; en: string; zh: string; color: string; mutable: boolean }[]
  warehouseRouteOptions?: {code:string;name:string}[]
  canEditWarehouseRoute?: boolean
}>()

const filters = reactive({
  view_state: props.filters.view_state ?? 'all',
  search: props.filters.search ?? '',
  source_type: props.filters.source_type ?? '',
  partner_id: props.filters.partner_id ?? '',
  order_status: props.filters.order_status ?? '',
  workflow_status: props.filters.workflow_status ?? '',
  view: props.filters.view ?? 'all',
  grid_order_number: props.filters.grid_order_number ?? '',
  grid_source: props.filters.grid_source ?? '',
  grid_date: props.filters.grid_date ?? '',
  grid_recipient: props.filters.grid_recipient ?? '',
  grid_country: props.filters.grid_country ?? '',
  grid_status: props.filters.grid_status ?? '',
  grid_owner: props.filters.grid_owner ?? '',
  grid_contact: props.filters.grid_contact ?? '',
  grid_sku: props.filters.grid_sku ?? '',
  grid_quantity: props.filters.grid_quantity ?? '',
  grid_product_names: props.filters.grid_product_names ?? '',
  grid_warehouse: props.filters.grid_warehouse ?? '',
  grid_tracking: props.filters.grid_tracking ?? '',
  grid_city: props.filters.grid_city ?? '',
  grid_postal_code: props.filters.grid_postal_code ?? '',
  grid_carrier: props.filters.grid_carrier ?? '',
  grid_external_number: props.filters.grid_external_number ?? '',
  grid_email: props.filters.grid_email ?? '',
})
const showNewView = ref(false)
const newViewName = ref('')

const basePath = computed(() => props.orderScope === 'collaboration' ? (props.fixedCollaborationPartner === 'CHUNYI' ? '/orders/collaboration/cy/order' : '/orders/collaboration') : (props.orderScope === 'external_warehouse' ? '/orders/procurement' : (props.orderKind === 'all' ? '/orders' : (props.orderKind === 'kol_fulfillment' ? '/kol/orders' : '/customers/orders'))))
const activePartner = computed(() => props.collaborationPartners?.find(p => String(p.id) === String(props.filters.partner_id ?? '')))
const pinnedCollaborationPartners = computed(() => (props.collaborationPartners ?? []).filter(p => ['CHUNYI','MTZN','AMAZON_JENNY'].includes(p.code)).sort((a,b) => ['CHUNYI','MTZN','AMAZON_JENNY'].indexOf(a.code) - ['CHUNYI','MTZN','AMAZON_JENNY'].indexOf(b.code)))
const otherCollaborationPartners = computed(() => (props.collaborationPartners ?? []).filter(p => !['CHUNYI','MTZN','AMAZON_JENNY'].includes(p.code)))
const partnerWorkspaceUrl = (id: string) => props.collaborationPartners?.some(p=>String(p.id)===id&&p.code==='CHUNYI') ? '/orders/collaboration/cy/order' : '/orders/collaboration' + (id ? '?partner_id=' + encodeURIComponent(id) : '')
const heading = computed(() => props.orderScope === 'collaboration' ? (props.fixedCollaborationPartner==='CHUNYI'?'春意 · 合作订单':'合作订单') : (props.orderScope === 'external_warehouse' ? '外采订单' : (props.orderKind === 'all' ? '全部订单' : (props.orderKind === 'kol_fulfillment' ? '网红履约订单' : '客户订单'))))
const systemViews = computed(() => [
  { key: 'all', label: '全部订单' },
  { key: 'pending', label: '待发订单' },
  { key: 'exception', label: '异常订单' },
  { key: 'in_transit', label: '运输中' },
  { key: 'shipped', label: '已发货' },
  ...(props.orderScope === 'collaboration' ? [{key:'unnotified', label:'未通知 '+(props.collaborationUnnotifiedCount ?? 0)}] : []),
  { key: 'return', label: '退货单' },
  { key: 'loss', label: '亏本单' },
  { key: 'overweight', label: '超重单' },
  { key: 'stockout', label: '缺货单' },
  { key: 'cancelled', label: '已取消' },
])

const modernCustomerGrid = computed(() => !!props.customerGlobalGridEnabled && (props.orderKind === 'customer' || props.orderScope === 'collaboration' || ((props.orderKind === 'kol_fulfillment'||props.orderScope==='external_warehouse') && !!props.orderFields)))
const modernGridEnabled = computed(() => !!props.omsGridEnabled || modernCustomerGrid.value)
const modernNativeKind=computed(()=>props.orderKind==='customer'||((props.orderKind==='kol_fulfillment'||props.orderScope==='external_warehouse')&&!!props.orderRegistryPilotEnabled))
const gridParams = () => modernGridEnabled.value ? {
  ...(props.omsGridEnabled ? { oms_grid: '1' } : {}),
  ...(modernNativeKind.value ? { legacy_grid: '0' } : {}),
  per_page: props.filters.per_page ?? '50',
  sort: props.filters.sort ?? 'date',
  direction: props.filters.direction ?? 'desc',
} : (modernNativeKind.value ? { legacy_grid: '1' } : {})
const nav = (params: Record<string, unknown>) =>
  router.get(basePath.value, { ...params, ...gridParams() }, { preserveState: true, replace: true })
const submit = () => nav({ ...filters, page: 1 })
const gridSearch = (value: string) => {
  filters.search = value
  router.get(basePath.value, { ...filters, ...gridParams(), page: 1 }, { preserveState: true, replace: true })
}
const gridColumnSearch = ({ colId, value }: { colId: string; value: string }) => {
  const allowed = ['order_number', 'contact', 'sku', 'quantity', 'product_names', 'source', 'date', 'recipient', 'country', 'warehouse', 'status', 'tracking', 'owner', 'city', 'postal_code', 'carrier', 'external_number', 'email'] as const
  if (!allowed.includes(colId as typeof allowed[number])) return
  const key = ('grid_' + colId) as keyof typeof filters
  filters[key] = value
  router.get(basePath.value, { ...filters, ...gridParams(), page: 1 }, { preserveState: true, replace: true })
}
const gridPageSize = (size: number | 'all') =>
  router.get(basePath.value, { ...filters, ...gridParams(), per_page: String(size), page: 1 }, { preserveState: true, replace: true })
const gridSort = (sort: { colId: string; direction: 'asc' | 'desc' | null }) => {
  const allowed = ['order_number', 'date', 'source']
  router.get(basePath.value, {
    ...filters, ...gridParams(),
    sort: sort.direction && allowed.includes(sort.colId) ? sort.colId : 'date',
    direction: sort.direction ?? 'desc', page: 1,
  }, { preserveState: true, replace: true })
}
const gridToggleUrl = (enabled: boolean) => {
  const params = new URLSearchParams(filters)
  for (const [key, value] of Object.entries(gridParams())) if (value !== undefined) params.set(key, String(value))
  if (modernNativeKind.value) {
    if (enabled) params.delete('legacy_grid')
    else params.set('legacy_grid', '1')
  } else if (enabled) params.set('oms_grid', '1')
  else params.delete('oms_grid')
  return basePath.value + '?' + params.toString()
}
const applySystemView = (view: string) => {
  filters.search = ''
  filters.source_type = ''
  filters.order_status = ''
  filters.workflow_status = ''
  filters.view = view
  for (const key of ['grid_order_number','grid_contact','grid_sku','grid_quantity','grid_product_names','grid_source','grid_date','grid_recipient','grid_country','grid_warehouse','grid_status','grid_tracking','grid_owner','grid_city','grid_postal_code','grid_carrier','grid_external_number','grid_email'] as const) filters[key] = ''
  submit()
}
const applySavedView = (saved: SavedView) => {
  filters.search = saved.filters_json.search ?? ''
  filters.source_type = saved.filters_json.source_type ?? ''
  filters.partner_id = props.fixedCollaborationPartner ? (props.filters.partner_id ?? '') : (saved.filters_json.partner_id ?? '')
  filters.order_status = saved.filters_json.order_status ?? ''
  filters.workflow_status = saved.filters_json.workflow_status ?? ''
  filters.view = saved.filters_json.view ?? 'all'
  for (const key of ['grid_order_number','grid_contact','grid_sku','grid_quantity','grid_product_names','grid_source','grid_date','grid_recipient','grid_country','grid_warehouse','grid_status','grid_tracking','grid_owner','grid_city','grid_postal_code','grid_carrier','grid_external_number','grid_email'] as const) filters[key] = saved.filters_json[key] ?? ''
  submit()
}
const saveCurrentView = () => {
  const name = newViewName.value.trim()
  if (!name) return
  router.post('/orders/views', {
    name,
    filters_json: { ...filters },
    is_pinned: true,
  }, {
    preserveScroll: true,
    onSuccess: () => {
      newViewName.value = ''
      showNewView.value = false
    },
  })
}
const deleteSavedView = (saved: SavedView) => router.delete(`/orders/views/${saved.id}`, { preserveScroll: true })
// Match the domestic pending grid: selection is scoped to the current page.
const selectedCollaborationIds = ref<number[]>([])
const collaborationSelectionEnabled = computed(() => props.orderScope === 'collaboration' && (props.canExport || props.canManageShipmentNotifications))
const clearCollaborationSelection = () => { selectedCollaborationIds.value = [] }
const notificationBusy = ref(false)
const selectedNotificationRows = computed(() => props.orders.data.filter(row => selectedCollaborationIds.value.includes(row.id)))
const canMarkSelected = computed(() => selectedNotificationRows.value.length > 0 && selectedNotificationRows.value.every(row => ['未通知','已通知'].includes(row.shipment_notification_status ?? '')))
const canRevokeSelected = computed(() => selectedNotificationRows.value.some(row => row.shipment_notification_status === '已通知'))
async function setShipmentNotifications(notified:boolean) {
  if (!props.canManageShipmentNotifications || notificationBusy.value || !selectedCollaborationIds.value.length) return
  notificationBusy.value = true
  try {
    const response = await axios.patch('/orders/collaboration/shipment-notifications', { order_ids: [...selectedCollaborationIds.value], notified }, {headers:currentCsrfHeaders()})
    publishGlobalFeedback({state:'SUCCESS',title:'发货通知',message:response.data.message})
    clearCollaborationSelection()
    router.reload({only:['orders','collaborationUnnotifiedCount','orderFields'],onFinish:()=>{notificationBusy.value=false}})
  } catch(error) {
    notificationBusy.value=false
    const data=axios.isAxiosError(error)?error.response?.data:null
    publishGlobalFeedback({state:'BLOCKED',title:'发货通知未更新',message:String(data?.errors?.order_ids?.[0]??data?.message??'请核对订单及操作权限后重试。')})
  }
}
function toggleLegacySelection(id:number,checked:boolean) {
  selectedCollaborationIds.value=checked?[...new Set([...selectedCollaborationIds.value,id])]:selectedCollaborationIds.value.filter(value=>value!==id)
}
const allLegacySelected=computed(()=>props.orders.data.length>0&&props.orders.data.every(row=>selectedCollaborationIds.value.includes(row.id)))
function toggleLegacyAll(checked:boolean){selectedCollaborationIds.value=checked?props.orders.data.map(row=>row.id):[]}

const onCollaborationSelection = (rows: GridListRow[]) => {
  if (!collaborationSelectionEnabled.value) return
  const visible = new Set(props.orders.data.map(row => row.id))
  selectedCollaborationIds.value = [...new Set(rows.map(row => Number(row.id)).filter(id => Number.isSafeInteger(id) && id > 0 && visible.has(id)))]
}
watch(() => [props.orderScope, props.canExport, props.orders.current_page, props.orders.per_page, props.filters], clearCollaborationSelection, { deep: true })
watch(() => props.orders.data, rows => {
  const visible = new Set(rows.map(row => row.id))
  selectedCollaborationIds.value = selectedCollaborationIds.value.filter(id => visible.has(id))
})
const amazonExportBusy = ref(false)
async function exportAmazonShipment() {
  if (amazonExportBusy.value || !selectedCollaborationIds.value.length) return
  if (!window.confirm('仅生成开发版发货文件。请勿上传真实 Amazon 账号，重复下载可能包含相同发货行。继续？')) return
  amazonExportBusy.value = true
  try {
    const params = new URLSearchParams()
    for (const id of selectedCollaborationIds.value) params.append('order_ids[]', String(id))
    const response = await axios.get('/orders/collaboration/amazon-shipment-export?' + params.toString(), { responseType: 'blob' })
    const url = URL.createObjectURL(response.data)
    const a = document.createElement('a')
    a.href = url
    a.download = 'Amazon-Shipment-Confirmation-DEV.txt'
    a.click()
    setTimeout(() => URL.revokeObjectURL(url), 1000)
    publishGlobalFeedback({state:'SUCCESS',title:'Amazon 开发版发货文件',message:'已下载文件。尚未上传 Amazon，也未标记已通知。'})
  } catch (error) {
    let message = '请核对订单、实际发货记录及操作权限。'
    if (axios.isAxiosError(error) && error.response?.data instanceof Blob) {
      try { const data = JSON.parse(await error.response.data.text()); message = String(data.errors?.order_ids?.[0] ?? data.message ?? message) } catch { /* keep safe message */ }
    }
    publishGlobalFeedback({state:'BLOCKED',title:'Amazon 发货文件未生成',message})
  } finally { amazonExportBusy.value = false }
}
const selectedCollaborationExportUrl = computed(() => {
  const params = new URLSearchParams(filters)
  for (const id of selectedCollaborationIds.value) params.append('order_ids[]', String(id))
  return basePath.value + '/export?' + params.toString()
})
const exportUrl = () => `${basePath.value}/export?${new globalThis.URLSearchParams(filters).toString()}`
const omsExportUrl = () => `/orders/oms/export?${new globalThis.URLSearchParams(Object.entries({ ...filters, ...gridParams() }).filter(([, value]) => value !== undefined).map(([key, value]): [string, string] => [key, String(value)])).toString()}`
const goToPage = (page: number) => nav({ ...filters, page })
const orderPath = (order: Order) => order.order_kind === 'kol_fulfillment' ? `/kol/orders/${order.id}` : `/customers/orders/${order.id}`
const exceptionBusy = ref<number|null>(null)
const canResolveRow = (order:Order) => Boolean(props.canResolveException && (filters.view==='exception' || ['failed','conflict','retry_wait'].includes(order.tracking_sync_status??'')))
async function resolveException(order:Order) {
  if(!canResolveRow(order)||exceptionBusy.value!==null)return
  exceptionBusy.value=order.id
  try {
    const r=await axios.post('/logistics/orders/'+order.id+'/resolve-workbench-exception',{expected_workflow_revision:order.workflow_revision??0},{headers:currentCsrfHeaders()})
    publishGlobalFeedback({state:'SUCCESS',title:'解除异常',message:r.data.message})
  } catch(error) {
    publishGlobalFeedback({state:'BLOCKED',title:'异常尚未解除',message:axios.isAxiosError(error)?String(error.response?.data?.message??'请核对实际订单状态。'):'请核对实际订单状态。'})
  } finally {exceptionBusy.value=null;router.reload({only:['orders']})}
}
const customerRows = computed<GridListRow[]>(() => props.orders.data.map(order => ({
  id: order.id,
  order_url: orderPath(order),
  order_number: order.erp_order_id ?? '—',
  note: order.latest_order_note || '—',
  external_number: order.external_order_number ?? '—',
  email: order.customer_email ?? '—',
  source: order.source_label,
  partner: order.collaboration_partner?.name ?? (props.orderScope === 'collaboration' ? '待确认' : '—'),
  date: order.order_date ?? '—',
  recipient: order.address?.recipient_name ?? '—',
  country: order.address?.country ?? '—',
  city: order.address?.city ?? '—',
  sku: order.items?.map(orderSkuLabel).filter(Boolean).join(' / ') || '—',
  quantity: order.items?.reduce((sum, item) => sum + Number(item.quantity ?? 0), 0) ?? 0,
  product_names: order.items?.map(item => item.product_summary).filter(Boolean).join(' / ') || '—',
  warehouse: order.routing_warehouse?.name ?? order.shipment?.warehouse_name ?? '未分仓',
  routing_warehouse:order.routing_warehouse,
  can_edit_warehouse_route:Boolean(props.canEditWarehouseRoute),
  carrier: order.collaboration_tracking
    ? (order.collaboration_tracking.carriers.length
      ? order.collaboration_tracking.carriers.map(carrier => props.carrierLabels?.[carrier] ?? carrier).join(' / ')
      : (props.carrierLabels?.[order.collaboration_tracking.carrier ?? ''] ?? order.collaboration_tracking.carrier ?? '—'))
    : (order.shipment?.carrier ? (props.carrierLabels?.[order.shipment.carrier] ?? order.shipment.carrier) : '—'),
  tracking_carrier: order.collaboration_tracking ? (order.collaboration_tracking.carriers.length===1?order.collaboration_tracking.carriers[0]:null) : order.shipment?.carrier,
  tracking: order.collaboration_tracking ? (order.collaboration_tracking.tracking_number ?? '—') : (order.shipment?.tracking_number ?? '—'),
  shipment_notification: order.shipment_notification_status ?? '—',
  status: order.workflow_status_projection?.zh ?? order.order_status_label,
  workflow_status_projection: order.workflow_status_projection,
  workflow_revision: order.workflow_revision,
  can_edit_workflow_status: order.can_edit_workflow_status,
  workflow_status_options: order.workflow_status_options,
  owner: order.owner?.name ?? '—',
  contact: order.contact_user_name ?? '未分配',
  website_sync: order.tracking_sync_label ?? '—',
})))
const rowActions = useGridActions(() => [...(props.canResolveException ? [historical('resolve_exception','解除异常')] : []),historical('view_order','查看')])
const customerColumns: ColDef<GridListRow>[] = [
  gridColumn({ colId:'order_number', field:'order_number', headerName:'ERP订单号', width:185, sortable:true,
    cellRenderer:GlobalGridCell, cellRendererParams:{ mode:'link', hrefFor:(row:GridListRow)=>String(row.order_url) } }),
  gridColumn({ colId:'contact', field:'contact', headerName:'订单联络人', width:140 }),
  gridColumn({ colId:'note', field:'note', headerName:'备注', width:265, tooltipField:'note',
    cellStyle: params => params.value && params.value !== '—' ? { color:'#c62828', fontWeight:'600' } : null }),
  gridColumn({ colId:'external_number', field:'external_number', headerName:'来源单号', width:175 }),
  ...(props.orderKind==='kol_fulfillment'||props.orderScope==='external_warehouse'?[]:[gridColumn({ colId:'email', field:'email', headerName:'客户邮箱', width:235 })]),
  ...(props.orderScope === 'collaboration' ? [gridColumn({ colId:'partner', field:'partner', headerName:'合作商', width:150 })] : []),
  gridColumn({ colId:'source', field:'source', headerName:'来源', width:120, sortable:true }),
  gridColumn({ colId:'date', field:'date', headerName:'订单日期', width:145, sortable:true }),
  gridColumn({ colId:'recipient', field:'recipient', headerName:'收件人', width:150 }),
  gridColumn({ colId:'country', field:'country', headerName:'国家', width:110 }),
  gridColumn({ colId:'city', field:'city', headerName:'城市', width:135 }),
  gridColumn({ colId:'sku', field:'sku', headerName:'SKU', width:260 }),
  gridColumn({ colId:'quantity', field:'quantity', headerName:'产品数量', width:110 }),
  gridColumn({ colId:'product_names', field:'product_names', headerName:'产品名称', width:230 }),
  gridColumn({ colId:'warehouse', field:'warehouse', headerName:'所属分仓', width:192,
    cellRenderer:OrderWarehouseRouteGridCell,
    cellRendererParams:{canEditWarehouseRoute:props.canEditWarehouseRoute,warehouseRouteOptions:props.warehouseRouteOptions??[]} }),
  gridColumn({ colId:'carrier', field:'carrier', headerName:'物流商', width:140 }),
  gridColumn({ colId:'tracking', field:'tracking', headerName:'追踪单号', width:175 }),
  ...(props.orderScope === 'collaboration' ? [gridColumn({colId:'shipment_notification',field:'shipment_notification',headerName:'通知状态',width:125,
    cellStyle:params=>params.value==='未通知'?{color:'#b91c1c',fontWeight:'600'}:params.value==='已通知'?{color:'#237c78',fontWeight:'400'}:null})] : []),
  gridColumn({ colId:'status', field:'status', headerName:'工作状态', width:184,
    cellRenderer:OrderWorkflowGridCell }),
  gridColumn({ colId:'owner', field:'owner', headerName:'负责人', width:140 }),
  gridColumn({ colId:'website_sync', field:'website_sync', headerName:'官网同步', width:125,
    cellRenderer:GlobalGridCell, cellRendererParams:{ mode:'badge' } }),
  gridColumn({ colId:'actions', field:'id', headerName:'操作', width:185,
    cellRenderer:GlobalGridCell, cellRendererParams:{ mode:'actions',...rowActions.renderer,
      actionsFor:(row:GridListRow)=>{const o=props.orders.data.find(item=>item.id===Number(row.id));return [...(o&&canResolveRow(o)?[{id:'resolve_exception',label:'解除异常',onClick:()=>void resolveException(o)}]:[]),{id:'view_order',label:'查看',href:String(row.order_url)}]} } }),
]
const customerPager = computed(() => ({
  current_page:props.orders.current_page, last_page:props.orders.last_page,
  per_page:props.orders.per_page, total:props.orders.total,
}))
const customerFilterColumns = [
  'order_number','contact','external_number','email','source','date','recipient','country','city',
  'sku','quantity','product_names','warehouse','carrier','tracking','status','owner',
]
const customerFilterValues = computed(() => Object.fromEntries(
  customerFilterColumns.map(key => [key, filters[('grid_' + key) as keyof typeof filters] ?? '']),
))
const definitions: GridColumnDefinition<ColumnKey>[] = [
  { key: 'order_number', label: 'ERP订单号' },
  { key: 'contact', label: '订单联络人' },
  { key:'warehouse_route', label:'所属分仓' },
  { key: 'note', label: '备注' },
  ...(props.orderScope === 'collaboration' ? [{ key: 'partner' as const, label: '合作商' }, {key:'shipment_notification' as const,label:'通知状态'}] : []),
  { key: 'source', label: '来源' }, { key: 'date', label: '订单日期' }, { key: 'recipient', label: '收件人' },
  { key: 'country', label: '国家' }, { key: 'status', label: '订单状态' }, { key: 'owner', label: '负责人' },
]
const { columns, visibleColumns, toggle, startDrag, drop, reset, syncState } = useAccountGridPreferences<ColumnKey>({ namespace: 'grid.orders.index.v1', definitions, requiredKeys: ['order_number','warehouse_route'] })
</script>

<template>
  <Head v-if="!inPilotHost" :title="`${heading} · BYL ERP`" />
  <component :is="fixedCollaborationPartner==='CHUNYI' ? ChunyiMinimalLayout : PageLayout" v-bind="fixedCollaborationPartner==='CHUNYI' ? {active:'order',canImport:canImportOmsOrders,canPrice:canChunyiPricing,canAccounting:canCollaborationAccounting} : {title:heading,breadcrumbs:['BYL ERP',heading]}">
    <section class="mvp-page orders-page">
      <div class="mvp-page-heading">
        <div>
          <template v-if="orderScope === 'collaboration'">
            <div class="collaboration-workspaces"><h2>{{ heading }}</h2>
              <nav v-if="fixedCollaborationPartner!=='CHUNYI'" aria-label="合作商工作台" class="collaboration-partner-tabs">
                <Link :href="partnerWorkspaceUrl('')" @mouseenter="warmWorkspace(partnerWorkspaceUrl(''))" @mouseleave="cancelWorkspaceWarm" @click.capture="cachedWorkspaceClick($event,partnerWorkspaceUrl(''))" class="view-tab" :class="{active: !props.filters.partner_id}">全部合作商</Link>
                <Link v-for="partner in pinnedCollaborationPartners" :key="partner.id" :href="partnerWorkspaceUrl(String(partner.id))" @mouseenter="warmWorkspace(partnerWorkspaceUrl(String(partner.id)))" @mouseleave="cancelWorkspaceWarm" @click.capture="cachedWorkspaceClick($event,partnerWorkspaceUrl(String(partner.id)))" class="view-tab" :class="{active: String(props.filters.partner_id ?? '') === String(partner.id)}">{{ partner.name }}</Link>
                <select aria-label="更多合作商" :value="activePartner && otherCollaborationPartners.some(p=>p.id===activePartner?.id) ? filters.partner_id : filters.partner_id === 'unassigned' ? 'unassigned' : ''" @change="router.get(partnerWorkspaceUrl(($event.target as HTMLSelectElement).value))">
                  <option value="">更多合作商</option><option v-for="p in otherCollaborationPartners" :key="p.id" :value="String(p.id)">{{ p.name }}</option><option value="unassigned">待确认（历史）</option>
                </select>
              </nav>
              <div v-if="fixedCollaborationPartner==='CHUNYI'"><nav class="collaboration-partner-tabs"><Link :href="basePath+'?view_state=all'" :class="['view-tab',{active:filters.view_state==='all'}]">全部订单</Link><Link :href="basePath+'?view_state=pending'" :class="['view-tab',{active:filters.view_state==='pending'}]">待发货</Link><Link :href="basePath+'?view_state=shipped'" :class="['view-tab',{active:filters.view_state==='shipped'}]">已发货</Link></nav></div>
            </div>
          </template>
          <template v-else><p v-if="orderKind !== 'customer'" class="mvp-kicker">订单核心</p><h2>{{ heading }}</h2><p v-if="orderKind !== 'customer'">统一维护 Website、KOL 和 Manual Other 订单。</p></template>
        </div>
        <div class="mvp-actions page-header-actions">
          <Link v-if="modernNativeKind" class="mvp-button" :href="gridToggleUrl(!modernCustomerGrid)">{{ modernCustomerGrid ? '返回原表' : '切换新版表' }}</Link>
          <Link v-else-if="omsGridAvailable" class="mvp-button" :href="gridToggleUrl(!omsGridEnabled)">{{ omsGridEnabled ? '返回原列表' : '体验 OMS Grid' }}</Link>
          <OrderOmsTransfer v-if="orderScope === 'collaboration' && fixedCollaborationPartner !== 'CHUNYI'" :can-amazon="canAmazonFbm" :default-partner-id="activePartner ? String(activePartner.id) : undefined" :default-partner-code="activePartner?.code" export-url="" :can-import="canImportOmsOrders ?? false" :can-confirm-import="canConfirmOmsOrders ?? false" :can-export="false" :total="orders.total" :selected-order-ids="[]" />
          <Link v-if="canPartnerPricing && orderScope === 'collaboration' && fixedCollaborationPartner !== 'CHUNYI' && !['CHUNYI','MTZN'].includes(activePartner?.code??'')" class="mvp-button" :href="'/orders/collaboration/pricing' + (filters.partner_id && filters.partner_id !== 'unassigned' ? '?partner_id=' + encodeURIComponent(filters.partner_id) : '')">合作资料</Link>
          <Link v-if="canManageTrash && fixedCollaborationPartner!=='CHUNYI'" class="mvp-button" href="/orders/trash">回收站（管理员）</Link>
          <Link v-if="fixedCollaborationPartner!=='CHUNYI'" class="mvp-button" href="/orders/archive">归档清单</Link>
          <a v-if="canExport && !omsGridEnabled" class="mvp-button" :href="exportUrl()">导出 CSV</a>
          <button v-if="canAmazonFbm && canExport && selectedCollaborationIds.length" type="button" class="mvp-button" :disabled="amazonExportBusy" @click="exportAmazonShipment">Amazon 发货反馈（开发版）</button>
          <a v-if="canExport && collaborationSelectionEnabled && selectedCollaborationIds.length" class="mvp-button mvp-button-primary" :href="selectedCollaborationExportUrl" data-testid="download-collaboration-selected">下载已选 {{ selectedCollaborationIds.length }} 单</a>
          <Link v-if="orderKind === 'kol_fulfillment' && canPreviewKolLinks" class="mvp-button" href="/kol/orders/link-preview" data-testid="kol-order-link-preview">历史关联预览</Link>
          <template v-if="orderKind === 'all' && orderScope !== 'external_warehouse' && fixedCollaborationPartner!=='CHUNYI'">
            <Link class="mvp-button" href="/customers/orders/create">新建客户订单</Link>
            <Link class="mvp-button mvp-button-primary" href="/kol/orders/create">新建网红订单</Link>
          </template>
          <Link v-else-if="orderKind !== 'all'" class="mvp-button mvp-button-primary" :href="`${basePath}/create`">新建订单</Link>
        </div>
      </div>
      <div v-if="fixedCollaborationPartner!=='CHUNYI'" class="order-views-bar" aria-label="订单视图">
        <button v-for="view in systemViews" :key="view.key" type="button" class="view-tab" :class="{ active: filters.view === view.key }" @click="applySystemView(view.key)">{{ view.label }}</button>
        <span v-if="savedViews.length" class="views-divider" aria-hidden="true"></span>
        <div v-for="saved in savedViews" :key="saved.id" class="saved-view-chip">
          <button type="button" class="view-tab saved" @click="applySavedView(saved)">{{ saved.name }}</button>
          <button type="button" class="saved-view-delete" :aria-label="`删除视图 ${saved.name}`" @click="deleteSavedView(saved)">×</button>
        </div>
        <button type="button" class="view-tab add-view" @click="showNewView = !showNewView">＋ 新建视图</button>
      </div>

      <form v-if="showNewView" class="new-view-panel" @submit.prevent="saveCurrentView">
        <label>视图名称<input v-model="newViewName" maxlength="100" placeholder="例如：美国待发"></label>
        <span>保存当前筛选条件，不复制订单。</span>
        <div class="mvp-actions"><button class="mvp-button mvp-button-primary" type="submit" :disabled="!newViewName.trim()">保存视图</button><button class="mvp-button" type="button" @click="showNewView = false">取消</button></div>
      </form>

      <form v-if="fixedCollaborationPartner!=='CHUNYI' || !modernGridEnabled" class="mvp-toolbar" @submit.prevent="submit">
        <input v-if="!modernGridEnabled" v-model="filters.search" aria-label="搜索订单" placeholder="ERP订单号 / 客户邮箱 / 来源单号 / 收件人；数据库ID请用 dbid:7008">
        <input v-if="!modernGridEnabled" v-model="filters.grid_contact" aria-label="订单联络人" placeholder="订单联络人">

        <select v-model="filters.source_type" aria-label="来源"><option value="">全部来源</option><option v-for="source in sourceTypes" :key="source.value" :value="source.value">{{ source.label }}</option></select>
          <select v-model="filters.order_status" aria-label="真实订单状态"><option value="">全部真实状态</option><option value="pending_shipment">待发货</option><option value="shipped">已发货</option><option value="completed">已完结</option><option value="completed_delivered">完结&送达</option><option value="cancelled">已取消</option></select><select v-model="filters.workflow_status" aria-label="员工工作进度"><option value="">全部工作进度</option><option v-for="option in workflowStatusOptions" :key="option.code" :value="option.code">{{ option.zh }}</option></select>
        <button class="mvp-button" type="submit">筛选</button>
      </form>

      <div v-if="!modernGridEnabled" class="mvp-table-wrap"><table class="mvp-table"><thead><tr><th v-if="collaborationSelectionEnabled"><input type="checkbox" aria-label="选择当前页" :checked="allLegacySelected" @change="toggleLegacyAll(($event.target as HTMLInputElement).checked)"></th><th v-for="column in visibleColumns" :key="column.key">{{ column.label }}</th><th>官网同步</th><th>操作</th><ColumnSettingsHeader :columns="columns" :required-keys="['order_number','warehouse_route']" :sync-state="syncState" @toggle="toggle" @start-drag="startDrag" @drop="drop" @reset="reset" /></tr></thead><tbody><tr v-for="order in orders.data" :key="order.id"><td v-if="collaborationSelectionEnabled"><input type="checkbox" :aria-label="'选择订单 '+order.id" :checked="selectedCollaborationIds.includes(order.id)" @change="toggleLegacySelection(order.id,($event.target as HTMLInputElement).checked)"></td><td v-for="column in visibleColumns" :key="column.key"><template v-if="column.key === 'order_number'"><Link :href="orderPath(order)">{{ order.erp_order_id ?? '—' }}</Link><small v-if="order.source_label === 'WooCommerce' && order.external_order_number" class="order-source-reference">来源订单：{{ order.external_order_number }}</small></template><template v-else-if="column.key === 'contact'">{{ order.contact_user_name ?? '未分配' }}</template><template v-else-if="column.key === 'note'"><span class="orders-latest-note" :title="order.latest_order_note || ''">{{ order.latest_order_note || '—' }}</span></template><template v-else-if="column.key === 'source'">{{ order.source_label }}</template><template v-else-if="column.key === 'partner'">{{ order.collaboration_partner?.name ?? '待确认' }}</template><template v-else-if="column.key === 'shipment_notification'">{{ order.shipment_notification_status ?? '—' }}</template><template v-else-if="column.key === 'date'">{{ order.order_date }}</template><template v-else-if="column.key === 'recipient'">{{ order.address?.recipient_name ?? '—' }}</template><template v-else-if="column.key === 'country'">{{ orderCountryLabel(order.address?.country) }}</template><template v-else-if="column.key === 'warehouse_route'"><OrderWarehouseRouteSelect v-if="order.routing_warehouse" :order-id="order.id" :projection="order.routing_warehouse" :can-edit="Boolean(canEditWarehouseRoute)" :options="warehouseRouteOptions??[]" /><span v-else>—</span></template><template v-else-if="column.key === 'status'"><OrderWorkflowStatusPill v-if="order.workflow_status_projection" :order-id="order.id" :projection="order.workflow_status_projection" :revision="order.workflow_revision" :can-edit="Boolean(order.can_edit_workflow_status)" :options="order.workflow_status_options ?? workflowStatusOptions" /><span v-else>—</span></template><template v-else>{{ order.owner_label ?? '—' }}</template></td><td><span v-if="order.tracking_sync_status !== null && order.tracking_sync_status !== undefined" class="orders-sync-pill" :class="order.tracking_sync_status ?? 'pending'" :title="[order.tracking_sync_reason, order.tracking_sync_verified_at ? '最近官网验证：' + new Date(order.tracking_sync_verified_at).toLocaleString('zh-CN', { hour12: false }) : '尚无官网验证记录'].filter(Boolean).join('；')">{{ order.tracking_sync_label ?? '待同步' }}</span><span v-else>—</span></td><td><button v-if="canResolveRow(order)" type="button" class="mvp-button" :disabled="exceptionBusy!==null" @click="resolveException(order)">解除异常</button> <Link :href="orderPath(order)">查看</Link></td></tr><tr v-if="orders.data.length === 0"><td :colspan="visibleColumns.length + 3 + (collaborationSelectionEnabled?1:0)" class="mvp-empty">暂无符合条件的订单</td></tr></tbody></table><div v-if="collaborationSelectionEnabled && selectedCollaborationIds.length" class="mvp-actions"><strong>已选 {{ selectedCollaborationIds.length }} 条</strong><button v-if="canManageShipmentNotifications" type="button" class="mvp-button mvp-button-primary" :disabled="notificationBusy || !canMarkSelected" @click="setShipmentNotifications(true)">批量已通知</button><button v-if="canManageShipmentNotifications" type="button" class="mvp-button" :disabled="notificationBusy || !canRevokeSelected" @click="setShipmentNotifications(false)">撤销已通知</button><button type="button" class="mvp-button" @click="clearCollaborationSelection">清空选择</button></div></div>
      <Suspense v-if="modernCustomerGrid">
        <GlobalGrid :action-definitions="rowActions.definitions.value" @action-choices-change="rowActions.setChoices" :order-fields="orderFields" :column-settings-version="orderFields?2:1"
        :namespace="orderScope === 'collaboration' ? 'grid.orders.collaboration.global.v1' : (orderKind==='kol_fulfillment'?'grid.orders.kol.global.v1':(orderScope==='external_warehouse'?'grid.orders.procurement.global.v1':'grid.orders.customer.global.v1'))"
        :title="heading"
        :rows="customerRows"
        :columns="customerColumns"
        :required-column-ids="['order_number','warehouse']"
        :page="customerPager"
        :search="props.filters.search ?? ''"
        search-placeholder="搜索订单号 / 客户邮箱 / 收件人 / SKU..."
        :filter-columns="customerFilterColumns"
        :filter-values="customerFilterValues"
        :sort="props.filters.sort ? { colId: props.filters.sort, direction: props.filters.direction === 'asc' ? 'asc' : 'desc' } : undefined"
        @page-change="goToPage"
        @page-size-change="gridPageSize"
        @sort-change="gridSort"
        @search-change="gridSearch"
        @column-search-change="gridColumnSearch"
        :enable-selection="collaborationSelectionEnabled"
        :selected-order-ids="selectedCollaborationIds"
        @selection-change="onCollaborationSelection"
        >
          <template #footer-left><div v-if="collaborationSelectionEnabled && selectedCollaborationIds.length" class="mvp-actions"><strong>已选 {{ selectedCollaborationIds.length }} 条</strong><button v-if="canManageShipmentNotifications" type="button" class="mvp-button mvp-button-primary" data-testid="batch-shipment-notified" :disabled="notificationBusy || !canMarkSelected" @click="setShipmentNotifications(true)">批量已通知</button><button v-if="canManageShipmentNotifications" type="button" class="mvp-button" data-testid="batch-shipment-notification-revoke" :disabled="notificationBusy || !canRevokeSelected" @click="setShipmentNotifications(false)">撤销已通知</button><button type="button" class="mvp-button" @click="clearCollaborationSelection">清空选择</button></div></template>
        </GlobalGrid>
        <template #fallback>
          <div class="orders-grid-loading" role="status">正在加载订单表格… 网络较慢时可 <Link :href="gridToggleUrl(false)">返回原表</Link></div>
        </template>
      </Suspense>
      <Suspense v-else-if="omsGridEnabled">
        <OrderOmsGrid
        :title="heading"
        :orders="orders"
        :filters="props.filters"
        :can-resolve-exception="canResolveException"
        :resolve-exception="(id:number)=>{const o=orders.data.find(item=>item.id===id);if(o)void resolveException(o)}"
        :can-edit-workflow-status="canEditWorkflowStatus"
        :workflow-status-options="workflowStatusOptions"
        :can-edit-warehouse-route="Boolean(canEditWarehouseRoute)"
        :warehouse-route-options="warehouseRouteOptions??[]"
        :export-url="omsExportUrl()"
        :can-import="canImportOmsOrders ?? false"
        :can-confirm-import="canConfirmOmsOrders ?? false"
        :can-export="canExportOmsOrders ?? false"
        @page-change="goToPage"
        @page-size-change="gridPageSize"
        @sort-change="gridSort"
        @search-change="gridSearch"
        @column-search-change="gridColumnSearch"
        />
        <template #fallback><div class="orders-grid-loading" role="status">正在加载 OMS 表格…</div></template>
      </Suspense>
      <div v-if="!modernGridEnabled && orders.last_page > 1" class="mvp-pagination"><button class="mvp-button" type="button" :disabled="orders.current_page <= 1" @click="goToPage(orders.current_page - 1)">上一页</button><span>第 {{ orders.current_page }} / {{ orders.last_page }} 页 · 共 {{ orders.total }} 条</span><button class="mvp-button" type="button" :disabled="orders.current_page >= orders.last_page" @click="goToPage(orders.current_page + 1)">下一页</button></div>
    </section>
  </component>
</template>

<style scoped>
.collaboration-workspaces,.collaboration-partner-tabs{display:flex;align-items:center;gap:6px;flex-wrap:wrap}
.collaboration-workspaces h2{margin:0}
.collaboration-partner-tabs .view-tab{text-decoration:none;white-space:nowrap}
.collaboration-partner-tabs select{max-width:150px;font-size:12px}

.order-source-reference{display:block;font-size:11px;color:var(--byl-text-muted);margin-top:2px}
.orders-latest-note{display:block;color:#c62828;font-weight:600;max-width:265px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.orders-grid-loading{display:flex;align-items:center;justify-content:center;min-height:140px;margin:8px 0;padding:20px;border:1px dashed #ccd5dc;background:white;border-radius:8px;font-size:13px;color:#475569}.orders-grid-loading a{margin-left:4px;color:#116b57;text-decoration:underline}
.order-views-bar{display:flex;align-items:center;gap:7px;flex-wrap:wrap;margin:0 0 14px}.view-tab{border:1px solid var(--byl-color-border,#d9e1e5);background:var(--byl-color-surface,#fff);border-radius:999px;padding:7px 12px;cursor:pointer;font-size:13px}.view-tab.active{background:var(--byl-status-bg);color:var(--byl-status-ink);font-weight:700}.view-tab.saved{border-radius:999px 0 0 999px}.saved-view-chip{display:inline-flex}.saved-view-delete{border:1px solid var(--byl-color-border,#d9e1e5);border-left:0;background:var(--byl-color-surface,#fff);border-radius:0 999px 999px 0;padding:0 9px;cursor:pointer}.views-divider{width:1px;height:24px;background:var(--byl-color-border,#d9e1e5);margin:0 2px}.add-view{border-style:dashed}.new-view-panel{display:flex;align-items:end;gap:14px;flex-wrap:wrap;padding:12px 14px;margin-bottom:14px;border:1px solid var(--byl-color-border,#d9e1e5);border-radius:10px;background:var(--byl-color-surface,#fff)}.new-view-panel label{display:flex;flex-direction:column;gap:5px;font-size:12px}.new-view-panel input{min-width:240px;padding:8px 10px;border:1px solid var(--byl-color-border,#d9e1e5);border-radius:8px}.new-view-panel>span{font-size:12px;opacity:.7;padding-bottom:9px}
.orders-sync-pill{display:inline-flex;padding:3px 7px;border-radius:5px;font-size:11px;font-weight:700;background:#fff1d6;color:#92400e;white-space:nowrap}.orders-sync-pill.completed{background:#dcfce7;color:#166534}.orders-sync-pill.failed{background:#fee2e2;color:#991b1b}.orders-sync-pill.retry_wait{background:#fef3c7;color:#92400e}.orders-sync-pill.processing{background:#dbeafe;color:#1d4ed8}.orders-sync-pill.partial{background:#fef3c7;color:#92400e}
</style>
