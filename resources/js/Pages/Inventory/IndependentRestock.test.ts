import { mount, flushPromises } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import axios from 'axios'
import Workspace from './IndependentRestock.vue'
vi.mock('axios', () => ({ default: { get: vi.fn(), post: vi.fn(), put: vi.fn(), isAxiosError: () => false } }))
vi.mock('@inertiajs/vue3', () => ({ Head: { template: '<div />' }, Link: { template: '<a><slot /></a>' }, router: { visit: vi.fn() } }))
vi.mock('../../Layouts/AuthenticatedLayout.vue', () => ({ default: { template: '<div><slot /></div>' } }))
vi.mock('../../Components/DataGrid/GlobalGrid.vue', () => ({ default: { props:['rows'], template: '<div data-testid="restock-grid"><span v-for="r in rows" :key="r.id" class="grid-qty">{{r.qty}}</span></div>' } }))
vi.mock('../../Components/DataGrid/GlobalGridCell.vue', () => ({ default: { template: '<span />' } }))
describe('independent restock workspace', () => {
 it('searches canonical products and generates partial cartons', async () => {
  vi.mocked(axios.get).mockResolvedValueOnce({data:[{id:7,sku:'SKU-7',name:'商品'}]})
  const w=mount(Workspace,{props:{orders:{data:[],links:[]},detail:null,warehouses:[{id:1,name:'测试仓'}],canOperate:true}})
  await w.findAll('button').find(b=>b.text()==='新建备货单')!.trigger('click')
  await w.find('.search input').setValue('SKU')
  await w.findAll('button').find(b=>b.text()==='搜索')!.trigger('click'); await flushPromises()
  await w.find('.results button').trigger('click')
  const inputs=w.findAll('tbody input'); await inputs[0]!.setValue('13'); await inputs[1]!.setValue('12')
  await w.findAll('button').find(b=>b.text()==='按每箱数量自动生成')!.trigger('click')
  expect(w.text()).toContain('箱明细（2 箱）')
  expect(w.findAll('.grid-qty').map(i=>i.text())).toEqual(['12','1'])
 })
})
