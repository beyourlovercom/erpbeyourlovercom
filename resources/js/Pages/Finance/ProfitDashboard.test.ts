import {mount} from '@vue/test-utils'
import {it,expect,vi} from 'vitest'
import Index from './ProfitDashboard.vue'
vi.mock('@inertiajs/vue3',()=>({Head:{template:'<div/>'},Link:{props:['href'],template:'<a :href="href"><slot/></a>'},router:{get:vi.fn()}}))
vi.mock('../../Layouts/AuthenticatedLayout.vue',()=>({default:{template:'<div><slot/></div>'}}))
vi.mock('../../Components/DataGrid/GlobalGrid.vue',async()=>({default:(await import('../../Components/DataGrid/testing/GlobalGridHarness')).default}))
it('pilot renders exact aggregate rows with original scope links and null margin',()=>{
 const row={label:'EXACT-SKU',confirmed_order_count:2,revenue_usd:'100.00',cost_usd:'110.00',profit_usd:'-10.00',margin:null,drilldown_url:'/accounting/order-costs?product=EXACT-SKU&profit_status=confirmed&fx_status=aggregate_ready'}
 const wrapper=mount(Index,{props:{orderRegistryPilotEnabled:true,filters:{},kpis:{confirmed_revenue:'100.00',confirmed_cost:'110.00',confirmed_profit:'-10.00',margin:null,confirmed_loss_orders:1,profit_completeness_percent:100},data_health:{eligible_operational_orders:2,confirmed_profit_orders:2,incomplete_orders:0,fx_pending_orders:0},trend:[],tables:{country:[],product:[row],source:[]},allocation_rule:'Existing confirmed allocation'}})
 const grids=wrapper.findAll('[data-testid="grid-harness"]')
 expect(grids).toHaveLength(3)
 expect(grids[0].text()).not.toContain('EXACT-SKU')
 expect(grids[1].get('a[href="'+row.drilldown_url+'"]').text()).toBe('EXACT-SKU')
 expect(grids[1].text()).toContain('-10')
 expect(grids[1].text()).toContain('—')
 expect(grids[2].text()).not.toContain('EXACT-SKU')
 wrapper.unmount()
})
