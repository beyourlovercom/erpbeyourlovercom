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
  props: ['rows', 'columns'],
  template: '<button data-testid="open-review" @click="columns.find(c=>c.colId===\'actions\').cellRendererParams.actionsFor(rows[0])[0].onClick()">审核</button>',
} }))
vi.mock('./FulfillmentAllocation.vue', () => ({ default: { template: '<section data-testid="cost-review-dialog"><slot name="review-actions" /><slot name="review-footer" /></section>' } }))
const fingerprint = 'a'.repeat(64)
const props = {
  configuration: { enabled: true, threshold_usd: 20, revision: 1 },
  integrationReady: true, pendingTotal: 1, navigationCounts:{pending:7,frozen:2,rejected:1,processed:30,all:39},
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
  it.each(['approve', 'reject'] as const)('requires a note and submits exact %s route and fingerprint', async decision => {
    await openReview()
    expect(request).toHaveBeenCalledWith('/logistics/allocation-cost-review/9/alternatives?fingerprint='+fingerprint, expect.anything())
    expect(wrapper.text()).toContain('预计节省 $20.67')
    await wrapper.get('[data-testid="cost-review-'+decision+'"]').trigger('click')
    expect(wrapper.text()).toContain('请填写审核原因')
    expect(request).toHaveBeenCalledTimes(2)
    await wrapper.get('[data-testid="cost-review-note"]').setValue('核实费用')
    request.mockResolvedValueOnce(response({status:decision==='approve'?'submitted':'cost_review_rejected'}))
    await wrapper.get('[data-testid="cost-review-'+decision+'"]').trigger('click')
    await flushPromises()
    expect(request).toHaveBeenLastCalledWith('/logistics/allocation-cost-review/9/decide', expect.objectContaining({
      method:'POST',body:JSON.stringify({decision,note:'核实费用',fingerprint,actual_usd:null}),
    }))
    expect(router.reload).toHaveBeenCalled()
    expect(wrapper.find('[data-testid="cost-review-dialog"]').exists()).toBe(false)
  })
  it('keeps rejected request visible and does not reload on conflict', async () => {
    await openReview()
    await wrapper.get('[data-testid="cost-review-note"]').setValue('核实费用')
    request.mockResolvedValueOnce(response({message:'报价已变化，请重新分仓'},false))
    await wrapper.get('[data-testid="cost-review-approve"]').trigger('click')
    await flushPromises()
    expect(wrapper.text()).toContain('报价已变化，请重新分仓')
    expect(wrapper.find('[data-testid="cost-review-dialog"]').exists()).toBe(true)
    expect(router.reload).not.toHaveBeenCalled()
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


it('shows the same full navigation with the review tab active and returns to the exact selected view', async () => {
  const wrapper=mount(AllocationCostReview,{props,global:{stubs:{teleport:true}}})
  const tabs=wrapper.findAll('.tabs button')
  expect(tabs.map(t=>t.attributes('data-testid'))).toEqual([
    'allocation-pending-tab','allocation-review-tab','allocation-frozen-tab','allocation-rejected-tab',
    'allocation-recommendation-tab','allocation-inventory-tab','allocation-manual-tab','allocation-gift-tab','allocation-processed-tab','allocation-all-tab'
  ])
  expect(tabs[0].text()).toBe('待分仓 7')
  expect(tabs[1].text()).toBe('分仓审核 1')
  expect(tabs[1].classes()).toContain('active')
  expect(tabs[1].attributes('aria-current')).toBe('page')
  expect(tabs[2].text()).toBe('冻结分仓 2')
  expect(tabs[4].find('span').exists()).toBe(false)
  await tabs[2].trigger('click')
  expect(router.get).toHaveBeenLastCalledWith('/logistics/wait-stock',{allocation_view:'frozen'})
  await tabs[4].trigger('click')
  expect(router.get).toHaveBeenLastCalledWith('/logistics/wait-stock',{allocation_tab:'recommendation'})
  await wrapper.setProps({configuration:{...props.configuration,enabled:false}})
  expect(wrapper.find('[data-testid="allocation-review-tab"]').exists()).toBe(false)
  expect(wrapper.find('[data-testid="cost-review-enabled"]').exists()).toBe(true)
  wrapper.unmount()
})
