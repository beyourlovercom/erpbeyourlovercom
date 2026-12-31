<script setup lang="ts">
import { existingGridAction as historical, useGridActions } from '../../../Components/DataGrid/useGridActions'
import TrackingNumber from "../../../Components/DataGrid/TrackingNumber.vue"
import { requestWorkspaceNavigation } from '../../../lib/workspaceNavigation'
import type {OrderFieldRegistryProjection} from '../../../Components/DataGrid/orderFieldRegistry'
import { orderSkuLabel, orderMaterialNames } from '../../../lib/orderSkuLabel'
import { orderCountryLabel } from '../../../lib/countryStandard'
import { Head, router } from '@inertiajs/vue3'
import axios from 'axios'
import { computed, defineAsyncComponent, nextTick, reactive, ref, watch, onMounted, onUnmounted, onActivated, onDeactivated } from 'vue'
import AuthenticatedLayout from '../../../Layouts/AuthenticatedLayout.vue'
import { pilotPageLayout } from '../../../lib/workspaceKeepAlivePilot'
const PageLayout = pilotPageLayout(AuthenticatedLayout)
const inPilotHost = PageLayout !== AuthenticatedLayout
import { useWorkspaceActivity } from '../../../lib/workspaceActivity'
const workspaceActivity = useWorkspaceActivity()
import OrderWorkflowStatusPill from '../../../Components/Orders/OrderWorkflowStatusPill.vue'
import ColumnSettingsHeader from '../../../Components/DataGrid/ColumnSettingsHeader.vue'
import type { NewValueParams, ColDef } from 'ag-grid-community'
import GlobalGridCell from '../../../Components/DataGrid/GlobalGridCell.vue'
import OrderWorkflowGridCell from '../../../Components/Orders/OrderWorkflowGridCell.vue'
import OrderWarehouseRouteSelect from '../../../Components/Orders/OrderWarehouseRouteSelect.vue'
import OrderWarehouseRouteGridCell from '../../../Components/Orders/OrderWarehouseRouteGridCell.vue'
import DomesticGridActionCell from '../Domestic/DomesticGridActionCell.vue'
import DomesticGridPendingCell from '../Domestic/DomesticGridPendingCell.vue'
import DomesticGridPendingRouteCell from '../Domestic/DomesticGridPendingRouteCell.vue'
import OverseaReviewWarehouseCell from './OverseaReviewWarehouseCell.vue'
import GridBatchFooterControls from '../../../Components/DataGrid/GridBatchFooterControls.vue'
import { currentCsrfHeaders } from '../../../lib/csrfHeaders'
import { gridColumn, type GridListRow } from '../../../Components/DataGrid/useGlobalGridListAdapter'
const GlobalGrid = defineAsyncComponent(() => import('../../../Components/DataGrid/GlobalGrid.vue'))
import { useAccountGridPreferences, type GridColumnDefinition } from '../../../Composables/useAccountGridPreferences'
import { publishGlobalFeedback } from '../../../lib/globalFeedback'
import { downloadLogisticsExport } from '../../../lib/downloadLogisticsExport'
import { warehousePreflightMessage } from '../../../lib/warehousePreflightMessage'
import { withManualBusinessRisk, ManualBusinessRiskChallenge } from '../../../lib/withManualBusinessRisk'
import { resolveWarehousePortal } from '../../../lib/warehousePortal'

type WarehouseOption = { key:string; id:number; code:string; label:string; carrier:string|null; url:string }
type Item = { sku:string|null; quantity:number; material_full_name?:string|null }
type CarrierServiceOption = { id:number; key:string; value:string; label:string; name_en:string|null; name_zh:string|null }
type CarrierOption = { value:string; label:string; default_service_id:number|null; default_service_value:string|null; services:CarrierServiceOption[] }
type DispatchProjection = {status:string;label:string;detail:string;oms_order_no:string|null;last_checked_at:string|null;failure_code:string|null;can_retry_local_block:boolean;can_prepare_cancelled_retry?:boolean}
type OmsSnapshot = {
  state:string; oms_order_no:string|null; oms_status_code:string|null
  oms_status_checked_at:string|null; oms_tracking_no:string|null
  failure_code:string|null; oms_status_failure_code:string|null
}
type WebDraft = {state:string;oms_order_no:string|null;attempt_ref:string;failure_code:string|null}
type ShipOutDispatchState = { attempted:boolean; is_oms_created:boolean; status:string; label:string; provider_order_id:string|null }
type OmsPreflight = {
  order_id:number; blockers:string[]; ready:boolean; payload_hash:string
  oms_warehouse:string; items:Item[]; already_attempted:boolean
}
type OmsStatusResult = {
  read_only:boolean; fresh:boolean; oms_order_no:string; oms_status_code:string|null
  oms_status_label:string; oms_tracking_no:string|null; oms_status_checked_at:string|null
  oms_status_failure_code:string|null; erp_status_unchanged:boolean; woo_status_unchanged:boolean
}
type ShipOutPreflight = {
  order_id:number; ship_date:string; shipping_mode?:'9'|'10'; order_no:string|null; items:{omsSku:string;qty:number}[]
  blockers:string[]; ready:boolean; payload_hash:string|null; already_attempted:boolean
}
type ShipOutStatus = {
  state:string; reason:string; order_no?:string; provider_order_id?:string
  provider_order_status?:number; tracking_number?:string|null; carrier_id?:number|null
  shipped_time_utc?:string|null; read_only:boolean; erp_shipment_unchanged?:boolean
}
type Row = {
  line:number; order_id:number; erp_order_id:string|null; contact_user_name?:string|null; order_url:string|null; fulfillment_parent_id?:number|null; order_date?:string|null; recipient_name:string|null; country:string|null
  warehouse_id:number; warehouse_code?:string|null; warehouse_name:string|null; carrier:string|null; service:string|null; carrier_selection_source:string|null; tracking_number:string|null
  progress:string; note:string|null; reviewer_name?:string|null; reviewed_at?:string|null; xlwms?:OmsSnapshot|null; warehouse_dispatch?:DispatchProjection; retry_released?:boolean; manual_takeover?:boolean; shipout_retry_enabled?:boolean; routing_revision?:number; can_request_cancelled_moreplus_ny_transfer?:boolean; can_request_unsubmitted_transfer?:boolean; review_status:'approved'|'pending'|'stockout'; shipment_status:string; workflow_status_projection?:{code:string;zh:string;en:string;color:string;source:string;mutable:boolean}|null; workflow_revision?:number; can_edit_workflow_status?:boolean; workflow_status_options?:{code:string;zh:string;en:string;color:string;mutable:boolean}[]; order_kind?:string; routing_warehouse?:{code:string;name:string;source:string;revision:number}; source_type?:string; tracking_sync_status?:string|null; tracking_sync_reason?:string|null; tracking_sync_verified_at?:string|null; shipped_at?:string|null; items:Item[]
  stock_details?:CanadaStockDetail[]
  web_draft?:WebDraft|null
  shipout_production?:ShipOutDispatchState|null
}
type PageRows = { data:Row[]; current_page:number; last_page:number; per_page:number; total:number; from:number|null; to:number|null; links?:{url:string|null;label:string;active:boolean}[] }
type ColumnKey = 'line'|'order'|'contact'|'order_date'|'status'|'route'|'warehouse'|'carrier'|'service'|'tracking'|'note'|'recipient'|'country'|'items'|'material_full_name'
const columnDefinitions: GridColumnDefinition<ColumnKey>[] = [
  { key:'line', label:'#', defaultVisible:true },
  { key:'order', label:'订单号', defaultVisible:true },
  { key:'contact', label:'订单联络人', defaultVisible:true },
  { key:'order_date', label:'订单日期', defaultVisible:true },
  { key:'status', label:'统一状态', defaultVisible:true },
  { key:'route', label:'所属分仓', defaultVisible:true },
  { key:'warehouse', label:'Stock 仓库', defaultVisible:true },
  { key:'carrier', label:'物流商', defaultVisible:true },
  { key:'service', label:'运输 / 服务类型', defaultVisible:true },
  { key:'tracking', label:'追踪单号 Tracking No.', defaultVisible:true },
  { key:'note', label:'备注', defaultVisible:true },
  { key:'recipient', label:'收件人', defaultVisible:true },
  { key:'country', label:'国家', defaultVisible:true },
  { key:'items', label:'SKU / 数量', defaultVisible:true },
  { key:'material_full_name', label:'库存表名称', defaultVisible:false },
]
type TrackingImportRow = { row:number; order_id:number|null; order_number:string; tracking_number:string; carrier:string|null; shipped_at:string; shipped_time_source:'provider'|'apply'; provider_order_reference:string|null; provider_service:string|null; provider_status:string|null; status:'apply'|'noop'|'blocked'; message:string }
type TrackingImportPreview = { token:string; rows:TrackingImportRow[]; apply_count:number; noop_count:number; blocked_count:number; risk_count?:number }
const props = defineProps<{
  billingManagerEntry?:boolean; billingManagerEnabled?:boolean;
  orderFields?:OrderFieldRegistryProjection|null
  warehouseKey:string; warehouse:WarehouseOption|null; warehouseOptions:WarehouseOption[]; view:string
  gridPreferenceNamespace?:string; globalGridEnabled?:boolean; gridSearch?:string; gridSort?:{colId:string;direction:'asc'|'desc'}|null; gridFilters?:Record<string,string>
  shipoutProductionBatchUi?:boolean; shipoutProductionBatchDryRun?:boolean; shipoutProductionBatchPaused?:boolean;
  caBatchUi?:boolean; caBatchPaused?:boolean; caLatestBatch?:{id:string;status:string;dry_run:boolean;total:number}|null;
  nyBatchUi?:boolean; nyBatchPaused?:boolean; nyLatestBatch?:{id:string;status:string;dry_run:boolean;total:number}|null;
  deTianyunBatchUi?:boolean; deTianyunBatchLiveEnabled?:boolean; deTianyunBatchSimulation?:boolean;
  deTianyunLatestBatch?:{id:string;status:string;dry_run:boolean;total:number}|null;
  shipoutProductionLatestBatch?:{id:string;status:string;dry_run:boolean;total:number}|null;
  shipoutProductionUi?:boolean; shipoutProductionReadEnabled?:boolean; shipoutProductionDispatchEnabled?:boolean; shipoutProductionMinOrderId?:number; shipoutProductionOperatorAllowed?:boolean
  workflowStatusOptions?:{code:string;en:string;zh:string;color:string;mutable:boolean}[];
  warehouseRouteOptions?:{code:string;name:string}[];
  canEditWarehouseRoute?:boolean; manualTransferWarehouses?:{id:number;code:string;name:string}[];
  rows:PageRows; viewCounts:Record<string,number>; canReview:boolean; canArchive?:boolean; canOperate:boolean; canResolveException?:boolean; canTrackingSync?:boolean; shipoutSandboxReadEnabled?:boolean; shipoutSandboxDispatchEnabled?:boolean; shipoutSandboxTrackingApplyEnabled?:boolean; shipoutSandboxAuthorizedOrderNo?:string; shipoutSandboxSpecifiedChannel?:{id:string;label:string}|null; shipoutSandboxOwnLabelEnabled?:boolean; carrierOptions:CarrierOption[]; trackingImportPreview:TrackingImportPreview|null; xlwmsAuthorizedOrderId?:number; xlwmsBatchEnabled?:boolean; xlwmsOmsWebEnabled?:boolean

}>()

const grid = reactive(useAccountGridPreferences<ColumnKey>({
  namespace:'grid.logistics.oversea.workbench.v1',
  definitions:columnDefinitions,
}))
const canEditRow = computed(() => props.canOperate || (props.canReview && props.view === 'review'))
const gridEnabled = computed(() => props.globalGridEnabled === true)
const overseaGridNamespace = computed(() => props.gridPreferenceNamespace ?? ('grid.logistics.oversea.'+(props.warehouseKey==='us-amz'?'us-amz.':'')+props.view+'.global.v1'))
const activeOperationId = ref<number|null>(null)
const gridSearchText = ref(props.gridSearch??'')
// Domestic-style single-toolbar filters: avoid AG Grid's mostly-empty floating-filter row.
const showGridFilters = ref(false)
const gridCarrierDraft = ref(props.gridFilters?.carrier??'')
const gridTrackingDraft = ref(props.gridFilters?.tracking??'')
const gridContactDraft = ref(props.gridFilters?.contact??'')
watch(()=>[props.gridFilters?.carrier,props.gridFilters?.tracking,props.gridFilters?.contact],()=>{
  gridCarrierDraft.value=props.gridFilters?.carrier??''
  gridTrackingDraft.value=props.gridFilters?.tracking??''
  gridContactDraft.value=props.gridFilters?.contact??''
})
const activeFilterCount = computed(()=>['carrier','tracking','contact'].filter(key=>Boolean(props.gridFilters?.[key])).length)

watch(() => props.gridSearch, value => {gridSearchText.value=value??''})
watch(() => [props.warehouseKey, props.view, props.rows.current_page], () => {activeOperationId.value=null})
// Only the updated row is changed after save. Navigation and filtering
// still read the canonical server state.
const visibleRows = ref<Row[]>([...props.rows.data])
const visibleTotal = ref(props.rows.total)
const liveViewCounts = reactive<Record<string,number>>({...props.viewCounts})
watch(() => props.rows, next => {
  visibleRows.value=[...next.data]
  visibleTotal.value=next.total
})
watch(() => props.viewCounts, next => Object.assign(liveViewCounts,next))
const inlineSaveBusy = reactive<Record<number,boolean>>({})
const inlineSaveFeedback = reactive<Record<number,string>>({})
const trackingSelection = ref<number[]>([])
const exportSelection = ref<number[]>([])
const selectedExportQuery = computed(() => new URLSearchParams(
  exportSelection.value.map(id => ['order_ids[]', String(id)]),
).toString())
const reviewSelection = ref<number[]>([])
const returnAllocationSelection = ref<number[]>([])
// All visible eligible rows may be operationally archived, independently of
// review/shipout/tracking eligibility. This does not grant archive permission.
const archiveSelection = ref<number[]>([])
const archivePending = ref<number[]|null>(null)
const selectLegacyArchive = (id:number,checked:boolean) => {
  archiveSelection.value=checked?[...new Set([...archiveSelection.value,id])]:archiveSelection.value.filter(v=>v!==id)
}
type BulkShipRow = {
  order_id:number;order_no:string;warehouse:string|null;tracking_number:string
  eligible:boolean;message:string;status?:string;ok?:boolean
}
type BulkShipPreview = {
  token:string;expires_in_seconds:number;total:number;eligible_count:number
  blocked_count:number;results:BulkShipRow[];warning:string
}
type BulkShipResult = {
  total:number;success_count:number;failed_count:number;results:BulkShipRow[]
}
const bulkShipSelection = ref<number[]>([])
const bulkShipPreview = ref<BulkShipPreview|null>(null)
const bulkShipReport = ref<BulkShipResult|null>(null)
const bulkShipBusy = ref(false)
const bulkShipMessage = ref('')
const bulkShipAcknowledged = ref(false)
const bulkShipPendingIds = ref<number[]>([])
const isAmazon = computed(()=>props.warehouseKey==='us-amz')
const isAmazonRow = (row:Row) => String(row.warehouse_code??'').toUpperCase()==='US-AMZ' || props.warehouseOptions.some(w=>w.code==='US-AMZ'&&w.id===row.warehouse_id)
const bulkShipPreviewScope = computed(()=>!isAmazon.value && props.canOperate && ['pending','issued'].includes(props.view))
const bulkShipSelectedCount = computed(() => props.canArchive
  ? archiveSelection.value.length : bulkShipSelection.value.length)

const reviewBusy = ref(false)
const bulkBusy = ref(false)
const gridReviewError = ref('')
const trackingBusy = ref(false)
const trackingFeedback = ref('')
const recoverySync = (row:Row) => row.shipment_status==='shipped' && !!row.tracking_number && !!row.carrier && !!row.shipped_at
  && ['failed','conflict','retry_wait'].includes(row.tracking_sync_status??'')
const eligibleForTracking = (row:Row) => !!row.tracking_number?.trim() && (row.tracking_sync_status!=='conflict'||recoverySync(row)) && !['completed'].includes(row.tracking_sync_status ?? '')
const eligibleForBatchTracking = (row:Row) => row.source_type === 'woocommerce'
  && row.shipment_status === 'shipped' && !!row.tracking_number && !!row.carrier && !!row.shipped_at
  && !['completed','conflict'].includes(row.tracking_sync_status ?? '')
const chooseTracking = (id:number, checked:boolean) => {
  trackingSelection.value=checked?[...new Set([...trackingSelection.value,id])]:trackingSelection.value.filter(v=>v!==id)
}
const pushTracking = async (ids:number[], manualOverride = false) => {
  if(!props.canTrackingSync || !ids.length || trackingBusy.value)return
  trackingBusy.value=true
  trackingFeedback.value=''
  const recoveryRow=ids.length===1?props.rows.data.find(row=>row.order_id===ids[0]&&recoverySync(row)):undefined
  if(recoveryRow){
    try{
      const result=await withManualBusinessRisk('订单 '+(recoveryRow.erp_order_id??recoveryRow.order_id),
        {order_ids:ids,recover_failure:true},payload=>axios.post('/logistics/tracking-outbound/selected',payload,{headers:{Accept:'application/json'}}))
      if(!result)return
      trackingFeedback.value=String(result.data?.message??'请核对实际同步结果')
      publishGlobalFeedback({state:result.data?.status==='completed'?'SUCCESS':'BLOCKED',title:result.data?.status==='completed'?'官网同步已验证':'官网同步尚未完成',message:trackingFeedback.value})
      router.reload({only:['rows','viewCounts']})
    }catch(error){
      trackingFeedback.value=axios.isAxiosError(error)?String(error.response?.data?.message??'同步未完成，请核对。'):'同步结果未确认，请核对。'
      publishGlobalFeedback({state:'ERROR',title:'官网同步未完成',message:trackingFeedback.value})
    }finally{trackingBusy.value=false}
    return
  }
  router.post('/logistics/tracking-outbound/selected',{order_ids:ids,manual_override:manualOverride},{
    preserveScroll:true,
    onSuccess:(page)=>{
      trackingSelection.value=[]
      const flash = page.props.flash as {warning?:string;error?:string;success?:string}|undefined
      trackingFeedback.value = flash?.warning || flash?.error || flash?.success || '同步请求已处理，请刷新核对官网同步状态'
    },
    onError:(errors)=>{trackingFeedback.value=Object.values(errors).join('；')||'官网同步请求验证未通过'},
    onFinish:()=>{trackingBusy.value=false},
  })
}
const trackingLabel=(status:string|null|undefined)=>status==='completed'?'已同步':status==='failed'?'失败':status==='retry_wait'?'待重试':status==='processing'?'同步中':status==='partial'?'部分同步':status==='conflict'?'冲突待核对':'待同步'
const drafts = reactive<Record<number,{ note:string; carrier:string; service:string; tracking_number:string; outbound_ref:string }>>({})
const trackingFileInput = ref<HTMLInputElement|null>(null)
const trackingPreviewRows = computed(() => props.trackingImportPreview?.rows.slice(0, 20) ?? [])
const canUploadTrackingFile = computed(() => !['us-3sm','us-amz'].includes(props.warehouseKey))
const trackingFileHint = computed(() => props.warehouseKey === 'us-3sm'
  ? '下载订单文件后，由物流人员在 OMS 人工导入；仓库补充真实 USPS 面单后再发货。'
  : '上传当前仓库真实回传 XLSX；兼容旧 CSV。上传只生成预览，确认后才会标记已发货。')
const rowErrors = reactive<Record<number,string>>({})
// MorePlus uses independent Sandbox and Production V1 providers; never the XLWMS route.
type ShipOutProductionStatus = {
  order_id:number; order_no:string; attempt_status:string; provider_order_id?:string|null
  provider_status?:string|number|null; reconciliation:string; provider_failure_code?:string|null; shipped:false
  tracking_apply:false; read_only:true
  oms_persisted_state?:'pending'|'visible'|'confirmed'|'warehouse_awaiting'|'provider_shipped'|'cancelled'|'unverified'
  oms_checked_at?:string
}
type CanadaStockDetail = {sku:string;required:number;available:number|null;code:string}
type ShipOutBatchPreview = {
  count:number; overflow:boolean; fingerprint:string; dry_run:boolean
  scope?:'selected'|'all'; scan_count?:number; stockout_count?:number; excluded_count?:number
  items?:{order_id:number;order_no:string;ready:boolean;blockers:string[];stock_details?:CanadaStockDetail[];will_restore_hold?:boolean}[]
}
type ShipOutBatchItem = { order_id:number; order_no:string; status:string; result_code:string|null; result_message?:string|null; provider_order_id:string|null; stock_details?:CanadaStockDetail[] }
type ShipOutBatchStatus = { batch_id:string; status:string; dry_run:boolean; total:number; processed:number; items:ShipOutBatchItem[]; excluded_items?:NonNullable<ShipOutBatchPreview['items']> }
async function exportOverseasWithStockAdvisory(event:MouseEvent) {
  if(props.warehouseKey==='us-3sm'){
    const rows=props.rows.data.filter(row=>!exportSelection.value.length||exportSelection.value.includes(row.order_id))
    const warnings=rows.flatMap(row=>(row.stock_details??[]).map(d=>(row.erp_order_id??row.order_id)+' '+d.sku+' 需'+d.required+' / 供应商可用'+(d.available??'未核实')))
    if(warnings.length&&!window.confirm('库存仅供参考，不阻断导出。供应商最终决定是否接受。\n'+warnings.slice(0,10).join('\n')+'\n确认继续下载？'))return
  }
  await downloadLogisticsExport(event)
}
const shipoutBatchSelection = ref<number[]>([])
const shipoutBatchPreviewIds = ref<number[]>([])
const isCaBatch = computed(() => props.warehouseKey==='ca' && props.caBatchUi===true)
const isNyBatch = computed(() => props.warehouseKey==='us-ny' && props.nyBatchUi===true)
const isDeTianyunBatch = computed(() => props.warehouseKey==='de-tianyun' && props.deTianyunBatchUi===true)
const deTianyunIsSimulation = computed(() => props.deTianyunBatchSimulation!==false)
const showShipoutSelection = computed(() => (props.view==='pending' || (props.view==='exceptions' && (isDeTianyunBatch.value || isNyBatch.value || (!!props.shipoutProductionBatchUi && props.warehouseKey==='us-moreplus'))))
  && ((!!props.shipoutProductionBatchUi && props.warehouseKey==='us-moreplus') || isDeTianyunBatch.value || isNyBatch.value || isCaBatch.value))
const shipoutBatchApiBase = computed(() => isCaBatch.value ? '/logistics/oversea/ca/wlwy/batch' : isNyBatch.value ? '/logistics/oversea/us-ny/xlwms/batch' : isDeTianyunBatch.value
  ? '/logistics/oversea/de-tianyun/xlwms/batch'
  : '/logistics/oversea/us-moreplus/shipout/batch')
const shipoutPageSelectable = computed(() => visibleRows.value
  .filter(row => row.shipment_status==='pending'
    && ((isDeTianyunBatch.value || isNyBatch.value || isCaBatch.value) ? row.review_status==='approved' : (props.view==='exceptions' ? row.review_status==='approved' : (!row.shipout_production?.attempted || row.retry_released))))
  .map(row=>row.order_id))
const shipoutPageAllSelected = computed(() => shipoutPageSelectable.value.length>0
  && shipoutPageSelectable.value.every(id=>shipoutBatchSelection.value.includes(id)))
function selectShipout(id:number, checked:boolean) {
  shipoutBatchSelection.value = checked
    ? [...new Set([...shipoutBatchSelection.value,id])]
    : shipoutBatchSelection.value.filter(v=>v!==id)
  shipoutBatchPreview.value=null
}
function selectShipoutPage(checked:boolean) {
  const ids=shipoutPageSelectable.value
  shipoutBatchSelection.value = checked
    ? [...new Set([...shipoutBatchSelection.value,...ids])]
    : shipoutBatchSelection.value.filter(id=>!ids.includes(id))
  shipoutBatchPreview.value=null
}
const shipoutBatchPreview = ref<ShipOutBatchPreview|null>(null)
const shipoutBatchStatus = ref<ShipOutBatchStatus|null>(null)
const caBatchExcluded = ref<NonNullable<ShipOutBatchPreview['items']>>([])
const shipoutBatchBusy = ref(false)
const shipoutBatchError = ref('')
let shipoutBatchTimer:ReturnType<typeof setInterval>|null=null
let shipoutBatchPollInFlight=false
class ShipoutBatchHttpError extends Error {
  constructor(message:string, public readonly status:number) {super(message)}
}
function stopShipoutBatchPolling() {
  if(shipoutBatchTimer)clearInterval(shipoutBatchTimer)
  shipoutBatchTimer=null
}
// Polls below are GET-only status checks. Skip them while this Chrome tab is
// hidden; on becoming visible, read the latest status immediately.
const pollShipoutBatchIfVisible=()=>{if(workspaceActivity.active.value&&document.visibilityState!=='hidden')void shipoutBatchPoll()}
const onShipoutBatchVisible=()=>{
  if(!workspaceActivity.active.value||document.visibilityState!=='visible'||!shipoutBatchStatus.value)return
  if(['completed','completed_partial','paused'].includes(shipoutBatchStatus.value.status))return
  void shipoutBatchPoll()
}
onUnmounted(()=>{ stopShipoutBatchPolling();document.removeEventListener('visibilitychange',onShipoutBatchVisible) })
onDeactivated(()=>{stopShipoutBatchPolling();document.removeEventListener('visibilitychange',onShipoutBatchVisible)})
onActivated(()=>{
  document.addEventListener('visibilitychange',onShipoutBatchVisible)
  const last=shipoutBatchStatus.value
  if(last&&!['completed','completed_partial','paused'].includes(last.status)&&!shipoutBatchTimer){
    pollShipoutBatchIfVisible()
    shipoutBatchTimer=setInterval(pollShipoutBatchIfVisible,5000)
  }
})

onMounted(()=>{
  document.addEventListener('visibilitychange',onShipoutBatchVisible)
  const last=isCaBatch.value ? props.caLatestBatch : isNyBatch.value ? props.nyLatestBatch : isDeTianyunBatch.value ? props.deTianyunLatestBatch : props.shipoutProductionLatestBatch
  if(last&&(props.shipoutProductionBatchUi || isDeTianyunBatch.value || isNyBatch.value || isCaBatch.value)) {
    shipoutBatchStatus.value={batch_id:last.id,status:last.status,dry_run:last.dry_run,
      total:last.total,processed:0,items:[]}
    pollShipoutBatchIfVisible()
    if(!['completed','completed_partial','paused'].includes(last.status))
      shipoutBatchTimer=setInterval(pollShipoutBatchIfVisible,5000)
  }
})
async function shipoutBatchApi(url:string, data?:Record<string,string>) {
  const csrf=document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content
  if(data&&!csrf)throw Error('CSRF 校验信息缺失')
  const response=await workspaceActivity.request(url,{method:data?'POST':'GET',credentials:'same-origin',cache:'no-store',
    headers:{Accept:'application/json',...(data?{'Content-Type':'application/json','X-CSRF-TOKEN':csrf||''}:{})},
    ...(data?{body:JSON.stringify(data)}:{})})
  const result=await response.json().catch(()=>({}))
  if(!response.ok)throw new ShipoutBatchHttpError(response.status===429?(url.endsWith('/status')?'查询频繁，稍后自动刷新批次状态':'请求频繁，请稍后重新预览；本次没有提交海外仓'):
    ({SHIPOUT_BATCH_STALE:'订单列表已变化，请重新预览',SHIPOUT_BATCH_ALREADY_RUNNING:'已有批次执行中，请勿重复提交',
      SHIPOUT_BATCH_LOCKED:'正在创建批次，请勿重复点击',SHIPOUT_BATCH_SELECTION_INVALID:'勾选的订单列表无效，请重新选择',
      SHIPOUT_BATCH_QUEUE_UNAVAILABLE:'任务队列不可用，已暂停，不会自动重试',
      SHIPOUT_BATCH_ASYNC_QUEUE_REQUIRED:'生产环境缺少异步队列，批量推送已禁止',
      DE_BATCH_SELECTION_INVALID:'请只选择德国天运仓的订单（最多 200 单）',
      DE_BATCH_STALE:'订单或物流信息已变化，请重新预检',
      DE_BATCH_ALREADY_RUNNING:'德国仓已有批次处理中，请勿重复提交',
      DE_BATCH_LOCKED:'另一位操作员正在建立德国仓批次',
      DE_BATCH_CONFIRMATION_REQUIRED:'请重新确认所选德国仓订单',
      DE_BATCH_QUEUE_UNAVAILABLE:'德国仓模拟任务队列不可用，已安全暂停',
      CA_BATCH_STALE:'加拿大仓预检已过期或确认范围不一致，请重新预检（未提交新订单）',
      CA_BATCH_LOCKED:'另一位操作员正在建立批次，请稍后重新预检'} as Record<string,string>)[result.error_code]
    || result.message || '批量操作未完成：'+(result.error_code||response.status),response.status)
  return result
}
async function shipoutBatchCheck(forcedIds:number[]|null=null) {
  if(shipoutBatchBusy.value)return
  // Single-order and selected-batch buttons share one exact selection path.
  const ids=(props.view==='pending' || (props.view==='exceptions' && (isDeTianyunBatch.value || isNyBatch.value || (!!props.shipoutProductionBatchUi && props.warehouseKey==='us-moreplus'))) ? (forcedIds??[...shipoutBatchSelection.value]) : []).sort((a,b)=>a-b)
  if(props.view==='exceptions' && !ids.length){shipoutBatchError.value='请先勾选需要再次推送的已审核订单';return}
  if(!ids.length
    && !window.confirm(isCaBatch.value?'未勾选订单。是否预检加拿大仓全部待发货订单？':isDeTianyunBatch.value?'未勾选订单。是否预检德国天运仓全部待发货订单？已下发、未审核订单不会重复提交；缺货仅提示。':isNyBatch.value?'未勾选订单。是否预检美东纽约仓全部待发货订单？已有单号、未审核或已推送的订单不会重复提交；缺货仅提示。':'未勾选订单。是否选择美西 MorePlus 仓全部待发货订单（包含缺货订单）进入预检？库存不足仅提示，未审核、已提交及重复风险仍隔离；供应商决定是否接受。'))return
  if(ids.length>200){shipoutBatchError.value='单批最多选择 200 单，请分批处理';return}
  shipoutBatchPreviewIds.value=ids
  shipoutBatchBusy.value=true;shipoutBatchError.value='';shipoutBatchPreview.value=null
  if(isCaBatch.value)caBatchExcluded.value=[]
  try {
    const query=ids.length ? '?scope=selected&order_ids='+ids.join(',') : '?scope=all'
    shipoutBatchPreview.value=await shipoutBatchApi(shipoutBatchApiBase.value+'/preview'+query) as ShipOutBatchPreview
  }catch(e){
    shipoutBatchError.value=e instanceof Error?e.message:'批次预览失败'
    publishGlobalFeedback({state:'BLOCKED',title:'批次预检未完成',message:shipoutBatchError.value})
  }
  finally{shipoutBatchBusy.value=false}
}
async function shipoutBatchPoll() {
  if(!workspaceActivity.active.value||!shipoutBatchStatus.value||shipoutBatchPollInFlight)return
  const id=shipoutBatchStatus.value.batch_id
  const base=shipoutBatchApiBase.value
  shipoutBatchPollInFlight=true
  try {
    const result=await shipoutBatchApi(base+'/'+id+'/status') as ShipOutBatchStatus
    if(base!==shipoutBatchApiBase.value||id!==shipoutBatchStatus.value?.batch_id)return
    shipoutBatchStatus.value=result
    if(isCaBatch.value && result.excluded_items?.length)caBatchExcluded.value=result.excluded_items
    if(['completed','completed_partial','paused'].includes(result.status))stopShipoutBatchPolling()
  }catch(e){
    if(base!==shipoutBatchApiBase.value||id!==shipoutBatchStatus.value?.batch_id)return
    if(e instanceof ShipoutBatchHttpError && [403,404].includes(e.status)){
      stopShipoutBatchPolling()
      shipoutBatchStatus.value=null
      shipoutBatchError.value='历史批次已失效或不可访问，已停止自动查询；请刷新页面核对订单状态。'
      publishGlobalFeedback({state:'BLOCKED',title:'批次状态无法读取',message:shipoutBatchError.value})
      return
    }
    shipoutBatchError.value=e instanceof Error?e.message:'查询批次状态失败'
  }finally{shipoutBatchPollInFlight=false}
}
async function shipoutBatchStart() {
  const preview=shipoutBatchPreview.value
  if((isCaBatch.value?(props.caBatchPaused||!props.canOperate):isNyBatch.value?props.nyBatchPaused:props.shipoutProductionBatchPaused)||!preview||preview.overflow||preview.count<1||shipoutBatchBusy.value)return
  if(isDeTianyunBatch.value && !deTianyunIsSimulation.value && !props.deTianyunBatchLiveEnabled) {
    shipoutBatchError.value='德国天运仅开放生产只读预检，尚未核实渠道和放行真实订单'
    return
  }
  const ids=shipoutBatchPreviewIds.value
  if(preview.scope==='selected' && !ids.length)return
  const advisoryCount=(preview.items??[]).filter(item=>item.ready && item.stock_details?.length).length
  const message=(isCaBatch.value ? (preview.dry_run?'加拿大仓 Dev 模拟（不会向 OMS 发单）':'真实向加拿大仓逐单推送') : isNyBatch.value ? (preview.dry_run?'美东纽约仓 Dev 模拟（不访问真实仓库）':'真实向美东纽约仓逐单推送') : isDeTianyunBatch.value
      ? (deTianyunIsSimulation.value?'德国天运 Dev 模拟（不会向 OMS 发单）':'真实向德国天运 OMS 逐单推送')
    :preview.dry_run?'Dev 模拟批次（不会访问海外仓）':'真实向 MorePlus 仓库逐单推送')
    +'：扫描 '+(preview.scan_count??preview.count)+' 单，进入逐单校验 '+preview.count
    +' 单，排除 '+(preview.excluded_count??0)+' 单。库存不足或未核实 '+advisoryCount+' 单，仅提示；继续后由仓库决定是否接受，不会重复下单。确认继续推送？'
    +(props.view==='exceptions'?' 历史下单前失败可重新核验推送，已有 OMS 订单不会重建。':'')
  if(!window.confirm(message))return
  shipoutBatchBusy.value=true;shipoutBatchError.value=''
  try {
    const reply=await shipoutBatchApi(shipoutBatchApiBase.value+'/start',{
      fingerprint:preview.fingerprint,confirmation:(isCaBatch.value?'CONFIRM_CA_BATCH_':isNyBatch.value?'CONFIRM_US_NY_BATCH_':isDeTianyunBatch.value?'CONFIRM_DE_TIANYUN_BATCH_':'CONFIRM_MOREPLUS_BATCH_')+preview.count,
      scope:preview.scope||'all',order_ids:ids.join(','),
    }) as {batch_id:string;status:string;dry_run:boolean;total:number;excluded_items?:NonNullable<ShipOutBatchPreview['items']>}
    if(isCaBatch.value)caBatchExcluded.value=reply.excluded_items??[]
    shipoutBatchStatus.value={batch_id:reply.batch_id,status:reply.status,dry_run:reply.dry_run,
      total:reply.total,processed:0,items:[]}
    shipoutBatchPreview.value=null
    await shipoutBatchPoll()
    if(!shipoutBatchTimer && shipoutBatchStatus.value && !['completed','completed_partial','paused'].includes(shipoutBatchStatus.value.status))
      shipoutBatchTimer=setInterval(pollShipoutBatchIfVisible,5000)
  }catch(e){
    shipoutBatchError.value=e instanceof Error?e.message:'批次创建失败'
    publishGlobalFeedback({state:'BLOCKED',title:'批次推送未确认',message:shipoutBatchError.value})
  }
  finally{shipoutBatchBusy.value=false}
}
const shipoutBatchLabel=(status:string)=>({
  success:'历史 ACK，仅代表 API 受理，未核实 OMS',
  pending_oms:'API 已受理 · OMS 异步核实中',
  oms_visible_provisional:'OMS 可见 · 正在再次核实',
  oms_visible:'OMS 订单可见 · 待实际出库（非发货成功）',
  provider_cancelled:'OMS 已取消／中止 · 需人工处理后重推',
  needs_review:'OMS 核实未完成 · 人工处理',
  local_stockout:'缺货 · 未下单，需确认到货',
  skipped:'跳过（未下单）',uncertain:'结果不确定 · 禁止重发',
  failed:'提交失败（禁止自动重试）',
  accepted:'API 已受理 · 等待仓库回读',confirmed:'仓库已接单 · 等待物流单号',tracking_staged:'物流单号已回填',exception:'异常 · 禁止重复提交',blocked:'预检阻断',in_flight:'正在推送',
  simulated:'Dev 模拟通过',processing:'处理中',queued:'待处理',
} as Record<string,string>)[status]||status
const shipoutBatchReason=(code:string|null)=>({
  CA_EXISTING_NO_CREATE:'发现已有仓库单，已阻止重复创建',CA_CREATE_UNCERTAIN:'创建结果不确定，禁止重发',CA_PRECHECK_FAILED:'订单状态、库存、审核或授权发生变化',CA_TRACKING_STAGED:'单号已回填 ERP',CA_ACK_PENDING_READBACK:'等待正式 OMS 签名回读',
  PROVIDER_DUPLICATE_ORDER:'仓库异步判定重复订单，请与 MorePlus 核对原有记录',
  PROVIDER_EZEESHIP_SHIPPING_ERROR:'EzeeShip 运输服务异常，请仓库核对账户和渠道',
  PROVIDER_ACCOUNT_BALANCE_INSUFFICIENT:'MorePlus 账户余额或信用额度不足，请财务充值或恢复额度',
  PROVIDER_ADDRESS_INVALID:'仓库判定收货地址无效，请核对地址',
  PROVIDER_STOCK_INSUFFICIENT:'仓库反馈库存不足，请核对实际可用库存',
  PROVIDER_SHIPPING_ERROR:'仓库运输服务异常，请核对渠道及面单',
  SHIPOUT_R10_US_ADDRESS_INVALID:'美国收货地址州代码无效，州须为两位代码（如 CO），请核对州、城市及邮编是否填反',
  PROVIDER_CANCELLED_OTHER:'仓库取消但未返回可识别原因，请查看 OMS 详细原因',
  OMS_VISIBLE_PENDING_REAL_FULFILLMENT:'OMS 有单，但不代表已经出库',
  OMS_VISIBLE_PROVISIONAL_RECHECK:'订单可见，等待二次 OMS 复核',
  SHIPOUT_R10_PHYSICAL_SKU_NOT_AVAILABLE:'仓库实际 SKU 无可用库存，请查看缺货明细',
  SHIPOUT_R10_INSUFFICIENT_AVAILABLE_STOCK:'仓库可用库存不足，请查看缺货明细',
  OMS_READBACK_UNAVAILABLE_MANUAL_CHECK:'仓库查询暂时不可用，继续只读核实，禁止重发',
  ASYNC_ACCEPTED_QUERY_REQUIRED:'接口 ACK 已受理，并非最终业务成功',
} as Record<string,string>)[code||'']|| (code?.startsWith('CA_')?warehousePreflightMessage(code):(code?'需核对：'+code:''))
const shipoutBatchState=(status:string)=>({
  queued:'等待队列执行',running:'正在逐单提交',
  awaiting_oms:'等待正式 OMS 异步回读',
  completed:'本批次核实完成',completed_partial:'本批次结束 · 异常单已隔离',
  paused:'已暂停 · 人工核实',
} as Record<string,string>)[status]||status

const shipoutProdPreview = reactive<Record<number,ShipOutPreflight>>({})
const shipoutProdStatus = reactive<Record<number,ShipOutProductionStatus>>({})
const shipoutProdBusy = reactive<Record<number,boolean>>({})
const shipoutProdSentOnce = reactive<Record<number,boolean>>({})
const shipoutProdErrors = reactive<Record<number,string>>({})
const shipoutProdCanSend = (row:Row) => !!props.shipoutProductionOperatorAllowed
  && !!props.shipoutProductionDispatchEnabled
  && (props.shipoutProductionMinOrderId??0)>0
  && row.order_id>=(props.shipoutProductionMinOrderId??0)
  && row.review_status==='approved' && row.shipment_status==='pending'
  && !row.shipout_production?.attempted
  && !!shipoutProdPreview[row.order_id]?.ready
  && !!shipoutProdPreview[row.order_id]?.payload_hash
  && shipoutProdPreview[row.order_id]?.shipping_mode === '9'
  && !shipoutProdBusy[row.order_id] && !shipoutProdSentOnce[row.order_id]
async function shipoutProdRequest(row:Row, action:'preflight'|'send'|'status'|'retry-prepare'|'retry-preview'|'retry-send', payload:Record<string,string>={}) {
  const isGet=action==='preflight'
  const csrf=document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content
  if(!isGet && !csrf) throw Error('CSRF 校验信息缺失')
  const url='/logistics/oversea/us-moreplus/orders/'+row.order_id+'/shipout/production/'+action
  const response=await workspaceActivity.request(url,{
    method:isGet?'GET':'POST',credentials:'same-origin',cache:'no-store',redirect:'error',
    headers:{Accept:'application/json',...(isGet?{}:{'Content-Type':'application/json','X-CSRF-TOKEN':csrf||''})},
    ...(isGet?{}:{body:JSON.stringify(payload)}),
  })
  if(!response.ok) {
    const result=await response.json().catch(()=>null)
    const errors:Record<string,string>={
      SHIPOUT_V1_READ_DISABLED:'正式 API 查询尚未授权启用',
      SHIPOUT_V1_DISPATCH_DISABLED:'正式 API 下发尚未授权启用',
      SHIPOUT_V1_SUBMISSION_RATE_LIMITED:'仓库 API 提交限流，请稍后重新预检；当前没有提交该单',
      SHIPOUT_R10_NO_VERIFIED_ATTEMPT:'ERP 暂无本订单的 API 提交记录',
      SHIPOUT_R10_PRIOR_ATTEMPT_BLOCKED:'已有提交记录，禁止再次发送，请核对正式 OMS',
      SHIPOUT_R10_PREFLIGHT_STALE:'订单数据变化，请重新预检',
      SHIPOUT_R10_PHYSICAL_SKU_NOT_AVAILABLE:'仓库缺少精确匹配 SKU 的可用库存',
      SHIPOUT_R10_PROVIDER_ORDER_EXISTS:'ShipOut 正式 OMS 已有本单，禁止重复发送',
      SHIPOUT_R9_14D_CONTENT_DUPLICATE_RISK:'近14天同SKU/数量与收件信息疑似重复，已隔离交 Dede 人工核对',
      SHIPOUT_R9_HISTORY_UNAVAILABLE:'无法可靠读取海外仓14天历史记录；自动提交已禁止',
      SHIPOUT_R9_HISTORY_INCOMPLETE:'海外仓历史数据不完整；自动提交已禁止',
      SHIPOUT_R9_HISTORY_OVERFLOW:'海外仓历史数据超过可核验范围；交 Dede 人工处理',
      SHIPOUT_R9_HISTORY_DATE_UNVERIFIED:'海外仓历史订单日期不可靠；禁止自动提交',
      SHIPOUT_R9_HISTORY_CONTENT_UNVERIFIED:'海外仓历史订单缺少 SKU 或收件信息；禁止自动提交',
    }
    throw Error((errors[result?.error_code] || result?.message ||
      (response.status===429?'请求过于频繁（HTTP 429），当前未下单，请稍后重试':response.status===403?'当前账号没有仓库操作权限':'正式 API 当前不可执行，请联系物流主管')) + (result?.error_code ? '（'+result.error_code+'）' : '（HTTP '+response.status+'）'))
  }
  return response.json()
}
async function shipoutProdPreflight(row:Row) {
  if(shipoutProdBusy[row.order_id] || !props.shipoutProductionReadEnabled
    || row.shipout_production?.attempted) return
  shipoutProdBusy[row.order_id]=true;shipoutProdErrors[row.order_id]=''
  delete shipoutProdPreview[row.order_id]
  try {
    const result=await shipoutProdRequest(row,'preflight') as ShipOutPreflight
    if(result.order_id!==row.order_id||!result.ready||result.shipping_mode!=='9') {
      const code=result.blockers?.[0] || 'SHIPOUT_R9_HISTORY_UNVERIFIED'
      const labels:Record<string,string>={
        SHIPOUT_R9_14D_CONTENT_DUPLICATE_RISK:'近14天相同商品与收件信息存在重复风险，已阻止自动提交，交 Dede 核对',
        SHIPOUT_R9_HISTORY_UNAVAILABLE:'仓库历史 API 不可用，14天重复风险未核实，禁止自动提交',
        SHIPOUT_R9_HISTORY_INCOMPLETE:'仓库历史分页不完整，禁止自动提交',
        SHIPOUT_R9_HISTORY_CONTENT_UNVERIFIED:'仓库历史内容不完整，禁止自动提交',
      }
      throw Error(labels[code] || '14天历史风险未通过：'+code+'；交 Dede 人工核对')
    }
    shipoutProdPreview[row.order_id]=result
  } catch(e) {shipoutProdErrors[row.order_id]=e instanceof Error?e.message:'正式 API 预检失败'}
  finally {shipoutProdBusy[row.order_id]=false}
}
async function shipoutProdSend(row:Row) {
  const preview=shipoutProdPreview[row.order_id]
  if(!preview?.payload_hash || !shipoutProdCanSend(row)) return
  // Never auto retry, including when provider timed out but accepted.
  shipoutProdSentOnce[row.order_id]=true;shipoutProdBusy[row.order_id]=true
  shipoutProdErrors[row.order_id]=''
  delete shipoutProdPreview[row.order_id]
  try {
    const result=await shipoutProdRequest(row,'send',{
      ship_date:preview.ship_date,shipping_mode:'9',payload_hash:preview.payload_hash,
      confirmation:'SUBMIT_SHIPOUT_ORDER_'+row.order_id,
    })
    shipoutProdErrors[row.order_id]=result.status==='acknowledged'
      ? 'API ACK 已受理 · 等待正式 OMS 异步复核。不是下单最终成功，禁止再次推送。'
      : '供应商未接单：'+shipoutBatchReason(result.result_code||null)+(result.result_code?'（'+result.result_code+'）':'')
    if(result.status==='acknowledged' && result.provider_order_id) {
      // ACK is only a durable request receipt. Stay on the current view and
      // reload local audit state without claiming a warehouse-created order.
      router.reload({only:['rows','viewCounts']})
    }
  } catch(e) {
    const message=e instanceof Error?e.message:'结果未知'
    shipoutProdErrors[row.order_id]=message
      +(message.includes('结果未知')||message.includes('提交结果不确定')
        ? '。禁止重新发送，请人工核对正式 OMS。' : '')
  } finally {shipoutProdBusy[row.order_id]=false}
}

const canRetryShipOut=(row:Row)=>!!props.shipoutProductionOperatorAllowed && !!row.shipout_retry_enabled
  && row.manual_takeover && row.shipment_status==='pending' && !row.tracking_number
  && !!row.warehouse_dispatch?.oms_order_no && !shipoutProdBusy[row.order_id]
async function retryShipOut(row:Row) {
  if(!canRetryShipOut(row)||exceptionBusy.value!==null)return
  exceptionBusy.value=row.order_id;shipoutProdBusy[row.order_id]=true
  try {
    const base={provider_order_id:row.warehouse_dispatch?.oms_order_no||'',expected_workflow_revision:String(row.workflow_revision??0)}
    const pre=await shipoutProdRequest(row,'retry-preview',base)
    if(!pre.ready||pre.order_id!==row.order_id||!pre.prior_attempt_id||!pre.payload_hash||!pre.confirmation)
      throw Error('重推预检未通过，请刷新核对。')
    if(!window.confirm('原业务订单 '+row.erp_order_id+' 保留不变。历史 OMS 已核实取消且未出库。\n新仓库引用：'+pre.order_no+'\n确认仅提交一次新的仓库请求？'))return
    const result=await shipoutProdRequest(row,'retry-send',{...base,ship_date:pre.ship_date,
      prior_attempt_id:String(pre.prior_attempt_id),payload_hash:pre.payload_hash,confirmation:pre.confirmation})
    publishGlobalFeedback({state:result.status==='acknowledged'?'SUCCESS':'BLOCKED',title:result.status==='acknowledged'?'API 已受理':'仓库拒绝重推',
      message:'业务订单及历史推送记录保留；等待正式 OMS 回读，不代表实际发货。'+(result.result_code?' '+shipoutBatchReason(result.result_code):'')})
  }catch(e){
    publishGlobalFeedback({state:'BLOCKED',title:'API 重推未确认',message:(e instanceof Error?e.message:'结果待核实')+'；请刷新并核对 OMS，不要直接重复提交。'})
  }finally{
    shipoutProdBusy[row.order_id]=false;exceptionBusy.value=null
    router.reload({only:['rows','viewCounts']})
  }
}
async function shipoutProdRefresh(row:Row) {
  if(!props.shipoutProductionReadEnabled || shipoutProdBusy[row.order_id]) return
  shipoutProdBusy[row.order_id]=true;shipoutProdErrors[row.order_id]=''
  try {
    const result=await shipoutProdRequest(row,'status') as ShipOutProductionStatus
    if(result.order_id!==row.order_id || result.shipped!==false || result.tracking_apply!==false)
      throw Error('OMS 回读结果不可信')
    shipoutProdStatus[row.order_id]=result
    // Reload persisted OMS classification/counters; no navigation based on
    // first ACK or single OMS visibility. Actual issued state requires two
    // independent signed GET observations.
    router.reload({ only:['rows','viewCounts'] })
  } catch(e){shipoutProdErrors[row.order_id]=e instanceof Error?e.message:'正式 OMS 查询失败'}
  finally {shipoutProdBusy[row.order_id]=false}
}

const shipoutModes = reactive<Record<number,'6'|'9'|'10'>>({})
const shipoutLabelFiles = reactive<Record<number,File|undefined>>({})
const shipoutLabelTracking = reactive<Record<number,string>>({})
const shipoutLabelCarriers = reactive<Record<number,string>>({})
const shipoutLabelTokens = reactive<Record<number,string>>({})
const shipoutModeFor = (row:Row):'6'|'9'|'10' => shipoutModes[row.order_id] === '10' ? '10' : (shipoutModes[row.order_id]==='6' ? '6' : '9')
const shipoutChangeMode = (row:Row,event:Event) => {
  const value=(event.target as HTMLSelectElement).value
  shipoutModes[row.order_id] = value==='10' ? '10' : value==='6' ? '6' : '9'
  // Label and preflight fingerprints never survive mode changes.
  delete shipoutLabelTokens[row.order_id]
  delete shipoutPreview[row.order_id]
}
const shipoutPreview = reactive<Record<number,ShipOutPreflight>>({})
const shipoutStatus = reactive<Record<number,ShipOutStatus>>({})
const shipoutErrors = reactive<Record<number,string>>({})
const shipoutBusy = reactive<Record<number,boolean>>({})
const shipoutSentOnce = reactive<Record<number,boolean>>({})
const shipoutLabel:Record<string,string> = {
  SANDBOX_API_READ_DISABLED:'沙盒查询未启用',
  SANDBOX_DISPATCH_DISABLED:'沙盒推送未启用',
  SANDBOX_WAREHOUSE_NOT_BOUND:'测试仓库尚未绑定',
  ALREADY_ATTEMPTED_QUERY_FIRST:'已有提交尝试，禁止重复推送',
  ORDER_NOT_IN_SANDBOX_ALLOWLIST:'此订单未获单笔沙盒下发授权',
  SHIPOUT_ERP_APPROVAL_OR_WAREHOUSE_BLOCKED:'需先完成 Dede 审核，且仓库必须为 MorePlus',
  SHIPOUT_SKU_NOT_VERIFIED:'SKU 尚未完成可信别名映射',
  SHIPOUT_US_ONLY_FIRST_RELEASE:'第一阶段只支持美国境内订单',
  PROVIDER_ORDER_NOT_FOUND:'ShipOut 暂未找到订单',
  PROVIDER_NO_SHIPMENT:'仓库未生成出库单',
  PROVIDER_NOT_SHIPPED_YET:'仓库尚未完成实际出库',
  PROVIDER_SHIPMENT_EVIDENCE_INCOMPLETE:'物流单号或出库时间不完整',
  PROVIDER_MULTISHIPMENT_MANUAL_REVIEW:'多包裹须人工核对',
  PROVIDER_CANCELLED_OR_ABORTED:'仓库订单已取消或中止',
  PROVIDER_ACCOUNT_BALANCE_INSUFFICIENT:'测试账号余额或信用额度不足，ShipOut 已取消此单；请联系测试仓库配置沙盒额度，不要重发相同单号',
  PROVIDER_LABEL_EXCEPTION:'面单异常',
  WAREHOUSE_SHIPPED_WITH_TRACKING:'仓库已发货，有物流单号（尚未回写 ERP）',
  ERP_TRACKING_UPDATED_WOO_PENDING:'已写入 ERP，等待 Vita 同步 WooCommerce',
  SHIPOUT_TRACKING_APPLY_DISABLED:'ERP 物流回写尚未获准启用',
  SHIPOUT_TRACKING_CONFIRMATION_MISMATCH:'Tracking 与仓库最新记录不一致',
  SHIPOUT_NOT_CONFIRMED_SHIPPED:'仓库尚未完成实际出库',
  SHIPOUT_SYNTHETIC_TRACKING_NOT_PUBLISHABLE:'这是沙盒 mock / VOID Tracking，不能同步到真实 ERP 或 WooCommerce',
  SHIPOUT_R10_PHYSICAL_SKU_NOT_AVAILABLE:'仓库实际 SKU 无可用库存，请查看缺货明细',
  SHIPOUT_R10_INSUFFICIENT_AVAILABLE_STOCK:'仓库可用库存不足，请查看缺货明细',
  OMS_READBACK_UNAVAILABLE_MANUAL_CHECK:'仓库查询暂时不可用，继续只读核实，禁止重发',
  ASYNC_ACCEPTED_QUERY_REQUIRED:'提交已受理，仍需查询仓库状态',
  SHIPOUT_DUPLICATE_ATTEMPT_BLOCKED:'已有 API 发货记录，禁止重复提交，请查询仓库状态',
  SHIPOUT_PROVIDER_ORDER_ALREADY_EXISTS:'仓库已存在订单，禁止重复提交',
  SHIPOUT_PREFLIGHT_STALE:'预检数据变化，请重新预检',
  SHIPOUT_SUBMISSION_OUTCOME_UNKNOWN:'供应商响应未知，禁止重发，请核查 OMS',
  SHIPOUT_ORDER_NOT_APPROVED_IN_SANDBOX_ALLOWLIST:'此订单未获得沙盒单笔发货授权',
  SHIPOUT_HTTP_REJECTED:'API 凭证或接口权限被拒绝',
  SHIPOUT_BUSINESS_REJECTED:'仓库业务校验未通过',
  SHIPOUT_SHIPPING_MODE_NOT_ENABLED:'此运输方式没有获得沙盒授权',
  SHIPOUT_SERVICE_GROUP_NOT_VERIFIED:'指定渠道 ID 尚未与仓库绑定',
  SHIPOUT_LABEL_TOKEN_INVALID:'上传面单已经过期或无效，请重新上传',
  SHIPOUT_LABEL_PDF_INVALID:'仅支持 512KB 内完整 PDF 面单',
  SHIPOUT_LABEL_TRACKING_INVALID:'请提供有效且非模拟的 Tracking',
  SHIPOUT_STOCK_IDENTITY_UNAVAILABLE:'测试仓库缺少可信库存配置，禁止 API 发货；请先核对测试组织 ID',
  SHIPOUT_PROVIDER_SKU_NOT_FOUND:'当前 ERP SKU 未找到已验证的 ShipOut 实际 SKU',
  SHIPOUT_PROVIDER_SKU_AMBIGUOUS:'同一产品对应多个 ShipOut SKU，须先人工确认',
  SHIPOUT_PROVIDER_SKU_OUT_OF_STOCK:'ShipOut 测试仓库可用库存不足，不能直接 API 发货',
  SHIPOUT_PRODUCT_CATALOG_INCOMPLETE:'ShipOut SKU 列表未能完整读取，禁止发货',
  SHIPOUT_STOCK_CATALOG_INCOMPLETE:'ShipOut 库存列表不完整，禁止发货',
}
const shipoutMessage = (code:string) => shipoutLabel[code] || code
const shipoutIsSyntheticTracking = (tracking?:string|null) => /^(mock_|UATSHIPOUTVOID)/i.test(tracking||'')
const shipoutCarrierName = (carrier?:number|null) => ({
  1:'USPS',2:'UPS',3:'FedEx',4:'DHL',9:'Other',
} as Record<number,string>)[Number(carrier)] || '待核对'

const shipoutSetLabelFile=(row:Row,event:Event) => {
  shipoutLabelFiles[row.order_id]=(event.target as HTMLInputElement).files?.[0]
  delete shipoutLabelTokens[row.order_id]
  delete shipoutPreview[row.order_id]
}
const shipoutSetLabelTracking=(row:Row,event:Event) => {
  shipoutLabelTracking[row.order_id]=(event.target as HTMLInputElement).value
  delete shipoutLabelTokens[row.order_id]
  delete shipoutPreview[row.order_id]
}
const shipoutSetLabelCarrier=(row:Row,event:Event) => {
  shipoutLabelCarriers[row.order_id]=(event.target as HTMLSelectElement).value
  delete shipoutLabelTokens[row.order_id]
  delete shipoutPreview[row.order_id]
}
async function shipoutStageLabel(row:Row) {
  const file=shipoutLabelFiles[row.order_id]
  if (shipoutBusy[row.order_id] || !file || !props.shipoutSandboxDispatchEnabled
      || !props.shipoutSandboxOwnLabelEnabled) return
  shipoutBusy[row.order_id]=true;shipoutErrors[row.order_id]=''
  delete shipoutLabelTokens[row.order_id];delete shipoutPreview[row.order_id]
  try {
    const csrf=document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content
    if(!csrf) throw Error('CSRF 校验信息缺失')
    const data=new FormData()
    data.append('label',file)
    data.append('carrier_id',shipoutLabelCarriers[row.order_id]||'1')
    data.append('tracking_number',shipoutLabelTracking[row.order_id]||'')
    const r=await workspaceActivity.request('/logistics/oversea/us-moreplus/orders/'+row.order_id+'/shipout/label-stage',{
      method:'POST',credentials:'same-origin',cache:'no-store',redirect:'error',
      headers:{Accept:'application/json','X-CSRF-TOKEN':csrf},body:data,
    })
    const j=await r.json().catch(()=>null)
    if (!r.ok || !j?.label_token) throw Error(j?.message||'面单校验失败')
    shipoutLabelTokens[row.order_id]=j.label_token
    shipoutErrors[row.order_id]='PDF 已安全暂存（15 分钟有效），请点击「API 发货」预检'
  } catch(e) {
    shipoutErrors[row.order_id]=e instanceof Error?e.message:'上传失败'
  } finally {shipoutBusy[row.order_id]=false}
}
const shipoutCanSend = (row:Row) => !!props.canOperate && !!props.shipoutSandboxDispatchEnabled
  && row.review_status === 'approved' && row.shipment_status === 'pending'
  && !!shipoutPreview[row.order_id]?.ready
  && shipoutPreview[row.order_id]?.order_no === props.shipoutSandboxAuthorizedOrderNo
  && (shipoutPreview[row.order_id]?.shipping_mode ?? '9') === shipoutModeFor(row)
  && (shipoutModeFor(row)!=='6' || !!shipoutLabelTokens[row.order_id])
  && !shipoutBusy[row.order_id] && !shipoutSentOnce[row.order_id]
async function shipoutRequest(row:Row,action:'preflight'|'send'|'status'|'apply',payload:Record<string,string>={}) {
  const csrf=document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content
  if ((action!=='preflight' || payload.mode==='6') && !csrf) throw Error('CSRF 校验信息缺失')
  const base='/logistics/oversea/us-moreplus/orders/'+row.order_id+'/shipout/'+action
  const privatePreflight=action==='preflight' && payload.mode==='6'
  const isGet=action==='preflight' && !privatePreflight
  const endpoint=isGet?base+'?mode='+encodeURIComponent(payload.mode||'9'):base
  const response=await workspaceActivity.request(endpoint,{
    method:isGet?'GET':'POST',credentials:'same-origin',cache:'no-store',redirect:'error',
    headers:{Accept:'application/json',...(isGet?{}:{'Content-Type':'application/json','X-CSRF-TOKEN':csrf||''})},
    ...(isGet?{}:{body:JSON.stringify(payload)}),
  })
  if (!response.ok) {
    const failure=await response.json().catch(()=>null)
    const code=typeof failure?.error_code==='string'?failure.error_code:''
    throw Error(response.status===403?'当前账号没有仓库 API 操作权限'
      :response.status===429?'操作频繁，请稍后再试'
      :code?shipoutMessage(code):(typeof failure?.message==='string'?failure.message:'ShipOut '+action+' 失败（HTTP '+response.status+'）'))
  }
  return response.json()
}
async function shipoutPreflight(row:Row) {
  if (shipoutBusy[row.order_id]) return
  shipoutBusy[row.order_id]=true;shipoutErrors[row.order_id]=''
  try {
    const result=await shipoutRequest(row,'preflight',{
      mode:shipoutModeFor(row),...(shipoutModeFor(row)==='6'
        ? {label_token:shipoutLabelTokens[row.order_id]||''}:{})
    }) as ShipOutPreflight
    if (result.order_id!==row.order_id) throw Error('订单 ID 校验失败')
    shipoutPreview[row.order_id]=result
    // Preflight blockers are rendered once inside the preview; avoid a second red error line.
  } catch(e) {
    shipoutErrors[row.order_id]=e instanceof Error?e.message:'API 预检失败'
  } finally {shipoutBusy[row.order_id]=false}
}
async function shipoutSend(row:Row) {
  const pre=shipoutPreview[row.order_id]
  if (!pre?.payload_hash||!shipoutCanSend(row)) return
  shipoutBusy[row.order_id]=true;shipoutSentOnce[row.order_id]=true;shipoutErrors[row.order_id]=''
  delete shipoutPreview[row.order_id]
  try {
    const result=await shipoutRequest(row,'send',{
      ship_date:pre.ship_date,shipping_mode:shipoutModeFor(row),payload_hash:pre.payload_hash,
      ...(shipoutModeFor(row)==='6'?{label_token:shipoutLabelTokens[row.order_id]||''}:{}),
      confirmation:'SUBMIT_US_LA_ORDER_'+row.order_id,
    })
    shipoutErrors[row.order_id]=result.status==='acknowledged'
      ? 'ShipOut 已接收请求；请查询状态，尚不能标记已发货'
      : '供应商拒绝：'+shipoutMessage(result.result_code||'UNKNOWN')
  } catch(e) {
    shipoutErrors[row.order_id]=(e instanceof Error?e.message:'状态未知')
      +'。严禁重新推送，请查询仓库状态。'
  } finally {shipoutBusy[row.order_id]=false}
}
async function shipoutApply(row:Row) {
  const snapshot=shipoutStatus[row.order_id]
  if (!props.canOperate || !props.shipoutSandboxTrackingApplyEnabled
      || snapshot?.state!=='ready_for_erp_review'
      || !snapshot.tracking_number || shipoutBusy[row.order_id]) return
  shipoutBusy[row.order_id]=true;shipoutErrors[row.order_id]=''
  try {
    const response=await shipoutRequest(row,'apply',{
      tracking_number:snapshot.tracking_number,
      confirmation:'APPLY_US_LA_TRACKING_'+row.order_id,
    })
    if (response.status!=='erp_shipment_updated') throw Error('ERP 回写结果不明确')
    shipoutStatus[row.order_id]={...snapshot,state:'erp_shipment_updated',
      reason:'ERP_TRACKING_UPDATED_WOO_PENDING'}
    shipoutErrors[row.order_id]='ERP 发货记录已更新；Vita 仍需同步 WooCommerce'
  } catch(e) {
    shipoutErrors[row.order_id]=e instanceof Error?e.message:'ERP 回写未确认'
  } finally {shipoutBusy[row.order_id]=false}
}
async function shipoutRefresh(row:Row) {
  if (shipoutBusy[row.order_id]||!props.shipoutSandboxReadEnabled) return
  shipoutBusy[row.order_id]=true;shipoutErrors[row.order_id]=''
  try {
    const result=await shipoutRequest(row,'status') as ShipOutStatus
    if (result.order_no && !result.order_no.startsWith('C') && !result.order_no.startsWith('KOL'))
      throw Error('仓库订单号校验失败')
    shipoutStatus[row.order_id]=result
    // Provider state is already rendered once in the result row. Avoid
    // duplicate red alerts for the same cancellation / not-found reason.
  } catch(e) {
    shipoutErrors[row.order_id]=e instanceof Error?e.message:'状态查询失败'
  } finally {shipoutBusy[row.order_id]=false}
}

const omsBlockerLabels:Record<string,string> = {
  wrong_warehouse:'发货仓库不是世迈 US-SM',
  order_not_pending_shipment:'ERP 订单并非待发货',
  shipment_not_pending:'发货记录不是待发货',
  warehouse_review_not_approved:'Dede 尚未通过当前仓库审核',
  tracking_already_assigned:'已有 Tracking，禁止重复出库',
  api_credentials_missing:'世迈 API 凭据未配置',
  oms_warehouse_not_bound:'世迈 OMS 仓库未绑定',
  recipient_missing:'缺收件人',address_missing:'缺收货地址',
  city_missing:'缺城市',postal_code_missing:'缺邮编',
  country_iso2_missing:'国家代码不正确',
  province_missing:'缺州/省',province_code_not_confirmed:'州/省代码未核实',
  native_logistics_channel_missing:'未配置可用的 OMS 物流渠道',
  US_SM_NO_SHIPPING_CHANNEL_REQUIRED:'世迈仓仅允许无需物流服务渠道（No_Shipping_Service）',
  US_SM_NO_SHIPPING_CHANNEL_UNAVAILABLE:'OMS 未开放无需物流服务渠道，请联系仓库核实',

  logistics_channel_inactive:'物流渠道已停用',
  no_valid_order_items:'没有有效订单商品',
  invalid_item:'SKU 或商品数量不正确',
  inventory_unverified:'库存未核实',
  insufficient_warehouse_stock:'世迈仓库存不足',
  existing_dispatch_attempt:'已存在 API 发货尝试，禁止重复',
}
const omsBlockerText=(v:string)=> {
  const [key,detail]=v.split(':')
  return (omsBlockerLabels[key]||key)+(detail?' · '+detail:'')
}
const omsErrors = reactive<Record<number,string>>({})
const omsBusy = reactive<Record<number,boolean>>({})
const omsSnapshots = reactive<Record<number,OmsSnapshot>>({})
const omsPreflight = reactive<Record<number,OmsPreflight>>({})
const omsFinishedThisPage = reactive<Record<number,boolean>>({})
const batchBusy = ref(false)
const batchResult = ref<{count:number; results:{order_id:number; code:string; reason?:string}[];summary?:{created:number;existing:number;blocked:number;uncertain:number;other:number};blocked_reason?:string}|null>(null)
const refreshResult = ref<{count:number;refreshed:number;failed:number}|null>(null)
const refreshBusy = ref(false)
const batchError = ref('')
const batchCodeText:Record<string,string> = {
  created:'已创建', existing:'已存在', status_updated:'已更新发货状态', canceled:'OMS 已取消', unknown_status:'状态待核实',
  in_progress:'已有同步处理中', create_disabled:'未创建（开关关闭）', not_found:'OMS 暂未找到',
  identity_mismatch:'身份不匹配', preflight_blocked:'创建前检查阻断', blocked:'已阻断', uncertain:'结果待核实', error:'失败',
  carrier_verification_required:'需核对实际物流商', canary_order_not_authorized:'未获单笔下发授权',
}
const syncWarehouse = async () => {
  if (batchBusy.value || props.warehouseKey !== 'us-3sm' || !props.canOperate) return
  const token=document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content
  batchBusy.value=true; batchError.value=''; batchResult.value=null
  try {
    const response=await workspaceActivity.request('/logistics/oversea/us-3sm/xlwms/sync',{method:'POST',credentials:'same-origin',cache:'no-store',redirect:'error',headers:{Accept:'application/json','Content-Type':'application/json',...(token?{'X-CSRF-TOKEN':token}:{})},body:'{}'})
    if (!response.ok) throw Error(response.status===403?'当前账号没有此操作权限':response.status===429?'操作过于频繁，请稍后再试':'同步失败（HTTP '+response.status+'）')
    batchResult.value=await response.json()
    const created=batchResult.value?.summary?.created ?? 0
    const blocked=batchResult.value?.summary?.blocked ?? 0
    notifyOms(batchResult.value?.blocked_reason?'ERROR':'INFO','同步仓库结果',batchResult.value?.blocked_reason?'未下发：正式建单权限关闭':`成功新建 ${created} 单 · 阻断 ${blocked} 单`)
    router.reload({only:['rows','viewCounts']})
  } catch (e) { batchError.value=e instanceof Error?e.message:'同步失败，请稍后重试'; notifyOms('ERROR','同步仓库失败',batchError.value) }
  finally { batchBusy.value=false }
}
const refreshOmsStatuses = async () => {
  if(refreshBusy.value||props.warehouseKey!=='us-3sm'||!props.canOperate)return
  const token=document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content
  refreshBusy.value=true;refreshResult.value=null
  try{
    const res=await workspaceActivity.request('/logistics/oversea/us-3sm/xlwms/refresh-statuses',{
      method:'POST',credentials:'same-origin',cache:'no-store',redirect:'error',
      headers:{Accept:'application/json',...(token?{'X-CSRF-TOKEN':token}:{})},
    })
    if(!res.ok)throw Error('更新状态失败（HTTP '+res.status+'）')
    refreshResult.value=await res.json()
    notifyOms('INFO','OMS 状态更新',`成功 ${refreshResult.value?.refreshed??0} · 失败 ${refreshResult.value?.failed??0}（单次最多 10 条）`)
    router.reload({only:['rows','viewCounts']})
  }catch(e){notifyOms('ERROR','OMS 状态更新失败',e instanceof Error?e.message:'查询失败')}
  finally{refreshBusy.value=false}
}
const omsRow = (row:Row): OmsSnapshot|null => omsSnapshots[row.order_id] ?? row.xlwms ?? null
const omsLabel = (row:Row) => {
  const record=omsRow(row)
  if(row.shipment_status==='shipped')return '已发货'
  if(!record?.oms_order_no)return row.warehouse_dispatch?.label ?? '待下发'
  if(record.oms_status_code==='0')return row.warehouse_code==='US-NY'?(row.warehouse_dispatch?.label??'OMS 已建单 · 待自动获取面单及提交'):'OMS 草稿 · 未提交仓库'
  if(record.oms_status_code==='2')return '已下发 · 仓库处理中'
  if(record.oms_status_code==='7')return 'OMS 获取面单异常'
  if(record.oms_status_code==='5')return 'OMS 异常 · 待处理'
  if(record.oms_status_code==='3')return '已出库 · 待回写'
  if(record.oms_status_code==='4')return '上次仓库单已取消'
  if(record.state==='blocked_existing_oms_order'||record.state==='batch_identity_blocked')return 'OMS 身份冲突 · 待核实'
  return 'OMS 已建单 · 接单待核实'
}
const omsDetail=(row:Row)=> {
  const record=omsRow(row)
  if(record?.oms_order_no && record.oms_status_code==='0')return row.warehouse_code==='US-NY'?(row.warehouse_dispatch?.detail??'已请求自动获取面单并提交；禁止重复创建'):'无需面单；仓库接单状态仍需核对'
  if(record?.oms_order_no && record.oms_status_code==='5')return 'OMS 异常 · 需处理后重新提交'
  if(record?.oms_order_no && record.oms_status_code && !['3','4'].includes(record.oms_status_code))return `OMS 状态 ${record.oms_status_code} · 待核实`
  return row.warehouse_dispatch?.detail ?? ''
}

const omsFailureText = (code:string|null|undefined) => ({
  OMS_STATUS_IDENTITY_MISMATCH:'OMS 返回的订单或仓库不匹配，已保留原状态',
  OMS_STATUS_RESPONSE_INVALID:'OMS 查询结果不完整，已保留原状态',
  OMS_STATUS_NOT_FOUND:'OMS 尚未找到该出库单',
  OMS_BUSINESS_REJECTED:'OMS 拒绝操作，请核查仓库渠道或库存',
  OMS_TRANSPORT_UNCERTAIN:'OMS 网络结果不明，请只读核对，不要重发',
  OMS_STATUS_UNEXPECTED_ERROR:'OMS 查询失败，已保留原状态',
  OMS_STATUS_NOT_READY:'缺少 OMS 出库单号',
  OMS_STATUS_QUERY_INVALID:'OMS 出库单号无效',
}[code||''] || (code ? 'OMS 操作未完成，请核对后处理' : ''))
const notifyOms = (state:'SUCCESS'|'ERROR'|'INFO', title:string, message:string) =>
  publishGlobalFeedback({ state, title, message, copyable:state==='ERROR' })
const omsEndpoint = (row:Row, action:string) =>
  '/logistics/oversea/us-3sm/orders/'+row.order_id+'/xlwms/'+action
// US-SM Final V1: staff downloads a one-order XLSX and manually imports in
// OMS after checking its CURRENT draft inbox. No automatic browser/API CREATE.
const hasOmsHistory = (row:Row) => !!(row.web_draft?.oms_order_no || omsRow(row)?.oms_order_no)
const manualOrderDownload = (row:Row) =>
  '/logistics/oversea/us-3sm/orders/'+row.order_id+'/manual-export'
const manualDownloadText = (row:Row) => hasOmsHistory(row) ? '重新下载订单文件' : '下载订单文件'
async function omsRequest(row:Row,action:string,payload:Record<string,string>={}) {
  const token=document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content
  if (!token && action!=='preflight') throw Error('CSRF_MISSING')
  const res=await workspaceActivity.request(omsEndpoint(row,action),{
    method:action==='preflight'?'GET':'POST',
    credentials:'same-origin',cache:'no-store',redirect:'error',
    headers:{Accept:'application/json',...(token?{'X-CSRF-TOKEN':token}:{}),
      ...(action!=='preflight'?{'Content-Type':'application/json'}:{})},
    ...(action==='preflight'?{}:{body:JSON.stringify(payload)}),
  })
  if (!res.ok) throw Error(res.status===423?'此订单没有单笔 API 发货授权'
    :res.status===429?'操作过于频繁，请稍后再试'
    :res.status===403?'当前账号没有此操作权限'
    :'请求失败（HTTP '+res.status+'）')
  return res.json()
}
const omsReadyToSend = (row:Row) => props.canOperate
  && props.warehouseKey==='us-3sm' && row.review_status==='approved'
  && row.shipment_status==='pending' && !omsRow(row)?.oms_order_no
  && (!omsRow(row) || row.warehouse_dispatch?.can_retry_local_block)
  && !omsFinishedThisPage[row.order_id] && props.xlwmsAuthorizedOrderId===row.order_id
const omsPreflightStart = async (row:Row) => {
  if (omsBusy[row.order_id] || (omsRow(row) && !row.warehouse_dispatch?.can_retry_local_block)) return
  omsBusy[row.order_id]=true;omsErrors[row.order_id]=''
  try {
    const result=await omsRequest(row,'preflight') as OmsPreflight
    if (result.order_id!==row.order_id || result.already_attempted)
      throw Error('订单已存在下发记录，禁止重复发货')
    if (!result.ready||result.blockers.length) {
      omsErrors[row.order_id]='发货前检查未通过：'+(result.blockers.map(omsBlockerText).join('；')||'存在未解决问题')
      notifyOms('ERROR','API 发货预检阻断',omsErrors[row.order_id])
      return
    }
    omsPreflight[row.order_id]=result
    if (!omsReadyToSend(row)) {
      omsErrors[row.order_id]='预检通过，但当前订单未获得单笔真实发货授权，不能提交'
      notifyOms('INFO','等待逐单授权',omsErrors[row.order_id])
    }
  } catch(e) {
    omsErrors[row.order_id]=e instanceof Error?e.message:'预检失败，请核查订单'
    notifyOms('ERROR','API 预检失败',omsErrors[row.order_id])
  } finally {omsBusy[row.order_id]=false}
}
const omsSend = async (row:Row) => {
  const plan=omsPreflight[row.order_id]
  if (!plan?.ready||!omsReadyToSend(row)||omsBusy[row.order_id]) return
  omsBusy[row.order_id]=true;omsErrors[row.order_id]=''
  delete omsPreflight[row.order_id]
  // Local double-click guard. The server also imposes exact-order auth,
  // a unique dispatch attempt and no blind retry on timeout.
  omsFinishedThisPage[row.order_id]=true
  try {
    const result=await omsRequest(row,'send',{
      payload_hash:plan.payload_hash,confirmation:'SUBMIT_US_SM_ORDER_'+row.order_id,
    }) as {state:string;status_label?:string;oms_order_no?:string|null;failure_code?:string|null}
    omsSnapshots[row.order_id]={
      state:result.state,oms_order_no:result.oms_order_no??null,
      oms_status_code:null,oms_status_checked_at:null,oms_tracking_no:null,
      failure_code:result.failure_code??null,oms_status_failure_code:null,
    }
    if (result.state==='oms_draft_created'||result.state==='submitted_oms'||result.state==='found_in_oms') {
      notifyOms('SUCCESS','OMS 建单成功',result.status_label||'已请求创建草稿，最终 OMS 状态待核实')
    } else {
      omsErrors[row.order_id]=result.status_label||'OMS 下发结果需核对，不能再次点击发货'
      notifyOms('ERROR','请核对 OMS 结果',omsErrors[row.order_id])
    }
  } catch(e) {
    omsErrors[row.order_id]=(e instanceof Error?e.message:'请求结果未知')+'。严禁直接重新发货，请刷新订单并查重。'
    notifyOms('ERROR','API 发货结果未知',omsErrors[row.order_id])
  } finally {omsBusy[row.order_id]=false}
}
const omsRefresh = async (row:Row) => {
  const old=omsRow(row)
  if (!old?.oms_order_no||omsBusy[row.order_id]) return
  omsBusy[row.order_id]=true;omsErrors[row.order_id]=''
  try {
    const result=await omsRequest(row,'status') as OmsStatusResult
    if (!result.read_only||!result.erp_status_unchanged||!result.woo_status_unchanged
      ||result.oms_order_no!==old.oms_order_no) throw Error('OMS 订单身份校验失败，未覆盖已有状态')
    if (!result.fresh) throw Error(omsFailureText(result.oms_status_failure_code)||'OMS 状态更新失败')
    omsSnapshots[row.order_id]={
      ...old,oms_status_code:result.oms_status_code,
      oms_status_checked_at:result.oms_status_checked_at,
      oms_tracking_no:result.oms_tracking_no,oms_status_failure_code:null,
    }
    notifyOms('SUCCESS','OMS 状态已更新',result.oms_status_label+' · 不修改 ERP/Woo')
  } catch(e) {
    omsErrors[row.order_id]=e instanceof Error?e.message:'OMS 查询失败，已保留上次状态'
    notifyOms('ERROR','OMS 状态查询失败',omsErrors[row.order_id])
  } finally {omsBusy[row.order_id]=false}
}
const omsReconcile = async (row:Row) => {
  if (!props.canOperate||omsBusy[row.order_id]) return
  omsBusy[row.order_id]=true;omsErrors[row.order_id]=''
  try {
    const result=await omsRequest(row,'reconcile') as {state:string;oms_order_no?:string|null;status_label?:string}
    const old=omsRow(row)
    omsSnapshots[row.order_id]={
      state:result.state,oms_order_no:result.oms_order_no??old?.oms_order_no??null,
      oms_status_code:old?.oms_status_code??null,oms_status_checked_at:old?.oms_status_checked_at??null,
      oms_tracking_no:old?.oms_tracking_no??null,
      failure_code:old?.failure_code??null,oms_status_failure_code:old?.oms_status_failure_code??null,
    }
    notifyOms('INFO','OMS 查重结果',result.status_label||'已完成只读查重，不会重发')
  } catch(e) {
    omsErrors[row.order_id]=e instanceof Error?e.message:'查重失败，不能重新发货'
    notifyOms('ERROR','OMS 查重失败',omsErrors[row.order_id])
  } finally {omsBusy[row.order_id]=false}
}

const carrierOption = (name:string) => props.carrierOptions.find(row => row.value === name)
const carrierDisplay = (name:string|null|undefined) => name ? (carrierOption(name)?.label ?? name) : '—'
const serviceOptionsFor = (name:string) => carrierOption(name)?.services ?? []
const defaultServiceFor = (name:string, country?:string|null) => {
  const carrier = carrierOption(name)
  if (!carrier) return ''
  if (name === 'DHL' && String(country ?? '').toUpperCase() === 'DE') {
    return carrier.services.find(service => service.key === 'paket_domestic')?.value ?? carrier.default_service_value ?? ''
  }
  return carrier.default_service_value ?? ''
}
const draft = (row:Row) => drafts[row.order_id] ??= { note:row.note ?? '', carrier:row.carrier ?? '', service:row.service ?? defaultServiceFor(row.carrier ?? '', row.country), tracking_number:row.tracking_number ?? '', outbound_ref:'' }
const viewTabs = [
  ['review','待审核'], ['stockout','缺货单'], ['pending','待发货'], ['issued','已下发'],
  ['shipped','已发货'], ['exceptions','异常订单'], ['all','全部订单'],
] as const


const pageTitle = computed(() => props.warehouse ? `海外仓发货 · ${props.warehouse.label}` : '海外仓发货 · 全部海外仓')
const warehousePortal = computed(() => resolveWarehousePortal(props.warehouse?.url ?? ''))
const basePath = computed(() => props.warehouse ? props.warehouse.url : '/logistics/oversea')
type GridQueryValue = string|number|null|undefined
const gridNavigate = (overrides:Record<string,GridQueryValue> = {}, path = basePath.value, reuseWorkspace=false) => {
  const params:Record<string,GridQueryValue> = {
    view:props.view, page:props.rows.current_page, per_page:props.rows.per_page||50,
    global_grid:gridEnabled.value?'1':'0',search:gridSearchText.value,
    sort_col:props.gridSort?.colId??'line',sort_dir:props.gridSort?.direction??'desc',
    filter_carrier:props.gridFilters?.carrier??'',filter_tracking:props.gridFilters?.tracking??'',filter_contact:props.gridFilters?.contact??'',
    ...overrides,
  }
  const query = new URLSearchParams()
  Object.entries(params).forEach(([key,value])=>{if(value!==null&&value!==undefined&&value!=='')query.set(key,String(value))})
  const href=path+'?'+query.toString()
  if(!reuseWorkspace||!requestWorkspaceNavigation(href))router.visit(href,{preserveScroll:true,preserveState:true})
}
const switchView = (view:string) => {
  if(view!=='pending') {shipoutBatchSelection.value=[];shipoutBatchPreview.value=null}
  gridNavigate({view,page:1},basePath.value,true)
}
const switchWarehouse = (url:string) => gridNavigate({page:1},url,true)
const toggleGrid = () => gridNavigate({global_grid:gridEnabled.value?'0':'1',page:1})
const searchGrid = (value:string) => {gridSearchText.value=value;gridNavigate({search:value,page:1})}
const sortGrid = (sort:{colId:string;direction:'asc'|'desc'|null}) => gridNavigate({
  sort_col:sort.direction?sort.colId:'line',sort_dir:sort.direction??'desc',page:1,
})
const applyGridFilters = () => {
  showGridFilters.value=false
  gridNavigate({filter_carrier:gridCarrierDraft.value.trim(),filter_tracking:gridTrackingDraft.value.trim(),filter_contact:gridContactDraft.value.trim(),page:1})
}
const clearGridFilters = () => {
  gridCarrierDraft.value=''
  gridTrackingDraft.value=''
  gridContactDraft.value=''
  showGridFilters.value=false
  gridNavigate({filter_carrier:'',filter_tracking:'',filter_contact:'',page:1})
}
type InlineDraftSaved = {
  order_id:number;shipment_status:string;tracking_number:string|null
  carrier:string|null;service:string|null;note:string|null
  warehouse_id:number;warehouse_code:string|null;warehouse_name:string|null;carrier_selection_source:string|null
  routing_warehouse?:Row['routing_warehouse'];review_status:Row['review_status']
  auto_shipped:boolean;website_sync:string|null;tracking_moved:boolean;message:string;completion_error?:string|null
}
const saveDraft = async (row:Row,payload:Record<string,string|number|boolean|null>) => {
  if(inlineSaveBusy[row.order_id]) return
  inlineSaveBusy[row.order_id]=true
  rowErrors[row.order_id]=''
  inlineSaveFeedback[row.order_id]=''
  try{
    const url='/logistics/oversea/orders/'+row.order_id+'/draft'
    const options={headers:{Accept:'application/json'}}
    const response=await withManualBusinessRisk('订单 '+(row.erp_order_id??row.order_id),payload,
      confirmed=>axios.patch<InlineDraftSaved>(url,confirmed,options))
    if(!response)return null
    const {data}=response
    if(data.order_id!==row.order_id)throw new Error('订单保存响应不匹配')
    if(payload.warehouse_id){
      row.warehouse_id=data.warehouse_id
      row.warehouse_code=data.warehouse_code
      row.warehouse_name=data.warehouse_name
      row.routing_warehouse=data.routing_warehouse??row.routing_warehouse
      row.review_status=data.review_status
    }
    row.note=data.note
    row.carrier=data.carrier
    row.service=data.service
    row.carrier_selection_source=data.carrier_selection_source
    row.tracking_number=data.tracking_number
    row.shipment_status=data.shipment_status
    const d=draft(row)
    d.note=data.note??''
    d.carrier=data.carrier??''
    d.service=data.service??''
    d.tracking_number=data.tracking_number??''
    inlineSaveFeedback[row.order_id]=data.message
    if(data.completion_error){
      rowErrors[row.order_id]=data.message
      publishGlobalFeedback({state:'ERROR',title:'Tracking 已保存，发货确认未完成',message:data.message})
    }
    if(data.auto_shipped){
      publishGlobalFeedback({state:'SUCCESS',title:'已确认真实出库',
        message:'订单 '+(row.erp_order_id??row.order_id)+' 已进入已发货；官网由同步模块处理'})
      row.tracking_sync_status='pending'
    }
    if(data.auto_shipped && ['issued','pending','exceptions','review'].includes(props.view)){
      visibleRows.value=visibleRows.value.filter(item=>item.order_id!==row.order_id)
      visibleTotal.value=Math.max(0,visibleTotal.value-1)
      liveViewCounts[props.view]=Math.max(0,(liveViewCounts[props.view]??0)-1)
      liveViewCounts.shipped=(liveViewCounts.shipped??0)+1
    }
    return data
  }catch(error:unknown){
    const status=axios.isAxiosError(error)?error.response?.status:undefined
    const response=axios.isAxiosError(error)?error.response?.data:undefined
    const reason=[403,409,422].includes(status??0)&&typeof response?.message==='string'?response.message:''
    rowErrors[row.order_id]=reason||(status===409?'保存冲突，请核对订单最新状态':
      status===403?'没有此字段的操作权限':
      status===422?'字段格式错误，请检查填写内容':'保存失败，请核对 ERP 中的实际记录')
    return null
  }finally{
    inlineSaveBusy[row.order_id]=false
  }
}
const changeWarehouse = async (row:Row, warehouseId:number) => {
  if(!props.canReview||!['review','exceptions'].includes(props.view)||(props.view==='review'&&row.review_status!=='pending')||row.shipment_status!=='pending'||row.tracking_number||inlineSaveBusy[row.order_id]||warehouseId===row.warehouse_id)return
  if(!props.warehouseOptions.some(option=>option.id===warehouseId))return
  const saved=await saveDraft(row,{warehouse_id:warehouseId,expected_warehouse_id:row.warehouse_id})
  if(!saved){
    publishGlobalFeedback({state:'ERROR',title:'发货仓库修改失败',message:rowErrors[row.order_id]||'请核对订单后重试'})
    return
  }
  publishGlobalFeedback({state:'SUCCESS',title:'发货仓库已更新',message:`订单 ${row.erp_order_id??row.order_id} → ${row.warehouse_name}，仍待审核`})
  if(props.view==='exceptions'||(props.warehouseKey!=='all' && props.warehouse?.id!==row.warehouse_id)){
    visibleRows.value=visibleRows.value.filter(item=>item.order_id!==row.order_id)
    reviewSelection.value=reviewSelection.value.filter(id=>id!==row.order_id)
    visibleTotal.value=Math.max(0,visibleTotal.value-1)
    liveViewCounts[props.view]=Math.max(0,(liveViewCounts[props.view]??0)-1)
    if(props.view==='exceptions'&&props.warehouseKey==='all')liveViewCounts.review=(liveViewCounts.review??0)+1
  }
  return saved
}
const changeWarehouseFromEvent = async (row:Row, event:Event) => {
  const select=event.target as HTMLSelectElement
  const next=Number(select.value)
  select.value=String(row.warehouse_id)
  await changeWarehouse(row,next)
  select.value=String(row.warehouse_id)
}
const saveNote = (row:Row) => saveDraft(row,{note:draft(row).note.trim()||null})
const saveCarrier = (row:Row) => { const d=draft(row); d.service=defaultServiceFor(d.carrier, row.country); saveDraft(row, { carrier:d.carrier, service:d.service || null }) }
const saveService = (row:Row) => saveDraft(row, { carrier:draft(row).carrier, service:draft(row).service || null })
const saveTracking = (row:Row) => {
  const tracking=draft(row).tracking_number.trim()
  if(tracking===String(row.tracking_number??'').trim())return
  return saveDraft(row,{tracking_number:tracking||null,confirm_shipped:!isAmazonRow(row)&&['pending','issued'].includes(props.view)})
}
const manualShipUsSm = (row:Row) => {
  // Manual ERP shipment and AfterShip writeback do not call or depend on OMS.
  const tracking = draft(row).tracking_number.trim()
  if (!tracking) { rowErrors[row.order_id] = '请先填写真实 Tracking'; return }
  rowErrors[row.order_id] = ''
  router.post(`/logistics/oversea/us-3sm/orders/${row.order_id}/manual-ship`, { tracking_number:tracking }, { preserveScroll:true })
}
const manualShipMorePlus = (row:Row) => {
  if (row.warehouse_dispatch?.failure_code==='PROVIDER_DUPLICATE_ORDER') {
    rowErrors[row.order_id]='仓库已确认重复订单，禁止再次发货';return
  }
  const tracking=draft(row).tracking_number.trim()
  const outbound=draft(row).outbound_ref.trim()
  if (!tracking || !outbound) {
    rowErrors[row.order_id]='先由 Dede 在仓库核实真实出库单，再填写 Tracking 与出库单号'
    return
  }
  rowErrors[row.order_id]=''
  router.post('/logistics/oversea/us-moreplus/orders/'+row.order_id+'/manual-ship',{
    tracking_number:tracking, outbound_reference:outbound,
    confirmation:'CONFIRM_MOREPLUS_MANUAL_SHIPPED_'+row.order_id,
  },{preserveScroll:true})
}
const chooseTrackingFile = () => trackingFileInput.value?.click()
const previewTrackingFile = (event:Event) => {
  const input = event.target as HTMLInputElement
  const file = input.files?.[0]
  if (!file) return
  const data = new FormData()
  data.append('file', file)
  router.post(`${basePath.value}/tracking-import/preview`, data, { forceFormData:true, preserveScroll:true, onFinish:() => { input.value = '' } })
}
const trackingApplyBusy=ref(false)
const applyTrackingPreview = async () => {
  if (!props.trackingImportPreview || trackingApplyBusy.value || !props.canOperate) return
  const url=`${basePath.value}/tracking-import/apply`
  const payload={token:props.trackingImportPreview.token}
  if(!props.trackingImportPreview.risk_count){
    router.post(url,payload,{preserveScroll:true})
    return
  }
  trackingApplyBusy.value=true
  try{
    const result=await withManualBusinessRisk('批量真实发货登记',payload,
      data=>axios.post(url,data,{headers:{Accept:'application/json',...currentCsrfHeaders()}}))
    if(!result)return
    const data=result.data
    publishGlobalFeedback({state:data.blocked_count||data.failed_count||data.sync_handoff_failed_count?'BLOCKED':'SUCCESS',
      title:'ERP 批量登记结果',message:String(data.message??'请核对真实发货结果。')})
    router.reload({only:['trackingImportPreview','rows','viewCounts']})
  }catch(error){
    publishGlobalFeedback({state:'ERROR',title:'批量登记未确认',
      message:axios.isAxiosError(error)?String(error.response?.data?.message??'请刷新核对真实状态。'):'请刷新核对真实状态。'})
  }finally{trackingApplyBusy.value=false}
}
const trackingStatusText = (status:TrackingImportRow['status']) => status === 'apply' ? '可应用' : (status === 'noop' ? '重复跳过' : '阻断')
const approve = (row:Row) => {
  rowErrors[row.order_id] = ''
  router.post(`/logistics/oversea/orders/${row.order_id}/approve`, { note:draft(row).note.trim() || null }, { preserveScroll:true, preserveState:true })
}
const reviewAction = (row:Row, action:'approve'|'stockout'|'restock') => {
  if(!props.canReview || reviewBusy.value || row.shipment_status!=='pending')return
  if(action==='stockout' && row.review_status!=='pending')return
  if(action==='restock' && row.review_status!=='stockout')return
  if(action==='approve' && row.review_status!=='pending')return
  reviewBusy.value=true
  gridReviewError.value=''
  router.post('/logistics/oversea/orders/'+row.order_id+'/'+action,{}, {
    preserveScroll:true,preserveState:true,
    onError:(errors)=>{gridReviewError.value=Object.values(errors).join('；')||'审核失败，请刷新核对。'},
    onFinish:()=>{reviewBusy.value=false},
  })
}
const rejectGrid = (row:Row,reason:string) => {
  if(!props.canReview||reviewBusy.value||props.view!=='review'||row.review_status!=='pending'||reason.trim().length<3)return
  reviewBusy.value=true
  gridReviewError.value=''
  router.post('/logistics/oversea/orders/'+row.order_id+'/reject',{note:reason.trim()}, {
    preserveScroll:true,preserveState:true,
    onError:(errors)=>{gridReviewError.value=Object.values(errors).join('；')||'驳回失败，请刷新核对。'},
    onFinish:()=>{reviewBusy.value=false},
  })
}
const reviewBulkOptions = computed(()=> {
  const result:{value:string;label:string;reasonRequired?:boolean}[]=[]
  if(props.canReview && props.view==='review')result.push(
    {value:'approve',label:'批量通过'}, {value:'stockout',label:'批量缺货'},
    {value:'reject',label:'批量驳回',reasonRequired:true},
  )
  if(props.canReview && props.view==='stockout')result.push({value:'restock',label:'批量已到货-可发货'})
  if(props.canReview && ['review','stockout','pending'].includes(props.view))result.push(
    {value:'force_return_allocation',label:'批量到待分仓'},
  )
  // Same audited operational archive endpoint and permission as domestic grids.
  if(props.canArchive)result.push({value:'archive',label:'批量归档'})
  if(bulkShipPreviewScope.value)result.push({value:'bulk_ship',label:'批量已发货'})
  return result
})
const batchShipPost = async (path:string, data:Record<string,unknown>) => {
  const response=await workspaceActivity.request(path,{
    method:'POST',credentials:'same-origin',cache:'no-store',
    headers:{Accept:'application/json','Content-Type':'application/json',
      'X-Requested-With':'XMLHttpRequest',...currentCsrfHeaders()},
    body:JSON.stringify(data),
  })
  const result=await response.json().catch(()=>({})) as Record<string,any>
  if(!response.ok)throw Error(response.status===419?'登录会话已过期，请刷新后核对':
    String(result.message??(response.status===409?'预检或订单状态冲突，请核对后重新选择':'批量确认发货失败')))
  return result
}
const previewBulkShip = async () => {
  if(!bulkShipPreviewScope.value||bulkShipBusy.value)return
  const ids=[...new Set(bulkShipSelection.value)]
  if(!ids.length)return
  if(ids.length>50){
    publishGlobalFeedback({state:'BLOCKED',title:'批量确认发货最多 50 单',message:'请缩小勾选范围。'})
    return
  }
  bulkShipBusy.value=true
  bulkShipMessage.value=''
  bulkShipPreview.value=null
  bulkShipReport.value=null
  bulkShipAcknowledged.value=false
  bulkShipPendingIds.value=ids
  try{
    const result=await batchShipPost('/logistics/oversea/bulk-ship/preview',{order_ids:ids}) as BulkShipPreview
    if(!Array.isArray(result.results)||result.total!==ids.length)throw Error('预检返回订单清单不完整，请勿继续')
    bulkShipPreview.value=result
  }catch(error){
    bulkShipMessage.value=error instanceof Error?error.message:'批量预检失败，未修改订单'
    bulkShipPendingIds.value=[]
  }finally{bulkShipBusy.value=false}
}
const confirmBulkShip = async () => {
  if(!bulkShipPreviewScope.value||bulkShipBusy.value||!bulkShipPreview.value?.eligible_count
    ||!bulkShipAcknowledged.value)return
  const current=[...new Set(bulkShipSelection.value)]
  if(current.length!==bulkShipPendingIds.value.length
    ||current.some(id=>!bulkShipPendingIds.value.includes(id))){
    bulkShipMessage.value='勾选订单已变化，请关闭窗口后重新预检'
    bulkShipPreview.value=null
    return
  }
  const token=bulkShipPreview.value.token
  bulkShipBusy.value=true
  bulkShipMessage.value=''
  try{
    const result=await batchShipPost('/logistics/oversea/bulk-ship/apply',{
      token,confirmation:'CONFIRM_REAL_WAREHOUSE_DISPATCH',
    }) as BulkShipResult
    if(!Array.isArray(result.results)||result.total!==bulkShipPendingIds.value.length)
      throw Error('批量处理回执不完整，请逐单检查，禁止直接重试')
    bulkShipPreview.value=null
    bulkShipReport.value=result
    bulkShipSelection.value=[]
    archiveSelection.value=[]
    publishGlobalFeedback({state:result.failed_count?'BLOCKED':'SUCCESS',
      title:'海外仓批量确认发货：成功 '+result.success_count+' 单，未完成 '+result.failed_count+' 单',
      message:'ERP 仅登记真实出库，官网由同步模块处理；失败订单请根据逐单回执单独核对。'})
    router.reload({only:['rows','viewCounts']})
  }catch(error){
    bulkShipPreview.value=null // outcome may be unknown; never reuse token
    bulkShipMessage.value=(error instanceof Error?error.message:'批量执行回执未知')
      +'；请逐单检查订单状态和回执，禁止直接重复提交'
  }finally{bulkShipBusy.value=false}
}
const closeBulkShip = () => {
  if(bulkShipBusy.value)return
  bulkShipPreview.value=null
  bulkShipReport.value=null
  bulkShipMessage.value=''
  bulkShipAcknowledged.value=false
  bulkShipPendingIds.value=[]
}
const applyReviewBulk = async (payload:{action:string;reason:string}) => {
  if(bulkBusy.value||!reviewBulkOptions.value.some(opt=>opt.value===payload.action))return
  if(payload.action==='force_return_allocation'){
    const ids=[...returnAllocationSelection.value]
    if(!props.canReview||!ids.length)return
    if(ids.length>50){
      publishGlobalFeedback({state:'BLOCKED',title:'每批最多退回 50 单',message:'请减少勾选后重试。'})
      return
    }
    bulkBusy.value=true
    try{
      const response=await workspaceActivity.request('/logistics/oversea/batch-return-allocation',{
        method:'POST',credentials:'same-origin',cache:'no-store',
        headers:{Accept:'application/json','Content-Type':'application/json','X-Requested-With':'XMLHttpRequest',...currentCsrfHeaders()},
        body:JSON.stringify({order_ids:ids}),
      })
      const data=await response.json().catch(()=>({})) as {message?:string;results?:{order_id:number;ok:boolean;message:string}[]}
      if(!response.ok)throw new Error(response.status===419?'登录会话已过期，请刷新后重试。':data.message||'批量退回未完成')
      const results=data.results??[]
      const failed=results.filter(row=>!row.ok)
      returnAllocationSelection.value=failed.map(row=>row.order_id)
      publishGlobalFeedback({state:failed.length?'BLOCKED':'SUCCESS',
        title:'批量到待分仓：成功 '+(results.length-failed.length)+' 条，失败 '+failed.length+' 条',
        message:failed.length?failed.slice(0,8).map(row=>row.order_id+'：'+row.message).join('；')
          :results.slice(0,8).map(row=>row.message).join('；')})
      router.reload({only:['rows','viewCounts']})
    }catch(error){
      publishGlobalFeedback({state:'ERROR',title:'批量到待分仓未完成',
        message:error instanceof Error?error.message:'请刷新核对订单状态。'})
    }finally{bulkBusy.value=false}
    return
  }
  if(payload.action==='bulk_ship'){
    await previewBulkShip()
    return
  }
  if(payload.action==='archive'){
    if(!props.canArchive||!archiveSelection.value.length)return
    if(archiveSelection.value.length>50){
      publishGlobalFeedback({state:'BLOCKED',title:'每批最多归档 50 单',message:'请减少勾选后再归档。'})
      return
    }
    archivePending.value=[...archiveSelection.value]
    await confirmArchive()
    return
  }
  if(!props.canReview||!reviewSelection.value.length
    ||(payload.action==='reject'&&payload.reason.trim().length<3))return
  if(reviewSelection.value.length>50){
    publishGlobalFeedback({state:'BLOCKED',title:'每批最多处理 50 单',message:'当前选中 '+reviewSelection.value.length+' 单，请先减少勾选。'})
    return
  }
  bulkBusy.value=true
  const ids=[...reviewSelection.value]
  try{
    const response=await workspaceActivity.request('/logistics/oversea/batch-review', {
      method:'POST',credentials:'same-origin',cache:'no-store',
      headers:{Accept:'application/json','Content-Type':'application/json','X-Requested-With':'XMLHttpRequest',...currentCsrfHeaders()},
      body:JSON.stringify({order_ids:ids,action:payload.action,reason:payload.reason}),
    })
    const data=await response.json() as {message?:string;results?:{order_id:number;ok:boolean;message:string;stock_warnings?:string[]}[]}
    if(!response.ok)throw new Error(response.status===419?'登录会话已过期，请刷新后核对。':data.message||'批量操作未完成')
    const result=data.results??[]
    const failed=result.filter(r=>!r.ok)
    const warnings=result.filter(r=>r.ok && r.stock_warnings?.length)
    const warningText=warnings.length ? ' ; 库存提示 '+warnings.length+' 单（不影响人工审核） : '+warnings.slice(0,5).map(r=>r.order_id+': '+r.stock_warnings?.join('; ')).join('; ') : ''
    reviewSelection.value=failed.map(r=>r.order_id)
    publishGlobalFeedback({state:failed.length?'BLOCKED':'SUCCESS',title:'海外仓批量审核：成功 '+(result.length-failed.length)+' 条，失败 '+failed.length+' 条',
      message:(failed.length?failed.slice(0,8).map(r=>(r.order_id+'：'+r.message)).join('；'):'按海外仓原业务规则逐单审核完成。')+warningText})
    router.reload({only:['rows','viewCounts']})
  }catch(error){
    publishGlobalFeedback({state:'ERROR',title:'海外仓批量审核未完成',message:error instanceof Error?error.message:'请刷新后核对订单状态。'})
  }finally{bulkBusy.value=false}
}
const confirmArchive = async () => {
  const ids=archivePending.value
  if(bulkBusy.value||!props.canArchive||!ids?.length||ids.length>50)return
  const present=new Set(visibleRows.value.map(row=>row.order_id))
  if(ids.some(id=>!present.has(id))){
    archivePending.value=null
    publishGlobalFeedback({state:'BLOCKED',title:'归档选择已变化',message:'请刷新页面后重新勾选，避免归档过时订单。'})
    return
  }
  bulkBusy.value=true
  archivePending.value=null
  try{
    const data=await withManualBusinessRisk('批量归档',{order_ids:ids},async payload=>{
      const response=await workspaceActivity.request('/orders/archive/batch', {
      method:'POST',credentials:'same-origin',cache:'no-store',
      headers:{Accept:'application/json','Content-Type':'application/json','X-Requested-With':'XMLHttpRequest',...currentCsrfHeaders()},
      body:JSON.stringify(payload),
      })
      const result=await response.json() as {message?:string;error_code?:string;results?:{order_id:number;ok:boolean;message:string}[]}
      if(response.status===409 && result.error_code==='MANUAL_BUSINESS_RISK_CONFIRMATION_REQUIRED')throw new ManualBusinessRiskChallenge(result)
      if(!response.ok)throw new Error(response.status===419?'登录会话已过期，请刷新后核对。':result.message||'归档请求未完成')
      return result
    })
    if(data===null)return
    if(!Array.isArray(data.results)||data.results.length!==ids.length)throw new Error('归档结果不完整，请查看运营归档清单核对，不要直接重试。')
    const failed=data.results.filter(item=>!item.ok)
    const failureIds=new Set(failed.map(item=>item.order_id))
    archiveSelection.value=ids.filter(id=>failureIds.has(id))
    const archivedIds=new Set(ids.filter(id=>!failureIds.has(id)))
    shipoutBatchSelection.value=shipoutBatchSelection.value.filter(id=>!archivedIds.has(id))
    trackingSelection.value=trackingSelection.value.filter(id=>!archivedIds.has(id))
    reviewSelection.value=reviewSelection.value.filter(id=>failureIds.has(id))
    publishGlobalFeedback({state:failed.length?'BLOCKED':'SUCCESS',
      title:'海外仓批量归档：成功 '+(ids.length-failed.length)+' 条，失败 '+failed.length+' 条',
      message:failed.length?failed.slice(0,8).map(item=>item.order_id+'：'+item.message).join('；'):'已进入运营归档清单，并从活跃物流列表排除。'})
    router.reload({only:['rows','viewCounts']})
  }catch(error){
    publishGlobalFeedback({state:'ERROR',title:'批量归档状态未确认',
      message:(error instanceof Error?error.message:'未知请求错误')+'；请先核对运营归档清单，切勿直接重复提交。'})
  }finally{bulkBusy.value=false}
}
const exceptionBusy=ref<number|null>(null)
const takeoverShip = ref<{row:Row; tracking:string; reference:string; confirmed:boolean}|null>(null)
function openTakeoverShip(row:Row) {
  if(!row.manual_takeover || row.shipment_status!=='pending' || row.review_status!=='approved')return
  takeoverShip.value={row,tracking:row.tracking_number??'',reference:'',confirmed:false}
}
async function submitTakeoverShip() {
  const form=takeoverShip.value
  if(!form||!form.confirmed||!form.tracking.trim()||!form.reference.trim()||exceptionBusy.value!==null)return
  exceptionBusy.value=form.row.order_id
  try {
    const result=await shipoutBatchApi('/logistics/oversea/orders/'+form.row.order_id+'/manual-takeover-ship',{
      tracking_number:form.tracking.trim(),outbound_reference:form.reference.trim(),confirmed:'1',
      expected_workflow_revision:String(form.row.workflow_revision??0),
    })
    if(result.status!=='shipped')throw Error('未确认实际保存结果，请刷新核实。')
    takeoverShip.value=null
    publishGlobalFeedback({state:'SUCCESS',title:'已确认发货',message:'原订单已保存真实 Tracking，官网同步由同步模块处理。'})
    router.reload({only:['rows','viewCounts']})
  }catch(error){
    publishGlobalFeedback({state:'BLOCKED',title:'人工发货未完成',message:error instanceof Error?error.message:'请核对实际履约状态。'})
  }finally{exceptionBusy.value=null}
}

const transferForm=ref<{row:Row;warehouseId:number|null;note:string;confirmed:boolean}|null>(null)
function canTransferUnsubmitted(row:Row) {
  return ['exceptions','stockout','review'].includes(props.view) && !!(props.canResolveException??props.canOperate)
    && !!row.can_request_unsubmitted_transfer && row.shipment_status==='pending' && !row.tracking_number
    && !row.manual_takeover
}
function openUnsubmittedTransfer(row:Row) {
  if(!canTransferUnsubmitted(row)||exceptionBusy.value!==null)return
  transferForm.value={row,warehouseId:null,note:'',confirmed:false}
}
async function submitUnsubmittedTransfer() {
  const f=transferForm.value
  if(!f||!f.warehouseId||!f.note.trim()||(f.row.fulfillment_parent_id!=null&&!f.confirmed)||exceptionBusy.value!==null)return
  exceptionBusy.value=f.row.order_id
  try {
    const url='/logistics/orders/'+f.row.order_id+'/transfer-unsubmitted-fulfillment'
    const payload={warehouse_id:String(f.warehouseId),note:f.note.trim(),confirmed:'1',
      expected_workflow_revision:String(f.row.workflow_revision??0),expected_routing_revision:String(f.row.routing_revision??0)}
    const result=f.row.fulfillment_parent_id==null && f.row.can_request_unsubmitted_transfer
      ? (await withManualBusinessRisk('订单 '+(f.row.erp_order_id??f.row.order_id),payload,
          data=>axios.post(url,data,{headers:currentCsrfHeaders()})))?.data
      : await shipoutBatchApi(url,{
      warehouse_id:String(f.warehouseId),note:f.note.trim(),confirmed:'1',
      expected_workflow_revision:String(f.row.workflow_revision??0),expected_routing_revision:String(f.row.routing_revision??0),
    })
    if(!result)return
    if(!['cost_review_pending','reallocated'].includes(result.status))throw Error('改仓结果未确认，请刷新核实。')
    transferForm.value=null
    publishGlobalFeedback({state:'SUCCESS',title:result.status==='cost_review_pending'?'已提交费用审核':'原单已改仓',message:String(result.message)})
    router.reload({only:['rows','viewCounts']})
  }catch(error){
    publishGlobalFeedback({state:'BLOCKED',title:'改仓未完成',message:error instanceof Error?error.message:'请核对原仓实际处理状态。'})
  }finally{exceptionBusy.value=null}
}

function canTransferCancelledMorePlus(row:Row) {
  return props.view==='exceptions' && !!(props.canResolveException??props.canOperate)
    && !!row.can_request_cancelled_moreplus_ny_transfer && row.shipment_status==='pending' && !row.tracking_number
}
async function transferCancelledMorePlus(row:Row) {
  if(!canTransferCancelledMorePlus(row)||exceptionBusy.value!==null)return
  if(!window.confirm('核验原仓订单取消且未出库后，申请将原订单转至美东？保留原订单和历史记录，费用审核规则不变，不会直接推仓。'))return
  exceptionBusy.value=row.order_id
  try {
    const response=await shipoutBatchApi('/logistics/orders/'+row.order_id+'/transfer-cancelled-moreplus-to-ny',{
      expected_workflow_revision:String(row.workflow_revision??0),
      expected_routing_revision:String(row.routing_revision??0),confirmed:'1',
    })
    if(!['cost_review_pending','reallocated'].includes(response.status))throw Error('未确认改仓申请结果，请刷新核对。')
    publishGlobalFeedback({state:'SUCCESS',title:response.status==='cost_review_pending'?'已提交费用审核':'已转美东',message:String(response.message)})
    router.reload({only:['rows','viewCounts']})
  }catch(error){
    publishGlobalFeedback({state:'BLOCKED',title:'改仓申请未完成',message:error instanceof Error?error.message:'请核对原仓和订单状态。'})
  }finally{exceptionBusy.value=null}
}

async function takeOverWarehouseException(row:Row) {
  if(!(props.canResolveException??props.canOperate)||exceptionBusy.value!==null||row.manual_takeover)return
  exceptionBusy.value=row.order_id
  try {
    const result=await withManualBusinessRisk('订单 '+(row.erp_order_id??row.order_id),
      {expected_workflow_revision:row.workflow_revision??0,risk_protocol:true},
      data=>axios.post('/logistics/orders/'+row.order_id+'/manual-takeover',data,{headers:currentCsrfHeaders()}))
    if(!result)return
    const response=result.data
    publishGlobalFeedback({state:'SUCCESS',title:'已人工接管',message:String(response.message??'原订单保留，请核实仓库实际履约。')})
    router.reload({only:['rows','viewCounts']})
  } catch(error) {
    publishGlobalFeedback({state:'BLOCKED',title:'人工接管失败',message:axios.isAxiosError(error)?String(error.response?.data?.message??'请刷新核对。'):error instanceof Error?error.message:'请刷新核对。'})
  } finally {exceptionBusy.value=null}
}

async function resolveWarehouseException(row:Row) {
  if(!(props.canResolveException??props.canOperate)||exceptionBusy.value!==null)return
  if(row.manual_takeover && row.shipment_status==='pending'){
    publishGlobalFeedback({state:'BLOCKED',title:'已人工接管',message:'请核实仓库实际出库并录入真实物流单号；无需解除历史 API 异常。'})
    return
  }
  exceptionBusy.value=row.order_id
  try {
    const result=await withManualBusinessRisk('订单 '+(row.erp_order_id??row.order_id),
      {expected_workflow_revision:row.workflow_revision??0,risk_protocol:true},
      data=>axios.post('/logistics/orders/'+row.order_id+'/resolve-workbench-exception',data,{headers:currentCsrfHeaders()}))
    if(!result)return
    const response=result.data
    publishGlobalFeedback({state:'SUCCESS',title:'解除异常',message:String(response.message??'已按实际进度恢复')})
    router.reload({only:['rows','viewCounts']})
  } catch(error) {
    publishGlobalFeedback({state:'BLOCKED',title:'异常尚未解除',message:axios.isAxiosError(error)?String(error.response?.data?.message??'请核对实际订单状态。'):error instanceof Error?error.message:'请核对实际订单状态。'})
    router.reload({only:['rows','viewCounts']})
  } finally {exceptionBusy.value=null}
}
const reopenReview = (row:Row) => router.post(`/logistics/oversea/orders/${row.order_id}/reopen-review`, {}, { preserveScroll:true })
const reject = (row:Row) => {
  const note = draft(row).note.trim()
  if (!note) { rowErrors[row.order_id] = '请先填写驳回原因'; return }
  rowErrors[row.order_id] = ''
  router.post(`/logistics/oversea/orders/${row.order_id}/reject`, { note }, { preserveScroll:true, preserveState:true })
}
const itemText = (row:Row) => row.items.map(item => `${orderSkuLabel(item)} × ${item.quantity}`).join(' / ') || '—'
const materialText = (row:Row) => orderMaterialNames(row.items)
const pageUrl = (page:number, perPage:number = props.rows.per_page || 50) => {
  if(!gridEnabled.value)return `${basePath.value}?view=${encodeURIComponent(props.view)}&page=${page}&per_page=${perPage}`
  const q=new URLSearchParams({view:props.view,page:String(page),per_page:String(perPage),global_grid:gridEnabled.value?'1':'0'})
  if(gridEnabled.value){
    if(gridSearchText.value)q.set('search',gridSearchText.value)
    if(props.gridSort?.colId)q.set('sort_col',props.gridSort.colId)
    if(props.gridSort?.direction)q.set('sort_dir',props.gridSort.direction)
    for(const key of ['carrier','tracking','contact'])if(props.gridFilters?.[key])q.set('filter_'+key,props.gridFilters[key])
  }
  return basePath.value+'?'+q.toString()
}
const goPage = (page:number) => {
  const next = Math.max(1, Math.min(props.rows.last_page || 1, page))
  router.visit(pageUrl(next), { preserveScroll:true, preserveState:true })
}
const changePerPage = (event:Event) => {
  const perPage = Number((event.target as HTMLSelectElement).value)
  router.visit(pageUrl(1, perPage), { preserveScroll:true, preserveState:true })
}
const jumpPage = ref('')
const submitJump = () => {
  const page = Number(jumpPage.value)
  if (!Number.isInteger(page)) return
  goPage(page)
}
watch(()=>[props.view,props.warehouseKey,props.rows.current_page,props.rows.per_page],()=>{
  bulkShipSelection.value=[]
  if(!bulkShipBusy.value)closeBulkShip()
  reviewSelection.value=[]
  returnAllocationSelection.value=[]
  archiveSelection.value=[]
  exportSelection.value=[]
  archivePending.value=null
})
watch(()=>visibleRows.value,rows=>{
  const present=new Set(rows.map(row=>row.order_id))
  reviewSelection.value=reviewSelection.value.filter(id=>present.has(id))
  returnAllocationSelection.value=returnAllocationSelection.value.filter(id=>present.has(id))
  archiveSelection.value=archiveSelection.value.filter(id=>present.has(id))
  exportSelection.value=exportSelection.value.filter(id=>present.has(id))
  bulkShipSelection.value=bulkShipSelection.value.filter(id=>present.has(id))
  archivePending.value=null
})
const nativeOperationRows = computed(()=>gridEnabled.value
  ? visibleRows.value.filter(row=>row.order_id===activeOperationId.value)
  : visibleRows.value)
const openGridOperation = (id:number) => {
  activeOperationId.value=id
  void nextTick(()=>document.querySelector('.oversea-native-workflow')?.scrollIntoView({block:'nearest',behavior:'smooth'}))
}
const pendingSource = (id:number) => {
  const row=visibleRows.value.find(item=>item.order_id===id)
  if(!row)return undefined
  const carrier=props.carrierOptions.find(option=>option.value===row.carrier)
  return {...row,carrier_ready:!!carrier?.services.some(service=>service.value===row.service)}
}
const pendingCanShip = (row:Row) => props.canOperate && ['pending','issued'].includes(props.view)
  && row.review_status==='approved' && row.shipment_status==='pending'
const pendingFeedback = (id:number) => rowErrors[id]||inlineSaveFeedback[id]||''
const pendingCarrierSave = (id:number,carrier:string,service:string) => {
  const row=visibleRows.value.find(item=>item.order_id===id)
  if(!row||!pendingCanShip(row)||!carrier||!service)return
  const option=props.carrierOptions.find(item=>item.value===carrier)
  if(!option?.services.some(item=>item.value===service))return
  void saveDraft(row,{carrier,service})
}
const pendingTrackingSave = (id:number,tracking:string) => {
  const row=visibleRows.value.find(item=>item.order_id===id)
  if(row&&pendingCanShip(row))void saveDraft(row,{tracking_number:tracking.trim()||null,confirm_shipped:!isAmazonRow(row)})
}
const pendingWarehouseCode = (id:number) => String(visibleRows.value.find(row=>row.order_id===id)?.warehouse_code??'').toUpperCase()
const confirmGridPendingShip = (id:number,tracking:string,outboundReference?:string) => {
  const row=visibleRows.value.find(item=>item.order_id===id)
  if(!row||!pendingCanShip(row)||inlineSaveBusy[id])return
  if(!tracking.trim() || tracking.trim()!==String(row.tracking_number??'').trim()){
    rowErrors[id]='请先暂存真实 Tracking，再确认发货';return
  }
  if(!pendingSource(id)?.carrier_ready){rowErrors[id]='请先保存有效的物流商与服务渠道';return}
  const warehouse=pendingWarehouseCode(id)
  rowErrors[id]=''
  if(warehouse==='US-SM'){
    manualShipUsSm(row)
  }else if(['US-LA','US-NY','DE','CA','US-AMZ'].includes(warehouse)){
    router.post('/logistics/oversea/orders/'+id+'/manual-ship',{tracking_number:tracking.trim()}, {
      preserveScroll:true,preserveState:true,
      onError:(errors)=>{rowErrors[id]=Object.values(errors).join('；')||'发货确认失败，请核对真实出库状态'},
    })
  }else rowErrors[id]='当前仓库不支持逐单手工发货'
}
const saveGridTracking = async (event:NewValueParams<GridListRow>) => {
  const row=visibleRows.value.find(item=>item.order_id===Number(event.data?.id))
  const previous=row?.tracking_number??''
  const next=String(event.newValue??'').trim()
  const revert=()=>{
    if(event.data) event.data.tracking_number=previous
    event.api?.refreshCells({rowNodes:event.node?[event.node]:undefined,columns:['tracking'],force:true})
  }
  if(!row || !props.canOperate || row.review_status!=='approved' || row.shipment_status!=='pending'
      || inlineSaveBusy[row.order_id]){revert();return}
  if(next===previous){revert();return}
  const saved=await saveDraft(row,{tracking_number:next||null,confirm_shipped:!isAmazonRow(row)&&['pending','issued'].includes(props.view)})
  if(!saved){
    revert()
    publishGlobalFeedback({state:'ERROR',title:'Tracking 保存失败',message:rowErrors[row.order_id]||'请核对订单后重试'})
    return
  }
  if(event.data) event.data.tracking_number=saved.tracking_number??''
  if(event.node) event.api?.refreshCells({rowNodes:[event.node],columns:['tracking'],force:true})
  if(!saved.completion_error && !saved.auto_shipped)publishGlobalFeedback({state:'SUCCESS',title:'Tracking 已保存',message:`订单 ${row.erp_order_id??row.order_id} 的物流单号已写入 ERP`})
}
const overseaGridRows = computed<GridListRow[]>(()=>visibleRows.value.map(row=>({
  id:row.order_id,line:row.line,order_number:row.erp_order_id??'—',contact_user_name:row.contact_user_name??'未分配',order_url:row.order_url,order_date:row.order_date??'—',
  workflow_status:row.workflow_status_projection?.zh??'—',
  workflow_status_projection:row.workflow_status_projection,
  workflow_revision:row.workflow_revision??0,
  routing_warehouse:row.routing_warehouse,
  routing_warehouse_name:row.routing_warehouse?.name??'未分仓',
  can_edit_warehouse_route:Boolean(props.canEditWarehouseRoute),
  can_edit_workflow_status:Boolean(row.can_edit_workflow_status),
  workflow_status_options:row.workflow_status_options,
  order_kind:row.order_kind,
  review_status:row.review_status==='approved'?'已通过':row.review_status==='stockout'?'缺货':'待审核',
  reviewer_name:row.reviewer_name??'—',reviewed_at:row.reviewed_at??'—',
  shipment_status:row.shipment_status==='shipped'?'已发货':row.shipment_status==='pending'?'待发货':row.shipment_status,
  warehouse_name:row.warehouse_name??'—',carrier:carrierDisplay(row.carrier),service:row.service??'—',
  tracking_number:row.tracking_number||(props.warehouseKey==='de-tianyun'?row.xlwms?.oms_tracking_no:'')||'',note:row.note??'',
  recipient_name:row.recipient_name??'—',country:row.country??'—',
  sku:row.items.map(orderSkuLabel).join(' / ')||'—',
  material_full_name:materialText(row),
  quantity:row.items.map(item=>item.quantity).join(' / ')||'—',
  tracking_sync_status:row.source_type==='woocommerce'?trackingLabel(row.tracking_sync_status):'—',
  dispatch_status:props.view==='exceptions'
    ? (row.shipment_status==='shipped' && row.tracking_sync_reason
      ? '已发货 · 请核对官网物流同步；无需重新发货'
      : row.manual_takeover
        ? '已人工接管 · 核对原仓处理结果'
        : row.warehouse_dispatch?.failure_code
          ? warehousePreflightMessage(row.warehouse_dispatch.failure_code)
          : row.warehouse_dispatch?.detail || row.warehouse_dispatch?.label || '请核对实际仓库处理结果')
    : row.warehouse_dispatch?.label??'—',
  oms_order:row.xlwms?.oms_order_no??row.shipout_production?.provider_order_id??'—',
  shipped_at:row.shipped_at??'—',
})))
const overseaRowActions = useGridActions(()=>{
  if(['pending','issued'].includes(props.view))return [
    ...(props.canOperate?[historical('fill_logistics','填写物流'),historical('confirm_shipment','确认发货')]:[]),
    ...(props.canReview?[historical('reopen_review','重新审核')]:[]),
    ...(props.canTrackingSync?[historical('sync_tracking','同步官网物流')]:[]),
  ]
  if(props.view==='exceptions')return [
    ...((props.canResolveException??props.canOperate)?[
      historical('confirm_takeover_ship','点击发货'),
      ...(!isAmazon.value&&props.shipoutProductionOperatorAllowed?[historical('retry_shipout','API 重推')]:[]),
      historical('transfer_unsubmitted','原单改仓'),historical('resolve_exception','解除异常'),
      historical('manual_takeover','人工接管'),
      ...(props.warehouseKey==='us-la'?[historical('transfer_cancelled','核验转美东')]:[]),
    ]:[]),
    ...(props.canOperate?[historical('native_operation','原操作')]:[]),
  ]
  if(props.view==='review')return [
    ...(props.canReview?[historical('approve','通过'),historical('stockout','缺货'),historical('reject','驳回')]:[]),
    ...(props.canOperate?[historical('native_operation','原操作')]:[]),
  ]
  if(props.view==='stockout')return props.canReview?[historical('restock','已到货-可发货')]:[]
  return props.canOperate?[historical('native_operation','原操作')]:[]
})
const overseaGridColumns = computed<ColDef<GridListRow>[]>(()=>[
  gridColumn({colId:'order',field:'order_number',headerName:'订单号',width:194,minWidth:165,
    pinned:'left',lockPinned:true,lockVisible:true,suppressMovable:true,
    cellRenderer:GlobalGridCell,cellRendererParams:{mode:'link',hrefFor:(r:GridListRow)=>String(r.order_url??'')}}),
  gridColumn({colId:'contact',field:'contact_user_name',headerName:'订单联络人',width:145}),
  gridColumn({colId:'line',field:'line',headerName:'#',width:70,sortable:true}),
  gridColumn({colId:'order_date',field:'order_date',headerName:'订单日期',width:128,minWidth:108}),
  gridColumn({colId:'status',field:'workflow_status',headerName:'统一状态',width:182,
    cellRenderer:OrderWorkflowGridCell,cellRendererParams:{workflowStatusOptions:props.workflowStatusOptions??[]}}),
  gridColumn({colId:'route',field:'routing_warehouse_name',headerName:'所属分仓',width:192,
    cellRenderer:OrderWarehouseRouteGridCell,
    cellRendererParams:{warehouseRouteOptions:props.warehouseRouteOptions??[],
      canEditWarehouseRoute:props.canEditWarehouseRoute??false}}),
  gridColumn({colId:'review',field:'review_status',headerName:'审核状态',width:110}),
  gridColumn({colId:'reviewer',field:'reviewer_name',headerName:'审核人',width:100}),
  gridColumn({colId:'reviewed_at',field:'reviewed_at',headerName:'审核时间（北京时间）',width:162}),
  gridColumn({colId:'shipment',field:'shipment_status',headerName:'发货状态',width:114}),
  gridColumn({colId:'warehouse',field:'warehouse_name',headerName:'仓库',
    width:['review','exceptions'].includes(props.view)?156:82,minWidth:['review','exceptions'].includes(props.view)?126:76,
    tooltipField:'warehouse_name',cellStyle:{overflow:'hidden',textOverflow:'ellipsis',whiteSpace:'nowrap'},
    ...(['review','exceptions'].includes(props.view)?{cellRenderer:OverseaReviewWarehouseCell,cellRendererParams:{
      options:props.warehouseOptions,canReview:props.canReview,view:props.view,
      source:(id:number)=>visibleRows.value.find(row=>row.order_id===id),
      busy:(id:number)=>!!inlineSaveBusy[id],
      save:async(id:number,warehouseId:number)=>{const row=visibleRows.value.find(item=>item.order_id===id);if(row)return changeWarehouse(row,warehouseId)},
    }}:{maxWidth:82})}),
  ...(!isAmazon.value&&(props.view==='exceptions'||props.warehouseKey==='us-moreplus'||props.warehouseKey==='us-3sm')?[gridColumn({
    colId:'dispatch',field:'dispatch_status',headerName:'仓库处理状态',width:230,tooltipField:'dispatch_status',
  }),gridColumn({colId:'oms_order',field:'oms_order',headerName:'OMS 单号',width:178})]:[]),
  gridColumn({colId:'carrier',field:'carrier',headerName:'物流商',width:145,
    ...(props.view==='pending'?{cellRenderer:DomesticGridPendingRouteCell,cellRendererParams:{
      source:pendingSource,carrierOptions:props.carrierOptions,canOperate:props.canOperate,
      carrierBusy:(id:number)=>!!inlineSaveBusy[id],saveCarrier:pendingCarrierSave,
    }}:{}),
  }),
  gridColumn({colId:'service',field:'service',headerName:'服务渠道',width:154,
    ...(props.view==='pending'?{cellRenderer:DomesticGridPendingRouteCell,cellRendererParams:{
      source:pendingSource,carrierOptions:props.carrierOptions,canOperate:props.canOperate,
      carrierBusy:(id:number)=>!!inlineSaveBusy[id],saveCarrier:pendingCarrierSave,
    }}:{}),
  }),
  gridColumn({colId:'tracking',field:'tracking_number',headerName:'Tracking',width:208,sortable:true,
    editable:params=>{
      const row=visibleRows.value.find(item=>item.order_id===Number(params.data?.id))
      return Boolean(props.canOperate && row?.review_status==='approved' && row.shipment_status==='pending'
        && !(props.warehouseKey==='de-tianyun' && row.xlwms?.oms_order_no)
        && !inlineSaveBusy[row.order_id])
    },
    singleClickEdit:true,cellEditor:'agTextCellEditor',
    valueFormatter:params=>String(params.value??'').trim()||'—',
    tooltipValueGetter:params=>String(params.value??'').trim()||'点击填写 Tracking',
    onCellValueChanged:event=>{void saveGridTracking(event)},
  }),
  gridColumn({colId:'note',field:'note',headerName:'备注',width:180,tooltipField:'note'}),
  gridColumn({colId:'recipient',field:'recipient_name',headerName:'收件人',width:140}),
  gridColumn({colId:'country',field:'country',headerName:'国家',width:106}),
  gridColumn({colId:'sku',field:'sku',headerName:'SKU',width:260,tooltipField:'sku'}),
  gridColumn({colId:'material_full_name',field:'material_full_name',headerName:'库存表名称',width:300,hide:true,tooltipField:'material_full_name'}),
  gridColumn({colId:'quantity',field:'quantity',headerName:'数量',width:95}),
  gridColumn({colId:'sync',field:'tracking_sync_status',headerName:'官网同步',width:126}),
  gridColumn({colId:'shipped_at',field:'shipped_at',headerName:'发货时间',width:188,sortable:true}),
  gridColumn({colId:'actions',field:'id',headerName:'操作',
    width:['pending','issued'].includes(props.view)||visibleRows.value.some(row=>row.shipout_retry_enabled)?260:194,minWidth:['pending','issued'].includes(props.view)||visibleRows.value.some(row=>row.shipout_retry_enabled)?258:190,maxWidth:['pending','issued'].includes(props.view)||visibleRows.value.some(row=>row.shipout_retry_enabled)?275:203,
    pinned:'right',
    cellRenderer:['pending','issued'].includes(props.view)?DomesticGridPendingCell:DomesticGridActionCell,
    cellRendererParams:{
      ...overseaRowActions.renderer,
      ...(['pending','issued'].includes(props.view)?{
        source:pendingSource,carrierOptions:props.carrierOptions,
        carrierBusy:(id:number)=>!!inlineSaveBusy[id],trackingBusy:(id:number)=>!!inlineSaveBusy[id],
        feedback:pendingFeedback,saveCarrier:pendingCarrierSave,saveTracking:pendingTrackingSave,
        confirmShip:confirmGridPendingShip,
        requiresOutboundReference:()=>false,
        reopenPending:(id:number)=>{const row=visibleRows.value.find(item=>item.order_id===id)
          if(row&&props.canReview&&row.review_status==='approved'&&row.shipment_status==='pending')reopenReview(row)},
        canTrackingSync:props.canTrackingSync,
        syncEligible:(id:number)=>{const row=visibleRows.value.find(item=>item.order_id===id);return !!row&&(eligibleForBatchTracking(row)||recoverySync(row))},
        syncBusy:()=>trackingBusy.value,
        syncTracking:(id:number)=>{const row=visibleRows.value.find(item=>item.order_id===id)
          if(row&&props.canTrackingSync&&(eligibleForBatchTracking(row)||recoverySync(row)))pushTracking([id],true)},
      }:{}),
      view:props.view,canReview:props.canReview,canOperate:props.canOperate,
      canResolveException:props.canResolveException??props.canOperate,
      exceptionBusy:()=>exceptionBusy.value!==null,
      canRetryShipOut:(id:number)=>!!visibleRows.value.find(row=>row.order_id===id && canRetryShipOut(row)),
      retryShipOut:(id:number)=>{const row=visibleRows.value.find(item=>item.order_id===id);if(row)void retryShipOut(row)},
      canConfirmTakeoverShip:(id:number)=>!!visibleRows.value.find(row=>row.order_id===id && row.manual_takeover && row.shipment_status==='pending' && row.review_status==='approved'),
      confirmTakeoverShip:(id:number)=>{const row=visibleRows.value.find(item=>item.order_id===id);if(row)openTakeoverShip(row)},
      canManualTakeover:(id:number)=>!!visibleRows.value.find(row=>row.order_id===id && row.shipment_status==='pending' && !row.manual_takeover && !row.tracking_number),
      canTransferUnsubmitted:(id:number)=>!!visibleRows.value.find(row=>row.order_id===id && canTransferUnsubmitted(row)),
      transferUnsubmitted:(id:number)=>{const row=visibleRows.value.find(item=>item.order_id===id);if(row)openUnsubmittedTransfer(row)},
      canTransferCancelledMorePlus:(id:number)=>!!visibleRows.value.find(row=>row.order_id===id && canTransferCancelledMorePlus(row)),
      transferCancelledMorePlus:(id:number)=>{const row=visibleRows.value.find(item=>item.order_id===id);if(row)void transferCancelledMorePlus(row)},
      manualTakeover:(id:number)=>{const row=visibleRows.value.find(item=>item.order_id===id);if(row)void takeOverWarehouseException(row)},
      resolveException:(r:GridListRow)=>{const row=visibleRows.value.find(item=>item.order_id===Number(r.id));if(row)void resolveWarehouseException(row)},
      get busy(){return reviewBusy.value},
      native:(r:GridListRow)=>openGridOperation(Number(r.id)),
      approve:(r:GridListRow)=>{const source=visibleRows.value.find(row=>row.order_id===Number(r.id));if(source)reviewAction(source,'approve')},
      stockout:(r:GridListRow)=>{const source=visibleRows.value.find(row=>row.order_id===Number(r.id));if(source)reviewAction(source,'stockout')},
      restock:(r:GridListRow)=>{const source=visibleRows.value.find(row=>row.order_id===Number(r.id));if(source)reviewAction(source,'restock')},
      reopen:(r:GridListRow)=>{const source=visibleRows.value.find(row=>row.order_id===Number(r.id));if(source)reopenReview(source)},
      reject:(r:GridListRow,reason:string)=>{const source=visibleRows.value.find(row=>row.order_id===Number(r.id));if(source)rejectGrid(source,reason)},
    },
  }),
])
const onGridSelection = (rows:GridListRow[]) => {
  const ids=new Set(rows.map(row=>Number(row.id)).filter(id=>Number.isSafeInteger(id)&&id>0))
  returnAllocationSelection.value=['review','stockout','pending'].includes(props.view)
    ?visibleRows.value.filter(row=>ids.has(row.order_id)).map(row=>row.order_id):[]
  exportSelection.value=!isAmazon.value&&props.view==='pending'
    ?visibleRows.value.filter(row=>ids.has(row.order_id)).map(row=>row.order_id):[]
  bulkShipSelection.value=bulkShipPreviewScope.value
    ?visibleRows.value.filter(row=>ids.has(row.order_id)&&row.shipment_status==='pending'&&!isAmazonRow(row)).map(row=>row.order_id):[]
  archiveSelection.value=props.canArchive
    ?visibleRows.value.filter(row=>ids.has(row.order_id)).map(row=>row.order_id):[]
  if(props.canReview && ['review','stockout'].includes(props.view)){
    reviewSelection.value=visibleRows.value.filter(row=>ids.has(row.order_id) && row.shipment_status==='pending'
      && (props.view==='review'?row.review_status==='pending':row.review_status==='stockout')).map(row=>row.order_id)
  }else if(showShipoutSelection.value){
    if(isCaBatch.value || isNyBatch.value || isDeTianyunBatch.value){
      const pageIds=new Set(visibleRows.value.map(row=>row.order_id))
      shipoutBatchSelection.value=[...new Set([...shipoutBatchSelection.value.filter(id=>!pageIds.has(id)),...visibleRows.value.filter(row=>ids.has(row.order_id)&&row.review_status==='approved'&&row.shipment_status==='pending').map(row=>row.order_id)])]
      shipoutBatchPreview.value=null
      return
    }
    shipoutBatchSelection.value=visibleRows.value.filter(row=>ids.has(row.order_id)
      && row.shipment_status==='pending' && (props.view==='exceptions'?row.review_status==='approved':(!row.shipout_production?.attempted || row.retry_released))).map(row=>row.order_id)
  }else if(props.canTrackingSync){
    trackingSelection.value=visibleRows.value.filter(row=>ids.has(row.order_id)
      && eligibleForBatchTracking(row)).map(row=>row.order_id)
  }
}
const compactPages = computed<(number|string)[]>(() => {
  const last = props.rows.last_page || 1
  if (last <= 7) return Array.from({ length:last }, (_, index) => index + 1)
  const pages = new Set<number>([1, last])
  for (let page = props.rows.current_page - 2; page <= props.rows.current_page + 2; page++) {
    if (page > 1 && page < last) pages.add(page)
  }
  const ordered = [...pages].sort((a,b) => a-b)
  const result:(number|string)[] = []
  ordered.forEach((page, index) => {
    const previous = ordered[index - 1]
    if (index > 0 && previous !== undefined && page - previous > 1) result.push(`ellipsis-${previous}-${page}`)
    result.push(page)
  })
  return result
})
</script>

<template>
  <Head v-if="!inPilotHost" :title="`${pageTitle} · BYL ERP`" />
  <PageLayout title="物流" :breadcrumbs="['BYL ERP','物流','海外仓发货', warehouse?.label ?? '全部海外仓']">
    <section class="oversea-page">
      <div class="oversea-workbench">
        <aside class="warehouse-rail" aria-label="海外仓切换" data-testid="oversea-compact-warehouse-rail">
          <p class="warehouse-rail-title">海外仓</p>
          <button type="button" class="warehouse-link" title="全部海外仓" :aria-label="'切换仓库：全部海外仓'" :class="{ active: warehouseKey === 'all' }" @click="switchWarehouse('/logistics/oversea')">全部海外仓</button>
          <button v-for="option in warehouseOptions" :key="option.key" type="button" class="warehouse-link" :title="option.label" :aria-label="'切换仓库：'+option.label" :class="{ active: warehouseKey === option.key }" @click="switchWarehouse(option.url)">{{ option.label }}</button>
        </aside>
        <main class="oversea-main">
      <header class="oversea-heading">
        <div><h1>{{ pageTitle }}</h1><p v-if="isAmazon" data-testid="amazon-manual-flow">人工在亚马逊后台下单并核实实际发货，选择物流商和服务渠道，暂存真实 Tracking 后逐单确认发货。ERP 不推送仓库订单、不管理亚马逊库存。</p><p v-else-if="!gridEnabled && warehouseKey === 'us-3sm'">审核通过后，下载订单文件，在世迈 OMS 人工导入。重复导入前先检查当前草稿箱，避免重复下单。</p><p v-else-if="!gridEnabled">审核 Vita 分仓结果；通过后进入真实下单，驳回则退回运营重新分配。</p><p v-if="!gridEnabled && warehouseKey === 'us-moreplus'" class="xlwms-channel-hint">ShipOut 自动渠道和指定渠道需核对仓库最终物流商，不能假定 USPS Priority。</p></div>
        <div class="oversea-file-actions"><a v-if="billingManagerEntry" class="file-button file-link" href="/accounting/billing-manager">海外仓月度账单</a>
          <button type="button" class="file-button" data-testid="oversea-global-grid-toggle" @click="toggleGrid">{{gridEnabled?'返回原表':'切换新版表'}}</button>
          <button v-if="(shipoutProductionBatchUi && warehouseKey==='us-moreplus') || (isNyBatch && ['pending','exceptions'].includes(view)) || (isCaBatch && view==='pending')" type="button"
            class="file-button primary" :disabled="shipoutBatchBusy || (!isCaBatch && Boolean(shipoutBatchStatus && ['queued','running','awaiting_oms','paused'].includes(shipoutBatchStatus.status)))"
            @click="shipoutBatchCheck()">{{view==='exceptions'?'再次推送仓库':'一键推送仓库'}}</button>
          <button v-if="isDeTianyunBatch && ['pending','exceptions'].includes(view)" type="button"
            class="file-button primary" data-testid="de-tianyun-selected-push"
            :disabled="shipoutBatchBusy || Boolean(shipoutBatchStatus && ['queued','running','paused'].includes(shipoutBatchStatus.status))"
            @click="shipoutBatchCheck()">{{view==='exceptions'?'再次推送仓库':'一键推送仓库'}}{{shipoutBatchSelection.length?' '+shipoutBatchSelection.length+' 单':''}}</button>
          <a v-if="warehousePortal" class="file-button file-link warehouse-portal-link"
            :href="warehousePortal.href" target="_blank" rel="noopener noreferrer">
            {{ warehousePortal.label }} <span aria-hidden="true">↗</span>
          </a>
          <template v-if="warehouse && !isAmazon && view === 'pending'">
          <button v-if="warehouseKey === 'us-3sm' && canOperate" type="button" class="file-button" :disabled="refreshBusy" @click="refreshOmsStatuses">{{refreshBusy?'查询中…':'刷新仓库状态'}}</button>
          <a v-if="warehouseKey === 'us-3sm'" class="file-button file-link" href="https://oms.xlwms.com/warehouse/packet" target="_blank" rel="noopener noreferrer">查看仓库草稿箱</a>
          <a @click.prevent="exportOverseasWithStockAdvisory" v-if="gridEnabled && exportSelection.length" class="file-button file-link"
            :href="`${basePath}/export?${selectedExportQuery}`" data-testid="download-oversea-selected">⇩ 下载已选 {{ exportSelection.length }} 单</a>
          <a @click.prevent="exportOverseasWithStockAdvisory" v-if="warehouseKey==='us-3sm' && canOperate" class="file-button file-link"
            :href="`${basePath}/export`">⇩ 批量下载订单文件</a>
          <a @click.prevent="exportOverseasWithStockAdvisory" v-else class="file-button file-link" :href="`${basePath}/export`">⇩ 下载仓库下单表</a>
          <input ref="trackingFileInput" class="hidden-file" type="file" accept=".xlsx,.csv,.txt" @change="previewTrackingFile" />
          <button v-if="canOperate && canUploadTrackingFile" type="button" class="file-button primary" @click="chooseTrackingFile">⇧ 上传物流回传表</button>
          </template>
        </div>
      </header>
      <section v-if="(shipoutProductionBatchUi && warehouseKey==='us-moreplus' || isDeTianyunBatch || isNyBatch || isCaBatch)
        && (shipoutBatchPreview || shipoutBatchStatus || (isCaBatch && caBatchExcluded.length) || shipoutBatchError || (isCaBatch?caBatchPaused:isNyBatch?nyBatchPaused:shipoutProductionBatchPaused))"
        class="xlwms-batch-result" role="status" data-testid="oversea-provider-batch-feedback">
        <small v-if="!isCaBatch && !isNyBatch && shipoutProductionBatchPaused" class="xlwms-error" role="alert">当前批量推送已安全暂停：仓库重复判定原因待核对。管理员可查看预览与历史结果，但不可提交新订单。</small>
        <small v-if="isNyBatch && nyBatchPaused" class="xlwms-error">美东仓只读预检已开放，正式批量推送尚未启用。</small>
        <small v-if="isCaBatch && caBatchPaused" class="xlwms-error">加拿大仓正式批量推送尚未启用。</small>
        <strong v-if="shipoutBatchPreview">
          {{isCaBatch ? (shipoutBatchPreview.dry_run?'加拿大仓 Dev 模拟预览':'加拿大仓推送预检') : isNyBatch ? '美东纽约仓推送预检' : isDeTianyunBatch
            ? (deTianyunIsSimulation?'德国天运 Dev 模拟预览（不会创建 OMS 订单）'
              :deTianyunBatchLiveEnabled?'德国天运真实推送预检':'德国天运 Production 只读预检（推送未启用）')
            :shipoutBatchPreview.dry_run?'Dev 模拟预览（不连接真实 OMS）':'MorePlus 真实推送预览'}}
          · {{shipoutBatchPreview.scope==='selected'?'手动选择':'全部待发货'}}
          扫描 {{shipoutBatchPreview.scan_count??shipoutBatchPreview.count}} 单
          · 人工缺货分类 {{shipoutBatchPreview.stockout_count??0}} 单 · 供应商库存提示 {{(shipoutBatchPreview.items??[]).filter(i=>i.ready&&i.stock_details?.length).length}} 单
          · 待逐单校验 {{shipoutBatchPreview.count}} 单
          · 排除 {{shipoutBatchPreview.excluded_count??0}} 单
          <span v-if="shipoutBatchPreview.overflow">（超过单批 200 单限制，请分批处理）</span>
        </strong>
        <small v-if="shipoutBatchPreview" class="xlwms-note">{{isDeTianyunBatch?'按选择范围预检德国仓订单；不匹配 SKU 和未核实渠道仍阻断；库存不足或未核实仅提示。':'库存不足或未核实仅提示，可人工确认继续推送；未审核、历史已提交及重复风险仍阻断。'}}</small>
        <div v-if="shipoutBatchPreview?.items?.length" class="shipout-batch-results" data-testid="de-batch-preflight-results">
          <span v-for="item in shipoutBatchPreview.items" :key="item.order_id">
            {{item.order_no}} · {{item.ready?((isNyBatch||isCaBatch)?'预检通过':deTianyunIsSimulation?'可模拟':deTianyunBatchLiveEnabled?'可推送':'预检通过'):(isCaBatch?'未提交 · 单独处理':'阻断')}}
            <small v-if="item.blockers.length">（{{item.blockers.map(warehousePreflightMessage).join('；')}}）</small>

            <small v-if="item.stock_details?.length" class="xlwms-error">库存提示（不阻断）：{{item.stock_details.map(d=>d.sku+' 需'+d.required+'件 / 可用'+(d.available??'未核实')).join('；')}}</small>
            <button v-if="isCaBatch && !item.ready && canOperate && view==='pending'" type="button" class="file-button"
              :disabled="shipoutBatchBusy" @click="shipoutBatchCheck([item.order_id])">单独重新预检</button>
          </span>
        </div>
        <button v-if="shipoutBatchPreview && shipoutBatchPreview.count>0 && !shipoutBatchPreview.overflow"
          type="button" class="file-button primary" :disabled="shipoutBatchBusy || (isCaBatch?(caBatchPaused||!canOperate):isNyBatch?nyBatchPaused:shipoutProductionBatchPaused) || (isDeTianyunBatch && !deTianyunIsSimulation && !deTianyunBatchLiveEnabled)" @click="shipoutBatchStart">
          {{isDeTianyunBatch && !deTianyunIsSimulation && !deTianyunBatchLiveEnabled?'真实推送尚未启用'
            :shipoutBatchPreview.dry_run?'确认运行 Dev 模拟':'确认继续推送 '+shipoutBatchPreview.count+' 单'}}
        </button>
        <strong v-if="shipoutBatchStatus">
          {{isCaBatch?(shipoutBatchStatus.dry_run?'加拿大仓 Dev 模拟批次':'加拿大仓推送批次'):isNyBatch?(shipoutBatchStatus.dry_run?'美东纽约仓 Dev 模拟批次':'美东纽约仓推送批次'):isDeTianyunBatch?(shipoutBatchStatus.dry_run?'德国天运 Dev 模拟批次':'德国天运真实推送批次'):shipoutBatchStatus.dry_run?'Dev 模拟批次':'MorePlus 推送批次'}} ·
          已核实 {{shipoutBatchStatus.processed}} / {{shipoutBatchStatus.total}} · {{isCaBatch && shipoutBatchStatus.status==='completed'?'本批次处理完成':shipoutBatchState(shipoutBatchStatus.status)}}
        </strong>
        <div v-if="shipoutBatchStatus" class="shipout-batch-results">
          <span v-for="item in shipoutBatchStatus.items" :key="item.order_id">
            {{item.order_no}} · {{shipoutBatchLabel(item.status)}}
            <small v-if="item.result_code">（{{item.result_message || shipoutBatchReason(item.result_code)}} · {{item.result_code}}）</small>
            <small v-if="isCaBatch && item.stock_details?.length">当前库存：{{item.stock_details.map(d=>d.sku+' 需'+d.required+'件 / 可用'+(d.available??'未核实')).join('；')}}</small>
          </span>
        </div>
        <div v-if="isCaBatch && caBatchExcluded.length" class="shipout-batch-results" data-testid="ca-batch-excluded-results">
          <strong>已单独隔离 {{caBatchExcluded.length}} 单，{{shipoutBatchStatus?.total ? "其他正常订单独立处理" : "本次无其他可推送订单"}}</strong>
          <span v-for="item in caBatchExcluded" :key="item.order_id">
            {{item.order_no}} · 未提交
            <small>（{{item.blockers.map(warehousePreflightMessage).join('；')}}）</small>
            <small v-if="item.stock_details?.length">{{item.stock_details.map(d=>d.sku+' 需'+d.required+'件 / 可用'+(d.available??'未核实')).join('；')}}</small>
            <button v-if="canOperate && view==='pending'" type="button" class="file-button" :disabled="shipoutBatchBusy"
              @click="shipoutBatchCheck([item.order_id])">单独重新预检</button>
          </span>
        </div>
        <small v-if="shipoutBatchError" class="xlwms-error" role="alert">{{shipoutBatchError}}</small>
        <small>{{isCaBatch?'异常订单单独隔离，不影响其他正常订单。修正后可单独重新预检；已有仓库单或结果不确定时禁止重复提交。':isNyBatch?'逐单查重；库存仅提示，仓库决定接单；不确定结果禁止重发。物流单号由现有五分钟任务自动查询。':isDeTianyunBatch?(deTianyunIsSimulation?'本轮仅模拟逐单预检，无仓库 API 调用、无 Tracking 或 ERP 发货写入。':'逐单查重；库存仅提示，仓库决定接单；不确定结果禁止重发。'):'自动逐单执行；订单接单不代表出库，不同步 Tracking。不确定结果绝不自动重试。'}}</small>
      </section>
      <div v-if="warehouseKey === 'us-3sm' && (batchResult || batchError)" class="xlwms-batch-result" role="status">
        <strong v-if="batchResult">本次处理 {{ batchResult.count }} 单 · 新建 {{batchResult.summary?.created??0}} · 已存在 {{batchResult.summary?.existing??0}} · 阻断 {{batchResult.summary?.blocked??0}} · 待核实 {{batchResult.summary?.uncertain??0}}</strong>
        <small v-if="batchResult?.blocked_reason">正式建单权限关闭，本次没有发出任何新订单</small>
        <span v-if="batchResult" v-for="item in batchResult.results" :key="item.order_id">订单 {{ item.order_id }} · {{ batchCodeText[item.code] || item.code }}<small v-if="item.reason">（{{ item.reason }}）</small></span>
        <span v-if="batchError" class="xlwms-error">{{ batchError }}</span>
      </div>
      <div v-if="!gridEnabled && warehouse && !isAmazon && view === 'pending'" class="oversea-file-flow">
        <template v-if="warehouseKey==='us-3sm'"><span>① 审核订单</span><b>→</b><span>② 下载订单文件</span><b>→</b><span>③ OMS 人工导入草稿</span><b>→</b><span>④ 仓库上传真实面单并发货</span></template>
        <template v-else><span>① 审核通过</span><b>→</b><span>② 下载 USPS 草稿导入表</span><b>→</b><span>③ OMS 草稿－待提交</span><b>→</b><span>④ 人工上传真实面单并提交</span><b>→</b><span>⑤ 仓库 Tracking 回写 ERP</span></template>
        <small v-if="warehouseKey!=='us-3sm'">{{ trackingFileHint }}</small>
      </div>

      <section v-if="warehouse && !isAmazon && view === 'pending' && trackingImportPreview" class="tracking-preview">
        <div class="tracking-preview-head">
          <div>
            <strong>单号表预览</strong>
            <span>可应用 {{ trackingImportPreview.apply_count }} · 重复跳过 {{ trackingImportPreview.noop_count }} · 阻断 {{ trackingImportPreview.blocked_count }}<template v-if="trackingImportPreview.risk_count"> · 风险待确认 {{ trackingImportPreview.risk_count }}</template></span>
          </div>
          <button type="button" v-if="canOperate" class="file-button primary" :disabled="trackingImportPreview.apply_count === 0 || trackingApplyBusy" @click="applyTrackingPreview">确认导入并标记已发货</button>
        </div>
        <p class="tracking-hint">Tracking 是发货事实主键。仓库状态如“处理中 / Pending”不会阻止发货；有可靠发货时间则沿用，没有则以本次确认时间记为 shipped_at。本次仅登记可应用订单；阻断项保留原状态，核对后重新上传，不影响其他订单。</p>
        <div class="tracking-preview-table-wrap">
          <table class="tracking-preview-table">
            <thead><tr><th>行</th><th>订单号</th><th>Tracking</th><th>物流商</th><th>仓库服务</th><th>仓库状态</th><th>发货时间</th><th>结果</th><th>说明</th></tr></thead>
            <tbody><tr v-for="row in trackingPreviewRows" :key="`${row.row}-${row.order_number}`"><td>{{ row.row }}</td><td>{{ row.order_number }}</td><td>{{ row.tracking_number }}</td><td>{{ carrierDisplay(row.carrier) }}</td><td>{{ row.provider_service ?? '—' }}</td><td>{{ row.provider_status ?? '—' }}</td><td>{{ row.shipped_at }} <small>{{ row.shipped_time_source === 'provider' ? '仓库时间' : 'ERP确认时间' }}</small></td><td><span class="tracking-status" :class="row.status">{{ trackingStatusText(row.status) }}</span></td><td>{{ row.message || '—' }}</td></tr></tbody>
          </table>
        </div>
        <small v-if="trackingImportPreview.rows.length > trackingPreviewRows.length">仅展示前 {{ trackingPreviewRows.length }} 行；应用时仍会校验整份文件。</small>
      </section>

      <nav class="oversea-tabs" aria-label="海外仓状态视图">
        <button v-for="([key,label]) in viewTabs" :key="key" type="button" class="oversea-tab" :class="{ active:view === key }" @click="switchView(key)">
          {{ label }} <span>{{ liveViewCounts[key] ?? 0 }}</span>
        </button>
      </nav>

      <div v-if="showShipoutSelection && shipoutBatchSelection.length" class="tracking-selection-bar">
        已勾选 {{ shipoutBatchSelection.length }} 单（跨页保留）
        <button type="button" class="file-button primary" :disabled="shipoutBatchBusy || (isDeTianyunBatch && Boolean(shipoutBatchStatus && ['queued','running','paused'].includes(shipoutBatchStatus.status)))" @click="shipoutBatchCheck()">{{isDeTianyunBatch?(deTianyunBatchLiveEnabled||deTianyunIsSimulation?'预检并推送所选订单':'只读预检所选订单'):'仅推送所选订单'}}</button>
        <button type="button" class="file-button" @click="shipoutBatchSelection=[];shipoutBatchPreview=null">清空勾选</button>
      </div>
      <div v-if="canTrackingSync && trackingSelection.length" class="tracking-selection-bar">
        已选 {{ trackingSelection.length }} 项
        <button type="button" class="file-button primary" :disabled="trackingBusy" @click="pushTracking(trackingSelection)">批量同步官网物流</button>
        <button type="button" class="file-button" @click="trackingSelection=[]">清除选择</button>
      </div>
      <div v-if="trackingFeedback" class="tracking-action-feedback" role="status">{{ trackingFeedback }}</div>
      <div v-if="gridReviewError" class="tracking-action-feedback" role="alert">{{gridReviewError}}</div>
        <div v-if="transferForm" class="oversea-archive-overlay" role="presentation">
          <div class="oversea-archive-dialog" role="dialog" aria-modal="true" aria-label="原履约改仓">
            <h2>原履约改仓 · {{transferForm.row.erp_order_id}}</h2>
            <p>原仓未实际建单时保留原子单和全部历史。费用审核按现有规则执行，不直接推仓。</p>
            <label>目标仓库
              <select v-model="transferForm.warehouseId" aria-label="目标仓库">
                <option :value="null">请选择目标仓</option>
                <option v-for="w in (manualTransferWarehouses??warehouseOptions.map(o=>({id:o.id,code:o.code,name:o.label}))).filter(w=>w.id!==transferForm?.row.warehouse_id)" :key="w.id" :value="w.id">{{w.name}}</option>
              </select>
            </label>
            <label>改仓原因<input v-model="transferForm.note" aria-label="改仓原因" class="tracking-input" maxlength="1000"/></label>
            <label v-if="transferForm.row.fulfillment_parent_id!=null"><input v-model="transferForm.confirmed" type="checkbox"/> 已核对原仓未创建或人工下发订单</label>
            <div class="oversea-archive-dialog-actions">
              <button type="button" :disabled="exceptionBusy!==null" @click="transferForm=null">取消</button>
              <button type="button" class="confirm" :disabled="exceptionBusy!==null||(transferForm.row.fulfillment_parent_id!=null&&!transferForm.confirmed)||!transferForm.warehouseId||!transferForm.note.trim()" @click="submitUnsubmittedTransfer">提交改仓</button>
            </div>
          </div>
        </div>
      <div v-if="gridEnabled" class="oversea-grid-main" data-testid="oversea-global-grid-workbench">
        <GlobalGrid :action-definitions="overseaRowActions.definitions.value" @action-choices-change="overseaRowActions.setChoices" :order-fields="orderFields" :key="'oversea-grid-'+warehouseKey+'-'+view"
          :namespace="overseaGridNamespace"
          :column-settings-version="2" :field-groups="{'订单信息':['order','contact','line','order_date','status','route','review','reviewer','reviewed_at'],'仓库与发货':['warehouse','shipment','dispatch','oms_order','carrier','service','tracking','shipped_at','sync'],'商品信息':['sku','material_full_name','quantity'],'收件信息':['recipient','country'],'备注与操作':['note','actions']}"
          :title="pageTitle" :columns="overseaGridColumns" :rows="overseaGridRows"
          :required-column-ids="['order','status','route']" :page="rows" row-identity-key="id"
          :search="gridSearch??''" :sort="gridSort??undefined"
          :filter-columns="[]" :filter-values="gridFilters??{}"
          :cell-text-selection="view==='pending'"
          :enable-selection="Boolean(view==='pending' || (canReview && ['review','stockout'].includes(view)) || canArchive || bulkShipPreviewScope || canTrackingSync || showShipoutSelection)"
          :selected-order-ids="canArchive ? [...new Set([...archiveSelection,...(showShipoutSelection ? shipoutBatchSelection.filter(id=>visibleRows.some(row=>row.order_id===id)) : [])])] : showShipoutSelection && (isCaBatch || isNyBatch || isDeTianyunBatch || view==='exceptions') ? shipoutBatchSelection : (canReview && ['review','stockout','pending'].includes(view))?returnAllocationSelection:view==='pending'?exportSelection:bulkShipPreviewScope?bulkShipSelection:showShipoutSelection?shipoutBatchSelection:trackingSelection"
          search-placeholder="搜索全部订单号 / Tracking / 收件人 / SKU..."
          @search-change="searchGrid" @sort-change="sortGrid"
          @selection-change="onGridSelection" @page-change="gridNavigate({page:$event})"
          @page-size-change="($event!=='all')&&gridNavigate({per_page:$event,page:1})">
          <template #actions>
            <div class="oversea-grid-filter-wrap" @keydown.esc.stop="showGridFilters=false">
              <button type="button" class="oversea-grid-filter-trigger" data-testid="oversea-grid-filter-trigger"
                :aria-expanded="showGridFilters" @click="showGridFilters=!showGridFilters">
                筛选<span v-if="activeFilterCount" class="oversea-filter-count">{{activeFilterCount}}</span>
              </button>
              <div v-if="showGridFilters" class="oversea-grid-filter-panel" role="group" aria-label="海外仓筛选条件" data-testid="oversea-grid-filter-panel">
                <label>物流商
                  <input v-model="gridCarrierDraft" aria-label="筛选物流商" placeholder="例如 USPS" maxlength="80" @keydown.enter.prevent="applyGridFilters" />
                </label>
                <label>Tracking
                  <input v-model="gridTrackingDraft" aria-label="筛选 Tracking" placeholder="追踪单号包含…" maxlength="100" @keydown.enter.prevent="applyGridFilters" />
                </label>
                <label>订单联络人
                  <input v-model="gridContactDraft" aria-label="筛选订单联络人" placeholder="负责人姓名包含…" maxlength="80" @keydown.enter.prevent="applyGridFilters" />
                </label>
                <div class="oversea-filter-panel-buttons">
                  <button type="button" @click="clearGridFilters">清空筛选</button>
                  <button type="button" class="oversea-filter-apply" @click="applyGridFilters">应用筛选</button>
                </div>
              </div>
            </div>
          </template>
          <template #footer-left>
            <GridBatchFooterControls :selected-count="canArchive?archiveSelection.length:(canReview && ['review','stockout','pending'].includes(view))?returnAllocationSelection.length:bulkShipPreviewScope?bulkShipSelectedCount:reviewSelection.length"
              :options="reviewBulkOptions" :busy="bulkBusy || bulkShipBusy" @apply="applyReviewBulk" />
          </template>
        </GlobalGrid>
        <div v-if="bulkShipPreview || bulkShipReport || bulkShipMessage" class="oversea-archive-overlay"
          data-testid="oversea-bulk-ship-modal" role="presentation">
          <section class="oversea-archive-dialog oversea-bulk-ship-dialog" role="dialog"
            aria-modal="true" aria-label="海外仓批量确认发货">
            <h2>批量确认发货 · 逐单校验</h2>
            <template v-if="bulkShipPreview">
              <p>已选 {{ bulkShipPreview.total }} 单 ·
                <strong>可确认 {{ bulkShipPreview.eligible_count }} 单</strong> ·
                阻断 {{ bulkShipPreview.blocked_count }} 单</p>
              <p>{{ bulkShipPreview.warning }} 本操作只确认 ERP 发货，不重新向仓库推单。官网由同步模块处理。</p>
              <div class="oversea-bulk-ship-rows">
                <div v-for="item in bulkShipPreview.results" :key="item.order_id" class="oversea-bulk-ship-row">
                  <strong>{{ item.order_no }}</strong><span>{{ item.warehouse||'未知仓库' }}</span>
                  <span :class="item.eligible?'bulk-shippable':'bulk-ship-blocked'">{{ item.eligible?'可确认':'阻断' }}</span>
                  <span>{{ item.eligible ? item.tracking_number : item.message }}</span>
                </div>
              </div>
              <label class="oversea-bulk-ship-ack"><input v-model="bulkShipAcknowledged" type="checkbox" />
                我确认所选订单已真实发货，Tracking 属实。由 ERP 自动同步官网。
              </label>
              <div class="oversea-archive-dialog-actions">
                <button type="button" :disabled="bulkShipBusy" @click="closeBulkShip">取消</button>
                <button type="button" class="confirm" :disabled="bulkShipBusy || !bulkShipAcknowledged || !bulkShipPreview.eligible_count"
                  @click="confirmBulkShip">{{bulkShipBusy?'正在逐单确认…':'确认发货 '+bulkShipPreview.eligible_count+' 单'}}</button>
              </div>
            </template>
            <template v-else-if="bulkShipReport">
              <p>ERP 已确认发货 {{bulkShipReport.success_count}} 单；未完成 {{bulkShipReport.failed_count}} 单。没有自动重试。</p>
              <div class="oversea-bulk-ship-rows">
                <div v-for="item in bulkShipReport.results" :key="item.order_id" class="oversea-bulk-ship-row">
                  <strong>{{item.order_no}}</strong><span>{{item.warehouse||'未知'}}</span>
                  <span :class="item.ok?'bulk-shippable':'bulk-ship-blocked'">{{item.ok?'成功':'未完成'}}</span>
                  <span>{{item.message}}</span>
                </div>
              </div>
              <div class="oversea-archive-dialog-actions">
                <button type="button" @click="closeBulkShip">关闭结果</button>
              </div>
            </template>
            <template v-else>
              <p role="alert">{{bulkShipMessage}}</p>
              <div class="oversea-archive-dialog-actions"><button type="button" @click="closeBulkShip">关闭并核对订单</button></div>
            </template>
          </section>
        </div>
        <div v-if="takeoverShip" class="oversea-archive-overlay" role="presentation">
          <div class="oversea-archive-dialog" role="dialog" aria-modal="true" aria-label="人工确认真实出库">
            <h2>人工确认真实出库 · {{takeoverShip.row.erp_order_id}}</h2>
            <p>{{takeoverShip.row.carrier}} / {{takeoverShip.row.service}}。请核对仓库实际出库，历史 OMS 仍保留。</p>
            <label>真实物流单号<input v-model="takeoverShip.tracking" class="tracking-input" maxlength="128" /></label>
            <label>仓库出库凭证<input v-model="takeoverShip.reference" class="tracking-input" maxlength="90" /></label>
            <label><input v-model="takeoverShip.confirmed" type="checkbox" /> 已核实真实出库，未重复下单或发货</label>
            <div class="oversea-archive-dialog-actions takeover-ship-actions">
              <button type="button" :disabled="exceptionBusy!==null" @click="takeoverShip=null">取消</button>
              <button type="button" class="confirm" :disabled="exceptionBusy!==null||!takeoverShip.confirmed||!takeoverShip.tracking.trim()||!takeoverShip.reference.trim()" @click="submitTakeoverShip">确认发货</button>
            </div>
          </div>
        </div>
        <div v-if="activeOperationId!==null" class="native-operation-heading">
          <strong>当前订单操作 · 完整原有业务功能</strong>
          <button type="button" class="file-button" @click="activeOperationId=null">收起订单操作</button>
        </div>
      </div>
      <div v-if="!gridEnabled || activeOperationId!==null" class="oversea-table-wrap oversea-native-workflow">
        <table class="oversea-table">
          <thead><tr>
            <th v-if="!gridEnabled && canArchive">归档选择</th>
            <th v-if="canTrackingSync || showShipoutSelection">
              <label v-if="showShipoutSelection" class="shipout-select-all">
                <input type="checkbox" aria-label="选择当前页待发货订单"
                  :checked="shipoutPageAllSelected" @change="selectShipoutPage(($event.target as HTMLInputElement).checked)" />选择
              </label>
              <template v-else>选择</template>
            </th>
            <th class="decision-col sticky-decision">审核</th>
            <th v-if="warehouseKey === 'us-3sm'" class="xlwms-header">世迈仓 · 人工下单</th>
            <th v-if="warehouseKey === 'de-tianyun' && isDeTianyunBatch" class="xlwms-header">德国天运 · Dev 推送</th>
            <th v-if="warehouseKey === 'us-moreplus'" class="xlwms-header">MorePlus ShipOut · API / 物流</th>
            <th v-for="column in grid.visibleColumns" :key="column.key" :class="{ 'line-col':column.key === 'line' }">{{ column.label }}</th>
            <th>官网同步</th><th v-if="canTrackingSync">操作</th><th v-if="view==='exceptions' && (canResolveException??canOperate)">操作</th>
            <ColumnSettingsHeader :columns="grid.columns" :sync-state="grid.syncState" @toggle="grid.toggle" @start-drag="grid.startDrag" @drop="grid.drop" @reset="grid.reset" />
          </tr></thead>
          <tbody>
            <tr v-for="row in nativeOperationRows" :key="row.order_id">
              <td v-if="!gridEnabled && canArchive"><input type="checkbox" :aria-label="'选择归档 '+(row.erp_order_id??row.order_id)" :checked="archiveSelection.includes(row.order_id)" @change="selectLegacyArchive(row.order_id, ($event.target as HTMLInputElement).checked)" /></td>
              <td v-if="canTrackingSync || showShipoutSelection">
                <input v-if="showShipoutSelection && row.shipment_status==='pending'" type="checkbox"
                  :aria-label="'选择推送 '+(row.erp_order_id??row.order_id)"
                  :checked="shipoutBatchSelection.includes(row.order_id)"
                  @change="selectShipout(row.order_id, ($event.target as HTMLInputElement).checked)" />
                <input v-else-if="canTrackingSync && eligibleForBatchTracking(row)" type="checkbox"
                  :aria-label="'选择同步 '+(row.erp_order_id??row.order_id)" :checked="trackingSelection.includes(row.order_id)"
                  @change="chooseTracking(row.order_id, ($event.target as HTMLInputElement).checked)" />
              </td>
              <td class="decision-cell sticky-decision">
                <template v-if="canReview && view === 'review'">
                  <button type="button" class="decision approve" @mousedown.prevent @click="approve(row)">通过</button>
                  <button type="button" class="decision stockout" @mousedown.prevent @click="reviewAction(row,'stockout')">缺货</button>
                  <button type="button" class="decision reject" title="如需驳回，请先填写备注原因" @mousedown.prevent @click="reject(row)">驳回</button>
                </template>
                <template v-else-if="canReview && view === 'stockout' && row.review_status==='stockout'">
                  <button type="button" class="decision approve" @click="reviewAction(row,'restock')">已到货-可发货</button>
                </template>
                <div v-else-if="row.review_status === 'approved'" class="decision-approved"><span class="decision-state approved">已通过</span><button v-if="canOperate" type="button" class="reopen-review" @click="reopenReview(row)">重新审核</button></div>
                <span v-else class="decision-state">{{row.review_status==='stockout'?'缺货':'待审核'}}</span>
              </td>
              <td v-if="warehouseKey === 'us-3sm'" class="xlwms-cell">
                <div class="xlwms-inline" :data-oms-order-id="row.order_id">
                  <template v-if="canOperate && row.review_status === 'approved' && view==='pending'">
                    <strong class="xlwms-state">人工导入 OMS</strong>
                    <a class="xlwms-action primary xlwms-manual-download" :href="manualOrderDownload(row)"
                      >{{manualDownloadText(row)}}</a>
                    <small class="xlwms-note">导入前先查看当前草稿箱；已有同一订单就不要重复导入。</small>
                    <small class="xlwms-note">文件使用 USPS 上传面单渠道，仓库人员后续上传真实面单。</small>
                  </template>
                  <span v-else class="xlwms-note">{{row.review_status !== 'approved' ? '审核通过后可下载' : view==='issued'?'已下发 · 等待真实 Tracking，禁止重新导入 OMS':'请联系物流主管'}}</span>
                  <details v-if="hasOmsHistory(row)" class="xlwms-history">
                    <summary>查看历史仓库记录</summary>
                    <small v-if="omsRow(row)?.oms_order_no">历史 OMS 单号：{{omsRow(row)?.oms_order_no}} · {{omsLabel(row)}}</small>
                    <small v-if="row.web_draft?.oms_order_no">曾自动创建的 OMS 单号：{{row.web_draft.oms_order_no}}</small>
                    <button v-if="omsRow(row)?.oms_order_no" type="button" class="xlwms-action" :disabled="omsBusy[row.order_id]"
                      @click="omsRefresh(row)">{{omsBusy[row.order_id]?'查询中…':'查询历史状态'}}</button>
                  </details>
                  <small v-if="omsErrors[row.order_id]" role="alert" class="xlwms-error">{{omsErrors[row.order_id]}}</small>
                </div>
              </td>
              <td v-if="warehouseKey === 'de-tianyun' && isDeTianyunBatch" class="xlwms-cell">
                <div class="xlwms-inline" :data-de-order-id="row.order_id">
                  <strong class="xlwms-state">{{deTianyunIsSimulation?'仅 Dev 模拟':'德国仓推送'}}</strong>
                  <button v-if="['pending','exceptions'].includes(view) && row.review_status==='approved'" type="button"
                    class="xlwms-action primary" :disabled="shipoutBatchBusy || Boolean(shipoutBatchStatus && ['queued','running','paused'].includes(shipoutBatchStatus.status))"
                    @click="shipoutBatchCheck([row.order_id])">{{view==='exceptions'?'再次推送':'单笔推送'}}</button>
                  <small class="xlwms-note">{{deTianyunIsSimulation?'仅模拟预检':'人工再次确认后精确查重，已有 OMS 订单不重建。'}}</small>
                </div>
              </td>
              <td v-if="warehouseKey === 'us-moreplus'" class="xlwms-cell">
                <div class="xlwms-inline" :data-shipout-order-id="row.order_id">
                  <template v-if="shipoutProductionUi">
                    <strong v-if="row.shipout_production?.status==='oms_quarantined'" class="xlwms-error" role="alert">下发异常 · {{ row.shipout_production.label }}</strong>
                    <strong v-else-if="row.shipout_production?.status==='oms_shipped_pending_tracking'" class="xlwms-state">OMS 已发货 · Tracking 待回写</strong>
                    <strong v-else-if="row.shipout_production?.status==='oms_warehouse_awaiting'" class="xlwms-state">已下发 · 待仓库处理</strong>
                    <strong v-else-if="row.shipout_production?.status==='oms_confirmed'" class="xlwms-state">已下发 · OMS 已核实（未实际出库）</strong>
                    <strong v-else class="xlwms-state">{{ row.shipout_production?.attempted?'下发中 · 禁止重新提交':'待发货 · 可预检' }}</strong>
                    <small v-if="row.warehouse_dispatch?.last_checked_at" class="xlwms-note">最近 OMS 回读：{{new Date(row.warehouse_dispatch.last_checked_at).toLocaleString('zh-CN',{hour12:false})}}</small>
                    <template v-if="!shipoutProductionReadEnabled">
                      <small class="xlwms-note">正式 API 已部署，当前未开通；请继续使用人工下载与物流回传流程。</small>
                    </template>
                    <template v-else>
                      <small v-if="row.order_id<(shipoutProductionMinOrderId||0) || !(shipoutProductionMinOrderId||0)" class="xlwms-note">历史订单不纳入正式 API V1 自动化范围，沿用仓库人工发货流程。</small>
                      <div class="xlwms-buttons">
                        <button v-if="row.review_status==='approved' && row.shipment_status==='pending' && shipoutProductionOperatorAllowed && !row.shipout_production?.attempted && row.order_id>=(shipoutProductionMinOrderId||0) && (shipoutProductionMinOrderId||0)>0"
                          type="button" class="xlwms-action" :disabled="shipoutProdBusy[row.order_id] || shipoutProdSentOnce[row.order_id]"
                          @click="shipoutProdPreflight(row)">{{shipoutProdBusy[row.order_id]?'预检中…':'正式 API 预检'}}</button>
                        <button type="button" class="xlwms-action" :disabled="shipoutProdBusy[row.order_id]"
                          @click="shipoutProdRefresh(row)">{{shipoutProdBusy[row.order_id]?'查询中…':'查询正式 OMS'}}</button>
                      </div>
                      <div v-if="shipoutProdPreview[row.order_id]" class="xlwms-confirm">
                        <small>订单 {{shipoutProdPreview[row.order_id].order_no}} · {{shipoutProdPreview[row.order_id].items.map(i=>i.omsSku+' × '+i.qty).join(' / ')}} · {{shipoutProdPreview[row.order_id].ship_date}}（LA）</small>
                        <button v-if="shipoutProdCanSend(row)" type="button" class="xlwms-action primary"
                          :disabled="shipoutProdBusy[row.order_id]" @click="shipoutProdSend(row)">确认提交正式仓 · 仅一次</button>
                        <small v-else>正式发货未授权；只能查询和预检，不会发送订单。</small>
                      </div>
                      <small v-if="row.shipout_production?.status==='oms_quarantined'" class="xlwms-error" role="alert">
                        {{row.shipout_production?.label || shipoutBatchReason(row.warehouse_dispatch?.failure_code||null)}}。下发异常已隔离，本单禁止自动重发；请 Dede 核实原 OMS 后人工处理。
                      </small>
                      <small v-if="row.warehouse_dispatch?.can_prepare_cancelled_retry" class="xlwms-note">保留原订单及分仓；请核对原 OMS 和其他实际履约记录，避免重复发货。</small>
                      <small v-if="row.shipout_production?.provider_order_id && !['oms_quarantined','oms_confirmed','oms_shipped_pending_tracking','oms_warehouse_awaiting'].includes(row.shipout_production?.status??'') && !shipoutProdStatus[row.order_id]" class="xlwms-note">
                        API ACK：{{row.shipout_production.provider_order_id}} · 尚未证实 OMS 有效接单，禁止再次推送；请查询正式 OMS。
                      </small>
                      <small v-if="row.shipout_production?.status==='oms_shipped_pending_tracking'" class="xlwms-note">
                        ShipOut 官方 OMS 状态 4：Shipped。ERP 尚未录入真实 Tracking；须核对包裹号、实际出库时间后保存，官网由同步模块处理。
                      </small>
                      <small v-else-if="row.shipout_production?.status==='oms_warehouse_awaiting'" class="xlwms-note">
                        ShipOut 官方 OMS 状态 2：Awaiting Fulfillment。已下发仓库，等待仓库处理，不可重新提交。
                      </small>
                      <small v-else-if="row.shipout_production?.status==='oms_confirmed'" class="xlwms-note">
                        OMS 已下发并持续可见，但并未证明真实出库。须等仓库提供实际出库单号和 Tracking，随后再确认 ERP 发货。
                      </small>
                      <small v-else-if="row.shipout_production?.attempted && !shipoutProdStatus[row.order_id] && !row.shipout_production?.provider_order_id" class="xlwms-note">
                        提交结果待人工核对，禁止再次下发；请查询正式 OMS。
                      </small>
                      <small v-if="shipoutProdStatus[row.order_id]?.reconciliation==='PROVIDER_CANCELLED_OR_ABORTED_MANUAL_REVIEW'" class="xlwms-error" role="alert">
                        OMS 已取消／中止 · {{shipoutProdStatus[row.order_id].provider_order_id||'仓库订单 ID 未返回'}}。{{shipoutBatchReason(shipoutProdStatus[row.order_id].provider_failure_code||'PROVIDER_CANCELLED_OTHER')}}。禁止重发原 OMS 单号；禁止自动重发，不能同步 Tracking 或标记已发货。
                      </small>
                      <small v-else-if="shipoutProdStatus[row.order_id]" class="xlwms-note">
                        OMS：{{shipoutProdStatus[row.order_id].reconciliation==='NO_ERP_ATTEMPT_AND_NO_OMS_ORDER'?'ERP 未提交，OMS 无此单':shipoutProdStatus[row.order_id].reconciliation==='OMS_ORDER_WITHOUT_ERP_LEDGER_MANUAL_REVIEW'?'OMS 有单但 ERP 无记录，人工核对':shipoutProdStatus[row.order_id].reconciliation==='ORDER_VISIBLE_MANUAL_REVIEW_ONLY'?(shipoutProdStatus[row.order_id].oms_persisted_state==='provider_shipped'?'ShipOut 已发货 · ERP 待 Tracking 回写':shipoutProdStatus[row.order_id].oms_persisted_state==='warehouse_awaiting'?'仓库待处理':shipoutProdStatus[row.order_id].oms_persisted_state==='confirmed'?'仓库处理中（已核实）':'仓库订单可见 · 核实中'):'待仓库确认'}} · {{shipoutProdStatus[row.order_id].provider_order_id||'暂无仓库订单 ID'}} · {{shipoutProdStatus[row.order_id].oms_persisted_state==='provider_shipped'?'ERP 仍未完成 Tracking 同步':'ERP 未标记发货'}}
                      </small>
                    </template>
                    <small v-if="shipoutProdErrors[row.order_id]" role="alert" class="xlwms-error">{{shipoutProdErrors[row.order_id]}}</small>
                  </template>
                  <template v-else-if="!shipoutSandboxReadEnabled && !shipoutSandboxDispatchEnabled">
                    <span class="xlwms-state">API 发货未开通</span>
                    <small class="xlwms-note">当前请继续使用「下载仓库下单表」和「上传物流回传表」。</small>
                  </template>
                  <template v-else>
                    <span class="xlwms-state">{{ shipoutStatus[row.order_id]?.state === 'ready_for_erp_review' ? '仓库已发货 · 待人工回写' : shipoutStatus[row.order_id]?.state === 'pending' ? '仓库处理中' : shipoutStatus[row.order_id]?.state === 'not_found' ? 'OMS 未找到订单' : '待查询仓库状态' }}</span>
                    <small v-if="shipoutStatus[row.order_id]?.tracking_number" class="xlwms-track">Tracking {{shipoutStatus[row.order_id]?.tracking_number}}（未同步 Woo）</small>
                    <small v-if="shipoutStatus[row.order_id]?.carrier_id" class="xlwms-note">仓库实际物流商：{{shipoutCarrierName(shipoutStatus[row.order_id]?.carrier_id)}}</small>
                    <small v-if="shipoutStatus[row.order_id]?.shipped_time_utc" class="xlwms-note">仓库发货时间：{{shipoutStatus[row.order_id]?.shipped_time_utc}}（API 原始时间，时区待核实）</small>
                    <small v-if="shipoutStatus[row.order_id]?.state === 'ready_for_erp_review' && shipoutIsSyntheticTracking(shipoutStatus[row.order_id]?.tracking_number)" class="xlwms-note">沙盒模拟单号，仅验收 API 状态，不得写入真实 ERP / Woo</small>
                    <small v-if="shipoutStatus[row.order_id]?.reason" :class="shipoutStatus[row.order_id]?.state === 'blocked' ? 'xlwms-error' : 'xlwms-note'">{{shipoutMessage(shipoutStatus[row.order_id].reason)}}</small>
                    <div v-if="shipoutSandboxDispatchEnabled && row.review_status === 'approved' && row.shipment_status === 'pending' && canOperate && (shipoutSandboxSpecifiedChannel || shipoutSandboxOwnLabelEnabled)" class="xlwms-confirm">
                      <small>API 运输方式</small>
                      <select :value="shipoutModeFor(row)" :disabled="shipoutBusy[row.order_id] || shipoutSentOnce[row.order_id]" :aria-label="'订单 '+row.order_id+' ShipOut 运输方式'" @change="shipoutChangeMode(row,$event)">
                        <option value="9">由仓库选择渠道</option>
                        <option v-if="shipoutSandboxSpecifiedChannel" value="10">指定渠道：{{shipoutSandboxSpecifiedChannel.label}}</option>
                        <option v-if="shipoutSandboxOwnLabelEnabled" value="6">上传自己的 PDF 面单</option>
                      </select>
                    </div>
                    <div v-if="shipoutSandboxDispatchEnabled && shipoutSandboxOwnLabelEnabled && shipoutModeFor(row)==='6' && row.review_status==='approved' && canOperate" class="xlwms-confirm">
                      <small>仅沙盒 · 上传 PDF 面单（≤512KB）与真实格式 Tracking</small>
                      <input type="file" accept=".pdf,application/pdf" :disabled="shipoutBusy[row.order_id] || shipoutSentOnce[row.order_id]" @change="shipoutSetLabelFile(row,$event)" />
                      <input type="text" placeholder="面单 Tracking" :value="shipoutLabelTracking[row.order_id]||''" :disabled="shipoutBusy[row.order_id] || shipoutSentOnce[row.order_id]" @input="shipoutSetLabelTracking(row,$event)" />
                      <select :value="shipoutLabelCarriers[row.order_id]||'1'" @change="shipoutSetLabelCarrier(row,$event)">
                        <option value="1">USPS</option><option value="2">UPS</option><option value="3">FedEx</option><option value="4">DHL</option>
                      </select>
                      <button type="button" class="xlwms-action" :disabled="shipoutBusy[row.order_id] || shipoutSentOnce[row.order_id] || !shipoutLabelFiles[row.order_id] || !shipoutLabelTracking[row.order_id]" @click="shipoutStageLabel(row)">{{shipoutBusy[row.order_id]?'校验中…':'安全暂存面单'}}</button>
                      <small v-if="shipoutLabelTokens[row.order_id]" class="xlwms-note">面单暂存成功，15 分钟内预检并确认</small>
                    </div>
                    <div class="xlwms-buttons">
                      <button v-if="shipoutSandboxDispatchEnabled && row.review_status === 'approved' && row.shipment_status === 'pending' && canOperate" type="button" class="xlwms-action" :disabled="shipoutBusy[row.order_id] || shipoutSentOnce[row.order_id]" @click="shipoutPreflight(row)">{{shipoutBusy[row.order_id]?'预检中…':'API 发货'}}</button>
                      <button v-if="shipoutSandboxReadEnabled" type="button" class="xlwms-action" :disabled="shipoutBusy[row.order_id]" @click="shipoutRefresh(row)">{{shipoutBusy[row.order_id]?'查询中…':'查询物流状态'}}</button>
                    </div>
                  </template>
                  <button v-if="canOperate && shipoutSandboxTrackingApplyEnabled && shipoutStatus[row.order_id]?.state === 'ready_for_erp_review' && shipoutStatus[row.order_id]?.tracking_number && !shipoutIsSyntheticTracking(shipoutStatus[row.order_id]?.tracking_number)" type="button" class="xlwms-action primary" :disabled="shipoutBusy[row.order_id]" @click="shipoutApply(row)">确认 Tracking 回写 ERP</button>
                  <small v-if="shipoutStatus[row.order_id]?.state === 'erp_shipment_updated'" class="xlwms-note">已写入 ERP · Vita 待同步官网</small>
                  <small v-if="shipoutSandboxDispatchEnabled && !shipoutSandboxReadEnabled" class="xlwms-note">发货功能尚未准备就绪：请先开启安全查询</small>
                  <div v-if="shipoutPreview[row.order_id]" class="xlwms-confirm">
                    <small>订单 {{shipoutPreview[row.order_id].order_no || '未核实'}} · {{shipoutModeFor(row) === '6' ? '自有面单' : shipoutModeFor(row) === '10' ? '指定仓库渠道' : '仓库自动渠道'}} · {{shipoutPreview[row.order_id].items.map(i=>i.omsSku+' × '+i.qty).join(' / ')}}</small>
                    <button v-if="shipoutCanSend(row)" type="button" class="xlwms-action primary" @click="shipoutSend(row)">确认仅沙盒推送</button>
                    <small v-else>暂不可提交：{{shipoutPreview[row.order_id].blockers.map(shipoutMessage).join('；') || '等待授权'}}</small>
                  </div>
                  <small v-if="shipoutErrors[row.order_id]" role="alert" class="xlwms-error">{{shipoutErrors[row.order_id]}}</small>
                </div>
              </td>
              <td v-for="column in grid.visibleColumns" :key="column.key" :class="{ 'line-col':column.key === 'line', 'tracking-cell':column.key === 'tracking', 'items-cell':column.key === 'items' }">
                <template v-if="column.key === 'line'">{{ row.line }}</template>
                <template v-else-if="column.key === 'order'"><a class="order-link" :href="row.order_url ?? `/orders/${row.order_id}`">{{ row.erp_order_id ?? '—' }}</a></template>
                <template v-else-if="column.key === 'contact'">{{ row.contact_user_name ?? '未分配' }}</template>
                <template v-else-if="column.key === 'order_date'">{{row.order_date??'—'}}</template>
                <template v-else-if="column.key === 'status'"><OrderWorkflowStatusPill v-if="row.workflow_status_projection" :order-id="row.order_id" :projection="row.workflow_status_projection" :revision="row.workflow_revision" :can-edit="Boolean(row.can_edit_workflow_status)" :options="row.workflow_status_options ?? workflowStatusOptions ?? []" /><span v-else>—</span></template>
                <template v-else-if="column.key === 'route'"><OrderWarehouseRouteSelect v-if="row.routing_warehouse"
                  :order-id="row.order_id" :projection="row.routing_warehouse"
                  :can-edit="Boolean(canEditWarehouseRoute)" :options="warehouseRouteOptions??[]" /></template>
                <template v-else-if="column.key === 'warehouse'"><select :value="row.warehouse_id" :disabled="!canReview || !['review','exceptions'].includes(view) || (view === 'review' && row.review_status !== 'pending') || row.shipment_status !== 'pending' || !!row.tracking_number || inlineSaveBusy[row.order_id]" class="cell-select warehouse" @change="changeWarehouseFromEvent(row, $event)"><option v-for="option in warehouseOptions" :key="option.id" :value="option.id">{{ option.label }}</option></select></template>
                <template v-else-if="column.key === 'carrier'"><select v-model="draft(row).carrier" :disabled="!canOperate || row.shipment_status === 'shipped' || inlineSaveBusy[row.order_id]" class="cell-select carrier" @change="saveCarrier(row)"><option v-for="carrier in carrierOptions" :key="carrier.value" :value="carrier.value">{{ carrier.label }}</option></select></template>
                <template v-else-if="column.key === 'service'"><select v-model="draft(row).service" :disabled="!canOperate || row.shipment_status === 'shipped' || !draft(row).carrier || inlineSaveBusy[row.order_id]" class="cell-select service" @change="saveService(row)"><option value="">请选择服务类型</option><option v-for="service in serviceOptionsFor(draft(row).carrier)" :key="service.id" :value="service.value">{{ service.label }}</option></select></template>
                <template v-else-if="column.key === 'tracking'">
                <div class="tracking-entry">
                  <TrackingNumber v-if="row.tracking_number && (!canOperate || row.shipment_status === 'shipped')" :value="row.tracking_number" :carrier="row.carrier"/><input v-else v-model="draft(row).tracking_number" :disabled="!canOperate || row.shipment_status === 'shipped' || inlineSaveBusy[row.order_id]" class="tracking-input" placeholder="填写真实 Tracking" @blur="saveTracking(row)" />
                  <button v-if="canOperate && (warehouseKey==='us-moreplus' || isAmazonRow(row)) && ['pending','issued'].includes(view) && row.shipment_status==='pending' && row.review_status==='approved'" type="button" class="manual-ship-button" :disabled="!String(row.tracking_number??'').trim() || inlineSaveBusy[row.order_id]" @mousedown.prevent @click="confirmGridPendingShip(row.order_id,String(row.tracking_number??''))">确认发货</button>
                  <button v-if="canOperate && warehouseKey === 'us-3sm' && view === 'pending' && row.review_status === 'approved' && row.shipment_status === 'pending'" type="button" class="manual-ship-button" @mousedown.prevent @click="manualShipUsSm(row)">确认发货</button>
                </div>
                <small v-if="inlineSaveFeedback[row.order_id]" class="xlwms-note">{{inlineSaveFeedback[row.order_id]}}</small>
                <div v-if="warehouseKey==='us-moreplus' && canOperate && ['issued','exceptions'].includes(view) && row.review_status==='approved' && row.shipment_status==='pending' && row.shipout_production?.attempted && row.warehouse_dispatch?.failure_code!=='PROVIDER_DUPLICATE_ORDER'"
                  class="tracking-entry" style="margin-top:5px">
                  <input v-model="draft(row).outbound_ref" class="tracking-input" placeholder="Dede 核实的人工出库单号" />
                  <button type="button" class="manual-ship-button" :disabled="inlineSaveBusy[row.order_id]" @click="manualShipMorePlus(row)">确认真实出库</button>
                </div>
                <small v-if="warehouseKey==='us-moreplus' && ['issued','exceptions'].includes(view) && row.shipout_production?.attempted && row.shipment_status==='pending' && row.warehouse_dispatch?.failure_code!=='PROVIDER_DUPLICATE_ORDER'" class="xlwms-note">先核对既有 OMS 原单，禁止重复推单；实际出库后再填真实 Tracking。网站由同步模块处理。</small>
              </template>
                <template v-else-if="column.key === 'note'"><div class="note-cell"><input v-model="draft(row).note" :disabled="!canEditRow || inlineSaveBusy[row.order_id]" class="note-input" :class="{ error: !!rowErrors[row.order_id] }"  :placeholder="warehouseKey==='us-moreplus'?'仅填备注；USPS单号自动转入Tracking':'等海运 / 等空运 / 缺货 / 太贵 / 送不到…'" @input="rowErrors[row.order_id] = ''" @blur="view === 'review' ? undefined : saveNote(row)" /><small v-if="rowErrors[row.order_id]" class="note-error">{{ rowErrors[row.order_id] }}</small></div></template>
                <template v-else-if="column.key === 'recipient'">{{ row.recipient_name ?? '—' }}</template>
                <template v-else-if="column.key === 'country'">{{ orderCountryLabel(row.country) }}</template>
                <template v-else-if="column.key === 'material_full_name'"><span :title="materialText(row)">{{ materialText(row) }}</span></template>
                <template v-else>{{ itemText(row) }}</template>
              </td>
              <td><span v-if="row.source_type==='woocommerce'" class="tracking-sync-status" :title="[row.tracking_sync_reason, row.tracking_sync_verified_at ? '最近官网验证：' + new Date(row.tracking_sync_verified_at).toLocaleString('zh-CN', { hour12:false }) : '尚无官网验证记录'].filter(Boolean).join('；')" :class="row.tracking_sync_status??'pending'">{{ trackingLabel(row.tracking_sync_status) }}</span><span v-else>—</span><small v-if="row.tracking_sync_reason" class="tracking-sync-failure">{{ row.tracking_sync_reason }}</small></td>
              <td v-if="canTrackingSync"><button v-if="eligibleForTracking(row)" class="file-button"
                type="button" :disabled="trackingBusy" @click="pushTracking([row.order_id], true)">{{ (['failed','retry_wait'].includes(row.tracking_sync_status ?? '') || !!row.tracking_sync_reason) ? '重新同步' : '同步官网物流' }}</button><span v-else>—</span></td>
              <td v-if="view==='exceptions' && (canResolveException??canOperate)"><button v-if="canTransferUnsubmitted(row)" type="button" class="xlwms-action" :disabled="exceptionBusy!==null" @click="openUnsubmittedTransfer(row)">原单改仓</button><button v-if="canTransferCancelledMorePlus(row)" type="button" class="xlwms-action" :disabled="exceptionBusy!==null" @click="transferCancelledMorePlus(row)">核验转美东</button><button type="button" class="xlwms-action primary" :disabled="exceptionBusy!==null" @click="resolveWarehouseException(row)">解除异常</button><button v-if="row.manual_takeover && row.shipment_status==='pending' && row.review_status==='approved'" type="button" class="xlwms-action primary" :disabled="exceptionBusy!==null" @click="openTakeoverShip(row)">点击发货</button><button v-if="canRetryShipOut(row)" type="button" class="xlwms-action" :disabled="exceptionBusy!==null" @click="retryShipOut(row)">API 重推</button><button v-if="row.shipment_status==='pending' && !row.manual_takeover && !row.tracking_number" type="button" class="xlwms-action" :disabled="exceptionBusy!==null" @click="takeOverWarehouseException(row)">人工接管</button></td>
              <td class="settings-spacer" aria-hidden="true"></td>
            </tr>
            <tr v-if="!nativeOperationRows.length"><td :colspan="grid.visibleColumns.length + (['us-3sm','us-moreplus'].includes(warehouseKey) ? 3 : 2) + 1 + (canTrackingSync?2:0) + (view==='exceptions' && (canResolveException??canOperate)?1:0)" class="empty-cell">当前视图暂无订单</td></tr>

          </tbody>
        </table>
      </div>

      <footer v-if="!gridEnabled" class="oversea-footer">
        <button v-if="canArchive" type="button" class="file-button" :disabled="bulkBusy || !archiveSelection.length" @click="applyReviewBulk({action:'archive',reason:''})">批量归档（{{archiveSelection.length}}）</button>
        <div class="pagination-summary">
          <span>共 {{ visibleTotal }} 条</span>
          <span>第 {{ rows.current_page }} / {{ rows.last_page }} 页</span>
          <span v-if="rows.from !== null && rows.to !== null">{{ visibleTotal === 0 ? 0 : rows.from }}–{{ visibleTotal === 0 ? 0 : visibleRows.length ? rows.from + visibleRows.length - 1 : rows.to }} / {{ visibleTotal }}</span>
        </div>
        <div class="pagination-toolbar">
          <label class="page-size">每页
            <select :value="rows.per_page" @change="changePerPage">
              <option :value="20">20</option><option :value="50">50</option><option :value="100">100</option>
            </select> 条
          </label>
          <div class="pagination" v-if="rows.last_page > 1">
            <button type="button" :disabled="rows.current_page <= 1" @click="goPage(1)">首页</button>
            <button type="button" :disabled="rows.current_page <= 1" @click="goPage(rows.current_page - 1)">上一页</button>
            <template v-for="item in compactPages" :key="item">
              <button v-if="typeof item === 'number'" type="button" :class="{ active:item === rows.current_page }" @click="goPage(item)">{{ item }}</button>
              <span v-else class="page-ellipsis">…</span>
            </template>
            <button type="button" :disabled="rows.current_page >= rows.last_page" @click="goPage(rows.current_page + 1)">下一页</button>
            <button type="button" :disabled="rows.current_page >= rows.last_page" @click="goPage(rows.last_page)">末页</button>
          </div>
          <label class="page-jump">跳至第
            <input v-model="jumpPage" inputmode="numeric" aria-label="跳转页码" @keyup.enter="submitJump" />
            页 <button type="button" @click="submitJump">跳转</button>
          </label>
        </div>
      </footer>
      <p v-if="gridEnabled" class="oversea-compact-help">通过后方可出库；缺货订单暂停发货，到货后由 Dede 确认；驳回需填写原因并退回 Vita 重新分仓。真实出库和 Tracking 仍按原仓库操作流程核实。</p>
        </main>
      </div>
    </section>
  </PageLayout>
</template>

<style scoped>
.unified-status{display:inline-flex;padding:4px 8px;border-radius:999px;font-size:11px;font-weight:800;white-space:nowrap}.status-neutral{background:#f1f4f2;color:#596861}.status-blue{background:#eaf4fc;color:#1768a5}.status-amber{background:#fff4df;color:#936012}.status-green{background:#e5f3e9;color:#17633b}.status-red{background:#fce9e9;color:#9b3030}
.oversea-page{padding:18px 22px 28px 8px;min-width:0}.oversea-workbench{display:grid;grid-template-columns:124px minmax(0,1fr);gap:10px;align-items:start}.oversea-main{min-width:0}.warehouse-rail{position:sticky;top:12px;border:1px solid #dfe6ea;border-radius:8px;background:#fff;padding:6px 5px}.warehouse-rail-title{margin:2px 6px 5px;color:#64748b;font-size:11px;font-weight:800;letter-spacing:.06em}.warehouse-link{width:100%;border:0;background:transparent;border-radius:6px;padding:7px 6px;text-align:left;color:#475569;font-size:12px;font-weight:700;white-space:nowrap}.warehouse-link:hover{background:#f1f5f9}.warehouse-link.active{background:#e7f6f3;color:#0f766e}.oversea-heading{display:flex;align-items:flex-start;justify-content:space-between;gap:20px;margin-bottom:12px}.oversea-heading h1{margin:0;color:#132238;font-size:28px;line-height:1.2}.oversea-heading p{margin:6px 0 0;color:#64748b;font-size:14px}
.xlwms-channel-hint{font-size:12px!important;color:#8b5a16!important;line-height:1.4!important;max-width:660px}.oversea-file-actions{display:flex;gap:10px;justify-content:flex-end;align-items:flex-start;flex-wrap:wrap}.warehouse-portal-link{white-space:nowrap;gap:6px}.hidden-file{display:none}.file-button{height:40px;padding:0 16px;border:1px solid #0f8f82;border-radius:8px;background:white;color:#0d796f;font-weight:700}.file-button.primary{background:#0f8f82;color:white}.file-link{display:inline-flex;align-items:center;text-decoration:none}.file-button:disabled{opacity:.45;cursor:not-allowed}.oversea-file-flow{display:flex;align-items:center;gap:7px;flex-wrap:wrap;margin:-2px 0 12px;padding:9px 11px;border:1px solid #dbe7e5;border-radius:8px;background:#f5fbfa;color:#395d59;font-size:12px}.oversea-file-flow b{color:#94a3b8}.oversea-file-flow small{flex-basis:100%;color:#64748b}
.tracking-preview{margin:0 0 14px;padding:12px;border:1px solid #cbd5e1;border-radius:10px;background:#f8fafc}.tracking-preview-head{display:flex;align-items:center;justify-content:space-between;gap:12px}.tracking-preview-head>div{display:flex;flex-direction:column;gap:3px}.tracking-preview-head strong{color:#0f172a}.tracking-preview-head span,.tracking-hint,.tracking-preview small{color:#64748b;font-size:12px}.tracking-hint{margin:8px 0}.tracking-preview-table-wrap{overflow:auto;border:1px solid #e2e8f0;border-radius:8px;background:#fff}.tracking-preview-table{width:100%;min-width:980px;border-collapse:collapse;font-size:12px}.tracking-preview-table th,.tracking-preview-table td{padding:7px 8px;border-bottom:1px solid #edf2f7;text-align:left;white-space:nowrap}.tracking-preview-table th{background:#f8fafc;color:#475569}.tracking-status{font-weight:800}.tracking-status.apply{color:#047857}.tracking-status.noop{color:#64748b}.tracking-status.blocked{color:#b91c1c}
.oversea-tabs{display:flex;gap:6px;align-items:center;margin:0 0 12px;border-bottom:1px solid #e2e8f0;overflow-x:auto}.oversea-tab{border:0;background:transparent;padding:9px 14px 8px;color:#536174;font-weight:700;white-space:nowrap;border-bottom:2px solid transparent}.oversea-tab span{margin-left:4px;color:#94a3b8;font-weight:600}.oversea-tab.active{color:#0f766e;border-bottom-color:#0f766e}.oversea-tab.active span{color:#0f766e}
.oversea-table-wrap{overflow:auto;border:1px solid #dfe6ea;border-radius:10px;background:white}.oversea-table{width:max-content;min-width:1760px;border-collapse:separate;border-spacing:0;font-size:13px}.oversea-table th{padding:7px 8px;background:#f8fafc;color:#425466;font-weight:700;text-align:left;border-right:1px solid #e5eaee;border-bottom:1px solid #dfe6ea;white-space:nowrap}.oversea-table td{padding:3px 7px;border-right:1px solid #edf1f4;border-bottom:1px solid #e7ecef;vertical-align:middle;white-space:nowrap;background:#fff}.oversea-table tr:last-child td{border-bottom:0}.decision-col{width:118px;min-width:118px}.sticky-decision{position:sticky;left:0;z-index:4;background:#fff!important;box-shadow:6px 0 10px rgba(15,23,42,.06)}th.sticky-decision{z-index:6;background:#f8fafc!important}.line-col{width:44px;text-align:center!important;color:#64748b}.decision-cell{white-space:nowrap}.settings-spacer{width:46px;min-width:46px}.decision{border:1px solid transparent;border-radius:6px;padding:5px 9px;font-weight:700;margin-right:4px}.decision.approve{background:#0ca678;color:white}.decision.reject{background:white;color:#d33;border-color:#efb6b6}.decision-state{font-weight:700;color:#a16207}.decision-state.approved{color:#087f5b}.decision-approved{display:flex;flex-direction:column;align-items:flex-start;gap:2px}.reopen-review{border:1px solid #99cfc7;background:#fff;color:#0f766e;border-radius:6px;padding:2px 7px;font-size:11px;font-weight:700}
.cell-select,.note-input{width:100%;min-height:30px;border:1px solid #d7e0e5;border-radius:6px;background:white;color:#334155;padding:3px 7px}.cell-select:disabled,.note-input:disabled{background:#f8fafc;color:#64748b}.cell-select.warehouse{min-width:135px}.carrier-cell{display:flex;flex-direction:column;gap:3px;min-width:150px}.carrier-cell small{color:#94a3b8;font-size:11px}.cell-select.carrier{min-width:145px}.tracking-cell{min-width:240px}.tracking-entry{display:flex;align-items:center;gap:6px}.tracking-input{width:100%;min-width:220px;min-height:30px;border:1px solid #d7e0e5;border-radius:6px;background:#fff;color:#334155;padding:3px 7px}.tracking-input:disabled{background:#f8fafc;color:#64748b}.manual-ship-button{min-height:30px;white-space:nowrap;border:1px solid #0f766e;border-radius:6px;background:#0f766e;color:#fff;font-weight:700;padding:3px 9px;cursor:pointer}.note-cell{display:flex;flex-direction:column;gap:4px}.note-input{min-width:260px}.note-input.error{border-color:#dc2626}.note-error{color:#dc2626;font-size:11px}.order-link{display:inline-block;min-width:180px;color:#0f766e;font-weight:700;text-decoration:none;white-space:nowrap}.order-link:hover{text-decoration:underline}.items-cell{min-width:180px;color:#475569}.empty-cell{text-align:center!important;color:#94a3b8;padding:30px!important}
.oversea-footer{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;max-width:100%;padding:14px 2px;color:#64748b}.pagination-summary{display:flex;gap:10px;flex-wrap:wrap;font-size:12px}.pagination-toolbar{display:flex;align-items:center;justify-content:flex-end;gap:10px;flex-wrap:wrap;min-width:0;max-width:100%}.page-size,.page-jump{display:flex;align-items:center;gap:5px;white-space:nowrap;font-size:12px}.page-size select,.page-jump input{height:32px;border:1px solid #d7e0e5;border-radius:6px;background:#fff;color:#475569;padding:0 7px}.page-jump input{width:58px}.page-jump button,.pagination button{border:1px solid #d7e0e5;background:white;border-radius:6px;min-width:32px;height:32px;padding:0 8px;color:#475569;white-space:nowrap}.pagination{display:flex;align-items:center;gap:5px;flex-wrap:wrap;min-width:0}.pagination button:disabled,.page-jump button:disabled{opacity:.45;cursor:not-allowed}.pagination button.active{background:#0f766e;border-color:#0f766e;color:white}.page-ellipsis{display:inline-flex;align-items:center;justify-content:center;min-width:22px;height:32px;color:#94a3b8}
@media (max-width:900px){.oversea-workbench{grid-template-columns:1fr}.warehouse-rail{position:static;display:flex;gap:6px;overflow-x:auto}.warehouse-rail-title{display:none}.warehouse-link{width:auto;flex:0 0 auto}.oversea-heading{flex-direction:column}.oversea-file-actions{align-self:stretch}.file-button{flex:1}.oversea-page{padding:14px}}
</style>

<style scoped>
.xlwms-header{min-width:270px}.xlwms-cell{min-width:270px!important;max-width:340px;white-space:normal!important}
.xlwms-inline{display:flex;align-items:flex-start;flex-direction:column;gap:4px;padding:5px 2px}
.xlwms-state{font-weight:700;color:#184c3e}.xlwms-number,.xlwms-track,.xlwms-note{font-size:11px;color:#5a6762;overflow-wrap:anywhere}
.xlwms-action{font-size:11px;border:1px solid #adc7be;border-radius:6px;padding:4px 9px;min-height:28px;cursor:pointer;color:#185647;background:#fff;white-space:nowrap}
.xlwms-action.primary{color:#fff;background:#12644d;border-color:#12644d}
.xlwms-action:disabled{opacity:.55;cursor:not-allowed}
.xlwms-error{color:#c02d2d!important;font-size:11px!important;font-weight:600;line-height:1.4;white-space:normal}
.xlwms-confirm{display:flex;flex-direction:column;gap:5px;margin-top:4px;padding:7px;border:1px solid #cfe2da;border-radius:6px;background:#f6faf7;white-space:normal}
.xlwms-confirm small{font-size:11px;color:#496b5b;overflow-wrap:anywhere}
.xlwms-history{width:100%;margin-top:4px;padding-top:6px;border-top:1px solid #dce6e7;font-size:12px;color:#5d7075}.xlwms-history summary{cursor:pointer;color:#42686b}.xlwms-history[open] small{display:block;margin-top:6px}.xlwms-draft-success{color:#167765}
.xlwms-batch-button{min-width:112px}.xlwms-batch-result{display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin:-4px 0 12px;padding:7px 10px;border:1px solid #cfe2da;border-radius:7px;background:#f6faf7;color:#35564d;font-size:12px}.xlwms-batch-result span{padding-right:8px;border-right:1px solid #dbe7e5}.xlwms-batch-result span:last-child{border-right:0}
.tracking-selection-bar{display:flex;align-items:center;gap:8px;padding:8px 12px;margin:9px 0;background:#eef6ff;border:1px solid #c9dffc;border-radius:8px;font-size:12px}
.tracking-sync-status{display:inline-flex;padding:4px 7px;border-radius:5px;font-size:11px;font-weight:700;color:#92400e;background:#fff1d6}
.tracking-sync-status.completed{color:#166534;background:#dcfce7}
.tracking-sync-status.failed{color:#991b1b;background:#fee2e2}.tracking-sync-status.retry_wait{color:#92400e;background:#fef3c7}.tracking-sync-failure{display:block;max-width:240px;white-space:normal;font-size:10px;color:#b91c1c;margin-top:4px}
.tracking-sync-status.processing{color:#1d4ed8;background:#dbeafe}
</style>

<style scoped>
/* Owner PASS: warehouse switching stays visible, never consumes over five CJK glyphs. */
.oversea-page{padding:8px 9px 20px 5px}
.oversea-workbench{grid-template-columns:60px minmax(0,1fr);gap:8px}
.warehouse-rail{box-sizing:border-box;min-width:0;width:60px;padding:4px 2px;top:10px}
.warehouse-rail-title{margin:3px 2px 5px;font-size:11px;letter-spacing:0;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.warehouse-link{box-sizing:border-box;display:block;width:100%;min-width:0;max-width:100%;padding:7px 2px;font-size:11.5px;line-height:1.45;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.oversea-heading{margin-bottom:7px;align-items:center;gap:10px}
.oversea-heading h1{font-size:20px}
.oversea-file-actions{gap:6px;align-items:center}
.oversea-file-actions .file-button{height:32px;padding:0 10px;font-size:12px}
.oversea-grid-main{min-width:0;margin:6px 0 9px}
.native-operation-heading{display:flex;align-items:center;justify-content:space-between;gap:10px;margin-top:12px;color:#475569;font-size:12px}
.oversea-native-workflow{margin-top:8px}
@media(max-width:900px){.oversea-workbench{grid-template-columns:60px minmax(0,1fr)}.warehouse-rail{position:sticky;top:8px;display:block;width:60px;overflow:visible}.warehouse-rail-title{display:block}.warehouse-link{width:100%;flex:none}.oversea-page{padding:8px 5px}}
</style>

<style scoped>
.oversea-compact-help{margin:10px 4px 0;font-size:11px;color:#94a3b8;line-height:1.5}
</style>

<style scoped>
.decision.stockout{border-color:#e3ac78;background:#fff9f1;color:#9a3412}
</style>

<style scoped>
/* Keep overseas column filters in the primary toolbar, like the domestic grid;
   no floating-filter/empty second header row across unrelated columns. */
.oversea-grid-filter-wrap{position:relative;display:inline-flex;align-items:center}
.oversea-grid-filter-trigger{white-space:nowrap}
.oversea-filter-count{display:inline-flex;align-items:center;justify-content:center;margin-left:5px;border-radius:20px;min-width:16px;height:16px;background:#e0ecff;color:#1e40af;font-size:10px;padding:0 3px}
.oversea-grid-filter-panel{position:absolute;z-index:120;top:calc(100% + 6px);left:0;width:245px;max-width:min(245px,80vw);box-sizing:border-box;display:grid;gap:10px;padding:12px;background:#fff;border:1px solid #cbd5e1;border-radius:8px;box-shadow:0 12px 34px rgba(15,23,42,.15);font-size:12px;color:#334155}
.oversea-grid-filter-panel label{display:grid;gap:5px;font-weight:600}
.oversea-grid-filter-panel input{box-sizing:border-box;width:100%;height:30px;padding:4px 8px;font-size:12px;border:1px solid #cbd5e1;border-radius:5px}
.oversea-filter-panel-buttons{display:flex;justify-content:flex-end;gap:6px}
.oversea-filter-panel-buttons button{white-space:nowrap;padding:5px 9px}
.oversea-filter-panel-buttons .oversea-filter-apply{background:#075bea;color:white;border-color:#075bea}
</style>

<style scoped>
.oversea-archive-overlay{position:fixed;z-index:1300;inset:0;display:flex;align-items:center;justify-content:center;padding:16px;background:rgba(15,23,42,.48)}
.oversea-archive-dialog{width:min(480px,100%);padding:22px;border-radius:10px;background:#fff;box-shadow:0 20px 70px rgba(15,23,42,.25);color:#1e293b}
.oversea-archive-dialog h2{font-size:18px;line-height:1.5;margin:0 0 10px}
.oversea-archive-dialog p{font-size:13px;line-height:1.7;margin:0 0 18px;color:#475569}
.oversea-archive-dialog-actions{display:flex;justify-content:flex-end;gap:10px}
.oversea-archive-dialog-actions button{border:1px solid #cbd5e1;border-radius:6px;background:#fff;padding:9px 14px;cursor:pointer}
.oversea-archive-dialog-actions .confirm{background:#b91c1c;color:#fff;border-color:#b91c1c}
.oversea-archive-dialog-actions button:disabled{opacity:.5;cursor:not-allowed}
.takeover-ship-actions{margin-top:18px}
.takeover-ship-actions button{min-height:36px;min-width:88px;font-weight:600}
.takeover-ship-actions .confirm{background:#0f766e;border-color:#0f766e;color:#fff}
.takeover-ship-actions .confirm:disabled{background:#e2e8f0;border-color:#cbd5e1;color:#64748b;opacity:1}
</style>

<style scoped>
.oversea-bulk-ship-dialog{max-width:min(880px,94vw);width:800px}
.oversea-bulk-ship-rows{max-height:42vh;overflow:auto;border:1px solid #d8e1eb;border-radius:6px;margin:10px 0}
.oversea-bulk-ship-row{display:grid;grid-template-columns:minmax(145px,1fr) 95px 64px minmax(180px,2fr);
  gap:9px;align-items:center;padding:8px 11px;font-size:12px;border-bottom:1px solid #e2e8f0}
.oversea-bulk-ship-row:last-child{border-bottom:0}
.oversea-bulk-ship-row>span:last-child{overflow-wrap:anywhere}
.oversea-bulk-ship-ack{display:flex;gap:8px;align-items:start;font-size:12px;color:#24364e;margin:12px 0}
.oversea-bulk-ship-ack input{margin-top:2px}
.bulk-shippable{color:#11694b}.bulk-ship-blocked{color:#a63623}
</style>
