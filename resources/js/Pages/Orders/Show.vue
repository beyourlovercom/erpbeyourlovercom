<script setup lang="ts">
import TrackingTimeline, { type TrackingParcel } from "../../Components/Orders/TrackingTimeline.vue"
import TrackingNumber from "../../Components/DataGrid/TrackingNumber.vue"
import CountrySelect from '../../Components/CountrySelect.vue';

import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3'
import { ref, computed, watch, nextTick, onMounted, onBeforeUnmount } from 'vue'
import axios from 'axios'
import { withManualBusinessRisk } from '../../lib/withManualBusinessRisk'
import { currentCsrfHeaders } from '../../lib/csrfHeaders'
import { orderAuditAction, orderAuditActor, orderAuditTime, orderAuditOutcome } from '../../lib/orderAuditDisplay'
import { publishGlobalFeedback } from '../../lib/globalFeedback'
import { writeReadonlyCellText } from '../../Components/DataGrid/readonlyCellClipboard'
import { shippingAddressLines } from '../../lib/shippingAddressLines'

const commonCurrencyOptions = [
  { value: 'USD', label: 'USD · 美元' },
  { value: 'CAD', label: 'CAD · 加拿大元' },
  { value: 'HKD', label: 'HKD · 港币' },
  { value: 'EUR', label: 'EUR · 欧元' },
  { value: 'CNY', label: 'CNY · 人民币' },
  { value: 'GBP', label: 'GBP · 英镑' },
  { value: 'AUD', label: 'AUD · 澳元' },
  { value: 'JPY', label: 'JPY · 日元' },
  { value: 'SGD', label: 'SGD · 新加坡元' },
]
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue'
import StockExceptionConfirmDialog from '../../Components/Logistics/StockExceptionConfirmDialog.vue'
import SelectedAllocationCost from '../../Components/Logistics/SelectedAllocationCost.vue'
import {fetchAllocationCost,type AllocationCost} from '../../lib/allocationCostConfirmation'
import { allocationStockWarnings } from '../../lib/allocationStockWarning'
import SkuCombobox from '../../Components/Products/SkuCombobox.vue'
import OrderWorkflowStatusPill from '../../Components/Orders/OrderWorkflowStatusPill.vue'
import OrderWarehouseRouteSelect from '../../Components/Orders/OrderWarehouseRouteSelect.vue'

type Availability = { warehouse_id: number; warehouse_slug: string; warehouse_name: string; inventory_state: string; can_auto_allocate: boolean; quantity_on_hand: number | null; quantity_reserved: number | null; quantity_available: number | null }
type Warehouse = { id: number; slug: string; name: string; code: string; country_code: string | null; can_auto_allocate?: boolean }
type CarrierServiceOption = { id:number; key:string; value:string; label:string; name_en:string|null; name_zh:string|null }
type CarrierOption = { value:string; label:string; default_service_id:number|null; default_service_value:string|null; services:CarrierServiceOption[] }
type AllocationUi = { status: 'pending' | 'submitted' | 'locked'; can_operate: boolean; can_reallocate?: boolean; can_partial_reallocate?: boolean; can_staff_transfer?:boolean; reallocation_token?: string | null; logistics_started?: boolean; requires_full_flow: boolean; selectable_warehouse_ids: number[]; recommended_warehouse_ids: Record<number, number | null>; selected_warehouse_ids: Record<number, number | null>; recommended_plan_key: string | null; can_use_recommendation: boolean; full_allocation_url: string }

type OrderItem = {
  id: number
  product_id: number | null
  product_summary: string
  sku: string | null
  quantity: number
  unit_price: string
}

type FulfillmentSegment = {
  contact_user_name?: string | null
  order_id: number
  erp_order_id: string | null
  suffix: string | null
  role: 'original' | 'replacement'
  role_label: string
  reason: string | null
  reason_label: string | null
  origin_fulfillment_id: number | null
  origin_erp_order_id: string | null
  can_reallocate?: boolean
  can_request_unsubmitted_transfer?:boolean
  routing_revision?:number
  workflow_revision?:number
  cost_review_status?:string|null
  cost_review_note?:string|null
  items: { id: number; sku: string | null; product_summary: string | null; quantity: number }[]
  shipment: {
    shipment_status: string
    status_label: string
    review_required?: boolean
    review_approved?: boolean
    review_role?: string | null
    warehouse_id: number | null
    warehouse_name: string | null
    carrier: string | null
    service: string | null
    tracking_number: string | null
    shipped_at: string | null
    logistics_note?: string | null
  }
}

type FulfillmentProjection = {
  is_split: boolean
  aggregate_status: string
  aggregate_status_label: string
  segment_count: number
  original_segment_count: number
  replacement_count: number
  fulfilled_count: number
  has_exception: boolean
  original_logistics_started: boolean
  segments: FulfillmentSegment[]
}

type PackagingReference = {
  source: 'current_product_standard' | 'shipment_snapshot'
  source_label: string
  measurement_record_id: number | null
  packaging_method_key: string | null
  packaging_method_label: string | null
  packaging_length_cm: string
  packaging_width_cm: string
  packaging_height_cm: string
  packaged_weight_kg: string
  measured_at?: string | null
  captured_at?: string | null
}

type Order = {
  id: number
  erp_order_id?: string | null
  external_order_number?: string | null
  source_order_status?: string | null
  source_order_status_modified_at?: string | null
  shipment_notification_status?: string
  shipment_notified_at?: string | null
  source_type: string
  source_label: string
  order_kind: string | null
  order_kind_label: string | null
  fulfillment_parent?: { id: number; erp_order_id: string | null; order_kind: string | null; url: string } | null
  order_date: string
  order_status: string
  order_status_label: string
  workflow_status?: string | null
  workflow_status_projection?: { code: string; en: string; zh: string; color: string; source: string; mutable?: boolean }
  routing_warehouse?: {code:string;name:string;source:string;revision:number}
  workflow_revision?: number
  can_edit_workflow_status?: boolean
  workflow_status_options?: { code:string; en:string; zh:string; color:string; mutable:boolean }[]
  order_note: string | null
  domestic_reject_reason?: string | null
  domestic_rejected_at?: string | null
  currency: string
  order_total?: string | null
  owner: { id: number; name: string } | null
  owner_label: string | null
  contact_user_id?: number | null
  contact_user_name?: string | null
  customer_email?: string | null
  address: Record<string, string> | null
  items: OrderItem[]
  shipment: {
    shipment_status: string
    warehouse_id?: number | null
    warehouse_name?: string | null
    warehouse_selection_source?: string | null
    carrier: string | null
    service?: string | null
    carrier_selection_source?: string | null
    tracking_number: string | null
    shipped_at: string | null
    logistics_note?: string | null
  } | null
  manual_sync: { status: string; synced_at: string | null } | null
  fulfillment?: FulfillmentProjection | null
  operational_markers: string[]
  procurement_order: { id: number; procurement_number: string } | null
}

const props = withDefaults(defineProps<{
  order: Order
  deliveryTracking?: TrackingParcel[]
  ticketWorkbenchUrl?: string | null
  nativeMailLinks?: {id:string;subject:string;url:string}[]
  orderNavigation?: { previous_url: string | null; next_url: string | null }
  inventoryAvailability?: Record<number, Availability[]>
  packagingReferences?: Record<number, PackagingReference>
  warehouses?: Warehouse[]
  warehouseRouteOptions?: {code:string;name:string}[]
  canEditWarehouseRoute?: boolean
  warehouseRouting?: Record<number,{ carrier:string|null; service:string|null; carrier_service_id:number|null; automatic:boolean }>
  carrierOptions?: CarrierOption[]
  allocationUi?: AllocationUi
  audit: { id?: number | string; action: string; actor_id: number | null; actor_name?: string | null; created_at: string | null; reason?: string; order_number?: string | null; source?: string; outcome?: string | null; diagnostic_id?: string | null; time_basis?: string; initiator_name?: string | null }[]
  orderNotes?: { id: number; author_name: string; body: string; created_at: string | null }[]
  canAppendOrderNote?: boolean
  isCollaborationOrder?: boolean
  canManageShipmentNotifications?: boolean
  canMarkOperational?: boolean
  isDomesticFactory?: boolean
  canMarkDomesticStockout?: boolean
  canEditOrder?: boolean
  canEditReplacementItems?: boolean
  replacementItemRevision?: string | null
  canEditContact?: boolean
  contactOptions?: {value: number; label: string}[]
  canSyncChildAddresses?: boolean
  canEditWorkflowStatus?: boolean
  canManageAuxiliary?: boolean
  canTrashOrder?: boolean
  canArchiveOrder?: boolean
  operationallyArchived?: boolean
  directlyArchived?: boolean
  canManageTrash?: boolean
  canManageProductPackaging?: boolean
  canViewPackagingEvidence?: boolean
  canCreateProcurement?: boolean
  canCreateReplacement?: boolean
  canForceTrackingSync?: boolean
  canOperateLogistics?: boolean
  canReopenFulfillment?: boolean
  canViewProfit?: boolean
  actualShipmentCosts?: {
    shipment_count:number; missing_freight_count:number; complete_freight:boolean; is_parent:boolean
    native_totals:Record<string,{shipping:string;handling:string;total:string}>
    rows:{shipment_id:number;order_id:number;order_number:string|null;warehouse:string|null;tracking:string|null;role:string|null;shipping:{amount:string;currency:string}|null;handling:{amount:string;currency:string}|null;freight_complete:boolean}[]
  } | null
  workflowStatusOptions?: { code: string; en: string; zh: string; color: string; mutable: boolean }[]
  wooAdminEditUrl?: string | null
  canRefreshWebsite?: boolean
  kolProfile?: { id: number; display_name: string; url: string } | null

}>(), { canAppendOrderNote: false, canMarkOperational: false, isDomesticFactory:false, canMarkDomesticStockout:false, canEditOrder: false, canSyncChildAddresses: false, canEditWorkflowStatus: false, canManageAuxiliary: false, canArchiveOrder: false, operationallyArchived: false, directlyArchived: false, canManageProductPackaging: false, canViewPackagingEvidence: false, canCreateProcurement: false, canCreateReplacement: false, canForceTrackingSync: false, canOperateLogistics: false, canReopenFulfillment: false, canViewProfit: false })


const auditVisibleCount = ref(30)
const visibleAudit = computed(() => props.audit.slice(0, auditVisibleCount.value))
watch(() => props.order.id, () => { auditVisibleCount.value = 30 })

const notificationBusy = ref(false)
async function setShipmentNotification(notified:boolean) {
  if (!props.canManageShipmentNotifications || notificationBusy.value) return
  notificationBusy.value=true
  try {
    const response=await axios.patch('/orders/collaboration/shipment-notifications',{order_ids:[props.order.id],notified},{headers:currentCsrfHeaders()})
    publishGlobalFeedback({state:'SUCCESS',title:'发货通知',message:response.data.message})
    router.reload({only:['order','audit'],onFinish:()=>{notificationBusy.value=false}})
  } catch(error) {
    notificationBusy.value=false
    const data=axios.isAxiosError(error)?error.response?.data:null
    publishGlobalFeedback({state:'BLOCKED',title:'发货通知未更新',message:String(data?.errors?.order_ids?.[0]??data?.message??'请核对订单及操作权限后重试。')})
  }
}
const inlineCarrierOptions = ref<CarrierOption[]>([])
const shipmentCarrierOptions = computed(() => [...(props.carrierOptions ?? []), ...inlineCarrierOptions.value])
const carrierOption = (name:string) => shipmentCarrierOptions.value.find(row => row.value === name)
const carrierDisplay = (name:string|null|undefined) => name ? (carrierOption(name)?.label ?? name) : '—'
const contextualDefaultService = (name:string, country?:string|null) => {
  const carrier = carrierOption(name)
  if (!carrier) return ''
  if (name === 'DHL' && String(country ?? '').toUpperCase() === 'DE') {
    return carrier.services.find(service => service.key === 'paket_domestic')?.value ?? carrier.default_service_value ?? ''
  }
  return carrier.default_service_value ?? ''
}
const shipmentServiceOptions = computed(() => {
  const carrier = carrierOption(shipmentEditor.value.carrier)
  if (!carrier) return []
  if (carrier.services.some(service => service.value === '默认')) return carrier.services
  // “默认” is a supported alias for the provider's actual default service.
  return [{ id: -1, key: 'default_alias', value: '默认', label: '默认', name_en: 'Default', name_zh: '默认' }, ...carrier.services]
})
const routeForWarehouse = (warehouseId:number|null) => warehouseId ? props.warehouseRouting?.[warehouseId] : undefined
const applyShipmentWarehouseDefault = () => {
  const route = routeForWarehouse(shipmentEditor.value.warehouse_id)
  shipmentEditor.value.carrier = route?.carrier ?? ''
  shipmentEditor.value.service = route?.service ?? contextualDefaultService(shipmentEditor.value.carrier, props.order.address?.country)
}
const applyShipmentCarrierDefault = () => {
  shipmentEditor.value.service = contextualDefaultService(shipmentEditor.value.carrier, props.order.address?.country)
}

const isImportedOrder = computed(() => ['website', 'kol', 'manual_other'].includes(props.order.source_type))
const sourceNumber = computed(() => isImportedOrder.value ? (props.order.external_order_number || props.order.erp_order_id || '—') : (props.order.erp_order_id || '—'))
const displayedOrderKind = computed(() => ({ website: '网站订单', kol: '网红订单', manual_other: '外采订单' } as Record<string, string>)[props.order.source_type] ?? props.order.order_kind_label)
const displayedSourceLabel = computed(() => isImportedOrder.value ? (displayedOrderKind.value || props.order.source_label) : props.order.source_label)
const isDerivedOrder = computed(() => props.order.order_kind === 'fulfillment_derived')
const isCustomerDetail = computed(() => props.order.order_kind === 'customer' || (isDerivedOrder.value && props.order.fulfillment_parent?.order_kind === 'customer'))
const isKol = computed(() => props.order.order_kind === 'kol_fulfillment'
  || props.order.fulfillment_parent?.order_kind === 'kol_fulfillment')
const adjacentNavigationPending = ref(false)
const goToAdjacentOrder = (url: string | null | undefined) => {
  if (!url || editMode.value || adjacentNavigationPending.value) return
  adjacentNavigationPending.value = true
  router.visit(url, {
    preserveState: false,
    preserveScroll: false,
    onFinish: () => { adjacentNavigationPending.value = false },
  })
}
const basePath = computed(() => isKol.value ? '/kol/orders' : '/customers/orders')
const trackingSyncPending = ref(false)
const trackingSyncFeedback = ref('')
const forceTrackingSync = async () => {
  if (trackingSyncPending.value || !props.order.shipment?.tracking_number) return
  trackingSyncPending.value = true
  trackingSyncFeedback.value = ''
  try {
    const response = await axios.post('/sync/orders/' + props.order.id + '/force-tracking')
    trackingSyncFeedback.value = response.data?.message ?? '同步成功'
  } catch (error) {
    trackingSyncFeedback.value = axios.isAxiosError(error)
      ? (error.response?.data?.message ?? '同步失败，请检查网络或权限')
      : '同步失败，请重试'
  } finally {
    trackingSyncPending.value = false
  }
}


const breadcrumbs = computed(() => isKol.value
  ? [{ label: 'BYL ERP', href: '/dashboard' }, { label: '网红', href: '/kol' }, { label: '订单', href: '/kol/orders' }, props.order.erp_order_id ?? '—']
  : [{ label: 'BYL ERP', href: '/dashboard' }, { label: '客户', href: '/customers' }, { label: '订单', href: '/customers/orders' }, props.order.erp_order_id ?? '—']
)

type EditItem = {
  id: number | null
  product_id: number | null
  sku: string
  product_summary: string
  quantity: number
  unit_price: string
}

const itemsTotal = (items: {quantity: number; unit_price: string}[]) => (items.reduce((sum, item) => sum + Math.round(Number(item.unit_price) * 100) * Number(item.quantity), 0) / 100).toFixed(2)
const displayedOrderTotal = () => props.order.order_total ?? (props.order.source_type === 'woocommerce' ? null : itemsTotal(props.order.items))

const makeFormData = () => ({
  order_date: props.order.order_date ?? '',
  amendment_reason: '',
  currency: props.order.currency ?? 'USD',
  order_total: displayedOrderTotal() ?? '',
  recipient_name: props.order.address?.recipient_name ?? '',
  phone: props.order.address?.phone ?? '',
  country: props.order.address?.country ?? '',
  province_state: props.order.address?.province_state ?? '',
  city: props.order.address?.city ?? '',
  address_line_1: props.order.address?.address_line_1 ?? '',
  address_line_2: props.order.address?.address_line_2 ?? '',
  postal_code: props.order.address?.postal_code ?? '',
  items: props.order.items.map(item => ({
    id: item.id,
    product_id: item.product_id,
    sku: item.sku ?? '',
    product_summary: item.product_summary ?? '',
    quantity: item.quantity,
    unit_price: item.unit_price,
  })) as EditItem[],
})

const form = useForm(makeFormData())
const contactForm = useForm({contact_user_id: (props.order.contact_user_id ?? null) as number | null})
const editingContact = ref(false)
watch(() => props.order.contact_user_id, id => { if (!editingContact.value) contactForm.contact_user_id = id ?? null })
const saveOrderContact = () => {
  if (!props.canEditContact || !contactForm.contact_user_id || contactForm.processing) return
  contactForm.patch('/orders/' + props.order.id + '/contact', {
    preserveScroll: true,
    onSuccess: () => { editingContact.value = false },
  })
}


const currencyOptions = computed(() => {
  const current = form.currency || props.order.currency || 'USD'
  return commonCurrencyOptions.some(option => option.value === current)
    ? commonCurrencyOptions
    : [{ value: current, label: current }, ...commonCurrencyOptions]
})

// Internal collaboration notes are append-only and independent of orders.edit.
const noteDraft = ref('')
const noteSubmitting = ref(false)
const noteError = ref('')
const submitOrderNote = () => {
  if (!props.canAppendOrderNote || !noteDraft.value.trim() || noteSubmitting.value) return
  noteError.value = ''
  noteSubmitting.value = true
  router.post(`${basePath.value}/${props.order.id}/notes`, { body: noteDraft.value.trim() }, {
    preserveScroll: true,
    onSuccess: () => { noteDraft.value = '' },
    onError: errors => { noteError.value = errors.body ?? '追加失败，请重试' },
    onFinish: () => { noteSubmitting.value = false },
  })
}

const editMode = ref(false)
const childAddressSyncing = ref(false)
const websiteRefreshing = ref(false)
const websiteRefreshNotice = ref<{ updated: string[]; conflicts: Record<string,string>; warnings: string[]; source_refund_amount:string|null; source_currency:string }|null>(null)
const websiteRefreshError = ref('')
const websiteCategory = (key:string) => ({ address:'收件地址', items:'订单商品', refund:'退款信息' } as Record<string,string>)[key] || key
async function refreshWebsite() {
  if (!props.canRefreshWebsite || websiteRefreshing.value || editMode.value) return
  websiteRefreshing.value = true
  websiteRefreshError.value = ''
  websiteRefreshNotice.value = null
  try {
    const response = await axios.post('/customers/orders/' + props.order.id + '/refresh-website', {}, { headers:currentCsrfHeaders() })
    websiteRefreshNotice.value = response.data
    router.reload()
  } catch (error:any) {
    websiteRefreshError.value = error?.response?.data?.message || '官网暂不可用，未确认更新结果，请刷新后核对。'
  } finally {
    websiteRefreshing.value = false
  }
}
async function copyRecipientAddress() {
  const address = props.order.address
  if (!address) return
  const fields = shippingAddressLines({
    ...address, name:address.recipient_name, country_code:address.country,
  })
  if (address.recipient_customs_id?.trim()) fields.push(address.recipient_customs_id)
  if (!fields.length) return
  const ok = await writeReadonlyCellText(fields.join('\n'))
  publishGlobalFeedback({ state:ok?'SUCCESS':'ERROR', title:ok?'已复制收件地址':'复制失败', message:ok?'':'剪切板不可用，请手动复制', copyable:false })
}
const syncChildAddresses = () => {
  if (!props.canSyncChildAddresses || childAddressSyncing.value || editMode.value) return
  if (!window.confirm('将当前母订单已保存的收件信息覆盖到所有未发货的 A/B/C 子订单。子订单原有的独立地址也会被覆盖，确定同步？')) return
  childAddressSyncing.value = true
  router.post(`/orders/${props.order.id}/address/sync-children`, {}, {
    preserveScroll: true,
    onFinish: () => { childAddressSyncing.value = false },
  })
}
const trashConfirmOpen = ref(false)
const trashSubmitting = ref(false)
const submitTrash = () => {
  if (!props.canTrashOrder || !editMode.value || trashSubmitting.value) return
  trashSubmitting.value = true
  router.delete(`/orders/${props.order.id}/trash`, {
    onFinish: () => { trashSubmitting.value = false; trashConfirmOpen.value = false },
  })
}

const enterEditMode = () => {
  if (isDerivedOrder.value && props.canEditReplacementItems) {
    Object.assign(form, makeFormData())
    form.clearErrors()
  }
  editMode.value = true
}
const addOrderItem = () => {
  form.items.push({ id: null, product_id: null, sku: '', product_summary: '', quantity: 1, unit_price: '0.00' })
  form.clearErrors('items')
}
const removeOrderItem = (index: number) => {
  if (form.items.length <= 1) return
  form.items.splice(index, 1)
  form.clearErrors('items')
}
const initialItemSnapshot = () => props.order.items.map(item => ({
  id: item.id, product_id: item.product_id, product_summary: item.product_summary ?? '',
  quantity: Number(item.quantity), unit_price: Number(item.unit_price).toFixed(2),
}))
const hasItemChanges = () => JSON.stringify(form.items.map(item => ({
  id: item.id, product_id: item.product_id, product_summary: item.product_summary ?? '',
  quantity: Number(item.quantity), unit_price: Number(item.unit_price).toFixed(2),
}))) !== JSON.stringify(initialItemSnapshot())

const cancelEdit = () => {
  form.reset()
  Object.assign(form, makeFormData())
  form.clearErrors()
  editMode.value = false
}

const submit = () => {
  if (isDerivedOrder.value && (!props.canEditReplacementItems || !hasItemChanges())) {
    form.transform(data => ({
      recipient_name: data.recipient_name, phone: data.phone, country: data.country,
      province_state: data.province_state, city: data.city,
      address_line_1: data.address_line_1, address_line_2: data.address_line_2,
      postal_code: data.postal_code,
    })).patch(`/orders/${props.order.id}/address`, {
      preserveScroll: true,
      onSuccess: () => { editMode.value = false },
    })
    return
  }
  const itemsChanged = hasItemChanges()
  form.transform(data => {
    const { items, order_total, ...otherFields } = data
    if (isDerivedOrder.value) {
      return {
        items: items.map(item => ({ ...item, unit_price: '0.00' })),
        amendment_reason: data.amendment_reason,
        expected_revision: props.replacementItemRevision,
        recipient_name: data.recipient_name, phone: data.phone, country: data.country,
        province_state: data.province_state, city: data.city,
        address_line_1: data.address_line_1, address_line_2: data.address_line_2, postal_code: data.postal_code,
      }
    }
    const initialTotal = displayedOrderTotal()
    const totalChanged = String(order_total) !== (initialTotal ?? '') &&
      (initialTotal === null || String(order_total) === '' || Number(order_total) !== Number(initialTotal))
    return { ...otherFields, ...(itemsChanged ? { items } : {}), ...(totalChanged ? { order_total } : {}) }
  }).patch(`${basePath.value}/${props.order.id}`, {
    preserveScroll: true,
    onSuccess: () => { editMode.value = false },
    onError: errors => {
      const invalidFields = Object.keys(errors)
      const reveal = new Set<SectionId>()
      for (const field of invalidFields) {
        if (field === 'currency' || field === 'order_date') reveal.add('order-section-order-info')
        else if (field === 'order_note') reveal.add('order-section-notes')
        else if (field === 'items' || field.startsWith('items.') || field === 'amendment_reason' || field === 'order_total') reveal.add('order-section-items')
        else reveal.add('order-section-address')
      }
      if (reveal.size) {
        collapsedSections.value = collapsedSections.value.filter(id => !reveal.has(id))
        savePanelLayout()
      }
      const reason = errors.items || Object.values(errors).find(Boolean)
      if (reason) publishGlobalFeedback({
        state:'BLOCKED', title:'订单修改未保存', message:String(reason),
        next:'请根据订单商品区域的红色提示修正后重新提交，已填写内容不会丢失。',
      })
    },
  })
}

const operationalMarkerOptions = [
  { key: 'exception', label: '异常' },
  { key: 'in_transit', label: '运输关注（辅助）' },
  { key: 'return', label: '退货关注（辅助）' },
  { key: 'stockout', label: '缺货' },
]
// Frozen shipment information holds are resolved only via resume pending shipment.
const markerActive = (key: string) => key === 'exception'
  ? (['exception', 'renew', 'claims', 'freight_product_cost_follow_up']
      .includes(props.order.workflow_status_projection?.code ?? ''))
  : key === 'stockout' && props.isDomesticFactory
    ? ((props.order.operational_markers?.includes('domestic_stockout') ?? false)
      || props.order.workflow_status_projection?.code === 'out_of_stock')
    : (props.order.operational_markers?.includes(key) ?? false)
const markerDisabled = (key:string) => key === 'stockout' && props.isDomesticFactory
  ? (!props.canMarkDomesticStockout || markerActive(key))
  : !props.canMarkOperational
const coreStatusSaving = ref(false)
const changeCoreStatus = async (next: string) => {
  if (coreStatusSaving.value) return
  let reason: string | undefined
  if (next === 'cancelled') {
    if (!window.confirm('在 ERP 中真正取消订单？不会自动退款或修改 WooCommerce 状态。')) return
    const input = window.prompt('请填写至少 3 个字的取消原因。')
    if (!input || input.trim().length < 3) return
    reason = input.trim()
  }
  coreStatusSaving.value = true
  try {
    await axios.patch(`/orders/${props.order.id}/workflow-status`, {
      workflow_status: next,
      expected_workflow_revision: props.order.workflow_revision ?? 0,
      ...(reason ? { reason } : {}),
    })
    publishGlobalFeedback({state:'SUCCESS',title:'核心状态已更新',message:'状态和订单列表将读取同一份真实数据。'})
    router.reload()
  } catch (error: any) {
    publishGlobalFeedback({state:'ERROR',title:'核心状态未更改',message:error?.response?.data?.message ?? '保存失败，请刷新状态后重试。'})
  } finally {
    coreStatusSaving.value = false
  }
}
const toggleMarker = (key: string) => {
  if (key === 'exception') {
    void changeCoreStatus(markerActive(key) ? 'resolve_exception' : 'exception')
    return
  }
  if (key === 'stockout') {
    if (markerDisabled(key)) return
    void changeCoreStatus(markerActive(key) ? 'resolve_stockout' : 'out_of_stock')
    return
  }
  router.post('/orders/' + props.order.id + '/operational-markers/' + key, { active: !markerActive(key) }, { preserveScroll: true })
}
const archiveBusy=ref(false)
const archiveOrder = async () => {
  if (!props.canArchiveOrder || archiveBusy.value) return
  archiveBusy.value=true
  try {
    const result=await withManualBusinessRisk('订单归档',{},body=>axios.post('/orders/'+props.order.id+'/archive',body,{headers:{Accept:'application/json'}}))
    if(result!==null)router.visit('/orders/archive')
  } catch(error) {
    publishGlobalFeedback({state:'ERROR',title:'归档未完成',message:axios.isAxiosError(error)?String(error.response?.data?.message??error.message):'请刷新核对订单状态。'})
  } finally {archiveBusy.value=false}
}

const shipmentStatusLabel = computed(() => {
  const s = props.order.shipment?.shipment_status
  if (s === 'shipped') return '已发货'
  if (s === 'completed') return '已完结'
  if (s === 'exception') return '异常'
  if (s === 'returned') return '已退回'
  return '待发货'
})

const isSplitFulfillment = computed(() => props.order.fulfillment?.is_split ?? false)
const hasFulfillmentTable = computed(() => Boolean(isSplitFulfillment.value || (props.order.fulfillment?.replacement_count ?? 0) > 0))
const fulfillmentAggregateLabel = computed(() => props.order.fulfillment?.aggregate_status_label ?? shipmentStatusLabel.value)
const fulfillmentBadgeLabel = computed(() => {
  const fulfillment = props.order.fulfillment
  if (!fulfillment) return ''
  if (fulfillment.replacement_count > 0 && !fulfillment.is_split) return `含售后补发 · ${fulfillment.segment_count} 个履约单`
  if (fulfillment.replacement_count > 0) return `已拆分 · ${fulfillment.original_segment_count} 原始 + ${fulfillment.replacement_count} 补发`
  return `已拆分 · ${fulfillment.segment_count} 个履约单`
})
const fulfillmentProgressLabel = computed(() => {
  const fulfillment = props.order.fulfillment
  if (!fulfillment) return ''
  const original = `${fulfillment.original_segment_count} 个原始履约 · ${fulfillment.fulfilled_count}/${fulfillment.original_segment_count} 已进入物流`
  return fulfillment.replacement_count > 0 ? `${original} · 售后补发 ${fulfillment.replacement_count}` : original
})

const fulfillmentSegments = computed(() => props.order.fulfillment?.segments ?? [])
const pendingFulfillmentSegments = computed(() => fulfillmentSegments.value.filter(segment => segment.shipment.shipment_status === 'pending'))
const canReopenShipment = computed(() => props.canReopenFulfillment || props.canOperateLogistics)
const reopenFulfillmentSegments = computed(() => fulfillmentSegments.value.filter(segment => ['shipped', 'completed'].includes(segment.shipment.shipment_status)))
const singleShipmentPending = computed(() => !['shipped', 'completed'].includes(props.order.shipment?.shipment_status ?? 'pending'))
const reopenFulfillment = (orderId: number) => {
  if (!window.confirm('确认重新发货？订单将返回待发货，旧运单历史保留；此操作不会撤销仓库实际出库。')) return
  router.post(`/logistics/orders/${orderId}/reopen`, { logistics_note: '订单详情重新发货' }, { preserveScroll: true })
}

const reallocationOpen = ref(false)
const allocationEditing = computed(() => Boolean(
  props.allocationUi?.status === 'pending'
  || (props.allocationUi?.status === 'submitted' && props.allocationUi?.can_reallocate && reallocationOpen.value),
))
const showAllocationInventory = computed(() => {
  if (!props.allocationUi) return !isSplitFulfillment.value
  return allocationEditing.value
})

const allocationSelections = ref<Record<number, number | null>>(Object.fromEntries(props.order.items.map(item => [item.id, props.allocationUi?.selected_warehouse_ids?.[item.id] ?? props.allocationUi?.recommended_warehouse_ids?.[item.id] ?? null])))
const allocationSubmitting = ref(false)
const allocationError = ref<string | null>(null)
const allocationStockConfirmOpen = ref(false)
const allocationServerWarning = ref('')
const selectedAllocationStockWarnings = computed(() => allocationStockWarnings(props.order.items.map(item => {
  const warehouseId = allocationSelected(item.id)
  const warehouse = props.warehouses?.find(row => row.id === warehouseId)
  const stock = props.inventoryAvailability?.[item.product_id ?? 0]?.find(row => row.warehouse_id === warehouseId)
  return {
    productId: item.product_id,
    sku: item.sku ?? '未绑定 SKU',
    quantity: item.quantity,
    warehouseCode: warehouse?.code ?? '',
    warehouseName: warehouse?.name ?? '未知仓库',
    availableQuantity: stock?.quantity_available ?? null,
    isGift: (item.sku ?? '').toLowerCase() === 'gift',
  }
})))

const allocationSelectable = (warehouseId: number) => props.allocationUi?.selectable_warehouse_ids?.includes(warehouseId) ?? false
const allocationSelected = (itemId: number) => allocationSelections.value[itemId] ?? null
const allocationRecommended = (itemId: number, warehouseId: number) => props.allocationUi?.recommended_warehouse_ids?.[itemId] === warehouseId
const selectAllocationWarehouse = (itemId: number, warehouseId: number) => { allocationError.value = null; allocationStockConfirmOpen.value = false; allocationSelections.value = { ...allocationSelections.value, [itemId]: warehouseId } }
const allocationSelectedCount = computed(() => props.order.items.filter(item => allocationSelected(item.id) !== null).length)
const allocationReady = computed(() => props.order.items.length > 0 && allocationSelectedCount.value === props.order.items.length)
const allocationMatchesRecommendation = computed(() => Boolean(props.allocationUi?.can_use_recommendation && props.allocationUi?.recommended_plan_key) && props.order.items.every(item => {
  const recommended = props.allocationUi?.recommended_warehouse_ids?.[item.id] ?? null
  return recommended !== null && allocationSelected(item.id) === recommended
}))
const quickCost=ref<AllocationCost|null>(null)
const quickCostLoading=ref(false)
const quickCostError=ref('')
const quickCostRefresh=ref(0)
const quickCostInput=computed(()=>{
  const ui=props.allocationUi
  if(!allocationEditing.value||!allocationReady.value||ui?.requires_full_flow||!(ui?.can_operate||(ui?.can_reallocate&&reallocationOpen.value)))return null
  // Stock warning uses the explicit quick path, even if warehouse IDs match recommendation.
  const useRecommendation=allocationMatchesRecommendation.value&&selectedAllocationStockWarnings.value.length===0
  return {id:props.order.id,payload:useRecommendation?{mode:'recommended',plan_key:ui?.recommended_plan_key}:{mode:'quick',assignments:props.order.items.map(item=>({order_item_id:item.id,warehouse_id:allocationSelected(item.id)}))},items:props.order.items.map(i=>[i.id,i.product_id,i.quantity])}
})
let quickCostSeq=0
watch(()=>JSON.stringify([quickCostInput.value,quickCostRefresh.value]),(_key,_old,onCleanup)=>{
  const seq=++quickCostSeq
  quickCost.value=null;quickCostError.value='';quickCostLoading.value=false
  const input=quickCostInput.value;if(!input)return
  const controller=new AbortController();quickCostLoading.value=true
  const timer=setTimeout(async()=>{
    try{const quote=await fetchAllocationCost(input.id,input.payload,controller.signal);if(seq===quickCostSeq)quickCost.value=quote}
    catch{if(seq===quickCostSeq&&!controller.signal.aborted)quickCostError.value='费用预估暂不可用'}
    finally{if(seq===quickCostSeq)quickCostLoading.value=false}
  },200)
  onCleanup(()=>{clearTimeout(timer);controller.abort()})
},{immediate:true})
const submitAllocation = () => {
  if(quickCostLoading.value)return
  if (selectedAllocationStockWarnings.value.length) {
    allocationServerWarning.value = ''
    allocationStockConfirmOpen.value = true
    return
  }
  postAllocation(false)
}
const confirmAllocationStockException = () => {
  // Keep the acknowledgement dialog open until the server confirms success.
  // Preflight blocks must be visible in the dialog instead of looking like a dead button.
  postAllocation(true)
}
const postAllocation = (stockExceptionAcknowledged: boolean) => {
  const allocationUi = props.allocationUi
  const canSubmit = Boolean(allocationUi?.can_operate || (allocationUi?.can_reallocate && reallocationOpen.value))
  if (allocationSubmitting.value||quickCostLoading.value) return
  if (!allocationUi) {
    allocationError.value = '无法读取当前分仓权限，请刷新订单后重试。'
    allocationServerWarning.value = allocationError.value
    return
  }
  if (!canSubmit) {
    allocationError.value = '当前账号或订单状态不满足分仓准入条件（可能包括付款状态或操作权限），库存人工确认不能绕过此门禁。请刷新订单并检查订单状态。'
    allocationServerWarning.value = allocationError.value
    return
  }
  if (allocationUi.requires_full_flow) {
    allocationError.value = '该订单需要使用完整分仓流程，请点击「完整分仓」继续。'
    allocationServerWarning.value = allocationError.value
    return
  }
  if (!allocationReady.value) {
    allocationError.value = '请为订单中的每个商品选择发货仓库后再提交。'
    allocationServerWarning.value = allocationError.value
    return
  }
  allocationError.value = null
  allocationSubmitting.value = true
  const options = {
    preserveScroll: true,
    onError: (errors: Record<string, string>) => {
      allocationError.value = errors.cost_confirmation ?? errors.assignments ?? errors.stock_exception_acknowledged ?? errors.plan_key ?? Object.values(errors).find(Boolean) ?? '分仓未提交，请核实仓库或订单状态。'
      if (errors.stock_exception_acknowledged) {
        allocationServerWarning.value = errors.stock_exception_acknowledged
        allocationStockConfirmOpen.value = true
      }
    },
    onSuccess: () => {
      allocationStockConfirmOpen.value = false
      allocationServerWarning.value = ''
    },
    onFinish: () => { allocationSubmitting.value = false },
  }
  if (!stockExceptionAcknowledged && allocationMatchesRecommendation.value && allocationUi.recommended_plan_key) {
    router.post(`/logistics/orders/${props.order.id}/fulfillment-allocation/recommended`, { plan_key: allocationUi.recommended_plan_key, decision_note: null, ...(props.order.workflow_revision !== undefined ? {expected_workflow_revision:props.order.workflow_revision} : {}), cost_confirmation:quickCost.value?.confirmation_token??null }, options)
    return
  }
  router.post(`/logistics/orders/${props.order.id}/fulfillment-allocation/quick`, { assignments: props.order.items.map(item => ({ order_item_id: item.id, warehouse_id: allocationSelected(item.id) })), stock_exception_acknowledged: stockExceptionAcknowledged, ...(props.order.workflow_revision !== undefined ? {expected_workflow_revision:props.order.workflow_revision} : {}), cost_confirmation:quickCost.value?.confirmation_token??null }, options)
}


const revokeAllocationBusy = ref(false)
async function revokeAllocation() {
  const token = props.allocationUi?.reallocation_token
  if (!token || revokeAllocationBusy.value) return
  if (!window.confirm('确认撤销分仓？将清空当前分仓方案；如有子单，将永久归档。订单恢复待分仓。ERP 不会取消外部发货；重新发货前请人工核对旧发货表和仓库实际处理结果，避免重复发货。')) return
  revokeAllocationBusy.value = true
  try {
    const { data } = await axios.post('/logistics/orders/'+props.order.id+'/fulfillment-allocation/reset', {confirmed:true,token}, {headers:{Accept:'application/json'}})
    if (data.status !== 'reset') throw new Error('撤销结果未确认')
    reallocationOpen.value = false
    allocationSelections.value = {}
    publishGlobalFeedback({state:'SUCCESS',title:'已撤销分仓',message:'原分仓已清空，订单恢复待分仓。'})
    router.reload({onFinish:()=>{revokeAllocationBusy.value=false}})
  } catch (error) {
    publishGlobalFeedback({state:'ERROR',title:'撤销未确认',message:axios.isAxiosError(error)?error.response?.data?.message ?? '请刷新后核对，禁止重复提交。':'请刷新后核对，禁止重复提交。'})
    revokeAllocationBusy.value = false
  }
}

const partialReallocationOpen = ref(false)
const partialReallocationSegment = ref<FulfillmentSegment | null>(null)
const partialReallocationWarehouseId = ref<number | null>(null)
const partialReallocationNote = ref('')
const partialReallocationSaving = ref(false)
const partialStockConfirmOpen = ref(false)
const partialStockServerWarning = ref('')
const partialReallocationError = ref('')
const partialStockWarnings = computed(() => {
  const segment = partialReallocationSegment.value
  const warehouse = props.warehouses?.find(row => row.id === partialReallocationWarehouseId.value)
  if (!segment || !warehouse) return []
  return allocationStockWarnings(segment.items.map(item => {
    const original = props.order.items.find(source => source.sku === item.sku)
    const productId = original?.product_id ?? null
    const stock = props.inventoryAvailability?.[productId ?? 0]?.find(row => row.warehouse_id === warehouse.id)
    return {
      productId,
      sku: item.sku ?? '未绑定 SKU',
      quantity: item.quantity,
      warehouseCode: warehouse.code,
      warehouseName: warehouse.name,
      availableQuantity: stock?.quantity_available ?? null,
      isGift: (item.sku ?? '').toLowerCase() === 'gift',
    }
  }))
})

const partialReallocationWarehouses = computed(() => {
  const staffTransfer=props.allocationUi?.can_staff_transfer && partialReallocationSegment.value?.can_request_unsubmitted_transfer
  return (props.warehouses??[]).filter(w=>staffTransfer
    ? ['US-LA','US-NY','US-SM','DE','CA','FACTORY'].includes(w.code.toUpperCase())
    : props.allocationUi?.selectable_warehouse_ids?.includes(w.id))
})
const openPartialReallocation = (segment: FulfillmentSegment) => {
  partialReallocationSegment.value = segment
  partialReallocationWarehouseId.value = segment.shipment.warehouse_id
  partialReallocationNote.value = ''
  partialReallocationError.value = ''
  partialStockConfirmOpen.value = false
  partialReallocationOpen.value = true
}
const closePartialReallocation = () => {
  if (partialReallocationSaving.value) return
  partialReallocationOpen.value = false
  partialReallocationSegment.value = null
}
const submitPartialReallocation = () => {
  if(props.allocationUi?.can_staff_transfer && partialReallocationSegment.value?.can_request_unsubmitted_transfer && !isSplitFulfillment.value){void postPartialReallocation(false);return}
  if (partialStockWarnings.value.length) {
    partialStockServerWarning.value = ''
    partialStockConfirmOpen.value = true
    return
  }
  postPartialReallocation(false)
}
const confirmPartialStockException = () => {
  partialStockConfirmOpen.value = false
  postPartialReallocation(true)
}
const postPartialReallocation = async (stockExceptionAcknowledged: boolean) => {
  const segment = partialReallocationSegment.value
  const warehouseId = partialReallocationWarehouseId.value
  if (!segment || !warehouseId || (warehouseId === segment.shipment.warehouse_id && segment.cost_review_status!=='cost_review_child_returned') || partialReallocationSaving.value) return
  const staffTransfer=Boolean(props.allocationUi?.can_staff_transfer && segment.can_request_unsubmitted_transfer)
  if(staffTransfer && !partialReallocationNote.value.trim()){
    partialReallocationError.value='请填写原仓核对及改仓原因'
    return
  }
  if(staffTransfer && !isSplitFulfillment.value){
    partialReallocationSaving.value=true
    try{
      const result=await withManualBusinessRisk('订单 '+(segment.erp_order_id??segment.order_id),
        {warehouse_id:warehouseId,note:partialReallocationNote.value.trim(),confirmed:true,expected_workflow_revision:segment.workflow_revision??0,expected_routing_revision:segment.routing_revision??0},
        payload=>axios.post('/logistics/orders/'+segment.order_id+'/transfer-unsubmitted-fulfillment',payload,{headers:currentCsrfHeaders()}))
      if(!result)return
      if(!['cost_review_pending','reallocated'].includes(result.data?.status))throw Error('改仓结果未确认')
      partialReallocationOpen.value=false;partialReallocationSegment.value=null
      router.reload()
    }catch(error){partialReallocationError.value=axios.isAxiosError(error)?String(error.response?.data?.message??'请核对原仓及费用审核。'):'改仓结果未确认，请刷新核对。'}
    finally{partialReallocationSaving.value=false}
    return
  }
  if(staffTransfer && !window.confirm('请确认原仓未实际建单或人工下发。保留原履约单及全部历史，按现有费用审核流程申请改仓。'))return
  partialReallocationSaving.value = true
  router.post(`/logistics/orders/${segment.order_id}/${staffTransfer?'transfer-unsubmitted-fulfillment':'reallocate-pending-fulfillment'}`, {
    warehouse_id: warehouseId,
    note: partialReallocationNote.value || null,
    ...(staffTransfer?{confirmed:true,expected_workflow_revision:segment.workflow_revision??0,expected_routing_revision:segment.routing_revision??0}
      :{stock_exception_acknowledged: stockExceptionAcknowledged}),
  }, {
    preserveScroll: true,
    onSuccess: () => { partialReallocationOpen.value = false; partialReallocationSegment.value = null },
    onError: (errors: Record<string, string>) => {
      partialReallocationError.value = errors.stock_exception_acknowledged ?? Object.values(errors).find(Boolean) ?? '调整分仓失败，请检查订单状态。'
      if (errors.stock_exception_acknowledged) {
        partialStockServerWarning.value = errors.stock_exception_acknowledged
        partialStockConfirmOpen.value = true
      }
    },
    onFinish: () => { partialReallocationSaving.value = false },
  })
}

type ShipmentEditorDraft = {
  warehouse_id: number | null
  carrier: string
  service: string
  tracking_number: string
  shipped_at: string
  logistics_note: string
}
const shipmentEditorOpen = ref(false)
const shipmentEditorOrderId = ref<number | null>(null)
const shipmentEditorLabel = ref('')
const shipmentEditorSaving = ref(false)
const shipmentEditorError = ref('')
const shipmentFieldErrors = ref<Record<string,string>>({})
const shipmentTrackingErrorText = 'Tracking 只能填写英文字母、数字及 . _ : / + -，不能包含中文、空格或备注。'
const shipmentTrackingPattern = /^[A-Za-z0-9][A-Za-z0-9._:\/+\-]*$/
const inlineCarrierForm = ref({ name: '', name_en: '' })
const inlineCarrierOpen = ref(false)
const inlineCarrierSaving = ref(false)
const inlineCarrierError = ref('')
const previousShipmentCarrier = ref('')
const openInlineCarrier = () => {
  inlineCarrierForm.value = { name: '', name_en: '' }
  inlineCarrierError.value = ''
  inlineCarrierOpen.value = true
}
const closeInlineCarrier = () => {
  if (!inlineCarrierSaving.value) inlineCarrierOpen.value = false
}
const onShipmentCarrierChanged = () => {
  if (shipmentEditor.value.carrier === '__add_carrier__') {
    shipmentEditor.value.carrier = previousShipmentCarrier.value
    openInlineCarrier()
    return
  }
  applyShipmentCarrierDefault()
  clearShipmentFieldError('carrier')
}
const submitInlineCarrier = async () => {
  if (inlineCarrierSaving.value || !props.canOperateLogistics) return
  inlineCarrierError.value = ''
  const name = inlineCarrierForm.value.name.trim()
  if (!name) { inlineCarrierError.value = '请填写物流商名称。'; return }
  inlineCarrierSaving.value = true
  try {
    const response = await axios.post<{ carrier: CarrierOption }>('/logistics/carriers', {
      name, name_en: inlineCarrierForm.value.name_en.trim() || null,
    }, { headers: { Accept: 'application/json' } })
    const created = response.data.carrier
    if (!created?.value || !created.services?.some(service => service.value === '默认')) {
      throw new Error('新增结果缺少默认服务，请刷新后检查物流商配置。')
    }
    inlineCarrierOptions.value = [...inlineCarrierOptions.value.filter(row => row.value !== created.value), created]
    shipmentEditor.value.carrier = created.value
    applyShipmentCarrierDefault()
    clearShipmentFieldError('carrier')
    clearShipmentFieldError('service')
    inlineCarrierOpen.value = false
  } catch (error) {
    if (axios.isAxiosError(error)) {
      const details = error.response?.data as { message?: string; errors?: Record<string, string[]> } | undefined
      inlineCarrierError.value = details?.errors?.name?.[0] ?? details?.errors?.name_en?.[0] ?? details?.message ?? '添加失败，请重试。'
    } else {
      inlineCarrierError.value = error instanceof Error ? error.message : '添加失败，请重试。'
    }
  } finally {
    inlineCarrierSaving.value = false
  }
}
const clearShipmentFieldError = (field:string) => {
  if (!shipmentFieldErrors.value[field]) return
  const next = { ...shipmentFieldErrors.value }
  delete next[field]
  shipmentFieldErrors.value = next
  if (Object.keys(next).length === 0) shipmentEditorError.value = ''
}
const reportShipmentErrors = (errors:Record<string,string>, action:string) => {
  shipmentFieldErrors.value = errors
  const first = Object.values(errors).find(Boolean) || '请检查物流信息后重试。'
  shipmentEditorError.value = errors.fulfillment || '请修正红色提示的字段后重试。'
  publishGlobalFeedback({
    state:'BLOCKED', title:`${action}未完成`, message:first,
    next:errors.fulfillment
      ? '请核对分仓、审核及订单状态；当前填写内容不会丢失。'
      : '请在当前弹窗修正红色提示字段，已填写的内容不会丢失。',
  })
}
const shipmentLocalErrors = (needsCompleteFields:boolean):Record<string,string> => {
  const draft = shipmentEditor.value
  const errors:Record<string,string> = {}
  if (needsCompleteFields) {
    if (!draft.warehouse_id) errors.warehouse_id = '请选择发货仓库。'
    if (!draft.carrier.trim()) errors.carrier = '请选择物流商。'
    if (!draft.service.trim()) errors.service = '请选择运输 / 服务类型。'
    if (!draft.shipped_at) errors.shipped_at = '请选择发货时间。'
  }
  const tracking = draft.tracking_number.trim()
  if (tracking.length > 128) errors.tracking_number = 'Tracking 最长 128 个字符。'
  else if (tracking && !shipmentTrackingPattern.test(tracking)) errors.tracking_number = shipmentTrackingErrorText
  if (draft.logistics_note.length > 5000) errors.logistics_note = '物流备注不能超过 5000 个字符。'
  return errors
}
const localDateTimeNow = () => {
  const now = new Date()
  const local = new Date(now.getTime() - now.getTimezoneOffset() * 60000)
  return local.toISOString().slice(0, 16)
}
const shipmentEditor = ref<ShipmentEditorDraft>({ warehouse_id: null, carrier: '', service: '', tracking_number: '', shipped_at: localDateTimeNow(), logistics_note: '' })
const shipmentEditorReviewGate = computed(() => {
  const segment = props.order.fulfillment?.segments.find(row => row.order_id === shipmentEditorOrderId.value)
  const saved = segment?.shipment
  const assignedWarehouseId = saved?.warehouse_id
    ?? (shipmentEditorOrderId.value === props.order.id ? props.order.shipment?.warehouse_id : null)
  if (!assignedWarehouseId) {
    return '待分仓：请先完成正式分仓，不能在发货弹窗中直接选择仓库后确认发货。'
  }
  if (shipmentEditor.value.warehouse_id !== assignedWarehouseId) {
    return '发货仓库与已分配仓库不一致，请先完成重新分仓及对应审核。'
  }
  if (saved?.review_required && !saved.review_approved) {
    return saved.review_role === 'Dede'
      ? '等待 Dede 审核：请先进入对应海外仓的「待审核」列表。'
      : '等待国内商务审核：请先进入中国工厂「待审核」列表。'
  }
  return ''
})
const openShipmentEditor = (target: {
  order_id: number
  suffix?: string | null
  erp_order_id?: string | null
  shipment?: { warehouse_id?: number | null; carrier?: string | null; service?: string | null; tracking_number?: string | null; shipped_at?: string | null; logistics_note?: string | null }
}) => {
  shipmentEditorOrderId.value = target.order_id
  shipmentEditorLabel.value = target.suffix ? `${target.suffix} · ${target.erp_order_id ?? ''}` : (target.erp_order_id ?? props.order.erp_order_id ?? '履约')
  const shippedAt = target.shipment?.shipped_at ? String(target.shipment.shipped_at).slice(0, 16) : localDateTimeNow()
  const initialWarehouseId = target.shipment?.warehouse_id ?? null
  const automaticRoute = routeForWarehouse(initialWarehouseId)
  const initialCarrier = target.shipment?.carrier ?? automaticRoute?.carrier ?? ''
  shipmentEditor.value = {
    warehouse_id: initialWarehouseId,
    carrier: initialCarrier,
    service: target.shipment?.service ?? automaticRoute?.service ?? contextualDefaultService(initialCarrier, props.order.address?.country),
    tracking_number: target.shipment?.tracking_number ?? '',
    shipped_at: shippedAt,
    logistics_note: target.shipment?.logistics_note ?? '',
  }
  shipmentEditorError.value = ''
  shipmentFieldErrors.value = {}
  inlineCarrierOpen.value = false
  previousShipmentCarrier.value = initialCarrier
  shipmentEditorOpen.value = true
}
const closeShipmentEditor = () => { if (!shipmentEditorSaving.value) shipmentEditorOpen.value = false }
const saveShipmentDraft = () => {
  if (!props.canOperateLogistics || !shipmentEditorOrderId.value || shipmentEditorSaving.value) return
  const errors = shipmentLocalErrors(false)
  if (Object.keys(errors).length) { reportShipmentErrors(errors, '保存草稿'); return }
  shipmentEditorSaving.value = true
  shipmentEditorError.value = ''
  shipmentFieldErrors.value = {}
  router.post(`/logistics/orders/${shipmentEditorOrderId.value}/draft`, shipmentEditor.value, {
    preserveScroll: true,
    preserveState: true,
    onError: (errors) => reportShipmentErrors(errors, '保存草稿'),
    onFinish: () => { shipmentEditorSaving.value = false },
  })
}
const confirmShipment = async () => {
  if (!props.canOperateLogistics || !shipmentEditorOrderId.value || shipmentEditorSaving.value) return
  // The persisted warehouse/review gate is also checked on the server.
  if (shipmentEditorReviewGate.value) {
    reportShipmentErrors({ fulfillment: shipmentEditorReviewGate.value }, '确认发货')
    return
  }
  const errors = shipmentLocalErrors(true)
  if (Object.keys(errors).length) { reportShipmentErrors(errors, '确认发货'); return }
  shipmentEditorSaving.value = true
  shipmentEditorError.value = ''
  shipmentFieldErrors.value = {}
  try {
    // A JSON request keeps Laravel's HTTP 409 reason inside the modal.
    await axios.post(`/logistics/orders/${shipmentEditorOrderId.value}/ship`,
      shipmentEditor.value, { headers: { Accept: 'application/json' } })
    shipmentEditorOpen.value = false
    router.reload()
  } catch (error) {
    const response = axios.isAxiosError(error) ? error.response : undefined
    const payload = response?.data as { message?:string; errors?:Record<string,string[]> } | undefined
    const fieldErrors:Record<string,string> = {}
    for (const [field, messages] of Object.entries(payload?.errors ?? {})) {
      fieldErrors[field] = Array.isArray(messages) ? (messages[0] ?? '') : String(messages)
    }
    const message = typeof payload?.message === 'string' && payload.message.trim()
      ? payload.message.trim()
      : response?.status === 409 ? '发货状态或审核条件已发生变化，请核对后重试。'
      : response?.status === 403 ? '当前账号没有执行此发货操作的权限。'
      : '确认发货请求失败，请检查网络后重试。'
    reportShipmentErrors(Object.keys(fieldErrors).length ? fieldErrors : { fulfillment: message }, '确认发货')
  } finally {
    shipmentEditorSaving.value = false
  }
}

const replacementOpen = ref(false)
const replacementSubmitting = ref(false)
const replacementReason = ref('lost')
const replacementOriginId = ref<number | null>(null)
const replacementWarehouseId = ref<number | null>(null)
const replacementNote = ref('')
const replacementAddressOverride = ref(false)
const replacementAddress = ref({
  recipient_name: props.order.address?.recipient_name ?? '',
  phone: props.order.address?.phone ?? '',
  country: props.order.address?.country ?? '',
  province_state: props.order.address?.province_state ?? '',
  city: props.order.address?.city ?? '',
  address_line_1: props.order.address?.address_line_1 ?? '',
  address_line_2: props.order.address?.address_line_2 ?? '',
  postal_code: props.order.address?.postal_code ?? '',
})
const replacementQuantities = ref<Record<number, number>>(Object.fromEntries(props.order.items.map(item => [item.id, 0])))
const replacementOriginalSegments = computed(() => (props.order.fulfillment?.segments ?? []).filter(segment => segment.role === 'original' && segment.suffix))
const replacementSelectedItems = computed(() => props.order.items
  .map(item => ({ order_item_id: item.id, quantity: Number(replacementQuantities.value[item.id] ?? 0) }))
  .filter(item => item.quantity > 0))
const replacementReady = computed(() => replacementSelectedItems.value.length > 0 && Boolean(replacementWarehouseId.value) && Boolean(replacementReason.value))
const closeReplacement = () => { replacementOpen.value = false }
const submitReplacement = () => {
  if (!props.canCreateReplacement || !replacementReady.value || replacementSubmitting.value) return
  replacementSubmitting.value = true
  router.post(`/logistics/orders/${props.order.id}/replacement-fulfillments`, {
    reason: replacementReason.value,
    origin_fulfillment_id: replacementOriginId.value,
    warehouse_id: replacementWarehouseId.value,
    note: replacementNote.value || null,
    items: replacementSelectedItems.value,
    address: replacementAddressOverride.value ? replacementAddress.value : null,
  }, {
    preserveScroll: true,
    onSuccess: () => {
      replacementOpen.value = false
      replacementNote.value = ''
      replacementOriginId.value = null
      replacementWarehouseId.value = null
      replacementQuantities.value = Object.fromEntries(props.order.items.map(item => [item.id, 0]))
    },
    onFinish: () => { replacementSubmitting.value = false },
  })
}

const orderDetailRoot = ref<HTMLElement | null>(null)
// The identity header is always fixed; business panels can be moved/collapsed per staff browser.
const orderSections = [
  { id:'order-section-overview', label:'概览' },
  { id:'order-section-fulfillment', label:'履约状态' },
  { id:'order-section-flags', label:'辅助标记' },
  { id:'order-section-inventory', label:'库存分布' },
  { id:'order-section-order-info', label:'订单信息' },
  { id:'order-section-address', label:'收件与地址' },
  { id:'order-section-items', label:'订单商品' },
  { id:'order-section-packaging', label:'包装与重量' },
  { id:'order-section-notes', label:'内部备注' },
  { id:'order-section-audit', label:'操作记录' },
] as const
type SectionId = (typeof orderSections)[number]['id']
const defaultPanelOrder: SectionId[] = orderSections.slice(1).map(section => section.id)
const page = usePage()
const staffKey = String((page.props.auth as {user?:{id?:number|string}} | undefined)?.user?.id ?? 'local')
const layoutStorageKey = 'byl:erp:order-detail:v1.1:panels:' + staffKey
const panelOrder = ref<SectionId[]>([...defaultPanelOrder])
const collapsedSections = ref<SectionId[]>(['order-section-packaging'])
const draggingSection = ref<SectionId | null>(null)
const visibleOrderSections = ref<Array<(typeof orderSections)[number]>>([])
const activeOrderSection = ref<SectionId>('order-section-overview')
const sectionIndex = (id: SectionId):number => panelOrder.value.indexOf(id)
const sectionVisualOrder = (id: SectionId):number => sectionIndex(id) * 10 + 10
const isSectionCollapsed = (id: SectionId):boolean => collapsedSections.value.includes(id)
const lookupOrderSection = (id: string) => orderDetailRoot.value?.querySelector<HTMLElement>(`[id="${id}"]`)
const sortVisibleOrderSections = () => {
  visibleOrderSections.value = orderSections
    .filter(section => Boolean(lookupOrderSection(section.id)))
    .sort((a,b) => (a.id === 'order-section-overview' ? -1 : b.id === 'order-section-overview' ? 1 : sectionIndex(a.id) - sectionIndex(b.id)))
}
const savePanelLayout = () => {
  try {
    window.localStorage.setItem(layoutStorageKey, JSON.stringify({order:panelOrder.value,collapsed:collapsedSections.value}))
  } catch { /* Private browsing or blocked storage: controls still work for this visit. */ }
}
const restorePanelLayout = () => {
  try {
    const raw = window.localStorage.getItem(layoutStorageKey)
    if (!raw) return
    const stored:unknown = JSON.parse(raw)
    if (!stored || typeof stored !== 'object') return
    const layout = stored as {order?:unknown,collapsed?:unknown}
    if (Array.isArray(layout.order)) {
      const valid = layout.order.filter((id:unknown):id is SectionId => typeof id === 'string' && defaultPanelOrder.includes(id as SectionId))
      panelOrder.value = [...new Set(valid),...defaultPanelOrder.filter(id => !valid.includes(id))]
    }
    if (Array.isArray(layout.collapsed)) {
      collapsedSections.value = layout.collapsed.filter((id:unknown):id is SectionId =>
        typeof id === 'string' && defaultPanelOrder.includes(id as SectionId))
    }
  } catch { /* Ignore invalid/blocked local preferences, keep safe defaults. */ }
}
const toggleSection = (id: SectionId) => {
  collapsedSections.value = isSectionCollapsed(id)
    ? collapsedSections.value.filter(value => value !== id)
    : [...collapsedSections.value,id]
  savePanelLayout()
}
const reorderSection = (source: SectionId, target: SectionId) => {
  if (source === target || source === 'order-section-overview' || target === 'order-section-overview') return
  if (!panelOrder.value.includes(source) || !panelOrder.value.includes(target)) return
  const next = panelOrder.value.filter(id => id !== source)
  next.splice(next.indexOf(target),0,source)
  panelOrder.value = next
  sortVisibleOrderSections()
  savePanelLayout()
}
const moveSection = (id: SectionId, direction: -1|1) => {
  const index = sectionIndex(id)
  const other = panelOrder.value[index+direction]
  if (!other) return
  const next = [...panelOrder.value]
  next[index] = other
  next[index+direction] = id
  panelOrder.value = next
  sortVisibleOrderSections()
  savePanelLayout()
}
const startPanelDrag = (event:DragEvent,id:SectionId) => {
  draggingSection.value = id
  event.dataTransfer?.setData('text/plain',id)
  if (event.dataTransfer) event.dataTransfer.effectAllowed = 'move'
}
const dropPanel = (target:SectionId) => {
  if (draggingSection.value) reorderSection(draggingSection.value,target)
  draggingSection.value = null
}
const endPanelDrag = () => { draggingSection.value = null }
const updateActiveOrderSection = () => {
  if (!visibleOrderSections.value.length) return
  const scrollHeight = document.scrollingElement?.scrollHeight ?? document.documentElement.scrollHeight
  if (scrollHeight > window.innerHeight && window.scrollY + window.innerHeight >= scrollHeight - 12) {
    activeOrderSection.value = visibleOrderSections.value[visibleOrderSections.value.length - 1].id
    return
  }
  let current: SectionId = visibleOrderSections.value[0].id
  for (const section of visibleOrderSections.value) {
    const target = lookupOrderSection(section.id)
    if (target && target.getBoundingClientRect().top <= 148) current = section.id
  }
  activeOrderSection.value = current
}
const syncOrderSections = () => {
  sortVisibleOrderSections()
  updateActiveOrderSection()
}
const jumpToOrderSection = async (id: SectionId) => {
  if (id !== 'order-section-overview' && isSectionCollapsed(id)) {
    toggleSection(id)
    await nextTick()
  }
  const target = lookupOrderSection(id)
  if (!target) return
  activeOrderSection.value = id
  target.scrollIntoView({ behavior: 'smooth', block: 'start' })
}
onMounted(async () => {
  restorePanelLayout()
  await nextTick()
  syncOrderSections()
  window.addEventListener('scroll', updateActiveOrderSection, { passive: true })
  window.addEventListener('resize', updateActiveOrderSection)
})
watch(() => props.order.items.length, async () => {
  await nextTick()
  syncOrderSections()
})
watch(showAllocationInventory, async () => {
  await nextTick()
  syncOrderSections()
})
onBeforeUnmount(() => {
  window.removeEventListener('scroll', updateActiveOrderSection)
  window.removeEventListener('resize', updateActiveOrderSection)
})

</script>

<template>
  <Head :title="`${order.erp_order_id ?? '—'} · BYL ERP`" />
  <AuthenticatedLayout :title="`订单 ${order.erp_order_id ?? '—'}`" :breadcrumbs="breadcrumbs">
    <div ref="orderDetailRoot" class="erp-form-page ord-compact-v1" :class="{ 'ord-view-mode': !editMode, 'ord-edit-mode': editMode }">
      <div class="ord-detail-layout">
        <aside class="ord-detail-nav-rail" aria-label="订单模块快捷导航">
          <nav class="ord-detail-nav" aria-label="订单模块">
            <span class="ord-detail-nav-caption">快捷定位</span>
            <button v-for="section in visibleOrderSections" :key="section.id" type="button"
              class="ord-detail-nav-item" :class="{ 'is-active': activeOrderSection === section.id }"
              :aria-current="activeOrderSection === section.id ? 'location' : undefined"
              @click="jumpToOrderSection(section.id)">{{ section.label }}</button>
            <button v-if="visibleOrderSections.length" type="button" class="ord-detail-nav-top"
              aria-label="返回订单顶部" @click="jumpToOrderSection('order-section-overview')">↑ 返回顶部</button>
          </nav>
        </aside>
      <div class="erp-form-content">

        <div id="order-section-overview" class="erp-form-header-row">
          <div>
            <p class="ord-kicker">{{ displayedOrderKind }}</p>
            <h1 class="erp-form-title">{{ order.erp_order_id ?? '—' }}</h1>
            <p v-if="editMode" class="erp-form-subtitle">{{ isDerivedOrder ? (canEditReplacementItems ? '可调整未提交仓库的补发商品及收件地址；不改变原订单及销售金额。' : '子订单仅编辑收件与地址；SKU、金额及履约信息保持不变。') : '人工确认后可直接保存商品变更。' }}</p>
          </div>
          <div class="erp-form-header-actions page-header-actions">
            <details v-if="nativeMailLinks?.length" class="erp-btn erp-btn-secondary">
              <summary>关联邮件（{{nativeMailLinks.length}}）</summary>
              <div class="grid gap-2 mt-2"><a v-for="mail in nativeMailLinks" :key="mail.id" :href="mail.url" target="_blank" rel="noopener noreferrer">{{mail.subject||'(无主题)'}}</a></div>
            </details>
            <Link v-if="ticketWorkbenchUrl" :href="ticketWorkbenchUrl" class="erp-btn erp-btn-secondary">关联工单</Link>
            <div class="ord-adjacent-navigation" role="group" aria-label="订单快速切换">
              <button type="button" class="erp-btn erp-btn-secondary ord-nav-icon-btn" data-testid="order-previous"
                :disabled="!orderNavigation?.previous_url || editMode || adjacentNavigationPending"
                title="上一单" aria-label="上一单" @click="goToAdjacentOrder(orderNavigation?.previous_url)">↑</button>
              <button type="button" class="erp-btn erp-btn-secondary ord-nav-icon-btn" data-testid="order-next"
                :disabled="!orderNavigation?.next_url || editMode || adjacentNavigationPending"
                title="下一单" aria-label="下一单" @click="goToAdjacentOrder(orderNavigation?.next_url)">↓</button>
            </div>
            <button v-if="editMode" type="button" class="erp-btn erp-btn-secondary" @click="cancelEdit">取消编辑</button>
            <a v-if="order.fulfillment_parent" :href="order.fulfillment_parent.url" class="erp-btn erp-btn-secondary" data-testid="derived-parent-link" title="返回原始订单">原单 · {{ order.fulfillment_parent.erp_order_id }}</a>
            <a :href="basePath" class="erp-btn erp-btn-secondary" data-testid="order-list-link" title="返回订单列表">列表</a>
            <a v-if="canViewProfit && !isKol" :href="`/accounting/order-costs/${order.id}`" class="erp-btn erp-btn-secondary" data-testid="order-profit-link" title="查看订单成本利润公式">财务</a>
            <a v-if="isKol && kolProfile" :href="kolProfile.url" class="erp-btn erp-btn-secondary" data-testid="kol-profile-link">查看关联网红 ↗</a>
            <a v-if="wooAdminEditUrl && !isKol" :href="wooAdminEditUrl" target="_blank" rel="noopener noreferrer" class="erp-btn erp-btn-secondary" data-testid="woo-admin-order-link">网站 →</a>
            <a v-if="canCreateProcurement && !order.procurement_order" :href="`/purchase/orders/from-order/${order.id}/create`" class="erp-btn erp-btn-primary">创建采购订单</a>
            <a v-if="order.procurement_order" :href="`/purchase/orders/${order.procurement_order.id}`" class="erp-btn erp-btn-secondary">查看采购订单 · {{ order.procurement_order.procurement_number }}</a>
            <button v-if="!editMode && canEditOrder" type="button" class="erp-btn erp-btn-primary" data-testid="order-edit" aria-label="编辑订单" @click="enterEditMode">✍️编辑</button>
            <button v-else-if="editMode && canEditOrder" type="button" class="erp-btn erp-btn-primary" :disabled="form.processing" @click="submit">保存订单</button>
            <button v-if="editMode && canTrashOrder" type="button" class="erp-btn erp-btn-secondary text-red-700" data-testid="move-to-trash" @click="trashConfirmOpen = true">移至回收站</button>
          </div>
        </div>

        <section v-if="order.domestic_reject_reason" class="ord-domestic-reject-alert" role="status">
          <strong>国内商务驳回 · 待 Vita 重新分仓</strong>
          <span>{{ order.domestic_reject_reason }}</span>
          <small v-if="order.domestic_rejected_at">驳回时间：{{ order.domestic_rejected_at }}</small>
        </section>

        <div v-if="trashConfirmOpen && editMode && canTrashOrder" class="fixed inset-0 z-50 flex items-center justify-center bg-black/40" role="dialog" aria-modal="true" aria-label="确认移至回收站">
          <div class="bg-white rounded-lg shadow-xl p-6 w-full max-w-md">
            <h2 class="text-lg font-semibold">移至回收站？</h2>
            <p class="my-3">订单 {{ order.erp_order_id }} 将从普通订单列表隐藏，管理员可恢复；物流、库存及财务记录不会清除。未保存的编辑不会自动保存。</p>
            <div class="flex justify-end gap-3">
              <button type="button" class="erp-btn erp-btn-secondary" :disabled="trashSubmitting" @click="trashConfirmOpen = false">取消</button>
              <button type="button" class="erp-btn erp-btn-secondary text-red-700" :disabled="trashSubmitting" @click="submitTrash">确认移至回收站</button>
            </div>
          </div>
        </div>

        <!-- Identity strip -->
        <div class="ord-identity-strip">
          <div class="ord-identity-main">
            <span class="ord-identity-number">{{ order.erp_order_id ?? '—' }}</span><OrderWorkflowStatusPill v-if="order.workflow_status_projection" :order-id="order.id" :projection="order.workflow_status_projection" :revision="order.workflow_revision" :can-edit="Boolean(order.can_edit_workflow_status)" :can-manage-auxiliary="canManageAuxiliary" :options="order.workflow_status_options ?? workflowStatusOptions" />
            <span class="ord-identity-badge ord-source-order-number" data-testid="source-order-number">源订单号：{{ order.external_order_number || '未记录' }}</span>
            <span v-if="order.source_order_status || order.source_type === 'woocommerce'" class="ord-identity-badge ord-source-order-status" :title="order.source_order_status_modified_at ? `网站状态更新时间：${order.source_order_status_modified_at}` : '尚无网站状态同步记录'" data-testid="source-order-status">网站真实状态：{{ order.source_order_status || '未同步' }}</span>
            <span class="ord-identity-badge">{{ displayedOrderKind }}</span>
            <span class="ord-identity-badge ord-badge-muted">{{ displayedSourceLabel }}</span>
            <span class="ord-identity-badge ord-badge-status">{{ order.order_status_label }}</span>
            <span v-if="isCollaborationOrder" class="ord-identity-badge">发货通知：{{ order.shipment_notification_status }}</span>
            <button v-if="canManageShipmentNotifications && order.shipment_notification_status === '未通知'" type="button" class="erp-btn erp-btn-secondary" :disabled="notificationBusy" @click="setShipmentNotification(true)">标记已通知</button>
            <button v-if="canManageShipmentNotifications && order.shipment_notification_status === '已通知'" type="button" class="erp-btn erp-btn-secondary" :disabled="notificationBusy" @click="setShipmentNotification(false)">撤销已通知</button>
            <span class="ord-identity-owner">负责人：{{ order.owner?.name ?? '—' }}</span>
          </div>

        </div>

        <div class="erp-form-card ord-route-panel" data-testid="order-warehouse-route-panel">
          <strong>订单所属分仓</strong>
          <OrderWarehouseRouteSelect v-if="order.routing_warehouse"
            :order-id="order.id" :projection="order.routing_warehouse"
            :options="warehouseRouteOptions ?? []" :can-edit="Boolean(canEditWarehouseRoute)" />
          <small>决定订单出现在哪个仓库工作台；实际发货仍由履约模块确认</small>
        </div>

        <!-- Card 1: 履约状态 (always read-only) -->
        <div id="order-section-fulfillment" class="erp-form-card ord-sortable-panel" :style="{ order: sectionVisualOrder('order-section-fulfillment') }" :class="{ 'ord-section-collapsed': isSectionCollapsed('order-section-fulfillment'), 'ord-panel-dragging': draggingSection === 'order-section-fulfillment' }" @dragover.prevent @drop.prevent="dropPanel('order-section-fulfillment')">

          <div class="ord-fulfillment-heading">

            <div class="ord-fulfillment-title-row ord-section-header">
              <h2 class="erp-form-card-title">履约状态</h2>
              <span v-if="hasFulfillmentTable" class="ord-split-badge">{{ fulfillmentBadgeLabel }}</span>
              <div class="ord-section-controls">
            <button type="button" class="ord-section-drag" draggable="true" aria-label="拖动履约状态排序" title="按住拖动调整顺序；键盘 Alt+↑/↓ 排序"
              @dragstart="startPanelDrag($event,'order-section-fulfillment')" @dragend="endPanelDrag"
              @keydown.alt.up.prevent="moveSection('order-section-fulfillment',-1)" @keydown.alt.down.prevent="moveSection('order-section-fulfillment',1)">⠿</button>
            <button type="button" class="ord-section-toggle" :aria-label="isSectionCollapsed('order-section-fulfillment') ? '展开履约状态' : '折叠履约状态'"
              :aria-expanded="!isSectionCollapsed('order-section-fulfillment')" @click="toggleSection('order-section-fulfillment')">{{ isSectionCollapsed('order-section-fulfillment') ? '▸' : '▾' }}</button>
          </div>
            </div>
            <div class="ord-fulfillment-actions" data-testid="fulfillment-actions">
              <button v-if="allocationUi?.reallocation_token" type="button" class="erp-btn erp-btn-secondary ord-fulfillment-cta ord-revoke-allocation" data-testid="revoke-allocation" :disabled="revokeAllocationBusy" @click="revokeAllocation">{{ revokeAllocationBusy ? '撤销中…' : '撤销分仓' }}</button>
              <template v-if="hasFulfillmentTable">
                <button v-for="segment in pendingFulfillmentSegments" :key="`ship-${segment.order_id}`" type="button" class="erp-btn erp-btn-primary ord-fulfillment-cta" @click="openShipmentEditor(segment)">{{ segment.suffix ? `${segment.suffix} · ` : '' }}{{ canOperateLogistics ? '履约发货' : '查看履约' }}</button>
                <button v-for="segment in reopenFulfillmentSegments" v-if="canReopenShipment" :key="`reopen-${segment.order_id}`" type="button" class="erp-btn erp-btn-secondary ord-fulfillment-cta" @click="reopenFulfillment(segment.order_id)">{{ segment.suffix ? `${segment.suffix} · ` : '' }}重新发货</button>
              </template>
              <template v-else>
                <button v-if="allocationUi?.can_staff_transfer && order.fulfillment?.segments?.[0]?.can_request_unsubmitted_transfer" type="button" class="erp-btn erp-btn-secondary ord-fulfillment-cta" @click="openPartialReallocation(order.fulfillment.segments[0])">原单改仓</button>
                <button v-if="singleShipmentPending" type="button" class="erp-btn erp-btn-primary ord-fulfillment-cta" @click="openShipmentEditor({ order_id: order.id, erp_order_id: order.erp_order_id, shipment: order.shipment ?? undefined })">{{ canOperateLogistics ? '履约发货' : '查看履约' }}</button>
                <button v-else-if="canReopenShipment && ['shipped', 'completed'].includes(order.shipment?.shipment_status ?? '')" type="button" class="erp-btn erp-btn-secondary ord-fulfillment-cta" @click="reopenFulfillment(order.id)">重新发货</button>
              </template>
              <button v-if="canCreateReplacement" type="button" class="erp-btn erp-btn-secondary ord-fulfillment-cta" @click="replacementOpen = true">+ 新增补发</button>
            </div>

          </div>

          <template v-if="hasFulfillmentTable">
            <div class="ord-fulfillment-summary">
              <div>
                <strong>{{ fulfillmentAggregateLabel }}</strong>
                <span>{{ fulfillmentProgressLabel }}</span>
              </div>
              <span v-if="order.fulfillment?.has_exception" class="ord-fulfillment-alert">存在异常履约</span>
              <small>网站同步：{{ order.manual_sync?.status ?? '未进入队列' }}</small>
            </div>
            <div class="ord-fulfillment-table-wrap">
              <table class="ord-fulfillment-table">
                <thead>
                  <tr>
                    <th>履约</th>
                    <th>订单联络人</th>
                    <th>商品</th>
                    <th>仓库</th>
                    <th>状态</th>
                    <th>物流商 / 渠道</th>
                    <th>追踪号</th>
                    <th>操作</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="segment in order.fulfillment?.segments ?? []" :key="segment.order_id">
                    <td>
                      <div class="ord-fulfillment-segment-id" :class="{ replacement: segment.role === 'replacement' }">
                        <strong>{{ segment.suffix ?? '—' }}</strong>
                        <small>{{ segment.erp_order_id ?? '—' }}</small>
                        <span class="ord-segment-role" :class="segment.role">{{ segment.role_label }}<template v-if="segment.reason_label"> · {{ segment.reason_label }}</template></span>
                        <small v-if="segment.origin_erp_order_id">关联 {{ segment.origin_erp_order_id }}</small>
                      </div>
                    </td>
                    <td>{{ segment.contact_user_name ?? order.contact_user_name ?? '未分配' }}</td>
                    <td>
                      <div class="ord-fulfillment-items">
                        <div v-for="item in segment.items" :key="item.id">
                          <strong>{{ item.sku || item.product_summary || '未绑定 SKU' }}</strong>
                          <span>× {{ item.quantity }}</span>
                        </div>
                      </div>
                    </td>
                    <td>{{ segment.shipment.warehouse_name ?? '未选择' }}</td>
                    <td><span class="ord-segment-status" :class="`status-${segment.shipment.shipment_status}`">{{ segment.cost_review_status==='cost_review_pending'?'费用待审核':segment.cost_review_status==='cost_review_child_returned'?'费用审核驳回 · 暂停发货':segment.shipment.status_label }}</span><small v-if="segment.cost_review_status==='cost_review_child_returned'">{{ segment.cost_review_note }}</small></td>
                    <td>
                      <div class="ord-carrier-service">
                        <strong>{{ carrierDisplay(segment.shipment.carrier) }}</strong>
                        <small>{{ segment.shipment.service ?? '—' }}</small>
                      </div>
                    </td>
                    <td><TrackingNumber :value="segment.shipment.tracking_number" :carrier="segment.shipment.carrier" /></td>
                    <td>
                      <div class="ord-fulfillment-row-actions">
                        <button v-if="(allocationUi?.can_partial_reallocate && segment.can_reallocate)||(allocationUi?.can_staff_transfer && segment.can_request_unsubmitted_transfer)" type="button" class="erp-btn erp-btn-secondary ord-ship-action" @click="openPartialReallocation(segment)">调整分仓</button>
                        <span v-else>—</span>
                      </div>
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>
          </template>

          <template v-else>
            <div class="ord-fulfillment-grid">
              <div class="ord-fulfillment-item">
                <small class="ord-fulfillment-label">发货状态</small>
                <strong class="ord-fulfillment-value">{{ shipmentStatusLabel }}</strong>
              </div>
              <div class="ord-fulfillment-item">
                <small class="ord-fulfillment-label">发货仓库</small>
                <strong class="ord-fulfillment-value">{{ order.shipment?.warehouse_name ?? '未选择' }}</strong>
              </div>
              <div class="ord-fulfillment-item">
                <small class="ord-fulfillment-label">物流商</small>
                <strong class="ord-fulfillment-value">{{ carrierDisplay(order.shipment?.carrier) }}</strong>
              </div>
              <div class="ord-fulfillment-item">
                <small class="ord-fulfillment-label">运输 / 服务类型</small>
                <strong class="ord-fulfillment-value">{{ order.shipment?.service ?? '—' }}</strong>
              </div>
              <div class="ord-fulfillment-item">
                <small class="ord-fulfillment-label">追踪号</small>
                <TrackingNumber :value="order.shipment?.tracking_number" :carrier="order.shipment?.carrier" />
              </div>
              <div class="ord-fulfillment-item">
                <small class="ord-fulfillment-label">网站同步</small>
                <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
                  <strong class="ord-fulfillment-value">{{ order.manual_sync?.status ?? '未进入队列' }}</strong>
                  <button v-if="canForceTrackingSync" type="button" class="erp-btn erp-btn-secondary" style="padding:3px 8px;min-height:26px;font-size:12px" :disabled="trackingSyncPending || !order.shipment?.tracking_number" @click="forceTrackingSync">{{ trackingSyncPending ? '同步中' : '同步' }}</button>
                </div>
                <small v-if="trackingSyncFeedback" role="status">{{ trackingSyncFeedback }}</small>
              </div>
            </div>


          </template>
          <TrackingTimeline :parcels="deliveryTracking ?? []" />
          <div v-if="actualShipmentCosts && actualShipmentCosts.shipment_count" class="ord-fulfillment-table-wrap" data-testid="actual-shipment-cost-summary" style="margin-top:12px">
            <h3 class="erp-form-card-title">{{actualShipmentCosts.is_parent?'实际物流费用汇总':'本子订单实际物流费用'}}</h3>
            <div class="ord-fulfillment-grid">
              <div v-for="(cost,currency) in actualShipmentCosts.native_totals" :key="currency" class="ord-fulfillment-item">
                <small class="ord-fulfillment-label">{{currency}} 已记录费用</small>
                <strong class="ord-fulfillment-value">{{cost.total}}</strong>
                <small>运费 {{cost.shipping}} · 已记录出库费 {{cost.handling}}</small>
              </div>
            </div>
            <small v-if="actualShipmentCosts.missing_freight_count" class="ord-inventory-help">仍有 {{actualShipmentCosts.missing_freight_count}} 笔实际发货未匹配完整运费；以上仅为已记录费用，不是最终总成本。</small>
            <table class="ord-fulfillment-table">
              <thead><tr><th>发货订单</th><th>仓库</th><th>物流单号</th><th>实际运费</th><th>实际出库费</th></tr></thead>
              <tbody><tr v-for="r in actualShipmentCosts.rows" :key="r.shipment_id">
                <td><a :href="'/orders/'+r.order_id">{{r.order_number||'—'}}</a><small v-if="r.role==='replacement'"> · 补发</small></td>
                <td>{{r.warehouse||'—'}}</td><td>{{r.tracking||'待核对'}}</td>
                <td>{{r.shipping?r.shipping.currency+' '+r.shipping.amount:'待核对'}}</td>
                <td>{{r.handling?r.handling.currency+' '+r.handling.amount:'未记录'}}</td>
              </tr></tbody>
            </table>
            <small class="ord-inventory-help">按真实运单汇总原币金额，不重复入账；不同币种分别列出。</small>
          </div>
        </div>

        <!-- Operational markers: explicit human marks, not a second Order status -->
        <div id="order-section-flags" class="erp-form-card ord-sortable-panel" :style="{ order: sectionVisualOrder('order-section-flags') }" :class="{ 'ord-section-collapsed': isSectionCollapsed('order-section-flags'), 'ord-panel-dragging': draggingSection === 'order-section-flags' }" @dragover.prevent @drop.prevent="dropPanel('order-section-flags')">
          <div class="ord-section-header">
          <h2 class="erp-form-card-title">辅助标记</h2>
          <div class="ord-section-controls">
            <button type="button" class="ord-section-drag" draggable="true" aria-label="拖动辅助标记排序" title="按住拖动调整顺序；键盘 Alt+↑/↓ 排序"
              @dragstart="startPanelDrag($event,'order-section-flags')" @dragend="endPanelDrag"
              @keydown.alt.up.prevent="moveSection('order-section-flags',-1)" @keydown.alt.down.prevent="moveSection('order-section-flags',1)">⠿</button>
            <button type="button" class="ord-section-toggle" :aria-label="isSectionCollapsed('order-section-flags') ? '展开辅助标记' : '折叠辅助标记'"
              :aria-expanded="!isSectionCollapsed('order-section-flags')" @click="toggleSection('order-section-flags')">{{ isSectionCollapsed('order-section-flags') ? '▸' : '▾' }}</button>
          </div>
          </div>
          <p class="ord-inventory-help">异常和缺货为真实核心状态，操作后进入对应主队列；运输关注、退货关注仅为辅助备注，不等于真实发货或退货完成。中国工厂缺货需商务审核，海外仓需 Dede 审核。取消订单不会自动退款或更改网站状态。实际发货仍由上方履约操作确认。</p>
          <div class="ord-marker-row">
            <button v-for="marker in operationalMarkerOptions" :key="marker.key" type="button" class="erp-btn erp-btn-secondary ord-marker" :class="{ active: markerActive(marker.key) }" :disabled="markerDisabled(marker.key)" :title="marker.key==='stockout' && isDomesticFactory && markerActive(marker.key) ? '已在国内缺货单；请在缺货列表确认已到货' : undefined" @click="toggleMarker(marker.key)">{{ markerActive(marker.key) ? '✓ ' : '' }}{{ marker.label }}</button>
            <button v-if="canEditWorkflowStatus && order.order_kind === 'customer'" type="button" class="erp-btn erp-btn-secondary ord-marker" :disabled="coreStatusSaving || order.workflow_status_projection?.code === 'cancelled'" @click="changeCoreStatus('cancelled')">取消订单</button>
            <button type="button" class="erp-btn erp-btn-secondary ord-marker" :disabled="!canArchiveOrder || archiveBusy" :aria-label="directlyArchived ? '订单已归档' : '归档订单'" @click="archiveOrder">{{ directlyArchived ? '已归档' : '归档订单' }}</button>
          </div>
          <p v-if="operationallyArchived" class="ord-operational-archive-warning" role="status">运营归档：已退出分配、发货和仓库操作序列。财务、物流、同步和历史记录仍予保留。</p>
        </div>

        <div v-if="allocationUi?.status === 'submitted' && allocationUi.can_reallocate && !reallocationOpen" class="ord-allocation-reopen-bar" :style="{ order: sectionVisualOrder('order-section-inventory') - 1 }">
          <div>
            <strong>分仓已提交 · 尚未进入实际物流</strong>
            <span>当前方案仍可调整；重新分仓会重建尚未发货的履约单，不会新增商业订单。</span>
          </div>
          <button type="button" class="erp-btn erp-btn-secondary" @click="reallocationOpen = true">重新分仓</button>
        </div>

        <!-- Inventory distribution: planning or explicitly reopened re-allocation only. -->
        <section v-if="showAllocationInventory" id="order-section-inventory" class="ord-section-group ord-sortable-panel ord-inventory-group"
          :style="{ order: sectionVisualOrder('order-section-inventory') }"
          :class="{ 'ord-section-collapsed': isSectionCollapsed('order-section-inventory'), 'ord-panel-dragging': draggingSection === 'order-section-inventory' }"
          @dragover.prevent @drop.prevent="dropPanel('order-section-inventory')">
          <div class="ord-section-header">
            <h2 class="erp-form-card-title">库存分布</h2>
            <div class="ord-section-controls">
            <button type="button" class="ord-section-drag" draggable="true" aria-label="拖动库存分布排序" title="按住拖动调整顺序；键盘 Alt+↑/↓ 排序"
              @dragstart="startPanelDrag($event,'order-section-inventory')" @dragend="endPanelDrag"
              @keydown.alt.up.prevent="moveSection('order-section-inventory',-1)" @keydown.alt.down.prevent="moveSection('order-section-inventory',1)">⠿</button>
            <button type="button" class="ord-section-toggle" :aria-label="isSectionCollapsed('order-section-inventory') ? '展开库存分布' : '折叠库存分布'"
              :aria-expanded="!isSectionCollapsed('order-section-inventory')" @click="toggleSection('order-section-inventory')">{{ isSectionCollapsed('order-section-inventory') ? '▸' : '▾' }}</button>
          </div>
          </div>
        <div v-for="item in order.items" :key="`inventory-${item.id}`" class="erp-form-card ord-inventory-card">
          <h2 class="erp-form-card-title">{{ item.sku || '未绑定 SKU' }} 库存分布</h2>
          <div class="ord-inventory-table-wrap">
            <table class="ord-inventory-table">
              <thead>
                <tr>
                  <th>仓库</th>
                  <th>SKU</th>
                  <th>是否有货</th>
                  <th>可用库存</th>
                  <th>QOH</th>
                  <th>Reserved</th>
                  <th>备注</th>
                  <th v-if="allocationUi">分仓</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="row in inventoryAvailability?.[item.product_id ?? 0] ?? []" :key="row.warehouse_id">
                  <td class="ord-inventory-warehouse-name">{{ row.warehouse_name }}</td>
                  <td class="ord-inventory-sku-value">{{ item.sku || '—' }}</td>
                  <td>
                    <span class="ord-stock-status" :class="row.quantity_available === null ? 'unknown' : row.quantity_available > 0 ? 'in-stock' : 'out-of-stock'">
                      <span class="ord-stock-status-icon">{{ row.quantity_available === null ? '?' : row.quantity_available > 0 ? '✓' : '×' }}</span>
                      {{ row.quantity_available === null ? '未知' : row.quantity_available > 0 ? '有货' : '无货' }}
                    </span>
                  </td>
                  <td>{{ row.quantity_available ?? '—' }}</td>
                  <td>{{ row.quantity_on_hand ?? '—' }}</td>
                  <td>{{ row.quantity_reserved ?? '—' }}</td>
                  <td class="ord-inventory-note">{{ row.quantity_available === null ? '未建立 SKU 权威库存' : '—' }}</td>
                  <td v-if="allocationUi" class="ord-allocation-cell">
                    <label v-if="allocationEditing && !allocationUi.requires_full_flow && allocationSelectable(row.warehouse_id)" class="ord-allocation-choice" :class="{ selected: allocationSelected(item.id) === row.warehouse_id }">
                      <input type="radio" :name="`allocation-${item.id}`" :checked="allocationSelected(item.id) === row.warehouse_id" @change="selectAllocationWarehouse(item.id, row.warehouse_id)">
                      <span>{{ allocationSelected(item.id) === row.warehouse_id ? '已选' : '选择' }}</span>
                      <small v-if="allocationRecommended(item.id, row.warehouse_id)">推荐</small>
                    </label>
                    <span v-else-if="allocationUi.status === 'submitted' && allocationUi.selected_warehouse_ids?.[item.id] === row.warehouse_id" class="ord-allocation-fixed">✓ 已选仓库</span>
                    <span v-else-if="allocationRecommended(item.id, row.warehouse_id)" class="ord-allocation-recommended">推荐</span>
                    <span v-else>—</span>
                  </td>
                </tr>
                <tr v-if="(inventoryAvailability?.[item.product_id ?? 0] ?? []).length === 0">
                  <td :colspan="allocationUi ? 8 : 7" class="ord-inventory-empty">暂无仓库库存数据</td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>

        <SelectedAllocationCost v-if="allocationEditing&&!allocationUi?.requires_full_flow" :quote="quickCost" :loading="quickCostLoading" :error="quickCostError" @refresh="quickCostRefresh++" />
        <div v-if="allocationUi?.status === 'pending' || (allocationUi?.can_reallocate && reallocationOpen)" class="ord-allocation-action-bar">
          <div>
            <strong>{{ allocationUi?.status === 'submitted' ? '重新分仓' : '待分仓' }} · {{ allocationSelectedCount }}/{{ order.items.length }} SKU 已选择</strong>
            <span v-if="allocationUi.requires_full_flow">该订单包含 gift，需要选择实际履约 SKU。</span>
            <span v-else>库存表即仓库选择器；提交后这里变为只读“已选仓库”。</span>
          </div>
          <div class="ord-allocation-actions">
            <button v-if="allocationUi?.status === 'submitted'" type="button" class="erp-btn erp-btn-secondary" @click="reallocationOpen = false">取消调整</button>
            <a v-else :href="allocationUi.full_allocation_url" class="erp-btn erp-btn-secondary">完整分仓</a>
            <button v-if="!allocationUi.requires_full_flow" type="button" class="erp-btn erp-btn-primary" :disabled="!allocationReady || allocationSubmitting || quickCostLoading" @click="submitAllocation">{{ allocationSubmitting ? '提交中…' : quickCostLoading ? '正在计算费用…' : quickCost?.requires_confirmation ? '确认费用并分仓' : (quickCost||quickCostError) ? '费用未知 · 继续分仓' : allocationUi?.status === 'submitted' ? '确认重新分仓' : allocationMatchesRecommendation ? '采用推荐并提交分仓' : '确认分仓' }}</button>
          </div>
        </div>
        <p v-if="allocationError" class="ord-allocation-error" role="alert">{{ allocationError }}</p>

        </section>

        <!-- Card 2: 订单信息 -->
        <div id="order-section-order-info" class="erp-form-card ord-sortable-panel" :style="{ order: sectionVisualOrder('order-section-order-info') }" :class="{ 'ord-section-collapsed': isSectionCollapsed('order-section-order-info'), 'ord-panel-dragging': draggingSection === 'order-section-order-info' }" @dragover.prevent @drop.prevent="dropPanel('order-section-order-info')">
          <div class="ord-section-header">
          <h2 class="erp-form-card-title">订单信息</h2>
          <div class="ord-section-controls">
            <button type="button" class="ord-section-drag" draggable="true" aria-label="拖动订单信息排序" title="按住拖动调整顺序；键盘 Alt+↑/↓ 排序"
              @dragstart="startPanelDrag($event,'order-section-order-info')" @dragend="endPanelDrag"
              @keydown.alt.up.prevent="moveSection('order-section-order-info',-1)" @keydown.alt.down.prevent="moveSection('order-section-order-info',1)">⠿</button>
            <button type="button" class="ord-section-toggle" :aria-label="isSectionCollapsed('order-section-order-info') ? '展开订单信息' : '折叠订单信息'"
              :aria-expanded="!isSectionCollapsed('order-section-order-info')" @click="toggleSection('order-section-order-info')">{{ isSectionCollapsed('order-section-order-info') ? '▸' : '▾' }}</button>
          </div>
          </div>
          <dl v-if="!editMode || isDerivedOrder" class="ord-summary-grid ord-summary-grid-order" aria-label="订单信息摘要">
            <div class="ord-summary-field"><dt>{{ isImportedOrder ? '原始订单号' : '订单号' }}</dt><dd>{{ sourceNumber }}</dd></div>
            <div class="ord-summary-field"><dt>订单类型</dt><dd>{{ displayedOrderKind }}</dd></div>
            <div class="ord-summary-field"><dt>来源</dt><dd>{{ displayedSourceLabel }}</dd></div>
            <div class="ord-summary-field"><dt>订单联络人</dt><dd>
              <template v-if="editingContact && canEditContact">
                <select v-model="contactForm.contact_user_id" class="erp-input" aria-label="订单联络人">
                  <option :value="null" disabled>请选择负责人</option>
                  <option v-for="option in (contactOptions ?? [])" :key="option.value" :value="option.value">{{ option.label }}</option>
                </select>
                <button type="button" class="erp-btn erp-btn-primary" :disabled="!contactForm.contact_user_id || contactForm.processing" @click="saveOrderContact">保存</button>
                <button type="button" class="erp-btn erp-btn-secondary" @click="editingContact = false; contactForm.reset(); contactForm.clearErrors()">取消</button>
                <p v-if="contactForm.errors.contact_user_id" class="erp-field-error">{{ contactForm.errors.contact_user_id }}</p>
              </template>
              <template v-else>
                {{ order.contact_user_name ?? '未分配' }}
                <button v-if="canEditContact" type="button" class="erp-btn erp-btn-secondary" @click="contactForm.contact_user_id = order.contact_user_id ?? null; editingContact = true">更换</button>
                <span v-else-if="order.fulfillment_parent" class="ord-hint-inline">（继承母订单）</span>
              </template>
            </dd></div>
            <div class="ord-summary-field"><dt>负责人</dt><dd>{{ order.owner?.name ?? '—' }}</dd></div>
            <div class="ord-summary-field"><dt>币种</dt><dd>{{ order.currency }}</dd></div>
            <div class="ord-summary-field"><dt>订单日期</dt><dd>{{ order.order_date }}</dd></div>
          </dl>
          <div v-else class="erp-form-grid">
            <div class="erp-form-field">
              <label class="erp-form-label">{{ isImportedOrder ? '原始订单号' : '订单号' }}</label>
              <input :value="sourceNumber" class="erp-input" disabled>
            </div>
            <div class="erp-form-field">
              <label class="erp-form-label">订单类型</label>
              <input :value="order.order_kind_label" class="erp-input" disabled>
            </div>
            <div class="erp-form-field">
              <label class="erp-form-label">来源</label>
              <input :value="displayedSourceLabel" class="erp-input" disabled>
            </div>
            <div class="erp-form-field">
              <label class="erp-form-label">负责人</label>
              <input :value="order.owner?.name ?? '—'" class="erp-input" disabled>
            </div>
            <div class="erp-form-field">
              <label class="erp-form-label">订单币种</label>
              <div v-if="!editMode" class="erp-readonly-input">{{ order.currency }}</div>
              <template v-else>
                <select v-model="form.currency" class="erp-input">
                  <option v-for="option in currencyOptions" :key="option.value" :value="option.value">{{ option.label }}</option>
                </select>
                <p v-if="form.errors.currency" class="erp-field-error">{{ form.errors.currency }}</p>
              </template>
            </div>
            <div class="erp-form-field">
              <label class="erp-form-label">订单日期</label>
              <div v-if="!editMode" class="erp-readonly-input">{{ order.order_date }}</div>
              <input v-else v-model="form.order_date" type="date" class="erp-input" :class="{ 'has-error': form.errors.order_date }">
              <p v-if="form.errors.order_date" class="erp-field-error">{{ form.errors.order_date }}</p>
            </div>
          </div>
        </div>

        <!-- Card 3: 收件与地址 -->
        <div id="order-section-address" class="erp-form-card ord-sortable-panel" :style="{ order: sectionVisualOrder('order-section-address') }" :class="{ 'ord-section-collapsed': isSectionCollapsed('order-section-address'), 'ord-panel-dragging': draggingSection === 'order-section-address' }" @dragover.prevent @drop.prevent="dropPanel('order-section-address')">
          <div class="ord-section-header">
          <h2 class="erp-form-card-title">收件与地址</h2>
          <div class="ord-section-controls">
            <button v-if="canRefreshWebsite" type="button" class="erp-btn erp-btn-secondary ord-address-action" data-testid="refresh-website" :disabled="websiteRefreshing || editMode" @click="refreshWebsite">{{ websiteRefreshing ? '更新中…' : '更新网站信息' }}</button>
            <button v-if="order.address" type="button" class="erp-btn erp-btn-secondary ord-address-action" data-testid="copy-recipient-address" :disabled="editMode" @click="copyRecipientAddress">一键复制</button>
            <button type="button" class="ord-section-drag" draggable="true" aria-label="拖动收件与地址排序" title="按住拖动调整顺序；键盘 Alt+↑/↓ 排序"
              @dragstart="startPanelDrag($event,'order-section-address')" @dragend="endPanelDrag"
              @keydown.alt.up.prevent="moveSection('order-section-address',-1)" @keydown.alt.down.prevent="moveSection('order-section-address',1)">⠿</button>
            <button type="button" class="ord-section-toggle" :aria-label="isSectionCollapsed('order-section-address') ? '展开收件与地址' : '折叠收件与地址'"
              :aria-expanded="!isSectionCollapsed('order-section-address')" @click="toggleSection('order-section-address')">{{ isSectionCollapsed('order-section-address') ? '▸' : '▾' }}</button>
          </div>
          </div>
          <div v-if="websiteRefreshError" class="ord-amendment-actions" role="alert" data-testid="website-refresh-error">{{ websiteRefreshError }}</div>
          <div v-if="websiteRefreshNotice" class="ord-amendment-actions ord-website-refresh-notice" role="status" data-testid="website-refresh-result">
            <strong>{{ websiteRefreshNotice.updated.length ? '已更新：' + websiteRefreshNotice.updated.map(websiteCategory).join('、') : '官网已核对，无可更新的未保护资料' }}</strong>
            <small v-if="websiteRefreshNotice.source_refund_amount !== null">官网退款：{{ websiteRefreshNotice.source_currency }} {{ websiteRefreshNotice.source_refund_amount }}</small>
            <small v-for="(message,key) in websiteRefreshNotice.conflicts" :key="key">{{ websiteCategory(String(key)) }}：{{ message }}</small>
            <small v-for="warning in websiteRefreshNotice.warnings" :key="warning">{{ warning }}</small>
          </div>
          <div v-if="canSyncChildAddresses && !editMode" class="ord-amendment-actions" data-testid="sync-child-address-actions">
            <button type="button" class="erp-btn erp-btn-secondary" data-testid="sync-child-address" :disabled="childAddressSyncing" @click="syncChildAddresses">{{ childAddressSyncing ? '正在同步…' : '同步收件信息到 A/B/C 子订单' }}</button>
            <small>先保存母订单修改；仅同步未发货原始子订单，保留各子订单的商品、仓库及物流记录。</small>
          </div>
          <dl v-if="!editMode" class="ord-summary-grid ord-summary-grid-address" aria-label="收件地址摘要">
            <div class="ord-summary-field"><dt>收件人</dt><dd>{{ order.address?.recipient_name || '—' }}</dd></div>
            <div class="ord-summary-field"><dt>联系电话</dt><dd>{{ order.address?.phone || '—' }}</dd></div>
            <div class="ord-summary-field"><dt>国家</dt><dd>{{ order.address?.country || '—' }}</dd></div>
            <div v-if="order.address?.recipient_customs_id?.trim()" data-testid="kol-order-customs-id" class="ord-summary-field">
              <dt>收件清关税号／身份号码</dt><dd>{{ order.address.recipient_customs_id }}</dd>
            </div>
            <div class="ord-summary-field"><dt>州 / 省</dt><dd>{{ order.address?.province_state || '—' }}</dd></div>
            <div class="ord-summary-field"><dt>城市</dt><dd>{{ order.address?.city || '—' }}</dd></div>
            <div class="ord-summary-field"><dt>邮政编码</dt><dd>{{ order.address?.postal_code || '—' }}</dd></div>
            <div class="ord-summary-field" :class="isCustomerDetail ? 'ord-summary-field-address' : 'ord-summary-field-wide'"><dt>详细地址</dt><dd>{{ order.address?.address_line_1 || '—' }}<span v-if="order.address?.address_line_2">, {{ order.address.address_line_2 }}</span></dd></div>
            <div v-if="isCustomerDetail" class="ord-summary-field" data-testid="customer-detail-email"><dt>邮箱</dt><dd>{{ order.customer_email?.trim() || '—' }}</dd></div>
          </dl>
          <div v-else class="erp-form-grid">
            <div class="erp-form-field">
              <label class="erp-form-label">收件人姓名</label>
              <div v-if="!editMode" class="erp-readonly-input">{{ order.address?.recipient_name || '—' }}</div>
              <template v-else>
                <input v-model="form.recipient_name" class="erp-input" placeholder="可选">
                <p v-if="form.errors.recipient_name" class="erp-field-error">{{ form.errors.recipient_name }}</p>
              </template>
            </div>
            <div class="erp-form-field">
              <label class="erp-form-label">联系电话</label>
              <div v-if="!editMode" class="erp-readonly-input">{{ order.address?.phone || '—' }}</div>
              <template v-else>
                <input v-model="form.phone" class="erp-input" placeholder="可选">
                <p v-if="form.errors.phone" class="erp-field-error">{{ form.errors.phone }}</p>
              </template>
            </div>
            <div class="erp-form-field">
              <label class="erp-form-label">国家</label>
              <div v-if="!editMode" class="erp-readonly-input">{{ order.address?.country || '—' }}</div>
              <template v-else>
                <CountrySelect v-model="form.country" data-testid="order-edit-country" class="erp-input" placeholder="搜索国家名称 / 代码" />
                <p v-if="form.errors.country" class="erp-field-error">{{ form.errors.country }}</p>
              </template>
              <div v-if="editMode && order.address?.recipient_customs_id?.trim()" class="erp-readonly-input" data-testid="kol-order-customs-id-edit">
                收件清关号码：{{ order.address.recipient_customs_id }}
              </div>
            </div>
            <div class="erp-form-field">
              <label class="erp-form-label">省/州</label>
              <div v-if="!editMode" class="erp-readonly-input">{{ order.address?.province_state || '—' }}</div>
              <template v-else>
                <input v-model="form.province_state" class="erp-input" placeholder="可选">
                <p v-if="form.errors.province_state" class="erp-field-error">{{ form.errors.province_state }}</p>
              </template>
            </div>
            <div class="erp-form-field">
              <label class="erp-form-label">城市</label>
              <div v-if="!editMode" class="erp-readonly-input">{{ order.address?.city || '—' }}</div>
              <template v-else>
                <input v-model="form.city" class="erp-input" placeholder="可选">
                <p v-if="form.errors.city" class="erp-field-error">{{ form.errors.city }}</p>
              </template>
            </div>
            <div class="erp-form-field">
              <label class="erp-form-label">邮政编码</label>
              <div v-if="!editMode" class="erp-readonly-input">{{ order.address?.postal_code || '—' }}</div>
              <template v-else>
                <input v-model="form.postal_code" class="erp-input" placeholder="可选">
                <p v-if="form.errors.postal_code" class="erp-field-error">{{ form.errors.postal_code }}</p>
              </template>
            </div>
            <div class="erp-form-field ord-span-2">
              <label class="erp-form-label">地址行 1</label>
              <div v-if="!editMode" class="erp-readonly-input">{{ order.address?.address_line_1 || '—' }}</div>
              <template v-else>
                <input v-model="form.address_line_1" class="erp-input" placeholder="可选">
                <p v-if="form.errors.address_line_1" class="erp-field-error">{{ form.errors.address_line_1 }}</p>
              </template>
            </div>
            <div class="erp-form-field ord-span-2">
              <label class="erp-form-label">地址行 2</label>
              <div v-if="!editMode" class="erp-readonly-input">{{ order.address?.address_line_2 || '—' }}</div>
              <template v-else>
                <input v-model="form.address_line_2" class="erp-input" placeholder="可选">
                <p v-if="form.errors.address_line_2" class="erp-field-error">{{ form.errors.address_line_2 }}</p>
              </template>
            </div>
          </div>
        </div>

        <!-- Card 4: 订单商品 -->
        <div id="order-section-items" class="erp-form-card ord-sortable-panel" :style="{ order: sectionVisualOrder('order-section-items') }" :class="{ 'ord-section-collapsed': isSectionCollapsed('order-section-items'), 'ord-panel-dragging': draggingSection === 'order-section-items' }" @dragover.prevent @drop.prevent="dropPanel('order-section-items')">
          <div class="ord-section-header">
          <h2 class="erp-form-card-title">订单商品</h2>
          <div class="ord-section-controls">
            <button type="button" class="ord-section-drag" draggable="true" aria-label="拖动订单商品排序" title="按住拖动调整顺序；键盘 Alt+↑/↓ 排序"
              @dragstart="startPanelDrag($event,'order-section-items')" @dragend="endPanelDrag"
              @keydown.alt.up.prevent="moveSection('order-section-items',-1)" @keydown.alt.down.prevent="moveSection('order-section-items',1)">⠿</button>
            <button type="button" class="ord-section-toggle" :aria-label="isSectionCollapsed('order-section-items') ? '展开订单商品' : '折叠订单商品'"
              :aria-expanded="!isSectionCollapsed('order-section-items')" @click="toggleSection('order-section-items')">{{ isSectionCollapsed('order-section-items') ? '▸' : '▾' }}</button>
          </div>
          </div>
          <!-- View mode: condensed, non-editable SKU table. Financial totals are not inferred from fulfillment lines. -->
          <div v-if="!editMode || (isDerivedOrder && !canEditReplacementItems)" class="ord-summary-table-wrap">
            <table class="ord-summary-table" aria-label="订单商品摘要">
              <thead><tr><th scope="col">SKU</th><th scope="col">产品</th><th scope="col">数量</th><th scope="col">单价</th></tr></thead>
              <tbody>
                <tr v-for="item in order.items" :key="item.id">
                  <td class="ord-summary-sku">{{ item.sku || '—' }}</td>
                  <td>{{ item.product_summary || '—' }}</td>
                  <td class="ord-summary-quantity">× {{ item.quantity }}</td>
                  <td class="ord-summary-price">{{ order.currency }} {{ item.unit_price }}</td>
                </tr>
              </tbody>
            </table>
            <p v-if="!isDerivedOrder" class="ord-item-gift-hint">最终订单总价：{{ displayedOrderTotal() === null ? '—' : order.currency + ' ' + displayedOrderTotal() }}</p>
          </div>
          <!-- Edit mode: stable item IDs, SKU variant selection and explicit add/remove. -->
          <template v-else>
            <p class="ord-item-amendment-info">修改的是 ERP 实际发货方案。人工确认后直接保存，不需要库存预检。</p>
            <p v-if="order.source_type === 'woocommerce'" class="ord-item-amendment-info">ERP 商品单价和金额允许人工修改；不会自动修改官网付款或退款记录。</p>
            <p v-if="(form.errors as Record<string,string>).items" class="erp-field-error" role="alert">{{ (form.errors as Record<string,string>).items }}</p>
            <div v-for="(item, index) in form.items" :key="item.id ?? `new-${index}`" class="ord-item-row">
              <div class="ord-item-sku">
                <label class="erp-form-label">SKU / 产品</label>
                <SkuCombobox
                  v-model="item.sku"
                  :product-id="item.product_id"
                  @update:product-id="(id) => { if (item.product_id !== id && isDerivedOrder) item.product_summary = ''; item.product_id = id }"
                />
                <p v-if="(form.errors as Record<string, string>)[`items.${index}.product_id`]" class="erp-field-error">
                  {{ (form.errors as Record<string, string>)[`items.${index}.product_id`] }}
                </p>
              </div>
              <div class="erp-form-field">
                <label class="erp-form-label">产品摘要</label>
                <input v-model="item.product_summary" class="erp-input" placeholder="可选">
              </div>
              <div class="erp-form-field">
                <label class="erp-form-label">数量</label>
                <input v-model="item.quantity" type="number" min="1" class="erp-input" required>
              </div>
              <div class="erp-form-field">
                <label class="erp-form-label">单价（{{ form.currency }}）</label>
                <input v-model="item.unit_price" type="number" min="0" step="0.01" class="erp-input" :disabled="isDerivedOrder" required>
              </div>
              <button type="button" class="erp-btn erp-btn-secondary" :disabled="form.items.length <= 1" @click="removeOrderItem(index)">删除商品</button>
            </div>
            <button type="button" class="erp-btn erp-btn-secondary ord-add-product" @click="addOrderItem">+ 增加商品 / 赠品</button>
            <p class="ord-item-gift-hint">赠品使用真实 SKU，数量需大于 0；纯赠品价格可填 0。</p>
            <div v-if="!isDerivedOrder" class="ord-item-row">
              <div class="erp-form-field">
                <label class="erp-form-label">商品金额合计（{{ form.currency }}）</label>
                <div class="erp-readonly-input">{{ itemsTotal(form.items) }}</div>
              </div>
              <div class="erp-form-field">
                <label class="erp-form-label" for="order-total">最终订单总价（{{ form.currency }}）</label>
                <input id="order-total" v-model="form.order_total" type="number" min="0" step="0.01" class="erp-input" placeholder="可人工填写">
                <p v-if="form.errors.order_total" class="erp-field-error">{{ form.errors.order_total }}</p>
              </div>
              <button type="button" class="erp-btn erp-btn-secondary" @click="form.order_total = itemsTotal(form.items)">按商品金额计算</button>
            </div>
            <p v-if="!isDerivedOrder" class="ord-item-gift-hint">总价可独立调整，不要求等于商品合计；仅修改 ERP 订单金额，不执行扣款或退款。</p>
            <label v-if="order.source_type === 'woocommerce' || canEditReplacementItems" class="erp-form-label">
              人工修改原因
              <textarea v-model="form.amendment_reason" class="erp-textarea" rows="2" placeholder="例如客户部分退款、协商调价或产品更换"/>
              <p v-if="form.errors.amendment_reason" class="erp-field-error">{{ form.errors.amendment_reason }}</p>
            </label>
          </template>
        </div>

        <!-- Product packaging standard / fulfillment snapshot -->
        <div id="order-section-packaging" class="erp-form-card ord-sortable-panel" :style="{ order: sectionVisualOrder('order-section-packaging') }" :class="{ 'ord-section-collapsed': isSectionCollapsed('order-section-packaging'), 'ord-panel-dragging': draggingSection === 'order-section-packaging' }" @dragover.prevent @drop.prevent="dropPanel('order-section-packaging')">
          <div class="ord-section-header">
          <h2 class="erp-form-card-title">包装与重量参考</h2>
          <div class="ord-section-controls">
            <button type="button" class="ord-section-drag" draggable="true" aria-label="拖动包装与重量参考排序" title="按住拖动调整顺序；键盘 Alt+↑/↓ 排序"
              @dragstart="startPanelDrag($event,'order-section-packaging')" @dragend="endPanelDrag"
              @keydown.alt.up.prevent="moveSection('order-section-packaging',-1)" @keydown.alt.down.prevent="moveSection('order-section-packaging',1)">⠿</button>
            <button type="button" class="ord-section-toggle" :aria-label="isSectionCollapsed('order-section-packaging') ? '展开包装与重量参考' : '折叠包装与重量参考'"
              :aria-expanded="!isSectionCollapsed('order-section-packaging')" @click="toggleSection('order-section-packaging')">{{ isSectionCollapsed('order-section-packaging') ? '▸' : '▾' }}</button>
          </div>
          </div>
          <p class="ord-inventory-help">待发货订单读取产品当前包装标准；进入履约后保存为订单商品履约快照，后续产品标准变化不会改写已冻结的发货参考。</p>
          <div v-for="item in order.items" :key="`packaging-${item.id}`" class="ord-packaging-row">
            <div class="ord-packaging-identity">
              <strong>{{ item.sku || '—' }}</strong>
              <small>{{ item.product_summary }} · 数量 {{ item.quantity }}</small>
              <a v-if="canManageProductPackaging && item.product_id" class="ord-packaging-link" :href="`/products/${item.product_id}/packaging`">包装方案 →</a>
            </div>
            <template v-if="packagingReferences?.[item.id]">
              <div class="ord-packaging-metric"><small>包装方式</small><strong>{{ packagingReferences[item.id].packaging_method_label || '未指定' }}</strong></div>
              <div class="ord-packaging-metric"><small>包装尺寸</small><strong>{{ packagingReferences[item.id].packaging_length_cm }} × {{ packagingReferences[item.id].packaging_width_cm }} × {{ packagingReferences[item.id].packaging_height_cm }} cm</strong></div>
              <div class="ord-packaging-metric"><small>打包后重量</small><strong>{{ packagingReferences[item.id].packaged_weight_kg }} kg</strong></div>
              <div class="ord-packaging-source">
                <span>{{ packagingReferences[item.id].source_label }}</span>
                <a v-if="canViewPackagingEvidence && packagingReferences[item.id].measurement_record_id" class="ord-packaging-link" :href="`/inventory/packaging/${packagingReferences[item.id].measurement_record_id}`">查看包装记录 #{{ packagingReferences[item.id].measurement_record_id }} →</a>
                <small v-else>测量记录 #{{ packagingReferences[item.id].measurement_record_id }}</small>
              </div>
            </template>
            <div v-else class="ord-packaging-empty">该产品尚未设定“当前包装标准”</div>
          </div>
        </div>

        <!-- Card 5: 内部备注 -->
        <div id="order-section-notes" class="erp-form-card ord-sortable-panel" :style="{ order: sectionVisualOrder('order-section-notes') }" :class="{ 'ord-section-collapsed': isSectionCollapsed('order-section-notes'), 'ord-panel-dragging': draggingSection === 'order-section-notes' }" @dragover.prevent @drop.prevent="dropPanel('order-section-notes')">
          <div class="ord-section-header">
          <h2 class="erp-form-card-title">内部备注</h2>
          <div class="ord-section-controls">
            <button type="button" class="ord-section-drag" draggable="true" aria-label="拖动内部备注排序" title="按住拖动调整顺序；键盘 Alt+↑/↓ 排序"
              @dragstart="startPanelDrag($event,'order-section-notes')" @dragend="endPanelDrag"
              @keydown.alt.up.prevent="moveSection('order-section-notes',-1)" @keydown.alt.down.prevent="moveSection('order-section-notes',1)">⠿</button>
            <button type="button" class="ord-section-toggle" :aria-label="isSectionCollapsed('order-section-notes') ? '展开内部备注' : '折叠内部备注'"
              :aria-expanded="!isSectionCollapsed('order-section-notes')" @click="toggleSection('order-section-notes')">{{ isSectionCollapsed('order-section-notes') ? '▸' : '▾' }}</button>
          </div>
          </div>
          <div class="erp-form-field">
            <label class="erp-form-label">历史／来源备注（只读）</label>
            <div class="ord-summary-note">{{ order.order_note || '—' }}</div>
          </div>
          <div class="erp-form-field" data-testid="order-note-thread">
            <div class="flex items-center justify-between gap-2">
              <label class="erp-form-label">内部协作记录</label>
              <span class="text-xs text-gray-500">仅可追加 · 不可删除或覆盖</span>
            </div>
            <div v-if="!orderNotes?.length" class="text-sm text-gray-500 py-2">暂无追加记录</div>
            <div v-for="note in orderNotes" :key="note.id" class="rounded-lg border border-gray-200 p-3 mb-2" data-testid="order-note-entry">
              <div class="flex flex-wrap justify-between items-center gap-2 text-xs text-gray-500 mb-1">
                <strong class="text-gray-700">{{ note.author_name }}</strong>
                <time :datetime="note.created_at || undefined">{{ note.created_at ? new Date(note.created_at).toLocaleString('zh-CN', { hour12: false }) : '' }}</time>
              </div>
              <p class="text-sm whitespace-pre-wrap break-words">{{ note.body }}</p>
            </div>
          </div>
          <div v-if="canAppendOrderNote" class="erp-form-field" data-testid="order-note-compose">
            <label class="erp-form-label" for="order-note-draft">追加备注</label>
            <textarea id="order-note-draft" v-model="noteDraft" maxlength="2000" rows="3" class="erp-textarea" placeholder="在末尾添加补充或更正；历史记录永久保留" />
            <p v-if="noteError" role="alert" class="erp-field-error">{{ noteError }}</p>
            <div class="flex justify-between items-center gap-2">
              <span class="text-xs text-gray-500">{{ noteDraft.length }} / 2000</span>
              <button type="button" class="erp-btn erp-btn-primary" :disabled="noteSubmitting || !noteDraft.trim()" @click="submitOrderNote">{{ noteSubmitting ? '保存中…' : '追加备注' }}</button>
            </div>
          </div>
        </div>

        <!-- Audit log -->
        <div id="order-section-audit" class="erp-form-card ord-sortable-panel ord-audit-card" :style="{ order: sectionVisualOrder('order-section-audit') }" :class="{ 'ord-section-collapsed': isSectionCollapsed('order-section-audit'), 'ord-panel-dragging': draggingSection === 'order-section-audit' }" @dragover.prevent @drop.prevent="dropPanel('order-section-audit')">
          <div class="ord-section-header">
          <h2 class="erp-form-card-title">操作记录 <small class="ord-audit-meta">（北京时间）</small></h2>
          <div class="ord-section-controls">
            <button type="button" class="ord-section-drag" draggable="true" aria-label="拖动操作记录排序" title="按住拖动调整顺序；键盘 Alt+↑/↓ 排序"
              @dragstart="startPanelDrag($event,'order-section-audit')" @dragend="endPanelDrag"
              @keydown.alt.up.prevent="moveSection('order-section-audit',-1)" @keydown.alt.down.prevent="moveSection('order-section-audit',1)">⠿</button>
            <button type="button" class="ord-section-toggle" :aria-label="isSectionCollapsed('order-section-audit') ? '展开操作记录' : '折叠操作记录'"
              :aria-expanded="!isSectionCollapsed('order-section-audit')" @click="toggleSection('order-section-audit')">{{ isSectionCollapsed('order-section-audit') ? '▸' : '▾' }}</button>
          </div>
          </div>
          <ul class="ord-audit-list">
            <li v-for="(event, index) in visibleAudit" :key="event.id ?? index" class="ord-audit-item">
              <span class="ord-audit-action" :title="event.diagnostic_id ? '诊断编号：'+event.diagnostic_id : undefined">{{ orderAuditAction(event.action) }}<template v-if="event.outcome"> · {{ orderAuditOutcome(event.outcome) }}</template><template v-if="event.order_number && event.order_number !== order.erp_order_id"> · {{ event.order_number }}</template></span>
              <small class="ord-audit-meta" :title="event.time_basis === 'legacy_unverified' ? '历史时间按原记录展示，实际时区未经独立核实' : undefined">{{ event.initiator_name ? '提交人：'+event.initiator_name : orderAuditActor(event) }} · {{ orderAuditTime(event.created_at) }}</small>
            </li>
          </ul>
          <button v-if="auditVisibleCount < audit.length" type="button" class="erp-btn" @click="auditVisibleCount += 30">查看更多操作记录（{{ Math.min(auditVisibleCount, audit.length) }}/{{ audit.length }}）</button>
        </div>

      </div>
      </div><!-- /ord-detail-layout -->
    </div>

    <div v-if="partialReallocationOpen" class="ord-replacement-backdrop" @click.self="closePartialReallocation">
      <section class="ord-replacement-modal ord-partial-reallocation-modal" role="dialog" aria-modal="true" aria-label="调整未发货履约分仓">
        <header class="ord-replacement-header">
          <div><small>PARTIAL REALLOCATION</small><h2>调整 {{ partialReallocationSegment?.suffix }} 分仓</h2><p>只调整尚未进入物流的履约；已经发货的 A/B/C 不会被改动。</p></div>
          <button type="button" class="ord-replacement-close" @click="closePartialReallocation">×</button>
        </header>
        <div class="ord-partial-reallocation-current">
          <span>当前履约</span><strong>{{ partialReallocationSegment?.erp_order_id }}</strong>
          <span>当前仓库</span><strong>{{ partialReallocationSegment?.shipment.warehouse_name ?? '未选择' }}</strong>
        </div>
        <label class="ord-partial-reallocation-field">新仓库
          <select v-model="partialReallocationWarehouseId" class="erp-select">
            <option :value="null">请选择新仓库</option>
            <option v-for="warehouse in partialReallocationWarehouses" :key="warehouse.id" :value="warehouse.id" :disabled="warehouse.id === partialReallocationSegment?.shipment.warehouse_id">{{ warehouse.name }} · {{ warehouse.code }}{{ warehouse.id === partialReallocationSegment?.shipment.warehouse_id ? '（当前）' : '' }}</option>
          </select>
        </label>
        <label class="ord-partial-reallocation-field">调整原因
          <textarea v-model="partialReallocationNote" rows="3" class="erp-textarea" placeholder="例如：B 尚未发货，改由美东纽约仓履约"></textarea>
        </label>
        <div class="ord-partial-reallocation-warning">已进入真实物流的兄弟履约会继续保持锁定；本次只更新 {{ partialReallocationSegment?.suffix }} 的仓库与自动路由。</div>
        <p v-if="partialReallocationError" class="ord-allocation-error" role="alert">{{ partialReallocationError }}</p>
        <footer class="ord-replacement-actions">
          <button type="button" class="erp-btn erp-btn-secondary" :disabled="partialReallocationSaving" @click="closePartialReallocation">取消</button>
          <button type="button" class="erp-btn erp-btn-primary" :disabled="partialReallocationSaving || !partialReallocationWarehouseId || (partialReallocationWarehouseId === partialReallocationSegment?.shipment.warehouse_id && partialReallocationSegment?.cost_review_status!=='cost_review_child_returned')" @click="submitPartialReallocation">{{ partialReallocationSaving ? '调整中…' : '确认调整分仓' }}</button>
        </footer>
      </section>
    </div>

    <div v-if="shipmentEditorOpen" class="ord-replacement-backdrop" @click.self="closeShipmentEditor">
      <section class="ord-replacement-modal ord-shipment-modal" role="dialog" aria-modal="true" aria-label="填写物流并发货">
        <header class="ord-replacement-header">
          <div><small>FULFILLMENT EXECUTION</small><h2>填写物流并发货</h2><p>{{ shipmentEditorLabel }} · 当前订单详情页直接完成真实履约。</p></div>
          <button type="button" class="ord-replacement-close" @click="closeShipmentEditor">×</button>
        </header>
        <div class="ord-shipment-form">
          <label>发货仓库
            <select v-model="shipmentEditor.warehouse_id" class="erp-select" :class="{ 'ord-field-invalid': shipmentFieldErrors.warehouse_id }" :aria-invalid="Boolean(shipmentFieldErrors.warehouse_id)" :disabled="!canOperateLogistics" @change="applyShipmentWarehouseDefault(); clearShipmentFieldError('warehouse_id')"><option :value="null">请选择仓库</option><option v-for="warehouse in warehouses ?? []" :key="warehouse.id" :value="warehouse.id">{{ warehouse.name }} · {{ warehouse.code }}</option></select><small v-if="shipmentFieldErrors.warehouse_id" class="ord-shipment-field-error" role="alert">{{ shipmentFieldErrors.warehouse_id }}</small>
          </label>
          <label>物流商
            <select v-model="shipmentEditor.carrier" data-testid="shipment-carrier-select" class="erp-select" :class="{ 'ord-field-invalid': shipmentFieldErrors.carrier }" :aria-invalid="Boolean(shipmentFieldErrors.carrier)" :disabled="!canOperateLogistics" @focus="previousShipmentCarrier = shipmentEditor.carrier" @change="onShipmentCarrierChanged"><option value="">请选择物流商</option><option v-for="carrier in shipmentCarrierOptions" :key="carrier.value" :value="carrier.value">{{ carrier.label }}</option><option v-if="canOperateLogistics" value="__add_carrier__">＋ 添加物流商…</option></select><small v-if="shipmentFieldErrors.carrier" class="ord-shipment-field-error" role="alert">{{ shipmentFieldErrors.carrier }}</small>
          </label>
          <label>运输 / 服务类型<select v-model="shipmentEditor.service" data-testid="shipment-service-select" class="erp-select" :class="{ 'ord-field-invalid': shipmentFieldErrors.service }" :aria-invalid="Boolean(shipmentFieldErrors.service)" :disabled="!canOperateLogistics || !shipmentEditor.carrier" @change="clearShipmentFieldError('service')"><option value="">请选择服务类型</option><option v-for="service in shipmentServiceOptions" :key="service.id" :value="service.value">{{ service.label }}</option></select><small v-if="shipmentFieldErrors.service" class="ord-shipment-field-error" role="alert">{{ shipmentFieldErrors.service }}</small></label>
          <label>Tracking<input v-model="shipmentEditor.tracking_number" class="erp-input" :class="{ 'ord-field-invalid': shipmentFieldErrors.tracking_number }" :aria-invalid="Boolean(shipmentFieldErrors.tracking_number)" :disabled="!canOperateLogistics" placeholder="追踪号，可稍后补录" @input="clearShipmentFieldError('tracking_number')"><small v-if="shipmentFieldErrors.tracking_number" class="ord-shipment-field-error" role="alert">{{ shipmentFieldErrors.tracking_number }}</small></label>
          <label>发货时间<input v-model="shipmentEditor.shipped_at" class="erp-input" :class="{ 'ord-field-invalid': shipmentFieldErrors.shipped_at }" :aria-invalid="Boolean(shipmentFieldErrors.shipped_at)" :disabled="!canOperateLogistics" type="datetime-local" @change="clearShipmentFieldError('shipped_at')"><small v-if="shipmentFieldErrors.shipped_at" class="ord-shipment-field-error" role="alert">{{ shipmentFieldErrors.shipped_at }}</small></label>
          <label class="ord-shipment-note">物流备注<textarea v-model="shipmentEditor.logistics_note" rows="3" class="erp-textarea" :class="{ 'ord-field-invalid': shipmentFieldErrors.logistics_note }" :aria-invalid="Boolean(shipmentFieldErrors.logistics_note)" :disabled="!canOperateLogistics" placeholder="可填写包裹、异常或操作备注" @input="clearShipmentFieldError('logistics_note')"></textarea><small v-if="shipmentFieldErrors.logistics_note" class="ord-shipment-field-error" role="alert">{{ shipmentFieldErrors.logistics_note }}</small></label>
        </div>
        <p v-if="shipmentEditorReviewGate" class="ord-shipment-error" role="alert">{{ shipmentEditorReviewGate }}</p>
        <p v-if="shipmentEditorError" class="ord-shipment-error" role="alert">{{ shipmentEditorError }}</p>
        <p v-if="!canOperateLogistics" class="ord-shipment-readonly">当前账号为物流执行只读模式；物流员可以在这里直接填写物流并确认发货。</p>
        <footer class="ord-replacement-actions">
          <button v-if="canOperateLogistics" type="button" class="erp-btn erp-btn-secondary" :disabled="shipmentEditorSaving" @click="saveShipmentDraft">保存草稿</button>
          <button v-if="canOperateLogistics" type="button" class="erp-btn erp-btn-primary" :disabled="shipmentEditorSaving || Boolean(shipmentEditorReviewGate)" @click="confirmShipment">{{ shipmentEditorSaving ? '处理中…' : '确认发货' }}</button>
          <button v-else type="button" class="erp-btn erp-btn-secondary" @click="closeShipmentEditor">关闭</button>
        </footer>
      </section>
      <div v-if="inlineCarrierOpen" class="ord-inline-carrier-backdrop" @click.self="closeInlineCarrier">
        <section class="ord-inline-carrier-dialog" role="dialog" aria-modal="true" aria-label="添加物流商">
          <header class="ord-replacement-header">
            <div><small>CARRIER MASTER</small><h2>添加物流商</h2><p>添加后立即用于当前订单，其他订单也可选择。</p></div>
            <button type="button" class="ord-replacement-close" :disabled="inlineCarrierSaving" @click="closeInlineCarrier">×</button>
          </header>
          <form @submit.prevent="submitInlineCarrier">
            <div class="ord-inline-carrier-fields">
              <label>物流商名称 <span class="ord-required">*</span><input v-model="inlineCarrierForm.name" class="erp-input" maxlength="128" required :disabled="inlineCarrierSaving" placeholder="例如：德邦物流" autocomplete="off"></label>
              <label>英文名称（选填）<input v-model="inlineCarrierForm.name_en" class="erp-input" maxlength="128" :disabled="inlineCarrierSaving" placeholder="Deppon Logistics" autocomplete="off"></label>
              <label class="ord-inline-carrier-default">默认服务<input class="erp-input" value="默认" readonly aria-label="默认服务：默认"></label>
            </div>
            <p v-if="inlineCarrierError" class="ord-shipment-error" role="alert">{{ inlineCarrierError }}</p>
            <footer class="ord-replacement-actions">
              <button type="button" class="erp-btn erp-btn-secondary" :disabled="inlineCarrierSaving" @click="closeInlineCarrier">取消</button>
              <button type="submit" class="erp-btn erp-btn-primary" :disabled="inlineCarrierSaving || !inlineCarrierForm.name.trim()">{{ inlineCarrierSaving ? '添加中…' : '添加并选中' }}</button>
            </footer>
          </form>
        </section>
      </div>
    </div>

    <div v-if="replacementOpen" class="ord-replacement-backdrop" @click.self="closeReplacement">
      <section class="ord-replacement-modal" role="dialog" aria-modal="true" aria-label="新增售后补发">
        <header class="ord-replacement-header">
          <div><small>REPLACEMENT FULFILLMENT</small><h2>新增售后补发</h2><p>保留原物流事实，创建新的 R1 / R2 补发履约。</p></div>
          <button type="button" class="ord-replacement-close" @click="closeReplacement">×</button>
        </header>
        <div class="ord-replacement-grid">
          <label>补发原因
            <select v-model="replacementReason" class="erp-select">
              <option value="lost">物流丢件</option><option value="damaged">产品损坏</option><option value="after_sales">售后换新</option><option value="maintenance">维护补件</option><option value="missing_item">少发漏发</option><option value="other">其他</option>
            </select>
          </label>
          <label>关联原履约
            <select v-model="replacementOriginId" class="erp-select">
              <option :value="null">不指定 / 原订单</option>
              <option v-for="segment in replacementOriginalSegments" :key="segment.order_id" :value="segment.order_id">{{ segment.suffix }} · {{ segment.erp_order_id }} · {{ segment.shipment.warehouse_name ?? '未选仓' }}</option>
            </select>
          </label>
          <label>补发仓库
            <select v-model="replacementWarehouseId" class="erp-select">
              <option :value="null">请选择仓库</option>
              <option v-for="warehouse in warehouses ?? []" :key="warehouse.id" :value="warehouse.id">{{ warehouse.name }} · {{ warehouse.code }}</option>
            </select>
          </label>
        </div>
        <div class="ord-replacement-items">
          <strong>补发商品</strong>
          <div v-for="item in order.items" :key="`replacement-${item.id}`" class="ord-replacement-item">
            <div><b>{{ item.sku || item.product_summary }}</b><small>原订单数量 {{ item.quantity }}</small></div>
            <input v-model.number="replacementQuantities[item.id]" type="number" min="0" :max="item.quantity" step="1" aria-label="补发数量">
          </div>
        </div>
        <label class="ord-replacement-note">备注
          <textarea v-model="replacementNote" rows="3" class="erp-textarea" placeholder="例如：客户反馈到货损坏，补发 1 件"></textarea>
        </label>
        <label class="ord-address-toggle"><input v-model="replacementAddressOverride" type="checkbox"> 修改本次补发收件地址</label>
        <div v-if="replacementAddressOverride" class="ord-replacement-address">
          <input v-model="replacementAddress.recipient_name" class="erp-input" placeholder="收件人">
          <input v-model="replacementAddress.phone" class="erp-input" placeholder="电话">
          <CountrySelect v-model="replacementAddress.country" class="erp-input" placeholder="搜索国家名称 / 代码" />
          <input v-model="replacementAddress.province_state" class="erp-input" placeholder="州 / 省">
          <input v-model="replacementAddress.city" class="erp-input" placeholder="城市">
          <input v-model="replacementAddress.postal_code" class="erp-input" placeholder="邮编">
          <input v-model="replacementAddress.address_line_1" class="erp-input ord-address-wide" placeholder="地址 1">
          <input v-model="replacementAddress.address_line_2" class="erp-input ord-address-wide" placeholder="地址 2">
        </div>
        <footer class="ord-replacement-actions">
          <button type="button" class="erp-btn erp-btn-secondary" @click="closeReplacement">取消</button>
          <button type="button" class="erp-btn erp-btn-primary" :disabled="!replacementReady || replacementSubmitting" @click="submitReplacement">{{ replacementSubmitting ? '创建中…' : '创建补发履约' }}</button>
        </footer>
      </section>
    </div>
  </AuthenticatedLayout>
  <StockExceptionConfirmDialog v-if="partialStockConfirmOpen && partialReallocationSegment"
    :order-number="partialReallocationSegment.erp_order_id ?? String(partialReallocationSegment.order_id)"
    :warnings="partialStockWarnings"
    :submitting="partialReallocationSaving"
    :server-warning="partialStockServerWarning"
    @cancel="partialStockConfirmOpen = false"
    @confirm="confirmPartialStockException" />
  <StockExceptionConfirmDialog v-if="allocationStockConfirmOpen"
    :order-number="order.erp_order_id ?? String(order.id)"
    :warnings="selectedAllocationStockWarnings"
    :submitting="allocationSubmitting"
    :server-warning="allocationServerWarning"
    @cancel="allocationStockConfirmOpen = false"
    @confirm="confirmAllocationStockException" />
</template>

<style scoped>

/* Order Detail UX V1 page-local navigation and density; shared shell remains intact. */
/* Compact, page-scoped toolbar. Preserve existing permissions and behavior. */
.ord-compact-v1 .erp-form-header-actions { gap: 6px; }
.ord-compact-v1 .erp-form-header-actions .erp-btn {
  height: 34px; min-width: 0; padding: 0 10px; border-radius: 8px;
  font-size: 12px; font-weight: 600; line-height: 1.2; flex: 0 0 auto;
}
.ord-compact-v1 .ord-adjacent-navigation { display: inline-flex; gap: 5px; align-items: center; flex: 0 0 auto; }
.ord-compact-v1 .erp-form-header-actions .ord-adjacent-navigation .ord-nav-icon-btn {
  width: 34px; min-width: 34px; padding: 0; font-size: 20px; font-weight: 700;
}
.ord-compact-v1 .ord-nav-icon-btn:disabled { cursor: not-allowed; opacity: .45; }
.ord-compact-v1 .erp-form-header-actions .erp-btn:focus-visible {
  outline: 2px solid #277d78; outline-offset: 2px;
}
.ord-compact-v1 { padding: 20px 18px 32px; }
/* V1.3: anchor the menu to the ACTUAL centered card edge, not shell/sidebar width.
   Both rail and content share one CSS grid cell: the rail overlays only the LEFT gutter.
   Margin is the distance from the grid's RIGHT edge to content's LEFT edge + 5px. */
.ord-detail-layout { width: 100%; margin: 0 auto; display: grid; grid-template-columns: minmax(0, 1fr); align-items: start; }
.ord-detail-layout > .erp-form-content {
  grid-area: 1 / 1;
  min-width: 0; width: 100%; max-width: 1080px; margin: 0 auto;
  display: flex; flex-direction: column;
}
.ord-detail-nav-rail {
  grid-area: 1 / 1;
  position: sticky;
  top: 108px;
  justify-self: end;
  align-self: start;
  width: 126px;
  min-width: 0;
  margin-right: calc(50% + min(540px, 50%) + 5px);
  z-index: 5;
}
.ord-detail-nav { display: flex; flex-direction: column; padding: 12px 8px; border: 1px solid #e4eaed; border-radius: 12px; background: #fff; box-shadow: 0 2px 7px rgba(20,33,38,.035); max-height: calc(100vh - 110px); overflow-y: auto; }
.ord-detail-nav-caption { color: #829198; font-size: 11px; font-weight: 600; padding: 2px 10px 8px; }
.ord-detail-nav-item,.ord-detail-nav-top { text-align: left; border: 0; border-radius: 7px; background: transparent; color: #556a73; font-size: 12px; padding: 8px 10px; line-height: 1.35; cursor: pointer; }
.ord-detail-nav-item:hover,.ord-detail-nav-top:hover { background: #f2f6f7; }
.ord-detail-nav-item.is-active { color: #165d55; background: #eaf5f2; font-weight: 700; box-shadow: inset 2px 0 #27796f; }
.ord-detail-nav-item:focus-visible,.ord-detail-nav-top:focus-visible { outline: 2px solid #27796f; outline-offset: -2px; }
.ord-detail-nav-top { color: #607880; border-top: 1px solid #edf0f2; margin-top: 6px; padding-top: 11px; }
.ord-compact-v1 [id^="order-section-"] { scroll-margin-top: 92px; }
.ord-compact-v1 .erp-form-card { padding: 15px 18px; margin-bottom: 12px; border-radius: 12px; }
.ord-compact-v1 .erp-form-card-title { font-size: 15px; line-height: 1.35; margin-bottom: 5px; }
.ord-compact-v1 .erp-form-header-row { gap: 12px; margin-bottom: 12px; }
.ord-compact-v1 .erp-form-title { font-size: 23px; }
.ord-compact-v1 .erp-form-subtitle { font-size: 12px; }
.ord-compact-v1 .ord-identity-strip { padding: 10px 15px; margin-bottom: 12px; border-radius: 12px; }
.ord-compact-v1 .ord-identity-number { font-size: 16px; }
.ord-compact-v1 .erp-form-grid { row-gap: 10px; column-gap: 12px; margin-top: 10px; }
.ord-compact-v1 .erp-form-card-helper,.ord-compact-v1 .ord-inventory-help { margin-top: 3px; margin-bottom: 8px; font-size: 11px; line-height: 1.5; }
.ord-compact-v1 .ord-audit-card { padding-bottom: 13px; }

/* UX V1.2: WordPress-style per-panel collapse and drag sorting. */
.ord-detail-layout > .erp-form-content > .erp-form-header-row { order: -30; }
.ord-detail-layout > .erp-form-content > .ord-identity-strip { order: -20; }
.ord-sortable-panel { min-width: 0; width: 100%; }
.ord-section-header { display: flex; align-items: center; justify-content: space-between; gap: 8px; min-height: 24px; }
.ord-section-header .erp-form-card-title { margin: 0; }
#order-section-address .ord-section-header{flex-wrap:wrap} #order-section-address .ord-section-controls{flex-wrap:wrap;justify-content:flex-end}
.ord-address-action{white-space:nowrap;padding:4px 9px;font-size:12px;min-height:26px}.ord-website-refresh-notice{display:flex;flex-direction:column;align-items:flex-start;gap:4px}
.ord-section-controls { display: inline-flex; align-items: center; gap: 4px; margin-left: auto; flex-shrink: 0; }
.ord-section-drag,.ord-section-toggle {
  width: 25px; height: 25px; padding: 0; border: 1px solid transparent; border-radius: 5px;
  background: transparent; color: #6c7e87; display: inline-grid; place-items: center;
  font-size: 16px; line-height: 1; cursor: pointer; user-select: none;
}
.ord-section-drag { cursor: grab; font-size: 20px; }
.ord-section-drag:active { cursor: grabbing; }
.ord-section-drag:hover,.ord-section-toggle:hover { background: #edf3f5; border-color: #dce5e9; color: #334e58; }
.ord-section-drag:focus-visible,.ord-section-toggle:focus-visible { outline: 2px solid #27796f; outline-offset: 1px; }
.ord-panel-dragging { opacity: 0.45; }
.ord-sortable-panel:not(.ord-panel-dragging) { transition: border-color 120ms ease; }
.ord-sortable-panel:has(.ord-section-drag:hover) { border-color: #b3c9c5; }
.ord-section-collapsed > :not(.ord-section-header):not(.ord-fulfillment-heading) { display: none !important; }
.ord-section-collapsed .ord-fulfillment-heading .ord-fulfillment-actions { display: none !important; }
.ord-section-collapsed .ord-fulfillment-heading { margin-bottom: 0; }
.ord-section-collapsed .ord-section-toggle { color: #27796f; }
.ord-inventory-group { padding: 12px 14px; border: 1px solid #e3e8eb; border-radius: 12px; margin-bottom: 10px; background: #fff; }
.ord-inventory-group > .ord-section-header { margin-bottom: 10px; }
.ord-inventory-group > .erp-form-card { margin: 0 0 9px; }
.ord-inventory-group > .erp-form-card:last-of-type { margin-bottom: 0; }
.ord-inventory-group.ord-section-collapsed > .ord-section-header { margin-bottom: 0; }
.ord-section-collapsed { padding-top: 10px !important; padding-bottom: 10px !important; }


/* UX V1.1: the default detail is a compact summary, not a disabled form. */
.ord-view-mode .erp-form-card { padding: 12px 16px; margin-bottom: 10px; }
.ord-view-mode .erp-form-card-title { margin-bottom: 9px; }
.ord-view-mode .ord-inventory-card .erp-form-card-title { margin-bottom: 7px; }
.ord-summary-grid {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 11px 18px;
  margin: 0;
}
.ord-summary-field { display: flex; flex-direction: column; min-width: 0; gap: 3px; }
.ord-summary-field dt { color: #77868d; font-size: 11px; line-height: 1.3; }
.ord-summary-field dd { margin: 0; color: #213640; font-size: 13px; font-weight: 550; line-height: 1.4; overflow-wrap: anywhere; }
.ord-summary-field-wide { grid-column: 1 / -1; }
.ord-summary-field-address { grid-column: 1; }
.ord-summary-field-wide dd, .ord-summary-field-address dd { font-weight: 500; }
.ord-summary-table-wrap { width: 100%; overflow-x: auto; }
.ord-summary-table { width: 100%; border-collapse: collapse; text-align: left; font-size: 12px; }
.ord-summary-table th { color: #70838b; background: #f7f9fa; font-size: 11px; font-weight: 600; }
.ord-summary-table th,.ord-summary-table td { padding: 8px 10px; border-bottom: 1px solid #e9eef0; }
.ord-summary-table tbody tr:last-child td { border-bottom: 0; }
.ord-summary-sku { color: #254953; font-weight: 650; white-space: nowrap; }
.ord-summary-quantity,.ord-summary-price { white-space: nowrap; font-variant-numeric: tabular-nums; }
.ord-summary-note { white-space: pre-wrap; overflow-wrap: anywhere; color: #364d56; font-size: 13px; line-height: 1.5; min-height: 18px; }
@media (max-width: 1199px) { .ord-summary-grid { grid-template-columns: repeat(2,minmax(0,1fr)); } }

/* Compact the rail only where a full 126px menu would collide with expanded sidebar. */
@media (max-width: 1579px) {
  .ord-detail-layout > .erp-form-content { width: min(1080px, calc(100% - 50px)); }
  /* Match the exact left edge of the narrower centered content, then subtract 5px. */
  .ord-detail-nav-rail {
    width: 52px;
    margin-right: calc(50% + min(540px, calc(50% - 25px)) + 5px);
  }
  .ord-detail-nav { padding: 9px 3px; }
  .ord-detail-nav-caption { display: none; }
  .ord-detail-nav-item,.ord-detail-nav-top {
    text-align: center;
    padding: 8px 2px;
    font-size: 11px;
    white-space: normal;
    overflow-wrap: anywhere;
    line-height: 1.3;
  }
}
@media (max-width: 1023px) {
  .ord-detail-nav-rail { display: none; }
  .ord-detail-layout > .erp-form-content { width: 100%; }
}

.erp-form-header-actions {
  display: flex;
  gap: 8px;
  align-items: center;
  justify-content: flex-end;
  flex-wrap: wrap;
}

/* Identity strip — order-specific, no erp-* equivalent */
.ord-identity-strip {
  display: flex;
  align-items: center;
  justify-content: space-between;
  background: #ffffff;
  border: 1px solid #e4eaed;
  border-radius: 16px;
  padding: 16px 24px;
  margin-bottom: 20px;
  gap: 16px;
  flex-wrap: wrap;
}

.ord-identity-main {
  display: flex;
  align-items: center;
  gap: 10px;
  flex-wrap: wrap;
}

.ord-identity-number {
  font-size: 18px;
  font-weight: 600;
  color: #142126;
}

.ord-identity-badge {
  font-size: 12px;
  font-weight: 500;
  padding: 2px 8px;
  border-radius: 6px;
  background: #e4eaed;
  color: #344b53;
}

.ord-badge-muted {
  background: #f4f7f8;
  color: #7a8c94;
}

.ord-badge-status {
  background: #d1fae5;
  color: #065f46;
}

.ord-identity-owner {
  font-size: 13px;
  color: #7a8c94;
}

.ord-identity-actions {
  display: flex;
  align-items: center;
  gap: 12px;
}

.ord-details-disclosure {
  font-size: 12px;
  color: #7a8c94;
}

.ord-details-summary {
  cursor: pointer;
  font-size: 12px;
  color: #7a8c94;
}

.ord-details-value {
  display: block;
  font-size: 12px;
  color: #344b53;
  margin-top: 4px;
  font-family: monospace;
}

/* Fulfillment card layout — no erp-* equivalent */
.ord-fulfillment-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(140px, 1fr));
  gap: 16px;
  margin-bottom: 16px;
}

.ord-fulfillment-item {
  display: flex;
  flex-direction: column;
  gap: 4px;
}

.ord-fulfillment-label {
  font-size: 12px;
  color: #7a8c94;
}

.ord-fulfillment-value {
  font-size: 14px;
  color: #142126;
}

.ord-fulfillment-heading {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  margin-bottom: 14px;
}

.ord-fulfillment-actions {
  display: flex;
  align-items: center;
  justify-content: flex-end;
  gap: 8px;
  flex-wrap: wrap;
}
.ord-fulfillment-cta { white-space: nowrap; }
.ord-revoke-allocation { color: #b91c1c; border-color: #dc2626; }

.ord-fulfillment-title-row { display: flex; align-items: center; gap: 10px; min-width: 0; }
.ord-fulfillment-heading .erp-form-card-title { margin-bottom: 0; }
.ord-split-badge { display: inline-flex; align-items: center; padding: 4px 9px; border-radius: 999px; background: #eef7f2; color: #16705f; font-size: 11px; font-weight: 700; }
.ord-fulfillment-summary { display: flex; align-items: center; gap: 12px; padding: 12px 14px; margin-bottom: 12px; border: 1px solid #dce7e3; border-radius: 10px; background: #f8fbfa; }
.ord-fulfillment-summary > div { display: flex; align-items: baseline; gap: 10px; }
.ord-fulfillment-summary strong { color: #173a36; font-size: 15px; }
.ord-fulfillment-summary span,.ord-fulfillment-summary small { color: #65777e; font-size: 12px; }
.ord-fulfillment-summary small { margin-left: auto; }
.ord-fulfillment-alert { display: inline-flex; padding: 3px 8px; border-radius: 999px; background: #fff0ef; color: #b44949 !important; font-weight: 700; }
.ord-fulfillment-table-wrap { width: 100%; overflow-x: auto; }
.ord-fulfillment-table { width: 100%; min-width: 900px; border: 1px solid #dde5e8; border-radius: 10px; border-spacing: 0; border-collapse: separate; overflow: hidden; font-size: 12px; }
.ord-fulfillment-table th,.ord-fulfillment-table td { padding: 10px 12px; border-right: 1px solid #e4eaed; border-bottom: 1px solid #e4eaed; text-align: left; vertical-align: middle; }
.ord-fulfillment-table th:last-child,.ord-fulfillment-table td:last-child { border-right: 0; }
.ord-fulfillment-table tbody tr:last-child td { border-bottom: 0; }
.ord-fulfillment-table th { background: #f5f7f8; color: #52656d; font-weight: 700; white-space: nowrap; }
.ord-fulfillment-segment-id,.ord-carrier-service { display: flex; flex-direction: column; gap: 3px; }
.ord-fulfillment-segment-id strong { width: 28px; height: 28px; display: inline-flex; align-items: center; justify-content: center; border-radius: 8px; background: #e8f4f0; color: #14695d; font-size: 13px; }
.ord-fulfillment-segment-id.replacement strong { background: #fff3df; color: #9a5b00; }
.ord-fulfillment-segment-id small,.ord-carrier-service small { color: #87969c; font-size: 10px; }
.ord-segment-role { width: max-content; display: inline-flex; padding: 2px 6px; border-radius: 999px; font-size: 9px; font-weight: 800; background: #eef4f2; color: #47635d; }
.ord-segment-role.replacement { background: #fff3df; color: #9a5b00; }
.ord-fulfillment-items { display: grid; gap: 4px; min-width: 150px; }
.ord-fulfillment-items > div { display: flex; align-items: center; gap: 6px; }
.ord-fulfillment-items strong { color: #273d45; font-size: 12px; }
.ord-fulfillment-items span { color: #7b8d94; font-size: 11px; }
.ord-carrier-service strong { color: #273d45; font-size: 12px; }
.ord-segment-status { display: inline-flex; padding: 3px 8px; border-radius: 999px; background: #eef1f3; color: #62737b; font-weight: 700; white-space: nowrap; }
.ord-segment-status.status-shipped,.ord-segment-status.status-completed { background: #e8f6ef; color: #176c5d; }
.ord-segment-status.status-exception { background: #fff0ef; color: #b44949; }
.ord-tracking-number { font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace; color: #3f5660; white-space: nowrap; }

.ord-inventory-help { margin: -4px 0 12px; font-size: 12px; color: #7a8c94; }
.ord-inventory-card { overflow: hidden; }
.ord-inventory-table-wrap { width: 100%; margin-top: 10px; overflow-x: auto; }
.ord-inventory-table { width: 100%; min-width: 820px; border: 1px solid #dde5e8; border-radius: 10px; border-spacing: 0; border-collapse: separate; overflow: hidden; font-size: 13px; }
.ord-inventory-table th,
.ord-inventory-table td { padding: 9px 12px; border-right: 1px solid #e4eaed; border-bottom: 1px solid #e4eaed; text-align: left; vertical-align: middle; white-space: nowrap; }
.ord-inventory-table th:last-child,
.ord-inventory-table td:last-child { border-right: 0; }
.ord-inventory-table tbody tr:last-child td { border-bottom: 0; }
.ord-inventory-table th { background: #f5f7f8; color: #263b43; font-weight: 700; }
.ord-inventory-table td { color: #31464e; }
.ord-inventory-warehouse-name { font-weight: 600; color: #1f333a; }
.ord-inventory-sku-value { font-weight: 600; color: #263b43; }
.ord-stock-status { display: inline-flex; align-items: center; gap: 7px; font-weight: 700; }
.ord-stock-status-icon { display: inline-flex; align-items: center; justify-content: center; width: 20px; height: 20px; border-radius: 999px; color: #fff; font-size: 12px; line-height: 1; }
.ord-stock-status.in-stock { color: #16705f; }
.ord-stock-status.in-stock .ord-stock-status-icon { background: #1f9d7a; }
.ord-stock-status.out-of-stock { color: #df4453; }
.ord-stock-status.out-of-stock .ord-stock-status-icon { background: #ef4454; }
.ord-stock-status.unknown { color: #7b8b93; }
.ord-stock-status.unknown .ord-stock-status-icon { background: #8c9aa1; }
.ord-inventory-note { color: #5f727a; }
.ord-inventory-empty { padding: 18px 12px !important; text-align: center !important; color: #87969c !important; }
.ord-allocation-cell { white-space: nowrap; }
.ord-allocation-choice { display: inline-flex; align-items: center; gap: 6px; cursor: pointer; font-weight: 700; color: #475569; }
.ord-allocation-choice input { margin: 0; }
.ord-allocation-choice.selected { color: #087f5b; }
.ord-allocation-choice small, .ord-allocation-recommended { display: inline-flex; padding: 2px 6px; border-radius: 999px; background: #e8f8ef; color: #087f5b; font-size: 10px; font-weight: 800; }
.ord-allocation-fixed { color: #087f5b; font-weight: 800; }
.ord-allocation-reopen-bar { display: flex; align-items: center; justify-content: space-between; gap: 16px; padding: 12px 14px; border: 1px solid #dce5df; border-radius: 10px; background: #f8fbf9; }
.ord-allocation-reopen-bar > div { display: grid; gap: 3px; }
.ord-allocation-reopen-bar strong { color: #173a36; font-size: 13px; }
.ord-allocation-reopen-bar span { color: #64748b; font-size: 12px; }
.ord-allocation-action-bar { display: flex; align-items: center; justify-content: space-between; gap: 16px; margin-top: -2px; padding: 10px 14px; border: 1px solid #dce5df; border-radius: 10px; background: #f8fbf9; }
.ord-allocation-action-bar > div:first-child { display: grid; gap: 3px; }
.ord-allocation-action-bar span { color: #64748b; font-size: 12px; }
.ord-allocation-actions { display: flex; align-items: center; gap: 8px; }
.ord-allocation-error { margin: 8px 0 0; padding: 9px 12px; border: 1px solid #f2c4c4; border-radius: 8px; background: #fff7f7; color: #a32222; font-size: 13px; font-weight: 650; }

.ord-packaging-row { display: grid; grid-template-columns: 1.2fr 1fr 1.35fr .8fr .9fr; gap: 12px; align-items: center; padding: 12px 0; border-bottom: 1px solid #e4eaed; }
.ord-packaging-row:last-child { border-bottom: 0; }
.ord-packaging-identity,.ord-packaging-metric,.ord-packaging-source { display: flex; flex-direction: column; gap: 4px; min-width: 0; }
.ord-packaging-identity small,.ord-packaging-metric small,.ord-packaging-source small { color: #7a8c94; font-size: 11px; }
.ord-packaging-metric strong { color: #263b43; font-size: 13px; }
.ord-packaging-source span { width: fit-content; padding: 4px 8px; border-radius: 999px; background: #eef7f2; color: #16705f; font-size: 11px; font-weight: 700; }
.ord-packaging-empty { grid-column: 2 / -1; padding: 10px 12px; border-radius: 8px; background: #f7f9fa; color: #87969c; font-size: 12px; }

/* span-2 within erp-form-grid */
.ord-span-2 {
  grid-column: span 2;
}

/* Item rows — order-specific layout */
.ord-item-amendment-info { margin: 0 0 12px; font-size: 12px; color: #72510f; background: #fff9e9; padding: 8px 10px; border-radius: 8px; }
.ord-item-gift-hint { margin: 8px 0 0; font-size: 12px; color: #52656d; }
.ord-add-product { margin-top: 10px; }
.ord-amendment-actions { display:flex; align-items:center; gap:10px; margin-top:12px; }
.ord-amendment-actions small { font-size:11px; color:#667781; }
.ord-amendment-preview { margin-top:12px; padding:12px; border:1px solid #d1e3de; border-radius:8px; background:#f7fbfa; }
.ord-amendment-preview p { margin:5px 0; font-size:12px; }
.ord-amendment-preview strong { display:block; margin:8px 0; font-size:13px; }
.ord-amendment-diff { font-size:12px; padding:5px 0; border-bottom:1px solid #e7e7e7; }
.ord-replan-approval { margin-top:14px; padding-top:12px; border-top:1px solid #d1e3de; display:grid; gap:10px; }
.ord-replan-approval label { display:grid; gap:6px; font-size:12px; }
.ord-replan-approval .ord-replan-consent { display:flex; align-items:start; gap:8px; }
.ord-replan-approval .ord-replan-consent input { margin-top:3px; }


.ord-item-row {
  display: grid;
  grid-template-columns: 2fr 2fr 1fr 1fr;
  gap: 12px;
  align-items: end;
  padding: 12px 0;
  border-top: 1px solid #e4eaed;
}

.ord-item-row-view {
  display: grid;
  grid-template-columns: 2fr 2fr 1fr 1fr;
  gap: 12px;
  align-items: start;
  padding: 12px 0;
  border-top: 1px solid #e4eaed;
}

.ord-item-row:first-of-type,
.ord-item-row-view:first-of-type {
  border-top: none;
}

.ord-item-sku {
  display: flex;
  flex-direction: column;
  gap: 4px;
}

/* Readonly textarea-height variant */
.ord-readonly-textarea {
  min-height: 80px;
  height: auto;
  align-items: flex-start;
  padding: 10px 12px;
}

/* Audit log */
.ord-audit-card {
  margin-top: 0;
}

.ord-audit-list {
  overflow-x: auto;
  list-style: none;
  padding: 0;
  margin: 0;
}

.ord-audit-item {
  display: flex;
  flex-wrap: nowrap;
  gap: 12px;
  min-width: max-content;
  white-space: nowrap;
  align-items: center;
  justify-content: space-between;
  padding: 8px 0;
  border-bottom: 1px solid #e4eaed;
  font-size: 14px;
}

.ord-audit-item:last-child {
  border-bottom: none;
}

.ord-audit-action {
  color: #344b53;
}

.ord-audit-meta {
  font-size: 12px;
  color: #7a8c94;
}


.ord-replacement-backdrop { position: fixed; inset: 0; z-index: 80; display: grid; place-items: center; padding: 24px; background: rgba(12, 24, 24, .44); backdrop-filter: blur(4px); }
.ord-replacement-modal { width: min(760px, 100%); max-height: calc(100vh - 48px); overflow-y: auto; padding: 20px; border-radius: 18px; background: #fff; box-shadow: 0 24px 70px rgba(18, 48, 44, .24); }
.ord-replacement-header { display: flex; justify-content: space-between; gap: 16px; padding-bottom: 14px; border-bottom: 1px solid #e4eaed; }
.ord-replacement-header small { color: #6f837d; font-size: 10px; font-weight: 800; letter-spacing: .08em; }
.ord-replacement-header h2 { margin: 3px 0 4px; color: #173a36; font-size: 20px; }
.ord-replacement-header p { margin: 0; color: #708087; font-size: 12px; }
.ord-replacement-close { width: 34px; height: 34px; border: 0; border-radius: 10px; background: #f1f4f3; color: #52645f; font-size: 22px; cursor: pointer; }
.ord-replacement-grid { display: grid; grid-template-columns: repeat(3,minmax(0,1fr)); gap: 12px; margin-top: 16px; }
.ord-replacement-grid label,.ord-replacement-note { display: grid; gap: 6px; color: #52656d; font-size: 11px; font-weight: 700; }
.ord-replacement-items { display: grid; gap: 8px; margin-top: 16px; padding: 12px; border: 1px solid #e1e8e5; border-radius: 12px; background: #fafcfb; }
.ord-replacement-items > strong { color: #173a36; font-size: 12px; }
.ord-replacement-item { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 8px 0; border-top: 1px solid #edf1ef; }
.ord-replacement-item:first-of-type { border-top: 0; }
.ord-replacement-item > div { display: grid; gap: 2px; }
.ord-replacement-item b { color: #2b4440; font-size: 12px; }
.ord-replacement-item small { color: #84938f; font-size: 10px; }
.ord-replacement-item input { width: 88px; padding: 8px 10px; border: 1px solid #d5dfdb; border-radius: 9px; }
.ord-replacement-note { margin-top: 14px; }
.ord-address-toggle { display: inline-flex; align-items: center; gap: 7px; margin-top: 14px; color: #536862; font-size: 12px; font-weight: 700; }
.ord-replacement-address { display: grid; grid-template-columns: repeat(2,minmax(0,1fr)); gap: 10px; margin-top: 10px; }
.ord-address-wide { grid-column: 1 / -1; }
.ord-replacement-actions { display: flex; justify-content: flex-end; gap: 8px; margin-top: 18px; padding-top: 14px; border-top: 1px solid #e4eaed; }
.ord-shipment-form { display: grid; grid-template-columns: repeat(2,minmax(0,1fr)); gap: 12px; margin-top: 16px; }
.ord-shipment-form label { display: grid; gap: 6px; color: #52656d; font-size: 11px; font-weight: 700; }
.ord-inline-carrier-backdrop { position: fixed; inset: 0; z-index: 90; display: grid; place-items: center; padding: 16px; background: rgba(12, 24, 24, .33); }
.ord-inline-carrier-dialog { width: min(540px, 100%); max-height: calc(100vh - 32px); overflow-y: auto; padding: 20px; border: 1px solid #e1e9e6; border-radius: 16px; background: white; box-shadow: 0 25px 80px rgba(18, 48, 44, .27); }
.ord-inline-carrier-fields { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px; margin-top: 16px; }
.ord-inline-carrier-fields label { display: grid; gap: 6px; color: #52656d; font-size: 12px; font-weight: 700; }
.ord-inline-carrier-fields .ord-required { display: inline; color: #c74a4a; }
.ord-inline-carrier-default { grid-column: 1 / -1; }
.ord-inline-carrier-default input[readonly] { background: #f7faf9; color: #2d5550; cursor: default; }
.ord-shipment-note { grid-column: 1 / -1; }
.ord-shipment-error { margin: 12px 0 0; color: #b44949; font-size: 12px; font-weight: 700; }
.ord-shipment-form .ord-field-invalid { border-color: #cf303a; box-shadow: 0 0 0 1px rgba(207,48,58,.14); }
.ord-shipment-form .ord-shipment-field-error { display: block; color: #cf303a; font-size: 11px; font-weight: 700; line-height: 1.45; }
.ord-shipment-readonly { margin: 12px 0 0; padding: 9px 11px; border-radius: 9px; background: #f5f7f8; color: #66777e; font-size: 12px; }
.ord-ship-action { white-space: nowrap; }
.ord-fulfillment-row-actions { display: flex; align-items: center; gap: 6px; flex-wrap: wrap; }
.ord-partial-reallocation-current { display: grid; grid-template-columns: 90px 1fr; gap: 6px 12px; margin-top: 16px; padding: 12px; border-radius: 10px; background: #f7faf9; }
.ord-partial-reallocation-current span { color: #7a8c86; font-size: 11px; }
.ord-partial-reallocation-current strong { color: #273f3a; font-size: 12px; }
.ord-partial-reallocation-field { display: grid; gap: 6px; margin-top: 14px; color: #52656d; font-size: 11px; font-weight: 700; }
.ord-partial-reallocation-warning { margin-top: 14px; padding: 10px 12px; border-radius: 10px; background: #fff7e8; color: #8a6200; font-size: 11px; }

@media (max-width: 767px) {
  .ord-fulfillment-heading { align-items: flex-start; flex-direction: column; }
  .ord-fulfillment-actions { width: 100%; justify-content: flex-start; }
  .erp-form-header-actions {
    width: 100%;
    justify-content: flex-start;
  }
  .erp-form-header-actions .erp-btn {
    flex: 1 1 auto;
  }
  .ord-span-2 {
    grid-column: span 1;
  }
  .ord-fulfillment-grid {
    grid-template-columns: repeat(2, 1fr);
  }
  .ord-fulfillment-summary {
    align-items: flex-start;
    flex-direction: column;
  }
  .ord-fulfillment-summary small { margin-left: 0; }
  .ord-fulfillment-heading { align-items: flex-start; flex-direction: column; }
  .ord-fulfillment-title-row { flex-wrap: wrap; }
  .ord-replacement-backdrop { padding: 10px; }
  .ord-replacement-modal { max-height: calc(100vh - 20px); padding: 16px; border-radius: 14px; }
  .ord-replacement-grid,.ord-replacement-address { grid-template-columns: 1fr; }
  .ord-shipment-form { grid-template-columns: 1fr; }
  .ord-inline-carrier-fields { grid-template-columns: 1fr; }
  .ord-shipment-note { grid-column: auto; }
  .ord-address-wide { grid-column: auto; }
  .ord-item-row,
  .ord-item-row-view,
  .ord-packaging-row {
    grid-template-columns: 1fr;
  }
  .ord-packaging-empty { grid-column: 1; }
  .ord-identity-strip {
    flex-direction: column;
    align-items: flex-start;
  }
}
 .ord-route-panel { display:flex; align-items:center; flex-wrap:wrap; gap:12px; padding:10px 16px; }
 .ord-route-panel small { color:#84939e; font-size:11px; }
</style>

<style scoped>
.ord-marker-row{display:flex;gap:8px;flex-wrap:wrap}.ord-marker.active{background:var(--byl-status-bg);color:var(--byl-status-ink);font-weight:700}.ord-marker:disabled{opacity:.55;cursor:not-allowed}
.ord-packaging-link{display:inline-flex;width:max-content;color:#0f766e;text-decoration:none;font-size:12px;font-weight:700}.ord-packaging-link:hover{text-decoration:underline}.ord-packaging-link:focus-visible{outline:2px solid #0f766e;outline-offset:2px;border-radius:4px}
.ord-domestic-reject-alert{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:10px 0;padding:10px 12px;border:1px solid #f2bc9d;border-radius:9px;background:#fff7ed;color:#9a3412;font-size:12px}.ord-domestic-reject-alert strong{font-weight:800}.ord-domestic-reject-alert span{flex:1;min-width:200px}.ord-domestic-reject-alert small{color:#9a3412;opacity:.8}
</style>
