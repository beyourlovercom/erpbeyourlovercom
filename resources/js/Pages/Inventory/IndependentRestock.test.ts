import { mount, flushPromises, DOMWrapper } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import axios from 'axios'
import Workspace from './IndependentRestock.vue'
vi.mock('axios', () => ({ default: { get: vi.fn(), post: vi.fn(), put: vi.fn(), isAxiosError: () => false } }))
vi.mock('@inertiajs/vue3', () => ({ Head: { template: '<div />' }, Link: { template: '<a><slot /></a>' }, router: { visit: vi.fn() } }))
vi.mock('../../Layouts/AuthenticatedLayout.vue', () => ({ default: { template: '<div><slot /></div>' } }))
vi.mock('../../Components/DataGrid/GlobalGrid.vue', () => ({ default: { props:['rows'], template: '<div data-testid="restock-grid"><span v-for="r in rows" :key="r.id" class="grid-qty">{{r.qty}}</span></div>' } }))
vi.mock('../../Components/DataGrid/GlobalGridCell.vue', () => ({ default: { template: '<span />' } }))
describe('independent restock workspace', () => {
 it('puts final download before packing history and collapses AI records without deleting them',async()=>{
  vi.resetAllMocks()
  const plan={reference:'FINAL-TEST',warehouse_id:1,transport_mode:null,lines:[{product_id:7,sku:'SKU-7',requested_qty:10,units_per_carton:10,rounding:'exact' as const,actual_qty:10,code:null}],cartons:[{carton_no:1,lines:[{product_id:7,qty:10}],weight_kg:5,length_cm:20,width_cm:10,height_cm:10}],uncertain_fields:['Historical AI evidence']}
  vi.mocked(axios.get).mockImplementation(async (url)=>({data:String(url).endsWith('/documents')?{inbound:{status:'not_created',label_ready:false}}:{bound:[],candidates:[]}}))
  const w=mount(Workspace,{props:{orders:null,detail:{ca_inbound_available:true,ca_test_download_available:true,order:{id:5,status:'final',current_revision:8,draft_payload:plan},versions:[{version:2,payload:plan,created_at:'2026-12-10',pl_rows:[]}]},warehouses:[{id:1,name:'测试仓'}],canOperate:true}});await flushPromises()
  expect(w.find('.restock-summary').text()).toContain('FINAL-TEST')
  expect(w.find('.summary-metrics').text()).toContain('5.000 kg')
  expect(w.find('.ca-docs').element.compareDocumentPosition(w.find('.pl-section').element)&Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy()
  expect(w.find('.pl-section').attributes('open')).toBeUndefined()
  expect(w.find('.pl-section details').attributes('open')).toBeUndefined()
  expect(w.text()).toContain('Historical AI evidence')
  expect(w.find('.test-download').exists()).toBe(true);w.unmount()
 })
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

 it('requires explicit review acknowledgement before the final write', async () => {
  vi.resetAllMocks()
  const line={product_id:7,sku:'SKU-7',requested_qty:10,units_per_carton:10,rounding:'exact' as const,actual_qty:10,code:null}
  const plan={reference:'REV-TEST',warehouse_id:1,transport_mode:null,lines:[line],cartons:[{carton_no:1,lines:[{product_id:7,qty:10}],weight_kg:null,length_cm:null,width_cm:null,height_cm:null}]}
  const actual={...plan,v2_carton_first:true,cartons:[{...plan.cartons[0]!,lines:[{product_id:7,qty:6}]}]}
  const result={token:'current-review',rows:[{product_id:7,sku:'SKU-7',planned:10,actual:6,delta:-4,shortfall:4,excess:0}],planned:10,actual:6,shortfall:4,excess:0,uncertain_fields:[]}
  vi.mocked(axios.get).mockImplementation(async (url)=>({data:String(url).endsWith('/scm')?{bound:[],candidates:[]}:[]}))
  vi.mocked(axios.post).mockResolvedValue({data:result})
  vi.mocked(axios.put).mockResolvedValue({data:{id:5}})
  const w=mount(Workspace,{attachTo:document.body,props:{orders:null,detail:{order:{id:5,status:'arranged',current_revision:2,draft_payload:actual},versions:[{version:1,payload:plan,created_at:'2026-12-10',pl_rows:[]}]},warehouses:[{id:1,name:'测试仓'}],canOperate:true}})
  await flushPromises()
  await w.findAll('button').find(b=>b.text()==='进入 V2 工厂校对')!.trigger('click')
  await new DOMWrapper(document.body.querySelector('[role="alertdialog"]')!).findAll('button')[1]!.trigger('click');await flushPromises()
  await w.findAll('button').find(b=>b.text()==='自动校对 PI / PL')!.trigger('click');await flushPromises()
  const getModal=()=>new DOMWrapper(document.body.querySelector('[aria-label="PI / PL 差异确认"]')!)
  let modal=getModal()
  expect(modal.text()).toContain('待补 4 件')
  expect(modal.findAll('button')[1]!.attributes('disabled')).toBeDefined()
  expect(axios.put).not.toHaveBeenCalled()
  await modal.findAll('button')[0]!.trigger('click')
  expect(document.body.querySelector('[aria-label="PI / PL 差异确认"]')).toBeNull()
  await w.findAll('button').find(b=>b.text()==='自动校对 PI / PL')!.trigger('click');await flushPromises()
  modal=getModal()
  const ack=modal.findAll('input[type="checkbox"]')[1]!
  await ack.setValue(true);await flushPromises()
  modal=getModal()
  expect(modal.findAll('button')[1]!.attributes('disabled')).toBeUndefined()
  await modal.findAll('button')[1]!.trigger('click');await flushPromises()
  expect(axios.put).toHaveBeenCalledWith('/logistics/independent-restock/5',expect.objectContaining({action:'finalize',revision:2,differences_confirmed:true,reconciliation_token:'current-review'}),expect.anything())
  w.unmount()
 })
 it('automatically reads available carryover for a new warehouse draft', async () => {
  vi.resetAllMocks()
  vi.mocked(axios.get).mockImplementation(async (url)=>({data:String(url).endsWith('/suggestions')?[{product_id:7,sku:'PENDING-7',name:'商品',final_restock_qty:10,carryover_available_qty:10}]:[]}))
  const w=mount(Workspace,{props:{orders:{data:[],links:[]},detail:null,warehouses:[{id:1,name:'测试仓'}],canOperate:true}})
  await w.findAll('button').find(b=>b.text()==='新建备货单')!.trigger('click')
  await w.find('.fields select').setValue('1');await flushPromises()
  expect(w.text()).toContain('PENDING-7')
  expect((w.findAll('tbody input')[0]!.element as HTMLInputElement).value).toBe('10')
  w.unmount()
 })

})
