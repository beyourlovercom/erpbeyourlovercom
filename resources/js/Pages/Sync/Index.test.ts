import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import Index from './Index.vue'

vi.mock('@inertiajs/vue3', () => ({
  Head: { props: ['title'], template: '<title>{{ title }}</title>' },
}))
vi.mock('../../Layouts/AuthenticatedLayout.vue', () => ({
  default: { props: ['title', 'breadcrumbs'], template: '<div><slot /></div>' },
}))

const domains = [
  { key: 'orders', title: '同步订单', subtitle: 'WooCommerce / Shopify / ERP', href: '/sync/orders', last_sync_at: '2026-08-28T08:00:00Z', status: 'completed', succeeded_items: 3, failed_items: 0, conflict_items: 0 },
  { key: 'warehouses', title: '同步仓库', subtitle: '仓库', href: '/sync/warehouses', last_sync_at: null, status: 'not_started', succeeded_items: 0, failed_items: 0, conflict_items: 0 },
  { key: 'kol', title: '同步网红', subtitle: 'IG / X', href: '/sync/kol', last_sync_at: null, status: 'not_started', succeeded_items: 0, failed_items: 0, conflict_items: 0 },
  { key: 'exports', title: '导出平台订单', subtitle: 'Export', href: '/sync/exports', last_sync_at: null, status: 'not_started', succeeded_items: 0, failed_items: 0, conflict_items: 0 },
]
const queueSummary = { retry_due: 1, retry_waiting: 2, processing: 3, failed: 4, conflicts: 5 }
const wooOrderRun = { id: 20, domain: 'orders', run_type: 'woocommerce_order_incremental', provider_key: 'woocommerce', status: 'completed', initiator: null, started_at: '2026-09-06T03:00:00Z', completed_at: '2026-09-06T03:00:02Z', requested_items: 2, succeeded_items: 2, failed_items: 0, conflict_items: 0 }
describe('Sync overview', () => {
  it('renders the four frozen second-level workspaces', () => {
    const wrapper = mount(Index, { props: { domains, queueSummary, manualRuns: [], automaticRuns: [] } })
    for (const domain of domains) {
      expect(wrapper.text()).toContain(domain.title)
      expect(wrapper.find(`a[href="${domain.href}"]`).exists()).toBe(true)
    }
    expect(wrapper.text()).toContain('最后同步')
    expect(wrapper.text()).toContain('订单同步队列')
  })

  it('separates manual and automatic run history without inventing records', () => {
    const run = { id: 11, domain: 'orders', run_type: 'tracking_selected', provider_key: 'woocommerce', status: 'completed', initiator: 'Andy', started_at: '2026-08-28T08:00:00Z', completed_at: '2026-08-28T08:01:00Z', requested_items: 1, succeeded_items: 1, failed_items: 0, conflict_items: 0 }
    const systemRun = { ...run, id: 12, initiator: null, run_type: 'scheduled_incremental' }
    const wrapper = mount(Index, { props: { domains, queueSummary, manualRuns: [run], automaticRuns: [systemRun] } })
    expect(wrapper.text()).toContain('手动同步记录')
    expect(wrapper.text()).toContain('自动同步记录')
    expect(wrapper.text()).toContain('Andy')
    expect(wrapper.find('a[href="/sync/runs/11"]').exists()).toBe(true)
    expect(wrapper.find('a[href="/sync/runs/12"]').exists()).toBe(true)
  })

  it('keeps Woo order health and manual import actions exclusive to /sync/orders', () => {
    const wrapper = mount(Index, { props: { domains, queueSummary, manualRuns: [], automaticRuns: [wooOrderRun] } })
    expect(wrapper.text()).not.toContain('WooCommerce 订单同步')
    expect(wrapper.text()).not.toContain('自动同步健康状态')
    expect(wrapper.text()).not.toContain('手动同步今日订单')
    expect(wrapper.find('a[href="/sync/orders"]').exists()).toBe(true)
  })

})

vi.mock('../../Components/DataGrid/GlobalGrid.vue',async()=>({default:(await import('../../Components/DataGrid/testing/GlobalGridHarness')).default}))

it('pilot manual and automatic histories keep distinct records and drill-down',()=>{
 const manual={...wooOrderRun,id:11,initiator:'Synthetic operator',run_type:'manual_test'}
 const wrapper=mount(Index,{props:{domains,queueSummary,manualRuns:[manual],automaticRuns:[wooOrderRun],orderRegistryPilotEnabled:true}})
 const grids=wrapper.findAll('[data-testid="grid-harness"]')
 expect(grids).toHaveLength(2)
 expect(grids[0].get('a[href="/sync/runs/11"]').text()).toBe('manual_test')
 expect(grids[0].text()).toContain('Synthetic operator')
 expect(grids[0].find('a[href="/sync/runs/20"]').exists()).toBe(false)
 expect(grids[1].get('a[href="/sync/runs/20"]').text()).toBe(wooOrderRun.run_type)
 expect(grids[1].text()).not.toContain('Synthetic operator')
 wrapper.unmount()
})
