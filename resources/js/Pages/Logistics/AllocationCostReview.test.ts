import { router } from '@inertiajs/vue3'
import { mount, flushPromises } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import AllocationCostReview from './AllocationCostReview.vue'

const { request } = vi.hoisted(() => ({ request: vi.fn() }))
vi.mock('@inertiajs/vue3', () => ({
  Head: { template: '<span />' },
  Link: { template: '<a><slot /></a>' },
  router: { reload: vi.fn(), get: vi.fn() },
}))
vi.mock('../../Layouts/AuthenticatedLayout.vue', () => ({ default: { template: '<main><slot /></main>' } }))
vi.mock('../../lib/workspaceActivity', () => ({ useWorkspaceActivity: () => ({ request }) }))
vi.mock('../../lib/globalFeedback', () => ({ publishGlobalFeedback: vi.fn() }))
vi.mock('../../lib/csrfHeaders', () => ({ currentCsrfHeaders: () => ({ 'X-CSRF-TOKEN': 'test-csrf' }) }))
vi.mock('../../Components/DataGrid/GlobalGrid.vue', () => ({ __esModule: true, default: {
  props: ['rows', 'columns','orderFields','orderFieldRowKey','columnSettingsVersion','fieldGroups'],
  template: '<div><button data-testid="select-rows" @click="$emit(\'selection-change\', rows)">全选</button><button data-testid="select-first" @click="$emit(\'selection-change\', rows.slice(0,1))">选择首行</button><slot name="footer-left" /><span data-testid="review-grid-contract">{{ orderFieldRowKey }}|{{ columnSettingsVersion }}|{{ rows[0].order_id }}</span><span data-testid="review-order-number">{{ rows[0].order_number }}</span><button data-testid="open-review" @click="columns.find(c=>c.colId===\'actions\').cellRendererParams.actionsFor(rows[0])[0].onClick()">审核</button></div>',
} }))
vi.mock('./FulfillmentAllocation.vue', () => ({ default: { name:'ReviewAllocationMock', template: '<section data-testid="cost-review-dialog"><slot name="review-actions" /><slot name="review-footer" /></section>' } }))
const fingerprint = 'a'.repeat(64)
const props = {
  configuration: { enabled: true, threshold_usd: 20, revision: 1 },
  integrationReady: true, pendingTotal: 1,
  reviews: { data: [{ id: 3, order_id: 9, order_number: 'UAT-9', submitter: 'UAT', submitted_at: '2026-12-01 12:00:00',
    review: { fingerprint, reasons: ['above_threshold'], estimated_total_usd: 28, threshold_usd: 20 },
    cost: { total_cny: 210, known_subtotal_cny: 210, groups: [] },
  }], total: 1, current_page: 1, last_page: 1, per_page: 50 },
}
const response = (result: unknown, ok = true) => ({ ok, json: async () => result })
describe('Allocation cost review mutation controls', () => {
  let wrapper: ReturnType<typeof mount>
  beforeEach(() => { vi.clearAllMocks(); request.mockReset() })
  afterEach(() => { wrapper?.unmount(); vi.restoreAllMocks() })
  async function openReview() {
    request.mockResolvedValueOnce(response({order:{id:9},warehouses:[],carrierOptions:[]}))
    request.mockResolvedValueOnce(response({ selected_estimated_usd: 28, alternatives: [{plan_key:'de',label:'德国仓',warehouses:['德国仓'],estimated_usd:7.33,estimated_savings_usd:20.67}],unverified_count:0,unexamined_count:0,message:'测试估算' }))
    wrapper = mount(AllocationCostReview, { props, global: { stubs: { teleport: true } } })
    await flushPromises()
    await wrapper.get('[data-testid="open-review"]').trigger('click')
    await flushPromises()
  }
  it('approves directly without a reason field or note payload', async () => {
    await openReview()
    expect(request).toHaveBeenCalledWith('/logistics/allocation-cost-review/9/alternatives?fingerprint='+fingerprint, expect.anything())
    expect(wrapper.text()).toContain('预计节省 $20.67')
    expect(wrapper.get('[data-testid="review-comparison-disclosure"]').attributes('open')).toBeUndefined()
    expect(wrapper.get('[data-testid="review-actual-disclosure"]').attributes('open')).toBeUndefined()
    expect(wrapper.find('[data-testid="cost-review-note"]').exists()).toBe(false)
    request.mockResolvedValueOnce(response({status:'submitted'}))
    await wrapper.get('[data-testid="cost-review-approve"]').trigger('click')
    await flushPromises()
    expect(request).toHaveBeenLastCalledWith('/logistics/allocation-cost-review/9/decide', expect.objectContaining({
      method:'POST',body:JSON.stringify({decision:'approve',fingerprint,actual_usd:null}),
    }))
    expect(router.reload).toHaveBeenCalled()
  })
  it('previews changed warehouse without mutation and submits the approved edit', async () => {
    await openReview()
    const changes=[{order_item_id:11,source_code:'DE'}]
    request.mockResolvedValueOnce(response({quote:{total_cny:55,known_subtotal_cny:55},segments:[{warehouse_name:'德国仓',carrier:'DHL'}],stock_warnings:[]}))
    wrapper.getComponent({name:'ReviewAllocationMock'}).vm.$emit('review-warehouse-change',changes)
    await flushPromises()
    expect(request).toHaveBeenLastCalledWith('/logistics/allocation-cost-review/9/decide',expect.objectContaining({body:JSON.stringify({decision:'preview',fingerprint,actual_usd:null,warehouse_changes:changes})}))
    expect(wrapper.get('[data-testid="review-warehouse-preview"]').text()).toContain('¥ 55')
    expect(router.reload).not.toHaveBeenCalled()
    request.mockResolvedValueOnce(response({status:'submitted'}))
    await wrapper.get('[data-testid="cost-review-approve"]').trigger('click')
    await flushPromises()
    expect(request).toHaveBeenLastCalledWith('/logistics/allocation-cost-review/9/decide',expect.objectContaining({body:JSON.stringify({decision:'approve',fingerprint,actual_usd:null,warehouse_changes:changes})}))
    expect(router.reload).toHaveBeenCalledTimes(1)
  })
  it('shows refreshed current address and stock evidence and confirms the unchanged selected warehouse', async()=>{
    request.mockResolvedValueOnce(response({order:{id:9},warehouses:[],carrierOptions:[],canEditReviewWarehouse:true}))
    request.mockResolvedValueOnce(response({message:'旧订单资料变化'},false))
    wrapper=mount(AllocationCostReview,{props:{...props,reviews:{...props.reviews,data:[{...props.reviews.data[0],decision_source:'manual'}]}},global:{stubs:{teleport:true}}})
    await flushPromises();await wrapper.get('[data-testid="open-review"]').trigger('click');await flushPromises()
    const token='c'.repeat(64)
    request.mockResolvedValueOnce(response({requires_confirmation:true,changed_fields:['address_line_2'],current_address:{address_line_2:'Synthetic Suite'},stock_changed:true,stock_warnings:[{sku:'SYN-SKU',warehouse_name:'加拿大仓',required_quantity:1,available_quantity:0}],gift_stock_warnings:[],quote:{total_cny:null},submitted_total_cny:22,segments:[{warehouse_name:'加拿大仓'}],confirmation_token:token}))
    await wrapper.get('[data-testid="review-original-refresh"] button').trigger('click');await flushPromises()
    expect(wrapper.get('[data-testid="review-original-refresh"]').text()).toContain('Synthetic Suite')
    expect(wrapper.get('[data-testid="review-original-refresh"]').text()).toContain('可用 0')
    expect(wrapper.get('[data-testid="cost-review-approve"]').text()).toBe('确认原仓并通过')
    request.mockResolvedValueOnce(response({status:'submitted'}))
    await wrapper.get('[data-testid="cost-review-approve"]').trigger('click');await flushPromises()
    expect(JSON.parse(request.mock.calls.at(-1)![1].body)).toMatchObject({decision:'approve',fingerprint,refresh_token:token})
  })
  it('reveals rejection reason and requires nonblank text before submitting', async () => {
    await openReview()
    expect(wrapper.find('[data-testid="cost-review-note"]').exists()).toBe(false)
    await wrapper.get('[data-testid="cost-review-reject"]').trigger('click')
    expect(wrapper.find('[data-testid="cost-review-note"]').exists()).toBe(true)
    await wrapper.get('[data-testid="cost-review-note"]').setValue('   ')
    await wrapper.get('[data-testid="cost-review-reject"]').trigger('click')
    expect(wrapper.text()).toContain('请填写驳回原因')
    expect(request).toHaveBeenCalledTimes(2)
    await wrapper.get('[data-testid="cost-review-note"]').setValue('核实费用')
    request.mockResolvedValueOnce(response({status:'cost_review_rejected'}))
    await wrapper.get('[data-testid="cost-review-reject"]').trigger('click')
    await flushPromises()
    expect(request).toHaveBeenLastCalledWith('/logistics/allocation-cost-review/9/decide', expect.objectContaining({
      method:'POST',body:JSON.stringify({decision:'reject',note:'核实费用',fingerprint,actual_usd:null}),
    }))
    expect(router.reload).toHaveBeenCalled()
    expect(wrapper.find('[data-testid="cost-review-dialog"]').exists()).toBe(false)
  })
  it('keeps rejected request visible and does not reload on conflict', async () => {
    await openReview()
    request.mockResolvedValueOnce(response({message:'报价已变化，请重新分仓'},false))
    await wrapper.get('[data-testid="cost-review-approve"]').trigger('click')
    await flushPromises()
    expect(wrapper.text()).toContain('报价已变化，请重新分仓')
    expect(wrapper.find('[data-testid="cost-review-dialog"]').exists()).toBe(true)
    expect(router.reload).not.toHaveBeenCalled()
  })
  const batchUrl='/logistics/allocation-cost-review/batches'
  const item=(order_id:number,allocation_id:number,state:string,message:string|null=null)=>({order_id,allocation_id,order_number:'UAT-'+order_id,state,message})
  function receiptFromPosted(items:any[],state='complete'){
    const payload=JSON.parse(request.mock.calls[0][1].body)
    return response({id:payload.id,state,decision:payload.decision,items})
  }
  it('admits one batch request and displays durable mixed receipts rather than per-row browser requests', async () => {
    const second={...props.reviews.data[0],id:4,order_id:10,order_number:'UAT-10',review:{...props.reviews.data[0].review,fingerprint:'b'.repeat(64)}}
    wrapper=mount(AllocationCostReview,{props:{...props,reviews:{...props.reviews,data:[props.reviews.data[0],second],total:2}},global:{stubs:{teleport:true}}})
    await flushPromises()
    await wrapper.get('[data-testid="select-rows"]').trigger('click')
    await wrapper.get('select[aria-label="批量执行"]').setValue('approve')
    expect(wrapper.find('input[aria-label="批量驳回原因"]').exists()).toBe(false)
    vi.spyOn(window,'confirm').mockReturnValue(true)
    request.mockImplementationOnce(async()=>receiptFromPosted([item(9,3,'conflict','订单地址已变化'),item(10,4,'succeeded')]))
    await wrapper.get('.apply-batch').trigger('click')
    await flushPromises()
    expect(request).toHaveBeenCalledTimes(1)
    expect(request.mock.calls[0][0]).toBe(batchUrl)
    expect(JSON.parse(request.mock.calls[0][1].body)).toMatchObject({decision:'approve',items:[{order_id:9,allocation_id:3,fingerprint},{order_id:10,allocation_id:4,fingerprint:'b'.repeat(64)}]})
    expect(wrapper.get('[data-testid="cost-review-batch-result"]').text()).toContain('订单地址已变化')
    expect(wrapper.get('[data-testid="cost-review-batch-result"]').text()).toContain('已处理成功 1 条')
    expect(router.reload).toHaveBeenCalledTimes(1)
  })
  it('does not execute unselected orders or a cancelled batch', async () => {
    const second={...props.reviews.data[0],id:4,order_id:10,order_number:'UAT-10'}
    wrapper=mount(AllocationCostReview,{props:{...props,reviews:{...props.reviews,data:[props.reviews.data[0],second],total:2}},global:{stubs:{teleport:true}}})
    await flushPromises()
    await wrapper.get('[data-testid="select-first"]').trigger('click')
    await wrapper.get('select[aria-label="批量执行"]').setValue('approve')
    const confirm=vi.spyOn(window,'confirm').mockReturnValue(false)
    await wrapper.get('.apply-batch').trigger('click')
    expect(request).not.toHaveBeenCalled()
    confirm.mockReturnValue(true)
    request.mockImplementationOnce(async()=>receiptFromPosted([item(9,3,'succeeded')]))
    await wrapper.get('.apply-batch').trigger('click')
    await flushPromises()
    expect(request).toHaveBeenCalledTimes(1)
    expect(JSON.parse(request.mock.calls[0][1].body).items).toEqual([{order_id:9,allocation_id:3,fingerprint}])
  })
  it('requires one nonblank reason for batch rejection', async () => {
    wrapper=mount(AllocationCostReview,{props,global:{stubs:{teleport:true}}})
    await flushPromises()
    await wrapper.get('[data-testid="select-rows"]').trigger('click')
    await wrapper.get('select[aria-label="批量执行"]').setValue('reject')
    expect(wrapper.get('.apply-batch').attributes('disabled')).toBeDefined()
    await wrapper.get('input[aria-label="批量驳回原因"]').setValue('调整')
    vi.spyOn(window,'confirm').mockReturnValue(true)
    request.mockImplementationOnce(async()=>receiptFromPosted([item(9,3,'succeeded')]))
    await wrapper.get('.apply-batch').trigger('click')
    await flushPromises()
    expect(request.mock.calls[0][0]).toBe(batchUrl)
    expect(JSON.parse(request.mock.calls[0][1].body)).toMatchObject({decision:'reject',note:'调整',items:[{order_id:9,allocation_id:3,fingerprint}]})
  })
  it('recovers a lost admission response using the same operation receipt, never another approval POST',async()=>{
    wrapper=mount(AllocationCostReview,{props,global:{stubs:{teleport:true}}})
    await flushPromises()
    await wrapper.get('[data-testid="select-rows"]').trigger('click')
    await wrapper.get('select[aria-label="批量执行"]').setValue('approve')
    vi.spyOn(window,'confirm').mockReturnValue(true)
    request.mockRejectedValueOnce(new TypeError('Failed to fetch'))
    request.mockImplementationOnce(async()=>receiptFromPosted([item(9,3,'succeeded')]))
    await wrapper.get('.apply-batch').trigger('click');await flushPromises()
    expect(request).toHaveBeenCalledTimes(2)
    const id=JSON.parse(request.mock.calls[0][1].body).id
    expect(request.mock.calls[1][0]).toBe(batchUrl+'/'+id)
    expect(request.mock.calls[1][1].method).toBeUndefined()
    expect(wrapper.text()).toContain('已处理成功 1 条')
  })
  it('resumes the server-admitted operation when a new page loads',async()=>{
    const id='5c4f80dd-46ee-4381-b467-252d40e165a8'
    const activeBatch={id,state:'pending' as const,decision:'approve' as const,items:[]}
    request.mockResolvedValueOnce(response({...activeBatch,state:'complete',items:[item(9,3,'already_processed','已有审核结果')]}))
    wrapper=mount(AllocationCostReview,{props:{...props,activeBatch},global:{stubs:{teleport:true}}})
    await flushPromises()
    expect(request.mock.calls[0][0]).toBe(batchUrl+'/'+id)
    expect(request.mock.calls[0][1].method).toBeUndefined()
    expect(wrapper.text()).toContain('已有结果 1')
  })
  it('requires explicit confirmation when disabling a pending queue', async () => {
    wrapper = mount(AllocationCostReview, { props, global: { stubs: { teleport: true } } })
    const confirm=vi.spyOn(window,'confirm').mockReturnValue(false)
    await wrapper.get('[data-testid="cost-review-enabled"]').setValue(false)
    await wrapper.get('[data-testid="cost-review-save"]').trigger('click')
    expect(request).not.toHaveBeenCalled()
    confirm.mockReturnValue(true)
    request.mockResolvedValueOnce(response({enabled:false,threshold_usd:20,revision:2}))
    await wrapper.get('[data-testid="cost-review-save"]').trigger('click')
    await flushPromises()
    expect(request).toHaveBeenCalledWith('/logistics/allocation-cost-review/settings',expect.objectContaining({
      method:'PATCH',body:JSON.stringify({enabled:false,threshold_usd:20,expected_revision:1,return_pending:true}),
    }))
  })
})


it('renders the ERP business number and never falls back to an internal ID', async () => {
  const wrapper=mount(AllocationCostReview,{props,global:{stubs:{teleport:true}}})
  await flushPromises()
  expect(wrapper.get('[data-testid="review-order-number"]').text()).toBe('UAT-9')
  await wrapper.setProps({reviews:{...props.reviews,data:[{...props.reviews.data[0],order_number:null}]}})
  expect(wrapper.get('[data-testid="review-order-number"]').text()).toBe('—')
  wrapper.unmount()
})


it('uses the standard registry with the real order ID and keeps actual service evidence distinct from references', async () => {
  request.mockReset()
  request.mockResolvedValueOnce(response({order:{id:9},warehouses:[],carrierOptions:[]}))
  request.mockResolvedValueOnce(response({selected_estimated_usd:null,alternatives:[],unverified_count:1,unexamined_count:0,message:'无完整报价'}))
  const projection={catalog:[{id:'of__orders__erp_order_id',label:'订单号',group:'订单基础'}],selected:['of__orders__erp_order_id'],values:{'9':{of__orders__erp_order_id:'UAT-9'}}}
  const wrapper=mount(AllocationCostReview,{props:{...props,orderFields:projection,reviews:{...props.reviews,data:[{
    ...props.reviews.data[0],sku:'VA617A',country:'US',quantity:'1',material_full_name:'CLOCK',
    review:{fingerprint,reasons:['incomplete_cost'],estimated_total_usd:null,threshold_usd:20},
    cost:{total_cny:null,known_subtotal_cny:null,groups:[{warehouse_name:'美东纽约仓',carrier:'USPS',service:'Priority Mail',status:'unavailable',reason:'public_zone_reference_only',amount_cny:null,measurement:{weight_kg:0.673,dimensions_cm:null,basis:'weight_only_reference'},rate:{version_status:'draft'}}]}
  }]}},global:{stubs:{teleport:true}}})
  await flushPromises()
  expect(wrapper.get('[data-testid="review-grid-contract"]').text()).toBe('order_id|2|9')
  await wrapper.get('[data-testid="open-review"]').trigger('click')
  await flushPromises()
  expect(wrapper.find('[data-testid="selected-review-cost-group"]').exists()).toBe(false)
  expect(wrapper.get('[data-testid="review-comparison-disclosure"]').attributes('open')).toBeUndefined()
  expect(wrapper.text()).toContain('各仓报价仅供渠道对比')
  wrapper.unmount()
})
