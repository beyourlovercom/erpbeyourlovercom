import { flushPromises, mount } from '@vue/test-utils'
import axios from 'axios'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import Show from './Show.vue'

const { routerPost, routerPatch, routerVisit, routerReload } = vi.hoisted(() => ({
  routerPost: vi.fn(), routerPatch: vi.fn(), routerVisit: vi.fn(), routerReload: vi.fn(),
}))
vi.mock('@inertiajs/vue3', () => ({
  Head: { props: ['title'], template: '<title>{{ title }}</title>' },
  router: { post: routerPost, patch: routerPatch, visit: routerVisit, reload: routerReload },
  usePage: () => ({ props:{ auth:{user:{id:1}} } }),
}))
vi.mock('../../../Layouts/AuthenticatedLayout.vue', () => ({ default: { template: '<div><slot /></div>' } }))
vi.mock('../../../Components/DataGrid/GlobalGrid.vue', () => ({ __esModule:true, default: {name:'MockGlobalGrid',props:['namespace','columns','rows','enableSelection','selectedOrderIds','filterColumns','requiredColumnIds','defaultPinnedRight'],template:'<div class="test-global-grid"><slot name="actions" /><slot name="footer-left" /></div>'} }))

const warehouseOptions = [
  { key: 'us-moreplus', id: 1, code: 'US-LA', label: '美西 MorePlus 仓', carrier: 'USPS', url: '/logistics/oversea/us-moreplus' },
  { key: 'us-3sm', id: 2, code: 'US-SM', label: '美国3世迈仓', carrier: 'USPS', url: '/logistics/oversea/us-3sm' },
]
const rows = { data: [], current_page: 1, last_page: 1, per_page: 50, total: 0, from: null, to: null }
const usSmPendingRows = { data: [{
  line: 1, order_id: 99, erp_order_id: '007-OVERSEA-USSM-99', order_url: '/orders/99', recipient_name: 'Recipient', country: 'US',
  warehouse_id: 2, warehouse_name: '美国3世迈仓', carrier: 'USPS', service: null, carrier_selection_source: 'automatic',
  tracking_number: null, progress: 'sending_pending', note: null, review_status: 'approved' as const, shipment_status: 'pending', items: [{ sku: 'REVIEW-SKU', quantity: 1 }],
}], current_page: 1, last_page: 1, per_page: 50, total: 1, from: 1, to: 1 }
const statusRow = { ...usSmPendingRows.data[0], workflow_status_projection: { code:'shipped', en:'Shipped', zh:'已发货', color:'green', source:'canonical_projection', mutable:false } }
const viewCounts = { review: 0, pending: 0, shipped: 0, exceptions: 0, all: 0 }
const preview = {
  token: 'a'.repeat(64), apply_count: 1, noop_count: 0, blocked_count: 0,
  rows: [{
    row: 2, order_id: 7, order_number: 'C40761-007', tracking_number: '92144904245461009999', carrier: 'USPS',
    shipped_at: '2026-09-20T09:40:00+00:00', shipped_time_source: 'apply' as const,
    provider_order_reference: 'MP-1', provider_service: 'USPS Ground Advantage', provider_status: 'Pending',
    status: 'apply' as const, message: '',
  }],
}

const mountPage = (overrides: Record<string, unknown> = {}) => mount(Show, { props: {
  warehouseKey: 'us-moreplus', warehouse: warehouseOptions[0], warehouseOptions, view: 'pending', rows, viewCounts,
  canReview: true, canOperate: true, carrierOptions: [], trackingImportPreview: preview, xlwmsOmsWebEnabled:true,
  shipoutProductionMinOrderId:1, shipoutProductionOperatorAllowed:true, ...overrides,
} })

describe('Amazon manual overseas workflow', () => {
  const amazon={key:'us-amz',id:3,code:'US-AMZ',label:'亚马逊仓库发货',carrier:null,url:'/logistics/oversea/us-amz'}
  const amazonRows={...usSmPendingRows,data:[{...usSmPendingRows.data[0],warehouse_id:3,warehouse_code:'US-AMZ',warehouse_name:amazon.label,carrier:'DHL',service:'DHL PAKET International',tracking_number:'MANUAL-AMZ-99'}]}
  const carrierOptions=[{value:'DHL',label:'DHL',services:[{value:'DHL PAKET International',label:'DHL PAKET International'}]}]
  it('uses independent Amazon column settings and preserves all existing warehouse namespaces',async()=>{
    const wrapper=mountPage({globalGridEnabled:true,warehouseKey:'us-amz',warehouse:amazon,warehouseOptions:[...warehouseOptions,amazon],view:'review',gridPreferenceNamespace:'grid.logistics.oversea.us-amz.review.global.v1'})
    await flushPromises()
    expect(wrapper.findComponent({name:'MockGlobalGrid'}).props('namespace')).toBe('grid.logistics.oversea.us-amz.review.global.v1')
    await wrapper.setProps({view:'pending',gridPreferenceNamespace:'grid.logistics.oversea.us-amz.pending.global.v1'})
    expect(wrapper.findComponent({name:'MockGlobalGrid'}).props('namespace')).toBe('grid.logistics.oversea.us-amz.pending.global.v1')
    await wrapper.setProps({warehouseKey:'us-moreplus',warehouse:warehouseOptions[0],gridPreferenceNamespace:'grid.logistics.oversea.pending.global.v1'})
    expect(wrapper.findComponent({name:'MockGlobalGrid'}).props('namespace')).toBe('grid.logistics.oversea.pending.global.v1')
    wrapper.unmount()
  })
  it('shows Amazon rail and manual-only explanation, no file, OMS or batch shipment tools',async()=>{
    const wrapper=mountPage({globalGridEnabled:true,warehouseKey:'us-amz',warehouse:amazon,warehouseOptions:[...warehouseOptions,amazon],rows:amazonRows,carrierOptions})
    await flushPromises()
    expect(wrapper.get('.warehouse-link[title="亚马逊仓库发货"]').classes()).toContain('active')
    expect(wrapper.get('[data-testid="amazon-manual-flow"]').text()).toContain('ERP 不推送仓库订单、不管理亚马逊库存')
    expect(wrapper.find('a[href="/logistics/oversea/us-amz/export"]').exists()).toBe(false)
    expect(wrapper.find('.tracking-preview').exists()).toBe(false)
    expect(wrapper.text()).not.toContain('上传物流回传表')
    expect(wrapper.text()).not.toContain('一键推送仓库')
    expect(wrapper.text()).not.toContain('批量已发货')
    routerVisit.mockClear()
    await wrapper.get('.warehouse-link[title="全部海外仓"]').trigger('click')
    expect(routerVisit.mock.lastCall?.[0]).toContain('/logistics/oversea?')
    wrapper.unmount()
  })
  it('stages Tracking and explicitly confirms a single Amazon order in all-overseas view',async()=>{
    const wrapper=mountPage({globalGridEnabled:true,warehouseKey:'all',warehouse:null,warehouseOptions:[...warehouseOptions,amazon],rows:amazonRows,carrierOptions})
    await flushPromises()
    const columns=wrapper.findComponent({name:'MockGlobalGrid'}).props('columns') as {colId:string;cellRendererParams?:Record<string,any>}[]
    const actions=columns.find(c=>c.colId==='actions')!.cellRendererParams!
    const patch=vi.spyOn(axios,'patch').mockResolvedValueOnce({data:{order_id:99,shipment_status:'pending',tracking_number:'MANUAL-AMZ-99',carrier:'DHL',service:'DHL PAKET International',note:null,auto_shipped:false,website_sync:null,tracking_moved:false,message:'已暂存'}})
    actions.saveTracking(99,'MANUAL-AMZ-99')
    await flushPromises()
    expect(patch).toHaveBeenCalledWith('/logistics/oversea/orders/99/draft',{tracking_number:'MANUAL-AMZ-99',confirm_shipped:false},expect.any(Object))
    routerPost.mockClear()
    actions.confirmShip(99,'MANUAL-AMZ-99')
    expect(routerPost).toHaveBeenCalledWith('/logistics/oversea/orders/99/manual-ship',{tracking_number:'MANUAL-AMZ-99'},expect.any(Object))
    patch.mockRestore()
    wrapper.unmount()
  })
})

describe('oversea Global Grid with narrow persistent warehouse rail', () => {
  it('keeps full warehouse export and displays selected-only export for pending rows', async () => {
    const wrapper = mountPage({globalGridEnabled:true,rows:usSmPendingRows,canArchive:false,canOperate:false})
    await flushPromises()
    const grid = wrapper.findComponent({name:'MockGlobalGrid'})
    expect(grid.props('enableSelection')).toBe(true)
    expect(wrapper.find('[data-testid="download-oversea-selected"]').exists()).toBe(false)
    const state = (wrapper.vm as unknown as {$:{setupState:Record<string,unknown>}}).$.setupState
    const select = state.onGridSelection as (rows:{id:number}[])=>void
    select([{id:99}])
    await wrapper.vm.$nextTick()
    expect(wrapper.get('[data-testid="download-oversea-selected"]').attributes('href'))
      .toBe('/logistics/oversea/us-moreplus/export?order_ids%5B%5D=99')
    expect(wrapper.find('a[href="/logistics/oversea/us-moreplus/export"]').exists()).toBe(true)
    expect(grid.props('selectedOrderIds')).toEqual([99])
    // Both workbench actions must survive the merge with selected-only export.
    expect(wrapper.get('select[aria-label="批量操作"]').text()).toContain('批量到待分仓')
  })
  beforeEach(() => {routerVisit.mockClear()})
  it('uses the new grid without rendering the legacy table until a row is opened', async () => {
    const wrapper=mountPage({globalGridEnabled:true,rows:usSmPendingRows,gridSearch:'',gridSort:{colId:'line',direction:'desc'}})
    await flushPromises()
    expect(wrapper.find('[data-testid="oversea-compact-warehouse-rail"]').exists()).toBe(true)
    expect(wrapper.find('.warehouse-link[title="美国3世迈仓"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="oversea-global-grid-workbench"]').exists()).toBe(true)
    expect(wrapper.find('.test-global-grid').exists()).toBe(true)
    expect(wrapper.find('.oversea-native-workflow').exists()).toBe(false)
    expect(wrapper.find('[data-testid="oversea-global-grid-toggle"]').text()).toBe('返回原表')
  })
  it('keeps contact, carrier and tracking filters in a compact top popover without a second header row', async () => {
    const wrapper=mountPage({globalGridEnabled:true,rows:usSmPendingRows,view:'review',gridSearch:'',
      gridFilters:{carrier:'',tracking:''}})
    await flushPromises()
    const grid=wrapper.findComponent({name:'MockGlobalGrid'})
    expect(grid.props('filterColumns')).toEqual([])
    expect(wrapper.find('[data-testid="oversea-grid-filter-panel"]').exists()).toBe(false)
    await wrapper.find('[data-testid="oversea-grid-filter-trigger"]').trigger('click')
    expect(wrapper.find('[data-testid="oversea-grid-filter-panel"]').exists()).toBe(true)
    await wrapper.find('input[aria-label="筛选物流商"]').setValue('USPS')
    await wrapper.find('input[aria-label="筛选 Tracking"]').setValue('9400')
    await wrapper.find('input[aria-label="筛选订单联络人"]').setValue('Emma')
    await wrapper.find('.oversea-filter-apply').trigger('click')
    const url=routerVisit.mock.lastCall?.[0] as string
    expect(url).toContain('filter_carrier=USPS')
    expect(url).toContain('filter_tracking=9400')
    expect(url).toContain('filter_contact=Emma')
    expect(url).toContain('view=review')
    expect(url).toContain('page=1')
  })
  it('allows clearing active carrier and tracking filters without restoring the second row', async () => {
    const wrapper=mountPage({globalGridEnabled:true,gridFilters:{carrier:'USPS',tracking:'94'}})
    await flushPromises()
    expect(wrapper.find('.oversea-filter-count').text()).toBe('2')
    await wrapper.find('[data-testid="oversea-grid-filter-trigger"]').trigger('click')
    await wrapper.find('.oversea-filter-panel-buttons button').trigger('click')
    const url=routerVisit.mock.lastCall?.[0] as string
    expect(url).not.toContain('filter_carrier=')
    expect(url).not.toContain('filter_tracking=')
    expect(wrapper.find('[data-testid="oversea-grid-filter-panel"]').exists()).toBe(false)
  })
  it('switches warehouses from the narrow sidebar without losing the current status or grid mode', async () => {
    const wrapper=mountPage({globalGridEnabled:true,view:'pending',gridSearch:'',gridSort:{colId:'line',direction:'desc'}})
    await wrapper.find('.warehouse-link[title="美国3世迈仓"]').trigger('click')
    const url=routerVisit.mock.calls[0][0] as string
    expect(url).toContain('/logistics/oversea/us-3sm?')
    expect(url).toContain('view=pending')
    expect(url).toContain('global_grid=1')
    expect(url).toContain('page=1')
  })
})

describe('oversea domestic-style Global Grid review operation contract', () => {
  it('uses all checked rows for force-return across review, stockout and pending, without review-state filtering', async () => {
    for (const view of ['review','stockout','pending']) {
      const selectedRows={...usSmPendingRows,data:[{...usSmPendingRows.data[0],review_status:'approved' as const}]}
      const wrapper=mountPage({globalGridEnabled:true,view,rows:selectedRows,canReview:true,canArchive:true})
      await flushPromises()
      const grid=wrapper.findComponent({name:'MockGlobalGrid'})
      grid.vm.$emit('selection-change',[{id:99}])
      await wrapper.vm.$nextTick()
      expect(grid.props('selectedOrderIds')).toEqual([99])
      const selection=wrapper.get('select[aria-label="批量操作"]')
      expect(selection.text()).toContain('批量到待分仓')
      const fetchSpy=vi.fn().mockResolvedValue({ok:true,status:200,json:async()=>({results:[{order_id:99,ok:true,message:'OK'}]})})
      vi.stubGlobal('fetch',fetchSpy)
      await selection.setValue('force_return_allocation')
      await wrapper.get('[data-testid="grid-batch-footer"] button.apply-batch').trigger('click')
      await flushPromises()
      expect(fetchSpy).toHaveBeenCalledWith('/logistics/oversea/batch-return-allocation',
        expect.objectContaining({method:'POST',body:JSON.stringify({order_ids:[99]})}))
      expect(routerReload).toHaveBeenCalledWith({only:['rows','viewCounts']})
      wrapper.unmount()
      routerReload.mockClear()
      vi.unstubAllGlobals()
    }
  })
  it('G overseas actions may be unpinned, hidden and reordered without altering workflow callbacks',async()=>{
    const wrapper=mountPage({globalGridEnabled:true,view:'review',rows:usSmPendingRows,canReview:true})
    await flushPromises()
    const grid=wrapper.findComponent({name:'MockGlobalGrid'})
    const columns=grid.props('columns') as {colId:string;pinned?:string;lockPinned?:boolean;lockVisible?:boolean;suppressMovable?:boolean;minWidth?:number;maxWidth?:number;cellRendererParams?:Record<string,any>}[]
    const actions=columns.find(col=>col.colId==='actions')!
    expect(grid.props('requiredColumnIds')).toEqual(['order','status','route'])
    expect(actions.pinned).toBe('right') // keep familiar default; user may choose 0
    expect(actions.lockPinned).not.toBe(true)
    expect(actions.lockVisible).not.toBe(true)
    expect(actions.suppressMovable).not.toBe(true)
    expect(actions.minWidth).toBe(190)
    expect(actions.maxWidth).toBe(203)
    expect(typeof actions.cellRendererParams?.approve).toBe('function')
    expect(typeof actions.cellRendererParams?.reject).toBe('function')
    expect(typeof actions.cellRendererParams?.native).toBe('function')
  })

  it('G leaves PR751 pending direct Tracking editor and 260px safe action width intact',async()=>{
    const wrapper=mountPage({globalGridEnabled:true,view:'pending',rows:usSmPendingRows,canOperate:true})
    await flushPromises()
    const grid=wrapper.findComponent({name:'MockGlobalGrid'})
    const actions=(grid.props('columns') as {colId:string;pinned?:string;lockPinned?:boolean;lockVisible?:boolean;minWidth?:number;maxWidth?:number;cellRendererParams?:Record<string,any>}[]).find(c=>c.colId==='actions')!
    expect(grid.props('requiredColumnIds')).toEqual(['order','status','route'])
    expect(actions.pinned).toBe('right')
    expect(actions.lockPinned).not.toBe(true)
    expect(actions.lockVisible).not.toBe(true)
    expect(actions.minWidth).toBe(258)
    expect(actions.maxWidth).toBe(275)
    expect(typeof actions.cellRendererParams?.saveTracking).toBe('function')
    expect(typeof actions.cellRendererParams?.confirmShip).toBe('function')
  })

  it('shows the order date and uses the existing domestic inline review cell actions', async () => {
    const wrapper=mountPage({globalGridEnabled:true,view:'review',rows:usSmPendingRows,canReview:true})
    await flushPromises()
    const grid=wrapper.findComponent({name:'MockGlobalGrid'})
    expect(grid.exists()).toBe(true)
    const columns=grid.props('columns') as {colId:string;headerName:string;cellRenderer?:unknown}[]
    expect(columns.find(col=>col.colId==='order_date')?.headerName).toBe('订单日期')
    expect(columns.find(col=>col.colId==='actions')?.headerName).toBe('操作')
    expect(columns.find(col=>col.colId==='actions')?.cellRenderer).toBeTruthy()
    expect(grid.props('enableSelection')).toBe(true)
  })
  it('exposes reviewer identity and inline Tracking editing only for authorized approved pending rows', async () => {
    const reviewRows={...usSmPendingRows,data:[{...usSmPendingRows.data[0],reviewer_name:'dede',reviewed_at:'2026-11-12 08:10:18'}]}
    const page=mountPage({globalGridEnabled:true,warehouseKey:'de-tianyun',rows:reviewRows})
    await flushPromises()
    const grid=page.findComponent({name:'MockGlobalGrid'})
    const columns=grid.props('columns') as {colId:string;headerName:string;editable?:any;onCellValueChanged?:any;valueFormatter?:any}[]
    expect(columns.find(col=>col.colId==='reviewer')?.headerName).toBe('审核人')
    expect(columns.find(col=>col.colId==='reviewed_at')?.headerName).toBe('审核时间（北京时间）')
    const gridRows=grid.props('rows') as {reviewer_name:string;reviewed_at:string;tracking_number:string}[]
    expect(gridRows[0].reviewer_name).toBe('dede')
    expect(gridRows[0].reviewed_at).toBe('2026-11-12 08:10:18')
    const tracking=columns.find(col=>col.colId==='tracking')!
    expect(tracking.valueFormatter({value:''})).toBe('—')
    expect(tracking.editable({data:{id:99}})).toBe(true)
    const patch=vi.spyOn(axios,'patch').mockResolvedValueOnce({data:{
      order_id:99,shipment_status:'pending',tracking_number:'CF123456789DE',carrier:'USPS',service:null,note:null,
      auto_shipped:false,website_sync:null,tracking_moved:false,message:'字段已保存',
    }})
    const refresh=vi.fn()
    const event={data:{id:99,tracking_number:'CF123456789DE'},newValue:' CF123456789DE ',node:{},api:{refreshCells:refresh}}
    tracking.onCellValueChanged(event)
    await flushPromises()
    expect(patch).toHaveBeenCalledWith('/logistics/oversea/orders/99/draft',
      {tracking_number:'CF123456789DE',confirm_shipped:true},expect.any(Object))
    expect(event.data.tracking_number).toBe('CF123456789DE')
    expect(refresh).toHaveBeenCalled()
    patch.mockRestore()
    const blocked=mountPage({globalGridEnabled:true,rows:reviewRows,canOperate:false})
    await flushPromises()
    const blockedTracking=(blocked.findComponent({name:'MockGlobalGrid'}).props('columns') as typeof columns)
      .find(col=>col.colId==='tracking')!
    expect(blockedTracking.editable({data:{id:99}})).toBe(false)
    const shipped=mountPage({globalGridEnabled:true,rows:{...reviewRows,data:[{...reviewRows.data[0],shipment_status:'shipped'}]}})
    await flushPromises()
    const shippedTracking=(shipped.findComponent({name:'MockGlobalGrid'}).props('columns') as typeof columns)
      .find(col=>col.colId==='tracking')!
    expect(shippedTracking.editable({data:{id:99}})).toBe(false)
  })
  it('rolls back a Tracking cell on a server conflict without manufacturing a save', async () => {
    const page=mountPage({globalGridEnabled:true,rows:usSmPendingRows})
    await flushPromises()
    const tracking=(page.findComponent({name:'MockGlobalGrid'}).props('columns') as {colId:string;onCellValueChanged?:any}[])
      .find(col=>col.colId==='tracking')!
    const patch=vi.spyOn(axios,'patch').mockRejectedValueOnce({response:{status:409}})
    const refresh=vi.fn()
    const event={data:{id:99,tracking_number:'INVALID'},newValue:'INVALID',node:{},api:{refreshCells:refresh}}
    tracking.onCellValueChanged(event)
    await flushPromises()
    expect(event.data.tracking_number).toBe('')
    expect(refresh).toHaveBeenCalled()
    patch.mockRestore()
  })
  it('reuses the domestic pending route selectors and three-action cell for every overseas pending warehouse', async () => {
    const page=mountPage({globalGridEnabled:true,view:'pending',warehouseKey:'all',rows:usSmPendingRows})
    await flushPromises()
    const columns=page.findComponent({name:'MockGlobalGrid'}).props('columns') as
      {colId:string;cellRenderer?:{__name?:string}|unknown;cellRendererParams?:Record<string,any>}[]
    for(const id of ['carrier','service','actions']){
      expect(columns.find(column=>column.colId===id)?.cellRenderer).toBeTruthy()
    }
    expect(columns.find(column=>column.colId==='carrier')?.cellRendererParams?.saveCarrier).toBeTypeOf('function')
    expect(columns.find(column=>column.colId==='service')?.cellRendererParams?.saveCarrier).toBeTypeOf('function')
    const actions=columns.find(column=>column.colId==='actions')!.cellRendererParams!
    expect(actions.confirmShip).toBeTypeOf('function')
    expect(actions.saveTracking).toBeTypeOf('function')
    expect(actions.reopenPending).toBeTypeOf('function')
    expect(actions.requiresOutboundReference(99)).toBe(false)
  })
  it('routes confirmed overseas shipment by canonical row warehouse, not active selected rail', async () => {
    routerPost.mockClear()
    const germany={...usSmPendingRows.data[0],warehouse_code:'DE',carrier:'DHL',service:'DHL PAKET International',tracking_number:'CF123456789DE'}
    const services=[{value:'DHL PAKET International',label:'DHL PAKET International'}]
    const carrierOptions=[{value:'DHL',label:'DHL',services}]
    const page=mountPage({globalGridEnabled:true,view:'pending',warehouseKey:'all',carrierOptions,
      rows:{...usSmPendingRows,data:[germany]}})
    await flushPromises()
    const actions=(page.findComponent({name:'MockGlobalGrid'}).props('columns') as
      {colId:string;cellRendererParams?:Record<string,any>}[]).find(c=>c.colId==='actions')!.cellRendererParams!
    actions.confirmShip(99,'CF123456789DE')
    expect(routerPost).toHaveBeenCalledWith('/logistics/oversea/orders/99/manual-ship',
      {tracking_number:'CF123456789DE'},expect.any(Object))
    routerPost.mockClear()
    actions.confirmShip(99,'CHANGED-UNSAVED')
    expect(routerPost).not.toHaveBeenCalled()
    const sm={...germany,warehouse_code:'US-SM'}
    const second=mountPage({globalGridEnabled:true,view:'pending',warehouseKey:'all',carrierOptions,
      rows:{...usSmPendingRows,data:[sm]}})
    await flushPromises()
    const smActions=(second.findComponent({name:'MockGlobalGrid'}).props('columns') as
      {colId:string;cellRendererParams?:Record<string,any>}[]).find(c=>c.colId==='actions')!.cellRendererParams!
    smActions.confirmShip(99,'CF123456789DE')
    expect(routerPost).toHaveBeenCalledWith('/logistics/oversea/us-3sm/orders/99/manual-ship',
      {tracking_number:'CF123456789DE'},expect.any(Object))
    routerPost.mockClear()
    const moreplus={...germany,warehouse_code:'US-LA'}
    const third=mountPage({globalGridEnabled:true,view:'pending',warehouseKey:'all',carrierOptions,
      rows:{...usSmPendingRows,data:[moreplus]}})
    await flushPromises()
    const mpActions=(third.findComponent({name:'MockGlobalGrid'}).props('columns') as
      {colId:string;cellRendererParams?:Record<string,any>}[]).find(c=>c.colId==='actions')!.cellRendererParams!
    expect(mpActions.requiresOutboundReference(99)).toBe(false)
    mpActions.confirmShip(99,'CF123456789DE')
    expect(routerPost).toHaveBeenCalledWith('/logistics/oversea/orders/99/manual-ship',
      {tracking_number:'CF123456789DE'},expect.any(Object))
  })
  it('wires direct per-row approval to the exact overseas HTTP review route and blocks view-only actors', async () => {
    routerPost.mockClear()
    const reviewRows={...usSmPendingRows,data:[{...usSmPendingRows.data[0],review_status:'pending' as const}]}
    const wrapper=mountPage({globalGridEnabled:true,view:'review',rows:reviewRows,canReview:true})
    await flushPromises()
    const grid=wrapper.findComponent({name:'MockGlobalGrid'})
    const actions=(grid.props('columns') as {colId:string;cellRendererParams?:Record<string,any>}[])
      .find(col=>col.colId==='actions')?.cellRendererParams
    expect(actions).toBeTruthy()
    actions?.approve({id:99})
    expect(routerPost).toHaveBeenCalledWith('/logistics/oversea/orders/99/approve',{},expect.any(Object))
    const noAccess=mountPage({globalGridEnabled:true,view:'review',rows:reviewRows,canReview:false})
    await flushPromises()
    const denied=(noAccess.findComponent({name:'MockGlobalGrid'}).props('columns') as {colId:string;cellRendererParams?:Record<string,any>}[])
      .find(col=>col.colId==='actions')?.cellRendererParams
    routerPost.mockClear()
    denied?.approve({id:99})
    expect(routerPost).not.toHaveBeenCalled()
  })
  it('wires stockout and reason-required rejection to their respective overseas HTTP routes', async () => {
    routerPost.mockClear()
    const reviewRows={...usSmPendingRows,data:[{...usSmPendingRows.data[0],review_status:'pending' as const}]}
    const wrapper=mountPage({globalGridEnabled:true,view:'review',rows:reviewRows,canReview:true})
    await flushPromises()
    const actions=(wrapper.findComponent({name:'MockGlobalGrid'}).props('columns') as {colId:string;cellRendererParams?:Record<string,any>}[])
      .find(col=>col.colId==='actions')?.cellRendererParams
    actions?.stockout({id:99})
    expect(routerPost).toHaveBeenCalledWith('/logistics/oversea/orders/99/stockout',{},expect.any(Object))
    routerPost.mockClear()
    actions?.reject({id:99},'x')
    expect(routerPost).not.toHaveBeenCalled()
  })
  it.each(['review','exceptions','stockout'])('adds audited batch archive for authorized staff in %s with explicit confirmation', async (view) => {
    const reviewRows={...usSmPendingRows,data:[{...usSmPendingRows.data[0],review_status:'pending' as const}]}
    const wrapper=mountPage({globalGridEnabled:true,warehouseKey:'all',warehouse:null,view,
      rows:reviewRows,canReview:true,canArchive:true})
    await flushPromises()
    const grid=wrapper.findComponent({name:'MockGlobalGrid'})
    expect(grid.props('enableSelection')).toBe(true)
    grid.vm.$emit('selection-change',[{id:99}])
    await wrapper.vm.$nextTick()
    expect(wrapper.find('select[aria-label="批量操作"]').text()).toContain('批量归档')
    await wrapper.find('select[aria-label="批量操作"]').setValue('archive')
    const challenge={ok:false,status:409,json:async()=>({error_code:'MANUAL_BUSINESS_RISK_CONFIRMATION_REQUIRED',confirmation:'archive-grant',warnings:['归档风险']})}
    const fetchMock=vi.fn().mockResolvedValueOnce(challenge).mockResolvedValueOnce(challenge).mockResolvedValueOnce({ok:true,json:async()=>({
      results:[{order_id:99,ok:true,message:'已归档'}],success_count:1,failed_count:0,
    })})
    vi.stubGlobal('fetch',fetchMock)
    const confirm=vi.spyOn(window,'confirm').mockReturnValueOnce(false).mockReturnValueOnce(true)
    try {
      await wrapper.find('button.apply-batch').trigger('click')
      await flushPromises()
      expect(fetchMock).toHaveBeenCalledTimes(1)
      expect(confirm).toHaveBeenCalledTimes(1)
      await wrapper.find('button.apply-batch').trigger('click')
      await flushPromises()
      expect(fetchMock).toHaveBeenCalledTimes(3)
      expect(fetchMock.mock.calls[2][0]).toBe('/orders/archive/batch')
      expect(JSON.parse(fetchMock.mock.calls[2][1].body)).toEqual({order_ids:[99],risk_confirmation:'archive-grant'})
      expect(routerReload).toHaveBeenCalledWith({only:['rows','viewCounts']})
    } finally {
      confirm.mockRestore()
      vi.unstubAllGlobals()
    }
  })
  it('archives a legacy exception row without selecting warehouse retry', async () => {
    const wrapper=mountPage({globalGridEnabled:false,view:'exceptions',rows:usSmPendingRows,canArchive:true,canReview:false,canOperate:false})
    const api=vi.fn().mockResolvedValueOnce({ok:false,status:409,json:async()=>({error_code:'MANUAL_BUSINESS_RISK_CONFIRMATION_REQUIRED',confirmation:'legacy-grant',warnings:['归档风险']})})
      .mockResolvedValueOnce({ok:true,json:async()=>({results:[{order_id:99,ok:true,message:'已归档'}]})})
    vi.stubGlobal('fetch',api)
    const confirm=vi.spyOn(window,'confirm').mockReturnValue(true)
    try {
      await wrapper.get('input[aria-label^="选择归档"]').setValue(true)
      await wrapper.findAll('button').find(b=>b.text().includes('批量归档（1）'))!.trigger('click')
      await flushPromises()
      expect(confirm).toHaveBeenCalledTimes(1)
      expect(api.mock.calls.map(call=>JSON.parse(call[1].body))).toEqual([{order_ids:[99]},{order_ids:[99],risk_confirmation:'legacy-grant'}])
    } finally {confirm.mockRestore();vi.unstubAllGlobals();wrapper.unmount()}
  })
  it('adds bulk confirm shipment to the existing single footer only on authorized pending views',async()=>{
    const pending=mountPage({globalGridEnabled:true,warehouseKey:'all',warehouse:null,
      view:'pending',rows:usSmPendingRows,canReview:false,canOperate:true,canArchive:true})
    await flushPromises()
    pending.findComponent({name:'MockGlobalGrid'}).vm.$emit('selection-change',[{id:99}])
    await pending.vm.$nextTick()
    const options=pending.find('select[aria-label="批量操作"]')
    expect(options.text()).toContain('批量归档')
    expect(options.text()).toContain('批量已发货')
    expect(pending.findAll('[data-testid="grid-batch-footer"]')).toHaveLength(1)
    const unauthorized=mountPage({globalGridEnabled:true,view:'pending',rows:usSmPendingRows,
      canOperate:false,canReview:false,canArchive:true})
    // Non-operator users may not even receive this operational grid.
    expect(unauthorized.text()).not.toContain('批量已发货')
    const all=mountPage({globalGridEnabled:true,view:'all',rows:usSmPendingRows,canOperate:true,canArchive:true})
    // The full historical view is read-only for this bulk shipment action.
    expect(all.text()).not.toContain('批量已发货')
  })

  it('shows batch shipped for authorized issued orders in the same footer', async()=>{
    const issued=mountPage({globalGridEnabled:true,warehouseKey:'us-moreplus',view:'issued',
      rows:usSmPendingRows,canReview:false,canOperate:true,canArchive:true})
    await flushPromises()
    issued.findComponent({name:'MockGlobalGrid'}).vm.$emit('selection-change',[{id:99}])
    await issued.vm.$nextTick()
    expect(issued.find('select[aria-label="批量操作"]').text()).toContain('批量已发货')
    expect(issued.findAll('[data-testid="grid-batch-footer"]')).toHaveLength(1)
  })

  it('shows explicit preflight and confirmation before batch shipment, never sends real order in unit test',async()=>{
    routerReload.mockClear()
    const wrapper=mountPage({globalGridEnabled:true,warehouseKey:'all',warehouse:null,view:'pending',
      rows:usSmPendingRows,canReview:false,canOperate:true,canArchive:true})
    await flushPromises()
    wrapper.findComponent({name:'MockGlobalGrid'}).vm.$emit('selection-change',[{id:99}])
    await wrapper.vm.$nextTick()
    await wrapper.find('select[aria-label="批量操作"]').setValue('bulk_ship')
    const fetchMock=vi.fn()
      .mockResolvedValueOnce({ok:true,json:async()=>({
        token:'a'.repeat(48),expires_in_seconds:600,total:1,eligible_count:1,blocked_count:0,
        warning:'必须核实仓库真实出库',
        results:[{order_id:99,order_no:'007-OVERSEA-USSM-99',warehouse:'US-SM',
          tracking_number:'9400111899223856928888',eligible:true,message:'预检通过'}],
      })})
      .mockResolvedValueOnce({ok:true,json:async()=>({
        total:1,success_count:1,failed_count:0,auto_retry:false,woo_completed:false,
        results:[{order_id:99,order_no:'007-OVERSEA-USSM-99',warehouse:'US-SM',
          tracking_number:'9400111899223856928888',eligible:true,ok:true,status:'shipped',message:'ERP 已发货'}],
      })})
    vi.stubGlobal('fetch',fetchMock)
    try{
      await wrapper.find('button.apply-batch').trigger('click')
      await flushPromises()
      expect(fetchMock).toHaveBeenCalledTimes(1)
      expect(fetchMock.mock.calls[0][0]).toBe('/logistics/oversea/bulk-ship/preview')
      expect(JSON.parse((fetchMock.mock.calls[0][1] as {body:string}).body))
        .toEqual({order_ids:[99]})
      const modal=wrapper.get('[data-testid="oversea-bulk-ship-modal"]')
      expect(modal.text()).toContain('可确认 1 单')
      expect(modal.find('.confirm').attributes('disabled')).toBeDefined()
      expect(fetchMock).toHaveBeenCalledTimes(1)
      await modal.find('.oversea-bulk-ship-ack input').setValue(true)
      await modal.find('.confirm').trigger('click')
      await flushPromises()
      expect(fetchMock).toHaveBeenCalledTimes(2)
      expect(fetchMock.mock.calls[1][0]).toBe('/logistics/oversea/bulk-ship/apply')
      expect(JSON.parse((fetchMock.mock.calls[1][1] as {body:string}).body))
        .toEqual({token:'a'.repeat(48),confirmation:'CONFIRM_REAL_WAREHOUSE_DISPATCH'})
      expect(modal.text()).toContain('ERP 已确认发货 1 单')
      expect(routerReload).toHaveBeenCalledWith({only:['rows','viewCounts']})
    }finally{vi.unstubAllGlobals()}
  })

  it('blocks confirmation if all selected rows are ineligible and skips apply endpoint',async()=>{
    const wrapper=mountPage({globalGridEnabled:true,warehouseKey:'all',warehouse:null,view:'pending',
      rows:usSmPendingRows,canOperate:true,canArchive:true})
    await flushPromises()
    wrapper.findComponent({name:'MockGlobalGrid'}).vm.$emit('selection-change',[{id:99}])
    await wrapper.vm.$nextTick()
    await wrapper.find('select[aria-label="批量操作"]').setValue('bulk_ship')
    const fetchMock=vi.fn().mockResolvedValue({ok:true,json:async()=>({
      token:'b'.repeat(48),expires_in_seconds:600,total:1,eligible_count:0,blocked_count:1,
      warning:'MorePlus 须专属 OMS 核验',
      results:[{order_id:99,order_no:'007-OVERSEA-USSM-99',warehouse:'US-LA',
        tracking_number:'',eligible:false,message:'需核实 OMS 出库单'}],
    })})
    vi.stubGlobal('fetch',fetchMock)
    try{
      await wrapper.find('button.apply-batch').trigger('click')
      await flushPromises()
      const dialog=wrapper.get('[data-testid="oversea-bulk-ship-modal"]')
      expect(dialog.text()).toContain('阻断 1 单')
      await dialog.find('.oversea-bulk-ship-ack input').setValue(true)
      expect(dialog.find('.confirm').attributes('disabled')).toBeDefined()
      expect(fetchMock).toHaveBeenCalledTimes(1)
    }finally{vi.unstubAllGlobals()}
  })

  it('hides archive without orders.archive and allows stockout with permission', async () => {
    const reviewRows={...usSmPendingRows,data:[{...usSmPendingRows.data[0],review_status:'pending' as const}]}
    const noPermission=mountPage({globalGridEnabled:true,view:'review',rows:reviewRows,canReview:true,canArchive:false})
    await flushPromises()
    noPermission.findComponent({name:'MockGlobalGrid'}).vm.$emit('selection-change',[{id:99}])
    await noPermission.vm.$nextTick()
    expect(noPermission.find('select[aria-label="批量操作"]').text()).not.toContain('批量归档')
    const stockout=mountPage({globalGridEnabled:true,view:'stockout',rows:reviewRows,canReview:true,canArchive:true})
    await flushPromises()
    stockout.findComponent({name:'MockGlobalGrid'}).vm.$emit('selection-change',[{id:99}])
    await stockout.vm.$nextTick()
    expect(stockout.text()).toContain('批量归档')
  })
  it('allows archiving other overseas tabs without review permissions but still requires archive permission', async () => {
    const wrapper=mountPage({globalGridEnabled:true,view:'all',rows:usSmPendingRows,canReview:false,canArchive:true})
    await flushPromises()
    const grid=wrapper.findComponent({name:'MockGlobalGrid'})
    expect(grid.props('enableSelection')).toBe(true)
    grid.vm.$emit('selection-change',[{id:99}])
    await wrapper.vm.$nextTick()
    expect(wrapper.find('select[aria-label="批量操作"]').text()).toContain('批量归档')
  })
  it('provides a domestic-style batch footer for review selection', async () => {
    const reviewRows={...usSmPendingRows,data:[{...usSmPendingRows.data[0],review_status:'pending' as const}]}
    const wrapper=mountPage({globalGridEnabled:true,view:'review',rows:reviewRows,canReview:true})
    await flushPromises()
    const grid=wrapper.findComponent({name:'MockGlobalGrid'})
    grid.vm.$emit('selection-change',[{id:99}])
    await wrapper.vm.$nextTick()
    expect(wrapper.find('[data-testid="grid-batch-footer"]').exists()).toBe(true)
    expect(wrapper.find('select[aria-label="批量操作"]').text()).toContain('批量缺货')
    expect(wrapper.find('select[aria-label="批量操作"]').text()).toContain('批量驳回')
  })
})

describe('warehouse OMS portal inside the overseas page heading', () => {
  it('renders the 世迈 OMS link within the page heading, not the global header', () => {
    const wrapper=mountPage({ warehouseKey:'us-3sm', warehouse:warehouseOptions[1], view:'review' })
    const link=wrapper.find('.oversea-heading .warehouse-portal-link')
    expect(link.exists()).toBe(true)
    expect(link.text()).toContain('进入世迈仓库')
    expect(link.attributes('href')).toBe('https://oms.xlwms.com/login')
    expect(link.attributes('target')).toBe('_blank')
    expect(link.attributes('rel')).toBe('noopener noreferrer')
  })

  it('renders the ShipOut production portal for MorePlus in the same heading', () => {
    const wrapper=mountPage({ warehouseKey:'us-moreplus', warehouse:warehouseOptions[0], view:'pending' })
    const link=wrapper.find('.oversea-heading .warehouse-portal-link')
    expect(link.text()).toContain('进入 ShipOut 正式仓库')
    expect(link.attributes('href')).toBe('https://oms.shipout.com/z/#/login')
  })

  it.each([
    ['us-ny', 'US-NY', '美东纽约仓', 'https://oms.xlwms.com/login'],
    ['de-tianyun', 'DE', '德国天运仓', 'https://oms.xlwms.com/login'],
    ['ca', 'CA', '加拿大仓', 'https://order.wlwytech.com/ioms/'],
  ])('renders the %s portal in the existing heading across views', (key, code, label, href) => {
    for (const view of ['pending', 'review', 'shipped', 'exceptions', 'all', 'stockout'] as const) {
      const wrapper=mountPage({warehouseKey:key,warehouse:{key,id:3,code,label,carrier:'',url:'/logistics/oversea/'+key},view})
      const link=wrapper.find('.oversea-heading .warehouse-portal-link')
      expect(link.text()).toContain('进入'+label+'库')
      expect(link.attributes('href')).toBe(href)
      expect(link.attributes('target')).toBe('_blank')
      expect(link.attributes('rel')).toBe('noopener noreferrer')
      wrapper.unmount()
    }
  })

  it('hides the portal on the all-warehouse page or unsupported warehouse', () => {
    expect(mountPage({warehouseKey:'all',warehouse:null}).find('.warehouse-portal-link').exists()).toBe(false)
    expect(mountPage({warehouseKey:'unknown',warehouse:{key:'unknown',id:3,code:'UNKNOWN',label:'Unknown',carrier:'',url:'/logistics/oversea/unknown'}}).find('.warehouse-portal-link').exists()).toBe(false)
  })
})

describe('Oversea Dede file exchange workbench', () => {
  beforeEach(() => { routerPost.mockClear(); routerPatch.mockClear(); routerVisit.mockClear() })

  it('renders the unified read-only status column in the warehouse table', () => {
    const wrapper = mountPage({ rows: { ...usSmPendingRows, data:[statusRow] } })
    expect(wrapper.findAll('th').some((header) => header.text().includes('统一状态'))).toBe(true)
    expect(wrapper.find('.order-workflow-status').text()).toContain('已发货')
    expect(wrapper.find('.order-workflow-status .mvp-status').attributes('title')).toContain('只读投影')
  })

  it('enables inline progress editing only for rows granted orders edit scope, preserving logistics actions', () => {
    const editable = { ...usSmPendingRows.data[0], workflow_revision: 0, can_edit_workflow_status: true,
      workflow_status_projection: {code:'sending',en:'Sending',zh:'待发',color:'neutral',source:'canonical_projection',mutable:true} }
    const options = [
      {code:'sending',sequence:'1.1',en:'Sending',zh:'待发',color:'neutral',mutable:true},
      {code:'creating',sequence:'2.4',en:'Creating',zh:'创作沟通',color:'neutral',mutable:true},
    ]
    const page = mountPage({ rows: {...usSmPendingRows,data:[editable]}, workflowStatusOptions: options })
    expect(page.find('select[aria-label^="订单工作状态"]').exists()).toBe(true)
    expect(page.find('select[aria-label^="订单工作状态"] option').text()).toContain('1.1 · 待发')
    expect(page.text()).toContain('下载仓库下单表')
    const restricted = mountPage({ rows: {...usSmPendingRows,data:[{...editable,can_edit_workflow_status:false}]}, workflowStatusOptions: options })
    expect(restricted.find('select[aria-label^="订单工作状态"]').exists()).toBe(false)
    expect(restricted.find('.order-workflow-status').text()).toContain('待发')
  })

  it('exposes the real XLSX round-trip flow and provider evidence', () => {
    const wrapper = mountPage()
    expect(wrapper.find('a[href="/logistics/oversea/us-moreplus/export"]').text()).toContain('下载仓库下单表')
    expect(wrapper.find('input[type="file"]').attributes('accept')).toBe('.xlsx,.csv,.txt')
    expect(wrapper.text()).toContain('上传物流回传表')
    expect(wrapper.text()).toContain('上传当前仓库真实回传 XLSX')
    expect(wrapper.text()).toContain('USPS Ground Advantage')
    expect(wrapper.text()).toContain('Pending')
    expect(wrapper.text()).toContain('ERP确认时间')
    expect(wrapper.text()).toContain('确认导入并标记已发货')
    expect(wrapper.text()).toContain('不会阻止发货')
  })

  it('keeps 3SM file return disabled and exposes manual confirm after tracking entry', async () => {
    const wrapper = mountPage({ warehouseKey: 'us-3sm', warehouse: warehouseOptions[1], trackingImportPreview: null, rows: usSmPendingRows })
    expect(wrapper.text()).not.toContain('上传物流回传表')
    expect(wrapper.text()).toContain('审核通过后，下载订单文件')
    expect(wrapper.text()).toContain('确认发货')
    expect(wrapper.find('a[href="/logistics/oversea/us-3sm/export"]').text()).toContain('批量下载订单文件')
    expect(wrapper.find('a.xlwms-manual-download').attributes('href')).toBe('/logistics/oversea/us-3sm/orders/99/manual-export')

    const input = wrapper.find('input.tracking-input')
    await input.setValue('9400111899223856928599')
    const button = wrapper.findAll('button').find(button => button.text() === '确认发货')
    expect(button).toBeTruthy()
    await button!.trigger('click')
    expect(routerPost).toHaveBeenCalledWith(
      '/logistics/oversea/us-3sm/orders/99/manual-ship',
      { tracking_number: '9400111899223856928599' },
      { preserveScroll: true },
    )
  })

  it('allows manual ERP + AfterShip confirmation even when old OMS was canceled', async () => {
    const oldOms = { state:'draft_cancelled_confirmed', oms_order_no:'OBS-OLD',
      oms_status_code:'4', oms_status_checked_at:null, oms_tracking_no:null,
      failure_code:null, oms_status_failure_code:null }
    const page = mountPage({ warehouseKey:'us-3sm', warehouse:warehouseOptions[1],
      trackingImportPreview:null, rows:{ ...usSmPendingRows, data:[{ ...usSmPendingRows.data[0], xlwms:oldOms }] } })
    await page.find('input.tracking-input').setValue('1Z4X98060309743276')
    await page.find('button.manual-ship-button').trigger('click')
    expect(routerPost).toHaveBeenCalledWith(
      '/logistics/oversea/us-3sm/orders/99/manual-ship',
      { tracking_number:'1Z4X98060309743276' },
      { preserveScroll:true }
    )
    expect(page.text()).not.toContain('OMS 已有出库记录：必须先查到')
  })

  it('keeps older bulk OMS dispatch hidden while showing a single operator action', () => {
    const wrapper=mountPage({warehouseKey:'us-3sm',warehouse:warehouseOptions[1],
      trackingImportPreview:null,rows:usSmPendingRows,xlwmsBatchEnabled:true})
    expect(wrapper.find('button.xlwms-batch-button').exists()).toBe(false)
    expect(wrapper.find('td.xlwms-cell a.xlwms-manual-download').text()).toBe('下载订单文件')
    expect(wrapper.text()).not.toContain('世迈 OMS · API 发货 / 状态')
  })

  it('does not expose warehouse sync to a non-US-SM page or unauthorized operator', () => {
    expect(mountPage({warehouseKey:'us-moreplus'}).find('button.xlwms-batch-button').exists()).toBe(false)
    expect(mountPage({warehouseKey:'us-3sm',warehouse:warehouseOptions[1],canOperate:false}).find('button.xlwms-batch-button').exists()).toBe(false)
  })

  it('blocks 3SM manual confirm in the browser until tracking exists', async () => {
    const wrapper = mountPage({ warehouseKey: 'us-3sm', warehouse: warehouseOptions[1], trackingImportPreview: null, rows: usSmPendingRows })
    const button = wrapper.findAll('button').find(button => button.text() === '确认发货')
    expect(button).toBeTruthy()
    await button!.trigger('click')
    expect(routerPost).not.toHaveBeenCalledWith(
      '/logistics/oversea/us-3sm/orders/99/manual-ship',
      expect.anything(),
      expect.anything(),
    )
    expect(wrapper.text()).toContain('请先填写真实 Tracking')
  })



  it('uses manual order download regardless of OMS session connection', () => {
    const page=mountPage({warehouseKey:'us-3sm',warehouse:warehouseOptions[1],
      xlwmsOmsWebEnabled:false,rows:usSmPendingRows,trackingImportPreview:null})
    const cell=page.find('td.xlwms-cell')
    expect(cell.text()).toContain('人工导入 OMS')
    const link=cell.find('a.xlwms-manual-download')
    expect(link.exists()).toBe(true)
    expect(link.attributes('href')).toBe('/logistics/oversea/us-3sm/orders/99/manual-export')
    expect(link.text()).toBe('下载订单文件')
    expect(page.text()).toContain('OMS 人工导入草稿')
    expect(page.text()).not.toContain('一键下发草稿')
    expect(page.find('button.xlwms-batch-button').exists()).toBe(false)
  })

  it('keeps history collapsed and offers a new download even after earlier canceled OMS', () => {
    const row={...usSmPendingRows.data[0],xlwms:{
      state:'draft_cancelled_confirmed',oms_order_no:'OBS-CANCELLED',oms_status_code:'4',
      oms_status_checked_at:null,oms_tracking_no:null,failure_code:null,oms_status_failure_code:null,
    }}
    const page=mountPage({warehouseKey:'us-3sm',warehouse:warehouseOptions[1],
      trackingImportPreview:null,rows:{...usSmPendingRows,data:[row]}})
    const cell=page.find('td.xlwms-cell')
    expect(cell.find('a.xlwms-manual-download').text()).toBe('重新下载订单文件')
    expect(cell.find('details.xlwms-history').exists()).toBe(true)
    expect(cell.find('details.xlwms-history').attributes('open')).toBeUndefined()
    expect(cell.text()).toContain('导入前先查看当前草稿箱')
    expect(cell.text()).not.toContain('申请审核')
  })

  it('uses the same manual export when historical ERP shipment was shipped', () => {
    const row={...usSmPendingRows.data[0],shipment_status:'shipped',web_draft:{
      state:'oms_draft_created',oms_order_no:'OBS-LAST',attempt_ref:'BYL-WEB-OLD',failure_code:null,
    }}
    const page=mountPage({warehouseKey:'us-3sm',warehouse:warehouseOptions[1],
      trackingImportPreview:null,rows:{...usSmPendingRows,data:[row]}})
    const cell=page.find('td.xlwms-cell')
    expect(cell.find('a.xlwms-manual-download').text()).toBe('重新下载订单文件')
    expect(cell.find('a.xlwms-manual-download').attributes('href')).toContain('/manual-export')
    expect(page.text()).not.toContain('世迈仓尚未连接')
  })

  it('does not use browser API and never exposes automatic dispatch control', () => {
    const page=mountPage({warehouseKey:'us-3sm',warehouse:warehouseOptions[1],
      trackingImportPreview:null,rows:usSmPendingRows,xlwmsOmsWebEnabled:true})
    const cell=page.find('td.xlwms-cell')
    expect(cell.find('button.xlwms-action.primary').exists()).toBe(false)
    expect(cell.find('a.xlwms-manual-download').exists()).toBe(true)
    expect(page.text()).not.toContain('正在检查草稿箱…')
    expect(page.text()).toContain('查看仓库草稿箱')
  })

  it('allows unified review actions from all overseas warehouses', async () => {
    const reviewRows = { data: [{
      line: 1, order_id: 77, erp_order_id: '007-OVERSEA-ALL-77', order_url: '/orders/77', recipient_name: 'Recipient', country: 'US',
      warehouse_id: 1, warehouse_name: '美西 MorePlus 仓', carrier: 'USPS', service: null, carrier_selection_source: 'automatic',
      tracking_number: null, progress: 'pending_review', note: null, review_status: 'pending' as const, shipment_status: 'pending', items: [{ sku: 'SKU-77', quantity: 1 }],
    }], current_page: 1, last_page: 1, per_page: 50, total: 1, from: 1, to: 1 }
    const wrapper = mountPage({ warehouseKey: 'all', warehouse: null, view: 'review', rows: reviewRows, trackingImportPreview: null, canReview: true, canOperate: false })
    expect(wrapper.text()).toContain('通过')
    expect(wrapper.text()).toContain('驳回')
    expect(wrapper.find('select.cell-select.carrier').attributes('disabled')).toBeDefined()
    expect(wrapper.find('select.cell-select.service').attributes('disabled')).toBeDefined()
    expect(wrapper.find('input.tracking-input').attributes('disabled')).toBeDefined()
    const approve = wrapper.findAll('button').find(button => button.text() === '通过')
    await approve!.trigger('click')
    expect(routerPost).toHaveBeenCalledWith('/logistics/oversea/orders/77/approve', { note: null }, { preserveScroll: true, preserveState: true })
  })

  it('uses canonical compact pagination and per-page / quick-jump controls', async () => {
    const wrapper = mountPage({
      rows: { data: [], current_page: 18, last_page: 36, per_page: 50, total: 1800, from: 851, to: 900 },
      trackingImportPreview: null,
    })
    expect(wrapper.text()).toContain('共 1800 条')
    expect(wrapper.text()).toContain('第 18 / 36 页')
    expect(wrapper.text()).toContain('851–900 / 1800')
    expect(wrapper.text()).toContain('首页')
    expect(wrapper.text()).toContain('末页')
    expect(wrapper.findAll('.page-ellipsis').length).toBeGreaterThan(0)
    expect(wrapper.findAll('.pagination button').length).toBeLessThan(15)
    const pageSize = wrapper.find('.page-size select')
    expect(pageSize.findAll('option').map(option => option.text())).toEqual(['20','50','100'])
    await pageSize.setValue('100')
    expect(routerVisit).toHaveBeenCalledWith('/logistics/oversea/us-moreplus?view=pending&page=1&per_page=100', { preserveScroll: true, preserveState: true })

    const jump = wrapper.find('input[aria-label="跳转页码"]')
    await jump.setValue('30')
    await jump.trigger('keyup.enter')
    expect(routerVisit).toHaveBeenCalledWith('/logistics/oversea/us-moreplus?view=pending&page=30&per_page=50', { preserveScroll: true, preserveState: true })
  })

  it('keeps the review decision column sticky and exposes canonical column settings', async () => {
    const wrapper = mountPage({ trackingImportPreview: null })
    expect(wrapper.find('th.sticky-decision').text()).toBe('审核')
    const trigger = wrapper.find('button[aria-label="列设置"]')
    expect(trigger.exists()).toBe(true)
    await trigger.trigger('click')
    expect(wrapper.text()).toContain('列设置')
    expect(wrapper.text()).toContain('订单号')
    expect(wrapper.text()).toContain('Stock 仓库')
  })

  it('applies the frozen preview token through the selected warehouse route', async () => {
    const wrapper = mountPage()
    const button = wrapper.findAll('button').find(button => button.text().includes('确认导入并标记已发货'))
    expect(button).toBeTruthy()
    await button!.trigger('click')
    expect(routerPost).toHaveBeenCalledWith('/logistics/oversea/us-moreplus/tracking-import/apply', { token: 'a'.repeat(64) }, { preserveScroll: true })
  })
  it('uses the common risk confirmation for overseas batch return', async () => {
    const wrapper=mountPage({trackingImportPreview:{...preview,risk_count:1}})
    const post=vi.spyOn(axios,'post').mockRejectedValueOnce({isAxiosError:true,response:{status:409,data:{error_code:'MANUAL_BUSINESS_RISK_CONFIRMATION_REQUIRED',confirmation:'batch-grant',warnings:['缺货记录']}}})
      .mockResolvedValueOnce({data:{applied_count:1,blocked_count:0,failed_count:0,message:'登记完成'}})
    const confirm=vi.spyOn(window,'confirm').mockReturnValue(true)
    try{
      expect(wrapper.text()).toContain('风险待确认 1')
      await wrapper.findAll('button').find(b=>b.text().includes('确认导入并标记已发货'))!.trigger('click')
      await flushPromises()
      expect(confirm).toHaveBeenCalledTimes(1)
      expect(post.mock.calls.map(call=>call[1])).toEqual([{token:'a'.repeat(64)},{token:'a'.repeat(64),risk_confirmation:'batch-grant'}])
    }finally{wrapper.unmount();post.mockRestore();confirm.mockRestore()}
  })
  it('applies ready rows even when another preview row is blocked', async () => {
    const wrapper = mountPage({trackingImportPreview:{...preview,blocked_count:1}})
    const button = wrapper.findAll('button').find(button => button.text().includes('确认导入并标记已发货'))
    expect(button).toBeTruthy()
    expect(button!.attributes('disabled')).toBeUndefined()
    await button!.trigger('click')
    expect(routerPost).toHaveBeenCalledWith('/logistics/oversea/us-moreplus/tracking-import/apply', { token: 'a'.repeat(64) }, { preserveScroll: true })
  })
  it('shows MorePlus ShipOut inline but does not enable any sandbox write by default', async () => {
    const morePlusRows={...usSmPendingRows,data:[{...usSmPendingRows.data[0],
      warehouse_id:1,warehouse_name:'美西 MorePlus 仓',erp_order_id:'007-1029-c99999'}]}
    const wrapper=mountPage({rows:morePlusRows,trackingImportPreview:null,
      shipoutSandboxReadEnabled:false,shipoutSandboxDispatchEnabled:false})
    expect(wrapper.text()).toContain('MorePlus ShipOut · API / 物流')
    expect(wrapper.text()).toContain('API 发货未开通')
    expect(wrapper.find('[data-shipout-order-id="99"]').exists()).toBe(true)
    expect(wrapper.text()).toContain('当前请继续使用')
    expect(wrapper.findAll('button').some(b=>b.text()==='确认仅沙盒推送')).toBe(false)
    expect(wrapper.find('[data-shipout-order-id="99"] button').exists()).toBe(false)
  })

  it('MorePlus preflight renders server blocker reasons and never submits a write', async () => {
    const morePlusRows={...usSmPendingRows,data:[{...usSmPendingRows.data[0],warehouse_id:1,
      warehouse_name:'美西 MorePlus 仓',erp_order_id:'007-1029-c99999'}]}
    const fetchMock=vi.fn().mockResolvedValue({ok:true,json:async()=>({
      order_id:99,ship_date:'2026-10-30',order_no:'C99999-007',items:[{omsSku:'UAT',qty:1}],
      blockers:['SANDBOX_DISPATCH_DISABLED'],ready:false,payload_hash:null,already_attempted:false,
    })})
    vi.stubGlobal('fetch',fetchMock)
    try {
      const wrapper=mountPage({rows:morePlusRows,trackingImportPreview:null,shipoutSandboxDispatchEnabled:true})
      await wrapper.find('[data-shipout-order-id="99"] button.xlwms-action').trigger('click')
      await vi.waitFor(()=>expect(wrapper.text()).toContain('沙盒推送未启用'))
      expect(wrapper.text()).not.toContain('确认仅沙盒推送')
      expect(fetchMock).toHaveBeenCalledTimes(1)
      expect(fetchMock.mock.calls[0][0]).toContain('/us-moreplus/orders/99/shipout/preflight')
      expect(fetchMock.mock.calls[0][1].method).toBe('GET')
    } finally { vi.unstubAllGlobals() }
  })

  it('MorePlus allows a single sandbox send only for a matching whitelisted order after preflight', async () => {
    const morePlusRows={...usSmPendingRows,data:[{...usSmPendingRows.data[0],warehouse_id:1,
      warehouse_name:'美西 MorePlus 仓',erp_order_id:'007-1029-c99999'}]}
    document.head.insertAdjacentHTML('beforeend','<meta name="csrf-token" content="SHIPOUT-TEST-CSRF">')
    const fetchMock=vi.fn()
      .mockResolvedValueOnce({ok:true,json:async()=>({
        order_id:99,ship_date:'2026-10-30',order_no:'C99999-007',
        items:[{omsSku:'UAT',qty:1}],blockers:[],ready:true,payload_hash:'a'.repeat(64),
        already_attempted:false,
      })})
      .mockResolvedValueOnce({ok:true,json:async()=>({
        status:'acknowledged',result_code:'ASYNC_ACCEPTED_QUERY_REQUIRED',provider_order_id:'OMS-SANDBOX-1',
      })})
    vi.stubGlobal('fetch',fetchMock)
    try {
      const wrapper=mountPage({rows:morePlusRows,trackingImportPreview:null,
        shipoutSandboxReadEnabled:true,shipoutSandboxDispatchEnabled:true,
        shipoutSandboxAuthorizedOrderNo:'C99999-007'})
      await wrapper.find('[data-shipout-order-id="99"] button.xlwms-action').trigger('click')
      await vi.waitFor(()=>expect(wrapper.text()).toContain('确认仅沙盒推送'))
      await wrapper.find('button.xlwms-action.primary').trigger('click')
      await vi.waitFor(()=>expect(wrapper.text()).toContain('尚不能标记已发货'))
      expect(fetchMock).toHaveBeenCalledTimes(2)
      const [url,options]=fetchMock.mock.calls[1]
      expect(url).toContain('/us-moreplus/orders/99/shipout/send')
      expect(JSON.parse(options.body)).toEqual({
        ship_date:'2026-10-30',shipping_mode:'9',payload_hash:'a'.repeat(64),confirmation:'SUBMIT_US_LA_ORDER_99',
      })
      expect(wrapper.text()).not.toContain('确认仅沙盒推送')
    } finally {
      vi.unstubAllGlobals()
      document.head.querySelector('meta[name="csrf-token"]')?.remove()
    }
  })

  it('MorePlus renders provider tracking as read-only and does not write ERP or Woo', async () => {
    const morePlusRows={...usSmPendingRows,data:[{...usSmPendingRows.data[0],warehouse_id:1,
      warehouse_name:'美西 MorePlus 仓',erp_order_id:'007-1029-c99999'}]}
    document.head.insertAdjacentHTML('beforeend','<meta name="csrf-token" content="SHIPOUT-TEST-CSRF">')
    const request=vi.fn().mockResolvedValue({ok:true,json:async()=>({
      state:'ready_for_erp_review',reason:'WAREHOUSE_SHIPPED_WITH_TRACKING',
      order_no:'C99999-007',tracking_number:'9400TESTTRACK',
      shipped_time_utc:'2026-10-29 10:00:00',carrier_id:1,read_only:true,
      erp_shipment_unchanged:true,woo_unchanged:true,
    })})
    vi.stubGlobal('fetch',request)
    try {
      const wrapper=mountPage({rows:morePlusRows,trackingImportPreview:null,
        shipoutSandboxReadEnabled:true})
      const button=wrapper.findAll('button').find(b=>b.text()==='查询物流状态')
      expect(button).toBeTruthy()
      await button!.trigger('click')
      await vi.waitFor(()=>expect(wrapper.text()).toContain('9400TESTTRACK'))
      expect(wrapper.text()).toContain('未同步 Woo')
      expect(request).toHaveBeenCalledTimes(1)
      expect(request.mock.calls[0][1].method).toBe('POST')
      expect(routerPost).not.toHaveBeenCalled()
      expect(routerVisit).not.toHaveBeenCalled()
    } finally {
      vi.unstubAllGlobals()
      document.head.querySelector('meta[name="csrf-token"]')?.remove()
    }
  })

  it('MorePlus tracking apply requires a new server-confirmed shipped state and explicit Dev flag', async () => {
    const morePlusRows={...usSmPendingRows,data:[{...usSmPendingRows.data[0],
      warehouse_id:1,warehouse_name:'美西 MorePlus 仓'}]}
    document.head.insertAdjacentHTML('beforeend','<meta name="csrf-token" content="SHIPOUT-TEST-CSRF">')
    const signedReadback={
      state:'ready_for_erp_review',reason:'WAREHOUSE_SHIPPED_WITH_TRACKING',
      order_no:'C99999-007',tracking_number:'9400PROVIDERCONFIRMED',
      shipped_time_utc:'2026-10-29 10:00:00',carrier_id:1,
      read_only:true,erp_shipment_unchanged:true,woo_unchanged:true,
    }
    const api=vi.fn()
      .mockResolvedValueOnce({ok:true,json:async()=>signedReadback})
      .mockResolvedValueOnce({ok:true,json:async()=>({
        status:'erp_shipment_updated',tracking_number:'9400PROVIDERCONFIRMED',woo_sync:'pending_vita',
      })})
    vi.stubGlobal('fetch',api)
    try {
      const wrapper=mountPage({rows:morePlusRows,trackingImportPreview:null,
        shipoutSandboxReadEnabled:true,shipoutSandboxTrackingApplyEnabled:true})
      const refresh=wrapper.findAll('button').find(b=>b.text()==='查询物流状态')
      await refresh!.trigger('click')
      await vi.waitFor(()=>expect(wrapper.text()).toContain('9400PROVIDERCONFIRMED'))
      const apply=wrapper.findAll('button').find(b=>b.text()==='确认 Tracking 回写 ERP')
      expect(apply).toBeTruthy()
      await apply!.trigger('click')
      await vi.waitFor(()=>expect(wrapper.text()).toContain('Vita 仍需同步 WooCommerce'))
      expect(api).toHaveBeenCalledTimes(2)
      expect(api.mock.calls[1][0]).toContain('/us-moreplus/orders/99/shipout/apply')
      expect(JSON.parse(api.mock.calls[1][1].body)).toEqual({
        tracking_number:'9400PROVIDERCONFIRMED',confirmation:'APPLY_US_LA_TRACKING_99',
      })
      expect(routerPost).not.toHaveBeenCalled()
      expect(routerVisit).not.toHaveBeenCalled()
    } finally {
      vi.unstubAllGlobals()
      document.head.querySelector('meta[name="csrf-token"]')?.remove()
    }
  })



  it('keeps overseas batch sync contextual and removes the duplicate header action', async () => {
    const shipped={...usSmPendingRows.data[0],source_type:'woocommerce',tracking_sync_status:'pending',
      shipment_status:'shipped',tracking_number:'TRACK-USSM-1',shipped_at:'2026-10-29T00:00:00Z'}
    const wrapper=mountPage({warehouseKey:'us-3sm',warehouse:warehouseOptions[1],
      canTrackingSync:true,trackingImportPreview:null,rows:{...usSmPendingRows,data:[shipped]}})
    expect(wrapper.text()).toContain('同步官网物流')
    expect(wrapper.find('.oversea-file-actions button').text()).not.toContain('同步官网物流')
    expect(wrapper.find('button.xlwms-batch-button').exists()).toBe(false)
    await wrapper.find('input[aria-label^="选择同步"]').setValue(true)
    const batch=wrapper.findAll('button').find(b=>b.text()==='批量同步官网物流')
    expect(batch).toBeTruthy()
    await batch!.trigger('click')
    expect(routerPost).toHaveBeenCalledWith('/logistics/tracking-outbound/selected',
      {order_ids:[99],manual_override:false},expect.objectContaining({preserveScroll:true}))
    expect(mountPage({canTrackingSync:false}).text()).not.toContain('同步官网物流')

    const conflict={...shipped,tracking_sync_status:'conflict',tracking_sync_reason:'官网已有相同 Tracking，但物流商不一致'}
    const conflictWrapper=mountPage({warehouseKey:'us-3sm',warehouse:warehouseOptions[1],
      canTrackingSync:true,trackingImportPreview:null,rows:{...usSmPendingRows,data:[conflict]}})
    expect(conflictWrapper.text()).toContain('冲突待核对')
    expect(conflictWrapper.find('input[aria-label^="选择同步"]').exists()).toBe(false)
    const recover=conflictWrapper.findAll('tbody button').filter(b=>b.text()==='重新同步')
    expect(recover).toHaveLength(1)
    const post=vi.spyOn(axios,'post').mockRejectedValueOnce({isAxiosError:true,response:{status:409,data:{error_code:'MANUAL_BUSINESS_RISK_CONFIRMATION_REQUIRED',confirmation:'sync-token',warnings:['历史同步冲突']}}})
      .mockResolvedValueOnce({data:{status:'not_completed',message:'官网仍有冲突'}})
    const confirm=vi.spyOn(window,'confirm').mockReturnValue(true)
    try {
      await recover[0].trigger('click')
      await flushPromises()
      expect(confirm).toHaveBeenCalledTimes(1)
      expect(post.mock.calls.map(call=>call[1])).toEqual([{order_ids:[99],recover_failure:true},{order_ids:[99],recover_failure:true,risk_confirmation:'sync-token'}])
      expect(conflictWrapper.text()).toContain('官网仍有冲突')
    } finally {post.mockRestore();confirm.mockRestore()}
  })

  it('MorePlus specified service group re-preflights mode 10 and binds send to it', async () => {
    const rows={...usSmPendingRows,data:[{...usSmPendingRows.data[0],
      warehouse_id:1,warehouse_name:'美西 MorePlus 仓'}]}
    document.head.insertAdjacentHTML('beforeend','<meta name="csrf-token" content="SHIPOUT-TEST-CSRF">')
    const mock=vi.fn()
      .mockResolvedValueOnce({ok:true,json:async()=>({
        order_id:99,ship_date:'2026-10-30',shipping_mode:'10',order_no:'C99999-007',
        items:[{omsSku:'UAT',qty:1}],blockers:[],ready:true,payload_hash:'b'.repeat(64),
      })})
      .mockResolvedValueOnce({ok:true,json:async()=>({
        status:'acknowledged',result_code:'ASYNC_ACCEPTED_QUERY_REQUIRED',
      })})
    vi.stubGlobal('fetch',mock)
    try {
      const wrapper=mountPage({rows,trackingImportPreview:null,
        shipoutSandboxReadEnabled:true,shipoutSandboxDispatchEnabled:true,
        shipoutSandboxAuthorizedOrderNo:'C99999-007',
        shipoutSandboxSpecifiedChannel:{id:'1993981773496696833',label:'USPS GA'}})
      const select=wrapper.find('[data-shipout-order-id="99"] select')
      expect(select.exists()).toBe(true)
      await select.setValue('10')
      await wrapper.find('[data-shipout-order-id="99"] button.xlwms-action').trigger('click')
      await vi.waitFor(()=>expect(wrapper.text()).toContain('确认仅沙盒推送'))
      expect(mock.mock.calls[0][0]).toContain('shipout/preflight?mode=10')
      await wrapper.find('button.xlwms-action.primary').trigger('click')
      await vi.waitFor(()=>expect(mock).toHaveBeenCalledTimes(2))
      expect(JSON.parse(mock.mock.calls[1][1].body).shipping_mode).toBe('10')
      expect(JSON.parse(mock.mock.calls[1][1].body).payload_hash).toBe('b'.repeat(64))
      expect(wrapper.text()).not.toContain('确认仅沙盒推送')
    } finally {
      vi.unstubAllGlobals()
      document.head.querySelector('meta[name="csrf-token"]')?.remove()
    }
  })

  it('shows warehouse actual carrier and time but suppresses ERP apply for synthetic mock tracking', async () => {
    const rows={...usSmPendingRows,data:[{...usSmPendingRows.data[0],
      warehouse_id:1,warehouse_name:'美西 MorePlus 仓'}]}
    document.head.insertAdjacentHTML('beforeend','<meta name="csrf-token" content="SHIPOUT-TEST-CSRF">')
    const mock=vi.fn().mockResolvedValueOnce({ok:true,json:async()=>({
      state:'ready_for_erp_review',reason:'WAREHOUSE_SHIPPED_WITH_TRACKING',
      order_no:'C99999-007',tracking_number:'mock_2_TEST',
      carrier_id:2,shipped_time_utc:'2026-10-29 09:40:37',
      read_only:true,erp_shipment_unchanged:true,woo_unchanged:true,
    })})
    vi.stubGlobal('fetch',mock)
    try {
      const wrapper=mountPage({rows,trackingImportPreview:null,
        shipoutSandboxReadEnabled:true,shipoutSandboxTrackingApplyEnabled:true})
      const b=wrapper.findAll('button').find(x=>x.text()==='查询物流状态')
      await b!.trigger('click')
      await vi.waitFor(()=>expect(wrapper.text()).toContain('mock_2_TEST'))
      expect(wrapper.text()).toContain('仓库实际物流商：UPS')
      expect(wrapper.text()).toContain('2026-10-29 09:40:37')
      expect(wrapper.text()).toContain('沙盒模拟单号，仅验收 API 状态')
      expect(wrapper.findAll('button').some(b=>b.text()==='确认 Tracking 回写 ERP')).toBe(false)
      expect(mock).toHaveBeenCalledTimes(1)
    } finally {
      vi.unstubAllGlobals()
      document.head.querySelector('meta[name="csrf-token"]')?.remove()
    }
  })


  it('keeps previous OMS records folded and provides repeat XLSX download', () => {
    const row={...usSmPendingRows.data[0],shipment_status:'shipped',xlwms:{
      state:'batch_existing',oms_order_no:'OBS-OLD',oms_status_code:'5',
      oms_status_checked_at:null,oms_tracking_no:null,failure_code:null,oms_status_failure_code:null,
    },web_draft:{state:'oms_draft_created',oms_order_no:'OBS-LAST',attempt_ref:'BYL-1',failure_code:null}}
    const page=mountPage({warehouseKey:'us-3sm',warehouse:warehouseOptions[1],
      trackingImportPreview:null,rows:{...usSmPendingRows,data:[row]}})
    const cell=page.find('td.xlwms-cell')
    expect(cell.find('a.xlwms-manual-download').text()).toBe('重新下载订单文件')
    expect(cell.find('details.xlwms-history').exists()).toBe(true)
    expect(cell.find('details.xlwms-history').attributes('open')).toBeUndefined()
    expect(cell.find('input.xlwms-reship-reason').exists()).toBe(false)
  })

  it('requires overseas review approval before downloading', () => {
    const row={...usSmPendingRows.data[0],review_status:'pending' as const}
    const page=mountPage({warehouseKey:'us-3sm',warehouse:warehouseOptions[1],
      trackingImportPreview:null,rows:{...usSmPendingRows,data:[row]}})
    const cell=page.find('td.xlwms-cell')
    expect(cell.text()).toContain('审核通过后可下载')
    expect(cell.find('a.xlwms-manual-download').exists()).toBe(false)
  })

})


describe('ShipOut Production V1 isolated from Sandbox', () => {
  const morePlusRows={...usSmPendingRows,data:[{...usSmPendingRows.data[0],warehouse_id:1,
    warehouse_name:'美西 MorePlus 仓',erp_order_id:'007-1031-c99999'}]}

  it('shows the real API integration as safely disabled without emitting a send button', () => {
    const wrapper=mountPage({rows:morePlusRows,trackingImportPreview:null,shipoutProductionUi:true,
      shipoutProductionReadEnabled:false,shipoutProductionDispatchEnabled:false})
    expect(wrapper.text()).toContain('待发货 · 可预检')
    expect(wrapper.text()).toContain('当前未开通')
    expect(wrapper.text()).not.toContain('确认提交正式仓')
    expect(wrapper.find('[data-shipout-order-id="99"] button').exists()).toBe(false)
  })

  it('supports a real read-only preflight and blocks send when Production dispatch is off', async () => {
    const fetchMock=vi.fn().mockResolvedValue({ok:true,json:async()=>({
      order_id:99,ship_date:'2026-11-02',order_no:'C99999-007',items:[{omsSku:'TEST-SKU',qty:1}],
      shipping_mode:'9',blockers:[],ready:true,payload_hash:'a'.repeat(64),already_attempted:false,
    })})
    vi.stubGlobal('fetch',fetchMock)
    try {
      const wrapper=mountPage({rows:morePlusRows,trackingImportPreview:null,shipoutProductionUi:true,
        shipoutProductionReadEnabled:true,shipoutProductionDispatchEnabled:false})
      const previewButton=wrapper.findAll('button').find(b=>b.text()==='正式 API 预检')
      expect(previewButton).toBeTruthy()
      await previewButton!.trigger('click')
      await vi.waitFor(()=>expect(wrapper.text()).toContain('TEST-SKU × 1'))
      expect(wrapper.text()).toContain('正式发货未授权')
      expect(wrapper.text()).not.toContain('确认提交正式仓')
      expect(fetchMock).toHaveBeenCalledTimes(1)
      expect(fetchMock.mock.calls[0][0]).toContain('/shipout/production/preflight')
      expect(fetchMock.mock.calls[0][1].method).toBe('GET')
    } finally { vi.unstubAllGlobals() }
  })

  it('sends a fake provider order once and does not mark shipped or retry', async () => {
    document.head.insertAdjacentHTML('beforeend','<meta name="csrf-token" content="V1-TEST-CSRF">')
    const fetchMock=vi.fn()
      .mockResolvedValueOnce({ok:true,json:async()=>({
        order_id:99,ship_date:'2026-11-02',order_no:'C99999-007',items:[{omsSku:'TEST-SKU',qty:1}],
        shipping_mode:'9',blockers:[],ready:true,payload_hash:'a'.repeat(64),already_attempted:false,
      })})
      .mockResolvedValueOnce({ok:true,json:async()=>({
        status:'acknowledged',provider_order_id:'SYNTHETIC-ORDER',result_code:'ASYNC_ACCEPTED_QUERY_REQUIRED',
      })})
    vi.stubGlobal('fetch',fetchMock)
    try {
      const wrapper=mountPage({rows:morePlusRows,trackingImportPreview:null,shipoutProductionUi:true,
        shipoutProductionReadEnabled:true,shipoutProductionDispatchEnabled:true})
      await wrapper.findAll('button').find(b=>b.text()==='正式 API 预检')!.trigger('click')
      await vi.waitFor(()=>expect(wrapper.text()).toContain('确认提交正式仓 · 仅一次'))
      await wrapper.findAll('button').find(b=>b.text().includes('确认提交正式仓'))!.trigger('click')
      await vi.waitFor(()=>expect(wrapper.text()).toContain('API ACK 已受理'))
      expect(fetchMock).toHaveBeenCalledTimes(2)
      const [url,opts]=fetchMock.mock.calls[1]
      expect(url).toContain('/shipout/production/send')
      expect(opts.method).toBe('POST')
      expect(JSON.parse(opts.body)).toEqual({
        ship_date:'2026-11-02',shipping_mode:'9',payload_hash:'a'.repeat(64),
        confirmation:'SUBMIT_SHIPOUT_ORDER_99',
      })
      expect(wrapper.text()).not.toContain('确认提交正式仓 · 仅一次')
    } finally {
      vi.unstubAllGlobals()
      document.head.querySelector('meta[name="csrf-token"]')?.remove()
    }
  })
})


describe('ShipOut Production V1 strict cutover and operator gate', () => {
  const approvedRow={...usSmPendingRows.data[0],
    warehouse_id:1,warehouse_name:'美西 MorePlus 仓',
    erp_order_id:'007-1031-c99999',order_id:99}

  it('excludes pre-cutover orders from API preview or send even when READ is ON', () => {
    const wrapper=mountPage({rows:{...usSmPendingRows,data:[approvedRow]},
      trackingImportPreview:null,shipoutProductionUi:true,shipoutProductionReadEnabled:true,
      shipoutProductionDispatchEnabled:true,shipoutProductionMinOrderId:100})
    expect(wrapper.text()).toContain('历史订单不纳入正式 API V1 自动化范围')
    expect(wrapper.text()).not.toContain('正式 API 预检')
    expect(wrapper.text()).not.toContain('确认提交正式仓')
    expect(wrapper.text()).toContain('查询正式 OMS')
  })

  it('keeps send hidden from a non-approved logistics operator', () => {
    const wrapper=mountPage({rows:{...usSmPendingRows,data:[approvedRow]},
      trackingImportPreview:null,shipoutProductionUi:true,shipoutProductionReadEnabled:true,
      shipoutProductionDispatchEnabled:false,shipoutProductionMinOrderId:1})
    expect(wrapper.text()).toContain('正式 API 预检')
    expect(wrapper.text()).not.toContain('确认提交正式仓')
  })
})

describe('ShipOut Production V1 three-account scoped UI', () => {
  const row={...usSmPendingRows.data[0],warehouse_id:1,
    warehouse_name:'美西 MorePlus 仓',order_id:99}
  const rows={...usSmPendingRows,data:[row]}

  it('shows Vita preview and one-shot send without global logistics.operate', async () => {
    document.head.insertAdjacentHTML('beforeend','<meta name="csrf-token" content="V1-VITA-SYNTHETIC">')
    const mock=vi.fn()
      .mockResolvedValueOnce({ok:true,json:async()=>({
        order_id:99,ship_date:'2026-11-02',order_no:'C99999-007',
        items:[{omsSku:'TX218Y',qty:1}],shipping_mode:'9',
        ready:true,payload_hash:'f'.repeat(64),
      })})
      .mockResolvedValueOnce({ok:true,json:async()=>({
        status:'acknowledged',provider_order_id:'SYNTHETIC-ORDER',
        result_code:'ASYNC_ACCEPTED_QUERY_REQUIRED',
      })})
    vi.stubGlobal('fetch',mock)
    try {
      const page=mountPage({rows,trackingImportPreview:null,
        shipoutProductionUi:true,shipoutProductionReadEnabled:true,
        shipoutProductionDispatchEnabled:true,shipoutProductionOperatorAllowed:true,
        shipoutProductionMinOrderId:1,canOperate:false})
      await page.findAll('button').find(b=>b.text()==='正式 API 预检')!.trigger('click')
      await vi.waitFor(()=>expect(page.text()).toContain('确认提交正式仓 · 仅一次'))
      await page.findAll('button').find(b=>b.text().includes('确认提交正式仓'))!.trigger('click')
      await vi.waitFor(()=>expect(page.text()).toContain('API ACK 已受理'))
      expect(mock).toHaveBeenCalledTimes(2)
      expect(mock.mock.calls[1][1].method).toBe('POST')
      expect(page.text()).not.toContain('确认提交正式仓 · 仅一次')
    } finally {
      vi.unstubAllGlobals()
      document.head.querySelector('meta[name="csrf-token"]')?.remove()
    }
  })

  it('hides preflight/send from any staff outside three-account V1 allowlist', () => {
    const page=mountPage({rows,trackingImportPreview:null,
      shipoutProductionUi:true,shipoutProductionReadEnabled:true,
      shipoutProductionDispatchEnabled:false,shipoutProductionOperatorAllowed:false,
      shipoutProductionMinOrderId:1,canOperate:true})
    expect(page.text()).not.toContain('正式 API 预检')
    expect(page.text()).not.toContain('确认提交正式仓')
    expect(page.text()).toContain('查询正式 OMS')
  })
})

describe('R12 six-list overseas dispatch state without duplicate submission', () => {
  it('shows seven tabs including stockout and prominent red anomaly status', () => {
    const anomaly={...usSmPendingRows.data[0],order_id:7903,
      shipout_production:{attempted:true,is_oms_created:false,status:'oms_quarantined',
        label:'EzeeShip 运输服务失败 · 已隔离（禁止自动重发）',provider_order_id:'OMS-ERR-1'},
      warehouse_dispatch:{status:'oms_quarantined',label:'下发异常',
        failure_code:'PROVIDER_EZEESHIP_SHIPPING_ERROR',oms_order_no:'OMS-ERR-1',
        last_checked_at:'2026-11-10T11:00:00Z',detail:'待人工核对',can_retry_local_block:false}}
    const page=mountPage({view:'exceptions',rows:{...usSmPendingRows,data:[anomaly],total:1},
      shipoutProductionUi:true,shipoutProductionReadEnabled:true,canOperate:true})
    expect(page.findAll('button.oversea-tab')).toHaveLength(7)
    expect(page.text()).toContain('缺货单')
    expect(page.text()).toContain('待审核')
    expect(page.text()).toContain('待发货')
    expect(page.text()).toContain('已下发')
    expect(page.text()).not.toContain('待下发 0')
    expect(page.text()).toContain('下发异常 · EzeeShip')
    expect(page.find('[data-shipout-order-id="7903"] [role="alert"]').exists()).toBe(true)
    expect(page.text()).toContain('Dede 核实')
    expect(page.text()).toContain('确认真实出库')
    page.unmount()
  })
  it('confirmed OMS can show Tracking entry but is not marked shipped', () => {
    const confirmed={...usSmPendingRows.data[0],order_id:7963,
      shipout_production:{attempted:true,is_oms_created:true,status:'oms_confirmed',
        label:'已下发 · OMS 两次回读确认（未出库）',provider_order_id:'OMS-OK'},
      warehouse_dispatch:{status:'oms_confirmed',label:'已下发',failure_code:null,
        oms_order_no:'OMS-OK',last_checked_at:'2026-11-10T11:00:00Z',
        detail:'',can_retry_local_block:false}}
    const page=mountPage({view:'issued',rows:{...usSmPendingRows,data:[confirmed],total:1},
      shipoutProductionUi:true,canOperate:true})
    expect(page.text()).toContain('已下发 · OMS 已核实（未实际出库）')
    expect(page.find('input[placeholder="填写真实 Tracking"]').exists()).toBe(true)
    expect(page.text()).toContain('确认真实出库')
    expect(page.text()).not.toContain('已发货 · 同步官网成功')
    page.unmount()
  })
})

describe('R13 official ShipOut status 4, shipment awaiting reconciliation', () => {
  it('shows provider shipped while ERP remains pending and demands real Tracking', () => {
    const row={...usSmPendingRows.data[0],order_id:7952,review_status:'approved' as const,
      shipment_status:'pending',tracking_number:null,
      shipout_production:{attempted:true,is_oms_created:true,
        status:'oms_shipped_pending_tracking',
        label:'OMS 已发货 · Tracking 待回写 ERP',provider_order_id:'OMS-7952'},
      warehouse_dispatch:{status:'oms_shipped_pending_tracking',
        label:'OMS 已发货 · Tracking 待回写 ERP',
        detail:'须读取真实 Tracking',failure_code:null,oms_order_no:'OMS-7952',
        last_checked_at:'2026-11-10T11:00:00Z',can_retry_local_block:false}}
    const page=mountPage({view:'issued',rows:{...usSmPendingRows,data:[row],total:1},
      shipoutProductionUi:true,shipoutProductionReadEnabled:true,canOperate:true})
    expect(page.text()).toContain('OMS 已发货 · Tracking 待回写')
    expect(page.text()).toContain('OMS 状态 4：Shipped')
    expect(page.text()).toContain('确认真实出库')
    expect(page.find('input[placeholder="填写真实 Tracking"]').exists()).toBe(true)
    expect(page.text()).not.toContain('下发异常已隔离')
    expect(page.text()).not.toContain('确认提交正式仓 · 仅一次')
    page.unmount()
  })
})

describe('MorePlus inline JSON editing without full-page reload', () => {
  beforeEach(() => {routerPost.mockClear();routerPatch.mockClear();routerReload.mockClear();routerVisit.mockClear()})
  it('moves USPS remark into Tracking after one JSON save without route reload', async () => {
    const mock=vi.spyOn(axios,'patch').mockResolvedValueOnce({data:{
      order_id:8100,shipment_status:'pending',tracking_number:'9434650105794040132223',
      carrier:'USPS',service:'Priority',note:null,auto_shipped:false,
      website_sync:null,tracking_moved:true,message:'已将 USPS 单号自动归位 Tracking'}})
    const row={...usSmPendingRows.data[0],order_id:8100,warehouse_id:1,note:null,tracking_number:null}
    const page=mountPage({view:'issued',rows:{...usSmPendingRows,data:[row]}})
    const note=page.find('.note-input')
    expect(note.attributes('placeholder')).toContain('USPS单号自动转入Tracking')
    await note.setValue('9434650105794040132223')
    await note.trigger('blur')
    await vi.waitFor(()=>expect(mock).toHaveBeenCalledTimes(1))
    expect(mock.mock.calls[0][0]).toBe('/logistics/oversea/orders/8100/draft')
    expect(mock.mock.calls[0][1]).toEqual({note:'9434650105794040132223'})
    await vi.waitFor(()=>expect((page.find('.tracking-input').element as HTMLInputElement).value).toBe('9434650105794040132223'))
    expect((page.find('.note-input').element as HTMLInputElement).value).toBe('')
    expect(routerPatch).not.toHaveBeenCalled()
    expect(routerReload).not.toHaveBeenCalled()
    expect(routerVisit).not.toHaveBeenCalled()
    page.unmount();mock.mockRestore()
  })
  it('saves a normal note inline without returning a new page', async () => {
    const mock=vi.spyOn(axios,'patch').mockResolvedValueOnce({data:{
      order_id:8101,shipment_status:'pending',tracking_number:null,
      carrier:'USPS',service:'Priority',note:'请先核对仓库',auto_shipped:false,
      website_sync:null,tracking_moved:false,message:'字段已保存，无需刷新页面'}})
    const row={...usSmPendingRows.data[0],order_id:8101,warehouse_id:1,note:null}
    const page=mountPage({view:'issued',rows:{...usSmPendingRows,data:[row]}})
    await page.find('.note-input').setValue('请先核对仓库')
    await page.find('.note-input').trigger('blur')
    await vi.waitFor(()=>expect(mock).toHaveBeenCalledTimes(1))
    expect(mock.mock.calls[0][1]).toEqual({note:'请先核对仓库'})
    expect(routerPatch).not.toHaveBeenCalled()
    expect(routerReload).not.toHaveBeenCalled()
    page.unmount();mock.mockRestore()
  })
  it('automatically removes truly shipped row and adjusts two tab counters locally', async () => {
    const mock=vi.spyOn(axios,'patch').mockResolvedValueOnce({data:{
      order_id:8102,shipment_status:'shipped',tracking_number:'9434650105794040132223',
      carrier:'USPS',service:'Priority',note:null,auto_shipped:true,
      website_sync:'pending',tracking_moved:false,message:'ERP 已发货'}})
    const row={...usSmPendingRows.data[0],order_id:8102,warehouse_id:1,note:null,tracking_number:null}
    const page=mountPage({view:'issued',rows:{...usSmPendingRows,data:[row],total:1},
      viewCounts:{review:0,pending:0,issued:1,shipped:591,exceptions:0,all:592}})
    await page.find('.tracking-input').setValue('9434650105794040132223')
    await page.find('.tracking-input').trigger('blur')
    await vi.waitFor(()=>expect(mock).toHaveBeenCalledTimes(1))
    await vi.waitFor(()=>expect(page.text()).toContain('已发货 592'))
    expect(page.text()).toContain('已下发 0')
    expect(page.find('.note-input').exists()).toBe(false)
    expect(routerReload).not.toHaveBeenCalled()
    expect(routerVisit).not.toHaveBeenCalled()
    page.unmount();mock.mockRestore()
  })
})
describe('MorePlus Production ACK pending lifecycle without a second POST', () => {
  const attempt={attempted:true,is_oms_created:false,status:'oms_ack_pending',
    label:'API 已受理 · 待 OMS 核实（禁止重发）',provider_order_id:'2116863614032625665'}
  const row={...usSmPendingRows.data[0],warehouse_id:1,
    warehouse_name:'美西 MorePlus 仓',order_id:7791,
    erp_order_id:'007-1030-c41941',shipout_production:attempt}

  it('renders persisted OMS-created state after reload; never offers second send', () => {
    const page=mountPage({
      view:'dispatched',rows:{...usSmPendingRows,data:[row]},trackingImportPreview:null,
      shipoutProductionUi:true,shipoutProductionReadEnabled:true,shipoutProductionDispatchEnabled:true,
      shipoutProductionOperatorAllowed:true,shipoutProductionMinOrderId:7791,
      viewCounts:{review:0,pending:2,issued:0,shipped:577,exceptions:0,all:580},
    })
    expect(page.text()).toContain('下发中 · 禁止重新提交')
    expect(page.text()).toContain('2116863614032625665')
    expect(page.text()).toContain('尚未证实 OMS 有效接单')
    expect(page.text()).not.toContain('确认提交正式仓')
    expect(page.text()).not.toContain('正式 API 预检')
    expect(page.findAll('button').some(b=>b.text()==='查询正式 OMS')).toBe(true)
    expect(page.text()).toContain('待发货 2')
  })

  it('marks unresolved one-shot dispatch for reconciliation, not resubmission', () => {
    const page=mountPage({
      view:'exceptions',rows:{...usSmPendingRows,data:[{
        ...row,shipout_production:{attempted:true,is_oms_created:false,
          status:'requires_reconciliation',label:'提交结果待核对 · 禁止重发',provider_order_id:null},
      }]},trackingImportPreview:null,
      shipoutProductionUi:true,shipoutProductionReadEnabled:true,
      shipoutProductionDispatchEnabled:true,shipoutProductionOperatorAllowed:true,
      shipoutProductionMinOrderId:7791,
    })
    expect(page.text()).toContain('提交结果待人工核对')
    expect(page.text()).toContain('禁止再次下发')
    expect(page.text()).not.toContain('正式 API 预检')
    expect(page.text()).not.toContain('确认提交正式仓')
  })

  it('uses UI navigation only after ACK; no second API submission', async () => {
    routerVisit.mockClear()
    document.head.insertAdjacentHTML('beforeend','<meta name="csrf-token" content="OMS-STATE-TEST">')
    const mock=vi.fn()
      .mockResolvedValueOnce({ok:true,json:async()=>({
        order_id:7791,ship_date:'2026-11-02',order_no:'C41941-007',
        items:[{omsSku:'TX218Y',qty:1}],shipping_mode:'9',
        ready:true,payload_hash:'f'.repeat(64),
      })})
      .mockResolvedValueOnce({ok:true,json:async()=>({
        status:'acknowledged',provider_order_id:'2116863614032625665',
        result_code:'ASYNC_ACCEPTED_QUERY_REQUIRED',
      })})
    vi.stubGlobal('fetch',mock)
    try {
      const page=mountPage({
        rows:{...usSmPendingRows,data:[{...row,shipout_production:null}]},
        trackingImportPreview:null,shipoutProductionUi:true,shipoutProductionReadEnabled:true,
        shipoutProductionDispatchEnabled:true,shipoutProductionOperatorAllowed:true,
        shipoutProductionMinOrderId:7791,
      })
      await page.findAll('button').find(b=>b.text()==='正式 API 预检')!.trigger('click')
      await vi.waitFor(()=>expect(page.text()).toContain('确认提交正式仓 · 仅一次'))
      await page.findAll('button').find(b=>b.text().includes('确认提交正式仓'))!.trigger('click')
      await vi.waitFor(()=>expect(routerReload).toHaveBeenCalledWith(
        expect.objectContaining({only:['rows','viewCounts']})))
      expect(routerVisit).not.toHaveBeenCalledWith(
        '/logistics/oversea/us-moreplus?view=dispatched',expect.any(Object))
      expect(mock).toHaveBeenCalledTimes(2)
      expect(mock.mock.calls[1][1].method).toBe('POST')
      expect(page.text()).not.toContain('确认提交正式仓 · 仅一次')
    } finally {
      vi.unstubAllGlobals()
      document.head.querySelector('meta[name="csrf-token"]')?.remove()
    }
  })
})


describe('Production ShipOut cancelled OMS readback is an explicit shipping blocker', () => {
  it('shows cancellation alert and never offers resubmit or tracking sync after status 6', async () => {
    document.head.insertAdjacentHTML('beforeend','<meta name="csrf-token" content="OMS-CANCELLED-READONLY-SYNTHETIC">')
    const row={...usSmPendingRows.data[0],order_id:7791,warehouse_id:1,
      warehouse_name:'美西 MorePlus 仓',
      shipout_production:{attempted:true,is_oms_created:true,status:'oms_created',
        label:'OMS 已建单 · 待实际出库',provider_order_id:'2116863614032625665'}}
    const mock=vi.fn().mockResolvedValueOnce({ok:true,json:async()=>({
      order_id:7791,order_no:'C41941-007',attempt_status:'acknowledged',
      provider_order_id:'2116863614032625665',provider_status:6,
      reconciliation:'PROVIDER_CANCELLED_OR_ABORTED_MANUAL_REVIEW',
      provider_failure_code:'PROVIDER_DUPLICATE_ORDER',
      shipped:false,tracking_apply:false,read_only:true,
    })})
    vi.stubGlobal('fetch',mock)
    try {
      const page=mountPage({view:'dispatched',rows:{...usSmPendingRows,data:[row]},
        trackingImportPreview:null,shipoutProductionUi:true,shipoutProductionReadEnabled:true,
        shipoutProductionDispatchEnabled:true,shipoutProductionOperatorAllowed:true,
        shipoutProductionMinOrderId:7791})
      await page.findAll('button').find(b=>b.text()==='查询正式 OMS')!.trigger('click')
      await vi.waitFor(()=>expect(page.text()).toContain('OMS 已取消／中止'))
      expect(page.text()).toContain('禁止重发')
      expect(page.text()).toContain('不能同步 Tracking 或标记已发货')
      expect(page.text()).not.toContain('OMS：仓库订单可见')
      expect(page.text()).not.toContain('确认提交正式仓')
      expect(mock).toHaveBeenCalledTimes(1)
      expect(mock.mock.calls[0][0]).toContain('/shipout/production/status')
      expect(routerPost).not.toHaveBeenCalledWith(expect.stringContaining('tracking-outbound'),expect.anything(),expect.anything())
    } finally {
      vi.unstubAllGlobals()
      document.head.querySelector('meta[name="csrf-token"]')?.remove()
    }
  })
})

describe('MorePlus async production acceptance is not final business success', () => {
  it('shows queued readback as pending, provider cancellation as blocked, and never says success', async () => {
    const mock=vi.fn().mockResolvedValueOnce({ok:true,json:async()=>({
      batch_id:'00000000-0000-4000-8000-000000000098',status:'awaiting_oms',
      dry_run:false,total:2,processed:1,
      items:[
        {order_id:7913,order_no:'007-1106-c42149',status:'provider_cancelled',
          result_code:'PROVIDER_DUPLICATE_ORDER',provider_order_id:'OMS-CANCEL-1'},
        {order_id:7914,order_no:'007-1106-c42148',status:'pending_oms',
          result_code:'ASYNC_ACCEPTED_QUERY_REQUIRED',provider_order_id:'OMS-ACK-2'},
      ],
    })})
    vi.stubGlobal('fetch',mock)
    try {
      const rendered=mountPage({shipoutProductionBatchUi:true,trackingImportPreview:null,
        shipoutProductionLatestBatch:{id:'00000000-0000-4000-8000-000000000098',
          status:'awaiting_oms',dry_run:false,total:2}})
      await vi.waitFor(()=>expect(rendered.text()).toContain('仓库异步判定重复订单'))
      expect(rendered.text()).toContain('OMS 异步核实中')
      expect(rendered.text()).toContain('等待正式 OMS 异步回读')
      expect(rendered.text()).toContain('已核实 1 / 2')
      expect(rendered.text()).not.toContain('OMS 已接单 ·')
      rendered.unmount()
    } finally {
      vi.unstubAllGlobals()
    }
  })
})

describe('MorePlus R9 Dede manual fallback and no duplicate resubmission', () => {
  it('shows confirmed manual outbound action only for attempted nonduplicate rows', () => {
    const row={...usSmPendingRows.data[0],order_id:7903,
      review_status:'approved' as const,shipment_status:'pending',
      shipout_production:{attempted:true,is_oms_created:false,status:'oms_quarantined',
        label:'EzeeShip异常 · 交 Dede 人工',provider_order_id:'OMS-EXISTING'},
      warehouse_dispatch:{status:'oms_quarantined',label:'EzeeShip异常',
        failure_code:'PROVIDER_EZEESHIP_SHIPPING_ERROR',
        detail:'',oms_order_no:'OMS-EXISTING',last_checked_at:null,
        can_retry_local_block:false}}
    const page=mountPage({warehouseKey:'us-moreplus',view:'exceptions',canOperate:true,
      shipoutProductionUi:true,rows:{...usSmPendingRows,total:1,data:[row]}})
    expect(page.text()).toContain('确认真实出库')
    expect(page.text()).toContain('先核对既有 OMS 原单')
    expect(page.find('input[placeholder="Dede 核实的人工出库单号"]').exists()).toBe(true)
    page.unmount()
  })
  it('hides manual action for an OMS-confirmed duplicate order', () => {
    const row={...usSmPendingRows.data[0],order_id:7913,
      review_status:'approved' as const,shipment_status:'pending',
      shipout_production:{attempted:true,is_oms_created:false,status:'oms_quarantined',
        label:'海外仓判定重复订单',provider_order_id:'OMS-DUP'},
      warehouse_dispatch:{status:'oms_quarantined',label:'海外仓判定重复订单',
        failure_code:'PROVIDER_DUPLICATE_ORDER',
        detail:'',oms_order_no:'OMS-DUP',last_checked_at:null,
        can_retry_local_block:false}}
    const page=mountPage({warehouseKey:'us-moreplus',view:'exceptions',canOperate:true,
      shipoutProductionUi:true,rows:{...usSmPendingRows,total:1,data:[row]}})
    expect(page.text()).not.toContain('确认真实出库')
    expect(page.find('input[placeholder="Dede 核实的人工出库单号"]').exists()).toBe(false)
    page.unmount()
  })
})

describe('MorePlus per-order quarantine and partial batch completion', () => {
  it('shows quarantined order and blocks another one-shot send while an unrelated order remains eligible', () => {
    const failed={...usSmPendingRows.data[0],warehouse_id:1,order_id:7913,
      shipout_production:{attempted:true,is_oms_created:false,status:'oms_quarantined',
        label:'海外仓判定重复订单 · 已隔离（禁止自动重发）',provider_order_id:'OMS-FAILED-7913'}}
    const healthy={...usSmPendingRows.data[0],warehouse_id:1,order_id:7914,
      erp_order_id:'007-1110-c42150',shipout_production:null}
    const page=mountPage({view:'exceptions',
      rows:{...usSmPendingRows,data:[failed,healthy],total:2},
      shipoutProductionUi:true,shipoutProductionReadEnabled:true,
      shipoutProductionDispatchEnabled:true,shipoutProductionOperatorAllowed:true})
    expect(page.text()).toContain('下发异常已隔离')
    expect(page.text()).toContain('海外仓判定重复订单')
    expect(page.text()).toContain('禁止自动重发')
    expect(page.text()).toContain('正式 API 预检')
    const failedRow=page.find('[data-shipout-order-id="7913"]')
    expect(failedRow.text()).not.toContain('正式 API 预检')
    page.unmount()
  })

  it('shows partial completion without claiming full success', async () => {
    const id='00000000-0000-4000-8000-000000000124'
    const mock=vi.fn().mockResolvedValueOnce({ok:true,json:async()=>({
      batch_id:id,status:'completed_partial',dry_run:false,total:2,processed:2,
      items:[
        {order_id:7913,order_no:'007-1110-c42149',status:'provider_cancelled',
          result_code:'PROVIDER_DUPLICATE_ORDER',provider_order_id:'OMS-FAILED'},
        {order_id:7914,order_no:'007-1110-c42150',status:'oms_visible',
          result_code:'OMS_VISIBLE_PENDING_REAL_FULFILLMENT',provider_order_id:'OMS-OK'},
      ],
    })})
    vi.stubGlobal('fetch',mock)
    try {
      const page=mountPage({shipoutProductionBatchUi:true,trackingImportPreview:null,
        shipoutProductionLatestBatch:{id,status:'completed_partial',dry_run:false,total:2}})
      await vi.waitFor(()=>expect(page.text()).toContain('本批次结束 · 异常单已隔离'))
      expect(page.text()).toContain('已核实 2 / 2')
      expect(page.text()).toContain('OMS 已取消／中止')
      expect(page.text()).toContain('OMS 订单可见 · 待实际出库')
      page.unmount()
    } finally { vi.unstubAllGlobals() }
  })
})

describe('MorePlus Dev-only one-click batch workbench', () => {
  it('shows the top-right bulk button only when the separate feature flag is enabled', () => {
    expect(mountPage().findAll('button').some(b=>b.text()==='一键推送仓库')).toBe(false)
    expect(mountPage({shipoutProductionBatchUi:true}).findAll('button').some(b=>b.text()==='一键推送仓库')).toBe(true)
    expect(mountPage({shipoutProductionBatchUi:true,warehouseKey:'us-3sm',warehouse:warehouseOptions[1]})
      .findAll('button').some(b=>b.text()==='一键推送仓库')).toBe(false)
  })

  it('allows a new batch after completed_partial and blocks one while paused', async () => {
    const id='00000000-0000-4000-8000-000000000098'
    const statuses=['completed_partial','paused'] as const
    for (const status of statuses) {
      const mock=vi.fn().mockResolvedValue({
        ok:true,json:async()=>({batch_id:id,status,dry_run:false,total:1,processed:1,
          items:[{order_id:7913,order_no:'007-1106-c42149',status:'provider_cancelled',
            result_code:'PROVIDER_DUPLICATE_ORDER',provider_order_id:'OMS-CANCEL-1'}]}),
      })
      vi.stubGlobal('fetch',mock)
      try {
        const page=mountPage({shipoutProductionBatchUi:true,
          shipoutProductionLatestBatch:{id,status,dry_run:false,total:1}})
        await vi.waitFor(()=>expect(page.text()).toContain('仓库异步判定重复订单'))
        const button=page.findAll('button').find(b=>b.text()==='一键推送仓库')!
        expect(button.attributes('disabled')===undefined).toBe(status==='completed_partial')
        page.unmount()
      } finally {vi.unstubAllGlobals()}
    }
  })

  it('shows admin the paused one-click button with read-only preview and prevents POST', async () => {
    const mock=vi.fn().mockResolvedValue({
      ok:true,json:async()=>({count:1,overflow:false,dry_run:false,fingerprint:'a'.repeat(64)}),
    })
    vi.stubGlobal('fetch',mock)
    try {
      const approveAll=vi.spyOn(window,'confirm').mockReturnValue(true)
      const page=mountPage({shipoutProductionBatchUi:true,shipoutProductionBatchPaused:true,
        trackingImportPreview:null})
      expect(page.text()).toContain('一键推送仓库')
      expect(page.text()).toContain('管理员可查看预览与历史结果，但不可提交新订单')
      await page.findAll('button').find(b=>b.text()==='一键推送仓库')!.trigger('click')
      await vi.waitFor(()=>expect(page.text()).toContain('待逐单校验 1 单'))
      const send=page.findAll('button').find(b=>b.text().includes('确认继续推送'))
      expect(send?.attributes('disabled')).toBeDefined()
      await send!.trigger('click')
      expect(mock.mock.calls.map(c=>c[0])).toEqual([
        '/logistics/oversea/us-moreplus/shipout/batch/preview?scope=all',
      ])
      page.unmount()
      approveAll.mockRestore()
    } finally {
      vi.unstubAllGlobals()
    }
  })

  it('no selection cancel means no HTTP request and no POST', async () => {
    const ask=vi.spyOn(window,'confirm').mockReturnValue(false)
    const fetchMock=vi.fn()
    vi.stubGlobal('fetch',fetchMock)
    try {
      const page=mountPage({shipoutProductionBatchUi:true})
      await page.findAll('button').find(b=>b.text()==='一键推送仓库')!.trigger('click')
      expect(ask).toHaveBeenCalledTimes(1)
      expect(ask.mock.calls[0][0]).toContain('包含缺货订单')
      expect(fetchMock).not.toHaveBeenCalled()
      page.unmount()
    } finally {ask.mockRestore();vi.unstubAllGlobals()}
  })

  it('selected rows persist across page changes and only chosen IDs are previewed', async () => {
    const first={...usSmPendingRows.data[0],order_id:51,warehouse_id:1}
    const second={...first,order_id:52,erp_order_id:'007-SECOND'}
    const mock=vi.fn().mockResolvedValue({ok:true,json:async()=>({
      scope:'selected',scan_count:2,excluded_count:0,count:2,overflow:false,
      dry_run:true,fingerprint:'a'.repeat(64),
    })})
    vi.stubGlobal('fetch',mock)
    try {
      const page=mountPage({shipoutProductionBatchUi:true,
        rows:{...usSmPendingRows,total:2,last_page:2,data:[first]}})
      await page.find('input[aria-label^="选择推送"]').setValue(true)
      await page.setProps({rows:{...usSmPendingRows,total:2,last_page:2,current_page:2,data:[second]}})
      await page.find('input[aria-label^="选择推送"]').setValue(true)
      expect(page.text()).toContain('已勾选 2 单（跨页保留）')
      await page.findAll('button').find(b=>b.text()==='仅推送所选订单')!.trigger('click')
      await vi.waitFor(()=>expect(page.text()).toContain('手动选择 扫描 2 单'))
      expect(mock.mock.calls.map(c=>c[0])).toEqual([
        '/logistics/oversea/us-moreplus/shipout/batch/preview?scope=selected&order_ids=51,52',
      ])
      page.unmount()
    } finally {vi.unstubAllGlobals()}
  })

  it('switching out of pending clears hidden selected orders', async () => {
    const item={...usSmPendingRows.data[0],order_id:86,warehouse_id:1}
    const mock=vi.fn()
    vi.stubGlobal('fetch',mock)
    try {
      const page=mountPage({shipoutProductionBatchUi:true,
        rows:{...usSmPendingRows,data:[item]}})
      await page.find('input[aria-label^="选择推送"]').setValue(true)
      expect(page.text()).toContain('已勾选 1 单')
      await page.findAll('button.oversea-tab').find(b=>b.text().includes('已发货'))!.trigger('click')
      expect(page.text()).not.toContain('已勾选 1 单')
      expect(mock).not.toHaveBeenCalled()
      page.unmount()
    } finally {vi.unstubAllGlobals()}
  })

  it('select current page and clearing selection never trigger provider submission', async () => {
    const item={...usSmPendingRows.data[0],order_id:83,warehouse_id:1}
    const mock=vi.fn()
    vi.stubGlobal('fetch',mock)
    try {
      const page=mountPage({shipoutProductionBatchUi:true,
        rows:{...usSmPendingRows,data:[item,{...item,order_id:84}]}})
      await page.find('input[aria-label="选择当前页待发货订单"]').setValue(true)
      expect(page.text()).toContain('已勾选 2 单')
      await page.findAll('button').find(b=>b.text()==='清空勾选')!.trigger('click')
      expect(page.text()).not.toContain('已勾选 2 单')
      expect(mock).not.toHaveBeenCalled()
      page.unmount()
    } finally {vi.unstubAllGlobals()}
  })

  it('previews, confirms once, and reads Dev progress without per-order browser submission', async () => {
    document.head.insertAdjacentHTML('beforeend','<meta name="csrf-token" content="DEV-BATCH-TEST">')
    const fingerprint='a'.repeat(64)
    const batchId='00000000-0000-4000-8000-000000000123'
    const confirm=vi.spyOn(window,'confirm').mockReturnValue(true)
    const mock=vi.fn()
      .mockResolvedValueOnce({ok:true,json:async()=>({count:2,overflow:false,dry_run:true,fingerprint})})
      .mockResolvedValueOnce({ok:true,json:async()=>({batch_id:batchId,status:'queued',dry_run:true,total:2})})
      .mockResolvedValueOnce({ok:true,json:async()=>({
        batch_id:batchId,status:'completed',dry_run:true,total:2,processed:2,
        items:[{order_id:7903,order_no:'007-1109-c42141',status:'simulated',result_code:'DEV_SIMULATED_NO_PROVIDER_IO',provider_order_id:null},
          {order_id:7904,order_no:'007-1109-c42142',status:'simulated',result_code:'DEV_SIMULATED_NO_PROVIDER_IO',provider_order_id:null}],
      })})
    vi.stubGlobal('fetch',mock)
    try {
      const page=mountPage({shipoutProductionBatchUi:true,shipoutProductionBatchDryRun:true,trackingImportPreview:null})
      await page.findAll('button').find(b=>b.text()==='一键推送仓库')!.trigger('click')
      await vi.waitFor(()=>expect(page.text()).toContain('待逐单校验 2 单'))
      await page.findAll('button').find(b=>b.text().includes('确认运行 Dev 模拟'))!.trigger('click')
      await vi.waitFor(()=>expect(page.text()).toContain('2 / 2'))
      expect(page.text()).toContain('Dev 模拟通过')
      expect(mock.mock.calls.map(call=>call[0])).toEqual([
        '/logistics/oversea/us-moreplus/shipout/batch/preview?scope=all',
        '/logistics/oversea/us-moreplus/shipout/batch/start',
        '/logistics/oversea/us-moreplus/shipout/batch/'+batchId+'/status',
      ])
      expect(JSON.parse(mock.mock.calls[1][1].body)).toEqual({
        fingerprint,confirmation:'CONFIRM_MOREPLUS_BATCH_2',scope:'all',order_ids:'',
      })
      expect(confirm).toHaveBeenCalledTimes(2)
      page.unmount()
    } finally {
      vi.unstubAllGlobals()
      confirm.mockRestore()
      document.head.querySelector('meta[name="csrf-token"]')?.remove()
    }
  })
})

describe('DE Tianyun reuses MorePlus selected-order Dev batch UX', () => {
  const deWarehouse={key:'de-tianyun',id:9,code:'DE',label:'德国天运仓',carrier:'DHL',url:'/logistics/oversea/de-tianyun'}
  const rowA={...usSmPendingRows.data[0],order_id:101,erp_order_id:'007-DE-101',warehouse_id:9,
    warehouse_name:'德国天运仓',carrier:'DHL',review_status:'approved' as const}
  const rowB={...rowA,order_id:102,erp_order_id:'007-DE-102'}

  it('shows unified one-click button and previews exact single-order row without POST', async () => {
    const fetchMock=vi.fn().mockResolvedValue({ok:true,json:async()=>({
      scope:'selected',scan_count:1,count:0,excluded_count:1,overflow:false,dry_run:true,
      fingerprint:'a'.repeat(64),
      items:[{order_id:101,order_no:'007-DE-101',ready:false,blockers:['DE_OMS_CHANNEL_NOT_VERIFIED']}],
    })})
    vi.stubGlobal('fetch',fetchMock)
    try {
      const page=mountPage({warehouseKey:'de-tianyun',warehouse:deWarehouse,
        warehouseOptions:[...warehouseOptions,deWarehouse],deTianyunBatchUi:true,deTianyunBatchSimulation:true,
        rows:{...usSmPendingRows,data:[rowA]}})
      const selected=page.get('[data-testid="de-tianyun-selected-push"]')
      expect(selected.attributes('disabled')).toBeUndefined()
      expect(page.text()).toContain('一键推送仓库')
      await page.findAll('button').find(b=>b.text()==='单笔推送')!.trigger('click')
      await vi.waitFor(()=>expect(page.text()).toContain('DE_OMS_CHANNEL_NOT_VERIFIED'))
      expect(fetchMock.mock.calls.map(c=>c[0])).toEqual([
        '/logistics/oversea/de-tianyun/xlwms/batch/preview?scope=selected&order_ids=101',
      ])
      expect(fetchMock.mock.calls[0][1].method).toBe('GET')
      page.unmount()
    } finally {vi.unstubAllGlobals()}
  })

  it('uses exactly the two checked DE rows and runs the same confirmed Dev queue', async () => {
    document.head.insertAdjacentHTML('beforeend','<meta name="csrf-token" content="DEV-DE-BATCH">')
    const fingerprint='b'.repeat(64)
    const batchId='00000000-0000-4000-8000-000000000456'
    const confirm=vi.spyOn(window,'confirm').mockReturnValue(true)
    const fetchMock=vi.fn()
      .mockResolvedValueOnce({ok:true,json:async()=>({
        scope:'selected',scan_count:2,count:1,excluded_count:1,overflow:false,dry_run:true,
        fingerprint,items:[
          {order_id:101,order_no:'007-DE-101',ready:true,blockers:[]},
          {order_id:102,order_no:'007-DE-102',ready:false,blockers:['OMS_PRODUCT_IDENTITY_NOT_FOUND']},
        ],
      })})
      .mockResolvedValueOnce({ok:true,json:async()=>({batch_id:batchId,status:'queued',dry_run:true,total:1})})
      .mockResolvedValueOnce({ok:true,json:async()=>({
        batch_id:batchId,status:'completed',dry_run:true,total:1,processed:1,
        items:[{order_id:101,order_no:'007-DE-101',status:'simulated',result_code:'DEV_SIMULATED_NO_PROVIDER_IO'}],
      })})
    vi.stubGlobal('fetch',fetchMock)
    try {
      const page=mountPage({warehouseKey:'de-tianyun',warehouse:deWarehouse,
        warehouseOptions:[...warehouseOptions,deWarehouse],deTianyunBatchUi:true,deTianyunBatchSimulation:true,
        rows:{...usSmPendingRows,total:2,data:[rowA,rowB]},trackingImportPreview:null})
      await page.find('input[aria-label="选择当前页待发货订单"]').setValue(true)
      expect(page.text()).toContain('已勾选 2 单（跨页保留）')
      await page.get('[data-testid="de-tianyun-selected-push"]').trigger('click')
      await vi.waitFor(()=>expect(page.text()).toContain('排除 1 单'))
      expect(page.text()).toContain('OMS_PRODUCT_IDENTITY_NOT_FOUND')
      await page.findAll('button').find(b=>b.text().includes('确认运行 Dev 模拟'))!.trigger('click')
      await vi.waitFor(()=>expect(page.text()).toContain('Dev 模拟通过'))
      expect(fetchMock.mock.calls.map(c=>c[0])).toEqual([
        '/logistics/oversea/de-tianyun/xlwms/batch/preview?scope=selected&order_ids=101,102',
        '/logistics/oversea/de-tianyun/xlwms/batch/start',
        '/logistics/oversea/de-tianyun/xlwms/batch/'+batchId+'/status',
      ])
      expect(JSON.parse(fetchMock.mock.calls[1][1].body)).toEqual({
        fingerprint,confirmation:'CONFIRM_DE_TIANYUN_BATCH_1',scope:'selected',order_ids:'101,102',
      })
      expect(confirm).toHaveBeenCalledTimes(1)
      page.unmount()
    } finally {
      vi.unstubAllGlobals();confirm.mockRestore()
      document.head.querySelector('meta[name="csrf-token"]')?.remove()
    }
  })

  it('only retries explicitly selected reviewed DE exceptions, never all pending', async () => {
    const fetchMock=vi.fn().mockResolvedValue({ok:true,status:200,json:async()=>({
      scope:'selected',count:1,scan_count:1,excluded_count:0,overflow:false,dry_run:false,
      fingerprint:'c'.repeat(64),items:[{order_id:101,order_no:'K-RETRY',ready:true,blockers:[],recovery_attempt_id:7}]
    })})
    vi.stubGlobal('fetch',fetchMock)
    const page=mountPage({view:'exceptions',warehouseKey:'de-tianyun',warehouse:deWarehouse,
      deTianyunBatchUi:true,deTianyunBatchSimulation:false,deTianyunBatchLiveEnabled:true,
      rows:{...usSmPendingRows,data:[rowA]}})
    try {
      await page.get('[data-testid="de-tianyun-selected-push"]').trigger('click')
      expect(fetchMock).not.toHaveBeenCalled()
      expect(page.text()).toContain('请先勾选需要再次推送的已审核订单')
      await page.findAll('button').find(b=>b.text()==='再次推送')!.trigger('click')
      await vi.waitFor(()=>expect(fetchMock).toHaveBeenCalledTimes(1))
      expect(fetchMock.mock.calls[0][0]).toBe('/logistics/oversea/de-tianyun/xlwms/batch/preview?scope=selected&order_ids=101')
    } finally {page.unmount();vi.unstubAllGlobals()}
  })

  it('stops polling a missing historic DE batch and allows a fresh selection', async () => {
    const fetchMock=vi.fn().mockResolvedValue({ok:false,status:404,json:async()=>({})})
    vi.stubGlobal('fetch',fetchMock)
    let page:ReturnType<typeof mountPage>|undefined
    try {
      page=mountPage({warehouseKey:'de-tianyun',warehouse:deWarehouse,
        warehouseOptions:[...warehouseOptions,deWarehouse],deTianyunBatchUi:true,
        deTianyunLatestBatch:{id:'00000000-0000-4000-8000-000000000999',status:'running',dry_run:false,total:2},
        rows:{...usSmPendingRows,data:[rowA]}})
      await vi.waitFor(()=>expect(page!.text()).toContain('已停止自动查询'))
      expect(fetchMock).toHaveBeenCalledTimes(1)
      document.dispatchEvent(new Event('visibilitychange'))
      await new Promise(resolve=>setTimeout(resolve,0))
      expect(fetchMock).toHaveBeenCalledTimes(1)
      await page.find('input[aria-label="选择当前页待发货订单"]').setValue(true)
      expect(page.get('[data-testid="de-tianyun-selected-push"]').attributes('disabled')).toBeUndefined()
    } finally {page?.unmount();vi.unstubAllGlobals()}
  })

  it('never exposes a DE push button when the Dev-only prop is absent', () => {
    const page=mountPage({warehouseKey:'de-tianyun',warehouse:deWarehouse,
      rows:{...usSmPendingRows,data:[rowA]},deTianyunBatchUi:false})
    expect(page.find('[data-testid="de-tianyun-selected-push"]').exists()).toBe(false)
    expect(page.find('input[aria-label^="选择推送"]').exists()).toBe(false)
    page.unmount()
  })
})

it('uses the same editable status cell for all overseas warehouse Global Grid views', async () => {
  const mutable = {
    ...usSmPendingRows.data[0], workflow_revision:11, can_edit_workflow_status:true,order_kind:'customer',
    workflow_status_projection:{code:'sending',en:'Sending',zh:'待发',color:'neutral',source:'canonical_projection',mutable:true},
  }
  const options=[
    {code:'sending',en:'Sending',zh:'待发',color:'neutral',mutable:true},
    {code:'missing_info',en:'Missing Info',zh:'信息缺失',color:'amber',mutable:true},
  ]
  for (const view of ['review','pending','shipped','exceptions','all']) {
    const page=mountPage({
      view,globalGridEnabled:true,rows:{...usSmPendingRows,data:[mutable]},
      workflowStatusOptions:options,
    })
    await flushPromises()
    const grid=page.findComponent({name:'MockGlobalGrid'})
    const cols=grid.props('columns') as Array<{colId:string;cellRenderer?:{name?:string}}>
    const status=cols.find(col=>col.colId==='status')
    expect(status?.cellRenderer,view).toBeTruthy()
    const data=(grid.props('rows') as Array<Record<string,unknown>>)[0]
    expect(data.workflow_revision,view).toBe(11)
    expect(data.can_edit_workflow_status,view).toBe(true)
    expect(data.workflow_status,view).toBe('待发')
    page.unmount()
  }
})


describe('Canada uses the MorePlus batch UI with its own exact route', () => {
  it('selects the visible Canada order and previews the CA-only provider batch', async () => {
    const ca={key:'ca',id:4,code:'CA',label:'加拿大仓',carrier:'Canada Post',url:'/logistics/oversea/ca'}
    const wrapper=mountPage({warehouseKey:'ca',warehouse:ca,warehouseOptions:[ca],view:'pending',
      caBatchUi:true,caBatchPaused:false,globalGridEnabled:true,
      rows:{...usSmPendingRows,data:[{...usSmPendingRows.data[0],warehouse_id:4,warehouse_code:'CA',warehouse_name:'加拿大仓',country:'CA',carrier:'Canada Post'}]}})
    const fetchMock=vi.fn().mockResolvedValue({ok:true,json:async()=>({count:1,overflow:false,fingerprint:'a'.repeat(64),dry_run:true,
      scope:'selected',items:[{order_id:99,order_no:'C99-007',ready:true,blockers:[]}]})})
    vi.stubGlobal('fetch',fetchMock)
    try {
      await flushPromises()
      const grid=wrapper.findComponent({name:'MockGlobalGrid'})
      if(grid.exists())grid.vm.$emit('selection-change',[{id:99}])
      else await wrapper.get('input[aria-label^="选择推送"]').setValue(true)
      await wrapper.vm.$nextTick()
      const button=wrapper.findAll('button').find(b=>b.text()==='一键推送仓库')!
      await button.trigger('click')
      await flushPromises()
      expect(fetchMock).toHaveBeenCalledWith('/logistics/oversea/ca/wlwy/batch/preview?scope=selected&order_ids=99',expect.objectContaining({method:'GET'}))
      expect(wrapper.get('[data-testid="oversea-provider-batch-feedback"]').text()).toContain('加拿大仓 Dev 模拟预览')
    } finally {wrapper.unmount();vi.unstubAllGlobals()}
  })
})


it('Canada partial dispatch leaves good orders queued and lets an excluded order recheck alone', async () => {
  const ca={key:'ca',id:4,code:'CA',label:'加拿大仓',carrier:'Canada Post',url:'/logistics/oversea/ca'}
  const row={...usSmPendingRows.data[0],warehouse_id:4,warehouse_code:'CA',warehouse_name:'加拿大仓',country:'CA',carrier:'Canada Post'}
  const bad={order_id:100,order_no:'C100-007',ready:false,blockers:['CA_FINAL_SKU_INVALID'],stock_details:[{sku:'TEST-SKU',required:1,available:null,code:'PROVIDER_STOCK_UNKNOWN'}]}
  const good={order_id:99,order_no:'C99-007',ready:true,blockers:[],stock_details:[{sku:'GOOD-SKU',required:1,available:0,code:'PROVIDER_STOCK_LOW'}],will_restore_hold:false}
  const wrapper=mountPage({warehouseKey:'ca',warehouse:ca,warehouseOptions:[ca],view:'pending',caBatchUi:true,caBatchPaused:false,globalGridEnabled:true,
    rows:{...usSmPendingRows,data:[row,{...row,order_id:100,erp_order_id:'C100-007'}]}})
  document.head.insertAdjacentHTML('beforeend','<meta name="csrf-token" content="CA-ISOLATION-TEST">')
  const confirm=vi.spyOn(window,'confirm').mockReturnValue(true)
  const response=(data:unknown)=>({ok:true,json:async()=>data})
  const mock=vi.fn()
    .mockResolvedValueOnce(response({count:1,scan_count:2,excluded_count:1,overflow:false,fingerprint:'a'.repeat(64),dry_run:true,scope:'selected',items:[good,bad]}))
    .mockResolvedValueOnce(response({batch_id:'ca-isolated',status:'queued',dry_run:true,total:1,excluded_items:[bad]}))
    .mockResolvedValueOnce(response({batch_id:'ca-isolated',status:'completed',dry_run:true,total:1,processed:1,items:[{order_id:99,order_no:'C99-007',status:'simulated',result_code:'CA_SIMULATED_NO_IO'}],excluded_items:[bad]}))
    .mockResolvedValueOnce(response({count:0,scan_count:1,excluded_count:1,overflow:false,fingerprint:'b'.repeat(64),dry_run:true,scope:'selected',items:[bad]}))
  vi.stubGlobal('fetch',mock)
  try {
    await flushPromises()
    wrapper.findComponent({name:'MockGlobalGrid'}).vm.$emit('selection-change',[{id:99},{id:100}])
    await wrapper.vm.$nextTick()
    await wrapper.findAll('button').find(b=>b.text().startsWith('一键推送仓库'))!.trigger('click')
    await flushPromises()
    expect(wrapper.text()).toContain('排除 1 单')
    expect(wrapper.text()).toContain('库存提示（不阻断）')
    expect(wrapper.text()).toContain('GOOD-SKU 需1件 / 可用0')
    expect(wrapper.text()).not.toContain('模拟自动补预留')
    const send=wrapper.findAll('button').find(b=>b.text().includes('确认运行 Dev 模拟'))!
    expect(send.attributes('disabled')).toBeUndefined()
    await send.trigger('click')
    await flushPromises()
    const body=JSON.parse(mock.mock.calls[1][1].body)
    expect(body.confirmation).toBe('CONFIRM_CA_BATCH_1')
    expect(confirm.mock.calls.flat().join(' ')).toContain('库存不足或未核实 1 单，仅提示')
    expect(wrapper.get('[data-testid="ca-batch-excluded-results"]').text()).toContain('C100-007')
    expect(wrapper.get('[data-testid="ca-batch-excluded-results"]').text()).toContain('TEST-SKU 需1件 / 可用未核实')
    expect(wrapper.text()).toContain('Dev 模拟通过')
    await wrapper.get('[data-testid="ca-batch-excluded-results"]').get('button').trigger('click')
    await flushPromises()
    expect(mock.mock.calls[3][0]).toBe('/logistics/oversea/ca/wlwy/batch/preview?scope=selected&order_ids=100')
    expect(mock.mock.calls[3][1].method).toBe('GET')
    expect(wrapper.findAll('button').find(b=>b.text().includes('确认运行 Dev 模拟'))).toBeUndefined()
  } finally {wrapper.unmount();confirm.mockRestore();vi.unstubAllGlobals();document.head.querySelector('meta[name="csrf-token"]')?.remove()}
})

describe('NY MorePlus batch parity', () => {
  it('uses a distinct NY selected preview endpoint and blocks real dispatch until enabled', async () => {
    const ny={key:'us-ny',id:2,code:'US-NY',label:'美东纽约仓',carrier:'USPS',url:'/logistics/oversea/us-ny'}
    const row={...usSmPendingRows.data[0],warehouse_id:2,warehouse_name:'美东纽约仓',review_status:'approved' as const}
    const mock=vi.fn().mockResolvedValue({ok:true,json:async()=>({scope:'selected',count:1,scan_count:1,excluded_count:0,overflow:false,dry_run:false,fingerprint:'a'.repeat(64),items:[{order_id:99,order_no:row.erp_order_id,ready:true,blockers:[]}]})})
    vi.stubGlobal('fetch',mock)
    try {
      const page=mountPage({warehouseKey:'us-ny',warehouse:ny,warehouseOptions:[ny],nyBatchUi:true,nyBatchPaused:true,rows:{...usSmPendingRows,data:[row]}})
      await page.find('input[aria-label="选择当前页待发货订单"]').setValue(true)
      await page.findAll('button').find(b=>b.text()==='一键推送仓库')!.trigger('click')
      await vi.waitFor(()=>expect(page.text()).toContain('美东纽约仓推送预检'))
      expect(mock.mock.calls[0][0]).toBe('/logistics/oversea/us-ny/xlwms/batch/preview?scope=selected&order_ids=99')
      expect(page.findAll('button').find(b=>b.text().includes('确认继续推送'))!.attributes('disabled')).toBeDefined()
      expect(mock).toHaveBeenCalledTimes(1)
      page.unmount()
    } finally {vi.unstubAllGlobals()}
  })
})

it('resolves only the selected exception after common risk confirmation and refreshes actual queues',async()=>{
  const post=vi.spyOn(axios,'post').mockRejectedValueOnce({isAxiosError:true,response:{status:409,data:{error_code:'MANUAL_BUSINESS_RISK_CONFIRMATION_REQUIRED',confirmation:'warehouse-token',warnings:['历史异常']}}})
    .mockResolvedValueOnce({data:{destination:'pending',message:'异常已解除'}})
  const confirm=vi.spyOn(window,'confirm').mockReturnValue(true)
  const page=mountPage({view:'exceptions',globalGridEnabled:false,rows:usSmPendingRows,canOperate:true,canResolveException:true})
  try {
    await page.findAll('button').find(b=>b.text()==='解除异常')!.trigger('click')
    await flushPromises()
    expect(post.mock.calls[0][0]).toBe('/logistics/orders/99/resolve-workbench-exception')
    expect(post.mock.calls.map(call=>call[1])).toEqual([{expected_workflow_revision:0,risk_protocol:true},{expected_workflow_revision:0,risk_protocol:true,risk_confirmation:'warehouse-token'}])
    expect(routerReload).toHaveBeenCalledWith({only:['rows','viewCounts']})
  } finally {page.unmount();post.mockRestore();confirm.mockRestore()}
})


it('offers a verified MorePlus transfer without directly dispatching, only to authorized staff',async()=>{
  document.head.insertAdjacentHTML('beforeend','<meta name="csrf-token" content="TRANSFER-TEST">')
  const mock=vi.fn().mockResolvedValue({ok:true,status:200,json:async()=>({status:'cost_review_pending',message:'已提交管理员费用审核',provider_post:false})})
  vi.stubGlobal('fetch',mock)
  const confirm=vi.spyOn(window,'confirm').mockReturnValue(true)
  const row={...usSmPendingRows.data[0],warehouse_id:1,warehouse_code:'US-LA',can_request_cancelled_moreplus_ny_transfer:true,workflow_revision:4,routing_revision:2}
  const page=mountPage({view:'exceptions',globalGridEnabled:false,rows:{...usSmPendingRows,data:[row]},canOperate:true,canResolveException:true})
  const denied=mountPage({view:'exceptions',globalGridEnabled:false,rows:{...usSmPendingRows,data:[row]},canOperate:false,canResolveException:false})
  try{
    expect(denied.findAll('button').some(b=>b.text()==='核验转美东')).toBe(false)
    await page.findAll('button').find(b=>b.text()==='核验转美东')!.trigger('click')
    await flushPromises()
    expect(mock).toHaveBeenCalledTimes(1)
    expect(mock.mock.calls[0][0]).toBe('/logistics/orders/99/transfer-cancelled-moreplus-to-ny')
    expect(JSON.parse(mock.mock.calls[0][1].body)).toEqual({expected_workflow_revision:'4',expected_routing_revision:'2',confirmed:'1'})
  }finally{page.unmount();denied.unmount();confirm.mockRestore();vi.unstubAllGlobals();document.head.querySelector('meta[name="csrf-token"]')?.remove()}
})

it('staff can select an original unsubmitted fulfillment target with explicit confirmation and reason',async()=>{
  document.head.insertAdjacentHTML('beforeend','<meta name="csrf-token" content="TRANSFER-ALL-TEST">')
  const mock=vi.fn().mockResolvedValue({ok:true,status:200,json:async()=>({status:'cost_review_pending',message:'已提交费用审核',provider_post:false})})
  vi.stubGlobal('fetch',mock)
  const row={...usSmPendingRows.data[0],fulfillment_parent_id:12,can_request_unsubmitted_transfer:true,workflow_revision:4,routing_revision:2}
  const props={view:'exceptions',globalGridEnabled:false,rows:{...usSmPendingRows,data:[row]},manualTransferWarehouses:[{id:99,code:'FACTORY',name:'中国工厂'}]}
  const page=mountPage({...props,canOperate:true,canResolveException:true})
  const denied=mountPage({...props,canOperate:false,canResolveException:false})
  try{
    expect(denied.findAll('button').some(b=>b.text()==='原单改仓')).toBe(false)
    await page.findAll('button').find(b=>b.text()==='原单改仓')!.trigger('click')
    const dialog=page.get('[aria-label="原履约改仓"]')
    await dialog.get('select[aria-label="目标仓库"]').setValue('99')
    await dialog.get('input[aria-label="改仓原因"]').setValue('核实原仓未建单')
    const submit=dialog.findAll('button').find(b=>b.text()==='提交改仓')!
    expect(submit.attributes('disabled')).toBeDefined()
    await dialog.get('input[type="checkbox"]').setValue(true)
    expect(submit.attributes('disabled')).toBeUndefined()
    await submit.trigger('click')
    await flushPromises()
    expect(mock).toHaveBeenCalledTimes(1)
    expect(mock.mock.calls[0][0]).toBe('/logistics/orders/99/transfer-unsubmitted-fulfillment')
    expect(JSON.parse(mock.mock.calls[0][1].body)).toEqual({warehouse_id:'99',note:'核实原仓未建单',confirmed:'1',expected_workflow_revision:'4',expected_routing_revision:'2'})
  }finally{page.unmount();denied.unmount();vi.unstubAllGlobals();document.head.querySelector('meta[name="csrf-token"]')?.remove()}
})


it('resubmits a scoped risk challenge only after staff confirms',async()=>{
  const response={error_code:'MANUAL_BUSINESS_RISK_CONFIRMATION_REQUIRED',confirmation:'scoped-token',warnings:['存在历史推送记录']}
  const mock=vi.spyOn(axios,'patch').mockRejectedValueOnce({isAxiosError:true,response:{status:409,data:response}})
    .mockResolvedValueOnce({data:{order_id:99,shipment_status:'pending',tracking_number:'RISK-TRACK',carrier:'USPS',service:'Priority',note:null,auto_shipped:false,message:'已保存'}})
  const confirm=vi.spyOn(window,'confirm').mockReturnValue(true)
  const row={...usSmPendingRows.data[0],tracking_number:null}
  const page=mountPage({view:'exceptions',globalGridEnabled:false,rows:{...usSmPendingRows,data:[row]}})
  try{
    await page.find('.tracking-input').setValue('RISK-TRACK')
    await page.find('.tracking-input').trigger('blur')
    await vi.waitFor(()=>expect(mock).toHaveBeenCalledTimes(2))
    expect(confirm).toHaveBeenCalledTimes(1)
    expect(mock.mock.calls[1][1]).toEqual({...mock.mock.calls[0][1] as object,risk_confirmation:'scoped-token'})
  }finally{page.unmount();mock.mockRestore();confirm.mockRestore()}
})
