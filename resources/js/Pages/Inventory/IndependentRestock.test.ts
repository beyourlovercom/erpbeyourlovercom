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
 it('saves corrected modal values and explicitly edited list parameters', async () => {
  vi.clearAllMocks()
  const original={units_per_carton:24,carton_length_cm:525,carton_width_cm:490,carton_height_cm:332,carton_gross_weight_kg:17.1}
  const converted={...original,carton_length_cm:52.5,carton_width_cm:49,carton_height_cm:33.2}
  vi.mocked(axios.get).mockResolvedValueOnce({data:[{id:7,sku:'SKU-7',name:'商品',units_per_carton:24,reference_parameters:original}]})
  vi.mocked(axios.get).mockResolvedValueOnce({data:{parameters:{...original,sources:{units_per_carton:'approved'}},master:{}}})
  vi.mocked(axios.put).mockResolvedValueOnce({data:{parameters:{...converted,sources:{units_per_carton:'approved'}},master:{}}})
  vi.mocked(axios.post).mockResolvedValueOnce({data:{id:5}})
  const w=mount(Workspace,{props:{orders:{data:[],links:[]},detail:null,warehouses:[{id:1,name:'测试仓'}],canOperate:true},global:{stubs:{Teleport:true}}})
  await w.findAll('button').find(b=>b.text()==='新建备货单')!.trigger('click')
  await w.find('.fields select').setValue('1')
  await w.find('.search input').setValue('SKU')
  await w.findAll('button').find(b=>b.text()==='搜索')!.trigger('click');await flushPromises()
  await w.find('.results button').trigger('click')
  await w.findAll('button').find(b=>b.text()==='参数')!.trigger('click');await flushPromises()
  expect(w.find('.parameter-grid input').attributes('disabled')).toBeUndefined()
  await w.findAll('button').find(b=>b.text().includes('转为 cm'))!.trigger('click')
  await w.findAll('button').find(b=>b.text()==='应用参数')!.trigger('click');await flushPromises()
  expect(axios.put).toHaveBeenCalledWith('/logistics/independent-restock/products/7/parameters',{parameters:{carton_length_cm:52.5,carton_width_cm:49,carton_height_cm:33.2},expected_units_per_carton:24},expect.anything())
  const inputs=w.findAll('tbody input')
  await inputs[0]!.setValue('13');await inputs[1]!.setValue('12');await inputs[2]!.setValue('FACT-123')
  await w.findAll('button').find(b=>b.text()==='保存草稿')!.trigger('click');await flushPromises()
  expect(axios.post).toHaveBeenCalledWith('/logistics/independent-restock',expect.objectContaining({lines:[expect.objectContaining({units_per_carton:12,code:'FACT-123',parameter_edits:{units_per_carton:12,code:'FACT-123'}})]}),expect.anything())
  w.unmount()
 })

})
