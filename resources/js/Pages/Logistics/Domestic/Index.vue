<script setup lang="ts">
import {orderGridActions,resolveGridActionChoices, type GridActionChoice, type GridActionDefinition} from '../../../Components/DataGrid/gridActionPreference'
import TrackingNumber from "../../../Components/DataGrid/TrackingNumber.vue"
import { requestWorkspaceNavigation } from '../../../lib/workspaceNavigation'
import type {OrderFieldRegistryProjection} from '../../../Components/DataGrid/orderFieldRegistry'
import { orderSkuLabel, orderMaterialNames } from '../../../lib/orderSkuLabel'
import { orderCountryLabel } from '../../../lib/countryStandard'
import { Head, router } from '@inertiajs/vue3'
import axios from 'axios'
import { withManualBusinessRisk, ManualBusinessRiskChallenge } from '../../../lib/withManualBusinessRisk'
import { computed, defineAsyncComponent, nextTick, reactive, ref, watch } from 'vue'
import type { ColDef } from 'ag-grid-community'
import GlobalGridCell from '../../../Components/DataGrid/GlobalGridCell.vue'
const GlobalGridTemplates = defineAsyncComponent(() => import('../../../Components/DataGrid/GlobalGridTemplates.vue'))
import DomesticGridActionCell from './DomesticGridActionCell.vue'
import DomesticGridPendingCell from './DomesticGridPendingCell.vue'
import DomesticGridPendingSkuCell from './DomesticGridPendingSkuCell.vue'
import DomesticSkuSalesLink from './DomesticSkuSalesLink.vue'
import DomesticGridOrderLiquidCell from './DomesticGridOrderLiquidCell.vue'
import DomesticGridPendingRouteCell from './DomesticGridPendingRouteCell.vue'
import GridBatchFooterControls from '../../../Components/DataGrid/GridBatchFooterControls.vue'
import type { FieldGroups } from '../../../Components/DataGrid/gridFieldCatalog'
import { gridColumn, useGlobalGridListAdapter, type GridListRow } from '../../../Components/DataGrid/useGlobalGridListAdapter'
import { useAccountGridPreferences } from '../../../Composables/useAccountGridPreferences'
const GlobalGrid = defineAsyncComponent(() => import('../../../Components/DataGrid/GlobalGrid.vue'))
import { publishGlobalFeedback } from '../../../lib/globalFeedback'
import { downloadLogisticsExport, downloadConfirmedStockout } from '../../../lib/downloadLogisticsExport'
import { currentCsrfHeaders } from '../../../lib/csrfHeaders'
import AuthenticatedLayout from '../../../Layouts/AuthenticatedLayout.vue'
import { pilotPageLayout } from '../../../lib/workspaceKeepAlivePilot'
const PageLayout = pilotPageLayout(AuthenticatedLayout)
const inPilotHost = PageLayout !== AuthenticatedLayout
import { useWorkspaceActivity } from '../../../lib/workspaceActivity'
const workspaceActivity = useWorkspaceActivity()
import OrderWorkflowStatusPill from '../../../Components/Orders/OrderWorkflowStatusPill.vue'
import OrderWorkflowGridCell from '../../../Components/Orders/OrderWorkflowGridCell.vue'
import OrderWarehouseRouteSelect from '../../../Components/Orders/OrderWarehouseRouteSelect.vue'
import OrderWarehouseRouteGridCell from '../../../Components/Orders/OrderWarehouseRouteGridCell.vue'
import CompactWorkspaceToolbar from '../../../Components/UI/CompactWorkspaceToolbar.vue'
import CompactWorkspaceHelp from '../../../Components/UI/CompactWorkspaceHelp.vue'
import DomesticGridSelectFilter from './DomesticGridSelectFilter.vue'

type Item = { sku:string|null; sales_url?:string|null; quantity:number; has_liquid?:boolean; material_full_name?:string|null; barcode_69?:string|null }
type PurchaseLine = { id:number; sku:string; quantity:number; purchase_quantity:number; purchase_url:string|null; purchase_size:string|null; received_quantity:number; received_sku:string|null }
type PurchaseInfo = { id:number; number:string; status:string; carrier:string|null; tracking_number:string|null; received_at:string|null; released_at:string|null; items:PurchaseLine[] }
type Row = {
  line:number; order_id:number; paid_date:string|null; paid_date_source?:string|null; amount?:string|null; amount_currency?:string|null; amount_source?:string|null; erp_order_id:string|null; contact_user_name?:string|null; order_url:string; source_type?:string; tracking_sync_status?:string|null; tracking_sync_reason?:string|null; tracking_sync_verified_at?:string|null
  workflow_status_projection?:{ code:string; zh:string; en:string; color:string; source:string; mutable?:boolean }; workflow_revision?:number; can_edit_workflow_status?:boolean; workflow_status_options?:{code:string;zh:string;en:string;color:string;mutable:boolean}[]; order_kind?:string; routing_warehouse?:{code:string;name:string;source:string;revision:number}
  recipient_name:string|null; phone:string|null; recipient_customs_id?:string|null; country:string|null; state:string|null; city:string|null; postal_code:string|null
  carrier:string|null; service:string|null; carrier_selection_source?:string|null; carrier_ready?:boolean; tracking_number:string|null; shipment_status:string|null; shipped_at:string|null
  speeda_dispatch?:{status:string;failure_code?:string|null;provider_order_no?:string|null}|null
  speeda_readback?:{status:string;checked_at:string;fulfillment_status?:string}|null
  procurement?:PurchaseInfo|null
  review_status:'approved'|'pending'|'stockout'|'conflict'; exception_type?:string; exception_reason?:string; export_blockers:string[]; items:Item[]; has_liquid?:boolean; liquid_skus?:string[]
}
type PageRows = { data:Row[]; current_page:number; last_page:number; per_page?:number; total:number }
type PreviewRow = { row:number; order_id:number|null; order_number:string; erp_order_id?:string|null; tracking_number:string; carrier:string; provider_status:string|null; status:string; message:string }
type Preview = { token:string; rows:PreviewRow[]; apply_count:number; noop_count:number; blocked_count:number; risk_count?:number }
type ProviderStatus = Record<'4px'|'weship',{export_ready:boolean;return_ready:boolean;label:string;note?:string;reason?:string}>
type CarrierOption = {value:string;label:string;default_service_value?:string|null;services:{value:string;label:string;name_zh?:string|null}[]}

const externalMaterialColumns = useAccountGridPreferences<'material_full_name'>({
  namespace: 'grid.procurement.external.material.v1',
  definitions: [{key: 'material_full_name', label: '库存表名称', defaultVisible: true}],
})
const showExternalMaterial = computed(() => externalMaterialColumns.visibleColumns.value
  .some(column => column.key === 'material_full_name'))

const props = withDefaults(defineProps<{
  billingManagerEntry?:boolean; billingManagerEnabled?:boolean;
  orderFields?:OrderFieldRegistryProjection|null
  orderRegistryPilotEnabled?:boolean
  view:string; rows:PageRows; viewCounts:Record<string,number>; canOperate:boolean; canReview:boolean; canLogisticsView?:boolean; canProcurementOperate?:boolean; canProcurementRelease?:boolean; canArchive?:boolean; canTrackingSync?:boolean
  trackingImportProvider:'4px'|'weship'|'generic'|null; trackingImportPreview:Preview|null; providerStatus:ProviderStatus
  carrierOptions:CarrierOption[]
  speedaDispatch?:{enabled:boolean;label_enabled:boolean;readback_apply_enabled?:boolean;readback_poll_enabled?:boolean;tracking_confirmation_enabled?:boolean;reference_auto_enabled?:boolean}
  globalGridPilotAvailable?:boolean
  globalGridPilotEnabled?:boolean
  gridSearch?:string
  gridFilters?:Record<string,string>
  canEditWorkflowStatus?:boolean
  workflowStatusOptions?:{code:string;en:string;zh:string;color:string;mutable:boolean}[]
  warehouseRouteOptions?:{code:string;name:string}[]
  canEditWarehouseRoute?:boolean
}>(),{canLogisticsView:true})

const isHeld = (row:Row) => ['missing_info','domestic_hold_tracking_stockout'].includes(row.workflow_status_projection?.code??'')
const canResumeHold = (row:Row) => isHeld(row) && !!row.workflow_status_options?.some(o=>o.code==='resume_domestic_hold'&&o.mutable)
const resumeHoldBusy = ref<number|null>(null)
const resumeHold = async (row:Row) => {
  if (!canResumeHold(row) || resumeHoldBusy.value!==null) return
  resumeHoldBusy.value=row.order_id
  try {
    await axios.patch('/orders/'+row.order_id+'/workflow-status',{
      workflow_status:'resume_domestic_hold',expected_workflow_revision:row.workflow_revision??0,
    },{headers:currentCsrfHeaders()})
    publishGlobalFeedback({state:'SUCCESS',title:'恢复待发货',message:'订单已移回待发货队列。'})
    router.reload({only:props.orderFields?['rows','viewCounts','orderFields']:['rows','viewCounts']})
  } catch(error) {
    const message=axios.isAxiosError(error)?String(error.response?.data?.message??'恢复失败，请刷新后重试。'):'恢复失败，请刷新后重试。'
    publishGlobalFeedback({state:'ERROR',title:'恢复待发货失败',message})
  } finally {resumeHoldBusy.value=null}
}
const exceptionBusy=ref<number|null>(null)
async function resolveWarehouseException(row:Row) {
  if(!props.canOperate||exceptionBusy.value!==null)return
  exceptionBusy.value=row.order_id
  try {
    const response=await withManualBusinessRisk('订单 '+(row.erp_order_id??row.order_id),{expected_workflow_revision:row.workflow_revision??0,risk_protocol:true},
      data=>axios.post('/logistics/orders/'+row.order_id+'/resolve-workbench-exception',data,{headers:currentCsrfHeaders()}))
    if(!response)return
    publishGlobalFeedback({state:'SUCCESS',title:'解除异常',message:response.data.message})
    router.reload({only:props.orderFields?['rows','viewCounts','orderFields']:['rows','viewCounts']})
  } catch(error) {
    publishGlobalFeedback({state:'BLOCKED',title:'异常尚未解除',message:axios.isAxiosError(error)?String(error.response?.data?.message??'请核对订单状态。'):'请核对订单状态。'})
  } finally {exceptionBusy.value=null}
}
type BulkChoice = {value:string; label:string; reasonRequired?:boolean}
const selectedBulkOrderIds = ref<number[]>([])
const speedaBusy=ref(false)
type SpeedaReadbackRow = {order_id:number;status:string;tracking_number?:string;transfer_number?:string;provider_order_id?:string;review_token?:string|null}
const speedaResults=ref<SpeedaReadbackRow[]>([])
const speedaLabel=(row:Row)=>{
  if(row.carrier!=='4PX')return '不适用'
  const state=row.speeda_dispatch?.status
  if(state==='in_flight')return '推单结果待核实'
  if(state==='tracking_verified')return '单号已核实 · 待发货'
  if(state==='oms_unverified')return '已获建单回执 · 待核实'
  if(state==='exception')return '异常 · 核对原单'
  if(row.speeda_readback?.fulfillment_status)return speedaStatusText(row.speeda_readback.fulfillment_status)
  if(row.tracking_number)return '已有单号'
  return row.speeda_readback?speedaStatusText(row.speeda_readback.status):'等待查询'
}
const speedaScope=computed(()=>props.rows.data.filter(row=>row.carrier==='4PX'&&(!selectedBulkOrderIds.value.length||selectedBulkOrderIds.value.includes(row.order_id))).map(row=>row.order_id))
const speedaStatusText=(status:string)=>({
  matched:props.speedaDispatch?.reference_auto_enabled?'原单号匹配 · 等待自动回填':'已查询到单号 · 账户身份待核对',not_confirmed:'速达暂未确认',waiting_tracking:'已查到订单 · 等待单号',provider_error:'速达订单异常（402）· 请核对',
  tracking_conflict:'单号冲突 · 请核对',manual_review:'多个单号 · 请核对',blocked:'未满足待发货条件',
  reference_conflict:'订单号冲突',reference_invalid:'订单号无效',saved:'已回填 · 待发货',noop:'已有相同单号',
  auto_shipped:'已核实交运',tracking_confirmed:'速达规则自动确认 · 官网待同步',awaiting_handoff:'已有回执 · 等待实际交运',handoff_identity_conflict:'交运身份冲突 · 请核对',handoff_contract_unverified:'交运凭据规则待核实',handoff_account_unverified:'账户订单待核实',handoff_blocked:'自动发货受阻 · 请核对',tracking_not_saved:'等待单号回填',tracking_unverified:'单号待核实',auto_saved:'自动回填 · 待发货',auto_already_applied:'已处理 · 不重复回填',auto_identity_unverified:'账户身份待核对',auto_blocked:'自动回填受阻 · 请核对',
} as Record<string,string>)[status]??'结果待核对'
const querySpeeda=async()=>{
  if(!props.canOperate||props.view!=='pending'||speedaBusy.value||!speedaScope.value.length)return
  speedaBusy.value=true
  speedaResults.value=[]
  const ids=[...speedaScope.value]
  try{
    for(let i=0;i<ids.length;i+=25){
      const response=await axios.post('/logistics/china/speeda/readback',{order_ids:ids.slice(i,i+25)},{headers:{...currentCsrfHeaders(),Accept:'application/json'}})
      speedaResults.value.push(...(response.data.rows??[]))
    }
  }catch(error){
    publishGlobalFeedback({state:'BLOCKED',title:'速达查询未全部完成',message:'已取得的结果保留；未修改 ERP，请稍后重试。'})
  }finally{speedaBusy.value=false}
}
const applySpeeda=async(result:SpeedaReadbackRow)=>{
  if(!props.canOperate||!props.speedaDispatch?.readback_apply_enabled||props.view!=='pending'||speedaBusy.value||result.status!=='matched'||!result.review_token||!result.tracking_number)return
  if(!window.confirm('请确认已在本公司速达账号中核对订单 '+speedaOrderLabel(result.order_id)+' 及单号 '+result.tracking_number+' 完全一致。'+(props.speedaDispatch?.tracking_confirmation_enabled?'按速达规则确认发货并加入官网同步，不代表已核实实物交运。':'本操作只保存单号，不确认发货。')))return
  speedaBusy.value=true
  try{
    const response=await axios.post('/logistics/china/orders/'+result.order_id+'/speeda-readback-apply',{review_token:result.review_token,verified_tracking:result.tracking_number,account_reviewed:true},{headers:{...currentCsrfHeaders(),Accept:'application/json'}})
    result.status=response.data.status
    router.reload({only:['rows']})
  }catch(error){
    publishGlobalFeedback({state:'BLOCKED',title:'速达回填未完成',message:'请重新查询并核对；不覆盖现有不同单号。'})
  }finally{speedaBusy.value=false}
}
const speedaOrderLabel=(id:number)=>props.rows.data.find(row=>row.order_id===id)?.erp_order_id??String(id)
const selectedExportQuery = computed(() => new URLSearchParams(
  selectedBulkOrderIds.value.map(id => ['order_ids[]', String(id)]),
).toString())
const bulkBusy = ref(false)
const stockoutExportBusy=ref(false)
const exportStockout=async(ids:number[],merged=false)=>{
  if(!props.canOperate||props.view!=='stockout'||!ids.length||stockoutExportBusy.value)return
  stockoutExportBusy.value=true
  try{await downloadConfirmedStockout([...ids],merged)}finally{stockoutExportBusy.value=false}
}

const isDailyProviderView = (view:string)=>['today','today-4px','today-weship'].includes(view)
const isAllDomesticView = (view:string)=>view==='all'
const isProviderWorkView = (view:string)=>isDailyProviderView(view)||isAllDomesticView(view)
const bulkOptions = computed<BulkChoice[]>(()=>{
  const result:BulkChoice[] = []
  if (props.canReview && props.view==='review') {
    result.push({value:'approve',label:'批量通过'},{value:'stockout',label:'批量缺货'},
      {value:'reject',label:'批量驳回',reasonRequired:true})
  }
  if (props.canReview && props.view==='stockout') result.push({value:'restock',label:'批量已到货-可发货'})
  if (props.canReview && ['review','stockout','pending'].includes(props.view)) {
    result.push({value:'force_return_allocation',label:'批量到待分仓'})
  }
  // Reuse the existing single footer; only previously eligible shipped Woo
  // orders may be sent to the existing tracking-sync endpoint.
  if (props.canTrackingSync && isProviderWorkView(props.view) && props.rows.data.some(row=>
    selectedBulkOrderIds.value.includes(row.order_id) && eligibleForBatchTracking(row))) {
    result.push({value:'sync-tracking',label:'批量同步官网物流'})
  }
  if (props.canOperate && props.view==='pending') result.push({value:'confirm-ship',label:'批量确认发货'})
  if (props.canArchive && props.view!=='frozen') result.push({value:'archive',label:'批量归档'})
  return result
})
const onBulkSelectionChanged = (rows:GridListRow[])=>{
  selectedBulkOrderIds.value=[...new Set(rows.map(row=>Number(row.id)).filter(id=>Number.isSafeInteger(id)&&id>0))]
}
watch(()=>[props.view,props.rows.current_page,props.rows.per_page,props.gridSearch,props.gridFilters],()=>{
  speedaResults.value=[]
  selectedBulkOrderIds.value=[]
})
watch(()=>props.rows.data, rows=>{
  const present=new Set(rows.map(row=>row.order_id))
  selectedBulkOrderIds.value=selectedBulkOrderIds.value.filter(id=>present.has(id))
})
const domesticGridSearch = ref(props.gridSearch ?? '')
watch(() => props.gridSearch, value => { domesticGridSearch.value=value??'' })
const searchDomesticGrid = (value:string) => { domesticGridSearch.value=value; gridNavigation.search(value) }
const activeOperationId = ref<number|null>(null)
const showBatchLegacyOperations = ref(false)
const gridNavigation = useGlobalGridListAdapter({
  path:props.view==='outsource' ? '/purchase/external' : '/logistics/china',
  enabled:()=>!!props.globalGridPilotEnabled,
  search:()=>domesticGridSearch.value,
  pageSize:()=>props.rows.per_page??50,
  context:()=>props.view==='outsource' ? {} : {view:props.view,...Object.fromEntries(Object.entries(props.gridFilters??{}).filter(([key,value])=>value&&(key==='contact'||isAllDomesticView(props.view))).map(([key,value])=>['filter_'+key,value]))},
})
const allGridFilterColumns=['contact','status','warehouse_route','review','sku','carrier','service','shipment_status','tracking','recipient','destination']
const allGridFilterValues = computed(()=>Object.fromEntries(allGridFilterColumns.map(key=>[key,props.gridFilters?.[key]??''])))
const selectFilter = (options:{value:string;label:string}[],placeholder:string)=>({
  floatingFilterComponent:DomesticGridSelectFilter,
  floatingFilterComponentParams:{options,placeholder},
})
function filterAllDomestic({colId,value}:{colId:string;value:string}){
  if(!allGridFilterColumns.includes(colId)||(!isAllDomesticView(props.view)&&colId!=='contact'))return
  router.get('/logistics/china',{
    view:props.view,global_grid:'1',per_page:props.rows.per_page??50,page:1,
    ...Object.fromEntries(Object.entries(props.gridFilters??{}).filter(([,filter])=>filter).map(([key,filter])=>['filter_'+key,filter])),
    ...(domesticGridSearch.value.trim()?{search:domesticGridSearch.value.trim()}:{}),
    ['filter_'+colId]:value||undefined,
  },{preserveScroll:true,preserveState:true,replace:true})
}
const inlineCarrierOptions=ref<CarrierOption[]>([])
const carrierCatalog=computed(()=>{
  const result=new Map(props.carrierOptions.map(carrier=>[carrier.value.toLowerCase(),carrier]))
  for(const carrier of inlineCarrierOptions.value)result.set(carrier.value.toLowerCase(),carrier)
  return [...result.values()]
})
const inlineCarrierOpen=ref(false)
const inlineCarrierSaving=ref(false)
const inlineCarrierForm=ref({name:'',name_en:''})
const inlineCarrierError=ref('')
let onInlineCarrierCreated:((carrier:CarrierOption)=>void)|null=null
const openInlineCarrier=(onCreated:(carrier:CarrierOption)=>void)=>{
  if(!props.canOperate)return
  onInlineCarrierCreated=onCreated
  inlineCarrierForm.value={name:'',name_en:''}
  inlineCarrierError.value=''
  inlineCarrierOpen.value=true
}
const closeInlineCarrier=()=>{
  if(inlineCarrierSaving.value)return
  inlineCarrierOpen.value=false
  onInlineCarrierCreated=null
}
const submitInlineCarrier=async()=>{
  if(!props.canOperate||inlineCarrierSaving.value)return
  const name=inlineCarrierForm.value.name.trim()
  inlineCarrierError.value=''
  if(!name){inlineCarrierError.value='请填写物流商名称。';return}
  inlineCarrierSaving.value=true
  try{
    const response=await axios.post<{carrier:CarrierOption}>('/logistics/carriers',{
      name,name_en:inlineCarrierForm.value.name_en.trim()||null,
    },{headers:{Accept:'application/json'}})
    const created=response.data.carrier
    if(!created?.value||!created.services?.some(service=>service.value==='默认')){
      throw new Error('新增结果缺少默认服务，请刷新后检查物流商配置。')
    }
    inlineCarrierOptions.value=[...inlineCarrierOptions.value.filter(row=>row.value!==created.value),created]
    const onCreated=onInlineCarrierCreated
    inlineCarrierOpen.value=false
    onInlineCarrierCreated=null
    onCreated?.(created)
  }catch(error){
    if(axios.isAxiosError(error)){
      const data=error.response?.data as {message?:string;errors?:Record<string,string[]>}|undefined
      inlineCarrierError.value=data?.errors?.name?.[0]??data?.errors?.name_en?.[0]??data?.message??'添加失败，请重试。'
    }else inlineCarrierError.value=error instanceof Error?error.message:'添加失败，请重试。'
  }finally{inlineCarrierSaving.value=false}
}
const displayCarrier = (carrier:string|null|undefined) => carrierCatalog.value.find(item=>item.value.toLowerCase()===(carrier??'').toLowerCase())?.label ?? carrier ?? '—'
const nativeOperationRows = computed(()=>!props.globalGridPilotEnabled || showBatchLegacyOperations.value
  ? props.rows.data : props.rows.data.filter(row=>row.order_id===activeOperationId.value))
const domesticGridRows = computed<GridListRow[]>(()=>props.rows.data.map(row=>({
  id:row.order_id,
  line:row.line,
  order_number:row.erp_order_id??'—',contact_user_name:row.contact_user_name??'未分配',
  order_url:row.order_url,
  workflow_status:row.workflow_status_projection?.zh ?? '—',
  routing_warehouse:row.routing_warehouse,
  routing_warehouse_name:row.routing_warehouse?.name??'未分仓',
  can_edit_warehouse_route:Boolean(props.canEditWarehouseRoute)&&!isHeld(row),
  workflow_status_projection:row.workflow_status_projection,
  workflow_revision:row.workflow_revision??0,
  can_edit_workflow_status:Boolean(row.can_edit_workflow_status),
  workflow_status_options:row.workflow_status_options,
  order_kind:row.order_kind,
  exception_type:row.exception_type??'—',
  exception_reason:row.exception_reason??'—',
  review_status:row.review_status==='approved'?'已通过':row.review_status==='stockout'?'缺货':row.review_status==='conflict'?'状态待对账':'待审核',
  shipment_status:row.shipment_status??'',
  paid_date:row.paid_date??'—',
  sku:row.items.map(orderSkuLabel).join(' / ') || '—',
  sku_items:row.items,
  has_liquid:Boolean(row.has_liquid),
  liquid_skus:row.liquid_skus??[],
  material_full_name:orderMaterialNames(row.items),
  barcode_69:row.items.map(item=>item.barcode_69?.trim() || '—').join(' / ') || '—',
  country:row.country??'',
  source_type:row.source_type??'',
  tracking_sync_code:row.tracking_sync_status??'',
  tracking_sync_reason:row.tracking_sync_reason??'',

  quantity:row.items.map(item=>item.quantity).join(' / ') || '—',
  amount:row.amount!==null&&row.amount!==undefined ? row.amount+' '+(row.amount_currency??'USD'):'—',
  speeda_dispatch:speedaLabel(row),
  export_status:row.export_blockers.length ? row.export_blockers.join(' / '):'可导出',
  carrier:displayCarrier(row.carrier),
  service:row.service??'—',
  tracking_number:row.tracking_number??'—',
  recipient_name:row.recipient_name??'—',
  phone:row.phone??'缺电话',
  recipient_customs_id:row.recipient_customs_id?.trim() || '—',
  destination:[row.country ? orderCountryLabel(row.country) : null,row.state,row.city].filter(Boolean).join(' / ')||'—',
  tracking_sync_status:row.source_type==='woocommerce'?trackingLabel(row.tracking_sync_status):'—',
})))
const domesticActionDefinitions=computed<GridActionDefinition[]>(()=>{
  const d=(id:string,label:string)=>({id,label,legacyVisible:true})
  if(props.view==='exceptions')return [...(props.canOperate?[d('resolve_exception','解除异常')]:[]),d('view_order','查看订单')]
  if(props.view==='review')return props.canReview?[d('approve','通过'),d('stockout','缺货'),d('reject','驳回')]:[]
  if(props.view==='stockout')return [...(props.canReview?[d('restock','已到货-可发货'),d('return_allocation','进待分仓')]:[]),...(props.canOperate?[d('record_tracking','录入真实物流')]:[])]
  if(props.view==='frozen')return [d('resume_hold','恢复待发货')]
  if(isDailyProviderView(props.view))return [...(props.canReview?[d('reopen_review','重新审核')]:[]),...(props.canTrackingSync?[d('sync_tracking','同步官网物流')]:[])]
  if(props.view==='pending'||isAllDomesticView(props.view))return [
    ...(props.view==='pending'&&props.canOperate&&props.speedaDispatch?.label_enabled?[d('download_label','下载面单')]:[]),
    ...(props.canOperate?[d('fill_logistics','填写物流'),d('confirm_shipment','确认发货')]:[]),
    ...(props.canReview?[d('reopen_review','重新审核'),...(props.view==='pending'?[d('reject','驳回')]:[])]:[]),
    ...(props.canTrackingSync?[d('sync_tracking','同步官网物流')]:[]),
  ]
  return props.canOperate?[d('native_operation','原操作')]:[]
})
const domesticActionChoices=ref<GridActionChoice[]>(resolveGridActionChoices(domesticActionDefinitions.value))
const pendingHasSyncAction = computed(()=>props.view==='pending' && props.canTrackingSync
  && props.rows.data.some(row=>eligibleForTracking(row)))
const domesticGridSettingsVersion = computed<1|2>(()=>props.view==='outsource'?1:2)
const domesticGridFieldGroups:FieldGroups={
  '订单信息':['line','order','contact','status','warehouse_route','review','paid_date'],
  '商品信息':['sku','material_full_name','quantity','amount','barcode_69'],
  '物流信息':['export','carrier','service','shipment_status','tracking','sync','speeda_dispatch'],
  '收件信息':['recipient','phone','recipient_customs_id','destination'],
  '异常与操作':['exception_type','exception_reason','actions'],
}
const domesticGridColumns = computed<ColDef<GridListRow>[]>(()=>[
  gridColumn({colId:'line',field:'line',headerName:'#',width:74}),
  gridColumn({colId:'order',field:'order_number',headerName:'ERP 订单',width:props.view==='pending'?252:186,
    cellRenderer:props.view==='pending'?DomesticGridOrderLiquidCell:GlobalGridCell,
    cellRendererParams:props.view==='pending'?{showLiquid:true}:{mode:'link',hrefFor:(r:GridListRow)=>r.order_url}}),
  gridColumn({colId:'contact',field:'contact_user_name',headerName:'订单联络人',width:145}),
  gridColumn({colId:'status',field:'workflow_status',headerName:'订单状态',width:182,
    ...selectFilter(['pending_review','sending','domestic_hold_tracking_stockout','missing_info','out_of_stock','sent','shipping','completed','progress_conflict','partially_shipped']
      .map(code=>({value:code,label:props.workflowStatusOptions?.find(item=>item.code===code)?.zh??code})),'全部状态'),
    cellRenderer:OrderWorkflowGridCell,
    cellRendererParams:{workflowStatusOptions:props.workflowStatusOptions??[],canEditWorkflowStatus:props.canEditWorkflowStatus??false}}),
  gridColumn({colId:'warehouse_route',field:'routing_warehouse_name',headerName:'所属分仓',width:192,
    ...selectFilter((props.warehouseRouteOptions??[]).map(item=>({value:item.code,label:item.name})),'全部分仓'),
    cellRenderer:OrderWarehouseRouteGridCell,
    cellRendererParams:{warehouseRouteOptions:props.warehouseRouteOptions??[],
      canEditWarehouseRoute:props.canEditWarehouseRoute??false}}),
  ...(props.view==='exceptions'?[
    gridColumn({colId:'exception_type',field:'exception_type',headerName:'异常类型',width:126}),
    gridColumn({colId:'exception_reason',field:'exception_reason',headerName:'异常原因',width:295,
      tooltipField:'exception_reason'}),
  ]:[]),
  gridColumn({colId:'review',field:'review_status',headerName:'审核',width:120,
    ...selectFilter([{value:'approved',label:'已通过'},{value:'pending',label:'待审核'},{value:'stockout',label:'缺货'},{value:'conflict',label:'状态待对账'}],'全部审核'),
    cellRenderer:GlobalGridCell,cellRendererParams:{mode:'badge'}}),
  gridColumn({colId:'paid_date',field:'paid_date',headerName:'成交日期',width:135}),
  gridColumn({colId:'sku',field:'sku',headerName:'SKU',width:['pending','today','today-4px','today-weship'].includes(props.view)?230:178,
    ...(props.view!=='outsource'?{
      cellRenderer:DomesticGridPendingSkuCell,
      cellRendererParams:{
        showBarcodeControls:['pending','today','today-4px','today-weship'].includes(props.view),
        showBarcode:(id:number)=>{
          const source=props.rows.data.find(item=>item.order_id===id)
          if(source)void showBarcode(source)
        },
        preview:(id:number)=>barcodePreview.value?.orderId===id?barcodePreview.value.items:null,
        error:(id:number)=>barcodeErrorOrderId.value===id?barcodeError.value:'',
        loading:()=>barcodeLoading.value,
      },
    }:{}),
  }),
  gridColumn({colId:'material_full_name',field:'material_full_name',headerName:'库存表名称',width:310,
    hide:true,tooltipField:'material_full_name'}),
  gridColumn({colId:'quantity',field:'quantity',headerName:'数量',width:100}),
  gridColumn({colId:'amount',field:'amount',headerName:'金额',width:134}),
  gridColumn({colId:'barcode_69',field:'barcode_69',headerName:'69码',width:180,hide:true,tooltipField:'barcode_69'}),
  gridColumn({colId:'export',field:'export_status',headerName:'导出状态',width:175}),
  gridColumn({colId:'carrier',field:'carrier',headerName:'物流商',width:156,
    ...selectFilter(carrierCatalog.value.map(item=>({value:item.value,label:item.label})),'全部物流商'),
    ...(props.view==='pending'?{cellRenderer:DomesticGridPendingRouteCell,cellRendererParams:{
      source:(id:number)=>props.rows.data.find(item=>item.order_id===id),
      carrierOptions:props.carrierOptions,getCarrierOptions:()=>carrierCatalog.value,
      openCarrierCreate:openInlineCarrier,canOperate:props.canOperate,
      carrierBusy:(id:number)=>!!carrierBusy.value[id],
      saveCarrier:(id:number,carrier:string,service:string)=>{
        const row=props.rows.data.find(item=>item.order_id===id)
        if(!row||!canQuickShip(row))return
        carrierDrafts.value[id]={carrier,service}
        saveCarrier(row)
      },
    }}:{}),
  }),
  gridColumn({colId:'service',field:'service',headerName:'服务',width:200,
    ...(props.view==='pending'?{cellRenderer:DomesticGridPendingRouteCell,cellRendererParams:{
      source:(id:number)=>props.rows.data.find(item=>item.order_id===id),
      carrierOptions:props.carrierOptions,getCarrierOptions:()=>carrierCatalog.value,
      openCarrierCreate:openInlineCarrier,canOperate:props.canOperate,
      carrierBusy:(id:number)=>!!carrierBusy.value[id],
      saveCarrier:(id:number,carrier:string,service:string)=>{
        const row=props.rows.data.find(item=>item.order_id===id)
        if(!row||!canQuickShip(row))return
        carrierDrafts.value[id]={carrier,service}
        saveCarrier(row)
      },
    }}:{}),
  }),
  gridColumn({colId:'shipment_status',field:'shipment_status',headerName:'发货状态',width:130,
    ...selectFilter([{value:'pending',label:'待发货'},{value:'shipped',label:'已发货'},{value:'completed',label:'已完成'},{value:'exception',label:'异常'}],'全部发货状态'),
  }),
  ...(props.view==='pending'?[gridColumn({colId:'speeda_dispatch',field:'speeda_dispatch',headerName:'4PX API',width:170})]:[]),
  gridColumn({colId:'tracking',field:'tracking_number',headerName:'Tracking',width:186}),
  gridColumn({colId:'recipient',field:'recipient_name',headerName:'收件人',width:140}),
  gridColumn({colId:'phone',field:'phone',headerName:'电话',width:150}),
  ...(props.view==='outsource'?[]:[gridColumn({colId:'recipient_customs_id',field:'recipient_customs_id',headerName:'收件税号',width:180})]),
  gridColumn({colId:'destination',field:'destination',headerName:'国家 / 地区',width:230}),
  gridColumn({colId:'sync',field:'tracking_sync_status',headerName:'官网同步',width:140}),
  gridColumn({colId:'actions',field:'id',headerName:'操作',
    width:props.view==='review'?185:props.view==='stockout'?248:props.view==='pending'?(props.canReview?314:170)+(pendingHasSyncAction.value?105:0):isAllDomesticView(props.view)?116:isDailyProviderView(props.view)?(props.canReview&&props.canTrackingSync?242:170):210,
    minWidth:props.view==='review'?185:props.view==='stockout'?240:props.view==='pending'?(props.canReview?308:166)+(pendingHasSyncAction.value?105:0):isAllDomesticView(props.view)?100:isDailyProviderView(props.view)?(props.canReview&&props.canTrackingSync?235:162):190,
    maxWidth:props.view==='review'?190:props.view==='stockout'?260:props.view==='pending'?(props.canReview?322:175)+(pendingHasSyncAction.value?105:0):isAllDomesticView(props.view)?130:isDailyProviderView(props.view)?(props.canReview&&props.canTrackingSync?250:178):210,
    pinned:'right',
    cellRenderer:props.view==='exceptions'?GlobalGridCell:(props.view==='pending'||isAllDomesticView(props.view))?DomesticGridPendingCell:DomesticGridActionCell,
    cellRendererParams:props.view==='exceptions'?{
      mode:'actions',
      actionDefinitions:domesticActionDefinitions.value,getActionChoices:()=>domesticActionChoices.value,
      actionsFor:(row:GridListRow)=>[...(props.canOperate?[{id:'resolve_exception',label:'解除异常',onClick:()=>{const source=props.rows.data.find(item=>item.order_id===Number(row.id));if(source)void resolveWarehouseException(source)}}]:[]),{id:'view_order',label:'查看订单',href:String(row.order_url??'')}],
    }:{
      compactActions:isAllDomesticView(props.view),
      actionDefinitions:domesticActionDefinitions.value,
      getActionChoices:()=>domesticActionChoices.value,
      isHeld:(id:number)=>{const row=props.rows.data.find(item=>item.order_id===id);return !!row&&isHeld(row)},
      canResumeHold:(id:number)=>{const row=props.rows.data.find(item=>item.order_id===id);return !!row&&canResumeHold(row)},
      resumeHold:(id:number)=>{const row=props.rows.data.find(item=>item.order_id===id);if(row)void resumeHold(row)},
      holdBusy:()=>resumeHoldBusy.value!==null,
      carrierOptions:props.carrierOptions,
      getCarrierOptions:()=>carrierCatalog.value,
      openCarrierCreate:openInlineCarrier,
      canTrackingSync:props.canTrackingSync,
      syncEligible:(id:number)=>{
        const row=props.rows.data.find(item=>item.order_id===id)
        return !!row&&eligibleForTracking(row)
      },
      syncBusy:()=>trackingBusy.value,
      syncTracking:(id:number)=>{
        const row=props.rows.data.find(item=>item.order_id===id)
        if(row&&props.canTrackingSync&&eligibleForTracking(row))pushTracking([id],true)
      },
      speedaLabelUrl:(id:number)=>{
        const row=props.rows.data.find(item=>item.order_id===id)
        return props.view==='pending'&&props.canOperate&&props.speedaDispatch?.label_enabled&&row?.carrier==='4PX'&&row.tracking_number?'/logistics/china/orders/'+id+'/speeda-label':null
      },
      source:(id:number)=>props.rows.data.find(item=>item.order_id===id),
      carrierBusy:(id:number)=>!!carrierBusy.value[id],
      trackingBusy:(id:number)=>!!inlineBusy.value[id],
      feedback:(id:number)=>carrierErrors.value[id]||inlineErrors.value[id]||carrierSaved.value[id]||inlineSaved.value[id]||'',
      saveCarrier:(id:number,carrier:string,service:string)=>{
        const row=props.rows.data.find(item=>item.order_id===id)
        if(!row||!canQuickShip(row))return
        carrierDrafts.value[id]={carrier,service}
        saveCarrier(row)
      },
      saveTracking:(id:number,tracking:string)=>{
        const row=props.rows.data.find(item=>item.order_id===id)
        if(!row||!canQuickShip(row))return
        inlineTracking.value[id]=tracking
        saveInlineTracking(row)
      },
      confirmShip:(id:number,tracking:string)=>{
        const row=props.rows.data.find(item=>item.order_id===id)
        if(!row||!canQuickShip(row))return
        inlineTracking.value[id]=tracking
        confirmInlineShip(row)
      },
      reopenPending:(id:number)=>{
        const row=props.rows.data.find(item=>item.order_id===id)
        if(row && props.canReview && row.shipment_status==='pending' && row.review_status==='approved')reopen(row)
      },
      rejectPending:(id:number)=>{
        const row=props.rows.data.find(item=>item.order_id===id)
        if(row && props.canReview && row.shipment_status==='pending' && ['pending','approved'].includes(row.review_status))openReject(row)
      },
      reviewBusy:()=>reviewBusy.value,
      view:props.view, canReview:props.canReview, canOperate:props.canOperate,
      get busy(){return reviewBusy.value},
      native:(row:GridListRow)=>openNativeOperation(Number(row.id)),
      canRiskTracking:(id:number)=>{const row=props.rows.data.find(item=>item.order_id===id);return !!row&&canQuickShip(row)},
      approve:(row:GridListRow)=>sourceAction(row,source=>decide(source,'approve')),
      stockout:(row:GridListRow)=>sourceAction(row,source=>decide(source,'stockout')),
      restock:(row:GridListRow)=>sourceAction(row,source=>restock(source)),
      returnAllocation:(row:GridListRow)=>sourceAction(row,source=>returnAllocation(source)),
      reopen:(row:GridListRow)=>sourceAction(row,source=>reopen(source)),
      reject:(row:GridListRow,reason:string)=>sourceAction(row,source=>rejectInline(source,reason)),
    }}),
])
const sourceAction = (grid:GridListRow, callback:(row:Row)=>void) => {
  const row=props.rows.data.find(item=>item.order_id===Number(grid.id))
  if (row) callback(row)
}
const openNativeOperation = (id:number) => {
  activeOperationId.value=id
  showBatchLegacyOperations.value=false
  void nextTick(()=>document.querySelector('.table-wrap.orders')?.scrollIntoView({block:'start',behavior:'smooth'}))
}
const domesticPager = computed(()=>({
  current_page:props.rows.current_page,
  last_page:props.rows.last_page,
  per_page:props.rows.per_page??50,
  total:props.rows.total,
}))

const trackingSelection = ref<number[]>([])
const trackingBusy = ref(false)
const trackingFeedback = ref('')
const recoverySync = (row:Row) => row.shipment_status==='shipped' && !!row.tracking_number && !!row.carrier && !!row.shipped_at
  && ['failed','conflict','retry_wait'].includes(row.tracking_sync_status??'')
const eligibleForTracking = (row:Row) => !isHeld(row) && !!row.tracking_number?.trim() && (row.tracking_sync_status!=='conflict'||recoverySync(row)) && !['completed'].includes(row.tracking_sync_status ?? '')
const eligibleForBatchTracking = (row:Row) => !isHeld(row) && row.source_type === 'woocommerce'
  && row.shipment_status === 'shipped' && !!row.tracking_number && !!row.carrier && !!row.shipped_at
  && !['completed','conflict'].includes(row.tracking_sync_status ?? '')
const chooseTracking = (id:number, checked:boolean) => {
  trackingSelection.value = checked ? [...new Set([...trackingSelection.value, id])] : trackingSelection.value.filter(v=>v!==id)
}
const pushTracking = async (ids:number[], manualOverride = false) => {
  if (!props.canTrackingSync || !ids.length || trackingBusy.value) return
  trackingBusy.value = true
  trackingFeedback.value = ''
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
  router.post('/logistics/tracking-outbound/selected', { order_ids:ids, manual_override:manualOverride }, {
    preserveScroll:true,
    onSuccess:(page)=>{
      trackingSelection.value=[]
      if (isDailyProviderView(props.view)) selectedBulkOrderIds.value=[]
      const flash = page.props.flash as {warning?:string;error?:string;success?:string}|undefined
      trackingFeedback.value = flash?.warning || flash?.error || flash?.success || '同步请求已处理，请核对官网同步状态'
      if (isProviderWorkView(props.view)) publishGlobalFeedback({
        state:flash?.error?'ERROR':flash?.warning?'BLOCKED':'SUCCESS',
        title:'官网物流同步请求已处理',message:trackingFeedback.value,
        next:'核对最新官网同步状态；不要重复提交同一单',
      })
    },
    onError:(errors)=>{
      trackingFeedback.value=Object.values(errors).join('；')||'官网同步请求验证未通过'
      if (isProviderWorkView(props.view)) publishGlobalFeedback({
        state:'ERROR',title:'官网物流同步请求失败',message:trackingFeedback.value,
      })
    },
    onFinish:()=>{trackingBusy.value=false},
  })
}
const trackingLabel = (status:string|null|undefined) => status==='completed'?'已同步':status==='failed'?'失败':status==='retry_wait'?'待重试':status==='processing'?'同步中':status==='partial'?'部分同步':status==='conflict'?'冲突待核对':'待同步'
// Saving a Tracking draft does not ship. Physical dispatch requires explicit confirmation.
const inlineTracking = ref<Record<number,string>>({})
const inlineBusy = ref<Record<number,boolean>>({})
const inlineErrors = ref<Record<number,string>>({})
const inlineSaved = ref<Record<number,string>>({})
const trackingDraft = (row:Row):string => inlineTracking.value[row.order_id] ??= row.tracking_number ?? ''
const canQuickShip = (row:Row):boolean => !isHeld(row) && props.canOperate && ['approved','pending','stockout'].includes(row.review_status)
  && row.shipment_status === 'pending'
type CarrierDraft = {carrier:string;service:string}
const carrierDrafts = ref<Record<number,CarrierDraft>>({})
const carrierBusy = ref<Record<number,boolean>>({})
const carrierErrors = ref<Record<number,string>>({})
const carrierSaved = ref<Record<number,string>>({})
const confirmedCarrier = (row:Row):CarrierDraft => ({carrier:row.carrier ?? '',service:row.service ?? ''})
const carrierDraft = (row:Row):CarrierDraft => carrierDrafts.value[row.order_id] ??= confirmedCarrier(row)
const carrierChanged = (row:Row):boolean => {
  const saved=confirmedCarrier(row),draft=carrierDraft(row)
  return draft.carrier!==saved.carrier || draft.service!==saved.service
}
const chooseCarrier = (row:Row,event:Event) => {
  const selected=(event.target as HTMLSelectElement).value
  if(selected==='__add_carrier__'){
    ;(event.target as HTMLSelectElement).value=carrierDraft(row).carrier
    openInlineCarrier(created=>{
      if(!canQuickShip(row))return
      carrierDrafts.value[row.order_id]={carrier:created.value,service:'默认'}
      carrierErrors.value[row.order_id]=''
      carrierSaved.value[row.order_id]=''
    })
    return
  }
  carrierDrafts.value[row.order_id]={carrier:selected,service:''}
  carrierErrors.value[row.order_id]=''
  carrierSaved.value[row.order_id]=''
}
const chooseService = (row:Row,event:Event) => {
  carrierDraft(row).service=(event.target as HTMLSelectElement).value
  carrierErrors.value[row.order_id]=''
  carrierSaved.value[row.order_id]=''
}
const serviceOptions = (row:Row) => carrierCatalog.value.find(c=>c.value===carrierDraft(row).carrier)?.services ?? []
const carrierReady = (row:Row) => row.carrier_ready === true && !carrierChanged(row)
const saveCarrier = (row:Row) => {
  const draft=carrierDraft(row)
  if (!canQuickShip(row) || carrierBusy.value[row.order_id] || !draft.carrier || !draft.service || !carrierChanged(row)) return
  carrierBusy.value[row.order_id]=true
  carrierErrors.value[row.order_id]=''
  router.post('/logistics/china/orders/' + row.order_id + '/carrier-service', {...draft}, {
    preserveScroll:true,preserveState:true,
    onSuccess:()=>{delete carrierDrafts.value[row.order_id];carrierSaved.value[row.order_id]='已人工确认'},
    onError:(errors)=>{carrierErrors.value[row.order_id]=errors.carrier ?? errors.service ?? '物流商/服务保存失败'},
    onFinish:()=>{carrierBusy.value[row.order_id]=false},
  })
}
const trackingTextChanged = (row:Row) => trackingDraft(row).trim() !== (row.tracking_number ?? '')
const inlineTrackingInput = (row:Row, event:Event) => {
  inlineTracking.value[row.order_id] = (event.target as HTMLInputElement).value
  inlineErrors.value[row.order_id] = ''
  inlineSaved.value[row.order_id] = ''
}
const saveInlineTracking = async (row:Row) => {
  if (!canQuickShip(row) || inlineBusy.value[row.order_id] || !trackingTextChanged(row)) return
  inlineBusy.value[row.order_id] = true
  inlineErrors.value[row.order_id] = ''
  const tracking = trackingDraft(row).trim()
  try {
    const result=await withManualBusinessRisk('订单 '+(row.erp_order_id??row.order_id),{tracking_number:tracking||null},
      payload=>axios.post('/logistics/china/orders/'+row.order_id+'/tracking-draft',payload,{headers:{Accept:'application/json'}}))
    if(!result)return
    if(result.data?.status!=='saved')throw Error('未确认保存结果，请核对订单。')
    row.tracking_number=result.data.tracking_number??null
    inlineSaved.value[row.order_id]=tracking?'已暂存':'已清空'
    router.reload({only:['rows','viewCounts']})
  }catch(error){
    inlineErrors.value[row.order_id]=axios.isAxiosError(error)?String(error.response?.data?.errors?.tracking_number?.[0]??error.response?.data?.message??'保存失败，请核对订单。'):'保存结果未确认，请核对订单。'
  }finally{inlineBusy.value[row.order_id]=false}
}
const confirmInlineShip = async (row:Row) => {
  if (!canQuickShip(row) || inlineBusy.value[row.order_id]) return
  const tracking = trackingDraft(row).trim()
  if (!carrierReady(row)) { inlineErrors.value[row.order_id] = '请先人工确认物流商及服务类型。'; return }
  if (!tracking) { inlineErrors.value[row.order_id] = '请先填写真实发货单号。'; return }
  inlineBusy.value[row.order_id] = true
  inlineErrors.value[row.order_id] = ''
  try {
    const result=await withManualBusinessRisk('订单 '+(row.erp_order_id??row.order_id),{tracking_number:tracking},
      payload=>axios.post('/logistics/china/orders/'+row.order_id+'/quick-ship',payload,{headers:{Accept:'application/json'}}))
    if(!result)return
    if(result.data?.status!=='shipped')throw Error('未确认发货结果，请核对订单。')
    publishGlobalFeedback({state:result.data.sync_status==='handoff_failed'?'ERROR':'SUCCESS',title:'ERP 已确认真实发货',
      message:result.data.sync_status==='handoff_failed'?'发货已保存，官网同步任务登记失败，请核对。':'发货已保存，请查看实际官网同步状态。'})
    router.reload({only:['rows','viewCounts']})
  }catch(error){
    inlineErrors.value[row.order_id]=axios.isAxiosError(error)?String(error.response?.data?.errors?.tracking_number?.[0]??error.response?.data?.message??'确认发货失败，请核对订单。'):'发货结果未确认，请核对订单。'
  }finally{inlineBusy.value[row.order_id]=false}
}
const uploadInput = ref<HTMLInputElement|null>(null)
const uploadBusy = ref(false)
const applyBusy = ref(false)
const tabs = [
  ['review','待审核'], ['stockout','缺货单'], ['outsource','外采单'], ['pending','待发货'], ['frozen','冻结发货'], ['today','今日订单'],
  ['today-4px','今日速达'], ['today-weship','今日纬狮'], ['exceptions','异常订单'],
  ['all','全部国内订单'],
] as const
const visibleTabs = computed(() => props.canLogisticsView!==false ? tabs : tabs.filter(tab => tab[0]==='outsource'))
type ExternalDraft = { carrier:string; tracking_number:string; receipt_note:string; items:Record<number,{ id:number;received_sku:string;received_quantity:number;purchase_url:string;purchase_size:string;purchase_quantity:number }> }
const externalDrafts = reactive<Record<number,ExternalDraft>>({})
const externalBusy = ref<number|null>(null)
const externalReceiptOpen = ref<number|null>(null)
const externalError = ref<Record<number,string>>({})
function purchaseDraft(p:PurchaseInfo):ExternalDraft {
  return externalDrafts[p.id] ||= {
    carrier:p.carrier??'', tracking_number:p.tracking_number??'', receipt_note:'',
    items:Object.fromEntries(p.items.map(item=>[item.id,{
      id:item.id, received_sku:item.received_sku??item.sku,
      received_quantity:item.received_quantity || item.quantity,
      purchase_url:item.purchase_url??'', purchase_size:item.purchase_size??'',
      purchase_quantity:item.purchase_quantity,
    }])),
  }
}
function setPurchaseProgress(row:Row, status:string) {
  const p=row.procurement
  if(!p || externalBusy.value!==null)return
  const draft=purchaseDraft(p)
  if(status==='arrived' && draft.receipt_note.trim().length<4){
    externalError.value[p.id]='请填写工厂真实收货依据（至少4个字）'
    return
  }
  externalBusy.value=p.id
  externalError.value[p.id]=''
  router.patch('/purchase/orders/'+p.id, {
    status, carrier:draft.carrier, tracking_number:draft.tracking_number,
    ...(status==='arrived'?{receipt_note:draft.receipt_note}:{}),
    items:Object.values(draft.items),
  }, {
    preserveScroll:true,
    onSuccess:()=>{ externalReceiptOpen.value=null;router.reload({only:props.orderFields?['rows','viewCounts','orderFields']:['rows','viewCounts']}) },
    onError:errors=>{ externalError.value[p.id]=Object.values(errors).join('；') || '保存采购信息失败' },
    onFinish:()=>{ externalBusy.value=null },
  })
}
function releasePurchase(row:Row){
  const p=row.procurement
  if(!p || !props.canProcurementRelease || externalBusy.value!==null)return
  externalBusy.value=p.id
  externalError.value[p.id]=''
  router.post('/purchase/orders/'+p.id+'/release-to-domestic',{},{
    preserveScroll:true,
    onError:errors=>{ externalError.value[p.id]=Object.values(errors).join('；') || '到货核验失败，请刷新' },
    onFinish:()=>{externalBusy.value=null},
  })
}
const previewRows = computed(() => props.trackingImportPreview?.rows.slice(0, 30) ?? [])
const itemText = (row:Row) => row.items.map(item => orderSkuLabel(item) + ' × ' + item.quantity).join(' / ') || '—'
const externalGridEnabled = computed(()=>props.view==='outsource' && props.globalGridPilotEnabled && !!props.orderRegistryPilotEnabled)
const externalGridRows = computed<GridListRow[]>(()=>props.rows.data.map(row=>({ ...row,id:row.order_id,external_items:itemText(row),external_material:orderMaterialNames(row.items) })))
const externalGridColumns = computed<ColDef<GridListRow>[]>(()=>[
  {field:'erp_order_id',headerName:'ERP订单',width:190},
  {colId:'workflow',headerName:'订单状态',width:165},
  {colId:'route',headerName:'所属分仓',width:180},
  {field:'external_items',headerName:'实际 SKU / 数量',width:220},
  {field:'external_material',headerName:'物料全称',width:200,initialHide:!showExternalMaterial.value},
  {colId:'purchase_number',headerName:'采购单',width:180},
  {colId:'purchase_status',headerName:'采购进度',width:175},
  {colId:'purchase_logistics',headerName:'采购物流',width:365},
  {colId:'actions',headerName:'操作',width:490,pinned:'right',lockPinned:true,lockVisible:true},
])
const externalRow=(row:GridListRow)=>row as unknown as Row
const externalActionDefinitions=computed<GridActionDefinition[]>(()=>[
  {id:'view_order',label:'查看订单',legacyVisible:true},
  ...(props.canProcurementOperate?['start_purchase:开始采购','mark_ordered:已下单','save_logistics:保存物流','record_receipt:登记到货'].map(value=>{const [id,label]=value.split(':');return {id,label,legacyVisible:true}}):[]),
  ...(props.canProcurementRelease?[{id:'release_purchase',label:'Vita 确认 → 国内待发货',legacyVisible:true}]:[]),
  {id:'purchase_detail',label:'采购详情',legacyVisible:true},{id:'create_purchase',label:'创建采购单',legacyVisible:true},
])
const externalActionChoices=ref<GridActionChoice[]>(resolveGridActionChoices(externalActionDefinitions.value))
function externalActions(row:Row){
  const p=row.procurement, a:{id:string;label:string;href?:string;run?:()=>void;primary?:boolean}[]=[{id:'view_order',label:'查看订单',href:row.order_url}]
  if(props.canProcurementOperate && p){
    if(p.status==='pending')a.push({id:'start_purchase',label:'开始采购',run:()=>setPurchaseProgress(row,'purchasing')})
    if(p.status==='purchasing')a.push({id:'mark_ordered',label:'已下单',run:()=>setPurchaseProgress(row,'ordered')})
    if(['purchasing','ordered'].includes(p.status))a.push({id:'save_logistics',label:'保存物流',run:()=>setPurchaseProgress(row,p.status)})
    if(p.status==='ordered')a.push({id:'record_receipt',label:'登记到货',run:()=>{externalReceiptOpen.value=externalReceiptOpen.value===p.id?null:p.id}})
  }
  if(props.canProcurementRelease && p?.status==='arrived')a.push({id:'release_purchase',label:'Vita 确认 → 国内待发货',primary:true,run:()=>releasePurchase(row)})
  a.push(p?{id:'purchase_detail',label:'采购详情',href:'/purchase/orders/'+p.id}:{id:'create_purchase',label:'创建采购单',href:'/purchase/orders/from-order/'+row.order_id+'/create'})
  return orderGridActions(a,externalActionDefinitions.value,externalActionChoices.value)
}
const activeExternalReceipt = computed(()=>props.rows.data.find(row=>row.procurement?.id===externalReceiptOpen.value && props.canProcurementOperate))
const europeanCountries = new Set(['AT','BE','BG','HR','CY','CZ','DK','EE','FI','FR','DE','GR','HU','IE','IT','LV','LT','LU','MT','NL','PL','PT','RO','SK','SI','ES','SE','GB','UK','NO','CH','IS','LI','AD','MC','SM','VA','AL','BA','ME','MK','RS','MD','UA','TR'])
const barcodePreview = ref<{orderId:number; items:{sku:string;quantity:number;barcode_69:string}[]}|null>(null)
const barcodeError = ref('')
const barcodeErrorOrderId = ref<number|null>(null)
const barcodeLoading = ref(false)
const showBarcode = async (row:Row) => {
  barcodePreview.value = null
  barcodeError.value = ''
  barcodeErrorOrderId.value = row.order_id
  barcodeLoading.value = true
  try {
    const response = await workspaceActivity.request('/logistics/china/orders/' + row.order_id + '/barcode-69', { headers:{Accept:'application/json'} })
    const data = await response.json()
    if (!response.ok) throw new Error(data.message || '条码不存在或订单不符合条件')
    barcodePreview.value = { orderId:row.order_id, items:data.items }
  } catch (error) {
    barcodeError.value = error instanceof Error ? error.message : '无法读取69条形码'
  } finally { barcodeLoading.value = false }
}

const switchView = (view:string) => {
  activeOperationId.value=null
  showBatchLegacyOperations.value=false
  // Never opt an employee into unreviewed carrier/tracking/dispatch Grid
  // just because they switched from the approved review view.
  const mode = view === props.view
    ? (props.globalGridPilotEnabled ? '1' : '0')
    : (['review','stockout','pending','frozen','today','today-4px','today-weship','exceptions','all'].includes(view) ? '1' : '0')
  const href='/logistics/china?view=' + encodeURIComponent(view)
    + '&global_grid=' + mode
    + (view === props.view && mode === '1' && domesticGridSearch.value
      ? '&search='+encodeURIComponent(domesticGridSearch.value) : '')
  if(!requestWorkspaceNavigation(href))router.visit(href,{preserveScroll:true,preserveState:true})
}
const reviewBusy = ref(false)
const reviewError = ref('')
const rejectTarget = ref<Row|null>(null)
const rejectReason = ref('')
const decide = (row:Row, action:'approve'|'stockout') => {
  if (reviewBusy.value || !props.canReview) return
  reviewBusy.value = true
  router.post('/logistics/china/orders/' + row.order_id + '/' + action, {}, {
    preserveScroll:true, preserveState:true, onFinish:()=>{reviewBusy.value=false},
  })
}
const restock = (row:Row) => {
  if (reviewBusy.value || !props.canReview || row.review_status !== 'stockout' || row.shipment_status !== 'pending') return
  reviewBusy.value = true
  router.post('/logistics/china/orders/' + row.order_id + '/restock', {}, {
    preserveScroll:false,
    onFinish:()=>{ reviewBusy.value=false },
  })
}
const returnAllocation = (row:Row) => {
  if (reviewBusy.value || !props.canReview || row.review_status !== 'stockout' || row.shipment_status !== 'pending') return
  reviewBusy.value = true
  router.post('/logistics/china/orders/' + row.order_id + '/return-allocation', {}, {
    preserveScroll:true, onFinish:()=>{reviewBusy.value=false},
  })
}
const reopen = (row:Row) => router.post('/logistics/china/orders/' + row.order_id + '/reopen-review', {}, { preserveScroll:true, preserveState:true })
const openReject = (row:Row) => { if (!props.canReview || reviewBusy.value) return; rejectTarget.value=row; rejectReason.value=''; reviewError.value='' }
const rejectInline = (row:Row, reason:string) => {
  if (!props.canReview || reviewBusy.value || reason.trim().length<3) return
  reviewBusy.value=true
  router.post('/logistics/china/orders/' + row.order_id + '/reject', {reason:reason.trim()}, {
    preserveScroll:true, preserveState:true,
    onError:(errors)=>{reviewError.value=errors.reason??'驳回失败，请核对订单状态。'},
    onFinish:()=>{reviewBusy.value=false},
  })
}

const submitReject = () => {
  if (!rejectTarget.value || reviewBusy.value || !props.canReview) return
  if (rejectReason.value.trim().length<3) { reviewError.value='请填写至少 3 个字的驳回原因。'; return }
  reviewBusy.value = true
  router.post('/logistics/china/orders/' + rejectTarget.value.order_id + '/reject',
    {reason:rejectReason.value.trim(),...(props.view==='pending'?{return_view:'pending'}:{})}, {
      preserveScroll:true, preserveState:true,
      onSuccess:()=>{rejectTarget.value=null;rejectReason.value=''},
      onError:(errors)=>{reviewError.value=errors.reason??'驳回失败，请核对订单状态。'},
      onFinish:()=>{reviewBusy.value=false},
    })
}
// Confirm an already completed physical handoff, never create a carrier order.
const confirmBatchShip = async () => {
  if (bulkBusy.value || !props.canOperate || props.view!=='pending') return
  const ids=[...selectedBulkOrderIds.value]
  const failed:{id:number;label:string;message:string}[]=[]
  const ready:{row:Row;tracking:string;label:string}[]=[]
  for(const id of ids){
    const row=props.rows.data.find(item=>item.order_id===id)
    const label=row?.erp_order_id??String(id)
    const tracking=row?.tracking_number?.trim()??''
    const message=!row||!canQuickShip(row)?'订单已不在可发货状态'
      :inlineBusy.value[id]||carrierBusy.value[id]?'订单正在处理中'
      :!carrierReady(row)?'请先人工确认物流商及服务类型'
      :!tracking?'请先保存真实发货单号'
      :trackingTextChanged(row)?'单号存在未保存变更，请先保存或刷新核对':''
    if(message||!row)failed.push({id,label,message})
    else ready.push({row,tracking,label})
  }
  if(!ready.length){
    publishGlobalFeedback({state:'BLOCKED',title:'没有可确认发货的订单',message:failed.map(item=>item.label+'：'+item.message).join('；')})
    return
  }
  if(!window.confirm('确认以下 '+ready.length+' 单均已实际交付物流商？\n'+ready.map(item=>item.label+'：'+item.tracking).join('\n')+(failed.length?'\n另有 '+failed.length+' 单不符合条件，将保留待处理。':'')+'\n仅登记真实发货，沿用原官网同步流程。'))return
  bulkBusy.value=true
  let shipped=0
  const syncFailed:string[]=[]
  for(const {row} of ready)inlineBusy.value[row.order_id]=true
  try{
    for(const {row,tracking,label} of ready){
      try{
        const result=await withManualBusinessRisk('订单 '+label,{tracking_number:tracking},
          payload=>axios.post('/logistics/china/orders/'+row.order_id+'/quick-ship',payload,{headers:{Accept:'application/json'}}))
        if(!result){failed.push({id:row.order_id,label,message:'已取消风险确认'});continue}
        if(result.data?.status!=='shipped')throw Error('发货结果未确认，请刷新核对。')
        shipped++
        if(result.data.sync_status==='handoff_failed')syncFailed.push(label)
      }catch(error){
        const message=axios.isAxiosError(error)?String(error.response?.data?.errors?.tracking_number?.[0]??error.response?.data?.message??'发货结果未确认，请刷新核对。')
          :error instanceof Error?error.message:'发货结果未确认，请刷新核对。'
        failed.push({id:row.order_id,label,message})
      }
    }
    selectedBulkOrderIds.value=failed.map(item=>item.id)
    for(const item of failed)inlineErrors.value[item.id]=item.message
    publishGlobalFeedback({state:syncFailed.length?'ERROR':failed.length?'BLOCKED':'SUCCESS',
      title:'批量确认发货：成功 '+shipped+' 条，未确认 '+failed.length+' 条',
      message:[...failed.map(item=>item.label+'：'+item.message),...syncFailed.map(label=>label+'：ERP 已发货，官网同步任务登记失败，请核对。')].join('；')||'ERP 已登记真实发货，请查看实际官网同步状态。'})
    router.reload({only:props.orderFields?['rows','viewCounts','orderFields']:['rows','viewCounts']})
  }finally{
    for(const {row} of ready)inlineBusy.value[row.order_id]=false
    bulkBusy.value=false
  }
}
const applyGridBatch = async (payload:{action:string;reason:string}) => {
  if (bulkBusy.value || !selectedBulkOrderIds.value.length
    || !bulkOptions.value.some(option=>option.value===payload.action)
    || (payload.action==='reject' && payload.reason.trim().length<3)) return
  if (payload.action==='confirm-ship') { await confirmBatchShip(); return }
  if (payload.action==='sync-tracking') {
    const eligible=props.rows.data.filter(row=>selectedBulkOrderIds.value.includes(row.order_id)
      && eligibleForBatchTracking(row)).map(row=>row.order_id)
    if (eligible.length) pushTracking(eligible)
    return
  }
  const ids=[...selectedBulkOrderIds.value]
  bulkBusy.value=true
  try {
    const archive=payload.action==='archive'
    const forced=payload.action==='force_return_allocation'
    const result=archive?await withManualBusinessRisk('批量归档',{order_ids:ids},body=>importPost('/orders/archive/batch',JSON.stringify(body),true))
      :await importPost(forced?'/logistics/china/batch-return-allocation':'/logistics/china/batch-review',
      JSON.stringify({order_ids:ids,...(!forced?{action:payload.action,reason:payload.reason}:{})}),true)
    if(result===null)return
    const results=(result.results??[]) as {order_id:number;ok:boolean;message:string}[]
    const success=results.filter(row=>row.ok)
    const errors=results.filter(row=>!row.ok)
    selectedBulkOrderIds.value=errors.map(row=>row.order_id)
    publishGlobalFeedback({
      state:errors.length?'BLOCKED':'SUCCESS',
      title:'批量操作：成功 '+success.length+' 条，失败 '+errors.length+' 条',
      message:errors.length?errors.slice(0,8).map(row=>row.order_id+'：'+row.message).join('；')
        :forced?success.slice(0,8).map(row=>row.message).join('；'):'按原业务规则保存。',
    })
    router.reload({only:props.orderFields?['rows','viewCounts','orderFields']:['rows','viewCounts']})
  } catch (error) {
    publishGlobalFeedback({state:'ERROR',title:'批量操作未完成',
      message:error instanceof Error?error.message:'请求失败，请刷新核对后再试。'})
  } finally {bulkBusy.value=false}
}
const chooseUpload = () => {
  if (!props.canOperate || uploadBusy.value || applyBusy.value) return
  uploadInput.value?.click()
}
const importPost = async (url:string, body:BodyInit, isJson = false):Promise<Record<string,any>> => {
  const response = await workspaceActivity.request(url, {
    method:'POST', credentials:'same-origin', cache:'no-store',
    headers:{Accept:'application/json','X-Requested-With':'XMLHttpRequest',...currentCsrfHeaders(),
      ...(isJson ? {'Content-Type':'application/json'} : {})},
    body,
  })
  let data:Record<string,any> = {}
  try { data = await response.json() } catch { /* 500 HTML / session expiration */ }
  if (!response.ok) {
    if(response.status===409 && data.error_code==='MANUAL_BUSINESS_RISK_CONFIRMATION_REQUIRED')throw new ManualBusinessRiskChallenge(data)
    // Never retry a write automatically: the session may have rotated and
    // we must not duplicate a partially completed batch operation.
    if (response.status === 419) {
      throw new Error('登录安全令牌已过期或会话已更新。本次请求未通过校验，请刷新页面后重试。')
    }
    const requestId = response.headers.get('X-ERP-Request-ID')
    const validation = response.status < 500
      ? Object.values(data.errors ?? {}).flat().find(value => typeof value === 'string') : null
    const reason = response.status < 500 && (validation || data.message)
      ? String(validation || data.message) : (response.status >= 500 ? '服务器处理失败' : '请求未完成')
    throw new Error(reason + (requestId ? '（错误编号 '+requestId+'）' : ''))
  }
  if (response.redirected && new URL(response.url).pathname === '/login') {
    throw new Error('登录已过期，请重新登录。')
  }
  return data
}
const importError = (error:unknown, apply:boolean) => {
  publishGlobalFeedback({
    state:'ERROR', title:apply ? '批量登记结果未确认' : '上传失败',
    message:(error instanceof Error ? error.message : '请求未完成') +
      (apply ? '；可能存在部分已发货订单，请先刷新核对，切勿直接重复提交。' : '；请检查文件并重试。'),
    next:apply ? '刷新待发货列表，核对真实发货与官网同步状态' : '检查表格格式后重新上传',
  })
}
const previewFile = async (event:Event) => {
  const input=event.target as HTMLInputElement
  const file=input.files?.[0]; if(!file || uploadBusy.value) return
  uploadBusy.value=true
  const data=new FormData(); data.append('file',file)
  try {
    const result=await importPost('/logistics/china/tracking-import/preview',data)
    router.reload({ only:['trackingImportPreview','trackingImportProvider','rows','viewCounts'] })
    publishGlobalFeedback({state:'SUCCESS',title:'已生成回传预览',
      message:String(result.message ?? '请先核对可应用、重复与阻断订单。'),next:'确认可应用订单，再点击批量登记'})
  } catch (error) { importError(error,false) }
  finally { uploadBusy.value=false; input.value='' }
}
const applyPreview = async () => {
  if(!props.trackingImportPreview || !props.trackingImportProvider || applyBusy.value) return
  applyBusy.value=true
  const url=props.trackingImportProvider==='generic'
    ? '/logistics/china/pending-batch/tracking-import/apply'
    : '/logistics/china/' + props.trackingImportProvider + '/tracking-import/apply'
  try {
    const result=await withManualBusinessRisk('批量真实发货登记',{token:props.trackingImportPreview.token},
      payload=>importPost(url,JSON.stringify(payload),true))
    if(!result)return
    router.reload({ only:['trackingImportPreview','trackingImportProvider','rows','viewCounts'] })
    const failed=Number(result.failed_count ?? 0)
    const queued=Number(result.sync_pending_count ?? 0)
    const queueFailed=Number(result.sync_handoff_failed_count ?? 0)
    publishGlobalFeedback({
      state:failed || queueFailed ? 'BLOCKED':'SUCCESS',
      title:failed || queueFailed ? '部分订单需要人工核对' : 'ERP 批量发货登记完成',
      message:'ERP 登记成功 '+(result.applied_count ?? 0)+' 单；重复跳过 '+(result.noop_count ?? 0)+
        ' 单；阻断 '+(result.blocked_count ?? 0)+' 单；登记失败 '+failed+' 单。'+
        (queued ? '其中 '+queued+' 单官网物流已登记待同步，由同步模块每 30 分钟处理一次，尚不代表官网已同步。' : '')+
        (queueFailed ? '另外 '+queueFailed+' 单未能登记待同步任务，ERP 发货登记仍然有效，请联系管理员核对。' : ''),
      next:failed || queueFailed ? '核对实际发货与官网同步状态，勿直接重复提交' : '在列表查看官网同步最终状态',
    })
  } catch (error) { importError(error,true) }
  finally { applyBusy.value=false }
}
const statusLabel = (status:string) => status==='apply' ? '可应用' : status==='noop' ? '重复跳过' : status==='applied' ? '已应用' : '阻断'
const previewLabel = computed(() => props.trackingImportProvider==='generic' ? '待发货批量登记' : props.trackingImportProvider ? props.providerStatus[props.trackingImportProvider].label : '')
</script>

<template>
  <Head v-if="!inPilotHost" title="国内发货 · BYL ERP" />
  <PageLayout title="国内发货" :breadcrumbs="['BYL ERP','物流','国内发货']">
    <section class="domestic-page domestic-compact-workspace">
      <CompactWorkspaceToolbar>
        <template #navigation>
          <nav class="tabs" aria-label="国内发货业务视图">
            <button v-for="([key,label]) in visibleTabs" :key="key" type="button" :class="{active:view===key}" @click="switchView(key)">
              {{ label }} <span>{{ viewCounts[key] ?? 0 }}</span>
            </button>
          </nav>
        </template>
        <template #actions>
          <div class="domestic-head-actions">
            <a class="secondary" href="/logistics/wait-stock">待分配 →</a>
            <a v-if="billingManagerEntry" class="secondary" href="/accounting/billing-manager">月度账单管理</a><a v-else-if="canOperate&&!billingManagerEnabled" class="secondary" href="/logistics/cost-bill-upload">月度物流账单上传</a>
            <button v-if="globalGridPilotAvailable" type="button" class="secondary"
              data-testid="domestic-global-grid-toggle" @click="gridNavigation.toggle()">
              {{ globalGridPilotEnabled ? '返回原表' : '切换新版表' }}
            </button>
          </div>
        </template>
      </CompactWorkspaceToolbar>

      <section v-if="view==='pending'" class="pending-batch-card">
        <div>
          <strong>待发货 · 批量登记</strong>
          <small v-if="canOperate && speedaDispatch">速达人工下单 · {{ speedaDispatch.readback_poll_enabled?'每10分钟自动查询':'API 单号查询预览' }}；{{ speedaDispatch.reference_auto_enabled?'原单号精确匹配后自动回填并确认发货，客户订单自动同步官网。':speedaDispatch.readback_apply_enabled?(speedaDispatch.tracking_confirmation_enabled?'已核实的速达单号自动确认发货并同步官网。':'核对后回填单号，不确认发货。'):'暂不自动回填或确认发货。' }}</small>
        </div>
        <div class="actions">
          <button v-if="canOperate && speedaDispatch" type="button" class="secondary" data-testid="speeda-readback-query" :disabled="speedaBusy||!speedaScope.length" @click="querySpeeda">{{ speedaBusy?'查询中…':'查询速达单号' }}（{{ selectedBulkOrderIds.length?'已选':'本页' }} {{ speedaScope.length }} 单）</button>
          <a @click.prevent="downloadLogisticsExport" class="secondary" href="/logistics/china/pending-batch/export-sku-merged" data-testid="download-domestic-sku-merged">下载SKU合并版表</a>
          <a @click.prevent="downloadLogisticsExport" v-if="selectedBulkOrderIds.length" class="secondary" :href="'/logistics/china/pending-batch/export?'+selectedExportQuery" data-testid="download-domestic-selected">下载已选 {{ selectedBulkOrderIds.length }} 单</a>
          <a @click.prevent="downloadLogisticsExport" class="primary" href="/logistics/china/pending-batch/export">下载待发货批量表</a>
          <button v-if="canOperate" type="button" class="secondary" :disabled="uploadBusy || applyBusy" @click="chooseUpload">⏫上传物流单号</button>
        </div>
      </section>

      <section v-if="view==='pending' && speedaResults.length" class="pending-batch-card" data-testid="speeda-readback-results">
        <div><strong>速达查询结果</strong>
          <small v-for="result in speedaResults" :key="result.order_id">{{ speedaOrderLabel(result.order_id) }}：{{ speedaStatusText(result.status) }}<template v-if="result.tracking_number"> · {{ result.tracking_number }}</template><template v-if="result.transfer_number"> · 转单号 {{ result.transfer_number }}</template> <button v-if="!speedaDispatch?.reference_auto_enabled && speedaDispatch?.readback_apply_enabled && result.status==='matched' && result.review_token" type="button" class="secondary" :disabled="speedaBusy" @click="applySpeeda(result)">核对后回填</button></small>
        </div><button type="button" class="secondary" @click="speedaResults=[]">关闭</button>
      </section>
      <section v-if="view==='stockout' && canOperate && selectedBulkOrderIds.length" class="pending-batch-card">
        <div class="actions">
          <button type="button" class="secondary" :disabled="stockoutExportBusy" @click="exportStockout(selectedBulkOrderIds)">风险确认并导出已选 {{ selectedBulkOrderIds.length }} 单</button>
          <button type="button" class="secondary" :disabled="stockoutExportBusy" @click="exportStockout(selectedBulkOrderIds,true)">导出已选SKU合并版</button>
        </div>
      </section>

      <section v-if="view==='today'" class="today-shortcuts" aria-label="今日订单操作">
        <article class="today-shortcut today-shortcut-order">
          <a @click.prevent="downloadLogisticsExport" href="/logistics/china/today/export" data-testid="download-today-orders" title="下载这批订单 XLSX">⬇️这批订单</a>
        </article>
        <article class="today-shortcut">
          <a @click.prevent="downloadLogisticsExport" href="/logistics/china/export/4px" data-testid="download-today-4px">⏬今日速达</a>

        </article>
        <article class="today-shortcut">
          <a @click.prevent="downloadLogisticsExport" v-if="providerStatus.weship.export_ready" href="/logistics/china/export/weship" data-testid="download-today-weship">⏬今日纬狮</a>
          <span v-else class="today-shortcut-disabled">⏬今日纬狮</span>

        </article>
      </section>

      <section v-if="view==='today-4px' || view==='today-weship'" class="provider-grid single">
        <article v-if="view!=='today-weship'" class="provider-card">
          <div><strong>速达</strong></div>
          <div class="actions">
            <a @click.prevent="downloadLogisticsExport" class="primary" href="/logistics/china/export/4px">下载速达下单表</a>

          </div>
        </article>
        <article v-if="view!=='today-4px'" class="provider-card">
          <div><strong>纬狮</strong><small v-if="!providerStatus.weship.export_ready" role="alert">{{ providerStatus.weship.reason }}</small></div>
          <div class="actions">
            <a @click.prevent="downloadLogisticsExport" v-if="providerStatus.weship.export_ready" class="primary" href="/logistics/china/export/weship">下载纬狮下单表</a>

          </div>
        </article>
      </section>
      <input v-if="view==='pending' && canOperate" ref="uploadInput" class="hidden" type="file" accept=".xls,.xlsx" aria-label="上传物流单号表" @change="previewFile" />

      <section v-if="view==='pending' && trackingImportPreview && trackingImportProvider" class="preview">
        <div class="preview-head">
          <div><strong>{{ previewLabel }} · 回传预览</strong><span>可应用 {{ trackingImportPreview.apply_count }} · 重复 {{ trackingImportPreview.noop_count }} · 阻断 {{ trackingImportPreview.blocked_count }}<template v-if="trackingImportPreview.risk_count"> · 风险待确认 {{ trackingImportPreview.risk_count }}</template></span></div>
          <button v-if="canOperate && trackingImportPreview.apply_count>0" class="primary" type="button" :disabled="applyBusy || uploadBusy" @click="applyPreview">{{ applyBusy ? '登记中…' : '确认发货（仅可应用订单）' }}</button>
        </div>
        <p>阻断订单不参与发货。可应用订单逐单登记 ERP Shipment；官网物流由同步模块每 30 分钟处理一次，最终状态以官网回读为准。</p>
        <div class="table-wrap">
        <div v-if="trackingFeedback" class="tracking-action-feedback" role="status">{{ trackingFeedback }}</div>
          <table><thead><tr><th>行</th><th>ERP 订单</th><th>Tracking</th><th>物流商</th><th>Provider 状态</th><th>结果</th><th>说明</th></tr></thead>
          <tbody><tr v-for="row in previewRows" :key="row.row + '-' + row.order_number">
            <td>{{ row.row }}</td><td>{{ row.erp_order_id ?? (row.order_id ? rows.data.find(order=>order.order_id===row.order_id)?.erp_order_id : null) ?? '未匹配 ERP 单号' }}</td><td>{{ row.tracking_number || '—' }}</td><td>{{ displayCarrier(row.carrier) }}</td><td>{{ row.provider_status ?? '—' }}</td>
            <td><b :class="'status-' + row.status">{{ statusLabel(row.status) }}</b></td><td>{{ row.message || '—' }}</td>
          </tr></tbody></table>
        </div>
      </section>

      <div v-if="view!=='stockout' && canTrackingSync && trackingSelection.length" class="tracking-selection-bar">
        已选 {{ trackingSelection.length }} 项
        <button type="button" class="primary" :disabled="trackingBusy" @click="pushTracking(trackingSelection)">批量同步官网物流</button>
        <button type="button" class="secondary" @click="trackingSelection=[]">清除选择</button>
      </div>
      <section v-if="view==='outsource'" class="external-procurement-panel" data-testid="domestic-external-procurement">
        <div class="external-head"><strong>外采单 · Zhang 采购跟进</strong><small>仅展示真实外采且客户尚未发货的订单；Vita 确认到货后进入国内待发货，Kaven 无需二次审核。</small><button v-if="!externalGridEnabled" type="button" class="secondary" :aria-pressed="showExternalMaterial" @click="externalMaterialColumns.toggle('material_full_name')">{{showExternalMaterial?'隐藏物料全称':'显示物料全称'}}</button></div>
        <GlobalGridTemplates v-if="externalGridEnabled" namespace="grid.logistics.domestic.outsource.global.v1" title="外采单"
          :action-definitions="externalActionDefinitions" @action-choices-change="externalActionChoices=$event"
          :order-fields="orderFields" :columns="externalGridColumns" :rows="externalGridRows" :required-column-ids="['actions']"
          :page="domesticPager" :search="gridSearch??''" cell-text-selection
          :field-groups="{'订单':['erp_order_id','workflow','route','external_items','external_material'],'采购':['purchase_number','purchase_status','purchase_logistics'],'操作':['actions']}"
          @page-change="gridNavigation.page($event)" @page-size-change="gridNavigation.pageSize($event)" @search-change="searchDomesticGrid">
          <template #cell-erp_order_id="{row:gridRow}"><template v-for="row in [externalRow(gridRow)]" :key="row.order_id"><a :href="row.order_url">{{ row.erp_order_id }}</a></template></template>
          <template #cell-workflow="{row:gridRow}"><template v-for="row in [externalRow(gridRow)]" :key="row.order_id"><OrderWorkflowStatusPill v-if="row.workflow_status_projection" :order-id="row.order_id"
                    :projection="row.workflow_status_projection" :revision="row.workflow_revision"
                    :can-edit="Boolean(row.can_edit_workflow_status)"
                    :options="row.workflow_status_options ?? workflowStatusOptions ?? []" /><span v-else>—</span></template></template>
          <template #cell-route="{row:gridRow}"><template v-for="row in [externalRow(gridRow)]" :key="row.order_id"><OrderWarehouseRouteSelect v-if="row.routing_warehouse"
                    :order-id="row.order_id" :projection="row.routing_warehouse"
                    :can-edit="Boolean(canEditWarehouseRoute)" :options="warehouseRouteOptions??[]" /></template></template>
          <template #cell-external_items="{row:gridRow}"><template v-for="row in [externalRow(gridRow)]" :key="row.order_id">{{ itemText(row) }}</template></template>
          <template #cell-purchase_number="{row:gridRow}"><template v-for="row in [externalRow(gridRow)]" :key="row.order_id"><a v-if="row.procurement" :href="'/purchase/orders/'+row.procurement.id">{{ row.procurement.number }}</a><span v-else>待创建采购单</span></template></template>
          <template #cell-purchase_status="{row:gridRow}"><template v-for="row in [externalRow(gridRow)]" :key="row.order_id"><strong v-if="row.procurement">{{ ({pending:'待采购',purchasing:'采购中',ordered:'已下单 / 运输中',arrived:'已到货 · 待Vita确认',released:'已放行 · 国内待发货'})[row.procurement.status as 'pending'|'purchasing'|'ordered'|'arrived'|'released']??row.procurement.status }}</strong><span v-else>待采购登记</span></template></template>
          <template #cell-purchase_logistics="{row:gridRow}"><template v-for="row in [externalRow(gridRow)]" :key="row.order_id">
                    <div v-if="canProcurementOperate && row.procurement && !row.procurement.released_at" class="external-fields external-grid-inputs">
                      <input v-model="purchaseDraft(row.procurement).carrier" aria-label="采购物流公司" placeholder="采购物流商" />
                      <input v-model="purchaseDraft(row.procurement).tracking_number" aria-label="采购物流单号" placeholder="采购物流单号" />
                    </div>
                    <span v-else>{{ row.procurement?.carrier??'—' }} / {{ row.procurement?.tracking_number??'—' }}</span>
                  </template></template>
          <template #cell-actions="{row:gridRow}"><template v-for="row in [externalRow(gridRow)]" :key="row.order_id"><div class="external-actions external-grid-actions">
                    <template v-for="action in externalActions(row)" :key="action.id"><a v-if="action.href" :href="action.href">{{action.label}}</a><button v-else type="button" :class="{primary:action.primary}" :disabled="externalBusy!==null" @click="action.run?.()">{{action.label}}</button></template>
                    <small v-if="row.procurement && externalError[row.procurement.id]" class="danger">{{ externalError[row.procurement.id] }}</small>
                  </div></template></template>
        </GlobalGridTemplates>
        <template v-if="externalGridEnabled && activeExternalReceipt">
          <div v-for="row in [activeExternalReceipt]" :key="row.order_id" class="external-receipt" data-testid="external-grid-receipt">
            <strong>{{row.erp_order_id}} <button type="button" class="secondary" @click="externalReceiptOpen=null">关闭</button></strong>
            <template v-if="row.procurement">

                    <strong>工厂实际到货核验</strong>
                    <p>请核对已收到的真实 SKU 和数量，不允许仅凭采购物流单号自动确认到货。</p>
                    <div class="external-receipt-items">
                      <label v-for="item in row.procurement.items" :key="item.id">
                        {{ item.sku }} · 需求 {{ item.quantity }}
                        <input v-model="purchaseDraft(row.procurement).items[item.id].received_sku" :aria-label="'实际到货SKU '+item.sku" />
                        <input v-model.number="purchaseDraft(row.procurement).items[item.id].received_quantity" type="number" min="0" :aria-label="'实际到货数量 '+item.sku" />
                      </label>
                    </div>
                    <textarea v-model="purchaseDraft(row.procurement).receipt_note" rows="2" placeholder="工厂收货证据、确认人和日期（必填）" />
                    <button type="button" class="primary" :disabled="externalBusy!==null" @click="setPurchaseProgress(row,'arrived')">确认已到货</button>

            </template>
          </div>
        </template>
        <div v-if="!externalGridEnabled" class="table-wrap">
          <table class="external-table">
            <thead><tr><th>ERP订单</th><th>订单状态</th><th>所属分仓</th><th>实际 SKU / 数量</th><th v-if="showExternalMaterial">物料全称</th><th>采购单</th><th>采购进度</th><th>采购物流</th><th>操作</th></tr></thead>
            <tbody>
              <template v-for="row in rows.data" :key="row.order_id">
                <tr>
                  <td><a :href="row.order_url">{{ row.erp_order_id }}</a></td>
                  <td><OrderWorkflowStatusPill v-if="row.workflow_status_projection" :order-id="row.order_id"
                    :projection="row.workflow_status_projection" :revision="row.workflow_revision"
                    :can-edit="Boolean(row.can_edit_workflow_status)"
                    :options="row.workflow_status_options ?? workflowStatusOptions ?? []" /><span v-else>—</span></td>
                  <td><OrderWarehouseRouteSelect v-if="row.routing_warehouse"
                    :order-id="row.order_id" :projection="row.routing_warehouse"
                    :can-edit="Boolean(canEditWarehouseRoute)" :options="warehouseRouteOptions??[]" /></td>
                  <td>{{ itemText(row) }}</td>
                  <td v-if="showExternalMaterial" :title="row.items.map(item=>item.material_full_name).filter(Boolean).join('；')">{{orderMaterialNames(row.items)}}</td>
                  <td><a v-if="row.procurement" :href="'/purchase/orders/'+row.procurement.id">{{ row.procurement.number }}</a><span v-else>待创建采购单</span></td>
                  <td><strong v-if="row.procurement">{{ ({pending:'待采购',purchasing:'采购中',ordered:'已下单 / 运输中',arrived:'已到货 · 待Vita确认',released:'已放行 · 国内待发货'})[row.procurement.status as 'pending'|'purchasing'|'ordered'|'arrived'|'released']??row.procurement.status }}</strong><span v-else>待采购登记</span></td>
                  <td>
                    <div v-if="canProcurementOperate && row.procurement && !row.procurement.released_at" class="external-fields">
                      <input v-model="purchaseDraft(row.procurement).carrier" aria-label="采购物流公司" placeholder="采购物流商" />
                      <input v-model="purchaseDraft(row.procurement).tracking_number" aria-label="采购物流单号" placeholder="采购物流单号" />
                    </div>
                    <span v-else>{{ row.procurement?.carrier??'—' }} / {{ row.procurement?.tracking_number??'—' }}</span>
                  </td>
                  <td class="external-actions">
                    <button v-if="canProcurementOperate && row.procurement && row.procurement.status==='pending'" type="button" :disabled="externalBusy!==null" @click="setPurchaseProgress(row,'purchasing')">开始采购</button>
                    <button v-if="canProcurementOperate && row.procurement && row.procurement.status==='purchasing'" type="button" :disabled="externalBusy!==null" @click="setPurchaseProgress(row,'ordered')">已下单</button>
                    <button v-if="canProcurementOperate && row.procurement && ['purchasing','ordered'].includes(row.procurement.status)" type="button" :disabled="externalBusy!==null" @click="setPurchaseProgress(row,row.procurement.status)">保存物流</button>
                    <button v-if="canProcurementOperate && row.procurement && row.procurement.status==='ordered'" type="button" :disabled="externalBusy!==null" @click="externalReceiptOpen = externalReceiptOpen===row.procurement?.id?null:row.procurement?.id??null">登记到货</button>
                    <button v-if="canProcurementRelease && row.procurement && row.procurement.status==='arrived'" type="button" class="primary" :disabled="externalBusy!==null" @click="releasePurchase(row)">Vita 确认 → 国内待发货</button>
                    <a v-if="row.procurement" :href="'/purchase/orders/'+row.procurement.id">采购详情</a>
                    <a v-else :href="'/purchase/orders/from-order/'+row.order_id+'/create'">创建采购单</a>
                    <small v-if="row.procurement && externalError[row.procurement.id]" class="danger">{{ externalError[row.procurement.id] }}</small>
                  </td>
                </tr>
                <tr v-if="row.procurement && externalReceiptOpen===row.procurement.id && canProcurementOperate">
                  <td :colspan="showExternalMaterial?9:8" class="external-receipt">
                    <strong>工厂实际到货核验</strong>
                    <p>请核对已收到的真实 SKU 和数量，不允许仅凭采购物流单号自动确认到货。</p>
                    <div class="external-receipt-items">
                      <label v-for="item in row.procurement.items" :key="item.id">
                        {{ item.sku }} · 需求 {{ item.quantity }}
                        <input v-model="purchaseDraft(row.procurement).items[item.id].received_sku" :aria-label="'实际到货SKU '+item.sku" />
                        <input v-model.number="purchaseDraft(row.procurement).items[item.id].received_quantity" type="number" min="0" :aria-label="'实际到货数量 '+item.sku" />
                      </label>
                    </div>
                    <textarea v-model="purchaseDraft(row.procurement).receipt_note" rows="2" placeholder="工厂收货证据、确认人和日期（必填）" />
                    <button type="button" class="primary" :disabled="externalBusy!==null" @click="setPurchaseProgress(row,'arrived')">确认已到货</button>
                  </td>
                </tr>
              </template>
              <tr v-if="!rows.data.length"><td :colspan="showExternalMaterial?9:8" class="mvp-empty">暂无未完成发货的真实外采订单</td></tr>
            </tbody>
          </table>
        </div>
        <div v-if="!externalGridEnabled && rows.last_page>1" class="external-paging">
          <button type="button" :disabled="rows.current_page<=1" @click="gridNavigation.page(rows.current_page-1)">上一页</button>
          <span>{{ rows.current_page }} / {{ rows.last_page }} · {{ rows.total }} 单</span>
          <button type="button" :disabled="rows.current_page>=rows.last_page" @click="gridNavigation.page(rows.current_page+1)">下一页</button>
        </div>
      </section>
      <div v-if="globalGridPilotEnabled && view!=='outsource'" class="domestic-grid-main">
        <GlobalGrid :order-fields="orderFields" :key="'domestic-grid-'+view"
          :namespace="'grid.logistics.domestic.'+view+'.global.v1'"
          :action-definitions="domesticActionDefinitions"
          @action-choices-change="domesticActionChoices=$event"
          :column-settings-version="domesticGridSettingsVersion" :field-groups="domesticGridFieldGroups"
          :legacy-preference-namespaces="['grid.logistics.domestic.global.v1']"
          :title="'国内发货 · '+(tabs.find(tab=>tab[0]===view)?.[1]??view)"
          :columns="domesticGridColumns" :rows="domesticGridRows" :required-column-ids="['order','status','warehouse_route']"
          :default-pinned-right="isAllDomesticView(view) ? 0 : 1"
          :cell-text-selection="view==='pending'"
          :enable-selection="view!=='frozen'" :selected-order-ids="selectedBulkOrderIds"
          :page="domesticPager" :search="gridSearch??''"
          :filter-columns="isAllDomesticView(view)?allGridFilterColumns:['contact']"
          :filter-values="allGridFilterValues"
          search-placeholder="搜索当前视图全部订单号 / 收件人..."
          @search-change="searchDomesticGrid($event)"
          @column-search-change="filterAllDomestic($event)"
          @selection-change="onBulkSelectionChanged($event)"
          @page-change="gridNavigation.page($event)"
          @page-size-change="gridNavigation.pageSize($event)">
          <template #footer-left>
            <GridBatchFooterControls :selected-count="selectedBulkOrderIds.length" :options="bulkOptions"
              :busy="bulkBusy" @apply="applyGridBatch" />
          </template>
        </GlobalGrid>
        <div v-if="view!=='review' && view!=='stockout' && view!=='exceptions' && !isProviderWorkView(view)" class="domestic-grid-legacy-tools">
          <button type="button" class="secondary" data-testid="domestic-native-batch-toggle"
            @click="showBatchLegacyOperations=!showBatchLegacyOperations;activeOperationId=null">
            {{ showBatchLegacyOperations?'收起原批量操作':'使用原批量操作' }}
          </button>
          <button v-if="activeOperationId!==null && !showBatchLegacyOperations" type="button" class="secondary"
            @click="activeOperationId=null">收起单笔操作</button>
        </div>
      </div>
      <div v-if="view!=='outsource' && (!globalGridPilotEnabled || (view==='stockout' && activeOperationId!==null) || (view!=='review' && view!=='stockout' && !isProviderWorkView(view) && (activeOperationId!==null || showBatchLegacyOperations)))" class="table-wrap orders">
        <table>
          <thead><tr><th v-if="!globalGridPilotEnabled && ((canArchive && view!=='frozen') || (canOperate && view==='pending'))">批量选择</th><th v-if="canTrackingSync && view!=='stockout'">选择</th><th>#</th><th>{{ view==='stockout' ? '操作' : '审核' }}</th><th>ERP 订单</th><th>订单联络人</th><th>订单状态</th><th>所属分仓</th><th v-if="view==='review'">成交日期</th><th v-if="view==='review'">SKU</th><th v-if="view==='review'">数量</th><th v-if="view==='review'">金额</th><th>导出状态</th><th>物流商</th><th>服务</th><th v-if="view==='pending'">4PX API</th><th>Tracking</th><th>收件人</th><th>电话</th><th>收件税号</th><th>国家/地区</th><th v-if="view==='pending'">SKU</th><th v-if="view==='pending'">数量</th><th v-if="view==='pending'">金额</th><th v-if="view!=='review' && view!=='pending'">SKU / 数量</th><th>官网同步</th><th v-if="canTrackingSync && view!=='stockout'">操作</th><th v-if="view==='exceptions' && canOperate">操作</th></tr></thead>
          <tbody>
            <tr v-for="row in nativeOperationRows" :key="row.order_id">
              <td v-if="!globalGridPilotEnabled && ((canArchive && view!=='frozen') || (canOperate && view==='pending'))"><input v-model="selectedBulkOrderIds" type="checkbox" :value="row.order_id" :aria-label="(view==='pending'?'选择订单 ':'选择归档 ')+(row.erp_order_id??row.order_id)" /></td>
              <td v-if="canTrackingSync && view!=='stockout'"><input v-if="eligibleForBatchTracking(row)" type="checkbox"
                :aria-label="'选择同步 '+(row.erp_order_id??row.order_id)" :checked="trackingSelection.includes(row.order_id)"
                @change="chooseTracking(row.order_id, ($event.target as HTMLInputElement).checked)" /></td>
              <td>{{ row.line }}</td>
              <td>
                <div v-if="view==='stockout' && canReview && row.review_status==='stockout' && row.shipment_status==='pending'" class="review-actions">
                  <button class="approve" type="button" :disabled="reviewBusy" @click="restock(row)">已到货-可发货</button>
                  <button type="button" :disabled="reviewBusy" @click="returnAllocation(row)">进待分仓</button>
                </div>
                <div v-else-if="canReview && view==='review' && row.shipment_status==='pending'" class="review-actions">
                  <button class="approve" type="button" :disabled="reviewBusy" @click="decide(row,'approve')">通过</button>
                  <button v-if="row.review_status!=='stockout'" class="stockout-btn" type="button" :disabled="reviewBusy" @click="decide(row,'stockout')">缺货</button>
                  <button class="reject-btn" type="button" :disabled="reviewBusy" @click="openReject(row)">驳回</button>
                </div>
                <div v-else-if="isHeld(row)" class="review-actions">
                  <button v-if="canResumeHold(row)" type="button" :disabled="resumeHoldBusy!==null" @click="resumeHold(row)">恢复待发货</button>
                  <span v-else>冻结发货</span>
                </div>
                <div v-else-if="row.review_status==='approved'" class="approved">已通过 <button v-if="canReview && row.shipment_status==='pending'" type="button" @click="reopen(row)">重新审核</button></div>
                <span v-else :class="row.review_status==='conflict' ? 'danger' : ''">{{ row.review_status==='conflict' ? '状态待对账' : row.review_status==='stockout' ? '缺货' : '待审核' }}</span>
                <button v-if="view==='stockout' && canOperate && row.review_status==='stockout' && row.shipment_status==='pending'" type="button" class="secondary" :disabled="stockoutExportBusy" @click="exportStockout([row.order_id])">风险确认并导出</button>
              </td>
              <td><a :href="row.order_url">{{ row.erp_order_id ?? '—' }}</a><span v-if="view==='pending' && row.has_liquid" class="domestic-liquid-inline" role="note" :title="'含液体 SKU：'+(row.liquid_skus??[]).join('、')">⚠ 含液体</span></td><td>{{ row.contact_user_name ?? '未分配' }}</td><td><OrderWorkflowStatusPill v-if="row.workflow_status_projection" :order-id="row.order_id" :projection="row.workflow_status_projection" :revision="row.workflow_revision" :can-edit="Boolean(row.can_edit_workflow_status)" :options="row.workflow_status_options ?? workflowStatusOptions ?? []" /><span v-else>—</span></td>
              <td><OrderWarehouseRouteSelect v-if="row.routing_warehouse" :order-id="row.order_id"
                :projection="row.routing_warehouse" :can-edit="Boolean(canEditWarehouseRoute)"
                :options="warehouseRouteOptions??[]" /></td>
              <td v-if="view==='review'" :title="row.paid_date_source ?? ''">{{ row.paid_date ?? '—' }}</td><td v-if="view==='review'"><div v-for="(item,index) in row.items" :key="item.sku+'-'+index">{{ orderSkuLabel(item) }} <DomesticSkuSalesLink :sku="orderSkuLabel(item)" :url="item.sales_url"/></div><button v-if="europeanCountries.has((row.country ?? '').toUpperCase())" type="button" class="secondary" :disabled="barcodeLoading" @click="showBarcode(row)">69条码</button><div v-if="barcodePreview?.orderId===row.order_id" class="barcode-preview"><div v-for="item in barcodePreview.items" :key="item.sku">{{ item.sku }} × {{ item.quantity }}：{{ item.barcode_69 }}</div></div><small v-if="barcodeError && barcodeErrorOrderId===row.order_id && !barcodeLoading" class="danger">{{ barcodeError }}</small></td><td v-if="view==='review'"><div v-for="(item,index) in row.items" :key="item.sku+'-'+index">{{ item.quantity }}</div></td><td v-if="view==='review'" :title="row.amount_source ?? ''">{{ row.amount !== null && row.amount !== undefined ? `${row.amount} ${row.amount_currency ?? 'USD'}` : '—' }}</td>
              <td><span v-if="row.export_blockers.length" class="danger">{{ row.export_blockers.join(' / ') }}</span><span v-else class="ready">可导出</span></td>
              <td class="domestic-carrier-cell">
                <select v-if="['pending','stockout'].includes(view) && canQuickShip(row)" :value="carrierDraft(row).carrier"
                  :aria-label="'选择物流商 '+(row.erp_order_id??row.order_id)" :disabled="!!carrierBusy[row.order_id]"
                  @change="chooseCarrier(row,$event)">
                  <option value="">请选择物流商</option>
                  <option v-for="option in carrierCatalog" :key="option.value" :value="option.value">{{ option.label }}</option>
                  <option value="__add_carrier__">＋ 添加物流商…</option>
                </select>
                <span v-else>{{ row.shipment_status==='pending' && row.carrier_selection_source!=='manual' ? '—' : displayCarrier(row.carrier) }}</span>
              </td>
              <td class="domestic-service-cell">
                <template v-if="['pending','stockout'].includes(view) && canQuickShip(row)">
                  <div class="domestic-service-entry">
                    <select :value="carrierDraft(row).service" :aria-label="'选择服务类型 '+(row.erp_order_id??row.order_id)"
                      :disabled="!!carrierBusy[row.order_id] || !carrierDraft(row).carrier" @change="chooseService(row,$event)">
                      <option value="">请选择服务类型</option>
                      <option v-for="service in serviceOptions(row)" :key="service.value" :value="service.value">{{ carrierDraft(row).carrier === '4PX' ? (service.name_zh?.trim() || service.value) : service.label }}</option>
                    </select>
                    <button type="button" class="secondary" :disabled="!!carrierBusy[row.order_id] || !carrierDraft(row).carrier || !carrierDraft(row).service || !carrierChanged(row)"
                      @click="saveCarrier(row)">确认</button>
                  </div>
                  <small v-if="carrierErrors[row.order_id]" class="domestic-tracking-error">{{ carrierErrors[row.order_id] }}</small>
                  <small v-else-if="carrierSaved[row.order_id]" class="domestic-tracking-note">{{ carrierSaved[row.order_id] }}</small>
                </template>
                <span v-else>{{ row.shipment_status==='pending' && row.carrier_selection_source!=='manual' ? '—' : (row.service ?? '—') }}</span>
              </td>
              <td v-if="view==='pending'">{{ speedaLabel(row) }} <a v-if="canOperate && speedaDispatch?.label_enabled && row.carrier==='4PX' && row.tracking_number" :href="'/logistics/china/orders/'+row.order_id+'/speeda-label'">下载面单</a></td>
              <td class="domestic-tracking-cell">
                <div v-if="canQuickShip(row)" class="domestic-tracking-entry">
                  <input :value="trackingDraft(row)" :aria-label="'填写发货单号 '+(row.erp_order_id ?? row.order_id)"
                    type="text" maxlength="128" class="domestic-tracking-input" placeholder="填写发货单号"
                    :disabled="!!inlineBusy[row.order_id]"
                    @input="inlineTrackingInput(row,$event)"
                    @blur="saveInlineTracking(row)" @keyup.enter="($event.target as HTMLInputElement).blur()" />
                  <button type="button" class="secondary" :disabled="!!inlineBusy[row.order_id] || !trackingTextChanged(row)"
                    @mousedown.prevent @click="saveInlineTracking(row)">暂存</button>
                  <button type="button" class="primary" :disabled="!!inlineBusy[row.order_id] || !trackingDraft(row).trim() || !carrierReady(row)"
                    @mousedown.prevent @click="confirmInlineShip(row)">确认发货</button>
                </div>
                <TrackingNumber v-else-if="row.tracking_number" :value="row.tracking_number" :carrier="row.carrier"/><span v-else>{{ row.review_status==='pending' ? '待审核' : row.review_status==='stockout' ? '缺货' : row.review_status==='conflict' ? '状态待对账' : '—' }}</span>
                <small v-if="inlineErrors[row.order_id]" class="domestic-tracking-error">{{ inlineErrors[row.order_id] }}</small>
                <small v-else-if="inlineBusy[row.order_id]" class="domestic-tracking-note">处理中…</small>
                <small v-else-if="inlineSaved[row.order_id]" class="domestic-tracking-note">{{ inlineSaved[row.order_id] }} · 尚未发货</small>
              </td>
              <td>{{ row.recipient_name ?? '—' }}</td><td :class="{danger:!row.phone}">{{ row.phone || '缺电话' }}</td><td>{{ row.recipient_customs_id?.trim() || '—' }}</td>
              <td>{{ [row.country ? orderCountryLabel(row.country) : null,row.state,row.city].filter(Boolean).join(' / ') || '—' }}</td><td v-if="view==='pending'"><div v-for="(item,index) in row.items" :key="item.sku+'-'+index">{{ orderSkuLabel(item) }} <DomesticSkuSalesLink :sku="orderSkuLabel(item)" :url="item.sales_url"/> <span v-if="item.has_liquid" class="domestic-liquid-inline" role="note">含液体</span></div><button v-if="europeanCountries.has((row.country ?? '').toUpperCase())" type="button" class="secondary" :disabled="barcodeLoading" @click="showBarcode(row)">69条码</button><div v-if="barcodePreview?.orderId===row.order_id" class="barcode-preview"><div v-for="item in barcodePreview.items" :key="item.sku">{{ item.sku }} × {{ item.quantity }}：{{ item.barcode_69 }}</div></div><small v-if="barcodeError && barcodeErrorOrderId===row.order_id && !barcodeLoading" class="danger">{{ barcodeError }}</small></td><td v-if="view==='pending'"><div v-for="(item,index) in row.items" :key="item.sku+'-'+index">{{ item.quantity }}</div></td><td v-if="view==='pending'" :title="row.amount_source ?? ''">{{ row.amount !== null && row.amount !== undefined ? `${row.amount} ${row.amount_currency ?? 'USD'}` : '—' }}</td>
              <td v-if="view!=='review' && view!=='pending'"><template v-for="(item,index) in row.items" :key="index"><span v-if="index"> / </span>{{orderSkuLabel(item)}} <DomesticSkuSalesLink :sku="orderSkuLabel(item)" :url="item.sales_url"/> × {{item.quantity}}</template><span v-if="!row.items.length">—</span> <button v-if="view!=='stockout'  && europeanCountries.has((row.country ?? '').toUpperCase())" type="button" class="secondary" :disabled="barcodeLoading" @click="showBarcode(row)">69条码</button><div v-if="barcodePreview?.orderId===row.order_id" class="barcode-preview"><div v-for="item in barcodePreview.items" :key="item.sku">{{ item.sku }} × {{ item.quantity }}：{{ item.barcode_69 }}</div></div><small v-if="barcodeError && barcodeErrorOrderId===row.order_id && !barcodeLoading" class="danger">{{ barcodeError }}</small></td>
              <td><span v-if="row.source_type==='woocommerce'" class="sync-status" :title="[row.tracking_sync_reason, row.tracking_sync_verified_at ? '最近官网验证：' + new Date(row.tracking_sync_verified_at).toLocaleString('zh-CN', { hour12:false }) : '尚无官网验证记录'].filter(Boolean).join('；')" :class="row.tracking_sync_status??'pending'">{{ trackingLabel(row.tracking_sync_status) }}</span><span v-else>—</span><small v-if="row.tracking_sync_reason" class="sync-failure">{{ row.tracking_sync_reason }}</small></td>
              <td v-if="canTrackingSync && view!=='stockout'"><button v-if="eligibleForTracking(row)" type="button" class="secondary"
                :disabled="trackingBusy" @click="pushTracking([row.order_id], true)">{{ (['failed','retry_wait'].includes(row.tracking_sync_status ?? '') || !!row.tracking_sync_reason) ? '重新同步' : '同步官网物流' }}</button><span v-else>—</span></td>
              <td v-if="view==='exceptions' && canOperate"><button type="button" class="secondary" :disabled="exceptionBusy!==null" @click="resolveWarehouseException(row)">解除异常</button></td>
            </tr>
            <tr v-if="!rows.data.length"><td :colspan="(view==='review'?18:view==='pending'?18:15)+(canTrackingSync && view!=='stockout'?2:0)+(view==='exceptions' && canOperate?1:0)" class="empty">当前视图暂无订单</td></tr>
          </tbody>
        </table>
        <button v-if="!globalGridPilotEnabled && canOperate && view==='pending'" type="button" class="secondary" :disabled="bulkBusy || !selectedBulkOrderIds.length" @click="applyGridBatch({action:'confirm-ship',reason:''})">批量确认发货（{{selectedBulkOrderIds.length}}）</button>
        <button v-if="!globalGridPilotEnabled && canArchive && view!=='frozen'" type="button" class="secondary" :disabled="bulkBusy || !selectedBulkOrderIds.length" @click="applyGridBatch({action:'archive',reason:''})">批量归档（{{selectedBulkOrderIds.length}}）</button>
      </div>
      <footer>共 {{ rows.total }} 条</footer>
      <CompactWorkspaceHelp>
        <span>FACTORY · 中国工厂。Vita 分仓 → Kaven / 运营确认有货 → Liang 发货 → 下载物流商文件 → 回传 Tracking → Preview → Apply。</span>
        <span>生产连续性：正常订单继续发货；缺电话 / 单号冲突 / Tracking 冲突只阻断对应订单，不阻断整批。单个异常订单不会阻断其他正常订单；以 ERP 最新状态及官网同步回读为准。</span>
        <span v-if="view==='pending'">支持速达、纬狮和 ERP 批量表（自动识别格式）。先上传预览，再确认发货；不改变物流商下单模板。</span>
        <span v-if="view==='today-4px'">新版 27 列模板 · 所有订单按现有数据填写 SKU / 69条码（空缺留空） · XLSX 下载 · XLS/XLSX 回传。</span>
        <span v-if="view==='today-weship' && providerStatus.weship.export_ready">{{ providerStatus.weship.note ?? '纬狮下单导出可用' }}</span>
      </CompactWorkspaceHelp>
      <div v-if="inlineCarrierOpen" class="domestic-inline-carrier-backdrop" @click.self="closeInlineCarrier">
        <section class="domestic-inline-carrier-dialog" role="dialog" aria-modal="true" aria-label="添加物流商">
          <header><div><small>CARRIER MASTER</small><h2>添加物流商</h2></div><button type="button" aria-label="关闭新增物流商" :disabled="inlineCarrierSaving" @click="closeInlineCarrier">×</button></header>
          <p>创建后可在所有订单中使用；当前服务自动选择“默认”。</p>
          <form @submit.prevent="submitInlineCarrier">
            <label>物流商名称 *<input v-model="inlineCarrierForm.name" maxlength="128" required :disabled="inlineCarrierSaving" placeholder="例如：德邦物流" autocomplete="off" /></label>
            <label>英文名称（选填）<input v-model="inlineCarrierForm.name_en" maxlength="128" :disabled="inlineCarrierSaving" placeholder="例如：Deppon" autocomplete="off" /></label>
            <label>运输 / 服务类型<input value="默认" readonly aria-label="默认运输服务" /></label>
            <small v-if="inlineCarrierError" role="alert" class="danger">{{inlineCarrierError}}</small>
            <div class="actions"><button type="button" class="secondary" :disabled="inlineCarrierSaving" @click="closeInlineCarrier">取消</button>
              <button type="submit" class="primary" :disabled="inlineCarrierSaving||!inlineCarrierForm.name.trim()">{{inlineCarrierSaving?'添加中…':'添加并选中'}}</button></div>
          </form>
        </section>
      </div>
      <div v-if="rejectTarget" class="review-reject-backdrop" @click.self="rejectTarget=null">
        <section class="review-reject-dialog" role="dialog" aria-modal="true" aria-label="驳回国内订单">
          <h2>驳回到 Vita 待分仓</h2>
          <p>订单 {{ rejectTarget.erp_order_id }} 将撤销当前工厂分配。驳回原因会显示在订单详情及待分仓列表中。</p>
          <p v-if="rejectTarget.tracking_number" class="danger">该订单已暂存 Tracking：{{ rejectTarget.tracking_number }}。确认驳回后会清除 ERP 暂存单号并保留审计记录；不会自动取消物流商已创建的运单。</p>
          <div class="reason-shortcuts">
            <button v-for="reason in ['缺少收件信息','收件人地址有误','税号不匹配','其他信息需核对']" :key="reason" type="button" class="secondary" @click="rejectReason=reason">{{ reason }}</button>
          </div>
          <label for="domestic-reject-reason">驳回原因（必填）</label>
          <textarea id="domestic-reject-reason" v-model="rejectReason" rows="3" maxlength="500" placeholder="请写清需要 Vita 修改或重新确认的内容"></textarea>
          <small v-if="reviewError" class="danger">{{ reviewError }}</small>
          <div class="actions">
            <button class="secondary" type="button" :disabled="reviewBusy" @click="rejectTarget=null">取消</button>
            <button class="reject-btn" type="button" :disabled="reviewBusy || rejectReason.trim().length<3" @click="submitReject">{{ reviewBusy ? '处理中…' : '确认驳回' }}</button>
          </div>
        </section>
      </div>
    </section>
  </PageLayout>
</template>

<style scoped>
.domestic-inline-carrier-backdrop{position:fixed;inset:0;z-index:12100;background:rgba(15,23,42,.48);display:flex;align-items:center;justify-content:center;padding:16px}
.domestic-inline-carrier-dialog{width:min(440px,100%);background:white;border-radius:12px;padding:20px;display:grid;gap:10px;box-shadow:0 25px 80px rgba(15,23,42,.2)}
.domestic-inline-carrier-dialog header{display:flex;align-items:start;justify-content:space-between;gap:12px}.domestic-inline-carrier-dialog header small{color:#0f766e;font-size:10px;font-weight:800;letter-spacing:.09em}.domestic-inline-carrier-dialog header h2{margin:3px 0 0;font-size:19px}.domestic-inline-carrier-dialog header button{border:0;background:#f1f5f9;border-radius:6px;font-size:20px;color:#475569;padding:2px 9px}
.domestic-inline-carrier-dialog p{color:#64748b;font-size:12px;margin:0}.domestic-inline-carrier-dialog form{display:grid;gap:12px}.domestic-inline-carrier-dialog label{display:grid;gap:5px;color:#475569;font-size:12px;font-weight:700}.domestic-inline-carrier-dialog input{width:100%;height:38px;border:1px solid #cbd5e1;border-radius:7px;padding:7px 9px;color:#1e293b;background:#fff;box-sizing:border-box}.domestic-inline-carrier-dialog input[readonly]{background:#f8fafc}.domestic-inline-carrier-dialog .actions{justify-content:flex-end;margin-top:5px}
.domestic-grid-main{margin:8px 0 14px;min-width:0}
.domestic-grid-legacy-tools{display:flex;justify-content:flex-end;gap:8px;margin-top:8px}

.domestic-page{min-width:0;color:#111827}
.domestic-page.domestic-compact-workspace{display:flex;flex-direction:column;min-height:calc(100dvh - 168px);padding:9px 12px}
.domestic-compact-workspace .tabs{display:flex;gap:5px;overflow-x:auto;min-width:0;margin:0;border-bottom:0}
.domestic-compact-workspace .tabs button{border:0;background:transparent;padding:6px 10px;color:#536174;font-weight:700;white-space:nowrap;border-bottom:2px solid transparent}
.domestic-compact-workspace .tabs button.active{color:#0f766e;border-bottom-color:#0f766e}
.domestic-compact-workspace .tabs span{color:#94a3b8;margin-left:3px}
.pending-batch-card{display:flex;justify-content:space-between;align-items:center;gap:10px;margin:7px 0;padding:7px 10px;border:1px solid #b7ded8;border-radius:8px;background:#f2fbf9}
.pending-batch-card>div:first-child{display:flex;flex-direction:column;gap:4px}
.pending-batch-card small{color:#64748b;max-width:760px}
.domestic-head-actions{display:flex;gap:8px;align-items:center;justify-content:flex-end;flex:0 0 auto;white-space:nowrap}
.domestic-carrier-cell select,.domestic-service-cell select{min-width:138px;max-width:215px;height:34px;border:1px solid #cbd5e1;border-radius:6px;background:#fff;color:#1e293b;padding:4px 7px;font-size:12px}
.domestic-service-entry{display:flex;gap:5px;align-items:center}.domestic-service-entry button{min-height:32px;padding:0 9px;white-space:nowrap}
.domestic-tracking-cell{min-width:355px}.domestic-tracking-entry{display:flex;gap:5px;align-items:center}.domestic-tracking-input{min-width:155px;width:175px;height:34px;padding:4px 8px;border:1px solid #cbd5e1;border-radius:6px;background:white;color:#1e293b}.domestic-tracking-entry button{white-space:nowrap;min-height:32px;padding:0 8px}.domestic-tracking-error,.domestic-tracking-note{display:block;font-size:11px;margin-top:4px;white-space:normal}.domestic-tracking-error{color:#b91c1c}.domestic-tracking-note{color:#0f766e}
.tracking-selection-bar{display:flex;align-items:center;gap:10px;margin-bottom:10px;padding:8px 12px;background:#eef6ff;border:1px solid #c9dffc;border-radius:8px;font-size:12px}
button:disabled{opacity:.5;cursor:not-allowed}
.sync-status{font-size:11px;font-weight:700;padding:4px 7px;border-radius:5px;background:#fff1d6;color:#92400e}
.sync-status.completed{background:#dcfce7;color:#166534}.sync-status.failed{background:#fee2e2;color:#991b1b}.sync-status.retry_wait{background:#fef3c7;color:#92400e}.sync-status.processing{background:#dbeafe;color:#1d4ed8}.sync-failure{display:block;max-width:240px;white-space:normal;color:#b91c1c;font-size:10px;margin-top:4px}
.domestic-compact-workspace .today-shortcut{min-height:36px;padding:4px 8px;border-radius:6px}
.domestic-compact-workspace .today-shortcuts{margin:7px 0}
.domestic-compact-workspace .provider-card{padding:8px 10px}
.domestic-compact-workspace :deep(.compact-workspace-help span+span)::before{content:' · '}
.today-shortcuts{display:grid;grid-template-columns:minmax(160px,1fr) minmax(290px,1.4fr) minmax(290px,1.4fr);gap:8px;margin:0 0 10px}.today-shortcut{display:flex;align-items:center;justify-content:space-around;gap:10px;min-width:0;min-height:52px;padding:8px 12px;border:1px solid #dbe4e8;border-radius:9px;background:#fff}.today-shortcut-order{justify-content:flex-start}.today-shortcut a,.today-shortcut button,.today-shortcut span{border:0;background:transparent;color:#0f766e;font-size:14px;font-weight:800;white-space:nowrap;padding:3px 6px;text-decoration:none;cursor:pointer}.today-shortcut a:hover,.today-shortcut button:hover{text-decoration:underline}.today-shortcut a:focus-visible,.today-shortcut button:focus-visible{outline:2px solid #0f8f82;outline-offset:3px;border-radius:4px}.today-shortcut .today-shortcut-disabled{opacity:.5;cursor:default}.provider-grid{display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-bottom:12px}.provider-grid.single{grid-template-columns:1fr}.provider-card{display:flex;justify-content:space-between;gap:10px;padding:12px;border:1px solid #dbe4e8;border-radius:10px;background:#fff}.provider-card>div:first-child{display:flex;flex-direction:column;gap:4px}.provider-card small{color:#64748b}.actions{display:flex;gap:7px;align-items:center;flex-wrap:wrap}.primary,.secondary,.approve,.approved button{display:inline-flex;align-items:center;justify-content:center;min-height:34px;padding:0 11px;border-radius:7px;font-size:12px;font-weight:800;text-decoration:none}.primary,.approve{border:1px solid #0f8f82;background:#0f8f82;color:#fff}.secondary,.approved button{border:1px solid #b8c6cc;background:#fff;color:#334155}.hidden{display:none}.preview{margin-bottom:12px;padding:12px;border:1px solid #cbd5e1;border-radius:10px;background:#f8fafc}.preview-head{display:flex;justify-content:space-between;gap:12px}.preview-head>div{display:flex;flex-direction:column}.preview p{color:#64748b;font-size:12px}.table-wrap{overflow:auto;border:1px solid #dfe6ea;border-radius:10px;background:#fff}.table-wrap table{width:max-content;min-width:100%;border-collapse:collapse;font-size:12px}.table-wrap th,.table-wrap td{padding:8px;border-bottom:1px solid #e9eef1;text-align:left;white-space:nowrap}.table-wrap th{background:#f8fafc;color:#475569}.orders table{min-width:1500px}.orders a{color:#0f766e;font-weight:800;text-decoration:none}.approved{display:flex;gap:6px;align-items:center;color:#047857;font-weight:800}.approved button{min-height:26px;padding:0 7px;font-size:10px}.danger{color:#b91c1c;font-weight:800}.ready{color:#047857;font-weight:800}.empty{text-align:center!important;padding:30px!important;color:#94a3b8}.status-apply{color:#047857}.status-noop{color:#64748b}.status-blocked{color:#b91c1c}footer{padding:10px 2px;color:#64748b;font-size:12px}
@media(max-width:900px){.today-shortcuts{grid-template-columns:1fr}.today-shortcut{justify-content:flex-start;gap:22px}}
@media(max-width:800px){.domestic-page.domestic-compact-workspace{padding:8px;min-height:calc(100dvh - 150px)}.pending-batch-card{flex-direction:column;align-items:stretch}.provider-grid{grid-template-columns:1fr}.provider-card{flex-direction:column}.preview-head{flex-direction:column}}

.domestic-liquid-inline{display:inline-flex;align-items:center;margin-left:5px;padding:2px 5px;border:1px solid #eab54f;background:#fff2cc;border-radius:4px;color:#92400e;font-size:11px;font-weight:700;white-space:nowrap}
.review-actions{display:flex;align-items:center;gap:5px}.stockout-btn,.reject-btn{border:1px solid #e3ac78;background:#fff9f1;color:#9a3412;border-radius:6px;min-height:30px;padding:0 8px;font-size:12px;font-weight:800}.reject-btn{border-color:#efb2b2;background:#fff;color:#b42318}.review-reject-backdrop{position:fixed;inset:0;z-index:1000;background:rgba(16,24,40,.5);display:flex;align-items:center;justify-content:center;padding:16px}.review-reject-dialog{background:#fff;width:min(480px,100%);border-radius:12px;padding:20px;box-shadow:0 24px 80px rgba(16,24,40,.2);display:grid;gap:12px}.review-reject-dialog h2{margin:0;font-size:19px}.review-reject-dialog p{margin:0;font-size:13px;color:#64748b}.review-reject-dialog label{font-size:12px;font-weight:700}.review-reject-dialog textarea{width:100%;padding:10px;border:1px solid #d4dae1;border-radius:7px;font-size:13px}.review-reject-dialog .actions{justify-content:flex-end}.reason-shortcuts{display:flex;flex-wrap:wrap;gap:6px}
</style>

<style scoped>
.external-head{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:12px 16px;border-bottom:1px solid #dce5e8}
.external-head small{color:#687987}
.external-procurement-panel{border:1px solid #dde5e8;border-radius:8px;background:#fff;overflow:hidden}
.external-table{width:100%;border-collapse:collapse;font-size:13px}
.external-table th,.external-table td{padding:10px;border-bottom:1px solid #e8edf0;text-align:left;vertical-align:middle}
.external-fields{display:flex;flex-direction:column;gap:4px}
.external-grid-inputs{flex-direction:row;align-items:center;width:100%}.external-grid-inputs input{width:48%;min-width:0;padding:2px 5px}.external-grid-actions{flex-wrap:nowrap;min-width:0;gap:5px}.external-grid-actions button{padding:2px 5px;white-space:nowrap}.external-grid-actions small{max-width:160px;overflow:hidden;text-overflow:ellipsis}
.external-fields input,.external-receipt input,.external-receipt textarea{border:1px solid #ccd6dc;border-radius:4px;padding:5px 8px;max-width:200px}
.external-actions{min-width:210px;display:flex;align-items:center;gap:6px;flex-wrap:wrap}
.external-actions button,.external-paging button,.external-receipt button{border:1px solid #91aaa9;border-radius:5px;padding:6px 9px;cursor:pointer}
.external-actions .primary,.external-receipt .primary{background:#088a7e;color:white;border-color:#088a7e}
.external-receipt{background:#f5faf9}
.external-receipt-items{display:flex;flex-wrap:wrap;gap:12px;margin:10px 0}
.external-receipt-items label{display:flex;flex-direction:column;gap:5px}
.external-receipt textarea{display:block;min-width:340px;max-width:100%;margin:10px 0}
.external-paging{display:flex;justify-content:flex-end;align-items:center;gap:10px;padding:10px}
</style>
