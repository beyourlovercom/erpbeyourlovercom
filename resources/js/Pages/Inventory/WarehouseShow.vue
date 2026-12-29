<script setup lang="ts">
import FileDropInput from '../../Components/Uploads/FileDropInput.vue'
import { orderCountryLabel } from '../../lib/countryStandard'
import CountrySelect from '../../Components/CountrySelect.vue';

import { Head, Link, router, useForm } from '@inertiajs/vue3'
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue'
import InventorySkuCombobox from './components/InventorySkuCombobox.vue'
import HistoricalBillReview from './components/HistoricalBillReview.vue'
import DomesticMonthlyFreight from './components/DomesticMonthlyFreight.vue'
import WarehouseBillBatchImport from './components/WarehouseBillBatchImport.vue'
import GlobalGridTemplates from '../../Components/DataGrid/GlobalGridTemplates.vue'
import type { ColDef } from 'ag-grid-community'
import type {OrderFieldRegistryProjection} from '../../Components/DataGrid/orderFieldRegistry'
import type { TemplateRow } from '../../Components/DataGrid/GridTemplateCell'

type FactoryDemand={sales_90d:number;monthly_average:number;automatic_two_month_demand:number;two_month_demand:number;manual_two_month_demand:number|null;is_manual:boolean;shortage_quantity:number;coverage_ratio:number|null;status:'warning'|'normal'|'no_sales';status_label:string}
type LastReadStock={quantity:number|null;raw_quantity:number|null;adjustment_qty:number;read_at:string|null;source:string|null;status:string;error_code:string|null;review_count?:number}
type Item={provider_stock_warning?:string|null;provider_managed?:boolean;provider_current_known?:boolean;provider_raw_available?:number|null;provider_stock_synced_at?:string|null;last_read?:LastReadStock|null;factory_demand?:FactoryDemand|null;id:number;product:{id:number;sku:string;provider_sku?:string|null;name:string;updated_at?:string|null};quantity_on_hand:number;quantity_reserved:number;quantity_available:number;stock_status:'out_of_stock'|'low_stock'|'in_stock';stock_status_label:string;inbound_at:string|null;stay_days:number|null;location:string|null;standard_qoh:number|null;expected_restock_qty:number;updated_at?:string;product_updated_at?:string;replenishment:{policy_status:'unconfigured'|'no_demand'|'reorder'|'healthy';policy_label:string;shipped_90d_qty:number;days_of_cover:number|null;recommended_restock_qty:number|null}}
type MorePlusStockPreview={checksum:string;source_sku_count:number;ready:number;unchanged:number;blocked:number;absent_count?:number;absent_qoh?:number;absent_zero_eligible?:boolean;absent_rows?:Array<{sku:string;local_qoh:number;local_reserved:number}>;apply_enabled:boolean;rows:Array<{provider_sku:string;canonical_sku:string|null;provider_physical:number|null;provider_available:number;local_qoh:number;local_reserved:number;status:'ready'|'unchanged'|'blocked';reason:string|null}>}
type MorePlusFifoPreview={checksum:string;ready_fifo:number;ready_units:number;blocked:number;apply_enabled:boolean;rows:Array<{provider_sku:string;canonical_sku:string|null;status:'ready_fifo'|'blocked';reason:string|null;qoh:number;physical:number;delta:number;aging_count:number;lot_changes:Array<{date:string;before:number;after:number}>}>}
type BillImportCapability={provider:string;label:string;extension:string;format_label:string;accept:string;max_kb:number}
type W={id:number;slug:string;public_slug?:string;code:string;name:string;name_en?:string|null;role_label?:string;bill_import?:BillImportCapability|null;bill_import_onboarding?:{status:string;label:string;provider:string|null;format_label:string;note:string}|null;is_fulfillment_warehouse?:boolean;is_inventory_only_warehouse?:boolean;country_code:string|null;address_line1:string|null;address_line2:string|null;city:string|null;state_region:string|null;postal_code:string|null;timezone:string|null;type:string;ownership_type:'owned'|'external';is_domestic:boolean;is_active:boolean;priority:number;fulfillment_available_on:string|null;fulfillment_state:'preparing'|'awaiting_inventory'|'ready';fulfillment_state_label:string;replenishment_lead_time_days:number|null;replenishment_safety_stock_days:number|null;replenishment_target_cover_days:number|null;billing_markdown:string|null;service_regions?:string[];last_inventory_sync_at:string|null;last_provider_inventory_sync_at?:string|null;last_provider_inventory_sync_summary?:{updated:number;created:number;unchanged:number;blocked:number}|null;inventories:Item[]}
type ClearanceProduct={id:number;product:{id:number;sku:string;name:string};priority:number;quantity_on_hand:number|null;quantity_reserved:number|null;quantity_available:number|null;gift_quantity_available?:number|null;gift_stock_gate_reason?:string|null;gift_stock_mismatch?:boolean;status:'available'|'out_of_stock'|'unknown';status_label:string}
type ClearanceCandidate={product_id:number;sku:string;name:string;quantity_available:number;already_clearance:boolean}
type WarehouseCostEntry={id:number;category:string;category_label:string;amount:number;currency:string;note:string|null;source_type:string;source_reference:string|null;created_at:string|null}
type WarehouseCostCurrency={currency:string;total:number;shipping:number;parcel_outbound:number;storage:number;other:number}
type WarehouseCostMonth={month:string;label:string;currencies:WarehouseCostCurrency[];entries:WarehouseCostEntry[]}
type WarehouseCostCenter={months:WarehouseCostMonth[]}
type BillImportPreview={provider:string;original_filename:string;source_checksum:string;plan_checksum:string;invoice_number:string|null;client_name:string|null;invoice_date:string|null;currency:string;invoice_total:string;shipping_total:string;parcel_outbound_total:string;storage_total:string;periods:Record<string,{start:string;end:string}>;counts:{shipping:number;parcel_outbound:number;storage:number;total:number};monthly:Array<{month:string;total:string;categories:Record<string,string>}>;already_applied:boolean;batch_id:number|null}
type DecisionCounts={ready:number;review:number;excluded:number;skip:number}
type ReconciliationPreview={apply_enabled?:boolean;provider?:string|null;other?:Partial<DecisionCounts>;batch_id:number;source_checksum:string;plan_checksum:string;shipping:DecisionCounts;parcel_outbound:DecisionCounts;storage:{ready_count:number;review_count:number;excluded_count:number;already_applied:boolean;batch_id?:number|null}}
type BillHistory={id:number;provider:string;invoice_number:string|null;invoice_date:string|null;currency:string;invoice_total:string;shipping_total:string;parcel_outbound_total:string;storage_total:string;total_rows:number;source_checksum:string;applied_at:string|null;supported:boolean;reconciliation:null|{plan_checksum?:string;shipping?:DecisionCounts;parcel_outbound?:DecisionCounts;storage?:ReconciliationPreview['storage'];status:string;error?:string}}
type ReconciliationDashboard={mode?:'lightweight';totals:{batches:number;rows:number;ready:number|null;review:number|null;excluded:number|null;matched_shipments:number|null;matched_orders:number|null};months:Array<{month:string;batches:number;rows:number;currencies:Record<string,string>;ready:number|null;review:number|null;excluded:number|null;status:string}>;review_queue:Array<{batch_id:number;invoice_number:string|null;category:string;decision:string;reason_code:string|null;tracking_number:string|null;source_order_references:string[];shipment_id:number|null;order_id:number|null;amount:string;currency:string}>;review_queue_mode?:'on_demand';accounting_delta:{enabled:boolean;mode?:string;gate:string;candidate_count?:number;failures?:number}}
type ReconciliationApplyForm={expected_source_checksum:string;expected_plan_checksum:string;reconciliation?:string}
type ShipmentProjectionRow={shipment_id:number;order_id:number|null;erp_order_id:string|null;order_url:string|null;shipment_status:string;carrier:string|null;service:string|null;tracking_number:string|null;shipped_at:string|null;destination_country:string|null;items:Array<{sku:string|null;sku_display?:string|null;name:string|null;quantity:number}>;last_mile_cost:{amount:string;currency:string;delivery_status:string|null;document_number:string|null}|null;handling_cost:{amount:string;currency:string;document_number:string|null}|null;source:'erp'}
type ShipmentProjection={mode:'read_only_projection';warehouse_id:number;warehouse_code:string;logistics_key:string|null;logistics_url:string;counts:{total:number;last_30d:number;today:number;exceptions:number;completed:number};rows:ShipmentProjectionRow[];pagination:{page:number;per_page:20|50|100;total:number;last_page:number;from:number;to:number};filters:{query:string;status:'all'|'shipped'|'exception'|'pending'|'completed'};legacy:{enabled:boolean;status:string;count:number}}
type InboundStatus='preparing'|'factory_packing'|'in_transit'|'port_arrived'|'received'|'ready'
type InboundItem={id:number;updated_at:string|null;product_id:number|null;source_sku:string|null;canonical_sku:string|null;source_product_name:string|null;quantity:number;evidence_type:string;match_status:string;product_name:string|null;note:string|null}
type InboundBatch={id:number;reference:string;transport_mode:string;status:InboundStatus;status_label:string;next_status:InboundStatus|null;next_status_label:string|null;activation_blocked_count:number;carton_count:number|null;quantity_total:number;gross_weight_kg:string|null;volume_cbm:string|null;shipped_on:string|null;eta_date:string|null;eta_is_estimated:boolean;received_on:string|null;source_filename:string|null;note:string|null;items:InboundItem[]}
type InboundProjection={summary:{batch_count:number;in_transit_batches:number;in_transit_units:number;in_transit_cartons:number;received_batches:number;ready_batches:number};statuses:Array<{key:InboundStatus;label:string}>;batches:InboundBatch[]}
type RestockRow={product_id:number;inventory_id:number|null;sku:string;label_sku:string;label_sku_is_override:boolean;label_description:string;name:string;final_restock_qty:number;formula_restock_qty:number;confirmed_preparing_qty?:number;confirmed_transit_qty?:number;supply_uncertain_qty?:number;unlinked_scm_qty?:number;manual_restock_qty:number;carryover_pending_qty?:number;carryover_reserved_qty?:number;carryover_available_qty?:number;shipped_120d_qty:number;quantity_available:number;quantity_on_hand:number;quantity_reserved:number;units_per_carton:number|null;logistics_weight_kg:string|null;weight_source:string;has_inventory_record:boolean}
type RestockProjection={rule:{history_days:number;formula:string;final_formula:string};summary:{products:number;formula_units:number;manual_units:number;final_units:number;products_to_restock:number};rows:RestockRow[]}
type RestockColumnKey='final'|'formula'|'manual'|'carryover'|'sku'|'label_sku'|'name'|'units_per_carton'|'shipped120'|'available'|'preparing'|'transit'|'uncertain'|'unlinked'|'on_hand'|'reserved'|'weight'|'weight_source'
type LatestRestockPlan={id:number;reference:string;status:string;snapshot_checksum:string;summary:{final_units:number;products_to_restock:number;snapshot_products:number;cartons_known:number;products_missing_units_per_carton:number;label_sku_overrides:number};confirmed_at:string|null}
type RestockLabelJob={id:number;reference:string;document_kind:string;status:string;status_label:string;status_detail:string;progress_percent:number;received_artifact_files:number;expected_artifact_files:number;last_heartbeat_at:string|null;attempt_count:number;next_attempt_at:string|null;is_retry_scheduled:boolean;requested_at:string|null;started_at:string|null;completed_at:string|null;failed_at:string|null;last_error_message:string|null;is_terminal:boolean;artifact_count:number;has_pi:boolean;has_package:boolean}
const props=withDefaults(defineProps<{canBrowseLegacyArchive?:boolean;billingManagerCore?:boolean;billingManagerEntry?:boolean;orderFields?:OrderFieldRegistryProjection|null;orderRegistryPilotEnabled?:boolean;warehouse:W;clearanceProducts:ClearanceProduct[];clearanceCandidates:ClearanceCandidate[];costCenter?:WarehouseCostCenter;billImportPreview?:BillImportPreview|null;billReconciliationHistory?:BillHistory[];domesticMonthlyBills?:Array<{id:number;month:string;filename:string;currency:string;amount:string;row_count:number;carriers:Array<{carrier:string;amount:string;row_count:number}>}>;billReconciliationDashboard?:ReconciliationDashboard|null;billReconciliationPreview?:ReconciliationPreview|null;inboundProjection?:InboundProjection|null;restockProjection?:RestockProjection|null;latestRestockPlan?:LatestRestockPlan|null;latestRestockLabelJob?:RestockLabelJob|null;shipmentProjection?:ShipmentProjection|null;moreplusInventoryPreview?:MorePlusStockPreview|null;moreplusFifoPreview?:MorePlusFifoPreview|null;caApiStockEnabled?:boolean;canOperate:boolean;canManage:boolean;canReviewHistoricalBills?:boolean;canEditProducts?:boolean;canViewIndependentRestock?:boolean;restockGapEnabled?:boolean}>(),{costCenter:()=>({months:[]}),billImportPreview:null,billReconciliationHistory:()=>[],domesticMonthlyBills:()=>[],billReconciliationDashboard:null,billReconciliationPreview:null,inboundProjection:null,restockProjection:null,latestRestockPlan:null,latestRestockLabelJob:null,shipmentProjection:null,moreplusInventoryPreview:null,moreplusFifoPreview:null,canEditProducts:false})
const warehousePath=`/inventory/${props.warehouse.public_slug||props.warehouse.slug}`
const isMorePlus=computed(()=>props.warehouse.code.toUpperCase()==='US-LA')
const isProviderManaged=computed(()=>['US-NY','US-LA','US-SM','DE','CA'].includes(props.warehouse.code.toUpperCase()))
const lastReadLabel=(status:string)=>({
  synced:'读取并同步成功',read_success:'读取成功，待同步',read_success_apply_failed:'读取成功，ERP 主库存同步失败',
  read_failed_last_known:'读取失败，显示历史参考',sku_unverified:'SKU 身份待核验',
}[status]||'等待确认')
const stockReferenceTooltip=(i:Item)=>{
  if(!i.last_read||i.last_read.quantity===null)return '尚未成功读取该 SKU 的海外仓库存，不能将空值视为零库存。'
  const ref=i.last_read
  return [
    '最近读取原始库存：'+ref.raw_quantity,
    '读取时间：'+(ref.read_at||'—')+' UTC',
    '来源：'+(ref.source||'—'),
    '读取后已确认发货：'+ref.adjustment_qty,
    '当前参考库存：'+ref.quantity,
    '状态：'+lastReadLabel(ref.status),
    ...(ref.error_code?['异常：'+ref.error_code]:[]),
    ...((ref.review_count??0)>0?['需人工核验的真实出库事件：'+ref.review_count]:[]),
    '只读参考；不覆盖 ERP 当前库存或 MorePlus 真实库存',
  ].join('\n')
}

const moreplusSyncForm=useForm({})
const moreplusPreviewForm=useForm({})
const syncMorePlusStock=()=>moreplusSyncForm.post(warehousePath+'/provider-stock/sync',{preserveScroll:true})
const moreplusError=computed(()=>String((moreplusSyncForm.errors as Record<string,string>).moreplus_stock||(moreplusPreviewForm.errors as Record<string,string>).moreplus_stock||''))
const moreplusPreviewHidden=ref(false)
const moreplusPreviewExpanded=ref(false)
const previewMorePlusStock=()=>{
  moreplusPreviewHidden.value=false
  moreplusPreviewExpanded.value=false
  moreplusPreviewForm.post(warehousePath+'/provider-stock/preview',{preserveScroll:true})
}
const moreplusBlockLabel=(reason:string|null)=>({
  SKU_IDENTITY_UNVERIFIED:'SKU 未验证',
  SKU_MULTIPLE_PROVIDER_IDENTITIES:'多个仓库 SKU 对应同一商品',
  ERP_REMOVED_INVENTORY_REVIEW_REQUIRED:'库存曾被移除，需人工确认',
  PROVIDER_PHYSICAL_QUANTITY_UNVERIFIED:'仓库实物数量异常或缺失',
  ERP_RESERVATION_EXCEEDS_PROVIDER_PHYSICAL:'ERP 预留超过仓库实物',
  PROVIDER_AVAILABLE_BELOW_ERP_PROJECTED_AVAILABLE:'仓库占用与 ERP 预留不一致',
  LOT_OR_AGING_RECONCILIATION_REQUIRED:'历史批次/库龄待单独对账',
}[reason||'']||'待复核')
const fifoBlockLabel=(reason:string|null)=>({
  FIFO_HISTORIC_CONSUMPTION_REQUIRES_REVIEW:'历史 FIFO 消耗需对账',
  FIFO_PROVIDER_HOLD_OR_RESERVATION_REQUIRES_REVIEW:'仓库占用/ERP 预留需对账',
  FIFO_LOT_SUM_OR_PROVENANCE_INVALID:'批次数量或入库日期需复核',
  PROVIDER_AVAILABLE_BELOW_ERP_PROJECTED_AVAILABLE:'仓库占用与 ERP 预留不一致',
  FIFO_ONLY_PHYSICAL_DECREASE_SUPPORTED:'只能核销实物短缺',
}[reason||'']||moreplusBlockLabel(reason))

const breadcrumbs=[{label:'BYL ERP',href:'/dashboard'},{label:'库存',href:'/inventory'},{label:'仓库清单',href:'/inventory/list'},props.warehouse.name]
const activeTab=ref<'overview'|'inventory'|'inbound'|'costs'|'shipping'|'exceptions'|'config'>('overview');
watch(activeTab,()=>{moreplusPreviewHidden.value=true;moreplusPreviewExpanded.value=false})
const inventoryMode=ref<'stock'|'restock'|'clearance'>('stock');const query=ref('');const statusFilter=ref<'all'|'in_stock'|'low_stock'|'out_of_stock'>('all');const clearanceQuery=ref('');const clearanceAddingProductId=ref<number|null>(null);const selectedCostMonth=ref(props.costCenter.months[0]?.month||'');const shipmentQuery=ref(props.shipmentProjection?.filters.query||'');const shipmentStatus=ref<'all'|'shipped'|'exception'|'pending'|'completed'>(props.shipmentProjection?.filters.status||'all');const shipmentPerPage=ref<20|50|100>(props.shipmentProjection?.pagination.per_page||50)
const meta=useForm({name:props.warehouse.name,code:props.warehouse.code,country_code:props.warehouse.country_code||'',address_line1:props.warehouse.address_line1||'',address_line2:props.warehouse.address_line2||'',city:props.warehouse.city||'',state_region:props.warehouse.state_region||'',postal_code:props.warehouse.postal_code||'',timezone:props.warehouse.timezone||'',type:props.warehouse.type,ownership_type:props.warehouse.ownership_type,is_domestic:props.warehouse.is_domestic,is_active:props.warehouse.is_active,priority:props.warehouse.priority,fulfillment_available_on:props.warehouse.fulfillment_available_on||'',replenishment_lead_time_days:props.warehouse.replenishment_lead_time_days,replenishment_safety_stock_days:props.warehouse.replenishment_safety_stock_days,replenishment_target_cover_days:props.warehouse.replenishment_target_cover_days})
const billing=useForm({billing_markdown:props.warehouse.billing_markdown||''});const bill=useForm<{bill:File|null}>({bill:null});const billApply=useForm({});const reconciliationApply=useForm<ReconciliationApplyForm>({expected_source_checksum:'',expected_plan_checksum:''});const regions=useForm({country_codes:(props.warehouse.service_regions||[]).join(', ')} as any);const stock=useForm({product_id:null as number|null,sku:'',quantity_on_hand:0,quantity_reserved:0,inbound_at:'',location:'',standard_qoh:null as number|null,expected_restock_qty:0});const clearance=useForm({product_ids:[] as number[]});const cost=useForm({cost_month:props.costCenter.months[0]?.month||'',category:'shipping',amount:null as number|null,currency:'',note:''})
const addVisible=ref(false);const addMode=ref<'existing'|'new'>('existing');const addInventoryForm=useForm({product_id:null as number|null,sku:'',new_sku:'',new_name:'',quantity_on_hand:0,quantity_reserved:0,inbound_at:'',location:'',standard_qoh:null as number|null,expected_restock_qty:0})
const addStockSubmitError=ref('')
const addStockSuccess=ref('')
const addStockQuantityError=computed(()=>{
  const onHand=Number(addInventoryForm.quantity_on_hand)
  const reserved=Number(addInventoryForm.quantity_reserved)
  const restock=Number(addInventoryForm.expected_restock_qty)
  if (![onHand,reserved,restock].every(Number.isSafeInteger)||[onHand,reserved,restock].some(n=>n<0))return '库存、预留和预计备货必须是非负整数。'
  if(reserved>onHand)return '预留库存不能超过当前库存。请先调整数量。'
  if(addInventoryForm.standard_qoh!==null&&(!Number.isSafeInteger(Number(addInventoryForm.standard_qoh))||Number(addInventoryForm.standard_qoh)<0))return 'Standard QoH 必须是非负整数。'
  return ''
})
const warehouseSku=(i:Item)=>i.product.provider_sku||i.product.sku
const isFactory=computed(()=>String(props.warehouse.code).toUpperCase()==='FACTORY')
const factoryStatusFilter=ref<'all'|'warning'|'normal'|'no_sales'>('all')
const factorySavingId=ref<number|null>(null)
const factorySaveError=ref('')
const factorySort=(a:Item,b:Item)=>{
  const da=a.factory_demand, db=b.factory_demand
  const rank=(v:FactoryDemand|null|undefined)=>v?.status==='warning'?0:v?.status==='normal'?1:2
  if(rank(da)!==rank(db))return rank(da)-rank(db)
  if(da?.status==='warning'&&db?.status==='warning'){
    const ratio=(da.coverage_ratio??0)-(db.coverage_ratio??0)
    if(ratio!==0)return ratio
    const shortage=db.shortage_quantity-da.shortage_quantity
    if(shortage!==0)return shortage
  }
  return a.product.sku.localeCompare(b.product.sku,'zh-CN',{numeric:true})
}
const filteredItems=computed(()=>props.warehouse.inventories
  .filter(i=>{
    const search=[i.product.sku,i.product.name,i.location||''].join(' ').toLowerCase()
    const matches=!query.value||search.includes(query.value.toLowerCase())
    return matches&&(isFactory.value?(factoryStatusFilter.value==='all'||i.factory_demand?.status===factoryStatusFilter.value):(statusFilter.value==='all'||i.stock_status===statusFilter.value))
  })
  .sort(isFactory.value?factorySort:()=>0))
const saveFactoryDemand=(item:Item,event:Event,reset=false)=>{
  const rawValue=reset?'':(event.target as HTMLInputElement).value.trim()
  const value=reset?null:rawValue===''?Number.NaN:Number(rawValue)
  if(!reset&&(value===null||!Number.isInteger(value)||value<0||value>100000000)){factorySaveError.value='两个月需求必须是 0 至 100000000 的整数';router.reload({only:['warehouse']});return}
  factorySaveError.value=''
  router.patch(warehousePath+'/stock/'+item.id+'/factory-demand',
    {manual_two_month_demand:value},
    {preserveScroll:true,onStart:()=>{factorySavingId.value=item.id},onFinish:()=>{factorySavingId.value=null},onError:(errors)=>{factorySaveError.value=String(errors.manual_two_month_demand||Object.values(errors)[0]||'保存失败');router.reload({only:['warehouse']})}})
}

type CellField='sku'|'name'|'quantity_on_hand'|'quantity_reserved'|'location'|'inbound_at'|'standard_qoh'|'expected_restock_qty'
const editingCell=ref<{id:number;field:CellField}|null>(null);const cellDraft=ref<string|number|null>(null);const cellSaving=ref(false);const inspector=ref<{field:string;item:Item}|null>(null)
const canEditCell=(field:CellField)=>props.canOperate&&!(isProviderManaged.value&&['quantity_on_hand','quantity_reserved'].includes(field))&&(!['sku','name'].includes(field)||props.canEditProducts)
const cellValue=(item:Item,field:CellField):string|number|null=>field==='sku'?item.product.sku:field==='name'?item.product.name:(item as unknown as Record<CellField,string|number|null>)[field]
const startCellEdit=(item:Item,field:CellField)=>{if(!canEditCell(field)||cellSaving.value)return;editingCell.value={id:item.id,field};cellDraft.value=cellValue(item,field);inspector.value=null}
const cancelCellEdit=()=>{if(!cellSaving.value){editingCell.value=null;cellDraft.value=null}}
const saveCell=(item:Item,field:CellField)=>{if(cellSaving.value||!editingCell.value||editingCell.value.id!==item.id||editingCell.value.field!==field)return;const original=cellValue(item,field);const value=cellDraft.value;if(String(value??'')===String(original??'')){cancelCellEdit();return}if((field==='sku'||field==='name')&&!window.confirm(field==='sku'?'修改 SKU 会影响所有仓库和外部产品关系，确认继续？':'修改产品名称会影响所有仓库和产品记录，确认继续？')){cancelCellEdit();return}cellSaving.value=true;router.patch(`${warehousePath}/stock/${item.id}/cell`,{field,value,expected_updated_at:item.updated_at,expected_product_updated_at:item.product_updated_at},{preserveScroll:true,onSuccess:()=>{editingCell.value=null;cellDraft.value=null;router.reload({only:['warehouse']})},onError:(errors)=>{const message=String((errors as Record<string,string>).value||Object.values(errors)[0]||'保存失败，原值已保留。');cancelCellEdit();alert(message)},onFinish:()=>{cellSaving.value=false}})}
const openInspector=(field:string,item:Item)=>{if(editingCell.value)return;inspector.value={field,item}}
const inspectorTitle=computed(()=>inspector.value?({quantity_available:'可用库存',stock_status:'库存状态',shipped_90d_qty:'90 天发货',replenishment:'建议补货'}[inspector.value.field]||'字段说明'):'')
const reviewItemId=ref<number|null>(null)
const reviewSku=ref('')
const reviewProductId=ref<number|null>(null)
const reviewReason=ref('')
const reviewSaving=ref(false)
const openInboundReview=(item:InboundItem)=>{reviewItemId.value=item.id;reviewSku.value='';reviewProductId.value=null;reviewReason.value=''}
const closeInboundReview=()=>{if(!reviewSaving.value)reviewItemId.value=null}
const saveInboundReview=(batch:InboundBatch,item:InboundItem)=>{
  if(reviewSaving.value||reviewItemId.value!==item.id||!reviewProductId.value||reviewReason.value.trim().length<4||!item.updated_at)return
  if(!window.confirm('确认将 '+item.quantity+' 件「'+(item.source_product_name||'未识别产品')+'」匹配至 '+reviewSku.value+'？原始运输单与数量不会修改，库存仍需单独激活。'))return
  router.patch(warehousePath+'/inbound/'+batch.id+'/items/'+item.id+'/review',{product_id:reviewProductId.value,expected_updated_at:item.updated_at,reason:reviewReason.value.trim()},{preserveScroll:true,onStart:()=>{reviewSaving.value=true},onSuccess:()=>{reviewItemId.value=null;router.reload({only:['inboundProjection']})},onError:(errors)=>{alert(String(Object.values(errors)[0]||'复核失败，请刷新后重试'))},onFinish:()=>{reviewSaving.value=false}})
}
const inboundAdvancing=ref<number|null>(null)
const inboundStatusOrder:InboundStatus[]=['preparing','factory_packing','in_transit','port_arrived','received','ready']
const inboundStatusIndex=(status:InboundStatus)=>inboundStatusOrder.indexOf(status)
const advanceInbound=(batch:InboundBatch)=>{if(!batch.next_status)return;if(batch.next_status==='ready'&&batch.activation_blocked_count>0){alert(`还有 ${batch.activation_blocked_count} 个待复核 SKU，不能激活库存。`);return}const needsConfirm=batch.next_status==='received'||batch.next_status==='ready';if(needsConfirm&&!window.confirm(batch.next_status==='ready'?'确认激活这批货的库存并进入“正常发货”？此动作会增加仓库可用库存。':'确认这批货已经实际进入仓库？'))return;router.patch(`${warehousePath}/inbound/${batch.id}/advance`,{status:batch.next_status},{preserveScroll:true,onStart:()=>{inboundAdvancing.value=batch.id},onFinish:()=>{inboundAdvancing.value=null},onError:(errors)=>{const message=errors.status||Object.values(errors)[0];if(message)alert(String(message))}})}
const restockQuery=ref('')
const restockDefinitions=[
  {key:'final' as const,label:'最终备货数量'},
  {key:'formula' as const,label:'公式应备货数'},
  {key:'manual' as const,label:'人工补充备货'},
  {key:'sku' as const,label:'SKU'},
  {key:'carryover' as const,label:'待补（未占用）'},
  {key:'label_sku' as const,label:'蓝标 SKU'},
  {key:'name' as const,label:'产品'},
  {key:'units_per_carton' as const,label:'几个/箱'},
  {key:'shipped120' as const,label:'过去4个月出货'},
  {key:'available' as const,label:'当前可用库存'},
  {key:'preparing' as const,label:'已确认备货'},
  {key:'transit' as const,label:'确定未上架'},
  {key:'uncertain' as const,label:'上架待核实'},
  {key:'unlinked' as const,label:'SCM待关联'},
  {key:'on_hand' as const,label:'当前库存'},
  {key:'reserved' as const,label:'预留库存',defaultVisible:false},
  {key:'weight' as const,label:'物流重量 KG'},
  {key:'weight_source' as const,label:'重量来源',defaultVisible:false},
]
const restockValue=(row:RestockRow,key:RestockColumnKey):string|number=>({final:row.final_restock_qty,formula:row.formula_restock_qty,manual:row.manual_restock_qty,carryover:row.carryover_available_qty??0,sku:row.sku,label_sku:row.label_sku,name:row.name,units_per_carton:row.units_per_carton??'',shipped120:row.shipped_120d_qty,available:row.quantity_available,preparing:row.confirmed_preparing_qty??0,transit:row.confirmed_transit_qty??0,uncertain:row.supply_uncertain_qty??0,unlinked:row.unlinked_scm_qty??0,on_hand:row.quantity_on_hand,reserved:row.quantity_reserved,weight:row.logistics_weight_kg===null?'':Number(row.logistics_weight_kg),weight_source:row.weight_source}[key])
const sortedRestockRows=computed(()=>{const q=restockQuery.value.trim().toLowerCase();return [...(props.restockProjection?.rows||[])].filter(row=>!row.sku?.includes('&')&&(!q||(row.sku+' '+row.name).toLowerCase().includes(q))).sort((a,b)=>b.final_restock_qty-a.final_restock_qty)})
const saveManualRestock=(row:RestockRow,event:Event)=>{const value=Math.max(0,Number((event.target as HTMLInputElement).value)||0);useForm({product_id:row.product_id,manual_restock_qty:value}).patch(`${warehousePath}/restock-supplement`,{preserveScroll:true})}
const restockConfirming=ref(false)
const confirmRestockPlan=()=>{if(!props.restockProjection?.summary.products_to_restock)return;if(!window.confirm(`确认冻结当前备货计划？将冻结 ${props.restockProjection.summary.products_to_restock} 个 SKU / ${props.restockProjection.summary.final_units} 件，用于后续 PI 和蓝标生成。此动作不会增加库存。`))return;router.post(`${warehousePath}/restock-plans/confirm`,{}, {preserveScroll:true,onStart:()=>{restockConfirming.value=true},onFinish:()=>{restockConfirming.value=false},onError:(errors)=>{const message=(errors as Record<string,string>).restock_plan||Object.values(errors)[0];if(message)alert(String(message))}})}
const blueLabelJobSubmitting=ref(false)
let blueLabelPollTimer:number|null=null
// Suspended Chrome tabs must not keep querying job status. A visible return
// refreshes the existing read-only status without changing the job workflow.
const pollBlueLabelJob=()=>{if(document.visibilityState==='hidden')return;const job=props.latestRestockLabelJob;if(!job||job.is_terminal)return;router.reload({only:['latestRestockLabelJob']})}
const onBlueLabelVisible=()=>{if(document.visibilityState==='visible')pollBlueLabelJob()}
onMounted(()=>{blueLabelPollTimer=window.setInterval(pollBlueLabelJob,2500);document.addEventListener('visibilitychange',onBlueLabelVisible)})
onBeforeUnmount(()=>{if(blueLabelPollTimer!==null)window.clearInterval(blueLabelPollTimer);document.removeEventListener('visibilitychange',onBlueLabelVisible)})
const requestBlueLabelJob=()=>{if(!props.latestRestockPlan||props.latestRestockLabelJob)return;router.post(`${warehousePath}/restock-plans/${props.latestRestockPlan.id}/blue-label-jobs`,{}, {preserveScroll:true,onStart:()=>{blueLabelJobSubmitting.value=true},onFinish:()=>{blueLabelJobSubmitting.value=false},onError:(errors)=>{const message=(errors as Record<string,string>).blue_label_job||Object.values(errors)[0];if(message)alert(String(message))}})}
const kpis=computed(()=>({skus:props.warehouse.inventories.length,onHand:props.warehouse.inventories.reduce((n,i)=>n+i.quantity_on_hand,0),available:props.warehouse.inventories.reduce((n,i)=>n+i.quantity_available,0),low:props.warehouse.inventories.filter(i=>isFactory.value?i.factory_demand?.status==='warning':i.stock_status==='low_stock').length,out:isFactory.value?0:props.warehouse.inventories.filter(i=>i.stock_status==='out_of_stock').length,noSales:props.warehouse.inventories.filter(i=>i.factory_demand?.status==='no_sales').length}))
const lastSync=computed(()=>props.warehouse.last_inventory_sync_at?new Intl.DateTimeFormat('zh-CN',{year:'numeric',month:'2-digit',day:'2-digit',hour:'2-digit',minute:'2-digit'}).format(new Date(props.warehouse.last_inventory_sync_at)):'尚未同步')
const warehouseAddress=computed(()=>[props.warehouse.address_line1,props.warehouse.address_line2,props.warehouse.city,props.warehouse.state_region,props.warehouse.postal_code,props.warehouse.country_code].filter(Boolean).join(', ')||'地址未填写')
const profileCompleteness=computed(()=>{const values=[props.warehouse.name,props.warehouse.code,props.warehouse.country_code,props.warehouse.address_line1,props.warehouse.city,props.warehouse.state_region,props.warehouse.postal_code,props.warehouse.timezone];return Math.round(values.filter(Boolean).length/values.length*100)})
const filteredClearanceCandidates=computed(()=>props.clearanceCandidates.filter(c=>!c.already_clearance&&(!clearanceQuery.value||`${c.sku} ${c.name}`.toLowerCase().includes(clearanceQuery.value.toLowerCase()))));const selectedCost=computed(()=>props.costCenter.months.find(month=>month.month===selectedCostMonth.value)||props.costCenter.months[0]||null);const money=(value:number)=>new Intl.NumberFormat('en-US',{minimumFractionDigits:2,maximumFractionDigits:2}).format(value)
const isClearanceProduct=(productId:number)=>props.clearanceCandidates.some(c=>c.product_id===productId&&c.already_clearance)
const latestCostSummary=computed(()=>props.costCenter.months[0]?.currencies||[])
const inventoryWarnings=computed(()=>isFactory.value?props.warehouse.inventories.filter(i=>i.factory_demand?.status==='warning').sort(factorySort):props.warehouse.inventories.filter(i=>i.stock_status!=='in_stock'))
const reconciliationReviews=computed(()=>props.billReconciliationDashboard?.review_queue||[])
const filteredShipments=computed(()=>props.shipmentProjection?.rows||[])
const loadShipments=(page=1)=>router.get(warehousePath,{shipment_page:page,shipment_per_page:shipmentPerPage.value,shipment_q:shipmentQuery.value.trim(),shipment_status:shipmentStatus.value},{only:['shipmentProjection','orderFields'],preserveState:true,preserveScroll:true,replace:true})
const applyShipmentFilters=()=>loadShipments(1)
const changeShipmentPerPage=()=>loadShipments(1)
const shipmentStatusLabel=(status:string)=>({pending:'待发货',shipped:'已发货',exception:'异常',completed:'已完成',cancelled:'已取消'}[status]||status)
const shipmentItemsLabel=(row:ShipmentProjectionRow)=>row.items.map(i=>`${i.sku_display||i.sku||'无SKU'} × ${i.quantity}`).join(' / ')||'—'
const shipmentCostLabel=(row:ShipmentProjectionRow)=>[row.last_mile_cost?`尾程 ${row.last_mile_cost.currency} ${row.last_mile_cost.amount}`:null,row.handling_cost?`Handling ${row.handling_cost.currency} ${row.handling_cost.amount}`:null].filter(Boolean).join(' · ')||'—'
const billPeriod=(category:string)=>{const p=props.billImportPreview?.periods?.[category];return p?(p.start===p.end?p.start:`${p.start} → ${p.end}`):'—'}
const selectBill=(files:File[])=>{bill.bill=files[0]??null;bill.clearErrors()}
const previewBill=()=>bill.post(`${warehousePath}/costs/import/preview`,{forceFormData:true,preserveScroll:true})
const applyBill=()=>billApply.post(`${warehousePath}/costs/import/apply`,{preserveScroll:true})
const previewReconciliation=(batch:BillHistory)=>useForm({}).post(`${warehousePath}/costs/reconciliation/${batch.id}/preview`,{preserveScroll:true})
const applyReconciliation=()=>{const p=props.billReconciliationPreview;if(!p)return;reconciliationApply.expected_source_checksum=p.source_checksum;reconciliationApply.expected_plan_checksum=p.plan_checksum;reconciliationApply.post(`${warehousePath}/costs/reconciliation/${p.batch_id}/apply`,{preserveScroll:true})}
const reconciliationStatus=(status:string)=>({applied:'已核销',applied_with_review:'已核销 · 有待复核',ready:'可核销',review:'待复核',error:'异常'}[status]||status)
const submitAddStock=()=>{
  addStockSubmitError.value=''
  addStockSuccess.value=''
  if(addStockQuantityError.value){addStockSubmitError.value=addStockQuantityError.value;return}
  if(addMode.value==='new'&&(!addInventoryForm.new_sku.trim()||!addInventoryForm.new_name.trim())){addStockSubmitError.value='新建产品必须填写 SKU 和产品名称。';return}
  if(addMode.value==='existing'&&!addInventoryForm.product_id){addStockSubmitError.value='请从搜索建议中选择已有 SKU。';return}
  const label=addMode.value==='new'?addInventoryForm.new_sku.trim():addInventoryForm.sku
  const payload=addMode.value==='existing'?{product_id:addInventoryForm.product_id,quantity_on_hand:addInventoryForm.quantity_on_hand,quantity_reserved:addInventoryForm.quantity_reserved,inbound_at:addInventoryForm.inbound_at||null,location:addInventoryForm.location||null,standard_qoh:addInventoryForm.standard_qoh,expected_restock_qty:addInventoryForm.expected_restock_qty}:{new_sku:addInventoryForm.new_sku.trim(),new_name:addInventoryForm.new_name.trim(),quantity_on_hand:addInventoryForm.quantity_on_hand,quantity_reserved:addInventoryForm.quantity_reserved,inbound_at:addInventoryForm.inbound_at||null,location:addInventoryForm.location||null,standard_qoh:addInventoryForm.standard_qoh,expected_restock_qty:addInventoryForm.expected_restock_qty}
  addInventoryForm.transform(()=>payload).post(warehousePath+'/stock/add',{
    preserveScroll:true,
    onSuccess:()=>{addStockSuccess.value='产品 '+label+' 已成功加入当前仓库。';addInventoryForm.reset();addInventoryForm.clearErrors();addVisible.value=false},
    onError:(errors)=>{addStockSubmitError.value=String(Object.values(errors)[0]||'保存失败，请检查库存数据后重试。')},
  })
}
const removeInventory=(item:Item)=>{if(!window.confirm('确认将 '+item.product.sku+' 从 '+props.warehouse.name+' 移出？仅移出本仓库，不删除全局产品。'))return;useForm({expected_updated_at:item.updated_at}).delete(warehousePath+'/stock/'+item.id,{preserveScroll:true,onError:errors=>alert(String((errors as Record<string,string>).inventory||Object.values(errors)[0]||'移出失败，请刷新后重试。'))})}
const saveCost=()=>cost.transform(d=>({...d,currency:String(d.currency||'').trim().toUpperCase()})).post(`${warehousePath}/costs`,{preserveScroll:true,onSuccess:()=>{cost.amount=null;cost.note='';cost.defaults()}});const removeCost=(entry:WarehouseCostEntry)=>useForm({}).delete(`${warehousePath}/costs/${entry.id}`,{preserveScroll:true});const saveMeta=()=>meta.patch(warehousePath);const saveBilling=()=>billing.patch(`${warehousePath}/billing`);const saveRegions=()=>{const codes=String(regions.country_codes||'').split(',').map(x=>x.trim().toUpperCase()).filter(Boolean);regions.transform(()=>({country_codes:codes})).patch(`${warehousePath}/regions`,{onFinish:()=>regions.defaults()})};const addStock=()=>stock.transform(d=>({product_id:d.product_id,quantity_on_hand:d.quantity_on_hand,quantity_reserved:d.quantity_reserved,inbound_at:d.inbound_at||null,location:d.location||null,standard_qoh:d.standard_qoh,expected_restock_qty:d.expected_restock_qty})).post(`${warehousePath}/stock`,{onSuccess:()=>stock.reset()});const quick=(item:Item)=>{const f=useForm({quantity_on_hand:item.quantity_on_hand,quantity_reserved:item.quantity_reserved,inbound_at:item.inbound_at||'',location:item.location||'',standard_qoh:item.standard_qoh,expected_restock_qty:item.expected_restock_qty});f.patch(`${warehousePath}/stock/${item.id}`)};const addClearance=()=>clearance.post(`${warehousePath}/clearance`,{preserveScroll:true,onSuccess:()=>clearance.reset('product_ids')});const addInventoryItemToClearance=(item:Item)=>{clearanceAddingProductId.value=item.product.id;useForm({product_ids:[item.product.id]}).post(`${warehousePath}/clearance`,{preserveScroll:true,onFinish:()=>{clearanceAddingProductId.value=null}})};const updateClearancePriority=(item:ClearanceProduct,event:Event)=>useForm({priority:Number((event.target as HTMLInputElement).value)}).patch(`${warehousePath}/clearance/${item.id}`,{preserveScroll:true});const removeClearance=(item:ClearanceProduct)=>useForm({}).delete(`${warehousePath}/clearance/${item.id}`,{preserveScroll:true})

const stockCol=(colId:string,headerName:string,width:number,read:(i:Item)=>unknown,extra:Partial<ColDef<TemplateRow>>={}):ColDef<TemplateRow>=>({colId,headerName,width,valueGetter:p=>p.data?read(p.data as unknown as Item):null,...extra})
const warehouseStockColumns=computed(()=>[
  stockCol('identity','SKU / 产品',265,i=>warehouseSku(i)+' '+i.product.name,{pinned:'left'}),
  stockCol('quantity_available','可用库存',110,i=>i.quantity_available),
  stockCol('quantity_on_hand','当前',100,i=>i.quantity_on_hand),
  stockCol('quantity_reserved','预留',100,i=>i.quantity_reserved),
  stockCol('location','库位',130,i=>i.location),
  stockCol('inbound_at','最近入库',130,i=>i.inbound_at),
  isMorePlus.value?stockCol('last_read','上次读取库存数',180,i=>i.last_read?.quantity??null,{headerTooltip:'独立于 ERP 主库存的最近一次海外仓库存读取参考值'}):stockCol('standard_qoh','Standard QoH',145,i=>i.standard_qoh),
  stockCol('expected_restock_qty','预计备货',125,i=>i.expected_restock_qty),
  ...(isFactory.value?[
    stockCol('sales_90d','近90天销量',125,i=>i.factory_demand?.sales_90d??0),
    stockCol('monthly_average','月均销量',120,i=>i.factory_demand?.monthly_average??0),
    stockCol('two_month_demand','2个月需求',205,i=>i.factory_demand?.two_month_demand??0),
    stockCol('shortage_quantity','缺口',100,i=>i.factory_demand?.shortage_quantity??0),
  ]:[]),
  stockCol('stock_status','库存状态',130,i=>isFactory.value?i.factory_demand?.status_label:i.stock_status_label),
  ...(!isFactory.value?[
    stockCol('shipped_90d_qty','90 天发货',120,i=>i.replenishment.shipped_90d_qty),
    stockCol('replenishment','建议补货',180,i=>i.replenishment.recommended_restock_qty),
  ]:[]),
  ...(props.canOperate?[stockCol('actions','操作',210,()=>null,{pinned:'right',lockPinned:true,sortable:false,filter:false})]:[]),
])
const warehouseStockGroups={'产品与仓库':['identity','location','inbound_at'],'库存':['quantity_available','quantity_on_hand','quantity_reserved','last_read','standard_qoh','stock_status'],'备货与销量':['expected_restock_qty','sales_90d','monthly_average','two_month_demand','shortage_quantity','shipped_90d_qty','replenishment'],'操作':['actions']}
const warehouseRestockColumns:ColDef<TemplateRow>[]=restockDefinitions.map(c=>({colId:c.key,headerName:c.label,width:c.key==='name'?240:c.key==='manual'?155:145,hide:c.defaultVisible===false,valueGetter:p=>p.data?restockValue(p.data as unknown as RestockRow,c.key):null,...(c.key==='final'?{sort:'desc' as const}:{}),...(c.key==='sku'?{pinned:'left' as const}:{})}))
const warehouseRestockGroups={'备货数量':['final','formula','manual','carryover','shipped120','available','preparing','transit','uncertain','unlinked','on_hand','reserved'],'商品资料':['sku','label_sku','name','units_per_carton','weight','weight_source']}

const warehouseDomainCol=<T,>(colId:string,headerName:string,width:number,read:(i:T)=>unknown,extra:Partial<ColDef<TemplateRow>>={}):ColDef<TemplateRow>=>({colId,headerName,width,valueGetter:p=>p.data?read(p.data as unknown as T):null,...extra})
type PreviewStockRow=MorePlusStockPreview['rows'][number]
type PreviewAbsentRow=NonNullable<MorePlusStockPreview['absent_rows']>[number]
type PreviewFifoRow=MorePlusFifoPreview['rows'][number]
const previewStockCol=warehouseDomainCol<PreviewStockRow>
const previewAbsentCol=warehouseDomainCol<PreviewAbsentRow>
const previewFifoCol=warehouseDomainCol<PreviewFifoRow>
const moreplusStockColumns=[
 previewStockCol('provider_sku','MorePlus SKU',160,r=>r.provider_sku),
 previewStockCol('canonical_sku','ERP SKU',160,r=>r.canonical_sku??'未匹配'),
 previewStockCol('provider_physical','仓库实物',120,r=>r.provider_physical),
 previewStockCol('provider_available','仓库可用',120,r=>r.provider_available),
 previewStockCol('local_qoh','ERP 当前',120,r=>r.local_qoh),
 previewStockCol('local_reserved','ERP 预留',120,r=>r.local_reserved),
 previewStockCol('status','结论',225,r=>r.status==='ready'?'可同步':r.status==='unchanged'?'一致':moreplusBlockLabel(r.reason)),
 previewStockCol('reason','原因代码',220,r=>r.reason,{hide:true}),
]
const moreplusAbsentColumns=[
 previewAbsentCol('sku','完整海外仓列表缺席 SKU',230,r=>r.sku),
 previewAbsentCol('local_qoh','ERP 原实物',130,r=>r.local_qoh),
 previewAbsentCol('local_reserved','ERP 预留（历史）',150,r=>r.local_reserved),
 previewAbsentCol('action','ERP 同步动作',280,()=>props.moreplusInventoryPreview?.absent_zero_eligible?'ERP 实物/可用归零，保留历史':'等待 SKU 核验'),
]
const moreplusFifoColumns=[
 previewFifoCol('provider_sku','MorePlus SKU',160,r=>r.provider_sku),
 previewFifoCol('canonical_sku','ERP SKU',160,r=>r.canonical_sku,{hide:true}),
 previewFifoCol('qoh','ERP 当前',110,r=>r.qoh),
 previewFifoCol('physical','仓库实物',110,r=>r.physical),
 previewFifoCol('delta','历史差异',110,r=>r.delta),
 previewFifoCol('lot_changes','历史日期 / 账务模拟',300,r=>r.lot_changes.map(l=>l.date+'：'+l.before+' → '+l.after).join('；')||'—'),
 previewFifoCol('aging_count','库龄历史',125,r=>r.aging_count),
 previewFifoCol('status','结论',225,r=>r.status==='ready_fifo'?'仅记录差异':fifoBlockLabel(r.reason)),
 previewFifoCol('reason','原因代码',220,r=>r.reason,{hide:true}),
]
const inboundItemCol=warehouseDomainCol<InboundItem>
const inboundItemColumns=[
 inboundItemCol('sku','SKU',180,r=>r.canonical_sku||r.source_sku||'未识别'),
 inboundItemCol('source_sku','原始 SKU',165,r=>r.source_sku,{hide:true}),
 inboundItemCol('canonical_sku','正式 SKU',165,r=>r.canonical_sku,{hide:true}),
 inboundItemCol('product','产品',240,r=>r.product_name),
 inboundItemCol('source_product_name','原始产品',230,r=>r.source_product_name,{hide:true}),
 inboundItemCol('quantity','数量',100,r=>r.quantity),
 inboundItemCol('evidence','证据',130,r=>r.evidence_type==='actual_manifest'?'实际运输单':r.evidence_type==='planned_pi'?'PI 计划':'补充证据'),
 inboundItemCol('match','匹配',110,r=>r.match_status==='matched'?'已匹配':'待复核'),
 inboundItemCol('note','备注',230,r=>r.note),
 inboundItemCol('updated_at','更新时间',190,r=>r.updated_at,{hide:true}),
 inboundItemCol('product_id','产品 ID',110,r=>r.product_id,{hide:true}),
 inboundItemCol('actions','操作',140,()=>null,{sortable:false,filter:false,lockVisible:true}),
]
const warningCol=warehouseDomainCol<Item>
const warningColumns=computed(()=>[
 warningCol('sku','SKU',170,r=>r.product.sku),
 warningCol('product','产品',240,r=>r.product.name),
 warningCol('available','可用库存',120,r=>r.quantity_available),
 ...(isFactory.value?[
  warningCol('sales_90d','近90天销量',130,r=>r.factory_demand?.sales_90d),
  warningCol('monthly_average','月均销量',120,r=>r.factory_demand?.monthly_average),
  warningCol('two_month_demand','2个月需求',130,r=>r.factory_demand?.two_month_demand),
  warningCol('shortage','缺口',110,r=>r.factory_demand?.shortage_quantity),
 ]:[warningCol('location','库位',130,r=>r.location)]),
 warningCol('status','库存状态',140,r=>isFactory.value?r.factory_demand?.status_label:r.stock_status_label),
 warningCol('on_hand','实物库存',120,r=>r.quantity_on_hand,{hide:true}),
 warningCol('reserved','预留库存',120,r=>r.quantity_reserved,{hide:true}),
])
type BillReview=ReconciliationDashboard['review_queue'][number]
const billReviewCol=warehouseDomainCol<BillReview>
const billReviewColumns=[
 billReviewCol('bill','账单',170,r=>r.invoice_number||'Batch #'+r.batch_id),
 billReviewCol('category','费用类型',140,r=>r.category),
 billReviewCol('currency','币种',95,r=>r.currency),
 billReviewCol('amount','金额',125,r=>r.amount),
 billReviewCol('tracking','Tracking',180,r=>r.tracking_number),
 billReviewCol('references','Order Ref',220,r=>r.source_order_references.join(', ')),
 billReviewCol('decision','决策',130,r=>r.decision),
 billReviewCol('reason','原因',220,r=>r.reason_code),
 billReviewCol('shipment_id','Shipment ID',130,r=>r.shipment_id),
 billReviewCol('order_id','Order ID',130,r=>r.order_id),
 billReviewCol('batch_id','批次ID',110,r=>r.batch_id,{hide:true}),
]
// Read-only review rows have no durable source row ID in the existing projection.
// Use page-local ordinal identity (no write actions or saved selection).
const billReviewRows=computed(()=>reconciliationReviews.value.map((r,index)=>({...r,review_row_id:index+1})))
const billHistoryCol=warehouseDomainCol<BillHistory>
const billHistoryColumns=computed(()=>[
 billHistoryCol('invoice','账单',180,r=>r.invoice_number||'Batch #'+r.id),
 billHistoryCol('provider','服务商',155,r=>r.provider),
 billHistoryCol('invoice_date','账单日期',145,r=>r.invoice_date),
 billHistoryCol('currency','币种',95,r=>r.currency),
 billHistoryCol('total','金额',140,r=>r.invoice_total),
 billHistoryCol('rows','证据行数',120,r=>r.total_rows),
 billHistoryCol('shipping','运费',130,r=>r.shipping_total),
 billHistoryCol('handling','出库费',130,r=>r.parcel_outbound_total),
 billHistoryCol('storage','仓储费',130,r=>r.storage_total),
 billHistoryCol('status','匹配状态',190,r=>r.supported?(r.reconciliation?reconciliationStatus(r.reconciliation.status):'按需核销'):'待接 Provider Adapter'),
 billHistoryCol('review','Review',110,r=>r.reconciliation?.shipping?(r.reconciliation.shipping.review||0)+(r.reconciliation.parcel_outbound?.review||0)+(r.reconciliation.storage?.review_count||0):null),
 billHistoryCol('excluded','Excluded',110,r=>r.reconciliation?.shipping?(r.reconciliation.shipping.excluded||0)+(r.reconciliation.parcel_outbound?.excluded||0)+(r.reconciliation.storage?.excluded_count||0):null),
 billHistoryCol('applied_at','导入时间',180,r=>r.applied_at,{hide:true}),
 ...(props.canManage?[billHistoryCol('actions','操作',165,()=>null,{sortable:false,filter:false,lockVisible:true})]:[]),
])
const costCol=warehouseDomainCol<WarehouseCostEntry>
const clearanceCol=warehouseDomainCol<ClearanceProduct>
const shipmentCol=warehouseDomainCol<ShipmentProjectionRow>
const warehouseCostColumns=computed(()=>[
 costCol('category','费用类型',175,i=>i.category_label),costCol('amount','金额',130,i=>i.amount),costCol('currency','币种',100,i=>i.currency),costCol('note','备注',230,i=>i.note),costCol('source','来源',125,i=>i.source_type==='manual'?'手工录入':'账单导入'),
 ...(props.canManage?[costCol('actions','操作',110,()=>null,{pinned:'right',lockPinned:true,sortable:false,filter:false})]:[]),
])
const warehouseClearanceColumns=computed(()=>[
 clearanceCol('sku','SKU',155,i=>i.product.sku),clearanceCol('name','商品',235,i=>i.product.name),clearanceCol('available','可用库存',175,i=>i.quantity_available),clearanceCol('priority','Gift 优先级',150,i=>i.priority),clearanceCol('status','状态',200,i=>i.status_label),
 ...(props.canOperate?[clearanceCol('actions','操作',110,()=>null,{pinned:'right',lockPinned:true,sortable:false,filter:false})]:[]),
])
const warehouseShipmentColumns=computed(()=>[
 shipmentCol('order','订单',185,i=>i.erp_order_id??i.shipment_id),shipmentCol('shipped_at','发货时间',165,i=>i.shipped_at),shipmentCol('items','SKU / 数量',240,i=>shipmentItemsLabel(i)),shipmentCol('tracking','Tracking',175,i=>i.tracking_number),shipmentCol('carrier','Carrier',150,i=>i.carrier),shipmentCol('status','状态',120,i=>shipmentStatusLabel(i.shipment_status)),shipmentCol('destination','目的国家',125,i=>orderCountryLabel(i.destination_country)),shipmentCol('cost','真实成本',165,i=>shipmentCostLabel(i)),shipmentCol('source','来源',85,()=> 'ERP'),
 ...(props.orderFields?[shipmentCol('actions','操作',110,()=>null,{pinned:'right',lockVisible:true,lockPinned:true,sortable:false,filter:false})]:[]),
])
const setShipmentGridPageSize=(size:number|'all')=>{if(size!==20&&size!==50&&size!==100)return;shipmentPerPage.value=size;loadShipments(1)}
</script>
<template>
<Head :title="`${warehouse.name} · BYL ERP`"/>
<AuthenticatedLayout :title="warehouse.name" :breadcrumbs="breadcrumbs">
<section class="warehouse-page">
<header class="warehouse-hero">
  <div><p class="eyebrow">Inventory OS · Warehouse</p><div class="title-line"><h2>{{warehouse.name}}</h2><span class="warehouse-code">{{warehouse.code}}</span><span class="state-pill" :class="warehouse.fulfillment_state">{{warehouse.fulfillment_state_label}}</span></div><p class="subtitle">{{warehouse.name_en||warehouse.code}} · {{warehouse.role_label}} · {{warehouseAddress}}</p></div>
  <div class="hero-actions page-header-actions"><Link class="button ghost" href="/inventory/list">仓库清单</Link><button v-if="(isMorePlus||caApiStockEnabled)&&canOperate" type="button" class="button primary" :disabled="moreplusSyncForm.processing||moreplusPreviewForm.processing" @click="syncMorePlusStock">{{moreplusSyncForm.processing?'正在读取并同步…':'同步仓库库存'}}</button><button v-if="isMorePlus&&canOperate" type="button" class="button ghost" :disabled="moreplusPreviewForm.processing" @click="previewMorePlusStock">仅查看差异</button><Link v-if="!isProviderManaged" class="button ghost" :href="`/inventory/sync?warehouse_id=${warehouse.id}`">导入库存</Link></div>
</header>
<nav class="warehouse-tabs" aria-label="Warehouse 360">
  <button type="button" :class="{active:activeTab==='overview'}" @click="activeTab='overview'">总览</button>
  <button type="button" :class="{active:activeTab==='inventory'}" @click="activeTab='inventory'">库存</button>
  <button type="button" :class="{active:activeTab==='inbound'}" @click="activeTab='inbound'">在途<span v-if="inboundProjection?.summary.in_transit_batches" class="tab-count">{{inboundProjection.summary.in_transit_batches}}</span></button>
  <button type="button" :class="{active:activeTab==='costs'}" @click="activeTab='costs'">成本</button>
  <button type="button" :class="{active:activeTab==='shipping'}" @click="activeTab='shipping'">发货</button>
  <button type="button" :class="{active:activeTab==='exceptions'}" @click="activeTab='exceptions'">异常<span v-if="inventoryWarnings.length+reconciliationReviews.length" class="tab-count">{{inventoryWarnings.length+reconciliationReviews.length}}</span></button>
  <button type="button" :class="{active:activeTab==='config'}" @click="activeTab='config'">配置</button>
</nav>
<div v-if="(isMorePlus||caApiStockEnabled)&&canOperate&&moreplusError" class="inventory-add-error" role="alert">{{moreplusError}}</div>
<section v-if="isMorePlus&&canOperate&&moreplusInventoryPreview&&!moreplusPreviewHidden" aria-label="MorePlus 库存同步" class="moreplus-compact-preview">
  <div class="moreplus-compact-bar" role="status" style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;padding:9px 14px;border:1px solid #dce4ea;border-radius:10px">
    <strong>仓库库存差异预览</strong>
    <span>SKU {{moreplusInventoryPreview.source_sku_count}} · 一致 {{moreplusInventoryPreview.unchanged}} · 待复核 {{moreplusInventoryPreview.blocked}} · 缺席库存 SKU {{moreplusInventoryPreview.absent_count||0}}</span>
    <span v-if="moreplusFifoPreview">FIFO 候选 {{moreplusFifoPreview.ready_fifo}} 款 / {{moreplusFifoPreview.ready_units}} 件</span>
    <button type="button" class="text-button" @click="moreplusPreviewExpanded=!moreplusPreviewExpanded">{{moreplusPreviewExpanded?'收起明细':'查看明细'}}</button>
    <button type="button" class="text-button" aria-label="关闭库存预览" @click="moreplusPreviewHidden=true;moreplusPreviewExpanded=false">关闭</button>
  </div>
  <div v-if="moreplusPreviewExpanded" class="primary-panel" style="margin-top:8px">
    <div class="section-heading"><div><strong>库存差异只读核对（不影响同步）</strong></div></div>
<div v-if="moreplusFifoPreview" class="moreplus-fifo-preview">
      <p><strong>FIFO / 库龄账务差异 · 只读</strong>：供历史分析 {{moreplusFifoPreview.ready_fifo}} 个 SKU / {{moreplusFifoPreview.ready_units}} 件；另有 {{moreplusFifoPreview.blocked}} 个须单独复核。</p>
      <small>此处仅供会计核对，严禁修改海外仓实物库存、批次或历史库龄费用。</small>
      <details v-if="moreplusFifoPreview.rows.length"><summary>查看拟调整的批次及受阻明细</summary>
        <GlobalGridTemplates v-if="orderRegistryPilotEnabled" namespace="grid.inventory.moreplus.fifo-preview.v2" title="FIFO / 库龄差异" :columns="moreplusFifoColumns" :rows="moreplusFifoPreview.rows" :required-column-ids="[]" row-identity-key="provider_sku" :default-pinned-right="0" cell-text-selection/>
        <div v-else class="table-shell" style="max-height:240px;overflow:auto"><table><thead><tr><th>MorePlus SKU</th><th>ERP 当前</th><th>仓库实物</th><th>历史差异</th><th>历史日期 / 账务模拟</th><th>库龄历史</th><th>结论</th></tr></thead>
        <tbody><tr v-for="r in moreplusFifoPreview.rows" :key="r.provider_sku"><td>{{r.provider_sku}}</td><td>{{r.qoh}}</td><td>{{r.physical}}</td><td>{{r.delta}}</td><td>{{r.lot_changes.length?r.lot_changes.map(l=>l.date+'：'+l.before+' → '+l.after).join('；'):'—'}}</td><td>{{r.aging_count}} 条保留</td><td>{{r.status==='ready_fifo'?'仅记录差异':fifoBlockLabel(r.reason)}}</td></tr></tbody></table></div>
      </details>
    </div>
    <p v-if="moreplusInventoryPreview.absent_count" class="inventory-warning">
      MorePlus 完整实物库存列表未返回 {{moreplusInventoryPreview.absent_count}} 个 ERP SKU，
      共 {{moreplusInventoryPreview.absent_qoh||0}} 件旧账。
      {{moreplusInventoryPreview.absent_zero_eligible?'下一次单向同步将这些 SKU 的 ERP 实物及可用数归零，保留财务历史。':'本次存在 SKU 身份异常，缺席 SKU 暂不归零。'}}
    </p>
    <GlobalGridTemplates v-if="orderRegistryPilotEnabled && moreplusInventoryPreview.absent_rows?.length" namespace="grid.inventory.moreplus.absent-preview.v2" title="缺席 SKU 对账" :columns="moreplusAbsentColumns" :rows="moreplusInventoryPreview.absent_rows" :required-column-ids="[]" row-identity-key="sku" :default-pinned-right="0" cell-text-selection/>
    <div v-else-if="moreplusInventoryPreview.absent_rows?.length" class="table-shell" style="max-height:190px;overflow:auto">
      <table><thead><tr><th>完整海外仓列表缺席 SKU</th><th>ERP 原实物</th><th>ERP 预留（历史）</th><th>ERP 同步动作</th></tr></thead>
      <tbody><tr v-for="row in moreplusInventoryPreview.absent_rows" :key="row.sku">
        <td>{{row.sku}}</td><td>{{row.local_qoh}}</td><td>{{row.local_reserved}}</td>
        <td>{{moreplusInventoryPreview.absent_zero_eligible?'ERP 实物/可用归零，保留历史':'等待 SKU 核验'}}</td>
      </tr></tbody></table>
    </div>
    <GlobalGridTemplates v-if="orderRegistryPilotEnabled && moreplusInventoryPreview.rows.length" namespace="grid.inventory.moreplus.stock-preview.v2" title="MorePlus 库存差异" :columns="moreplusStockColumns" :rows="moreplusInventoryPreview.rows" :required-column-ids="[]" row-identity-key="provider_sku" :default-pinned-right="0" cell-text-selection/>
    <div v-else-if="moreplusInventoryPreview.rows.length" class="table-shell" style="max-height:300px;overflow:auto">
      <table><thead><tr><th>MorePlus SKU</th><th>ERP SKU</th><th>仓库实物</th><th>仓库可用</th><th>ERP 当前</th><th>ERP 预留</th><th>结论</th></tr></thead>
      <tbody><tr v-for="r in moreplusInventoryPreview.rows" :key="r.provider_sku"><td>{{r.provider_sku}}</td><td>{{r.canonical_sku||'未匹配'}}</td><td>{{r.provider_physical??'—'}}</td><td>{{r.provider_available}}</td><td>{{r.local_qoh}}</td><td>{{r.local_reserved}}</td><td>{{r.status==='ready'?'可同步':r.status==='unchanged'?'一致':moreplusBlockLabel(r.reason)}}</td></tr></tbody></table>
    </div>
  </div>
</section>
<div v-if="activeTab==='overview'" class="kpi-grid">
  <article><span>库存 SKU</span><strong>{{kpis.skus}}</strong><small>当前仓库商品</small></article>
  <article><span>当前库存</span><strong>{{kpis.onHand}}</strong><small>仓库实物数量</small></article>
  <article><span>可用库存</span><strong>{{kpis.available}}</strong><small>{{isProviderManaged?'供应商真实可用数量':'扣除预留后'}}</small></article>
  <article><span>{{isFactory?'库存告急':'库存预警'}}</span><strong>{{kpis.low+kpis.out}}</strong><small>{{isFactory?'低于两个月需求 · '+kpis.noSales+' SKU 暂无销量':kpis.low+' 紧张 · '+kpis.out+' 无货'}}</small></article>
  <article><span>最后同步</span><strong class="sync-time">{{lastSync}}</strong><small>{{isMorePlus&&warehouse.last_provider_inventory_sync_at?'包含 MorePlus API 受控同步':'最近确认库存快照'}}</small></article>
</div>
<section v-if="activeTab==='overview'" class="overview-grid">
  <article class="overview-card"><div class="overview-card-head"><div><p class="section-kicker">INVENTORY STATUS</p><h3>库存状态</h3></div><button type="button" class="text-button" @click="activeTab='inventory'">查看库存 →</button></div><div class="overview-stat-list"><div><span>正常库存</span><strong>{{Math.max(kpis.skus-kpis.low-kpis.out-(isFactory?kpis.noSales:0),0)}}</strong></div><div><span>{{isFactory?'库存告急':'库存紧张'}}</span><strong>{{kpis.low}}</strong></div><div><span>{{isFactory?'暂无销量':'无货'}}</span><strong>{{isFactory?kpis.noSales:kpis.out}}</strong></div><div><span>清仓商品</span><strong>{{clearanceProducts.length}}</strong></div></div></article>
  <article class="overview-card"><div class="overview-card-head"><div><p class="section-kicker">LATEST COST</p><h3>最近成本</h3></div><button type="button" class="text-button" @click="activeTab='costs'">查看成本 →</button></div><template v-if="latestCostSummary.length"><div v-for="summary in latestCostSummary" :key="summary.currency" class="overview-cost-row"><strong>{{summary.currency}} {{money(summary.total)}}</strong><span>运费 {{money(summary.shipping)}} · 出库 {{money(summary.parcel_outbound)}} · 仓储 {{money(summary.storage)}}</span></div></template><div v-else class="overview-empty">暂无月度成本记录</div></article>
  <article class="overview-card overview-wide"><div class="overview-card-head"><div><p class="section-kicker">QUICK ACTIONS</p><h3>常用操作</h3></div></div><div class="quick-actions"><Link v-if="!isProviderManaged" class="button ghost" :href="`/inventory/sync?warehouse_id=${warehouse.id}`">导入 / 更新库存</Link><button type="button" class="button ghost" @click="activeTab='costs'">导入成本表</button><button type="button" class="button ghost" @click="activeTab='exceptions'">查看异常</button><button type="button" class="button ghost" @click="activeTab='config'">仓库配置</button></div></article>
</section>
<section v-if="activeTab==='inbound'" class="primary-panel inbound-panel">
  <div class="section-heading"><div><p class="section-kicker">INBOUND</p><h3>在途 / 入仓运输</h3><p>批次按“准备中 → 工厂打包 → 运输中 → 港口已到货 → 仓库已入库 → 正常发货”推进；只有最后一步“正常发货”才激活可用库存。</p></div></div>
  <template v-if="inboundProjection">
    <div class="shipment-kpis inbound-kpis">
      <article><span>进行中批次</span><strong>{{inboundProjection.summary.in_transit_batches}}</strong><small>准备 / 打包 / 运输 / 到港</small></article>
      <article><span>进行中件数</span><strong>{{inboundProjection.summary.in_transit_units}}</strong><small>尚未进入可用库存</small></article>
      <article><span>仓库已入库</span><strong>{{inboundProjection.summary.received_batches}}</strong><small>待库存激活</small></article>
      <article><span>正常发货</span><strong>{{inboundProjection.summary.ready_batches}}</strong><small>库存已激活</small></article>
    </div>
    <div v-if="inboundProjection.batches.length" class="inbound-list">
      <article v-for="batch in inboundProjection.batches" :key="batch.id" class="inbound-batch">
        <div class="inbound-batch-head">
          <div><div class="inbound-title-line"><strong>{{batch.reference}}</strong><span class="inbound-status-pill" :class="`inbound-status-${batch.status}`">{{batch.status_label}}</span></div><small>{{batch.transport_mode==='sea'?'海运':batch.transport_mode==='air'?'空运':batch.transport_mode==='express'?'快递':batch.transport_mode}}</small></div>
          <div class="inbound-meta"><span>{{batch.carton_count??'—'}} 箱</span><span>{{batch.quantity_total}} 件</span><span v-if="batch.gross_weight_kg">{{batch.gross_weight_kg}} kg</span><span v-if="batch.volume_cbm">{{batch.volume_cbm}} CBM</span></div>
        </div>
        <div class="inbound-eta"><span>ETA</span><strong>{{batch.eta_date||'待确认'}}</strong><small v-if="batch.eta_is_estimated">Estimated</small><small v-if="batch.source_filename">证据：{{batch.source_filename}}</small></div>
        <div class="inbound-lifecycle" aria-label="入库批次状态流程">
          <div v-for="(status,index) in inboundProjection.statuses" :key="status.key" class="inbound-step" :class="{done:index<inboundStatusIndex(batch.status),active:index===inboundStatusIndex(batch.status)}"><span>{{index+1}}</span><small>{{status.label}}</small></div>
        </div>
        <div class="inbound-action-row">
          <div><span>当前状态</span><strong>{{batch.status_label}}</strong><small v-if="batch.received_on">仓库入库日：{{batch.received_on}}</small><small v-if="batch.status==='received'&&batch.activation_blocked_count>0" class="inbound-warning">还有 {{batch.activation_blocked_count}} 个待复核 SKU，暂不能激活库存</small></div>
          <button v-if="canOperate&&batch.next_status" type="button" class="button primary" :disabled="inboundAdvancing===batch.id||(batch.next_status==='ready'&&batch.activation_blocked_count>0)" @click="advanceInbound(batch)">{{inboundAdvancing===batch.id?'更新中…':batch.next_status_label}}</button>
          <span v-else-if="batch.status==='ready'" class="inbound-ready-mark">✓ 已进入正常发货</span>
        </div>
        <GlobalGridTemplates v-if="orderRegistryPilotEnabled" :namespace="'grid.inventory.warehouse.inbound-items.v2.'+warehouse.code.toLowerCase()+'.'+batch.id" title="入仓明细" :rows="batch.items" :columns="inboundItemColumns" :required-column-ids="['actions']" row-identity-key="id" :default-pinned-right="1" cell-text-selection>
          <template #cell-sku="{row:record}"><template v-for="item in [record as unknown as InboundItem]" :key="item.id"><strong>{{item.canonical_sku||item.source_sku||'未识别'}}</strong><small v-if="item.source_sku&&item.source_sku!==item.canonical_sku">原始：{{item.source_sku}}</small></template></template>
          <template #cell-actions="{row:record}"><template v-for="item in [record as unknown as InboundItem]" :key="item.id"><button v-if="canOperate&&batch.status==='received'&&(item.match_status!=='matched'||!item.product_id)" type="button" class="inbound-review-trigger" @click="openInboundReview(item)">复核 SKU</button><span v-else-if="item.match_status==='matched'" class="inbound-reviewed-mark">✓ 已匹配</span></template></template>
        </GlobalGridTemplates>
        <template v-if="orderRegistryPilotEnabled"><template v-for="item in batch.items.filter(i=>i.id===reviewItemId)" :key="item.id">
            <div v-if="reviewItemId===item.id&&batch.status==='received'&&canOperate" class="inbound-review-form">
              <strong>人工匹配正式 SKU</strong>
              <small>实际运输单 {{item.quantity}} 件不变；请选择确认过的产品型号/颜色。</small>
              <InventorySkuCombobox v-model="reviewSku" v-model:product-id="reviewProductId" />
              <textarea v-model="reviewReason" maxlength="255" rows="2" placeholder="复核依据：型号/颜色、实物标签等（至少 4 字）" />
              <div class="inbound-review-actions">
                <button type="button" class="button primary" :disabled="reviewSaving||!reviewProductId||reviewReason.trim().length<4" @click="saveInboundReview(batch,item)">{{reviewSaving?'保存中…':'保存并复核'}}</button>
                <button type="button" class="button ghost" :disabled="reviewSaving" @click="closeInboundReview">取消</button>
              </div>
            </div>
        </template></template>
        <div v-else class="table-shell"><table><thead><tr><th>SKU</th><th>产品</th><th>数量</th><th>证据</th><th>匹配</th><th>备注</th><th>操作</th></tr></thead><tbody><tr v-for="item in batch.items" :key="item.id"><td><strong>{{item.canonical_sku||item.source_sku||'未识别'}}</strong><small v-if="item.source_sku&&item.source_sku!==item.canonical_sku">原始：{{item.source_sku}}</small></td><td>{{item.product_name||'—'}}</td><td>{{item.quantity}}</td><td>{{item.evidence_type==='actual_manifest'?'实际运输单':item.evidence_type==='planned_pi'?'PI 计划':'补充证据'}}</td><td><span class="source-pill" :class="{review:item.match_status!=='matched'}">{{item.match_status==='matched'?'已匹配':'待复核'}}</span></td><td>{{item.note||'—'}}</td><td class="inbound-review-cell">
            <button v-if="canOperate&&batch.status==='received'&&(item.match_status!=='matched'||!item.product_id)" type="button" class="inbound-review-trigger" @click="openInboundReview(item)">复核 SKU</button>
            <span v-else-if="item.match_status==='matched'" class="inbound-reviewed-mark">✓ 已匹配</span>
            <div v-if="reviewItemId===item.id&&batch.status==='received'&&canOperate" class="inbound-review-form">
              <strong>人工匹配正式 SKU</strong>
              <small>实际运输单 {{item.quantity}} 件不变；请选择确认过的产品型号/颜色。</small>
              <InventorySkuCombobox v-model="reviewSku" v-model:product-id="reviewProductId" />
              <textarea v-model="reviewReason" maxlength="255" rows="2" placeholder="复核依据：型号/颜色、实物标签等（至少 4 字）" />
              <div class="inbound-review-actions">
                <button type="button" class="button primary" :disabled="reviewSaving||!reviewProductId||reviewReason.trim().length<4" @click="saveInboundReview(batch,item)">{{reviewSaving?'保存中…':'保存并复核'}}</button>
                <button type="button" class="button ghost" :disabled="reviewSaving" @click="closeInboundReview">取消</button>
              </div>
            </div>
          </td></tr></tbody></table></div>
        <p v-if="batch.note" class="inbound-note">{{batch.note}}</p>
      </article>
    </div>
    <div v-else class="overview-empty">当前没有在途 / 入仓运输记录。</div>
  </template>
</section>
<section v-if="activeTab==='shipping'" class="primary-panel shipment-panel"><div class="section-heading"><div><p class="section-kicker">SHIPMENTS</p><h3>仓库发货</h3><p>这里仅展示当前仓库的真实 ERP Shipment，只读聚合；发货、审核、单号回传仍由 Logistics OS 负责。</p></div><Link class="button primary" :href="shipmentProjection?.logistics_url||'/logistics/oversea'">进入 Logistics OS →</Link></div><template v-if="shipmentProjection"><div class="shipment-kpis"><article><span>近 30 天</span><strong>{{shipmentProjection.counts.last_30d}}</strong><small>真实 Shipment</small></article><article><span>今日发货</span><strong>{{shipmentProjection.counts.today}}</strong><small>按 shipped_at</small></article><article><span>异常</span><strong>{{shipmentProjection.counts.exceptions}}</strong><small>当前仓库</small></article><article><span>累计记录</span><strong>{{shipmentProjection.counts.total}}</strong><small>ERP Shipment</small></article></div><div class="toolbar shipment-toolbar"><div class="search"><span>⌕</span><input v-model="shipmentQuery" placeholder="搜索订单号、Tracking、Carrier、国家、SKU" @keyup.enter="applyShipmentFilters"><button type="button" class="text-button" @click="applyShipmentFilters">搜索</button></div><select v-model="shipmentStatus" @change="applyShipmentFilters"><option value="all">全部状态</option><option value="shipped">已发货</option><option value="exception">异常</option><option value="pending">待发货</option><option value="completed">已完成</option></select></div><div class="table-shell"><GlobalGridTemplates :namespace="'grid.inventory.warehouse.shipping.v2.'+warehouse.code.toLowerCase()" title="仓库发货" :order-fields="orderFields" order-field-row-key="order_id" :columns="warehouseShipmentColumns" :rows="filteredShipments" row-identity-key="shipment_id" :required-column-ids="orderFields?['actions']:['order']" :default-pinned-right="0" :page="{current_page:shipmentProjection.pagination.page,last_page:shipmentProjection.pagination.last_page,per_page:shipmentProjection.pagination.per_page,total:shipmentProjection.pagination.total}" @page-change="loadShipments" @page-size-change="setShipmentGridPageSize" :field-groups="{订单:['order','items'],物流:['shipped_at','tracking','carrier','status','destination'],成本:['cost','source']}" :show-search="false" cell-text-selection>
<template #cell-order="{row:record}"><template v-for="row in [record as unknown as ShipmentProjectionRow]" :key="0"><div><Link v-if="row.order_url" class="order-link" :href="row.order_url"><strong>{{row.erp_order_id||`Order #${row.order_id}`}}</strong><small>Shipment #{{row.shipment_id}}</small></Link><template v-else><strong>Shipment #{{row.shipment_id}}</strong></template></div></template></template>
<template #cell-shipped_at="{row:record}"><template v-for="row in [record as unknown as ShipmentProjectionRow]" :key="0"><div>{{row.shipped_at?new Date(row.shipped_at).toLocaleString('zh-CN'):'—'}}</div></template></template>
<template #cell-items="{row:record}"><template v-for="row in [record as unknown as ShipmentProjectionRow]" :key="0"><div class="shipment-items">{{shipmentItemsLabel(row)}}</div></template></template>
<template #cell-tracking="{row:record}"><template v-for="row in [record as unknown as ShipmentProjectionRow]" :key="0"><div><strong>{{row.tracking_number||'—'}}</strong></div></template></template>
<template #cell-carrier="{row:record}"><template v-for="row in [record as unknown as ShipmentProjectionRow]" :key="0"><div>{{row.carrier||'—'}}<small v-if="row.service">{{row.service}}</small></div></template></template>
<template #cell-status="{row:record}"><template v-for="row in [record as unknown as ShipmentProjectionRow]" :key="0"><div><span class="shipment-status" :class="`shipment-${row.shipment_status}`">{{shipmentStatusLabel(row.shipment_status)}}</span></div></template></template>
<template #cell-destination="{row:record}"><template v-for="row in [record as unknown as ShipmentProjectionRow]" :key="0"><div>{{orderCountryLabel(row.destination_country)}}</div></template></template>
<template #cell-cost="{row:record}"><template v-for="row in [record as unknown as ShipmentProjectionRow]" :key="0"><div>{{shipmentCostLabel(row)}}</div></template></template>
<template #cell-source="{row:record}"><template v-for="row in [record as unknown as ShipmentProjectionRow]" :key="0"><div><span class="source-pill">ERP</span></div></template></template>
<template #cell-actions="{row}"><Link v-if="row.order_url" :href="String(row.order_url)">查看订单</Link><span v-else>—</span></template>
</GlobalGridTemplates></div><div class="legacy-shipment-note"><div><strong>历史仓库发货记录</strong><p>历史档案独立查询，不生成 Shipment、不改库存、不触发 Woo / 财务写入。</p><Link v-if="canBrowseLegacyArchive" class="button" :href="'/logistics/historical-archive?q='+encodeURIComponent(shipmentQuery.trim())">查询历史发货记录 →</Link></div><span>Legacy · {{shipmentProjection.legacy.status==='not_configured'?'待接入':shipmentProjection.legacy.status}}</span></div></template><div v-else class="overview-empty">Shipment Projection 暂不可用，请从 Logistics OS 查看真实发货。</div></section>
<section v-if="activeTab==='exceptions'" class="primary-panel exception-panel">
  <div v-if="restockGapEnabled" class="section-actions"><Link class="button primary" :href="`/inventory/restock-gaps?warehouse_id=${warehouse.id}`">补货断档待办 →</Link></div>
  <div class="section-heading"><div><p class="section-kicker">EXCEPTIONS</p><h3>异常与待复核</h3><p>{{isFactory?'中国工厂按近90天有效付费销量测算两个月需求；不足即库存告急，覆盖比例越低越靠前。':'只展示已有库存预警和真实账单核销 Review。'}}</p></div></div>
  <div class="exception-summary"><article><span>{{isFactory?'库存告急':'库存预警'}}</span><strong>{{inventoryWarnings.length}}</strong></article><article><span>账单 Review / Excluded</span><strong>{{reconciliationReviews.length}}</strong></article></div>
  <GlobalGridTemplates v-if="orderRegistryPilotEnabled && inventoryWarnings.length" :namespace="'grid.inventory.warehouse.warnings.v2.'+warehouse.code.toLowerCase()" title="库存预警" :rows="inventoryWarnings" :columns="warningColumns" :required-column-ids="[]" row-identity-key="id" :default-pinned-right="0" cell-text-selection/>
  <div v-else-if="inventoryWarnings.length" class="table-shell"><table><thead><tr><th>SKU / 产品</th><th>可用库存</th><template v-if="isFactory"><th>近90天销量</th><th>月均销量</th><th>2个月需求</th><th>缺口</th></template><th>库存状态</th><th v-if="!isFactory">库位</th></tr></thead><tbody>
    <tr v-for="i in inventoryWarnings" :key="i.id"><td><strong>{{i.product.sku}}</strong><small>{{i.product.name}}</small></td><td>{{i.quantity_available}}</td><template v-if="isFactory"><td>{{i.factory_demand?.sales_90d}}</td><td>{{i.factory_demand?.monthly_average}}</td><td>{{i.factory_demand?.two_month_demand}}</td><td class="demand-shortage">{{i.factory_demand?.shortage_quantity}}</td></template><td><span class="stock-badge" :class="isFactory?'stock-low_stock':'stock-'+i.stock_status">{{isFactory?i.factory_demand?.status_label:i.stock_status_label}}</span></td><td v-if="!isFactory">{{i.location||'—'}}</td></tr>
  </tbody></table></div><div v-if="!inventoryWarnings.length && !reconciliationReviews.length" class="overview-empty">当前没有库存或成本异常。</div>
</section>
<div v-if="activeTab==='inventory'" class="inventory-mode-bar"><div><strong>库存工作台</strong><span>当前库存、备货与清仓共用一个工作区</span></div><div class="segmented"><button type="button" :class="{active:inventoryMode==='stock'}" @click="inventoryMode='stock'">当前库存 <b>{{warehouse.inventories.length}}</b></button><button type="button" :class="{active:inventoryMode==='restock'}" @click="inventoryMode='restock'">备货 <b>{{restockProjection?.summary.products_to_restock||0}}</b></button><button type="button" :class="{active:inventoryMode==='clearance'}" @click="inventoryMode='clearance'">清仓 <b>{{clearanceProducts.length}}</b></button></div></div>
<section v-if="activeTab==='inventory' && inventoryMode==='restock'" class="primary-panel restock-panel">
  <div class="section-heading"><div><p class="section-kicker">RESTOCK PLAN</p><h3>备货清单</h3><p>备货建议仅供参考。自动扣减已确认备货及确定未上架数量；新品 / 历史缺货 SKU 可在“人工补充备货”中追加。</p></div><div class="section-actions"><Link v-if="canViewIndependentRestock" href="/logistics/independent-restock" class="button ghost">独立备货单</Link><button v-if="canOperate" type="button" class="button primary" :disabled="restockConfirming||!(restockProjection?.summary.products_to_restock)" @click="confirmRestockPlan">{{restockConfirming?'确认中…':'确认备货计划'}}</button></div></div>
  <div v-if="latestRestockPlan" class="restock-plan-snapshot"><div><span>最近已确认</span><strong>{{latestRestockPlan.reference}}</strong><small>{{latestRestockPlan.summary.snapshot_products}} 个 SKU · {{latestRestockPlan.summary.final_units}} 件</small></div><div><span>蓝标 SKU 覆盖</span><strong>{{latestRestockPlan.summary.label_sku_overrides}}</strong><small>与产品 SKU 不同</small></div><div><span>已知箱数</span><strong>{{latestRestockPlan.summary.cartons_known}}</strong><small v-if="latestRestockPlan.summary.products_missing_units_per_carton">{{latestRestockPlan.summary.products_missing_units_per_carton}} 个 SKU 待补“几个/箱”</small><small v-else>装箱数据完整</small></div></div>
  <div v-if="latestRestockPlan" class="restock-label-job-card">
    <div class="restock-label-job-copy">
      <span>BLUE LABEL GENERATOR</span>
      <template v-if="latestRestockLabelJob">
        <div class="restock-label-job-title"><strong>蓝标生成 · {{latestRestockLabelJob.status_label}}</strong><b :class="`job-${latestRestockLabelJob.status}`">{{latestRestockLabelJob.status_label}}</b></div>
        <p>{{latestRestockLabelJob.reference}} · {{latestRestockLabelJob.status_detail}}</p>
        <div class="blue-label-progress" :class="'progress-'+latestRestockLabelJob.status"><span :style="{width:latestRestockLabelJob.progress_percent+'%'}"></span></div>
        <small v-if="!latestRestockLabelJob.is_terminal">进度 {{latestRestockLabelJob.progress_percent}}%<template v-if="latestRestockLabelJob.expected_artifact_files"> · 已回传 {{latestRestockLabelJob.received_artifact_files}} / {{latestRestockLabelJob.expected_artifact_files}} 个文件</template><template v-if="latestRestockLabelJob.last_heartbeat_at"> · 节点心跳 {{new Date(latestRestockLabelJob.last_heartbeat_at).toLocaleTimeString('zh-CN')}}</template></small>
        <small v-if="latestRestockLabelJob.is_retry_scheduled&&latestRestockLabelJob.next_attempt_at">已尝试 {{latestRestockLabelJob.attempt_count}} 次 · {{new Date(latestRestockLabelJob.next_attempt_at).toLocaleString('zh-CN')}} 后自动重试</small>
        <small v-else-if="latestRestockLabelJob.status==='succeeded'">{{latestRestockLabelJob.artifact_count}} 个 SKU 的 BTW / PDF + PI 已归档</small>
        <small v-else-if="latestRestockLabelJob.status==='failed'">{{latestRestockLabelJob.last_error_message||'等待检查失败原因'}}</small>
      </template>
      <template v-else>
        <strong>蓝标生成</strong>
        <p>从已确认备货快照生成固定任务；不会重新计算库存，也不会让执行器猜 SKU 或数量。</p>
      </template>
    </div>
    <div class="section-actions">
      <button v-if="canOperate&&!latestRestockLabelJob" type="button" class="button primary" :disabled="blueLabelJobSubmitting" @click="requestBlueLabelJob">{{blueLabelJobSubmitting?'排队中…':'一键生成蓝标'}}</button>
      <a v-if="latestRestockLabelJob?.has_pi&&latestRestockPlan" class="button ghost" :href="warehousePath+'/restock-plans/'+latestRestockPlan.id+'/blue-label-jobs/'+latestRestockLabelJob.id+'/download/pi'">下载 PI</a>
      <a v-if="latestRestockLabelJob?.has_package&&latestRestockPlan" class="button primary" :href="warehousePath+'/restock-plans/'+latestRestockPlan.id+'/blue-label-jobs/'+latestRestockLabelJob.id+'/download/package'">下载完整包</a>
    </div>
  </div>
  <template v-if="restockProjection">
    <div class="shipment-kpis restock-kpis"><article><span>最终备货</span><strong>{{restockProjection.summary.final_units}}</strong><small>常规需求与待补取较大值</small></article><article><span>公式应备</span><strong>{{restockProjection.summary.formula_units}}</strong><small>120 天真实 Shipment</small></article><article><span>人工补充</span><strong>{{restockProjection.summary.manual_units}}</strong><small>新品 / 缺货修正</small></article><article><span>需备货 SKU</span><strong>{{restockProjection.summary.products_to_restock}}</strong><small>最终数量 &gt; 0</small></article></div>
    <p>上架待核实、SCM待关联数量仅提示，不自动抵减；请先核实，避免重复安排。</p><div class="toolbar restock-toolbar"><div class="search"><span>⌕</span><input v-model="restockQuery" placeholder="搜索 SKU / 产品名称"></div><span class="restock-rule">公式 = MAX(120天出货 − 可用库存 − 已确认备货 − 确定未上架, 0)；最终 = MAX(公式 + 人工补充, 未占用待补)</span></div>
    <GlobalGridTemplates class="restock-table" :namespace="'grid.inventory.warehouse.restock.v2.'+warehouse.code.toLowerCase()" :legacy-preference-namespaces="['grid.inventory.warehouse.restock.v1.'+warehouse.code.toLowerCase()]" title="备货清单" :columns="warehouseRestockColumns" :rows="sortedRestockRows" row-identity-key="product_id" :field-groups="warehouseRestockGroups" :required-column-ids="['final','formula','manual']" :default-pinned-right="0" :show-search="false" cell-text-selection>
  <template #cell-final="{row}"><strong class="restock-final">{{row.final_restock_qty}}</strong></template>
  <template #cell-formula="{row}"><div><strong>{{row.formula_restock_qty}}</strong><small>{{row.shipped_120d_qty}} - {{row.quantity_available}} - {{row.confirmed_preparing_qty??0}} - {{row.confirmed_transit_qty??0}}</small></div></template>
  <template #cell-manual="{row}"><input class="restock-manual-input" type="number" min="0" :value="row.manual_restock_qty" :disabled="!canOperate" @change="saveManualRestock(row as unknown as RestockRow,$event)"></template>
  <template #cell-label_sku="{row}"><div><strong>{{row.label_sku}}</strong><small v-if="row.label_sku_is_override">独立蓝标 SKU</small></div></template>
  <template #cell-units_per_carton="{row}">{{row.units_per_carton===null?'—':row.units_per_carton+' 个/箱'}}</template>
  <template #cell-weight="{row}">{{row.logistics_weight_kg===null?'—':Number(row.logistics_weight_kg).toFixed(3)+' kg'}}</template>
</GlobalGridTemplates>
  </template>
</section>
<section v-if="activeTab==='inventory' && inventoryMode==='stock'" class="primary-panel">
  <div class="section-heading"><div><p class="section-kicker">CURRENT INVENTORY</p><h3>目前仓库产品库存统计</h3><p>日常库存查看放在页面第一优先级；搜索 SKU、产品名称或库位即可快速定位。</p></div><div class="section-actions"><Link class="button ghost" href="/inventory/products">全部产品库存</Link><Link v-if="!isProviderManaged" class="button primary" :href="`/inventory/sync?warehouse_id=${warehouse.id}`">导入 / 更新库存</Link><button v-if="canOperate&&!isProviderManaged" type="button" class="button primary" @click="addVisible=!addVisible">{{addVisible?'收起':'＋新增产品'}}</button></div></div>
  <p v-if="addStockSuccess" class="inventory-add-success" role="status">{{addStockSuccess}}</p>
  <form v-if="addVisible && canOperate && !isProviderManaged" class="inventory-add-form" novalidate @submit.prevent="submitAddStock">
    <div class="add-form-heading"><div><strong>加入当前仓库</strong><small>现有 SKU 会保留现有数量；已移出本仓库的 SKU 会恢复原记录。</small></div><div class="segmented"><button type="button" :class="{active:addMode==='existing'}" @click="addMode='existing'">已有 SKU</button><button v-if="canEditProducts" type="button" :class="{active:addMode==='new'}" @click="addMode='new'">新建 SKU</button></div></div>
    <label v-if="addMode==='existing'">SKU / 产品<InventorySkuCombobox v-model="addInventoryForm.sku" v-model:product-id="addInventoryForm.product_id"/></label>
    <template v-else><label>新 SKU<input v-model="addInventoryForm.new_sku" required maxlength="128" placeholder="唯一 canonical SKU"></label><label>产品名称<input v-model="addInventoryForm.new_name" required maxlength="512"></label></template>
    <p v-if="addStockSubmitError || Object.keys(addInventoryForm.errors).length" class="inventory-add-error" role="alert">{{addStockSubmitError || Object.values(addInventoryForm.errors)[0]}}</p>
    <label>当前库存<input v-model.number="addInventoryForm.quantity_on_hand" type="number" min="0" required></label><label>预留<input v-model.number="addInventoryForm.quantity_reserved" type="number" min="0" required :aria-invalid="!!addStockQuantityError"><span v-if="addStockQuantityError" class="inventory-field-error" role="alert">{{addStockQuantityError}}</span></label><label>上架日期<input v-model="addInventoryForm.inbound_at" type="date"></label><label>仓库位置<input v-model="addInventoryForm.location" maxlength="128"></label><label>Standard QoH<input v-model.number="addInventoryForm.standard_qoh" type="number" min="0"></label><label>预计备货<input v-model.number="addInventoryForm.expected_restock_qty" type="number" min="0"></label><button class="button primary" :disabled="addInventoryForm.processing || (addMode==='existing'&&!addInventoryForm.product_id)">保存到当前仓库</button>
  </form>
  <div class="toolbar"><div class="search"><span>⌕</span><input v-model="query" placeholder="搜索 SKU、产品或库位"></div><select v-if="isFactory" v-model="factoryStatusFilter"><option value="all">全部状态</option><option value="warning">库存告急</option><option value="normal">正常</option><option value="no_sales">暂无销量</option></select><select v-else v-model="statusFilter"><option value="all">全部状态</option><option value="in_stock">库存正常</option><option value="low_stock">库存紧张</option><option value="out_of_stock">无货</option></select><span class="result-count">{{filteredItems.length}} / {{warehouse.inventories.length}} SKU</span></div>
  <p v-if="isFactory" class="factory-demand-note">近90天已付款 WooCommerce 客户订单（全仓销量）÷ 3 = 月均销量；默认2个月需求 = 向上取整(月均销量 × 2)。可手动覆盖并随时恢复自动计算。按库存覆盖比例排序。</p>
  <p v-if="factorySaveError&&isFactory" role="alert" class="import-error">{{factorySaveError}}</p>
  <GlobalGridTemplates class="inventory-table" :namespace="'grid.inventory.warehouse.stock.v2.'+warehouse.code.toLowerCase()" title="当前库存" :columns="warehouseStockColumns" :rows="filteredItems" :field-groups="warehouseStockGroups" :required-column-ids="canOperate?['identity','actions']:['identity']" :default-pinned-right="canOperate?1:0" :show-search="false" cell-text-selection>
  <template #cell-identity="{row}"><template v-for="i in [row as unknown as Item]" :key="i.id"><div class="identity-cell" :title="warehouseSku(i)+' · '+i.product.name"><div class="editable-cell" :class="{editing:editingCell?.id===i.id&&editingCell?.field==='sku'}" @click="!i.product.provider_sku && startCellEdit(i,'sku')"><template v-if="editingCell?.id===i.id&&editingCell?.field==='sku'"><input v-model="cellDraft" class="cell-editor" type="text" :disabled="cellSaving" autofocus @click.stop @keydown.enter.prevent.stop="saveCell(i,'sku')" @keydown.esc.prevent.stop="cancelCellEdit" @blur="cancelCellEdit"></template><template v-else><strong>{{warehouseSku(i)}}</strong><small v-if="i.product.provider_sku" class="identity-source">Woo: {{i.product.sku}}</small><button v-if="canEditCell('sku') && !i.product.provider_sku" class="cell-pencil" type="button" aria-label="编辑 SKU" @click.stop="startCellEdit(i,'sku')">✎</button></template></div><div class="editable-cell" :class="{editing:editingCell?.id===i.id&&editingCell?.field==='name'}" @click="startCellEdit(i,'name')"><template v-if="editingCell?.id===i.id&&editingCell?.field==='name'"><input v-model="cellDraft" class="cell-editor" type="text" :disabled="cellSaving" autofocus @click.stop @keydown.enter.prevent.stop="saveCell(i,'name')" @keydown.esc.prevent.stop="cancelCellEdit" @blur="cancelCellEdit"></template><template v-else><small>{{i.product.name}}</small><button v-if="canEditCell('name')" class="cell-pencil" type="button" aria-label="编辑产品名称" @click.stop="startCellEdit(i,'name')">✎</button></template></div></div></template></template>
  <template #cell-quantity_available="{row}"><template v-for="i in [row as unknown as Item]" :key="i.id"><div class="quantity computed-cell" :title="i.provider_stock_warning||''" tabindex="0" role="button" @click="openInspector('quantity_available',i)" @keydown.enter="openInspector('quantity_available',i)">{{i.provider_managed && i.provider_current_known===false?(i.provider_raw_available==null?'未核实':i.provider_raw_available+'（上次）'):i.quantity_available}}</div></template></template>
  <template #cell-quantity_on_hand="{row}"><template v-for="i in [row as unknown as Item]" :key="i.id"><div class="editable-cell" :class="{editing:editingCell?.id===i.id&&editingCell?.field==='quantity_on_hand'}" @click="startCellEdit(i,'quantity_on_hand')"><template v-if="editingCell?.id===i.id&&editingCell?.field==='quantity_on_hand'"><input v-model="cellDraft" class="cell-editor number" type="number" min="0" step="1" :disabled="cellSaving" autofocus @click.stop @keydown.enter.prevent.stop="saveCell(i,'quantity_on_hand')" @keydown.esc.prevent.stop="cancelCellEdit" @blur="cancelCellEdit"></template><template v-else>{{i.quantity_on_hand}}<button v-if="canEditCell('quantity_on_hand')" class="cell-pencil" type="button" aria-label="编辑当前库存" @click.stop="startCellEdit(i,'quantity_on_hand')">✎</button></template></div></template></template>
  <template #cell-quantity_reserved="{row}"><template v-for="i in [row as unknown as Item]" :key="i.id"><div class="editable-cell" :class="{editing:editingCell?.id===i.id&&editingCell?.field==='quantity_reserved'}" @click="startCellEdit(i,'quantity_reserved')"><template v-if="editingCell?.id===i.id&&editingCell?.field==='quantity_reserved'"><input v-model="cellDraft" class="cell-editor number" type="number" min="0" step="1" :disabled="cellSaving" autofocus @click.stop @keydown.enter.prevent.stop="saveCell(i,'quantity_reserved')" @keydown.esc.prevent.stop="cancelCellEdit" @blur="cancelCellEdit"></template><template v-else>{{i.quantity_reserved}}<button v-if="canEditCell('quantity_reserved')" class="cell-pencil" type="button" aria-label="编辑预留库存" @click.stop="startCellEdit(i,'quantity_reserved')">✎</button></template></div></template></template>
  <template #cell-location="{row}"><template v-for="i in [row as unknown as Item]" :key="i.id"><div class="editable-cell" :class="{editing:editingCell?.id===i.id&&editingCell?.field==='location'}" @click="startCellEdit(i,'location')"><template v-if="editingCell?.id===i.id&&editingCell?.field==='location'"><input v-model="cellDraft" class="cell-editor" type="text" maxlength="128" :disabled="cellSaving" autofocus @click.stop @keydown.enter.prevent.stop="saveCell(i,'location')" @keydown.esc.prevent.stop="cancelCellEdit" @blur="cancelCellEdit"></template><template v-else>{{i.location||'—'}}<button v-if="canEditCell('location')" class="cell-pencil" type="button" aria-label="编辑库位" @click.stop="startCellEdit(i,'location')">✎</button></template></div></template></template>
  <template #cell-inbound_at="{row}"><template v-for="i in [row as unknown as Item]" :key="i.id"><div class="editable-cell" :class="{editing:editingCell?.id===i.id&&editingCell?.field==='inbound_at'}" @click="startCellEdit(i,'inbound_at')"><template v-if="editingCell?.id===i.id&&editingCell?.field==='inbound_at'"><input v-model="cellDraft" class="cell-editor" type="date" :disabled="cellSaving" autofocus @click.stop @keydown.enter.prevent.stop="saveCell(i,'inbound_at')" @keydown.esc.prevent.stop="cancelCellEdit" @blur="cancelCellEdit"></template><template v-else>{{i.inbound_at||'—'}}<button v-if="canEditCell('inbound_at')" class="cell-pencil" type="button" aria-label="编辑最近入库日期" @click.stop="startCellEdit(i,'inbound_at')">✎</button></template></div></template></template>
  <template #cell-last_read="{row}"><template v-for="i in [row as unknown as Item]" :key="i.id"><div class="quantity computed-cell" :title="stockReferenceTooltip(i)" :aria-label="'上次读取库存数 '+(i.last_read?.quantity??'未读取')">
        <strong>{{i.last_read?.quantity??'—'}}</strong>
        <small v-if="i.last_read?.status==='read_success_apply_failed'">同步失败 · 已保留</small>
        <small v-else-if="i.last_read?.status==='read_failed_last_known'">读取失败 · 历史值</small>
        <small v-else-if="i.last_read?.status==='sku_unverified'">SKU 待核验</small>
        <small v-if="(i.last_read?.review_count??0)>0" class="inventory-field-error">待核验出库 {{i.last_read?.review_count}}</small>
      </div></template></template>
  <template #cell-standard_qoh="{row}"><template v-for="i in [row as unknown as Item]" :key="i.id"><div class="editable-cell" :class="{editing:editingCell?.id===i.id&&editingCell?.field==='standard_qoh'}" @click="startCellEdit(i,'standard_qoh')"><template v-if="editingCell?.id===i.id&&editingCell?.field==='standard_qoh'"><input v-model="cellDraft" class="cell-editor number" type="number" min="0" step="1" :disabled="cellSaving" autofocus @click.stop @keydown.enter.prevent.stop="saveCell(i,'standard_qoh')" @keydown.esc.prevent.stop="cancelCellEdit" @blur="cancelCellEdit"></template><template v-else>{{i.standard_qoh??'—'}}<button v-if="canEditCell('standard_qoh')" class="cell-pencil" type="button" aria-label="编辑标准库存" @click.stop="startCellEdit(i,'standard_qoh')">✎</button></template></div></template></template>
  <template #cell-expected_restock_qty="{row}"><template v-for="i in [row as unknown as Item]" :key="i.id"><div class="editable-cell" :class="{editing:editingCell?.id===i.id&&editingCell?.field==='expected_restock_qty'}" @click="startCellEdit(i,'expected_restock_qty')"><template v-if="editingCell?.id===i.id&&editingCell?.field==='expected_restock_qty'"><input v-model="cellDraft" class="cell-editor number" type="number" min="0" step="1" :disabled="cellSaving" autofocus @click.stop @keydown.enter.prevent.stop="saveCell(i,'expected_restock_qty')" @keydown.esc.prevent.stop="cancelCellEdit" @blur="cancelCellEdit"></template><template v-else>{{i.expected_restock_qty??'—'}}<button v-if="canEditCell('expected_restock_qty')" class="cell-pencil" type="button" aria-label="编辑预计备货" @click.stop="startCellEdit(i,'expected_restock_qty')">✎</button></template></div></template></template>
  <template #cell-sales_90d="{row}"><template v-for="i in [row as unknown as Item]" :key="i.id"><div>{{i.factory_demand?.sales_90d??0}}</div></template></template>
  <template #cell-monthly_average="{row}"><template v-for="i in [row as unknown as Item]" :key="i.id"><div>{{i.factory_demand?.monthly_average??0}}</div></template></template>
  <template #cell-two_month_demand="{row}"><template v-for="i in [row as unknown as Item]" :key="i.id"><div><div class="factory-demand-edit"><input v-if="canOperate" :key="i.id+'-'+i.factory_demand?.two_month_demand" type="number" min="0" max="100000000" step="1" :disabled="factorySavingId===i.id" :value="i.factory_demand?.two_month_demand??0" title="修改并离开输入框后保存为手工预警值" @change="saveFactoryDemand(i,$event)"><strong v-else>{{i.factory_demand?.two_month_demand??0}}</strong><small>{{i.factory_demand?.is_manual?'手动':'自动'}}</small><button v-if="canOperate&&i.factory_demand?.is_manual" class="text-button" type="button" :disabled="factorySavingId===i.id" @click="saveFactoryDemand(i,$event,true)">恢复自动</button></div></div></template></template>
  <template #cell-shortage_quantity="{row}"><template v-for="i in [row as unknown as Item]" :key="i.id"><div :class="{'demand-shortage':(i.factory_demand?.shortage_quantity??0)>0}">{{i.factory_demand?.shortage_quantity??0}}</div></template></template>
  <template #cell-stock_status="{row}"><template v-for="i in [row as unknown as Item]" :key="i.id"><div :class="{'computed-cell':!isFactory}" :tabindex="isFactory?-1:0" @click="!isFactory&&openInspector('stock_status',i)" @keydown.enter="!isFactory&&openInspector('stock_status',i)"><span class="stock-badge" :class="isFactory?(i.factory_demand?.status==='warning'?'stock-low_stock':i.factory_demand?.status==='no_sales'?'stock-no-sales':'stock-in_stock'):'stock-'+i.stock_status">{{isFactory?(i.factory_demand?.status_label??'—'):[i.stock_status_label,i.provider_stock_warning].filter(Boolean).join(' · ')}}</span></div></template></template>
  <template #cell-shipped_90d_qty="{row}"><template v-for="i in [row as unknown as Item]" :key="i.id"><div class="computed-cell" tabindex="0" role="button" @click="openInspector('shipped_90d_qty',i)" @keydown.enter="openInspector('shipped_90d_qty',i)">{{i.replenishment.shipped_90d_qty}}</div></template></template>
  <template #cell-replenishment="{row}"><template v-for="i in [row as unknown as Item]" :key="i.id"><div class="computed-cell" tabindex="0" role="button" @click="openInspector('replenishment',i)" @keydown.enter="openInspector('replenishment',i)">{{i.replenishment.recommended_restock_qty===null?i.replenishment.policy_label:`${i.replenishment.policy_label} · ${i.replenishment.recommended_restock_qty}`}}</div></template></template>
  <template #cell-actions="{row}"><template v-for="i in [row as unknown as Item]" :key="i.id"><div class="row-actions"><button v-if="!isClearanceProduct(i.product.id)" class="text-button" :disabled="clearanceAddingProductId===i.product.id" @click="addInventoryItemToClearance(i)">{{clearanceAddingProductId===i.product.id?'加入中…':'加入清仓'}}</button><span v-else class="clearance-row-state">已在清仓</span><button v-if="!isProviderManaged" type="button" class="text-button danger" @click="removeInventory(i)">移出本仓</button></div></template></template>
</GlobalGridTemplates>
  <div v-if="inspector" class="cell-inspector"><div><strong>{{inspectorTitle}}</strong><span>{{inspector.item.product.sku}} · {{inspector.item.product.name}}</span></div><p v-if="inspector.field==='quantity_available'||inspector.field==='stock_status'">{{inspector.item.provider_managed?'海外仓库存由供应商提供，ERP 不预留、不扣减；未核实仅提示。'+(inspector.item.provider_stock_synced_at?' 最近同步：'+inspector.item.provider_stock_synced_at:'')+(inspector.item.provider_stock_warning?' · '+inspector.item.provider_stock_warning:''):'可用库存由当前库存 − 预留库存实时计算；不能直接覆盖。'}}</p><p v-else-if="inspector.field==='shipped_90d_qty'">90 天发货数来自真实 Shipment evidence 的只读投影；历史发货不能在库存单元格中伪造或改写。</p><p v-else>建议补货由仓库补货规则、真实发货与人工补充备货共同计算；请点击“配置”维护规则，或在备货清单中编辑人工补充。</p><button v-if="inspector.field==='shipped_90d_qty'" class="text-button" type="button" @click="activeTab='shipping'">查看真实发货证据</button><button v-else-if="inspector.field==='replenishment'" class="text-button" type="button" @click="activeTab='config'">查看补货配置</button><button class="text-button" type="button" @click="inspector=null">关闭</button></div>
</section>
<section v-if="activeTab==='costs'" class="primary-panel cost-center-panel">
  <div v-if="billingManagerCore" class="bill-onboarding-note">月度原件统一管理；历史费用只供核对，账本调整需独立授权。 <a v-if="billingManagerEntry" href="/accounting/billing-manager">账单管理中心</a></div>
  <HistoricalBillReview v-if="!billingManagerCore && canReviewHistoricalBills && ['US-NY','US-LA','DE','FACTORY'].includes(warehouse.code)" :warehouse-path="warehousePath" :warehouse-code="warehouse.code" auto-load />
  <DomesticMonthlyFreight v-if="!billingManagerCore && warehouse.code==='FACTORY'" :warehouse-path="warehousePath" :warehouse-name="warehouse.name" :bills="domesticMonthlyBills" :preview="billReconciliationPreview" :can-manage="canManage" :can-review="!!canReviewHistoricalBills"/>
  <details v-if="warehouse.code==='FACTORY'" class="domestic-other-cost"><summary>其他仓库费用</summary>
    <div class="month-tabs"><button v-for="month in costCenter.months" :key="month.month" type="button" :class="{active:selectedCostMonth===month.month}" @click="selectedCostMonth=month.month">{{month.label}}</button></div>
    <div v-if="selectedCost" class="table-shell"><table><thead><tr><th>费用</th><th>金额</th><th>备注</th><th>操作</th></tr></thead><tbody><tr v-for="entry in selectedCost.entries" :key="entry.id"><td>{{entry.category_label}}</td><td>{{entry.currency}} {{money(entry.amount)}}</td><td>{{entry.note||'—'}}</td><td><button v-if="canManage&&entry.source_type==='manual'" class="text-button danger" type="button" @click="removeCost(entry)">删除</button></td></tr></tbody></table></div>
    <form v-if="canManage && (!billingManagerCore || billingManagerEntry && costCenter.months.length)" class="cost-entry-form" @submit.prevent="saveCost"><label>费用月份<input v-model="cost.cost_month" type="month" required></label><label>费用类型<select v-model="cost.category"><option value="shipping">运费</option><option value="parcel_outbound">出库处理</option><option value="storage">仓储费</option><option value="other">其他</option></select></label><label>金额<input v-model.number="cost.amount" type="number" step="0.01" required></label><label>币种<input v-model="cost.currency" maxlength="3" required></label><label class="cost-note">备注<input v-model="cost.note" maxlength="255"></label><button class="button primary" :disabled="cost.processing">记录费用</button></form>
  </details>
  <template v-else>
  <div class="section-heading"><div><p class="section-kicker">WAREHOUSE COSTS</p><h3>最近 3 个月仓库费用</h3><p>仓库费用按真实发生月份汇总；支持手工记录与真实仓库账单导入，导入证据不可通过手工入口删除。</p></div></div>
  <div class="month-tabs"><button v-for="month in costCenter.months" :key="month.month" type="button" :class="{active:selectedCostMonth===month.month}" @click="selectedCostMonth=month.month">{{month.label}}</button></div>
  <template v-if="selectedCost">
    <div v-if="selectedCost.currencies.length" class="cost-currency-list">
      <div v-for="summary in selectedCost.currencies" :key="summary.currency" class="cost-currency-block">
        <div class="cost-currency-title"><strong>{{summary.currency}}</strong><span v-if="summary.other">Other {{money(summary.other)}}</span></div>
        <div class="cost-kpis"><article><span>Total</span><strong>{{money(summary.total)}}</strong></article><article><span>Shipping / 运费</span><strong>{{money(summary.shipping)}}</strong></article><article><span>Parcel Outbound / 出库处理</span><strong>{{money(summary.parcel_outbound)}}</strong></article><article><span>Storage / 仓储费</span><strong>{{money(summary.storage)}}</strong></article></div>
      </div>
    </div>
    <div v-else class="cost-empty">{{selectedCost.label}} 暂无仓库费用记录</div>
    <div v-if="selectedCost.entries.length" class="table-shell cost-table"><GlobalGridTemplates :namespace="'grid.inventory.warehouse.cost.v2.'+warehouse.code.toLowerCase()" title="费用明细" :columns="warehouseCostColumns" :rows="selectedCost.entries" :required-column-ids="canManage?['category','actions']:['category']" :default-pinned-right="canManage?1:0" :field-groups="{费用:['category','amount','currency','note','source'],操作:['actions']}" :show-search="false" cell-text-selection>
<template #cell-category="{row:record}"><template v-for="entry in [record as unknown as WarehouseCostEntry]" :key="0"><div>{{entry.category_label}}</div></template></template>
<template #cell-amount="{row:record}"><template v-for="entry in [record as unknown as WarehouseCostEntry]" :key="0"><div class="quantity">{{money(entry.amount)}}</div></template></template>
<template #cell-currency="{row:record}"><template v-for="entry in [record as unknown as WarehouseCostEntry]" :key="0"><div>{{entry.currency}}</div></template></template>
<template #cell-note="{row:record}"><template v-for="entry in [record as unknown as WarehouseCostEntry]" :key="0"><div>{{entry.note||'—'}}</div></template></template>
<template #cell-source="{row:record}"><template v-for="entry in [record as unknown as WarehouseCostEntry]" :key="0"><div>{{entry.source_type==='manual'?'手工录入':'账单导入'}}</div></template></template>
<template #cell-actions="{row:record}"><template v-for="entry in [record as unknown as WarehouseCostEntry]" :key="0"><div><button v-if="entry.source_type==='manual'" type="button" class="text-button danger" @click="removeCost(entry)">删除</button><span v-else>—</span></div></template></template>
</GlobalGridTemplates></div>
  </template>
  <WarehouseBillBatchImport v-if="!billingManagerCore && canManage && ['US-NY','US-LA','DE','FACTORY'].includes(warehouse.code)" :warehouse-path="warehousePath" :warehouse-code="warehouse.code" />
  <details v-if="!billingManagerCore && canManage && warehouse.bill_import" class="cost-import-panel">
    <summary><div><strong>导入 {{warehouse.bill_import?.label}} 仓库账单</strong><small>一次性操作 · {{warehouse.bill_import?.format_label}} → 预览 → 确认导入</small></div><span>展开</span></summary>
    <div class="cost-import-body">
      <form class="bill-upload" @submit.prevent="previewBill"><div><span>{{warehouse.bill_import?.label}} {{warehouse.bill_import?.format_label}}</span><FileDropInput :files="bill.bill?[bill.bill]:[]" :accept="warehouse.bill_import?.accept" :disabled="bill.processing" @select="selectBill"/></div><button class="button ghost" :disabled="!bill.bill||bill.processing">生成预览</button></form>
      <p v-if="bill.errors.bill" class="import-error">{{bill.errors.bill}}</p>
      <div v-if="billImportPreview" class="bill-preview">
        <div class="bill-preview-head"><div><span>Invoice</span><strong>{{billImportPreview.invoice_number||billImportPreview.original_filename}}</strong><small>{{billImportPreview.invoice_date||'—'}} · {{billImportPreview.currency}}</small></div><div><span>账单总额</span><strong>{{billImportPreview.invoice_total}}</strong><small>{{billImportPreview.counts.total}} 条费用证据</small></div></div>
        <div class="bill-preview-grid"><article><span>Shipping</span><strong>{{billImportPreview.shipping_total}}</strong><small>{{billImportPreview.counts.shipping}} 笔 · {{billPeriod('shipping')}}</small></article><article><span>Parcel Outbound</span><strong>{{billImportPreview.parcel_outbound_total}}</strong><small>{{billImportPreview.counts.parcel_outbound}} 笔 · {{billPeriod('parcel_outbound')}}</small></article><article><span>Storage</span><strong>{{billImportPreview.storage_total}}</strong><small>{{billImportPreview.counts.storage}} 笔 · {{billPeriod('storage')}}</small></article></div>
        <div class="bill-monthly"><span v-for="month in billImportPreview.monthly" :key="month.month"><b>{{month.month}}</b> {{month.total}} {{billImportPreview.currency}}</span></div>
        <div class="import-actions"><span v-if="billImportPreview.already_applied" class="import-applied">该源文件已导入</span><button v-else class="button primary" type="button" :disabled="billApply.processing" @click="applyBill">确认导入账单</button></div>
      </div>
    </div>
  </details>
  <div v-if="warehouse.is_fulfillment_warehouse && warehouse.bill_import_onboarding" class="bill-onboarding" :class="warehouse.bill_import_onboarding.status">
    <div><span>Warehouse Bill Provider</span><strong>{{warehouse.bill_import_onboarding.status==='active'?'Active · 已接入':'Awaiting bill sample · 待接入'}}</strong><small>{{warehouse.bill_import_onboarding.label}} · {{warehouse.bill_import_onboarding.format_label}}</small></div>
    <div class="bill-onboarding-note"><b>{{warehouse.bill_import_onboarding.provider?`Provider: ${warehouse.bill_import_onboarding.provider}`:'Provider: 待真实样本确认'}}</b><p>{{warehouse.bill_import_onboarding.note}}</p></div>
  </div>
  <details v-if="billReconciliationHistory.length" class="reconciliation-panel">
    <summary>账单历史与技术核对</summary>
    <div class="reconciliation-head"><div><strong>真实物流成本核销</strong><small>Warehouse Bill → Shipment → Order → Accounting；只接受确定匹配，Review / Excluded 不会被猜测写入。</small></div><span>{{billReconciliationHistory.length}} 个最近账单批次</span></div>
    <div v-if="billReconciliationDashboard" class="reconciliation-dashboard">
      <div class="cost-kpis"><article><span>账单批次</span><strong>{{billReconciliationDashboard.totals.batches}}</strong><small>{{billReconciliationDashboard.totals.rows}} 条真实费用证据</small></article><article><span>Shipment 匹配</span><strong>{{billReconciliationDashboard.mode==='lightweight'?'按需':billReconciliationDashboard.totals.matched_shipments}}</strong><small>{{billReconciliationDashboard.mode==='lightweight'?'点击具体账单后计算':billReconciliationDashboard.totals.matched_orders+' 个真实订单'}}</small></article><article><span>核销状态</span><strong>{{billReconciliationDashboard.mode==='lightweight'?'按需':billReconciliationDashboard.totals.ready+' / '+billReconciliationDashboard.totals.review}}</strong><small>{{billReconciliationDashboard.mode==='lightweight'?'首屏不重复跑 Shipment reconciliation':billReconciliationDashboard.totals.excluded+' Excluded'}}</small></article><article><span>Accounting Delta</span><strong>{{billReconciliationDashboard.accounting_delta.enabled?'AUTO':'DRY'}}</strong><small>{{billReconciliationDashboard.accounting_delta.gate}} · {{billReconciliationDashboard.accounting_delta.candidate_count||0}} candidates</small></article></div>
      <div v-if="billReconciliationDashboard.months.length" class="bill-monthly"><span v-for="month in billReconciliationDashboard.months" :key="month.month"><b>{{month.month}}</b> {{Object.entries(month.currencies).map(([c,a])=>`${c} ${a}`).join(' · ')}} · {{month.status==='on_demand'?'账单已导入 · 核销按需计算':reconciliationStatus(month.status)}}</span></div>
      <details v-if="billReconciliationDashboard.review_queue.length" class="cost-import-panel"><summary><div><strong>Review / Excluded 队列</strong><small>{{billReconciliationDashboard.review_queue.length}} 条需要人工确认或明确排除的物流费用</small></div><span>展开</span></summary><GlobalGridTemplates v-if="orderRegistryPilotEnabled" :namespace="'grid.inventory.warehouse.bill-review.v2.'+warehouse.code.toLowerCase()" title="Review / Excluded" :rows="billReviewRows" :columns="billReviewColumns" row-identity-key="review_row_id" :required-column-ids="[]" :default-pinned-right="0" cell-text-selection/><div v-else class="table-shell"><table><thead><tr><th>账单</th><th>费用</th><th>Tracking / Order Ref</th><th>决策</th><th>原因</th><th>目标</th></tr></thead><tbody><tr v-for="row in billReconciliationDashboard.review_queue" :key="`${row.batch_id}-${row.category}-${row.tracking_number||row.source_order_references.join('-')}`"><td>{{row.invoice_number||`Batch #${row.batch_id}`}}</td><td>{{row.category}} · {{row.currency}} {{row.amount}}</td><td>{{row.tracking_number||row.source_order_references.join(', ')||'—'}}</td><td>{{row.decision}}</td><td>{{row.reason_code||'—'}}</td><td>Shipment {{row.shipment_id||'—'}} · Order {{row.order_id||'—'}}</td></tr></tbody></table></div></details>
    </div>
    <p v-if="reconciliationApply.errors.reconciliation" class="import-error">{{reconciliationApply.errors.reconciliation}}</p>
    <div v-if="billReconciliationPreview" class="reconciliation-preview">
      <div><span>Batch #{{billReconciliationPreview.batch_id}}</span><strong>核销预览已锁定</strong><small>确认时会重新计算 source + plan；任何漂移立即 fail-close。</small></div>
      <small v-if="['tianyun-de','domestic-b007'].includes(billReconciliationPreview.provider||'')">只写入已有运单的实际费用证据，不自动批量入账；Accounting 核算在 R6 单独审核。</small><small v-if="billReconciliationPreview.apply_enabled===false">正式核销授权未开启；可继续预览。</small>
      <div class="reconciliation-counts"><span>Shipping <b>{{billReconciliationPreview.shipping.ready}}</b> ready / <em>{{billReconciliationPreview.shipping.review}}</em> review / {{billReconciliationPreview.shipping.excluded}} excluded</span><span>Handling <b>{{billReconciliationPreview.parcel_outbound.ready}}</b> ready / <em>{{billReconciliationPreview.parcel_outbound.review}}</em> review / {{billReconciliationPreview.parcel_outbound.excluded}} excluded</span><span v-if="billReconciliationPreview.other?.review">其他费用 <em>{{billReconciliationPreview.other.review}}</em> 待核对</span><span>Storage <b>{{billReconciliationPreview.storage.ready_count}}</b> ready / <em>{{billReconciliationPreview.storage.review_count}}</em> review / {{billReconciliationPreview.storage.excluded_count}} excluded</span></div>
      <button v-if="!billingManagerCore && canManage" class="button primary" type="button"  :disabled="reconciliationApply.processing||billReconciliationPreview.apply_enabled===false" @click="applyReconciliation">确认核销真实物流成本</button>
    </div>
    <GlobalGridTemplates v-if="orderRegistryPilotEnabled" :namespace="'grid.inventory.warehouse.bill-history.v2.'+warehouse.code.toLowerCase()" title="账单历史" :rows="billReconciliationHistory" :columns="billHistoryColumns" row-identity-key="id" :required-column-ids="canManage?['actions']:[]" :default-pinned-right="canManage?1:0" cell-text-selection>
      <template #cell-actions="{row:record}"><template v-for="batch in [record as unknown as BillHistory]" :key="batch.id"><button v-if="!billingManagerCore && canManage && batch.supported" type="button" class="text-button" @click="previewReconciliation(batch)">计算核销预览</button><span v-else>—</span></template></template>
    </GlobalGridTemplates>
    <div v-else class="table-shell"><table class="reconciliation-table"><thead><tr><th>账单</th><th>金额</th><th>费用明细</th><th>匹配状态</th><th>Review / Excluded</th><th v-if="canManage">操作</th></tr></thead><tbody>
      <tr v-for="batch in billReconciliationHistory" :key="batch.id"><td><strong>{{batch.invoice_number||`Batch #${batch.id}`}}</strong><small>{{batch.provider}} · {{batch.invoice_date||'—'}}</small></td><td><strong>{{batch.currency}} {{batch.invoice_total}}</strong><small>{{batch.total_rows}} 条账单证据</small></td><td><small>Shipping {{batch.shipping_total}} · Handling {{batch.parcel_outbound_total}} · Storage {{batch.storage_total}}</small></td><td><span class="reconciliation-status" :class="batch.reconciliation?.status||'on-demand'">{{batch.supported?(batch.reconciliation?reconciliationStatus(batch.reconciliation.status):'按需核销'):'待接 Provider Adapter'}}</span></td><td><template v-if="batch.reconciliation?.shipping"><strong class="review-number">{{(batch.reconciliation.shipping.review||0)+(batch.reconciliation.parcel_outbound?.review||0)+(batch.reconciliation.storage?.review_count||0)}}</strong><small>Review · {{(batch.reconciliation.shipping.excluded||0)+(batch.reconciliation.parcel_outbound?.excluded||0)+(batch.reconciliation.storage?.excluded_count||0)}} Excluded</small></template><span v-else>点击预览后计算</span></td><td v-if="canManage"><button v-if="batch.supported" type="button" class="text-button" @click="previewReconciliation(batch)">计算核销预览</button><span v-else>—</span></td></tr>
    </tbody></table></div>
  </details>
  <form v-if="canManage && (!billingManagerCore || billingManagerEntry && costCenter.months.length)" class="cost-entry-form" @submit.prevent="saveCost"><label>费用月份<input v-model="cost.cost_month" type="month" required></label><label>费用类型<select v-model="cost.category"><option value="shipping">Shipping / 运费</option><option value="parcel_outbound">Parcel Outbound / 出库处理</option><option value="storage">Storage / 仓储费</option><option value="other">Other / 其他</option></select></label><label>金额<input v-model.number="cost.amount" type="number" step="0.01" required></label><label>币种<input v-model="cost.currency" maxlength="3" placeholder="USD" required></label><label class="cost-note">备注<input v-model="cost.note" maxlength="255" placeholder="例如：2026-09 月度仓储费"></label><button class="button primary" :disabled="cost.processing">记录费用</button></form>
</template>
</section>
<details v-if="activeTab==='config'" class="secondary-panel">
  <summary><div><p class="section-kicker">SHIPPING RULES</p><strong>仓库运费规则</strong><small>{{billing.billing_markdown?'已配置规则 · 展开查看或编辑':'尚未配置 · 展开后录入真实规则'}}</small></div><span>展开</span></summary>
  <div class="details-body config-body"><div class="config-intro"><div><b>运费与计费规则</b><p>这里只维护仓库提供的真实计费规则；P3/P4 的账单费用不会写在这里。</p></div><span class="config-status" :class="{complete:!!billing.billing_markdown}">{{billing.billing_markdown?'已配置':'待配置'}}</span></div><pre class="markdown">{{billing.billing_markdown||'暂无运费规则。可在下方粘贴仓库提供的 Markdown 规则。'}}</pre><form v-if="canManage" class="config-editor" @submit.prevent="saveBilling"><label>编辑规则<textarea v-model="billing.billing_markdown" rows="10" placeholder="粘贴或编辑 Markdown 计费规则"></textarea></label><div class="form-actions"><button class="button primary" :disabled="billing.processing">保存运费规则</button></div></form></div>
</details>
<details v-if="activeTab==='config'" class="secondary-panel">
  <summary><div><p class="section-kicker">WAREHOUSE PROFILE</p><strong>仓库资料</strong><small>{{warehouse.name}} · {{warehouse.city||warehouse.country_code||'地址待补充'}} · 资料完整度 {{profileCompleteness}}%</small></div><span>展开</span></summary>
  <div class="details-body profile-body"><div class="profile-summary"><div><span>仓库代码</span><strong>{{warehouse.code}}</strong></div><div><span>真实地址</span><strong>{{warehouseAddress}}</strong></div><div><span>服务范围</span><strong>{{(warehouse.service_regions||[]).join(', ')||'未配置'}}</strong></div><div><span>运营状态</span><strong>{{warehouse.is_active?'启用':'停用'}} · {{warehouse.ownership_type==='owned'?'自有仓':'外部仓'}}</strong></div></div><form v-if="canManage" class="profile-form" @submit.prevent="saveMeta">
  <fieldset><legend>基础信息</legend><p class="fieldset-note">保留 Warehouse Master 的完整基础字段，不因新版页面精简而删除配置能力。</p><div class="profile-grid"><label>仓库名称<input v-model="meta.name"></label><label>仓库代码<input v-model="meta.code"></label><label>国家 / 地区<CountrySelect v-model="meta.country_code" /></label><label>时区<input v-model="meta.timezone" placeholder="America/Los_Angeles"></label></div></fieldset>
  <fieldset><legend>真实地址</legend><p class="fieldset-note">真实地址未知时留空，不填写猜测值。</p><div class="profile-grid"><label class="wide">地址 1<input v-model="meta.address_line1"></label><label class="wide">地址 2<input v-model="meta.address_line2"></label><label>城市<input v-model="meta.city"></label><label>州 / 省<input v-model="meta.state_region"></label><label>邮编<input v-model="meta.postal_code"></label></div></fieldset>
  <fieldset><legend>运营参数</legend><div class="profile-grid"><label>仓库归属<select v-model="meta.ownership_type"><option value="owned">自有仓</option><option value="external">外部仓</option></select></label><label>国内发货仓<select v-model="meta.is_domestic"><option :value="true">是</option><option :value="false">否</option></select></label><label>优先级<input v-model.number="meta.priority" type="number" min="0"></label><label>状态<select v-model="meta.is_active"><option :value="true">启用</option><option :value="false">停用</option></select></label><label>预计可发货日期<input v-model="meta.fulfillment_available_on" type="date"><small>日期未到前禁止自动分仓；日期到后仍需 Full Snapshot。</small></label></div></fieldset>
  <fieldset><legend>补货参数</legend><p class="fieldset-note">补货周期 + 安全库存决定补货点；目标覆盖决定建议补货后的目标库存。</p><div class="profile-grid"><label>补货周期（天）<input v-model.number="meta.replenishment_lead_time_days" type="number" min="0" max="365" placeholder="未配置"></label><label>安全库存（天）<input v-model.number="meta.replenishment_safety_stock_days" type="number" min="0" max="365" placeholder="未配置"></label><label>目标覆盖（天）<input v-model.number="meta.replenishment_target_cover_days" type="number" min="0" max="365" placeholder="未配置"></label></div></fieldset>
  <div class="form-actions"><button class="button primary" :disabled="meta.processing">保存全部仓库资料</button></div></form><p v-else class="readonly-profile">{{warehouseAddress}}</p>
  <div class="region-block"><div><h4>服务国家 / 地区</h4><p>完整保留原服务范围配置；仅记录仓库确认可服务的国家，不根据订单或历史数据猜测。</p></div><form v-if="canManage" class="inline-form" @submit.prevent="saveRegions"><input v-model="regions.country_codes" placeholder="US, CA, DE"><button class="button ghost" :disabled="regions.processing">保存服务范围</button></form><p v-else>{{(warehouse.service_regions||[]).join(', ')||'未配置'}}</p></div></div>
</details>

<details v-if="activeTab==='config' && canOperate && !isProviderManaged" class="secondary-panel"><summary><div><p class="section-kicker">MANUAL STOCK</p><strong>手工增加 / 更新产品库存</strong><small>保留原有人工库存能力，日常无需展开。</small></div><span>展开</span></summary><form class="details-body stock-grid" @submit.prevent="addStock"><label>SKU / 产品<InventorySkuCombobox v-model="stock.sku" v-model:product-id="stock.product_id"/></label><label>当前库存<input v-model.number="stock.quantity_on_hand" type="number" min="0"></label><label>预留<input v-model.number="stock.quantity_reserved" type="number" min="0"></label><label>上架时间<input v-model="stock.inbound_at" type="date"></label><label>Location<input v-model="stock.location"></label><label>Standard QoH<input v-model.number="stock.standard_qoh" type="number" min="0"></label><label>预计备货<input v-model.number="stock.expected_restock_qty" type="number" min="0"></label><button class="button primary" :disabled="!stock.product_id">保存库存</button></form></details>
<section v-if="activeTab==='inventory' && inventoryMode==='clearance'" class="clearance-section"><div class="secondary-content"><div class="clearance-heading"><div><h3>清仓 / Gift 库</h3><p>加入清仓后自动成为本仓 Gift 候选；实际是否可选始终读取实时可用库存。</p></div></div><form v-if="canOperate" class="clearance-add" @submit.prevent="addClearance"><div class="clearance-picker"><input v-model="clearanceQuery" placeholder="搜索本仓库存 SKU / 商品"><div class="candidate-list"><label v-for="candidate in filteredClearanceCandidates" :key="candidate.product_id"><input v-model="clearance.product_ids" type="checkbox" :value="candidate.product_id"><strong>{{candidate.sku}}</strong><span>{{candidate.name}}</span><small>可用 {{candidate.quantity_available}}</small></label></div></div><button class="button primary" :disabled="!clearance.product_ids.length||clearance.processing">加入清仓商品</button></form><div class="table-shell"><GlobalGridTemplates :namespace="'grid.inventory.warehouse.clearance.v2.'+warehouse.code.toLowerCase()" title="清仓 / Gift 库" :columns="warehouseClearanceColumns" :rows="clearanceProducts" :required-column-ids="canOperate?['sku','actions']:['sku']" :default-pinned-right="canOperate?1:0" :field-groups="{商品:['sku','name'],库存:['available','priority','status'],操作:['actions']}" :show-search="false" cell-text-selection>
<template #cell-sku="{row:record}"><template v-for="item in [record as unknown as ClearanceProduct]" :key="0"><div><strong>{{item.product.sku}}</strong></div></template></template>
<template #cell-name="{row:record}"><template v-for="item in [record as unknown as ClearanceProduct]" :key="0"><div>{{item.product.name}}</div></template></template>
<template #cell-available="{row:record}"><template v-for="item in [record as unknown as ClearanceProduct]" :key="0"><div>{{item.quantity_available??'—'}}<small v-if="item.gift_stock_mismatch" class="clearance-gift-warning">Gift 可出库 {{item.gift_quantity_available??'未知'}}</small></div></template></template>
<template #cell-priority="{row:record}"><template v-for="item in [record as unknown as ClearanceProduct]" :key="0"><div><input class="priority-input" type="number" min="1" max="9999" :value="item.priority" :disabled="!canOperate" @change="updateClearancePriority(item,$event)"></div></template></template>
<template #cell-status="{row:record}"><template v-for="item in [record as unknown as ClearanceProduct]" :key="0"><div>{{item.status_label}}<small v-if="item.gift_stock_mismatch" class="clearance-gift-warning">{{item.gift_stock_gate_reason==='oms_snapshot_blocked'?'OMS 快照阻断':item.gift_stock_gate_reason==='oms_sku_not_confirmed'?'OMS 未验证 SKU':item.gift_stock_gate_reason==='provider_sku_not_synced'?'此 SKU 待同步':item.gift_stock_gate_reason==='oms_snapshot_not_applied'?'OMS 快照待应用':'库存口径差异，请核查'}}</small></div></template></template>
<template #cell-actions="{row:record}"><template v-for="item in [record as unknown as ClearanceProduct]" :key="0"><div><button class="text-button danger" @click="removeClearance(item)">移出</button></div></template></template>
</GlobalGridTemplates></div></div>

</section>
</section>
</AuthenticatedLayout>
</template>
<style scoped>
.domestic-other-cost{margin-top:14px;font-size:13px;color:#64756c}.domestic-other-cost>summary{cursor:pointer;font-weight:600;padding:8px 0}
.warehouse-page{max-width:1500px;margin:0 auto;padding:8px 0 48px;color:#18231d}.warehouse-hero{display:flex;justify-content:space-between;gap:24px;align-items:flex-start;padding:10px 2px 22px}.eyebrow,.section-kicker{margin:0 0 6px;font-size:11px;letter-spacing:.13em;font-weight:800;color:#6d7c73}.title-line{display:flex;align-items:center;gap:10px;flex-wrap:wrap}.title-line h2{margin:0;font-size:30px;letter-spacing:-.035em}.warehouse-code,.state-pill{padding:5px 9px;border-radius:999px;font-size:12px;font-weight:700}.warehouse-code{background:#edf1ee;color:#536158}.state-pill.ready{background:#e5f2e9;color:#17633b}.state-pill.preparing{background:#fff2d8;color:#8a5b00}.state-pill.awaiting_inventory{background:#eef1f3;color:#5d6870}.subtitle{margin:8px 0 0;color:#718078;font-size:13px}.hero-actions,.section-actions,.form-actions{display:flex;gap:8px}.button{display:inline-flex;align-items:center;justify-content:center;border:1px solid #d9e0db;border-radius:9px;padding:9px 13px;background:#fff;color:#27372e;font-size:13px;font-weight:700;cursor:pointer;text-decoration:none}.button.primary{background:#1e5b3a;border-color:#1e5b3a;color:#fff}.button:disabled{opacity:.5}.kpi-grid{display:grid;grid-template-columns:repeat(5,minmax(0,1fr));gap:10px;margin-bottom:18px}.kpi-grid article{padding:17px 18px;background:#fff;border:1px solid #e5e9e6;border-radius:12px}.kpi-grid span,.kpi-grid small{display:block;color:#78847d;font-size:12px}.kpi-grid strong{display:block;margin:6px 0 4px;font-size:25px;letter-spacing:-.03em}.kpi-grid .sync-time{font-size:16px;margin-top:11px}.primary-panel,.secondary-panel,.clearance-section{background:#fff;border:1px solid #e3e8e4;border-radius:14px;margin-top:12px;box-shadow:0 3px 12px rgba(31,57,42,.025)}.primary-panel{padding:20px}.section-heading{display:flex;justify-content:space-between;gap:24px;align-items:flex-start}.section-heading h3{margin:0;font-size:19px}.section-heading p:not(.section-kicker){margin:6px 0 0;color:#77837c;font-size:13px}.toolbar{display:flex;gap:9px;align-items:center;margin:18px 0 12px}.search{flex:1;display:flex;align-items:center;gap:8px;border:1px solid #dce3de;border-radius:9px;padding:0 11px;background:#fbfcfb}.search input{border:0;outline:0;background:transparent;width:100%;padding:10px 0}.toolbar select,.profile-grid input,.profile-grid select,.stock-grid input,.inline-form input,textarea,.clearance-picker>input{border:1px solid #dce3de;border-radius:8px;padding:9px;background:#fff}.result-count{margin-left:auto;color:#849087;font-size:12px}.table-shell{overflow:auto;border:1px solid #edf0ee;border-radius:10px}table{width:100%;border-collapse:collapse}th{background:#f8faf8;color:#6d7971;font-size:11px;font-weight:800;letter-spacing:.02em}th,td{padding:11px 12px;border-bottom:1px solid #edf0ee;text-align:left;white-space:nowrap;font-size:13px}tbody tr:last-child td{border-bottom:0}td:first-child strong,td:first-child small{display:block}td:first-child small{margin-top:3px;color:#7d8981}.quantity{font-size:16px;font-weight:800}.stock-badge{display:inline-flex;padding:4px 8px;border-radius:999px;font-size:11px;font-weight:800}.stock-out_of_stock{background:#fce8e8;color:#9b3030}.stock-low_stock{background:#fff0d9;color:#925d12}.stock-in_stock{background:#e5f2e9;color:#17633b}.text-button{border:0;background:transparent;color:#1e5b3a;font-weight:700;cursor:pointer}.text-button:disabled{opacity:.5;cursor:default}.row-actions{display:flex;align-items:center;gap:8px}.clearance-row-state{color:#6d7971;font-size:12px;font-weight:700}.danger{color:#9b3030}.empty{text-align:center;color:#7c8981;padding:28px}
.secondary-panel{overflow:hidden}.secondary-panel>summary{list-style:none;cursor:pointer;display:flex;justify-content:space-between;align-items:center;padding:16px 18px}.secondary-panel>summary::-webkit-details-marker{display:none}.secondary-panel>summary strong,.secondary-panel>summary small{display:block}.secondary-panel>summary strong{font-size:15px}.secondary-panel>summary small{margin-top:4px;color:#7d8981;font-weight:400}.secondary-panel>summary>span{font-size:12px;color:#65736a}.secondary-panel[open]>summary>span{font-size:0}.secondary-panel[open]>summary>span:after{content:'收起';font-size:12px}.details-body,.placeholder{border-top:1px solid #edf0ee;padding:18px}.placeholder{color:#748078;background:#fbfcfb}.placeholder p{margin:4px 0 0;font-size:13px}.markdown{white-space:pre-wrap;background:#f8faf8;padding:14px;border-radius:8px;overflow:auto;font-size:12px}.details-body textarea{width:100%;margin-top:7px;box-sizing:border-box}.config-body{display:grid;gap:14px}.config-intro{display:flex;justify-content:space-between;gap:18px;align-items:flex-start}.config-intro p,.region-block p{margin:4px 0 0;color:#7d8981;font-size:12px}.config-status{padding:5px 9px;border-radius:999px;background:#f1f3f1;color:#68756d;font-size:11px;font-weight:800}.config-status.complete{background:#e5f2e9;color:#17633b}.config-editor label{display:block;font-size:12px;color:#5e6b63}.profile-summary{display:grid;grid-template-columns:140px 2fr 1fr 1fr;gap:10px;padding:13px 14px;margin-bottom:18px;background:#f8faf8;border:1px solid #edf0ee;border-radius:10px}.profile-summary span,.profile-summary strong{display:block}.profile-summary span{font-size:11px;color:#7d8981;margin-bottom:5px}.profile-summary strong{font-size:12px;font-weight:700}.profile-form{display:grid;gap:16px}.profile-form fieldset{border:0;border-top:1px solid #edf0ee;margin:0;padding:15px 0 0}.profile-form legend{padding:0 10px 0 0;font-size:12px;font-weight:800;color:#33453a}.fieldset-note{margin:0 0 11px;color:#7d8981;font-size:12px}.profile-grid label small{color:#879189;font-size:10px;line-height:1.4}.readonly-profile{margin:0}.region-block{display:flex;justify-content:space-between;gap:20px;align-items:center;border-top:1px solid #edf0ee;margin-top:18px;padding-top:16px}.region-block h4{margin:0}.profile-grid,.stock-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px}.profile-grid label,.stock-grid label{display:flex;flex-direction:column;gap:5px;font-size:12px;color:#5e6b63}.profile-grid .wide{grid-column:span 2}.region-block{border-top:1px solid #edf0ee;margin-top:18px;padding-top:16px}.region-block h4{margin:0 0 9px}.inline-form{display:flex;gap:8px}.inline-form input{flex:1}.clearance-section{padding:12px 18px}.secondary-content{padding-top:14px}.clearance-heading h3{margin:0}.clearance-heading p{color:#7d8981;font-size:13px}.clearance-add{display:flex;gap:10px;align-items:flex-end;margin:12px 0}.clearance-picker{flex:1}.clearance-picker>input{width:100%;box-sizing:border-box}.candidate-list{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:5px;max-height:150px;overflow:auto;margin-top:6px}.candidate-list label{display:grid;grid-template-columns:auto auto 1fr auto;gap:6px;padding:7px;background:#f8faf8;border-radius:7px;font-size:12px}.priority-input{width:70px;border:1px solid #dce3de;border-radius:7px;padding:6px}.cost-center-panel{display:grid;gap:16px}.month-tabs{display:flex;gap:7px;flex-wrap:wrap}.month-tabs button{border:1px solid #dce3de;border-radius:999px;padding:7px 12px;background:#fff;color:#65736a;font-size:12px;font-weight:700;cursor:pointer}.month-tabs button.active{background:#1e5b3a;border-color:#1e5b3a;color:#fff}.cost-currency-list{display:grid;gap:12px}.cost-currency-block{border:1px solid #edf0ee;border-radius:11px;padding:14px;background:#fbfcfb}.cost-currency-title{display:flex;justify-content:space-between;align-items:center;margin-bottom:10px}.cost-currency-title strong{font-size:13px}.cost-currency-title span{font-size:11px;color:#7d8981}.cost-kpis{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:8px}.cost-kpis article{padding:12px;border-radius:9px;background:#fff;border:1px solid #e8ece9}.cost-kpis span{display:block;color:#78847d;font-size:11px}.cost-kpis strong{display:block;margin-top:5px;font-size:18px}.cost-empty{padding:20px;border:1px dashed #dce3de;border-radius:10px;text-align:center;color:#7d8981;background:#fbfcfb}.cost-entry-form{display:grid;grid-template-columns:145px 210px 130px 100px minmax(220px,1fr) auto;gap:9px;align-items:end;padding-top:14px;border-top:1px solid #edf0ee}.cost-entry-form label{display:flex;flex-direction:column;gap:5px;color:#5e6b63;font-size:11px}.cost-entry-form input,.cost-entry-form select{border:1px solid #dce3de;border-radius:8px;padding:9px;background:#fff;min-width:0}.cost-table{margin-top:-4px}

.bill-onboarding{display:grid;grid-template-columns:260px 1fr;gap:14px;padding:13px 14px;border:1px solid #e5e9e6;border-radius:10px;background:#fbfcfb}.bill-onboarding>div>span,.bill-onboarding>div>small{display:block;color:#78847d;font-size:11px}.bill-onboarding>div>strong{display:block;margin:4px 0;font-size:14px}.bill-onboarding.active{border-color:#cfe4d6;background:#f6fbf8}.bill-onboarding.awaiting_sample{border-color:#eadfca;background:#fffbf3}.bill-onboarding-note b{font-size:12px}.bill-onboarding-note p{margin:5px 0 0;color:#78847d;font-size:11px;line-height:1.5}

.cost-import-panel{border-top:1px solid #edf0ee;padding-top:2px}.cost-import-panel>summary{list-style:none;cursor:pointer;display:flex;justify-content:space-between;align-items:center;padding:12px 2px}.cost-import-panel>summary::-webkit-details-marker{display:none}.cost-import-panel>summary strong,.cost-import-panel>summary small{display:block}.cost-import-panel>summary strong{font-size:13px}.cost-import-panel>summary small{margin-top:3px;color:#7d8981;font-size:11px;font-weight:400}.cost-import-panel>summary>span{font-size:11px;color:#65736a}.cost-import-panel[open]>summary>span{font-size:0}.cost-import-panel[open]>summary>span:after{content:'收起';font-size:11px}.cost-import-body{display:grid;gap:12px;padding:12px 0 2px}.bill-upload{display:flex;gap:10px;align-items:end}.bill-upload label{display:flex;flex:1;flex-direction:column;gap:5px;font-size:11px;color:#5e6b63}.bill-upload input{border:1px solid #dce3de;border-radius:8px;padding:8px;background:#fff}.import-error{margin:0;color:#9b3030;font-size:12px}.bill-preview{display:grid;gap:10px;border:1px solid #e5e9e6;border-radius:10px;padding:13px;background:#fbfcfb}.bill-preview-head{display:grid;grid-template-columns:1fr 1fr;gap:10px}.bill-preview-head>div,.bill-preview-grid article{padding:10px;background:#fff;border:1px solid #edf0ee;border-radius:8px}.bill-preview-head span,.bill-preview-head small,.bill-preview-grid span,.bill-preview-grid small{display:block;color:#78847d;font-size:11px}.bill-preview-head strong,.bill-preview-grid strong{display:block;margin:4px 0;font-size:16px}.bill-preview-grid{display:grid;grid-template-columns:repeat(3,1fr);gap:8px}.bill-monthly{display:flex;gap:7px;flex-wrap:wrap}.bill-monthly span{padding:6px 8px;border-radius:7px;background:#eef3ef;font-size:11px;color:#536158}.import-actions{display:flex;justify-content:flex-end;align-items:center}.import-applied{color:#17633b;font-size:12px;font-weight:700}
.reconciliation-panel{display:grid;gap:10px;padding:14px;border:1px solid #dfe8e2;border-radius:11px;background:#f8fbf9}.reconciliation-head{display:flex;justify-content:space-between;gap:16px}.reconciliation-head strong,.reconciliation-head small{display:block}.reconciliation-head small{margin-top:4px;color:#728078;font-size:11px}.reconciliation-head>span{font-size:11px;color:#66756c}.reconciliation-preview{display:grid;grid-template-columns:minmax(180px,.8fr) minmax(360px,2fr) auto;gap:12px;align-items:center;padding:12px;border:1px solid #cfe0d5;border-radius:9px;background:#fff}.reconciliation-preview span,.reconciliation-preview small{display:block;font-size:11px;color:#718078}.reconciliation-preview strong{display:block;margin:3px 0}.reconciliation-counts{display:grid;gap:3px}.reconciliation-counts b{color:#17633b}.reconciliation-counts em{font-style:normal;color:#9b5f13;font-weight:800}.reconciliation-table td strong,.reconciliation-table td small{display:block}.reconciliation-table td small{margin-top:3px;color:#7d8981}.reconciliation-status{display:inline-flex;padding:4px 8px;border-radius:999px;font-size:11px;font-weight:800;background:#eef1ef;color:#65736a}.reconciliation-status.applied{background:#e5f2e9;color:#17633b}.reconciliation-status.applied_with_review,.reconciliation-status.review{background:#fff0d9;color:#925d12}.reconciliation-status.ready{background:#e7f0ff;color:#285f9e}.reconciliation-status.error{background:#fce8e8;color:#9b3030}.review-number{color:#925d12;font-size:16px}

.warehouse-tabs{display:flex;align-items:center;gap:4px;padding:5px;margin:0 0 16px;background:#fff;border:1px solid #e3e8e4;border-radius:13px;box-shadow:0 3px 12px rgba(31,57,42,.025)}
.warehouse-tabs button{position:relative;flex:1;border:0;background:transparent;border-radius:9px;padding:11px 14px;color:#66746b;font-size:13px;font-weight:800;cursor:pointer}
.warehouse-tabs button.active{background:#eef5ff;color:#1768d2;box-shadow:inset 0 -2px 0 #2475ed}
.tab-count{display:inline-flex;min-width:18px;height:18px;align-items:center;justify-content:center;margin-left:6px;padding:0 5px;border-radius:999px;background:#fbe9e9;color:#a23a3a;font-size:10px}
.overview-grid{display:grid;grid-template-columns:1fr 1fr;gap:12px}
.overview-card{background:#fff;border:1px solid #e3e8e4;border-radius:14px;padding:20px;box-shadow:0 3px 12px rgba(31,57,42,.025)}
.overview-wide{grid-column:1/-1}
.overview-card-head{display:flex;align-items:flex-start;justify-content:space-between;gap:16px}
.overview-card-head h3{margin:0;font-size:18px}
.overview-stat-list{display:grid;grid-template-columns:repeat(4,1fr);gap:10px;margin-top:18px}
.overview-stat-list div{padding:14px;background:#f8fafc;border-radius:10px}
.overview-stat-list span,.overview-cost-row span{display:block;color:#78847d;font-size:11px}
.overview-stat-list strong{display:block;margin-top:6px;font-size:22px}
.overview-cost-row{padding:14px 0;border-bottom:1px solid #edf0ee}
.overview-cost-row:last-child{border-bottom:0}
.overview-cost-row strong{display:block;font-size:21px;margin-bottom:5px}
.overview-empty{padding:24px;border:1px dashed #dce3de;border-radius:10px;color:#7d8981;background:#fbfcfb;text-align:center;margin-top:14px}
.quick-actions{display:flex;gap:8px;flex-wrap:wrap;margin-top:16px}
.inventory-mode-bar{display:flex;align-items:center;justify-content:space-between;gap:16px;padding:14px 16px;margin-bottom:12px;background:#fff;border:1px solid #e3e8e4;border-radius:13px}
.inventory-mode-bar>div:first-child strong,.inventory-mode-bar>div:first-child span{display:block}
.inventory-mode-bar>div:first-child span{margin-top:3px;color:#7d8981;font-size:11px}
.segmented{display:flex;padding:4px;background:#f1f4f6;border-radius:10px}
.segmented button{border:0;background:transparent;padding:8px 13px;border-radius:8px;color:#68766d;font-weight:800;cursor:pointer}
.segmented button.active{background:#fff;color:#1768d2;box-shadow:0 1px 4px rgba(31,57,42,.08)}
.segmented b{font-size:10px;margin-left:4px}
.empty-state-panel{text-align:center;padding:50px 22px}
.empty-state-panel h3{margin:0 0 8px}
.empty-state-panel p:not(.section-kicker){max-width:620px;margin:0 auto 18px;color:#738078}
.restock-plan-snapshot{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:10px}.restock-plan-snapshot>div{padding:12px 14px;border:1px solid #dfe8e2;border-radius:10px;background:#f9fbfa}.restock-plan-snapshot span,.restock-plan-snapshot small{display:block;color:#78847d;font-size:11px}.restock-plan-snapshot strong{display:block;margin:4px 0;font-size:15px;color:#244c38}.restock-label-job-card{display:flex;align-items:center;justify-content:space-between;gap:18px;flex-wrap:wrap;padding:14px 16px;border:1px solid #dfe8e2;border-radius:12px;background:#fff}.restock-label-job-copy{min-width:0;flex:1}.restock-label-job-copy>span{display:block;color:#78847d;font-size:10px;font-weight:800;letter-spacing:.08em}.restock-label-job-copy>strong{display:block;margin-top:4px;color:#244c38;font-size:14px}.restock-label-job-copy p,.restock-label-job-copy small{display:block;margin:4px 0 0;color:#738078;font-size:11px;line-height:1.5}.blue-label-progress{width:min(460px,100%);height:7px;margin-top:9px;border-radius:999px;background:#edf1ee;overflow:hidden}.blue-label-progress span{display:block;height:100%;border-radius:inherit;background:#17633b;transition:width .35s ease}.progress-failed span{background:#9b3030}.restock-label-job-title{display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-top:4px}.restock-label-job-title strong{font-size:14px;color:#244c38}.restock-label-job-title b{padding:3px 7px;border-radius:999px;font-size:10px}.job-queued{background:#fff0d9;color:#925d12}.job-claimed,.job-running{background:#eef5ff;color:#1768d2}.job-succeeded{background:#e5f2e9;color:#17633b}.job-failed{background:#fce8e8;color:#9b3030}.shipment-panel{display:grid;gap:16px}.restock-panel{display:grid;gap:16px}.restock-toolbar{margin:0}.restock-rule{color:#65736a;font-size:12px;white-space:normal}.restock-table{min-width:0}.sortable-header{cursor:pointer;user-select:none}.sortable-header:hover{background:#f1f5f2}.restock-needed{background:#fffdf7}.restock-final{font-size:16px;color:#17633b}.restock-manual-input{width:92px;border:1px solid #dce3de;border-radius:7px;padding:7px 8px}.restock-table td small{display:block;margin-top:3px;color:#8a968e;font-size:10px}.inbound-panel{display:grid;gap:16px}.inbound-list{display:grid;gap:12px}.inbound-batch{border:1px solid #e5e9e6;border-radius:12px;padding:15px;background:#fbfcfb}.inbound-batch-head{display:flex;align-items:flex-start;justify-content:space-between;gap:18px}.inbound-title-line{display:flex;align-items:center;gap:8px}.inbound-title-line strong{font-size:16px}.inbound-batch-head small,.inbound-eta small{display:block;margin-top:4px;color:#7d8981;font-size:11px}.inbound-meta{display:flex;gap:8px;flex-wrap:wrap}.inbound-meta span{padding:5px 8px;border-radius:999px;background:#eef3ef;color:#536158;font-size:11px;font-weight:700}.inbound-eta{display:flex;align-items:baseline;gap:8px;margin:12px 0}.inbound-eta span{font-size:11px;color:#78847d}.inbound-eta strong{font-size:14px}.inbound-eta small{margin:0}.inbound-note{margin:10px 0 0;color:#6f7c74;font-size:11px}.inbound-status-pill{display:inline-flex;padding:4px 8px;border-radius:999px;font-size:11px;font-weight:800;background:#eef1ef;color:#65736a}.inbound-status-preparing,.inbound-status-factory_packing{background:#f3f0ff;color:#6550a6}.inbound-status-in_transit{background:#fff0d9;color:#925d12}.inbound-status-port_arrived{background:#eef5ff;color:#1768d2}.inbound-status-received{background:#e9f5ef;color:#17633b}.inbound-status-ready{background:#dff3e6;color:#0f6a36}.inbound-lifecycle{display:grid;grid-template-columns:repeat(6,minmax(90px,1fr));gap:0;margin:12px 0 14px}.inbound-step{position:relative;display:flex;align-items:center;gap:7px;padding:8px 8px 8px 0;color:#9aa59e}.inbound-step:before{content:'';position:absolute;left:0;right:0;top:18px;height:2px;background:#e2e8e4;z-index:0}.inbound-step:first-child:before{left:16px}.inbound-step:last-child:before{right:calc(100% - 16px)}.inbound-step span{position:relative;z-index:1;display:grid;place-items:center;width:24px;height:24px;border-radius:999px;background:#eef1ef;border:2px solid #fff;box-shadow:0 0 0 1px #dce3de;font-size:10px;font-weight:900}.inbound-step small{position:relative;z-index:1;background:#fbfcfb;padding-right:5px;font-size:10px;font-weight:700}.inbound-step.done,.inbound-step.active{color:#17633b}.inbound-step.done:before{background:#8fc9a7}.inbound-step.done span,.inbound-step.active span{background:#17633b;color:#fff;box-shadow:0 0 0 1px #17633b}.inbound-action-row{display:flex;align-items:center;justify-content:space-between;gap:16px;margin:0 0 14px;padding:12px 14px;border:1px solid #dfe8e2;border-radius:10px;background:#fff}.inbound-action-row>div>span,.inbound-action-row>div>small{display:block;color:#78847d;font-size:11px}.inbound-action-row>div>strong{display:block;margin:3px 0;font-size:14px}.inbound-warning{color:#a15f0c!important;font-weight:700}.inbound-ready-mark{color:#17633b;font-size:12px;font-weight:800}.inbound-review-cell{min-width:124px;vertical-align:top}.inbound-review-trigger{border:1px solid #b6d8c2;border-radius:7px;background:#f4faf6;color:#17633b;padding:6px 10px;font-size:11px;font-weight:750;cursor:pointer}.inbound-reviewed-mark{font-size:11px;color:#17633b;white-space:nowrap}.inbound-review-form{width:310px;max-width:40vw;display:grid;gap:8px;padding:12px;margin-top:8px;border:1px solid #d6e5da;border-radius:10px;background:white;box-shadow:0 4px 14px #1d382014}.inbound-review-form>strong{color:#244c38;font-size:12px}.inbound-review-form>small{color:#68756d;line-height:1.5;font-size:11px}.inbound-review-form textarea{width:100%;border:1px solid #dbe2e8;border-radius:8px;padding:8px;font-size:12px}.inbound-review-actions{display:flex;gap:8px}.inbound-review-actions .button{font-size:11px;padding:7px 10px}.source-pill.review{background:#fff0d9;color:#925d12}.shipment-pagination{display:flex;align-items:center;justify-content:space-between;gap:14px;padding:12px 2px 0}.shipment-pagination-meta{display:flex;align-items:center;gap:12px;flex-wrap:wrap;color:#65736a;font-size:12px}.shipment-page-size{display:inline-flex;align-items:center;gap:6px}.shipment-page-size select{border:1px solid #dce3de;border-radius:8px;padding:7px 28px 7px 9px;background:#fff}.shipment-pagination-actions{display:flex;gap:8px}.shipment-kpis{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px}.shipment-kpis article{padding:14px 16px;border:1px solid #e8ece9;border-radius:10px;background:#f9fbfa}.shipment-kpis span,.shipment-kpis small{display:block;color:#78847d;font-size:11px}.shipment-kpis strong{display:block;margin:5px 0 3px;font-size:22px}.shipment-toolbar{margin:0}.shipment-table td{vertical-align:top}.shipment-table td small{display:block;margin-top:3px;color:#7d8981;font-size:11px}.shipment-items{max-width:280px;white-space:normal;line-height:1.45}.order-link{color:#244c38;text-decoration:none}.shipment-status,.source-pill{display:inline-flex;padding:4px 8px;border-radius:999px;font-size:11px;font-weight:800}.shipment-status{background:#eef1ef;color:#65736a}.shipment-shipped,.shipment-completed{background:#e5f2e9;color:#17633b}.shipment-exception{background:#fce8e8;color:#9b3030}.shipment-pending{background:#fff0d9;color:#925d12}.source-pill{background:#eef5ff;color:#1768d2}.legacy-shipment-note{display:flex;align-items:flex-start;justify-content:space-between;gap:20px;padding:14px 16px;border:1px dashed #d8dfda;border-radius:10px;background:#fbfcfb}.legacy-shipment-note strong{font-size:13px}.legacy-shipment-note p{margin:5px 0 0;color:#7d8981;font-size:11px;line-height:1.55}.legacy-shipment-note>span{white-space:nowrap;padding:5px 9px;border-radius:999px;background:#f0f2f0;color:#6f7a73;font-size:11px;font-weight:800}
.exception-summary{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px;margin:16px 0}
.exception-summary article{padding:16px;border:1px solid #edf0ee;border-radius:10px;background:#fbfcfb}
.exception-summary span{display:block;color:#78847d;font-size:11px}
.exception-summary strong{display:block;margin-top:5px;font-size:23px}
@media(max-width:1100px){.reconciliation-preview{grid-template-columns:1fr}.reconciliation-head{display:block}.cost-entry-form{grid-template-columns:repeat(3,1fr)}.cost-kpis{grid-template-columns:repeat(2,1fr)}.profile-summary{grid-template-columns:1fr 2fr}.kpi-grid{grid-template-columns:repeat(3,1fr)}.profile-grid,.stock-grid{grid-template-columns:repeat(2,1fr)}}@media(max-width:760px){.inbound-lifecycle{grid-template-columns:repeat(6,120px);overflow-x:auto;padding-bottom:4px}.inbound-action-row{align-items:flex-start;flex-direction:column}.inbound-action-row .button{width:100%}.shipment-pagination{align-items:flex-start;flex-direction:column}.shipment-pagination-actions{width:100%}.shipment-pagination-actions .button{flex:1}.bill-preview-head,.bill-preview-grid{grid-template-columns:1fr}.bill-upload{display:grid}.cost-entry-form{grid-template-columns:1fr}.cost-kpis{grid-template-columns:1fr 1fr}.profile-summary{grid-template-columns:1fr}.region-block{display:block}.inline-form{margin-top:10px}.warehouse-hero,.section-heading{display:block}.hero-actions,.section-actions{margin-top:12px}.kpi-grid{grid-template-columns:1fr 1fr}.toolbar{flex-wrap:wrap}.result-count{margin-left:0}.profile-grid,.stock-grid{grid-template-columns:1fr}.profile-grid .wide{grid-column:auto}.candidate-list{grid-template-columns:1fr}.restock-plan-snapshot{grid-template-columns:1fr}.restock-label-job-card{align-items:flex-start}.restock-label-job-card .button{width:100%}}
.inventory-table{min-width:0}.identity-cell{min-width:190px}.editable-cell{position:relative;cursor:text;outline:none}.editable-cell:hover,.editable-cell:focus-within{background:#fbfdfb}.cell-pencil{border:0;background:transparent;color:#1768d2;cursor:pointer;font-size:12px;line-height:1;padding:2px 4px;margin-left:5px;opacity:0;transition:opacity .12s ease}.editable-cell:hover>.cell-pencil,.editable-cell:focus-within>.cell-pencil,.editable-cell:hover .cell-pencil,.editable-cell:focus-within .cell-pencil{opacity:1}.cell-editor{width:100%;min-width:72px;box-sizing:border-box;border:1px solid #2475ed;border-radius:6px;padding:5px 6px;background:#fff;box-shadow:0 0 0 2px rgba(36,117,237,.1)}.cell-editor.number{width:88px}.computed-cell{cursor:pointer}.computed-cell:hover,.computed-cell:focus-visible{background:#f3f7ff;outline:2px solid #cfe0ff;outline-offset:-2px}.cell-inspector{display:flex;align-items:center;gap:13px;flex-wrap:wrap;margin-top:10px;padding:11px 13px;border:1px solid #cfe0ff;border-radius:9px;background:#f7faff;color:#36506d}.cell-inspector>div{display:grid;gap:2px;min-width:170px}.cell-inspector>div span,.cell-inspector p{font-size:11px;color:#657b91}.cell-inspector p{flex:1;margin:0;line-height:1.5}.cell-inspector .text-button{color:#1768d2}
.inventory-add-error{grid-column:1/-1;background:#fff0ed;border:1px solid #e6b1a5;color:#933b2c;padding:10px 12px;border-radius:8px;font-size:13px;font-weight:650;margin:0}.inventory-add-success{background:#eff8f0;border:1px solid #c8e8d0;color:#17633b;padding:10px 12px;border-radius:8px;font-size:13px;margin:0 0 12px}.inventory-add-form .inventory-field-error{font-size:11px;color:#a53c36;font-weight:600}.inventory-add-form input[aria-invalid=true]{border-color:#c34f48;background:#fffafa}.inventory-add-form .button{min-height:36px}@media(max-width:1000px){.inventory-add-form{grid-template-columns:repeat(2,minmax(0,1fr))}}
.inventory-add-form{display:grid;grid-template-columns:repeat(4,minmax(150px,1fr));gap:10px;margin:0 0 15px;padding:14px;border:1px solid #dfe8e2;border-radius:12px;background:#f9fbfa}.inventory-add-form label{display:grid;gap:5px;color:#536158;font-size:11px;font-weight:700}.inventory-add-form input{width:100%;box-sizing:border-box;border:1px solid #dbe2de;border-radius:7px;padding:8px;background:#fff;font:inherit;font-weight:400}.add-form-heading{grid-column:1/-1;display:flex;justify-content:space-between;align-items:center;gap:12px}.add-form-heading small{display:block;margin-top:3px;color:#78847d;font-size:11px;font-weight:400}.add-form-heading .segmented{margin-left:auto}.inventory-add-form>.button{align-self:end;justify-self:start}
.factory-demand-note{margin:8px 0 12px;color:#708178;font-size:12px}
.factory-demand-edit{display:flex;align-items:center;gap:8px;white-space:nowrap}
.factory-demand-edit input{width:100px;border:1px solid #dce3de;border-radius:7px;padding:6px 8px;background:#fff;font-size:13px}
.factory-demand-edit small{font-size:11px;color:#7a887e}
.factory-warning-row{background:#fff8f3}
.demand-shortage{color:#a43427;font-weight:800}
.stock-no-sales{background:#f0f2f3;color:#64717a}
.clearance-gift-warning{display:block;margin-top:3px;color:#b42318;font-size:11px;line-height:1.4;font-weight:650}
.inventory-table :deep(.erp-grid-template-cell) small,.restock-table :deep(.erp-grid-template-cell) small{display:block;font-size:10px;line-height:1.1}.inventory-table :deep(.erp-grid-template-cell) .identity-cell{min-width:0}.inventory-table :deep(.erp-grid-template-cell) .editable-cell{min-width:0}.inventory-table :deep(.erp-grid-template-cell) .cell-editor{max-width:100%;padding:2px 4px}.restock-table :deep(.restock-manual-input){max-width:100%;height:26px}
</style>
