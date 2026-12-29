<script setup lang="ts">
import { existingGridAction as historical, useGridActions } from '../../Components/DataGrid/useGridActions'
import { withManualBusinessRisk, ManualBusinessRiskChallenge } from '../../lib/withManualBusinessRisk'
import type {OrderFieldRegistryProjection} from '../../Components/DataGrid/orderFieldRegistry'
import { orderSkuLabel } from '../../lib/orderSkuLabel'
import { orderCountryLabel } from '../../lib/countryStandard'
import { currentContactQuery } from '../../Components/Orders/orderContactQuery'
import { Head, Link, router } from '@inertiajs/vue3'
import { defineAsyncComponent } from 'vue'
import type { ColDef } from 'ag-grid-community'
import GlobalGridCell from '../../Components/DataGrid/GlobalGridCell.vue'
import OrderWorkflowGridCell from '../../Components/Orders/OrderWorkflowGridCell.vue'
import OrderWorkflowStatusPill from '../../Components/Orders/OrderWorkflowStatusPill.vue'
import OrderWarehouseRouteSelect from '../../Components/Orders/OrderWarehouseRouteSelect.vue'
import OrderWarehouseRouteGridCell from '../../Components/Orders/OrderWarehouseRouteGridCell.vue'
import GridBatchFooterControls from '../../Components/DataGrid/GridBatchFooterControls.vue'
import { publishGlobalFeedback } from '../../lib/globalFeedback'
import { currentCsrfHeaders } from '../../lib/csrfHeaders'
import { gridColumn, useGlobalGridListAdapter, type GridListRow } from '../../Components/DataGrid/useGlobalGridListAdapter'
const GlobalGrid = defineAsyncComponent(() => import('../../Components/DataGrid/GlobalGrid.vue'))
import { computed, defineComponent, onMounted, reactive, ref, watch } from 'vue'
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue'
import { pilotPageLayout } from '../../lib/workspaceKeepAlivePilot'
const PageLayout = pilotPageLayout(AuthenticatedLayout)
const inPilotHost = PageLayout !== AuthenticatedLayout
import { useWorkspaceActivity } from '../../lib/workspaceActivity'
const workspaceActivity = useWorkspaceActivity()
import StockExceptionConfirmDialog from '../../Components/Logistics/StockExceptionConfirmDialog.vue'
import OfflineWarehouseMap from '../../Components/Logistics/OfflineWarehouseMap.vue'
import AllocationRatePreview from '../../Components/Logistics/AllocationRatePreview.vue'
import SelectedAllocationCost from '../../Components/Logistics/SelectedAllocationCost.vue'
import OrderQuickView from '../../Components/Orders/OrderQuickView.vue'
import {fetchAllocationCost,costMoney,costNative,type AllocationCost} from '../../lib/allocationCostConfirmation'
import SkuCombobox from '../../Components/Products/SkuCombobox.vue'
import { allocationStockWarnings } from '../../lib/allocationStockWarning'
import { allocationGuidance } from '../../lib/allocationGuidance'

type Availability = { warehouse_id:number; warehouse_slug:string; warehouse_name:string; inventory_state:string; can_auto_allocate:boolean; quantity_on_hand:number|null; quantity_reserved:number|null; quantity_available:number|null; provider_raw_available?:number|null; provider_stock_warning?:string|null }
type GiftOption = { mapping_id:number; warehouse_id:number; warehouse_code:string; warehouse_name:string; fulfillment_product_id:number; fulfillment_sku:string; fulfillment_name:string; quantity_available:number|null; erp_quantity_available?:number|null; stock_gate_reason?:string|null; can_fulfill:boolean; priority:number }
type ReviewSelection = {source_code:string|null;warehouse_name:string|null;carrier:string|null;service:string|null;product_id:number|null;sku:string|null;product_summary:string|null;quantity:number;gift_mapping_id:number|null;availability:Availability[]}
type Item = { review_selection?:ReviewSelection|null; id:number; product_id:number|null; product_url:string|null; sku:string|null; source_sku:string|null; resolved_fulfillment_sku:string|null; product_summary:string|null; product_name?:string|null; material_full_name?:string|null; source_product_id?:number|null; source_availability?:Availability[]; previous_replacement_product_id?:number|null; unit_price?:string; quantity:number; availability:Availability[]; is_gift:boolean; gift_options_by_warehouse:Record<string,GiftOption[]> }
type PlanItem = { product_id:number|null; quantity:number; sku?:string|null; source_sku?:string|null; resolved_fulfillment_sku?:string|null; product_summary?:string|null }
type Segment = { source_type:'factory'|'warehouse'; source_code:string; warehouse_id:number|null; warehouse_name:string; carrier?:string|null; service?:string|null; carrier_selection_source?:string|null; items:PlanItem[] }
type PlanCost = { status:string; amount:number|null; currency:string|null; reason_code?:string|null; reason?:string|null }
type Zone = { status:string; zone:'west'|'east'|null; zone_label:string|null; postal_code:string|null; zip3:number|null; state:string|null; warehouse_priority:string[] }
type Plan = { plan_key:string; plan_type:'single'|'factory'|'split'; is_split:boolean; shipment_count:number; label:string; segments:Segment[]; cost:PlanCost; effective_cost?:number|null; execution_status:string; destination_zone?:Zone|null }
type AllocationDecision = { status:'system_recommendation'|'manual_review'; status_label:string; reason_code:string; manual_reasons:string[]; recommended_plan_key:string|null; recommended_plan:Plan|null; baseline_plan:Plan|null; estimated_cost:number|null; currency:string|null; estimated_saving:number|null; plans:Plan[]; can_use_recommendation:boolean; policy:{ system_is_advisory:boolean; human_confirmation_required:boolean; missing_data_falls_back_to_manual:boolean; same_order_item_quantity_split_allowed:boolean; max_sources:number; split_pattern:string } }
type DerivedOrderRecord = { order_id:number; erp_order_id:string|null; contact_user_name?:string|null; derived:boolean; suffix:string|null; warehouse_id:number|null; warehouse_code:string|null; warehouse_name:string|null; carrier?:string|null; service?:string|null; carrier_selection_source?:string|null; items:Array<{ sku:string|null; source_sku?:string|null; resolved_fulfillment_sku?:string|null; product_summary:string|null; quantity:number }> }
type ExistingAllocation = { status:string; decision_source:'system_recommendation'|'manual'; selected_plan_key:string|null; decision_note:string|null; plan_snapshot:(Plan & { derived_orders?:DerivedOrderRecord[];cost_confirmation?:AllocationCost })|null; submitted_at:string|null }
type CarrierRoute = { carrier:string|null; carrier_label:string|null; service:string|null; automatic:boolean }
type AllocationRejection = { source:string; reason:string; by:string|null; at:string|null }
type Order = { replacement_manual_route?:boolean; allocation_frozen?:boolean; read_only_parent?:boolean; assigned_history?:boolean; country_display?:string; germany_warehouse_eligible?:boolean; can_edit_items?:boolean; items_revision?:string; currency?:string; reallocation_token?:string|null; reallocation_generation?:number|null; order_kind?:string; workflow_status_projection?:{code:string;en:string;zh:string;color:string;source:string;mutable?:boolean}|null; workflow_revision?:number; can_edit_workflow_status?:boolean; workflow_status_options?:{code:string;zh:string;en:string;color:string;mutable:boolean}[]; routing_warehouse?:{code:string;name:string;source:string;revision:number}; allocation_rejection?: AllocationRejection|null; id:number; erp_order_id:string|null; contact_user_name?:string|null; external_order_number?:string|null; order_url:string|null; order_date?:string|null; amount?:string|null; amount_currency?:string|null; amount_source?:string|null; source_type?:string|null; order_status?:string|null; order_kind_label?:string|null; owner_label?:string|null; recipient_name:string|null; phone:string|null; country:string|null; province_state:string|null; city:string|null; address_line_1:string|null; address_line_2:string|null; postal_code:string|null; us_fulfillment_zone:Zone|null; carrier_routes:Record<string,CarrierRoute>; item_count:number; items:Item[]; allocation_decision:AllocationDecision; fulfillment_allocation:ExistingAllocation|null; domestic_reject_reason?:string|null }
type Warehouse = { id:number; slug:string; code:string; name:string; country_code:string|null; can_auto_allocate:boolean }
type CarrierOption = { value:string; label:string }
type Paginated<T> = { data:T[]; current_page:number; last_page:number; per_page:number; total:number }
type TabKey = 'pending'|'frozen'|'rejected'|'recommendation'|'inventory'|'manual'|'gift'|'processed'|'all'
type AllocationView = 'pending'|'frozen'|'rejected'|'processed'|'all'
const viewForTab = (tab:TabKey):AllocationView => ['frozen','rejected','processed','all'].includes(tab) ? tab as AllocationView : 'pending'

const props = defineProps<{reviewMode?:boolean; reviewWarehouseEdit?:boolean; reviewBusy?:boolean; reviewRateUrl?:string; costReviewAdmin?:boolean; costReviewEnabled?:boolean; costReviewPending?:number; orderFields?:OrderFieldRegistryProjection|null; orders:Paginated<Order>; warehouses:Warehouse[]; carrierOptions:CarrierOption[]; pendingTotal:number; frozenTotal?:number; allTotal?:number; processedTotal?:number; allocationView?:AllocationView; gridContact?:string; rejectionCount:number; rejectionNoticeVersion:string; rejectionFilter:boolean; canOperate:boolean; canArchive?:boolean; canViewHistoricalImportTool?:boolean; globalGridPilotAvailable?:boolean; globalGridPilotEnabled?:boolean; gridSearch?:string; canEditWorkflowStatus?:boolean; workflowStatusOptions?:{code:string;en:string;zh:string;color:string;mutable:boolean}[]; warehouseRouteOptions?:{code:string;name:string}[]; canEditWarehouseRoute?:boolean }>()
const emit=defineEmits<{(e:'review-close'):void;(e:'review-warehouse-change',changes:Array<{order_item_id:number;source_code:string}>):void}>()
const ReviewModalHost=defineComponent({inheritAttrs:false,setup(_props,{slots}){return ()=>slots.default?.()}})
const serverView = computed<AllocationView>(() => props.allocationView ?? (props.rejectionFilter ? 'rejected' : 'pending'))
const activeTab = ref<TabKey>(serverView.value)
watch(serverView, view => {
  if (viewForTab(activeTab.value) !== view) activeTab.value = view
})
const contactSearch = ref(props.gridContact ?? currentContactQuery().filter_contact ?? '')
watch(() => props.gridContact, value => { contactSearch.value = value ?? '' })
function allocationContext(tab:TabKey = activeTab.value) {
  const view = viewForTab(tab)
  return {
    ...(contactSearch.value ? { filter_contact:contactSearch.value } : {}),
    ...(view === 'rejected' ? { rejected:'1' } : {}),
    ...(view === 'all' || view === 'processed' || view === 'frozen' ? { allocation_view:view } : {}),
  }
}
// Only the dismissible banner is acknowledged per browser tab. The visible
// rejected tab and its server-backed count are never suppressed.
const rejectionNoticeKey = computed(() => 'erp-wait-stock-rejection-alert-v2:' + props.rejectionNoticeVersion)
const rejectionNoticeDismissed = ref(true)
function loadRejectionNotice() {
  try { rejectionNoticeDismissed.value = sessionStorage.getItem(rejectionNoticeKey.value) === 'dismissed' }
  catch { rejectionNoticeDismissed.value = false }
}
onMounted(()=>{if(props.reviewMode){const order=props.orders.data[0];if(order)openPlan(order)}else loadRejectionNotice()})
watch(rejectionNoticeKey,()=>{if(!props.reviewMode)loadRejectionNotice()})
function dismissRejectionNotice() {
  rejectionNoticeDismissed.value = true
  try { sessionStorage.setItem(rejectionNoticeKey.value, 'dismissed') } catch { /* no storage permission */ }
}
function changeTab(tab:TabKey) {
  if (viewForTab(tab) === serverView.value) { activeTab.value = tab; return }
  activeTab.value = tab
  const term = (props.gridSearch ?? '').trim()
  router.get('/logistics/wait-stock', {
    ...allocationContext(tab),
    ...(term ? { search:term } : {}),
    per_page:props.orders.per_page,
    global_grid:props.globalGridPilotEnabled ? '1' : '0',
    page:1,
  }, { preserveScroll:true, preserveState:true, replace:true })
}
const selectedOrderId = ref<number|null>(null)
const quickOrder = ref<{path:string;number:string}>()
function openOrderQuickView(order:Order){
  if(!Number.isSafeInteger(order.id)||order.id<1)return
  quickOrder.value={path:'/orders/'+order.id,number:order.erp_order_id??order.external_order_number??String(order.id)}
}
watch(selectedOrderId,()=>{quickOrder.value=undefined})
const decisionNote = ref('')
const submitError = ref('')
const submitting = ref(false)
type EditItem = {id:number|null; product_id:number|null; sku:string; product_summary:string; quantity:number; unit_price:string}
const itemEdit = ref<{orderId:number; revision:string; rows:EditItem[]; reason:string}|null>(null)
const itemSaving=ref(false)
const itemError=ref('')
const draftNotes=reactive<Record<number,string>>({})
function canEditItems(order:Order){
  return !props.reviewMode && props.canOperate && order.can_edit_items===true && !!order.items_revision && !processed(order)
}
function addEditItem(){
  itemEdit.value?.rows.push({id:null,product_id:null,sku:'',product_summary:'',quantity:1,unit_price:'0.00'})
}
function startItemEdit(order:Order,removeId?:number){
  if(!canEditItems(order)||submitting.value||itemSaving.value)return
  if(removeId!==undefined && order.items.length<=1)return
  closeReplacement()
  itemError.value=''
  itemEdit.value={orderId:order.id,revision:order.items_revision!,
    rows:order.items.filter(item=>item.id!==removeId).map(item=>({
      id:item.id, product_id:item.product_id, sku:item.sku??'', product_summary:item.product_summary??'',
      quantity:item.quantity,unit_price:item.unit_price??'',
    })),reason:''}
  if(removeId===undefined)addEditItem()
}
function removeEditItem(index:number){
  if(itemEdit.value && itemEdit.value.rows.length>1)itemEdit.value.rows.splice(index,1)
}
function cancelItemEdit(){if(!itemSaving.value){itemEdit.value=null;itemError.value=''}}
function saveItemEdit(order:Order){
  const edit=itemEdit.value
  if(!edit||edit.orderId!==order.id||!canEditItems(order)||itemSaving.value)return
  if(edit.rows.length<1||edit.rows.some(row=>!row.product_id||!Number.isInteger(Number(row.quantity))||Number(row.quantity)<1||row.unit_price===''||!/^\d+(\.\d{1,2})?$/.test(String(row.unit_price)))){
    itemError.value='请选择有效 SKU，并填写正确数量和单价。';return
  }
  itemSaving.value=true;itemError.value=''
  const base=order.order_kind==='kol_fulfillment'?'/kol/orders':'/customers/orders'
  router.patch(base+'/'+order.id,{
    items:edit.rows.map(row=>({id:row.id,product_id:row.product_id,product_summary:row.product_summary,quantity:Number(row.quantity),unit_price:row.unit_price})),
    expected_revision:edit.revision,amendment_reason:edit.reason,
  },{
    preserveScroll:true,preserveState:true,
    onSuccess:()=>{
      itemEdit.value=null;itemSaving.value=false
      delete manualAssignments[order.id];delete manualCarriers[order.id];delete manualGiftMappings[order.id];delete replacementSelections[order.id]
      const fresh=props.orders.data.find(row=>row.id===order.id)
      if(fresh)openPlan(fresh);else closePlan()
      publishGlobalFeedback({state:'SUCCESS',title:'订单商品已更新',message:'已重新读取订单商品和库存，请确认新的分仓方案。'})
    },
    onError:errors=>{itemError.value=String(errors.items??Object.values(errors).find(Boolean)??'商品保存失败，请核对订单。')},
    onFinish:()=>{itemSaving.value=false},
  })
}
const stockConfirmOpen = ref(false)
const reallocationConfirmOpen = ref(false)
const stockServerWarning = ref('')

const localSubmitted = reactive<Record<number,{source:'system_recommendation'|'manual';submittedAt:string}>>({})
const manualAssignments = reactive<Record<number,Record<number,string>>>({})
const manualGiftMappings = reactive<Record<number,Record<number,string>>>({})
const manualCarriers = reactive<Record<number,Record<string,string>>>({})
type AllocationProduct = {id:number;sku:string;name:string;material_full_name?:string|null;is_active?:boolean}
const replacementProducts = ref<AllocationProduct[]>([])
const replacementCatalogLoaded = ref(false)
const replacementCatalogLoading = ref(false)
const replacementSelections = reactive<Record<number,Record<number,string>>>({})
const replacementAvailability = reactive<Record<number,Availability[]>>({})
const replacementLoading = ref(0)
const replacementSearch = reactive<Record<number,string>>({})
const replacementOpen = ref<number|null>(null)
function openReplacement(item:Item){
  if(replacementOpen.value!==item.id)replacementSearch[item.id]=''
  replacementOpen.value=item.id
  void loadReplacementCatalog()
}
function replacementLabel(order:Order,item:Item){
  const p=chosenReplacement(order,item)
  return p ? p.sku+' · '+p.name : ((item.previous_replacement_product_id?item.source_sku:item.sku)||'原商品')+' · 保持原商品'
}
function closeReplacement(){ replacementOpen.value=null }
function chosenReplacement(order:Order,item:Item) {
  const id = Number(replacementSelections[order.id]?.[item.id] || 0)
  return replacementProducts.value.find(p=>p.id===id)
}
function effectiveItem(order:Order,item:Item):Item {
  if(props.reviewMode){const chosen=item.review_selection;return chosen?{...item,product_id:chosen.product_id,sku:chosen.sku,quantity:chosen.quantity,product_summary:chosen.product_summary,availability:chosen.availability??[]}:item}
  const p=chosenReplacement(order,item)
  if(p)return {...item,product_id:p.id,sku:p.sku,product_summary:p.name,availability:replacementAvailability[p.id]??[]}
  if(replacementSelections[order.id]?.[item.id])return {...item,availability:[]}
  return item.previous_replacement_product_id ? {...item,product_id:item.source_product_id??null,sku:item.source_sku??item.sku,availability:item.source_availability??[]} : item
}
function filteredReplacementProducts(item:Item,order:Order) {
  const term=(replacementSearch[item.id]??'').trim().toLowerCase()
  const selected=chosenReplacement(order,item)
  const matches = replacementProducts.value.filter(p=>p.id!==(item.previous_replacement_product_id?item.source_product_id:item.product_id) && (p.id===selected?.id || !term || [p.sku,p.name,p.material_full_name].some(v=>v?.toLowerCase().includes(term))))
  const visible = matches.slice(0,100)
  if(selected && !visible.some(p=>p.id===selected.id))visible.unshift(selected)
  return visible
}
async function loadReplacementCatalog(){
  if(replacementCatalogLoaded.value||replacementCatalogLoading.value)return
  replacementCatalogLoading.value=true
  try{
    const r=await workspaceActivity.request('/logistics/wait-stock/allocation-products',{credentials:'same-origin',headers:{Accept:'application/json'}})
    if(!r.ok)throw new Error('产品目录读取失败')
    replacementProducts.value=(await r.json()).products??[]
    replacementCatalogLoaded.value=true
  }catch{submitError.value='产品目录读取失败，请重试。'}finally{replacementCatalogLoading.value=false}
}
async function selectReplacement(order:Order,item:Item,value:string){
  closeReplacement()
  replacementSearch[item.id]=''
  replacementSelections[order.id] ||= {}
  replacementSelections[order.id][item.id]=value
  manualAssignments[order.id][item.id]=''
  submitError.value=''
  if(!value)return
  await fetchReplacementAvailability(Number(value))
}
async function fetchReplacementAvailability(id:number){
  delete replacementAvailability[id]
  replacementLoading.value++
  try{
    const r=await workspaceActivity.request('/logistics/wait-stock/allocation-products?product_id='+id,{credentials:'same-origin',headers:{Accept:'application/json'}})
    if(!r.ok)throw new Error('库存读取失败')
    replacementAvailability[id]=(await r.json()).availability??[]
  }catch{replacementAvailability[id]=[];submitError.value='替换商品库存读取失败，库存未知，请人工核实。'}finally{replacementLoading.value--}
}

// Reuse the domestic Global Grid's selection and single compact footer.
// Selection is intentionally scoped to the visible server page and business tab.
const selectedBulkOrderIds = ref<number[]>([])
const bulkBusy = ref(false)
type BatchReview = {action:string; label:string; ids:number[]; skipped:number[]; revisions:Record<string,number>; quotes?:Record<string,AllocationCost>; costError?:string; costLoading?:boolean}
const batchReview = ref<BatchReview|null>(null)

const gridSearchText = ref(props.gridSearch ?? '')
watch(() => props.gridSearch, value => { gridSearchText.value=value??'' })
const searchAllocationGrid = (value:string) => { gridSearchText.value=value; gridNavigation.search(value) }
const gridNavigation = useGlobalGridListAdapter({
  path: '/logistics/wait-stock',
  enabled: () => !!props.globalGridPilotEnabled,
  search: () => gridSearchText.value,
  pageSize: () => props.orders.per_page,
  context: () => allocationContext(),
})
function filterAllocationColumn(filter:{colId:string;value:string}) {
  if (filter.colId !== 'contact') return
  contactSearch.value = filter.value.trim()
  gridNavigation.page(1)
}
const allocationGridRows = computed<GridListRow[]>(() => filteredOrders.value.map((order,index) => ({
  id: order.id,
  line: (props.orders.current_page-1)*props.orders.per_page+index+1,
  order_number: order.erp_order_id ?? '—',contact_user_name:order.contact_user_name??'未分配',
  order_url: order.order_url,
  workflow_status: order.workflow_status_projection?.zh ?? '—',
  workflow_status_projection: order.workflow_status_projection,
  workflow_revision: order.workflow_revision ?? 0,
  routing_warehouse:order.routing_warehouse,
  can_edit_warehouse_route:Boolean(props.canEditWarehouseRoute&&!order.read_only_parent),
  warehouse_route_name:order.routing_warehouse?.name??'未分仓',
  can_edit_workflow_status: Boolean(order.can_edit_workflow_status),
  workflow_status_options: order.workflow_status_options,
  order_kind:order.order_kind,
  original_number: order.external_order_number ?? '—',
  order_date: order.order_date ?? '—',
  order_kind_display: order.order_kind_label ?? '—',
  source_type: order.source_type ?? '—',
  order_status: order.order_status ?? '—',
  sku_summary: order.items.map(orderSkuLabel).join(' / ') || '—',
  quantity: order.items.map(item => item.quantity).join(' / ') || '—',
  total_quantity: order.item_count,
  amount: order.amount === null || order.amount === undefined ? '—' : `${order.amount} ${order.amount_currency ?? 'USD'}`,
  recipient: order.recipient_name ?? '—',
  phone: order.phone ?? '—',
  country: order.country ?? '—',
  province: order.province_state ?? '—',
  city: order.city ?? '—',
  postal_code: order.postal_code ?? '—',
  address: [order.address_line_1,order.address_line_2].filter(Boolean).join(', ') || '—',
  zone: order.country==='US' ? zoneShort(order) : '—',
  warehouse_priority: zonePriorityLabel(order.us_fulfillment_zone),
  proposed_warehouse: order.allocation_decision.recommended_plan?.segments.map(segment=>segment.warehouse_name).join(' / ') || '—',
  proposed_cost: money(order.allocation_decision.estimated_cost,order.allocation_decision.currency),
  advice: guidanceFor(order).title,
  status: guidanceFor(order).status,
  gift: hasGift(order) ? '含礼品 · 待核实' : '无礼品',
  owner: order.owner_label ?? '—',
  rejection_state: order.allocation_rejection ? '已驳回' : '—',
  rejection_type: order.allocation_rejection?.source ?? '—',
  reject_reason: order.allocation_rejection?.reason ?? '—',
  reject_by: order.allocation_rejection?.by ?? '—',
  reject_at: order.allocation_rejection?.at ? new Date(order.allocation_rejection.at).toLocaleString('zh-CN') : '—',
})))
// Shared account-level column preferences: all available fields are configurable,
// while only the high-value daily allocation columns appear on first load.
const rowActions = useGridActions(() => [historical('open_allocation_plan','查看方案／记录')])
const allocationGridColumns: ColDef<GridListRow>[] = [
  gridColumn({colId:'line',field:'line',headerName:'#',width:66}),
  gridColumn({colId:'order_number',field:'order_number',headerName:'订单号',width:185,
    pinned:'left',lockPinned:true,
    cellRenderer:GlobalGridCell,cellRendererParams:{mode:'link',hrefFor:(r:GridListRow)=>r.order_url}}),
  gridColumn({colId:'contact',field:'contact_user_name',headerName:'订单联络人',width:145}),
  gridColumn({colId:'workflow_status',field:'workflow_status',headerName:'订单状态',width:182,
    cellRenderer:OrderWorkflowGridCell,
    cellRendererParams:{workflowStatusOptions:props.workflowStatusOptions??[],canEditWorkflowStatus:props.canEditWorkflowStatus??false}}),
  gridColumn({colId:'warehouse_route',field:'warehouse_route_name',headerName:'所属分仓',width:192,
    cellRenderer:OrderWarehouseRouteGridCell,
    cellRendererParams:{warehouseRouteOptions:props.warehouseRouteOptions??[],canEditWarehouseRoute:props.canEditWarehouseRoute??false}}),
  // Rejected orders are actionable exceptions: keep their warning/reason
  // beside the pinned order number, not after a long horizontally-scrolling table.
  gridColumn({colId:'rejection_state',field:'rejection_state',headerName:'驳回状态',width:115}),
  gridColumn({colId:'reject_reason',field:'reject_reason',headerName:'驳回原因',width:235,tooltipField:'reject_reason'}),
  gridColumn({colId:'rejection_type',field:'rejection_type',headerName:'驳回来源',width:110,hide:true}),
  gridColumn({colId:'reject_by',field:'reject_by',headerName:'驳回人员',width:120,hide:true}),
  gridColumn({colId:'reject_at',field:'reject_at',headerName:'驳回时间',width:175,hide:true}),
  gridColumn({colId:'original_number',field:'original_number',headerName:'原始订单号',width:190,hide:true}),
  gridColumn({colId:'order_date',field:'order_date',headerName:'订单日期',width:125}),
  gridColumn({colId:'order_kind',field:'order_kind_display',headerName:'订单类型',width:140,hide:true}),
  gridColumn({colId:'source_type',field:'source_type',headerName:'订单来源',width:135,hide:true}),
  gridColumn({colId:'order_status',field:'order_status',headerName:'原始状态',width:135,hide:true}),
  gridColumn({colId:'sku',field:'sku_summary',headerName:'SKU',width:235}),
  gridColumn({colId:'quantity',field:'quantity',headerName:'数量',width:105}),
  gridColumn({colId:'total_quantity',field:'total_quantity',headerName:'SKU 总件数',width:115,hide:true}),
  gridColumn({colId:'amount',field:'amount',headerName:'金额',width:135}),
  gridColumn({colId:'recipient',field:'recipient',headerName:'收件人',width:145}),
  gridColumn({colId:'phone',field:'phone',headerName:'电话',width:160,hide:true}),
  gridColumn({colId:'country',field:'country',headerName:'国家',width:100}),
  gridColumn({colId:'province',field:'province',headerName:'省 / 州',width:130,hide:true}),
  gridColumn({colId:'city',field:'city',headerName:'城市',width:145,hide:true}),
  gridColumn({colId:'postal_code',field:'postal_code',headerName:'邮编',width:115,hide:true}),
  gridColumn({colId:'address',field:'address',headerName:'详细地址',width:260,hide:true}),
  gridColumn({colId:'zone',field:'zone',headerName:'美国分区',width:130,hide:true}),
  gridColumn({colId:'warehouse_priority',field:'warehouse_priority',headerName:'优先仓',width:210,hide:true}),
  gridColumn({colId:'proposed_warehouse',field:'proposed_warehouse',headerName:'推荐仓库',width:175,hide:true}),
  gridColumn({colId:'proposed_cost',field:'proposed_cost',headerName:'预计成本',width:125,hide:true}),
  gridColumn({colId:'advice',field:'advice',headerName:'系统建议',width:225}),
  gridColumn({colId:'status',field:'status',headerName:'分仓状态',width:140,
    cellRenderer:GlobalGridCell,cellRendererParams:{mode:'badge'}}),
  gridColumn({colId:'gift',field:'gift',headerName:'礼品',width:145,hide:true}),
  gridColumn({colId:'owner',field:'owner',headerName:'负责人',width:160,hide:true}),
  gridColumn({colId:'actions',field:'id',headerName:'操作',width:132,
    pinned:'right',
    cellRenderer:GlobalGridCell,cellRendererParams:{mode:'actions',...rowActions.renderer,actionsFor:(r:GridListRow)=>{
      const order=props.orders.data.find(item=>item.id===r.id)
      return order ? [{id:'open_allocation_plan',label:order.replacement_manual_route?'补发分仓':processed(order)?'查看记录':'查看方案',onClick:()=>openPlan(order)}] : []
    }}}),
]
// Keep the visual warning across normal and pinned cells without changing
// shared Global Grid layout or business selection logic.
for (const column of allocationGridColumns) {
  column.cellClass = params => params.data?.rejection_state === '已驳回' ? 'allocation-rejected-cell' : ''
}
const allocationPager = computed(()=>({current_page:props.orders.current_page,last_page:props.orders.last_page,per_page:props.orders.per_page,total:props.orders.total}))

const selectedOrder = computed(() => props.orders.data.find(order => order.id === selectedOrderId.value) ?? null)
const selectedStockWarnings = computed(() => {
  const order = selectedOrder.value
  if (!order) return []
  return allocationStockWarnings(order.items.filter(item => manualAssignments[order.id]?.[item.id] !== 'OUTSOURCE').map(item => {
    const code = canonicalWarehouseCode(manualAssignments[order.id]?.[item.id] ?? '')
    const warehouse = props.warehouses.find(w => w.code.toUpperCase() === code.toUpperCase())
    const actual = effectiveItem(order,item)
    const availability = actual.availability.find(stock => stock.warehouse_id === warehouse?.id)
    return {
      productId: actual.product_id,
      sku: actual.sku ?? '未绑定 SKU',
      quantity: item.quantity,
      warehouseCode: code,
      warehouseName: warehouse?.name ?? code,
      availableQuantity: availability?.quantity_available ?? null,
      isGift: item.is_gift,
    }
  }))
})

// An overseas rejection revokes the *effective* completion state even when
// historical fulfillment_allocations.status still says submitted. Keep a
// successful local reallocation processed until the refreshed server page lands.
const processed = (order:Order) => !props.reviewMode && Boolean(order.read_only_parent || (order.assigned_history && !order.allocation_rejection) || localSubmitted[order.id]
  || (order.fulfillment_allocation?.status === 'submitted' && !order.allocation_rejection))
const hasGift = (order:Order) => order.items.some(item => item.is_gift)
const guidanceById = computed(() => new Map(props.orders.data.map(order =>
  [order.id, order.replacement_manual_route && !props.reviewMode && !processed(order) ? { ...allocationGuidance(order, props.warehouses.filter(w=>warehouseAllowed(order,w.code)), false), group:'manual' as const, title:'补发订单 · 人工分仓', status:'待分仓' } : allocationGuidance(order, props.warehouses.filter(w=>warehouseAllowed(order,w.code)), processed(order))] as const)))
const guidanceFor = (order:Order) => guidanceById.value.get(order.id)!
const newlyProcessed = computed(() => props.orders.data.filter(order => localSubmitted[order.id] && !(order.fulfillment_allocation?.status === 'submitted' && !order.allocation_rejection)).length)
const counts = computed(() => ({
  pending: Math.max(0, props.pendingTotal - (activeTab.value==='frozen' ? 0 : newlyProcessed.value)),
  frozen: props.frozenTotal ?? 0,
  all: props.allTotal ?? props.pendingTotal,
  rejected: props.rejectionCount,
  recommendation: props.orders.data.filter(order => !processed(order) && guidanceFor(order).group === 'recommendation').length,
  inventory: props.orders.data.filter(order => !processed(order) && guidanceFor(order).group === 'inventory').length,
  manual: props.orders.data.filter(order => !processed(order) && guidanceFor(order).group === 'manual').length,
  gift: props.orders.data.filter(order => !processed(order) && hasGift(order)).length,
  processed: props.processedTotal === undefined ? props.orders.data.filter(processed).length : props.processedTotal + newlyProcessed.value,
}))
const filteredOrders = computed(() => props.orders.data.filter(order => {
  if (activeTab.value === 'all') return true
  if (activeTab.value === 'frozen') return !processed(order) && !!order.allocation_frozen
  if (order.allocation_frozen) return false
  if (activeTab.value === 'rejected') return !processed(order) && !!order.allocation_rejection
  if (activeTab.value === 'processed') return processed(order)
  if (processed(order)) return false
  if (activeTab.value === 'gift') return hasGift(order)
  if (activeTab.value === 'pending') return true
  return guidanceFor(order).group === activeTab.value
}))
type BulkChoice = {value:string;label:string;reasonRequired?:boolean}
const bulkOptions = computed<BulkChoice[]>(() => {
  const options:BulkChoice[]=[]
  if(activeTab.value==='frozen')return options
  if (props.canOperate && activeTab.value!=='processed' && activeTab.value!=='gift') {
    options.push(
      {value:'recommend',label:'批量采用系统推荐'},
      ...warehouseOptions.value.map(warehouse=>({value:'warehouse:'+warehouse.code,label:'统一分仓：'+warehouse.name})),
    )
  }
  // Reuse Domestic's audited operational archive endpoint; archival has its
  // own permission and is intentionally allowed on gift/processed tabs.
  if (props.canArchive) options.push({value:'archive',label:'批量归档'})
  return options
})
function onBulkSelectionChanged(rows:GridListRow[]){
  const shown=new Set(filteredOrders.value.map(order=>order.id))
  selectedBulkOrderIds.value=[...new Set(rows.map(row=>Number(row.id))
    .filter(id=>Number.isSafeInteger(id)&&id>0&&shown.has(id)))]
}
watch(()=>[activeTab.value,props.orders.current_page,props.orders.per_page,props.gridSearch],()=>{
  selectedBulkOrderIds.value=[]
  batchReview.value=null
})
watch(()=>props.orders.data,()=>{
  const shown=new Set(filteredOrders.value.map(order=>order.id))
  selectedBulkOrderIds.value=selectedBulkOrderIds.value.filter(id=>shown.has(id))
})
const selectedBulkOrders = computed(()=>props.orders.data.filter(order=>selectedBulkOrderIds.value.includes(order.id)))
function eligibleForBatch(order:Order,action:string):boolean {
  if (action==='archive') return props.canArchive===true && !order.allocation_frozen
  if(order.read_only_parent||order.allocation_frozen||order.replacement_manual_route)return false
  if (processed(order) || !order.items.length || hasGift(order)) return false
  if (action==='recommend') return !!order.allocation_decision.can_use_recommendation
    && !!order.allocation_decision.recommended_plan_key
  return action.startsWith('warehouse:') && warehouseOptionsFor(order).some(
    warehouse=>action==='warehouse:'+warehouse.code)
}
async function prepareGridBatch(payload:{action:string;reason:string}){
  if (bulkBusy.value || !bulkOptions.value.some(option=>option.value===payload.action)) return
  const ids=selectedBulkOrders.value.filter(order=>eligibleForBatch(order,payload.action)).map(order=>order.id)
  if (payload.action==='archive' && ids.length>50) {
    publishGlobalFeedback({state:'BLOCKED',title:'一次最多归档 50 条',
      message:'请减少勾选数量，归档接口每批最多处理 50 单。'})
    return
  }
  const skipped=selectedBulkOrderIds.value.filter(id=>!ids.includes(id))
  batchReview.value={
    action:payload.action,
    label:bulkOptions.value.find(option=>option.value===payload.action)?.label??'批量操作',
    ids,skipped,revisions:Object.fromEntries(selectedBulkOrders.value.filter(o=>ids.includes(o.id)&&o.workflow_revision!==undefined).map(o=>[String(o.id),o.workflow_revision!])),
  }
  const draft=batchReview.value
  if(payload.action==='archive'){await confirmGridBatch();return}
  if(!ids.length||!draft)return
  const action=draft.action==='recommend'?'recommend':'warehouse'
  const planKeys:Record<string,string>={}
  for(const id of ids){const key=props.orders.data.find(o=>o.id===id)?.allocation_decision.recommended_plan_key;if(key)planKeys[String(id)]=key}
  draft.costLoading=true
  try{
    const res=await workspaceActivity.request('/logistics/wait-stock/batch-allocation/cost-preview',{method:'POST',credentials:'same-origin',headers:{Accept:'application/json','Content-Type':'application/json',...currentCsrfHeaders()},body:JSON.stringify({order_ids:ids,action,warehouse_code:action==='warehouse'?draft.action.slice('warehouse:'.length):undefined,plan_keys:planKeys})})
    if(!res.ok)throw new Error('批量费用预估失败')
    const body=await res.json() as {results:Array<{order_id:number;ok:boolean;quote?:AllocationCost;message?:string}>}
    if(batchReview.value!==draft)return
    if(!Array.isArray(body.results))throw new Error('批量费用数据无效')
    draft.quotes={}
    for(const r of body.results){if(r.ok&&r.quote)draft.quotes[String(r.order_id)]=r.quote}
    const failed=ids.filter(id=>!draft.quotes?.[String(id)])
    draft.skipped=[...draft.skipped,...failed]
    draft.ids=ids.filter(id=>!!draft.quotes?.[String(id)])
  }catch{if(batchReview.value===draft)draft.costError='批量费用预估暂不可用，请返回重试；缺失报价本身不影响分仓。'}
  finally{if(batchReview.value===draft)draft.costLoading=false}
}
async function confirmGridBatch(){
  const draft=batchReview.value
  if (!draft || bulkBusy.value || !draft.ids.length || draft.costLoading || (draft.action!=='archive'&&!draft.quotes)) return
  const archive=draft.action==='archive'
  if (archive ? !props.canArchive : !props.canOperate) return
  const action=draft.action==='recommend'?'recommend':'warehouse'
  const warehouseCode=action==='warehouse'?draft.action.slice('warehouse:'.length):undefined
  const planKeys:Record<string,string>={}
  if(action==='recommend'){
    for(const id of draft.ids){
      const key=props.orders.data.find(order=>order.id===id)?.allocation_decision.recommended_plan_key
      if(key)planKeys[String(id)]=key
    }
  }
  bulkBusy.value=true
  batchReview.value=null
  try {
    const submit=async(body:Record<string,unknown>)=>{
      const response=await workspaceActivity.request(archive?'/orders/archive/batch':'/logistics/wait-stock/batch-allocation',{
      method:'POST',credentials:'same-origin',cache:'no-store',
      headers:{Accept:'application/json','Content-Type':'application/json',...currentCsrfHeaders()},
      body:JSON.stringify(body),
    })
    const result=await response.json().catch(()=>({})) as {
      message?:string;error_code?:string; results?:Array<{order_id:number;ok:boolean;message:string;status?:string}>}
    if(response.status===409 && result.error_code==='MANUAL_BUSINESS_RISK_CONFIRMATION_REQUIRED')throw new ManualBusinessRiskChallenge(result)
    if(!response.ok){
      if(response.status===419)throw new Error('登录令牌过期，请刷新页面并确认订单后重试。')
      throw new Error(result.message??'提交未确认，请刷新检查订单状态。')
    }
    return result
    }
    const result=archive?await withManualBusinessRisk('批量归档',{order_ids:draft.ids},submit):await submit({order_ids:draft.ids,action,warehouse_code:warehouseCode,
        plan_keys:planKeys,confirmed:true,workflow_revisions:draft.revisions,cost_tokens:Object.fromEntries(Object.entries(draft.quotes??{}).map(([id,q])=>[id,q.confirmation_token]))})
    if(result===null)return
    const rows=result.results??[]
    const success=rows.filter(row=>row.ok)
    const failed=rows.filter(row=>!row.ok)
    const awaitingReview=success.filter(row=>row.status==='cost_review_pending').length
    if (!archive) {
      for(const row of success.filter(row=>row.status!=='cost_review_pending')){
        localSubmitted[row.order_id]={source:action==='recommend'?'system_recommendation':'manual',
          submittedAt:new Date().toISOString()}
      }
    }
    selectedBulkOrderIds.value=failed.map(row=>row.order_id)
    publishGlobalFeedback({
      state:failed.length?'BLOCKED':'SUCCESS',
      title:(archive?'批量归档':'批量分仓')+'：成功 '+success.length+' 条，失败 '+failed.length+' 条'+(awaitingReview?'，待费用审核 '+awaitingReview+' 条':''),
      message:failed.length?failed.slice(0,8).map(row=>{
        const order=props.orders.data.find(order=>order.id===row.order_id)
        return (order?.erp_order_id??row.order_id)+'：'+row.message
      }).join('；'):(archive?'已归档至运营归档清单。':'所有成功订单均已逐单经过原有分仓门禁。'),
    })
    router.reload({only:['orders','pendingTotal','frozenTotal','allTotal','processedTotal','rejectionCount','costReviewPending']})
  } catch(error){
    publishGlobalFeedback({state:'ERROR',title:archive?'批量归档未确认':'批量分仓未确认',
      message:(error instanceof Error?error.message:'请求失败')+
        (archive?'；请先核对运营归档清单，勿直接重复提交。':'；先刷新检查已分仓订单，勿直接重复提交。')})
  } finally {bulkBusy.value=false}
}

const warehouseOptions = computed(() => [
  ...props.warehouses.filter(w => ['FACTORY','US-NY','US-LA','US-SM','US-AMZ','DE','CA','TINGON'].includes(w.code.toUpperCase())),
  { id:-1, slug:'outsource', code:'OUTSOURCE', name:'外采 → 中国工厂发货', country_code:'CN', can_auto_allocate:false },
])
const canonicalWarehouseCode = (code:string) => { const upper = code.trim().toUpperCase(); return upper === 'US-SJ' ? 'US-SM' : upper === 'DE-TIANYUN' ? 'DE' : upper }
function countryDisplay(order:Order){return order.country_display ?? orderCountryLabel(order.country)}
function warehouseAllowed(order:Order,code:string){return canonicalWarehouseCode(code)!=='DE'||order.germany_warehouse_eligible===true}
function warehouseOptionsFor(order:Order){return warehouseOptions.value.filter(w=>warehouseAllowed(order,w.code))}
const selectedWarehouseOptions=computed(()=>selectedOrder.value?warehouseOptionsFor(selectedOrder.value):[])
// Show only destination-eligible geographical warehouse references.
const mapWarehouses = computed(() => props.warehouses.filter(w=>!!selectedOrder.value&&warehouseAllowed(selectedOrder.value,w.code)).map(w => ({ id:w.id, code:canonicalWarehouseCode(w.code), name:w.name })))
const mapAddress = computed(() => {
  const o = selectedOrder.value
  return o ? { country:o.country??undefined, city:o.city??undefined, province_state:o.province_state??undefined, postal_code:o.postal_code??undefined } : null
})
const mapItems = computed(() => {
  const o = selectedOrder.value
  if (!o) return []
  return o.items.map(item => {
    const i = processed(o) ? item : effectiveItem(o,item)
    return { sku:i.sku??undefined, productId:i.product_id, is_gift:i.is_gift, quantity:i.quantity,
      availability:i.availability.map(a => ({ warehouseId:a.warehouse_id, available:a.inventory_state==='confirmed' ? a.quantity_available : null })) }
  })
})

const sourceLabel = (code:string) => { const canonical=canonicalWarehouseCode(code); return canonical==='OUTSOURCE' ? '外采 → 中国工厂发货' : props.warehouses.find(w => canonicalWarehouseCode(w.code) === canonical)?.name ?? canonical }
const carrierLabel = (carrier:string|null|undefined) => props.carrierOptions.find(row => row.value === carrier)?.label ?? carrier ?? '—'
const zonePriorityLabel = (zone:Zone|null) => !zone?.warehouse_priority?.length ? '—' : zone.warehouse_priority.map(sourceLabel).join(' → ')
const zoneShort = (order:Order) => order.us_fulfillment_zone?.status === 'matched' ? order.us_fulfillment_zone.zone_label ?? '已识别' : (order.country === 'US' ? '需人工确认' : '—')

function money(v:number|null|undefined,c:string|null|undefined){ if(v==null||!c)return '—'; return `${c==='CNY'?'¥':c+' '}${Number(v).toFixed(2)}` }
function addressLine(order:Order){ return [order.address_line_1,order.address_line_2,order.city,order.province_state,order.postal_code,order.country].filter(Boolean).join(', ') }
function recommendedSegment(order:Order,item:Item){ return order.allocation_decision.recommended_plan?.segments.find(segment => segment.items.some(planItem => (item.product_id != null && planItem.product_id === item.product_id) || (!!item.sku && planItem.sku === item.sku))) }
function defaultCarrier(order:Order,source:string){ const canonical=canonicalWarehouseCode(source); return order.carrier_routes?.[canonical]?.carrier ?? order.carrier_routes?.[source]?.carrier ?? '' }
function ensureManual(order:Order){
  manualAssignments[order.id] ||= {}; manualGiftMappings[order.id] ||= {}; manualCarriers[order.id] ||= {}
  for(const item of order.items){
    if(!(item.id in manualAssignments[order.id])) manualAssignments[order.id][item.id]=canonicalWarehouseCode(recommendedSegment(order,item)?.source_code ?? '')
    if(!(item.id in manualGiftMappings[order.id])) manualGiftMappings[order.id][item.id]=''
    if(!warehouseAllowed(order,manualAssignments[order.id][item.id])){manualAssignments[order.id][item.id]='';manualGiftMappings[order.id][item.id]=''}
    const source=manualAssignments[order.id][item.id]
    if(source && !(source in manualCarriers[order.id])) manualCarriers[order.id][source]=recommendedSegment(order,item)?.carrier ?? defaultCarrier(order,source)
  }
}
function openPlan(order:Order){
  if(order.replacement_manual_route && !props.reviewMode && order.order_url){ router.visit(order.order_url); return }
  closeReplacement()
  replacementSelections[order.id] ||= {}
  selectedOrderId.value=order.id; decisionNote.value=draftNotes[order.id]??order.fulfillment_allocation?.decision_note??''; submitError.value=''; ensureManual(order)
  if(props.reviewMode){
    for(const item of order.items){
      const choice=item.review_selection
      const source=canonicalWarehouseCode(choice?.source_code??'')
      manualAssignments[order.id][item.id]=source
      manualGiftMappings[order.id][item.id]=choice?.gift_mapping_id?String(choice.gift_mapping_id):''
      if(source)manualCarriers[order.id][source]=choice?.carrier??''
    }
    return
  }
  if(processed(order))return
  for(const item of order.items){
    if(item.previous_replacement_product_id && !(item.id in replacementSelections[order.id])){
      replacementSelections[order.id][item.id]=String(item.previous_replacement_product_id)
      manualAssignments[order.id][item.id]=''
      void loadReplacementCatalog()
      void fetchReplacementAvailability(item.previous_replacement_product_id)
    }
  }
}
function closePlan(){ if(props.reviewMode){if(!props.reviewBusy)emit('review-close');return} if(itemSaving.value)return; cancelItemEdit(); closeReplacement(); selectedOrderId.value=null; submitError.value=''; stockConfirmOpen.value=false; reallocationConfirmOpen.value=false }
const adjacentOrders = computed(() => filteredOrders.value)
const adjacentIndex = computed(() => adjacentOrders.value.findIndex(order => order.id===selectedOrderId.value))
function adjacentOrder(direction:-1|1){
  return adjacentIndex.value<0 ? undefined : adjacentOrders.value[adjacentIndex.value+direction]
}
function switchPlan(direction:-1|1){
  if(submitting.value || itemEdit.value || replacementLoading.value || stockConfirmOpen.value || reallocationConfirmOpen.value)return
  const next=adjacentOrder(direction)
  if(next){if(selectedOrder.value)draftNotes[selectedOrder.value.id]=decisionNote.value;openPlan(next)}
}
function availabilityFor(item:Item,w:Warehouse){ return item.availability.find(r=>r.warehouse_id===w.id) }
function availabilityLabel(item:Item,w:Warehouse){ if(w.code==='OUTSOURCE')return '待采购到货'; if(w.code==='FACTORY')return '国内工厂'; const r=availabilityFor(item,w); if(w.code==='TINGON')return '人工可分仓 · 不管理合作仓库存'; if(w.code==='US-AMZ')return r?.quantity_available==null?'人工可分仓 · 未登记库存':`人工可分仓 · 库存 ${r.quantity_available}`; if(!r||r.quantity_available==null)return r?.provider_raw_available!=null?'库存未知 · 历史 '+r.provider_raw_available:'库存未知'; const info=r.provider_stock_warning?' · '+r.provider_stock_warning:''; if(canonicalWarehouseCode(w.code)==='US-LA')return 'ERP参考 '+r.quantity_available+info; return (r.quantity_available>=item.quantity?`有货 ${r.quantity_available}`:`不足 ${r.quantity_available}`)+info }
function availabilityClass(item:Item,w:Warehouse){ if(canonicalWarehouseCode(w.code)==='US-LA')return 'stock-neutral'; if(['OUTSOURCE','FACTORY','US-AMZ','TINGON'].includes(w.code))return 'stock-neutral'; const r=availabilityFor(item,w); if(!r||r.quantity_available==null)return 'stock-unknown'; return r.quantity_available>=item.quantity?'stock-ok':'stock-short' }

type WarehouseAdvice = { kind:'recommended'|'manual'|'none'; label:string; detail:string }
// Display advisory warehouse inventory independently of automatic-routing eligibility.
// Never turn a ZIP region preference or manually-entered stock into a green system recommendation.
function warehouseAdvice(order:Order,item:Item):WarehouseAdvice {
  const segment=order.allocation_decision.status==='system_recommendation' && order.allocation_decision.can_use_recommendation
    ? recommendedSegment(order,item) : null
  if(segment){
    if(segment.source_type==='factory')return {kind:'recommended',label:segment.warehouse_name||sourceLabel(segment.source_code),detail:'已形成系统履约方案；仍需 Vita 确认'}
    const w=warehouseOptionsFor(order).find(row=>canonicalWarehouseCode(row.code)===canonicalWarehouseCode(segment.source_code))
    const stock=w?availabilityFor(item,w):null
    if(w && stock?.can_auto_allocate && stock.quantity_available!=null && stock.quantity_available>=item.quantity)
      return {kind:'recommended',label:segment.warehouse_name||w.name,detail:'库存覆盖需求且符合自动分仓资格'}
  }
  if(item.is_gift)return {kind:'none',label:'需人工确认礼品',detail:'先选择实际赠品 SKU 与发货仓'}
  const priority=order.us_fulfillment_zone?.status==='matched' ? order.us_fulfillment_zone.warehouse_priority.map(canonicalWarehouseCode) : []
  const fallback=['US-SM','US-LA','US-NY']
  const candidates=warehouseOptionsFor(order)
    .filter(w=>w.code!=='FACTORY' && w.code!=='US-AMZ' && w.code!=='TINGON' && (w.country_code===order.country || canonicalWarehouseCode(w.code)==='DE'))
    .map(w=>({w,stock:availabilityFor(item,w)}))
    .filter((c):c is {w:Warehouse;stock:Availability}=>c.stock!=null && c.stock.quantity_available!=null && c.stock.quantity_available>=item.quantity)
    .sort((a,b)=>{
      const score=(c:{w:Warehouse})=>{
        const code=canonicalWarehouseCode(c.w.code)
        const region=priority.indexOf(code)
        const backup=fallback.indexOf(code)
        return region>=0 ? region : priority.length+(backup>=0?backup:100)
      }
      return score(a)-score(b)
    })
  if(!candidates.length)return {kind:'none',label:'无有效推荐',detail:'没有已知库存覆盖需求的同国家仓库，请人工核实'}
  const {w,stock}=candidates[0]
  const crossRegion=order.country==='US' && priority.length>0 && !priority.includes(canonicalWarehouseCode(w.code))
  const unconfirmed=!stock.can_auto_allocate || stock.inventory_state!=='confirmed'
  return {
    kind:'manual',
    label:`${crossRegion?'跨区':'有货'}人工备选 · ${w.name}`,
    detail:`可用 ${stock.quantity_available} 件；${unconfirmed?'库存尚未通过自动分仓 Full Snapshot 验收；':''}${crossRegion?'跨区发货须人工确认；':''}不是系统自动推荐`,
  }
}

function giftOptions(item:Item,source:string){ return item.gift_options_by_warehouse?.[canonicalWarehouseCode(source)] ?? [] }
function availableGiftOptions(item:Item,source:string){ return giftOptions(item,source).filter(o=>o.can_fulfill).sort((a,b)=>a.priority-b.priority) }
function giftBlockReason(option:GiftOption){
  switch(option.stock_gate_reason){
    case 'provider_stock_unknown': return '供应商库存尚未核实（仅提示）'
    case 'oms_snapshot_blocked': return '世迈 OMS 库存快照核验被阻断'
    case 'oms_snapshot_not_applied': return 'OMS 快照尚未通过应用核验'
    case 'oms_sku_not_confirmed': return 'OMS 未验证此 SKU'
    case 'provider_sku_not_synced': return '海外仓未成功同步此 SKU 的库存'
    case 'oms_no_available_stock': return 'OMS 可出库库存为 0'
    case 'stock_age_or_reservation_gate': return '仓库可用量或预留库存限制'
    default: return option.quantity_available===null ? '库存未知' : '库存不足'
  }
}
function giftEmptyLabel(item:Item,source:string){
  const opts=giftOptions(item,source)
  if(!opts.length)return '该仓未配置有效的清仓 Gift SKU'
  if(opts.some(o=>o.can_fulfill))return ''
  const blocked=opts.find(o=>o.stock_gate_reason==='oms_snapshot_blocked')
  if(blocked)return '世迈 OMS 库存待核验：快照被阻断；可人工选择有效礼品 SKU，实际发货仍须仓库确认'
  if(opts.some(o=>o.stock_gate_reason==='oms_snapshot_not_applied'))return 'OMS 库存快照尚未核验；可人工选择有效礼品 SKU'
  if(opts.some(o=>o.stock_gate_reason==='provider_sku_not_synced'))return '该礼品的海外仓库存尚未成功读取；可人工选择有效礼品 SKU'
  const unverified=opts.find(o=>o.stock_gate_reason==='oms_sku_not_confirmed')
  if(unverified)return 'OMS 未验证该 SKU；可人工选择有效礼品 SKU'
  if(opts.some(o=>o.quantity_available===null))return 'Gift 库存未知；可人工选择，发货前须核实库存'
  return 'Gift 当前可出库库存不足；可人工选择，发货前须核实库存'
}
function chosenGift(item:Item,order:Order){ const id=Number(manualGiftMappings[order.id]?.[item.id]||0); return Object.values(item.gift_options_by_warehouse||{}).flat().find(o=>o.mapping_id===id) }
const compactStockNames:Record<string,string> = {'US-LA':'美西MorePlus','US-NY':'美东','US-SM':'世迈仓','DE':'德国仓','CA':'加拿大仓','FACTORY':'中国工厂'}
function positiveStockRows(order:Order,item:Item){
  const actual=effectiveItem(order,item)
  const displayOrder=['US-LA','US-NY','US-SM','CA','DE','FACTORY','US-AMZ','TINGON','OUTSOURCE']
  return [...warehouseOptionsFor(order)].sort((a,b)=>displayOrder.indexOf(canonicalWarehouseCode(a.code))-displayOrder.indexOf(canonicalWarehouseCode(b.code))).flatMap(w=>{
    const gift=item.is_gift && !props.reviewMode ? availableGiftOptions(item,w.code).find(o=>Number(o.quantity_available)>0) : undefined
    const quantity=item.is_gift && !props.reviewMode ? gift?.quantity_available : availabilityFor(actual,w)?.quantity_available
    if(quantity==null || quantity<=0)return []
    return [{code:w.code,name:compactStockNames[canonicalWarehouseCode(w.code)]??w.name,quantity,
      status:item.is_gift&&!props.reviewMode?'stock-ok':availabilityClass(actual,w),
      detail:item.is_gift&&!props.reviewMode?'礼品 '+gift?.fulfillment_sku+'：有货 '+quantity:availabilityLabel(actual,w)}]
  })
}
function carrierForItem(order:Order,item:Item){ const source=manualAssignments[order.id]?.[item.id]??''; return ['FACTORY','OUTSOURCE'].includes(source) ? '' : (source ? (manualCarriers[order.id]?.[source] ?? defaultCarrier(order,source)) : '') }
function carrierIsDefault(order:Order,item:Item){ const source=manualAssignments[order.id]?.[item.id]??''; const selected=carrierForItem(order,item); return !!source && !!selected && selected===defaultCarrier(order,source) }
function onWarehouseChanged(order:Order,item:Item){
  const source=manualAssignments[order.id][item.id]
  if(source && !['FACTORY','OUTSOURCE'].includes(source) && !manualCarriers[order.id][source]) manualCarriers[order.id][source]=defaultCarrier(order,source)
  if(!item.is_gift)return
  const selected=manualGiftMappings[order.id][item.id]
  if(selected && !giftOptions(item,source).some(o=>String(o.mapping_id)===selected)) manualGiftMappings[order.id][item.id]=''
}
function onReviewWarehouseChanged(order:Order,item:Item){
  const source=manualAssignments[order.id][item.id]
  if(source && !['FACTORY','OUTSOURCE'].includes(source) && !(source in manualCarriers[order.id]))manualCarriers[order.id][source]=defaultCarrier(order,source)
  emit('review-warehouse-change',order.items.flatMap(i=>{
    const chosen=manualAssignments[order.id][i.id]??''
    const original=canonicalWarehouseCode(i.review_selection?.source_code??'')
    return chosen&&chosen!==original?[{order_item_id:i.id,source_code:chosen}]:[]
  }))
}
function onCarrierChanged(order:Order,item:Item,event:Event){ const source=manualAssignments[order.id]?.[item.id]??''; if(!source)return; manualCarriers[order.id][source]=(event.target as HTMLSelectElement).value }
function resolvedSkuLabel(order:Order,item:Item){ if(props.reviewMode)return item.review_selection?.sku??'未核实'; const replacement=chosenReplacement(order,item); if(replacement)return replacement.sku; if(item.previous_replacement_product_id&&!item.is_gift)return item.source_sku??item.sku??'无 SKU'; return item.is_gift ? (chosenGift(item,order)?.fulfillment_sku ?? 'gift · 待解析') : (item.resolved_fulfillment_sku ?? item.sku ?? item.product_summary ?? '无 SKU') }
function selectedSources(order:Order){ const result:string[]=[]; for(const item of order.items){ const source=manualAssignments[order.id]?.[item.id]??''; if(source && !result.includes(source)) result.push(source) } return result }
function fulfillmentGroups(order:Order){
  const sources=selectedSources(order)
  const generation=order.reallocation_generation??1
  const suffixFor=(index:number)=>sources.length>1?String.fromCharCode(65+index)+(generation>1?'-'+generation:''):''
  return sources.map((source,index)=>({
    source,
    suffix:suffixFor(index),
    erpOrderId:order.erp_order_id ? order.erp_order_id+suffixFor(index) : '—',
    warehouse:sourceLabel(source),
    carrier:['FACTORY','OUTSOURCE'].includes(source) ? '' : (manualCarriers[order.id]?.[source] ?? defaultCarrier(order,source)),
    items:order.items.filter(item=>manualAssignments[order.id]?.[item.id]===source),
  }))
}
function splitConstraintError(order:Order){
  const values=Object.values(manualAssignments[order.id]??{}).filter(Boolean)
  if(values.length!==order.items.length)return '请为每个 SKU 选择发货仓库'
  const sources=[...new Set(values)]
  if(sources.some(code=>!warehouseAllowed(order,code)))return '德国仓不支持该收件国家/地区，请重新选择发货仓。'
  const maxSources=order.allocation_decision.policy.max_sources || 26
  if(sources.length>maxSources)return `最多允许 ${maxSources} 个履约来源`
  // Carrier may be selected during shipment; manual allocation only needs the warehouse.
  for(const item of order.items){
    if(!item.is_gift){
      if(replacementSelections[order.id]?.[item.id]&&!chosenReplacement(order,item))return '替换商品尚未读取或不存在，请重新选择。'
      continue
    }
    const source=manualAssignments[order.id][item.id]
    if(source==='OUTSOURCE')return '请先把礼品转换成指定的真实商品 SKU，再选择外采'
    const selected=manualGiftMappings[order.id][item.id]
    if(!selected)return 'gift 必须选择实际履约礼品 SKU'
    const option=giftOptions(item,source).find(o=>String(o.mapping_id)===selected)
    if(!option)return '所选礼品 SKU 不属于当前发货仓'
    // Explicitly chosen Gift mappings may bypass stock synchronisation in manual allocation.
    // Automatic recommendation continues to use option.can_fulfill.
  }
  return null
}
type SubmissionStatus = { status: string; decision_source?: string|null; submitted_at?: string|null; selected_plan_key?: string|null; assignments?: Array<{order_item_id:number;source_code:string;gift_mapping_id?:number|null;replacement_product_id?:number|null}> }
type AllocationAssignment = { order_item_id:number; source_code:string; gift_mapping_id:number|null; replacement_product_id?:number|null; carrier:string|null; service:string|null }
function submissionMessage(body:{message?:string;errors?:Record<string,string[]>},httpStatus:number,requestId:string|null){
  const specific=Object.values(body.errors??{}).flat().filter(Boolean)[0]
  const reason=specific||body.message||(httpStatus===500?'服务器处理异常':'提交失败（HTTP '+httpStatus+'）')
  return reason+(requestId?' · 请求编号 '+requestId:'')
}
async function readBackAllocation(orderId:number):Promise<SubmissionStatus|null>{
  try {
    const response=await workspaceActivity.request('/logistics/orders/'+orderId+'/fulfillment-allocation/status',{
      credentials:'same-origin',headers:{Accept:'application/json'},
    })
    return response.ok ? await response.json() as SubmissionStatus : null
  }catch{ return null }
}
function matchingManualAllocation(status:SubmissionStatus,assignments:AllocationAssignment[]){
  if(!['submitted','cost_review_pending'].includes(status.status)||status.decision_source!=='manual')return false
  const actual=status.assignments??[]
  return actual.length===assignments.length && assignments.every(expected=>{
    const row=actual.find(a=>a.order_item_id===expected.order_item_id)
    return !!row && canonicalWarehouseCode(row.source_code)===canonicalWarehouseCode(expected.source_code)
      && Number(row.gift_mapping_id||0)===Number(expected.gift_mapping_id||0)
      && Number(row.replacement_product_id||0)===Number(expected.replacement_product_id||0)
  })
}
function queuedForCostReview(){
  closePlan()
  publishGlobalFeedback({state:'SUCCESS',title:'已提交分仓方案',message:'等待管理员费用审核，尚未实际分仓。'})
  router.reload({only:['orders','pendingTotal','frozenTotal','allTotal','processedTotal','rejectionCount','costReviewPending']})
}
function submittedResult(order:Order,source:'manual'|'system_recommendation',submittedAt?:string|null){
  const currentIndex=filteredOrders.value.findIndex(row=>row.id===order.id)
  const nextIds=(currentIndex<0?[]:filteredOrders.value.slice(currentIndex+1))
    .filter(row=>!processed(row) && row.id!==order.id).map(row=>row.id)
  delete draftNotes[order.id]
  localSubmitted[order.id]={source,submittedAt:submittedAt??new Date().toISOString()}
  closePlan()
  router.reload({only:['orders','pendingTotal','frozenTotal','allTotal','processedTotal','rejectionCount'],
    onSuccess:()=>{
      if(selectedOrderId.value!==null)return
      const fresh=nextIds.map(id=>filteredOrders.value.find(row=>row.id===id && !processed(row))).find(Boolean)
      if(fresh)openPlan(fresh)
    },
  })
}
function matchesRecommendation(order:Order){
  const plan=order.allocation_decision.recommended_plan
  if(!plan || !order.allocation_decision.can_use_recommendation || hasGift(order) || order.items.some(item=>item.previous_replacement_product_id||replacementSelections[order.id]?.[item.id]))return false
  return order.items.every(item=>{
    const segment=recommendedSegment(order,item); if(!segment)return false
    const source=manualAssignments[order.id]?.[item.id]??''
    const carrier=carrierForItem(order,item)
    const recommendedCarrier=segment.carrier ?? defaultCarrier(order,segment.source_code)
    return canonicalWarehouseCode(source)===canonicalWarehouseCode(segment.source_code) && (source==='FACTORY' || carrier===(recommendedCarrier??''))
  })
}
function manualCostAssignments(order:Order):AllocationAssignment[]{
  const assignments:AllocationAssignment[] = order.items.map(item => {
    const source = manualAssignments[order.id][item.id]
    const carrier = ['FACTORY','OUTSOURCE'].includes(source) ? null : (manualCarriers[order.id]?.[source] || defaultCarrier(order, source))
    const route = order.carrier_routes?.[source]
    return {
      order_item_id: item.id, source_code: source,
      gift_mapping_id: item.is_gift ? Number(manualGiftMappings[order.id][item.id]) : null,
      ...(chosenReplacement(order,item) ? {replacement_product_id:chosenReplacement(order,item)!.id} : {}),
      carrier, service: carrier && carrier === route?.carrier ? route?.service ?? null : null,
    }
  })
  return assignments
}
const selectedCost=ref<AllocationCost|null>(null)
const selectedCostLoading=ref(false)
const selectedCostError=ref('')
const selectedCostRefresh=ref(0)
const selectedCostInput=computed(()=>{
  const order=selectedOrder.value
  if(props.reviewMode||!workspaceActivity.active.value||!order||processed(order)||!props.canOperate||itemEdit.value||itemSaving.value||replacementLoading.value||splitConstraintError(order))return null
  const payload=matchesRecommendation(order)?{mode:'recommended',plan_key:order.allocation_decision.recommended_plan_key}:{mode:'manual',assignments:manualCostAssignments(order)}
  return {id:order.id,revision:order.workflow_revision,itemsRevision:order.items_revision,payload,items:order.items.map(i=>[i.id,i.product_id,i.quantity])}
})
let costSequence=0
watch(()=>JSON.stringify([selectedCostInput.value,selectedCostRefresh.value]),(key,_old,onCleanup)=>{
  const seq=++costSequence
  selectedCost.value=null;selectedCostError.value='';selectedCostLoading.value=false
  const input=selectedCostInput.value;if(!input)return
  const controller=new AbortController();selectedCostLoading.value=true
  const timer=setTimeout(async()=>{
    try{const quote=await fetchAllocationCost(input.id,input.payload,controller.signal);if(seq===costSequence)selectedCost.value=quote}
    catch{if(seq===costSequence&&!controller.signal.aborted)selectedCostError.value='费用预估暂不可用'}
    finally{if(seq===costSequence)selectedCostLoading.value=false}
  },200)
  onCleanup(()=>{clearTimeout(timer);controller.abort()})
},{immediate:true})
function selectedCostToken(){return selectedCost.value?.confirmation_token??null}
function costSubmitLabel(order:Order){
  if(selectedCostLoading.value)return '正在计算费用…'
  if(selectedCost.value?.requires_confirmation)return '确认费用并分仓'
  if(selectedCost.value||selectedCostError.value)return '费用未知 · 继续分仓'
  return matchesRecommendation(order)?'采用推荐并提交分仓':'确认人工分配并提交'
}
async function freezeAllocation(){
  const order=selectedOrder.value
  if(!order||order.allocation_frozen||processed(order)||!props.canOperate||submitting.value||itemEdit.value||itemSaving.value)return
  submitting.value=true;submitError.value=''
  try{
    const response=await workspaceActivity.request('/logistics/orders/'+order.id+'/fulfillment-allocation/freeze',{
      method:'POST',credentials:'same-origin',headers:{Accept:'application/json','Content-Type':'application/json',...currentCsrfHeaders()},
      body:JSON.stringify({}),
    })
    const body=await response.json().catch(()=>({}))
    if(!response.ok||body.status!=='frozen')throw new Error(submissionMessage(body,response.status,response.headers.get('X-Request-ID')))
    closePlan()
    router.reload({only:['orders','pendingTotal','frozenTotal','allTotal','processedTotal','rejectionCount','rejectionNoticeVersion']})
  }catch(error){submitError.value=error instanceof Error?error.message:'冻结失败，请刷新核对。'}
  finally{submitting.value=false}
}
async function submitRecommended(){
  const order=selectedOrder.value,decision=order?.allocation_decision
  if(!order||!decision?.recommended_plan_key||!decision.can_use_recommendation||!props.canOperate||submitting.value)return
  submitting.value=true;submitError.value=''
  try{
    const response=await workspaceActivity.request('/logistics/orders/'+order.id+'/fulfillment-allocation/recommended',{
      method:'POST',credentials:'same-origin',headers:{Accept:'application/json','Content-Type':'application/json',...currentCsrfHeaders()},
      body:JSON.stringify({plan_key:decision.recommended_plan_key,decision_note:decisionNote.value,expected_workflow_revision:order.workflow_revision,cost_confirmation:selectedCostToken(),...(order.allocation_frozen ? {confirm_frozen_allocation:true} : {})}),
    })
    const body=await response.json().catch(()=>({})) as {status?:string;message?:string;submitted_at?:string;errors?:Record<string,string[]>}
    if(!response.ok)throw new Error(submissionMessage(body,response.status,response.headers.get('X-Request-ID')))
    if(body.status==='cost_review_pending'){queuedForCostReview();return}
    submittedResult(order,'system_recommendation',body.submitted_at)
  }catch(error){
    const status=await readBackAllocation(order.id)
    if(status?.status==='cost_review_pending' && status.selected_plan_key===decision.recommended_plan_key){queuedForCostReview();return}
    if(status?.status==='submitted' && status.decision_source==='system_recommendation'
      && status.selected_plan_key===decision.recommended_plan_key){
      submittedResult(order,'system_recommendation',status.submitted_at)
    }else{
      submitError.value=(error instanceof Error?error.message:'提交失败')+
        (status===null?'；状态暂无法确认，请先刷新订单，勿重复点击。':status.status==='submitted'?'；订单已由其他操作提交，请刷新核对。':'；已回读订单：尚未完成分仓。')
    }
  }finally{submitting.value=false}
}
async function submitManual(stockExceptionAcknowledged = false) {
  const order = selectedOrder.value
  if (!order || !props.canOperate || submitting.value || replacementLoading.value) return
  const validation = splitConstraintError(order)
  if (validation) { submitError.value = validation; return }
  // Stock availability is displayed as advice; no extra confirmation blocks manual choice.
  const assignments=manualCostAssignments(order)
  submitting.value = true
  submitError.value = ''
  let submittedRequest = false
  try {
    // Preflight uses the exact physical SKU/OMS resolver as submission, but makes no writes.
    const preflight = await workspaceActivity.request('/logistics/orders/'+order.id+'/fulfillment-allocation/preflight', {
      method:'POST', credentials:'same-origin',
      headers:{Accept:'application/json','Content-Type':'application/json',...currentCsrfHeaders()},
      body:JSON.stringify({assignments}),
    })
    const preBody=await preflight.json().catch(()=>({})) as {
      can_submit?:boolean; issues?:Array<{sku:string;warehouse:string;reason:string}>;
      message?:string;errors?:Record<string,string[]>;
    }
    if(!preflight.ok)throw new Error(submissionMessage(preBody,preflight.status,preflight.headers.get('X-Request-ID')))
    if(!preBody.can_submit){
      const detail=(preBody.issues??[]).map(issue=>issue.sku+' ('+(issue.warehouse||'订单')+')：'+issue.reason).join('；')
      throw new Error(detail||'实际 SKU 未验证，无法分仓。')
    }
    submittedRequest=true
    const response = await workspaceActivity.request('/logistics/orders/' + order.id + '/fulfillment-allocation/manual', {
      method: 'POST', credentials: 'same-origin',
      headers: { Accept: 'application/json', 'Content-Type': 'application/json', ...currentCsrfHeaders() },
      body: JSON.stringify({
        assignments, decision_note: decisionNote.value,
        expected_workflow_revision:order.workflow_revision,
        ...(order.allocation_frozen ? {confirm_frozen_allocation:true} : {}),
        stock_exception_acknowledged: stockExceptionAcknowledged,
        cost_confirmation:selectedCostToken(),
      }),
    })
    const body = await response.json().catch(() => ({})) as { status?:string; message?: string; submitted_at?: string; errors?: Record<string,string[]> }
    if (!response.ok) {
      if (body.errors?.stock_exception_acknowledged) {
        stockServerWarning.value = body.errors.stock_exception_acknowledged[0] ?? ''
        stockConfirmOpen.value = true
      }
      throw new Error(submissionMessage(body,response.status,response.headers.get('X-Request-ID')))
    }
    if(body.status==='cost_review_pending'){queuedForCostReview();return}
    submittedResult(order, 'manual', body.submitted_at)
  } catch (error) {
    const detail=error instanceof Error ? error.message : '提交失败，请重试'
    if(!submittedRequest){submitError.value=detail;return}
    // A 500 or broken connection can arrive AFTER a successful commit. Never resend blindly.
    const status=await readBackAllocation(order.id)
    if(status?.status==='cost_review_pending' && matchingManualAllocation(status,assignments)){queuedForCostReview();return}
    if(status && matchingManualAllocation(status,assignments)){
      submittedResult(order,'manual',status.submitted_at)
    }else{
      submitError.value=detail+(status===null
        ?'；分仓状态无法确认，请先刷新订单，禁止重复提交。'
        :status.status==='submitted'
          ?'；发现已有不同的分仓结果，请刷新后核对。'
          :'；已回读订单：本次分仓未成功保存。')
    }
  } finally {
    submitting.value = false
  }
}
async function resetParentAllocation(){
  const order=selectedOrder.value
  if(!order?.reallocation_token || !props.canOperate || submitting.value)return
  reallocationConfirmOpen.value=false
  submitting.value=true; submitError.value=''
  let refreshing=false
  try{
    const response=await workspaceActivity.request('/logistics/orders/'+order.id+'/fulfillment-allocation/reset',{
      method:'POST',credentials:'same-origin',headers:{Accept:'application/json','Content-Type':'application/json',...currentCsrfHeaders()},
      body:JSON.stringify({confirmed:true,token:order.reallocation_token}),
    })
    const body=await response.json().catch(()=>({})) as {message?:string;errors?:Record<string,string[]>;status?:string}
    if(!response.ok || body.status!=='reset')throw new Error(submissionMessage(body,response.status,response.headers.get('X-Request-ID')))
    delete localSubmitted[order.id]
    delete manualAssignments[order.id]
    delete manualGiftMappings[order.id]
    delete manualCarriers[order.id]
    delete replacementSelections[order.id]
    closePlan()
    // Reopen only with fresh server data and the new workflow revision.
    activeTab.value='pending'
    refreshing=true
    router.get('/logistics/wait-stock',{...allocationContext('pending'),search:order.erp_order_id??'',per_page:props.orders.per_page,global_grid:props.globalGridPilotEnabled?'1':'0',page:1},{
      preserveScroll:true,preserveState:true,replace:true,
      onSuccess:()=>{const fresh=props.orders.data.find(row=>row.id===order.id);if(fresh)openPlan(fresh)},
      onFinish:()=>{submitting.value=false},
    })
    publishGlobalFeedback({state:'SUCCESS',title:'已撤销分仓',message:'订单已返回待分仓，请重新选择仓库。'})
  }catch(error){
    refreshing=false
    submitError.value=(error instanceof Error?error.message:'重新分仓未确认')+'；如状态不明，请刷新后核对，不要重复提交。'
  }finally{if(!refreshing)submitting.value=false}
}
function confirmStockException() {
  stockConfirmOpen.value = false
  void submitManual(true)
}
async function submitPrimary(){ const order=selectedOrder.value; if(!order||replacementLoading.value||selectedCostLoading.value||itemEdit.value||itemSaving.value)return; if(matchesRecommendation(order)) await submitRecommended(); else await submitManual() }
</script>

<template>
  <Head v-if="!reviewMode&&!inPilotHost" title="待分仓 · BYL ERP" />
  <component :is="reviewMode?ReviewModalHost:PageLayout" title="待分仓" :breadcrumbs="['BYL ERP','物流','待分仓']">
    <section v-if="!reviewMode" class="allocation-page">
      <header class="page-heading">
        <div class="title-row"><h1>待分仓</h1><span class="version">V1.2.1</span></div>
        <div class="header-actions">
          <Link v-if="costReviewAdmin" class="secondary" href="/logistics/allocation-cost-review">审核设置</Link>
          <Link v-if="canViewHistoricalImportTool" class="secondary" href="/logistics/historical-import" data-testid="approved-historical-logistics-entry">历史物流控制台</Link>
          <button v-if="globalGridPilotAvailable" type="button" class="secondary" data-testid="allocation-global-grid-toggle" @click="gridNavigation.toggle()">{{ globalGridPilotEnabled?'返回原版表格':'切换新版表格' }}</button>
        </div>
      </header>
      <nav class="tabs">
        <button :class="{active:activeTab==='pending'}" @click="changeTab('pending')">待分仓 <span>{{ counts.pending }}</span></button>
        <button v-if="costReviewAdmin && costReviewEnabled" type="button" data-testid="allocation-review-tab" @click="router.get('/logistics/allocation-cost-review')">分仓审核 <span>{{ costReviewPending??0 }}</span></button>
        <button data-testid="allocation-frozen-tab" :class="{active:activeTab==='frozen'}" @click="changeTab('frozen')">冻结分仓 <span>{{ counts.frozen }}</span></button>
        <button data-testid="allocation-rejected-tab" :class="{active:activeTab==='rejected',warning:counts.rejected>0}" @click="changeTab('rejected')">⚠ 驳回待处理 <span>{{ counts.rejected }}</span></button>
        <button :class="{active:activeTab==='recommendation'}" @click="changeTab('recommendation')">仓库建议 <span>{{ counts.recommendation }}</span></button>
        <button :class="{active:activeTab==='inventory'}" @click="changeTab('inventory')">库存待核实 <span>{{ counts.inventory }}</span></button>
        <button :class="{active:activeTab==='manual'}" @click="changeTab('manual')">人工处理 <span>{{ counts.manual }}</span></button>
        <button :class="{active:activeTab==='gift'}" @click="changeTab('gift')">礼品待确认 <span>{{ counts.gift }}</span></button>
        <button :class="{active:activeTab==='processed'}" @click="changeTab('processed')">已处理 <span>{{ counts.processed }}</span></button>
        <button :class="{active:activeTab==='all'}" @click="changeTab('all')">全部 <span>{{ counts.all }}</span></button>
      </nav>
      <div v-if="props.rejectionCount > 0 && !rejectionNoticeDismissed" class="rejection-alert" role="alert" data-testid="allocation-rejection-alert">
        <strong>⚠ {{ props.rejectionCount }} 个订单被驳回，等待 Vita 重新处理</strong>
        <button type="button" @click="changeTab('rejected')">查看驳回订单</button>
        <button type="button" class="alert-close" aria-label="知道了，不再重复提醒" @click="dismissRejectionNotice">×</button>
      </div>
      <GlobalGrid :action-definitions="rowActions.definitions.value" @action-choices-change="rowActions.setChoices" v-if="globalGridPilotEnabled" :order-fields="orderFields" :column-settings-version="orderFields?2:1"
        :key="'allocation-grid-'+activeTab"
        namespace="grid.logistics.allocation.global.v1" title="待分仓"
        :rows="allocationGridRows" :columns="allocationGridColumns" :required-column-ids="['order_number','workflow_status','warehouse_route']"
        :enable-selection="activeTab!=='frozen' && (canArchive || (canOperate && activeTab!=='processed' && activeTab!=='gift'))"
        :selected-order-ids="selectedBulkOrderIds"
        :page="allocationPager" :search="gridSearch ?? ''" search-placeholder="搜索全部订单号 / 收件人..."
        :filter-columns="['contact']" :filter-values="{contact:contactSearch}"
        @column-search-change="filterAllocationColumn($event)"
        @selection-change="onBulkSelectionChanged($event)"
        @search-change="searchAllocationGrid($event)" @page-change="gridNavigation.page($event)"
        @page-size-change="gridNavigation.pageSize($event)">
        <template #footer-left>
          <GridBatchFooterControls v-if="activeTab!=='frozen'" :selected-count="selectedBulkOrderIds.length" :options="bulkOptions"
            :busy="bulkBusy" @apply="prepareGridBatch" />
        </template>
      </GlobalGrid>
      <div v-else class="table-wrap"><table class="allocation-table"><thead><tr><th v-if="canArchive && activeTab!=='frozen'">归档选择</th><th>#</th><th>订单号</th><th>订单联络人</th><th>订单状态</th><th>所属分仓</th><th>SKU 摘要</th><th>收件信息摘要</th><th>区域 / 优先仓</th><th>系统建议</th><th>状态</th><th class="sticky-action">操作</th></tr></thead><tbody>
        <tr v-for="(order,index) in filteredOrders" :key="order.id" :class="{'rejected-row':!!order.allocation_rejection}">
          <td v-if="canArchive && activeTab!=='frozen'"><input v-model="selectedBulkOrderIds" type="checkbox" :value="order.id" :aria-label="'选择归档 '+(order.erp_order_id??order.id)" /></td>
          <td>{{ index+1 }}</td>
          <td><Link v-if="order.order_url" class="order-link" :href="order.order_url">{{ order.erp_order_id ?? '—' }}</Link><span v-else>{{ order.erp_order_id ?? '—' }}</span><small v-if="order.allocation_rejection" class="domestic-rejection">⚠ {{ order.allocation_rejection.source }}驳回：{{ order.allocation_rejection.reason }}</small></td><td>{{ order.contact_user_name ?? '未分配' }}</td>
          <td><OrderWorkflowStatusPill v-if="order.workflow_status_projection" :order-id="order.id"
            :projection="order.workflow_status_projection" :revision="order.workflow_revision"
            :can-edit="Boolean(order.can_edit_workflow_status)"
            :options="order.workflow_status_options ?? workflowStatusOptions ?? []" /><span v-else>—</span></td>
          <td><OrderWarehouseRouteSelect v-if="order.routing_warehouse" :order-id="order.id"
            :projection="order.routing_warehouse" :can-edit="Boolean(canEditWarehouseRoute&&!order.read_only_parent)"
            :options="warehouseRouteOptions??[]" /><span v-else>—</span></td>
          <td class="sku-list"><div v-for="item in order.items" :key="item.id"><strong>{{ orderSkuLabel(item) }} × {{ item.quantity }}</strong><span v-if="item.is_gift" :class="item.resolved_fulfillment_sku?'gift-done':'gift-pending'">{{ item.resolved_fulfillment_sku ? `→ ${item.resolved_fulfillment_sku}` : '待解析' }}</span></div></td>
          <td class="address-summary"><strong>{{ order.recipient_name ?? '—' }}</strong><span>{{ addressLine(order) || '—' }}</span><small v-if="order.phone">{{ order.phone }}</small></td>
          <td><template v-if="order.country==='US'"><div>{{ countryDisplay(order) }}</div><span :class="['zone-chip',order.us_fulfillment_zone?.zone??'unknown']">{{ zoneShort(order) }}</span><div class="zone-priority">{{ zonePriorityLabel(order.us_fulfillment_zone) }}</div></template><span v-else>{{ countryDisplay(order) }}</span></td>
          <td class="advice-cell"><span :class="['advice-heading',guidanceFor(order).kind]">{{ guidanceFor(order).title }}</span></td>
          <td><span :class="['status-chip',guidanceFor(order).kind]">{{ guidanceFor(order).status }}</span></td>
          <td class="sticky-action"><button class="primary compact" @click="openPlan(order)">{{ order.replacement_manual_route?'补发分仓':processed(order)?'查看记录':'查看方案' }}</button></td>
        </tr>
        <tr v-if="!filteredOrders.length"><td colspan="10" class="empty">当前分类暂无订单</td></tr>
      </tbody></table>
        <button v-if="canArchive && activeTab!=='frozen'" type="button" class="secondary" :disabled="bulkBusy || !selectedBulkOrderIds.length" @click="prepareGridBatch({action:'archive',reason:''})">批量归档（{{selectedBulkOrderIds.length}}）</button>
      </div>
    </section>

    <Teleport to="body">
      <div v-if="batchReview" class="modal-backdrop" data-testid="allocation-batch-confirm"
        @click.self="!bulkBusy && (batchReview=null)">
        <section class="batch-confirm" role="dialog" aria-modal="true" :aria-label="batchReview.action==='archive'?'批量归档确认':'批量分仓确认'">
          <header><h2>{{ batchReview.action==='archive'?'批量归档确认':'批量分仓确认' }}</h2><button type="button" class="secondary" @click="batchReview=null">取消</button></header>
          <p><strong>{{ batchReview.label }}</strong></p>
          <p>已选择 {{ selectedBulkOrderIds.length }} 条；本次可提交 {{ batchReview.ids.length }} 条，
            需逐单处理 {{ batchReview.skipped.length }} 条。</p>
          <p v-if="batchReview.action==='archive'" class="batch-caution">
            归档会将订单移出正常运营队列，母单归档同时移出子单，但不会删除订单或取消外部仓库订单。归档记录可在运营归档清单中查看，
            有恢复权限的管理员可恢复。请确认仅归档不再需要处理的订单。
          </p>
          <p v-else class="batch-caution">系统会逐单复核订单付款状态、推荐方案、SKU、库存和物流商。
            库存异常、礼品未解析或推荐过期均不会自动放行；部分成功后不得盲目重复提交。</p>
          <div v-if="batchReview.ids.length" class="batch-list">
            {{ batchReview.ids.slice(0,12).map(id=>props.orders.data.find(order=>order.id===id)?.erp_order_id??id).join('、') }}
            <span v-if="batchReview.ids.length>12">等 {{ batchReview.ids.length }} 单</span>
          </div>
          <div v-if="batchReview.action!=='archive'" class="batch-list">
            <p v-if="batchReview.costLoading">正在逐单估算费用…</p>
            <p v-else-if="batchReview.costError">{{batchReview.costError}}</p>
            <template v-else-if="batchReview.quotes">
              <strong>逐单费用确认（缺失不计零）</strong>
              <div style="max-height:220px;overflow:auto">
                <div v-for="id in batchReview.ids" :key="id" style="display:flex;justify-content:space-between;gap:8px;padding:4px 0">
                  <span>{{props.orders.data.find(o=>o.id===id)?.erp_order_id??id}}</span>
                  <span>{{costMoney(batchReview.quotes[String(id)]?.total_cny??batchReview.quotes[String(id)]?.known_subtotal_cny)}}<template v-if="batchReview.quotes[String(id)]?.total_cny==null"> · 部分或未知</template><small v-for="(g,i) in batchReview.quotes[String(id)]?.groups??[]" :key="i" style="display:block">{{g.warehouse_name}} {{costNative(g.native_totals)}}</small></span>
                </div>
              </div>
            </template>
          </div>
          <footer>
            <button type="button" class="secondary" @click="batchReview=null">返回</button>
            <button type="button" class="primary" data-testid="allocation-batch-confirm-apply"
              :disabled="!batchReview.ids.length || bulkBusy || batchReview.costLoading || (batchReview.action!=='archive'&&!batchReview.quotes)" @click="confirmGridBatch">
              {{ bulkBusy?'提交中…':((batchReview.action==='archive'?'确认归档 ':'确认提交 ')+batchReview.ids.length+' 条') }}
            </button>
          </footer>
        </section>
      </div>
    </Teleport>

    <Teleport to="body"><div v-if="selectedOrder" class="modal-backdrop" @click.self="closePlan"><section class="plan-modal" role="dialog" aria-modal="true" :data-testid="reviewMode?'cost-review-dialog':undefined" :aria-label="reviewMode?'分仓费用审核详情':undefined">
      <header class="modal-header"><div><p class="eyebrow">FULFILLMENT PLAN</p><h2>{{ reviewMode?'履约方案详情 · 分仓费用审核':'履约方案详情' }}</h2></div><div class="modal-navigation"><button type="button" class="secondary" aria-label="上一单" v-if="!reviewMode" :disabled="!adjacentOrder(-1)||submitting||!!itemEdit||replacementLoading>0" @click="switchPlan(-1)">↑ 上一单</button><button type="button" class="secondary" aria-label="下一单" v-if="!reviewMode" :disabled="!adjacentOrder(1)||submitting||!!itemEdit||replacementLoading>0" @click="switchPlan(1)">↓ 下一单</button><button class="icon-button" :disabled="submitting||itemSaving||reviewBusy" @click="closePlan">×</button></div></header>

      <section v-if="!processed(selectedOrder)" class="primary-allocation">
        <div class="section-title"><div><h3>SKU 履约分配</h3><p>{{ reviewMode?'以下为运营提交的方案；实际选定渠道的费用以确认快照为准，各仓报价仅供备选比较，不能替代实际渠道费用。普通待审核母订单可直接改仓并审核通过。':'可先更换实际发货产品；先确认发货仓，再确认物流商。系统不能判断的项目由 Vita 人工补齐。' }}</p></div><div class="modal-navigation"><button v-if="canEditItems(selectedOrder)&&!itemEdit" class="secondary" type="button" :disabled="submitting||replacementLoading>0" @click="startItemEdit(selectedOrder)">＋ 添加产品</button><span class="limit-chip">最多 {{ selectedOrder.allocation_decision.policy.max_sources }} 个履约来源</span></div></div>
        <div v-if="itemEdit" class="allocation-item-editor" data-testid="allocation-item-editor">
          <strong>修改 ERP 实际发货商品</strong>
          <p v-if="selectedOrder.source_type==='woocommerce'">Woo 原付款金额不变；新增赠品默认 0 元。</p>
          <div v-for="(row,index) in itemEdit.rows" :key="row.id??'new-'+index" class="allocation-edit-row">
            <SkuCombobox v-model="row.sku" :product-id="row.product_id" @update:product-id="id=>row.product_id=id"/>
            <input v-model="row.product_summary" aria-label="产品摘要" placeholder="产品摘要（可选）"/>
            <input v-model.number="row.quantity" type="number" min="1" aria-label="数量"/>
            <input v-model="row.unit_price" type="number" min="0" step="0.01" :aria-label="'单价 '+(selectedOrder.currency??'')" :readonly="selectedOrder.source_type==='woocommerce'&&row.id!==null"/>
            <button class="secondary" type="button" :disabled="itemEdit.rows.length<=1||itemSaving" @click="removeEditItem(index)">删除产品</button>
          </div>
          <label v-if="selectedOrder.source_type==='woocommerce'" class="note-field">履约修改原因<textarea v-model="itemEdit.reason" rows="2" maxlength="2000"/></label>
          <p v-if="itemError" class="submit-error" role="alert">{{itemError}}</p>
          <div class="modal-navigation"><button class="secondary" type="button" :disabled="itemSaving" @click="addEditItem">＋ 添加产品</button><button class="secondary" type="button" :disabled="itemSaving" @click="cancelItemEdit">取消</button><button class="primary green" type="button" :disabled="itemSaving" @click="saveItemEdit(selectedOrder)">{{itemSaving?'保存中…':'保存商品修改'}}</button></div>
        </div>
        <div v-else class="manual-table-wrap"><table><thead><tr><th>SKU / 产品</th><th>数量</th><th>库存参考</th><th>系统推荐 / 人工备选</th><th>选择发货仓</th><th>选择物流商</th><th>实际履约 SKU</th></tr></thead><tbody>
          <tr v-for="item in selectedOrder.items" :key="item.id">
            <td><strong>{{ (item.previous_replacement_product_id?item.source_sku:item.sku)??item.product_summary }}</strong><span v-if="item.is_gift" class="gift-tag">礼品</span><template v-else><small class="product-name">{{ item.product_name || item.product_summary }}</small><small v-if="item.material_full_name && item.material_full_name!==item.product_name" class="product-name">{{ item.material_full_name }}</small></template><button v-if="canEditItems(selectedOrder)" type="button" class="allocation-delete-item" :disabled="selectedOrder.items.length<=1||submitting||replacementLoading>0" @click="startItemEdit(selectedOrder,item.id)">删除产品</button></td>
            <td>{{ reviewMode?(item.review_selection?.quantity??item.quantity):item.quantity }}</td>
            <td><div v-if="positiveStockRows(selectedOrder,item).length" class="stock-list" :style="{gridTemplateRows:'repeat('+Math.ceil(positiveStockRows(selectedOrder,item).length/2)+',auto)'}"><span v-for="stock in positiveStockRows(selectedOrder,item)" :key="stock.code" :class="stock.status" :title="stock.detail"><b>{{ stock.name }}</b><strong>{{ stock.quantity }}</strong></span></div><small v-else class="product-name">暂无已知有货仓库</small></td>
            <td><div v-if="reviewMode&&item.review_selection?.product_id!==item.product_id" class="warehouse-advice manual"><strong>实际 SKU 与购买 SKU 不同</strong><small>库存按提交的实际 SKU 参考，原商品推荐不直接适用。</small></div><div v-else-if="replacementSelections[selectedOrder.id]?.[item.id]||item.previous_replacement_product_id" class="warehouse-advice manual"><strong>已选择替换商品</strong><small>按替换商品库存人工分仓</small></div><div v-else class="warehouse-advice" :class="warehouseAdvice(selectedOrder,item).kind"><strong>{{ warehouseAdvice(selectedOrder,item).label }}</strong><small>{{ warehouseAdvice(selectedOrder,item).detail }}</small></div></td>
            <td><template v-if="reviewMode"><select v-if="reviewWarehouseEdit&&item.review_selection" v-model="manualAssignments[selectedOrder.id][item.id]" :disabled="reviewBusy" :aria-label="'审核修改发货仓 '+item.id" @change="onReviewWarehouseChanged(selectedOrder,item)"><option v-for="warehouse in selectedWarehouseOptions.filter(w=>canonicalWarehouseCode(w.code)!=='OUTSOURCE'||item.review_selection?.source_code==='OUTSOURCE')" :key="warehouse.code" :value="canonicalWarehouseCode(warehouse.code)">{{ warehouse.name }}</option></select><select v-else disabled aria-label="已提交发货仓"><option>{{ item.review_selection?.warehouse_name??'未核实' }}</option></select><small class="product-name">原提交：{{ item.review_selection?.warehouse_name??'未核实' }}</small></template><select v-else v-model="manualAssignments[selectedOrder.id][item.id]" @change="onWarehouseChanged(selectedOrder,item)"><option value="">请选择</option><option v-for="warehouse in selectedWarehouseOptions" :key="warehouse.code" :value="canonicalWarehouseCode(warehouse.code)">{{ warehouse.name }}</option></select><small v-if="canonicalWarehouseCode(manualAssignments[selectedOrder.id][item.id])==='US-LA'" class="mapping-missing">提交前核验 MorePlus 实际 SKU；ERP 库存仅供参考</small></td>
            <td><div v-if="reviewMode" class="carrier-cell"><select disabled aria-label="已提交物流商"><option>{{ reviewWarehouseEdit&&canonicalWarehouseCode(item.review_selection?.source_code??'')!==manualAssignments[selectedOrder.id][item.id]?(carrierForItem(selectedOrder,item)||'新仓默认/待确认'):(item.review_selection?.carrier??'待确认') }}</option></select><small class="product-name">{{ reviewWarehouseEdit&&canonicalWarehouseCode(item.review_selection?.source_code??'')!==manualAssignments[selectedOrder.id][item.id]?'按新仓重新核算':(item.review_selection?.service??'') }}</small></div><div v-else class="carrier-cell"><span v-if="['FACTORY','OUTSOURCE'].includes(manualAssignments[selectedOrder.id][item.id])" class="manual-route">{{ manualAssignments[selectedOrder.id][item.id]==='OUTSOURCE' ? '待采购到货 · Vita 放行后选物流商' : '待发货阶段人工确认' }}</span><select v-else :value="carrierForItem(selectedOrder,item)" :disabled="!manualAssignments[selectedOrder.id][item.id]" @change="onCarrierChanged(selectedOrder,item,$event)"><option value="">请选择物流商</option><option v-for="carrier in props.carrierOptions" :key="carrier.value" :value="carrier.value">{{ carrier.label }}</option></select><small v-if="manualAssignments[selectedOrder.id][item.id] && carrierForItem(selectedOrder,item)" :class="carrierIsDefault(selectedOrder,item)?'auto-route':'manual-route'">{{ carrierIsDefault(selectedOrder,item)?'系统默认':'人工覆盖' }}</small></div></td>
            <td><template v-if="reviewMode"><select disabled aria-label="已提交实际履约 SKU"><option>{{ item.review_selection?.sku??'未核实' }}</option></select><small class="product-name">{{ item.review_selection?.product_summary }}</small></template><template v-else-if="item.is_gift"><select v-model="manualGiftMappings[selectedOrder.id][item.id]" :disabled="!manualAssignments[selectedOrder.id][item.id]"><option value="">请选择实际礼品</option><option v-for="option in giftOptions(item,manualAssignments[selectedOrder.id][item.id])" :key="option.mapping_id" :value="String(option.mapping_id)">{{ option.fulfillment_sku }} · {{ option.fulfillment_name }} · {{option.can_fulfill ? '可出库 '+option.quantity_available : '人工可选 · '+giftBlockReason(option)}}</option></select><small v-if="chosenGift(item,selectedOrder)" class="resolved-note">{{ chosenGift(item,selectedOrder)?.fulfillment_sku }} · {{ sourceLabel(manualAssignments[selectedOrder.id][item.id]) }}</small><small v-if="chosenGift(item,selectedOrder) && !chosenGift(item,selectedOrder)?.can_fulfill" class="mapping-missing">人工库存例外：{{giftBlockReason(chosenGift(item,selectedOrder)!)}}；仅确认分仓，不代表已发货</small><small v-else-if="manualAssignments[selectedOrder.id][item.id]&&giftEmptyLabel(item,manualAssignments[selectedOrder.id][item.id])" class="mapping-missing">{{giftEmptyLabel(item,manualAssignments[selectedOrder.id][item.id])}}</small></template><div v-else class="replacement-picker" @focusout="(event)=>{if(!(event.currentTarget as HTMLElement).contains(event.relatedTarget as Node))closeReplacement()}">
              <div class="replacement-control"><input role="combobox" aria-label="搜索或选择实际发货商品" aria-autocomplete="list" :aria-expanded="replacementOpen===item.id" :value="replacementOpen===item.id?(replacementSearch[item.id]??''):replacementLabel(selectedOrder,item)" placeholder="搜索 SKU / 中英文名" :disabled="!props.canOperate||submitting" @focus="openReplacement(item)" @click="openReplacement(item)" @input="replacementSearch[item.id]=($event.target as HTMLInputElement).value; replacementOpen=item.id" @keydown.esc.prevent="closeReplacement()" /><button type="button" class="replacement-arrow" aria-label="展开商品列表" :disabled="!props.canOperate||submitting" @click="replacementOpen===item.id?closeReplacement():openReplacement(item)">⌄</button></div>
              <div v-if="replacementOpen===item.id" class="replacement-options" role="listbox"><button type="button" role="option" :aria-selected="!chosenReplacement(selectedOrder,item)" @mousedown.prevent @click="selectReplacement(selectedOrder,item,'')">保持原商品</button><small v-if="replacementCatalogLoading">正在读取商品…</small><small v-else-if="!filteredReplacementProducts(item,selectedOrder).length">没有匹配商品</small><button v-for="product in filteredReplacementProducts(item,selectedOrder)" :key="product.id" type="button" role="option" :aria-selected="chosenReplacement(selectedOrder,item)?.id===product.id" @mousedown.prevent @click="selectReplacement(selectedOrder,item,String(product.id))"><strong>{{ product.sku }}</strong><span>{{ product.name }}<template v-if="product.is_active === false">（已停用，仍可发货）</template></span><small v-if="product.material_full_name && product.material_full_name!==product.name">{{ product.material_full_name }}</small></button></div>
              <small v-if="replacementLoading" class="resolved-note">正在更新替换商品库存…</small><small v-if="replacementSelections[selectedOrder.id]?.[item.id]&&!chosenReplacement(selectedOrder,item)&&replacementCatalogLoaded" class="mapping-missing">此前选择的商品不存在，请重新选择。</small><small v-if="chosenReplacement(selectedOrder,item)" class="resolved-note">实际发货：{{ chosenReplacement(selectedOrder,item)?.sku }} · {{ chosenReplacement(selectedOrder,item)?.name }}</small></div></td>
          </tr>
        </tbody></table></div>
        <details v-if="fulfillmentGroups(selectedOrder).length > 1" :key="selectedOrder.id" class="group-preview" data-testid="fulfillment-groups-disclosure"><summary class="group-heading"><strong>{{ reviewMode&&!reviewWarehouseEdit?'提交时履约分组':'当前将生成' }} {{ fulfillmentGroups(selectedOrder).length }} 个履约订单</strong><span>{{ reviewMode?'分组随仓库选择变化，仅审核通过后生效，不表示已实际发货。':'系统按发货仓自动归组，不需要 Vita 手工创建 A/B。' }}</span></summary><div class="group-grid"><article v-for="group in fulfillmentGroups(selectedOrder)" :key="group.source" class="group-card"><header><div><small>{{ group.suffix?`履约组 ${group.suffix}`:'单仓履约' }}</small><strong>{{ group.erpOrderId }}</strong></div><div class="group-route"><b>{{ group.warehouse }}</b><span>{{ carrierLabel(group.carrier) }}</span></div></header><div class="group-items"><span v-for="item in group.items" :key="item.id">{{ resolvedSkuLabel(selectedOrder,item) }} × {{ item.quantity }}</span></div></article></div></details>
      </section>

      <section v-else class="processed-primary"><div class="record-banner"><div><strong>分仓已完成</strong><span>后续物流只处理已确定仓库、物流商与实际履约 SKU 的执行订单。</span></div><span class="status-chip done">{{ selectedOrder.fulfillment_allocation?.decision_source==='manual'?'人工确认':'采用系统推荐' }}</span></div><div class="segment-grid"><article v-for="child in selectedOrder.fulfillment_allocation?.plan_snapshot?.derived_orders??[]" :key="child.order_id" class="segment-card"><header><div><small>{{ child.derived?`衍生订单 ${child.suffix??''}`:'原订单直接履约' }}</small><h3>{{ child.erp_order_id }}</h3></div><div class="record-route"><span>{{ child.warehouse_code?sourceLabel(child.warehouse_code):(child.warehouse_name??'—') }}</span><strong>{{ carrierLabel(child.carrier) }}</strong></div></header><table><thead><tr><th>实际履约 SKU</th><th>来源</th><th>数量</th></tr></thead><tbody><tr v-for="item in child.items" :key="`${child.order_id}-${item.sku}`"><td><strong>{{ item.resolved_fulfillment_sku??item.sku }}</strong></td><td>{{ item.source_sku??item.sku }}</td><td>{{ item.quantity }}</td></tr></tbody></table></article></div></section>

      <SelectedAllocationCost v-if="processed(selectedOrder)&&selectedOrder.fulfillment_allocation?.plan_snapshot?.cost_confirmation" :quote="selectedOrder.fulfillment_allocation.plan_snapshot.cost_confirmation" readonly />
      <section v-if="!processed(selectedOrder)" class="allocation-cost-card" data-testid="allocation-cost-card">
        <header class="allocation-cost-header"><strong>{{ reviewMode?'运费估算':'运费估算与确认' }}</strong><button type="button" class="cost-refresh" :disabled="selectedCostLoading||itemSaving||!!itemEdit" @click="selectedCostRefresh++">重新计算</button></header>
        <SelectedAllocationCost v-if="!reviewMode&&!processed(selectedOrder)&&props.canOperate" :quote="selectedCost" :loading="selectedCostLoading" :error="selectedCostError" embedded />
        <AllocationRatePreview v-if="!processed(selectedOrder)" :key="selectedOrder.id" embedded :endpoint="reviewMode?reviewRateUrl:undefined" :refresh-key="selectedCostRefresh" :order-id="selectedOrder.id" :revision="String(selectedOrder.country??'')+'|'+String(selectedOrder.germany_warehouse_eligible??false)+'|'+String(selectedOrder.workflow_revision??'')+'|'+String(selectedOrder.items_revision??'')+'|'+selectedOrder.items.map(i=>i.id+':'+i.product_id+':'+i.quantity).join(',')" :warehouses="selectedWarehouseOptions" :disabled="selectedOrder.items.some(i=>i.is_gift||!!i.previous_replacement_product_id||!!replacementSelections[selectedOrder!.id]?.[i.id]||(reviewMode&&i.review_selection?.product_id!==i.product_id))" />
      </section>
      <div class="top-grid">
        <section class="info-card"><header><strong>订单信息</strong><span :class="selectedOrder.allocation_decision.status==='manual_review'?'mini-warn':'mini-good'">{{ selectedOrder.allocation_decision.status_label }}</span></header><dl><dt>订单号</dt><dd><button type="button" class="quick-order-number" data-testid="allocation-order-quick-view" title="打开右侧订单快看" @click="openOrderQuickView(selectedOrder)">{{ selectedOrder.erp_order_id ?? selectedOrder.external_order_number ?? selectedOrder.id }}</button></dd><dt>收件人</dt><dd>{{ selectedOrder.recipient_name ?? '—' }}</dd><dt>联系电话</dt><dd>{{ selectedOrder.phone ?? '—' }}</dd><dt>订单商品</dt><dd><span class="order-item-chip" v-for="item in selectedOrder.items" :key="item.id">{{ item.sku??item.product_summary }} × {{ item.quantity }}</span></dd><dt>收货地址</dt><dd>{{ addressLine(selectedOrder) || '—' }}</dd><dt>订单联络人</dt><dd>{{ selectedOrder.contact_user_name || '未分配' }}</dd></dl></section>
        <section class="info-card"><header><strong title="国家 + ZIP Code；州用于一致性校验">地址区域判定</strong></header><dl><dt>国家/地区</dt><dd>{{ countryDisplay(selectedOrder) }}</dd><dt>州 / 邮编</dt><dd>{{ selectedOrder.province_state ?? '—' }} · {{ selectedOrder.postal_code ?? '—' }}</dd><dt>所属区域</dt><dd><span :class="['zone-chip',selectedOrder.us_fulfillment_zone?.zone??'unknown']">{{ zoneShort(selectedOrder) }}</span></dd><dt>区域优先仓（不代表有货）</dt><dd>{{ zonePriorityLabel(selectedOrder.us_fulfillment_zone) }}</dd></dl></section>
        <OfflineWarehouseMap :key="selectedOrder.id" :address="mapAddress" :warehouses="mapWarehouses" :items="mapItems" />
      </div>

        <details v-if="reviewMode&&selectedOrder.fulfillment_allocation?.plan_snapshot?.cost_confirmation" :key="selectedOrder.id" class="historical-cost auxiliary-disclosure" data-testid="historical-cost-disclosure">
          <summary>历史费用快照 <small>提交时记录</small></summary>
          <SelectedAllocationCost :quote="selectedOrder.fulfillment_allocation.plan_snapshot.cost_confirmation" readonly embedded />
        </details>

      <details class="system-explanation" data-testid="system-explanation-disclosure"><summary>系统推荐依据</summary><div class="explanation-grid"><div><h4>{{ selectedOrder.allocation_decision.status==='system_recommendation'?'推荐依据':'当前可确认的信息' }}</h4><ul><li v-if="selectedOrder.us_fulfillment_zone?.status==='matched'">收货地址识别为 {{ zoneShort(selectedOrder) }}，仓库优先级：{{ zonePriorityLabel(selectedOrder.us_fulfillment_zone) }}</li><li v-if="selectedOrder.allocation_decision.recommended_plan">系统候选方案：{{ selectedOrder.allocation_decision.recommended_plan.label }}</li><li v-if="selectedOrder.allocation_decision.estimated_cost!=null">估算成本：{{ money(selectedOrder.allocation_decision.estimated_cost,selectedOrder.allocation_decision.currency) }}</li><li>仓库确定后，固定路线物流商会自动带出；特殊情况可人工覆盖。</li></ul></div><div><h4>不能自动推荐 / 需要人工确认时</h4><ul><li v-for="reason in selectedOrder.allocation_decision.manual_reasons" :key="reason">{{ reason }}</li><li v-if="!selectedOrder.allocation_decision.manual_reasons.length">当前无额外阻断原因；提交前仍由 Vita 确认。</li></ul></div></div></details>

      <div v-if="selectedOrder.allocation_rejection" class="rejection-plan-alert" role="status">
        <strong>⚠ 已驳回：{{ selectedOrder.allocation_rejection.reason }}</strong>
        <small>来源：{{ selectedOrder.allocation_rejection.source }} · 驳回人：{{ selectedOrder.allocation_rejection.by ?? '—' }} · 时间：{{ selectedOrder.allocation_rejection.at ? new Date(selectedOrder.allocation_rejection.at).toLocaleString('zh-CN') : '—' }}</small>
      </div>
      <label v-if="!processed(selectedOrder)&&!reviewMode" class="note-field">运营备注（选填）<textarea v-model="decisionNote" rows="2" placeholder="客户特殊要求、临时仓库情况、人工调整原因…" maxlength="500"/><small>{{ decisionNote.length }}/500</small></label><div v-else-if="selectedOrder.fulfillment_allocation?.decision_note" class="record-note"><strong>运营备注</strong><span>{{ selectedOrder.fulfillment_allocation.decision_note }}</span></div>
      <template v-if="reviewMode"><slot name="review-actions"/><footer class="modal-actions"><slot name="review-footer"/></footer></template>
      <footer v-else class="modal-actions"><button v-if="props.canOperate&&!processed(selectedOrder)&&!selectedOrder.allocation_frozen" type="button" class="secondary" style="margin-right:auto" data-testid="allocation-freeze" :disabled="submitting||itemSaving||!!itemEdit||replacementLoading>0" @click="freezeAllocation">冻结分仓</button><p v-if="submitError" class="submit-error" role="alert" aria-live="assertive">{{ submitError }}</p><button v-if="props.canOperate&&selectedOrder.reallocation_token" type="button" class="secondary reallocation-danger" data-testid="reallocation-open" :disabled="submitting" @click="reallocationConfirmOpen=true">撤销分仓</button><button class="secondary" :disabled="submitting" @click="closePlan">关闭</button><button v-if="!processed(selectedOrder)&&props.canOperate" class="primary green" :disabled="submitting||replacementLoading>0||selectedCostLoading||!!itemEdit||itemSaving" @click="submitPrimary">{{ submitting?'提交中…':costSubmitLabel(selectedOrder) }}</button><span v-else-if="processed(selectedOrder)" class="submitted-note">该订单分仓决策已提交</span></footer>
    </section></div></Teleport>
    <OrderQuickView v-if="quickOrder" v-bind="quickOrder" @close="quickOrder=undefined"/>
    <div v-if="reallocationConfirmOpen && selectedOrder" class="modal-backdrop reallocation-confirm" data-testid="reallocation-confirm">
      <section class="batch-confirm" role="alertdialog" aria-modal="true" aria-label="确认撤销分仓">
        <header><h2>⚠️ 确认撤销分仓？</h2></header>
        <p class="batch-caution"><strong>{{ selectedOrder.read_only_parent ? "警告：此操作将归档所有相关子订单！" : "警告：此操作将清空当前分仓方案！" }}</strong></p>
        <p>单仓订单清空仓库与履约方案；拆单订单另归档原子订单。订单恢复待分仓。历史推送、物流单号及发货记录不会阻止撤销，原记录保留。ERP 不会撤回外部发货表或仓库订单；重新发货前请人工核对旧仓库处理结果，避免重复发货。</p>
        <footer><button class="secondary" type="button" @click="reallocationConfirmOpen=false">取消</button><button class="secondary reallocation-danger" type="button" data-testid="reallocation-confirm-submit" :disabled="submitting" @click="resetParentAllocation">确认撤销分仓</button></footer>
      </section>
    </div>
    <StockExceptionConfirmDialog v-if="stockConfirmOpen && selectedOrder"
      :order-number="selectedOrder.erp_order_id ?? String(selectedOrder.id)"
      :warnings="selectedStockWarnings"
      :submitting="submitting"
      :server-warning="stockServerWarning"
      @cancel="stockConfirmOpen = false"
      @confirm="confirmStockException" />
  </component>
</template>

<style scoped>
.allocation-page{display:grid;gap:8px;padding:12px 16px 20px;color:#172033;min-width:0}.page-heading{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap}.header-actions{display:flex;align-items:center;gap:10px;margin-left:auto}.title-row{display:flex;align-items:center;gap:9px}.title-row h1{margin:0;font-size:22px;color:#111827}.version{padding:3px 7px;border-radius:5px;background:#dbeafe;color:#1d4ed8;font-weight:800;font-size:11px}.page-heading p{margin:5px 0 0;color:#5f6d80;font-size:13px}.tabs{display:flex;gap:6px;border-bottom:1px solid #e6ebf1;overflow-x:auto;white-space:nowrap}.tabs button{border:0;background:transparent;padding:10px 13px;color:#59677c;cursor:pointer;border-bottom:2px solid transparent}.tabs button span{color:#8a96a8;margin-left:4px}.tabs button.active{color:#1261d7;font-weight:750;border-bottom-color:#1d72f2}.table-wrap{overflow:auto;border:1px solid #e1e7ef;border-radius:9px;background:#fff}.allocation-table{width:100%;min-width:1260px;border-collapse:collapse;font-size:12px}.allocation-table th,.allocation-table td{padding:10px 12px;border-bottom:1px solid #edf0f4;text-align:left;vertical-align:top}.allocation-table th{background:#f5f8fb;color:#526076}.order-link{color:#1261d7;font-weight:750;text-decoration:none}.sku-list{min-width:160px}.sku-list>div{display:flex;align-items:center;gap:7px;margin-bottom:5px}.gift-pending,.gift-done{padding:2px 6px;border-radius:4px;font-size:10px;font-weight:750}.gift-pending{background:#fff0dd;color:#b46100}.gift-done{background:#e8f8ef;color:#11834f}.address-summary{min-width:300px;max-width:360px}.address-summary strong,.address-summary span,.address-summary small{display:block}.address-summary span{margin-top:4px;line-height:1.45;color:#475569}.address-summary small{margin-top:3px;color:#64748b}.zone-chip{display:inline-flex;padding:3px 8px;border-radius:6px;font-weight:750}.zone-chip.west{background:#fff0e4;color:#b45309}.zone-chip.east{background:#eaf2ff;color:#1d4ed8}.zone-chip.unknown{background:#f1f5f9;color:#64748b}.zone-priority{margin-top:5px;color:#475569;font-weight:650}.plan-chip,.status-chip{display:inline-flex;padding:3px 9px;border-radius:6px;font-weight:750}.plan-chip.good{background:#e8f8ef;color:#11834f}.plan-chip.warn{background:#fff3dd;color:#b8650b}.status-chip.recommend{background:#e8f1ff;color:#1764ce}.status-chip.manual{background:#fff1dc;color:#b86100}.status-chip.done{background:#e9f8ef;color:#16814f}.status-chip.gift{background:#fce7f3;color:#be185d}.sticky-action{position:sticky;right:0;z-index:2;background:#fff!important;box-shadow:-6px 0 8px rgba(24,39,75,.04)}th.sticky-action{z-index:3;background:#f5f8fb!important}.primary,.secondary{min-height:34px;padding:7px 15px;border-radius:7px;border:1px solid transparent;font-weight:750;font-size:12px;cursor:pointer}.primary{background:#126cf3;color:#fff}.primary.green{background:#087f5b}.primary.compact{min-height:29px;padding:4px 14px}.secondary{background:#fff;border-color:#d5dde8;color:#36445b}.empty{text-align:center!important;padding:28px!important;color:#8a96a8}.page-foot{font-size:11px;color:#7d899a}
.modal-backdrop{position:fixed;inset:0;z-index:1000;display:grid;place-items:center;padding:12px;background:rgba(17,28,45,.55)}
.batch-confirm{width:min(560px,95vw);padding:20px;background:#fff;border-radius:12px;box-shadow:0 18px 50px rgba(15,23,42,.3);color:#1f2937;font-size:13px}.batch-confirm header,.batch-confirm footer{display:flex;align-items:center;justify-content:space-between;gap:12px}.batch-confirm h2{margin:0;font-size:19px}.batch-confirm p{margin:13px 0;line-height:1.5}.batch-caution{color:#92400e}.batch-list{max-height:115px;overflow:auto;border:1px solid #e5e7eb;padding:9px;border-radius:6px;color:#475569}.batch-confirm footer{justify-content:flex-end;margin-top:18px}.plan-modal{width:min(1320px,98vw);max-height:96vh;overflow:auto;background:#fff;border-radius:12px;box-shadow:0 22px 70px rgba(15,23,42,.28);color:#1f2937;font-family:-apple-system,BlinkMacSystemFont,"PingFang SC","Microsoft YaHei","Segoe UI",sans-serif;font-size:13px}.modal-header{position:sticky;top:0;z-index:8;display:flex;justify-content:space-between;align-items:center;padding:15px 18px;border-bottom:1px solid #e7ebf1;background:#fff}.modal-header h2{margin:2px 0 0;font-size:21px;color:#111827}.eyebrow{margin:0;color:#087f5b;font-size:11px;font-weight:850;letter-spacing:.05em}.icon-button{border:0;background:transparent;color:#64748b;font-size:25px;cursor:pointer}
.primary-allocation,.processed-primary{margin:14px 18px;border:1px solid #dbe3ec;border-radius:9px;background:#fff;overflow:hidden}.section-title{display:flex;justify-content:space-between;align-items:flex-start;gap:14px;padding:11px 13px;border-bottom:1px solid #e6ebf1;background:#f8fafc}.section-title h3{margin:0;color:#111827;font-size:15px}.section-title p{margin:4px 0 0;color:#64748b}.limit-chip{padding:4px 8px;border-radius:6px;background:#fff1dc;color:#9a4f00;font-size:11px;font-weight:750}.manual-table-wrap{overflow:auto}.manual-table-wrap table{width:100%;min-width:1220px;border-collapse:collapse}.manual-table-wrap th,.manual-table-wrap td{padding:9px 10px;border-bottom:1px solid #edf1f5;text-align:left;vertical-align:top}.manual-table-wrap th{background:#f7f9fc;color:#475569}.manual-table-wrap select{min-width:150px;max-width:220px;padding:7px 9px;border:1px solid #aebdce;border-radius:6px;background:#fff;color:#111827}.gift-tag{display:inline-block;margin-left:6px;padding:2px 6px;border-radius:4px;background:#fce7f3;color:#be185d;font-size:10px;font-weight:750}.allocation-item-editor{padding:12px;display:grid;gap:10px}.allocation-edit-row{display:grid;grid-template-columns:minmax(180px,2fr) minmax(140px,1.5fr) 80px 100px auto;gap:8px;align-items:center}.allocation-edit-row input{width:100%;min-width:0}.allocation-delete-item{display:block;margin-top:5px;border:0;background:transparent;color:#b91c1c;font-size:12px;cursor:pointer}.allocation-delete-item:disabled{opacity:.4;cursor:not-allowed}.modal-navigation{display:flex;align-items:center;gap:8px}.stock-list{display:grid;grid-auto-flow:column;grid-template-columns:repeat(2,minmax(0,1fr));gap:4px 8px;max-width:430px}.stock-list span{display:flex;align-items:center;justify-content:space-between;gap:6px;padding:3px 5px;border-radius:4px;font-size:11px;font-weight:650;white-space:nowrap}.stock-list span strong{font-variant-numeric:tabular-nums}.stock-ok{background:#e6f8ed;color:#087b47}.stock-short{background:#ffe8e8;color:#b42c2c}.stock-unknown{background:#fff0d7;color:#8b4b00}.stock-neutral{background:#eaf1fb;color:#334e6f}.warehouse-advice{display:grid;gap:4px;max-width:240px}.warehouse-advice strong{width:max-content;max-width:100%;padding:4px 7px;border-radius:5px;font-size:11px}.warehouse-advice small{font-size:10px;line-height:1.4;color:#64748b}.warehouse-advice.recommended strong{background:#eaf7ef;color:#087b47}.warehouse-advice.manual strong{background:#fff0dc;color:#9a4f00}.warehouse-advice.none strong{background:#f1f5f9;color:#64748b}.carrier-cell{display:grid;gap:4px}.carrier-cell small{width:max-content;padding:2px 6px;border-radius:4px;font-size:10px;font-weight:750}.auto-route{background:#e8f8ef;color:#087b47}.manual-route{background:#fff0dc;color:#a85a00}.resolved-note,.mapping-missing{display:block;margin-top:5px;font-size:10px}.resolved-note{color:#087b47}.mapping-missing{color:#b42318}.group-preview{margin:10px 12px;padding:10px;border:1px solid #dce6df;border-radius:8px;background:#f7fbf8}.group-heading{display:flex;justify-content:space-between;gap:14px;margin-bottom:8px}.group-heading span{color:#64748b;font-size:11px}.group-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:9px}.group-card{border:1px solid #dce5df;border-radius:7px;background:#fff;overflow:hidden}.group-card header{display:flex;justify-content:space-between;gap:12px;padding:9px 11px;background:#fbfdfb}.group-card header>div:first-child{display:grid;gap:2px}.group-card small{color:#64748b}.group-card strong{color:#111827}.group-route{display:grid;text-align:right;gap:2px}.group-route b{color:#087f5b}.group-route span{color:#475569;font-size:11px}.group-items{display:flex;flex-wrap:wrap;gap:6px;padding:9px 11px;border-top:1px solid #edf1ee}.group-items span{padding:3px 7px;border-radius:5px;background:#f1f5f9;color:#334155;font-size:11px;font-weight:650}
.allocation-cost-card{margin:8px 18px;padding:7px 10px;border:1px solid #dbe3ec;border-radius:7px;display:grid;gap:4px;font-size:12px}
.historical-cost{padding:3px 0;color:#475569}.historical-cost.auxiliary-disclosure{margin:8px 18px;padding:8px 10px;border:1px solid #e4e8ed;border-radius:7px;background:#fff}.historical-cost>summary{cursor:pointer;width:fit-content;font-size:12px}.historical-cost>summary small{color:#64748b;font-size:11px;margin-left:5px}.historical-cost[open]>summary{margin-bottom:5px}
.allocation-cost-header{display:flex;align-items:center;justify-content:space-between;gap:8px}
.cost-refresh{border:1px solid #cbd5e1;background:transparent;border-radius:4px;padding:3px 8px;font-size:11px;cursor:pointer}
.cost-refresh:disabled{opacity:.5;cursor:default}
.top-grid{display:grid;align-items:start;grid-template-columns:minmax(0,1fr) minmax(0,.85fr) minmax(0,2fr);gap:10px;margin:14px 18px}.info-card,.map-card{border:1px solid #dfe6ee;border-radius:9px;background:#fff;overflow:hidden}.info-card header,.map-card header{display:flex;justify-content:space-between;gap:10px;padding:10px 12px;background:#f8fafc;border-bottom:1px solid #e8edf3}.info-card header small,.map-card header small{color:#64748b}.mini-good,.mini-warn{padding:2px 7px;border-radius:5px;font-size:10px;font-weight:750}.mini-good{background:#e7f8ef;color:#0d7f4b}.mini-warn{background:#fff0dc;color:#ad5c00}.info-card dl{display:grid;grid-template-columns:86px 1fr;gap:7px 9px;padding:11px 12px;margin:0}.info-card dt{color:#64748b}.info-card dd{margin:0;color:#111827;font-weight:650;line-height:1.45}.order-item-chip{display:inline-flex;margin:0 4px 4px 0;padding:2px 6px;border-radius:5px;background:#f1f5f9;font-size:11px}.map-card svg{display:block;width:100%;height:185px;padding:7px 8px 0}.map-west{fill:#ffd8b4}.map-east{fill:#dbeafe}.map-outline{fill:none;stroke:#64748b;stroke-width:2}.map-divider{stroke:#ef4444;stroke-width:3}.map-label{font-size:17px;font-weight:800;fill:#334155}.map-pin circle{fill:#0f766e}.map-pin text{font-size:12px;fill:#fff}.map-unknown circle{fill:#f59e0b}.map-unknown text{font-size:14px;font-weight:900;fill:#fff}.map-result{display:flex;justify-content:center;gap:10px;padding:7px 10px 11px;color:#334155}.map-result span{font-weight:750}
.system-explanation{margin:8px 18px;padding:0;border:1px solid #e4e8ed;border-radius:7px;background:#fff;color:#475569;overflow:hidden}.system-explanation>summary{cursor:pointer;padding:8px 10px;font-size:12px;color:#475569}.system-explanation[open]>summary{border-bottom:1px solid #e2e6ea}.explanation-grid{display:grid;grid-template-columns:1fr 1fr}.explanation-grid>div{padding:10px 14px}.explanation-grid>div+div{border-left:1px solid #dde2e7}.explanation-grid h4{margin:0 0 5px;color:#475569;font-size:12px}.explanation-grid ul{margin:0;padding-left:18px;line-height:1.65}.explanation-grid li{color:#667281}
.record-banner{display:flex;justify-content:space-between;align-items:center;gap:16px;padding:11px 13px;border-bottom:1px solid #dce7df;background:#eefaf3}.record-banner>div{display:grid;gap:4px}.segment-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:12px;padding:12px}.segment-card{border:1px solid #dfe6ee;border-radius:8px;overflow:hidden}.segment-card>header{display:flex;justify-content:space-between;padding:10px 12px;background:#f8fafc}.segment-card h3{margin:2px 0 0;color:#175ebf;font-size:14px}.segment-card table{width:100%;border-collapse:collapse}.segment-card th,.segment-card td{padding:8px 10px;border-top:1px solid #e5e7eb;text-align:left}.record-route{display:grid;text-align:right;gap:3px}.record-route span{color:#334155}.record-route strong{color:#087f5b;font-size:11px}
.note-field{position:relative;display:grid;gap:6px;margin:13px 18px;color:#374151;font-weight:650}.note-field textarea{padding:9px 10px 22px;border:1px solid #b8c4d1;border-radius:7px;color:#111827;resize:vertical}.note-field>small{position:absolute;right:9px;bottom:6px;color:#64748b;font-weight:500}.record-note{display:grid;gap:5px;margin:13px 18px;padding:10px 12px;border:1px solid #e5e7eb;border-radius:8px;background:#f8fafc}.submit-error{margin:0 auto 0 0;max-width:70%;padding:8px 10px;border-radius:6px;background:#fff0f0;color:#b42318}.modal-actions{position:sticky;bottom:0;z-index:8;display:flex;justify-content:flex-end;gap:9px;align-items:center;padding:13px 18px;border-top:1px solid #e7ebf1;background:#fff}.submitted-note{color:#16814f;font-weight:750}.reallocation-danger{color:#b42318!important;border-color:#dc2626!important}.reallocation-confirm{z-index:1100}
@media(max-width:980px){.top-grid{grid-template-columns:1fr}.explanation-grid{grid-template-columns:1fr}.explanation-grid>div+div{border-left:0;border-top:1px solid #dde2e7}.map-card svg{height:150px}.plan-modal{width:100%}.modal-backdrop{padding:5px}.group-heading{display:grid}}

/* V1.2: evidence-aware allocation guidance, visually separate from executable recommendation. */
.principle{display:flex;align-items:start;gap:18px;text-align:left;padding:10px 14px}

.principle>div span{font-size:11px;font-weight:750;color:#41536c}
.principle>div strong{font-size:20px;line-height:1.2;color:#172033}
.allocation-table{min-width:1310px}.advice-cell{min-width:215px;max-width:310px}
.advice-heading{display:inline-flex;padding:4px 9px;border-radius:6px;font-weight:750;line-height:1.4}
.advice-heading.ready{background:#e7f8ed;color:#087c4c}
.advice-heading.candidate{background:#e6f1ff;color:#1d5cb4}
.advice-heading.compare{background:#f0eaff;color:#6542b5}
.advice-heading.stock_review{background:#fff3de;color:#9c5b00}
.advice-heading.stock_short{background:#fff0e8;color:#b45020}
.advice-heading.manual{background:#ffe9e9;color:#b42626}
.advice-heading.gift{background:#fce7f3;color:#aa2266}
.advice-heading.processed{background:#ecfdf3;color:#13834f}
.status-chip.ready,.status-chip.processed{background:#e7f8ed;color:#087c4c}
.status-chip.candidate,.status-chip.compare{background:#ede9fe;color:#6241a4}
.status-chip.stock_review{background:#fff3de;color:#9c5b00}
.status-chip.stock_short{background:#fff0e8;color:#b45020}
.status-chip.manual{background:#ffe9e9;color:#b42626}
.allocation-table th,.allocation-table td{padding:8px 10px;vertical-align:middle}
.allocation-table th:nth-child(5){min-width:170px}
.allocation-table th:nth-child(7){min-width:85px}
.allocation-table th.sticky-action{min-width:95px}
.allocation-table td.sticky-action{white-space:nowrap}
.sku-list>div{margin-bottom:3px}
.sku-list>div:last-child{margin-bottom:0}
.zone-priority{margin-top:3px}
@media(max-width:800px){.page-heading{flex-wrap:wrap}.principle{width:100%;justify-content:flex-start}.tabs{overflow-x:auto;white-space:nowrap}}
.tabs button.warning{color:#b45309;font-weight:800}.tabs button.warning span{color:#b45309}
.tabs button.warning.active{border-bottom-color:#d97706}
.rejection-alert{display:flex;align-items:center;gap:12px;flex-wrap:wrap;padding:9px 11px;border:1px solid #f3cd7e;border-radius:8px;background:#fffbeb;color:#92400e;font-size:12px}
.rejection-alert strong{font-weight:750}.rejection-alert button{border:1px solid #e6b85a;border-radius:6px;padding:5px 9px;color:#92400e;background:#fff;cursor:pointer;font-weight:700}
.rejection-alert .alert-close{margin-left:auto;border:0;background:transparent;font-size:19px;line-height:1;padding:2px 7px}
:deep(.ag-cell.allocation-rejected-cell){background:#fff5d6!important;color:#92400e}
.rejected-row td:not(.sticky-action){background:#fff8e6}.rejected-row td.sticky-action{background:#fff8e6!important}
.domestic-rejection{display:block;margin-top:4px;color:#a16207;font-weight:750}
.rejection-plan-alert{display:grid;gap:5px;margin:12px 18px;padding:10px 12px;border-radius:8px;border:1px solid #f4cf7a;background:#fffbeb;color:#92400e}
.rejection-plan-alert small{color:#92400e}
.product-name{display:block;margin-top:4px;color:#64748b;line-height:1.35;max-width:220px;overflow-wrap:anywhere}.replacement-picker{display:grid;gap:5px}.replacement-picker input{max-width:220px;min-width:120px;padding:6px 8px;border:1px solid #aebdce;border-radius:6px}
.replacement-control{position:relative;min-width:155px}.replacement-control input{width:100%;box-sizing:border-box;padding-right:30px;max-width:none}.replacement-arrow{position:absolute;right:3px;top:1px;bottom:1px;width:27px;border:0;background:transparent;color:#475569;cursor:pointer}.replacement-options{display:grid;max-height:230px;overflow:auto;min-width:155px;border:1px solid #dbe3ec;border-radius:6px;background:#fff;padding:3px}.replacement-options button{display:grid;gap:2px;text-align:left;padding:6px 8px;border:0;background:white;color:#334155;cursor:pointer;border-radius:4px;overflow-wrap:anywhere}.replacement-options button:hover,.replacement-options button[aria-selected=true]{background:#eaf2ff}.replacement-options small{color:#64748b}
.group-preview:not([open]) .group-heading{margin-bottom:0}.group-preview .group-heading{cursor:pointer;align-items:center;list-style:none}.group-heading::-webkit-details-marker{display:none}.group-heading strong::before{content:"▸";display:inline-block;margin-right:6px;color:#52756a}.group-preview[open] .group-heading strong::before{content:"▾"}.quick-order-number{font:inherit;font-weight:700;border:0;padding:0;background:none;color:#087f76;text-decoration:underline;text-underline-offset:3px;cursor:pointer;text-align:left}.quick-order-number:focus-visible,.group-heading:focus-visible{outline:2px solid #087f76;outline-offset:3px}</style>
