import {mount,flushPromises} from '@vue/test-utils'
import {describe,it,expect,vi} from 'vitest'
import axios from 'axios'
import Documents from './CanadaRestockDocuments.vue'
vi.mock('axios',()=>({default:{get:vi.fn(),post:vi.fn(),isAxiosError:()=>false}}))
const base='/logistics/independent-restock/5/ca-inbound'
const props={orderId:5,canOperate:true,transportMode:'sea'}
const state={inbound:{status:'verified',consignment_no:'IC-TEST',label_ready:true},blue:{status:'succeeded',progress_percent:100}}
describe('CA documents',()=>{
 it('requires explicit inbound review before submit',async()=>{
  vi.resetAllMocks()
  vi.mocked(axios.get).mockResolvedValueOnce({data:{inbound:{status:'not_created',label_ready:false}}}).mockResolvedValue({data:state})
  vi.mocked(axios.post).mockResolvedValueOnce({data:{snapshot_hash:'a',payload_hash:'b',payload:{ref_no:'R',total_weight:5,total_volume:0.1,transport_type:'S',iconsignment_sku:[{box_no:'1',sku_code:'CA-A',plan_qty:4}]}}}).mockResolvedValue({data:state})
  const w=mount(Documents,{props,attachTo:document.body});await flushPromises()
  await w.findAll('button').find(b=>b.text()==='核对入库资料')!.trigger('click');await flushPromises()
  expect(w.text()).toContain('4 件')
  const button=()=>w.findAll('button').find(b=>b.text()==='确认提交 / 关联入库')!
  expect(button().attributes('disabled')).toBeDefined()
  await w.find('input[type="checkbox"]').setValue(true);await flushPromises()
  expect(button().attributes('disabled')).toBeUndefined()
  await button().trigger('click');await flushPromises()
  expect(axios.post).toHaveBeenLastCalledWith(base+'/submit',expect.objectContaining({snapshot_hash:'a',payload_hash:'b',acknowledged:true}),expect.anything())
  expect(w.text()).toContain('下载完整备货 ZIP');w.unmount()
 })
 it('requires explicit product data confirmation before independent SKU registration',async()=>{
  vi.resetAllMocks()
  vi.mocked(axios.get).mockResolvedValue({data:{inbound:{status:'not_created',label_ready:false,sku_registration_enabled:true}}})
  const sku={sku:'ERP-102',product_id:102,status:'missing',defaults:{sku_name:'ERP 102',weight:673,length:25,width:18,height:10,include_battery:'N'}}
  vi.mocked(axios.post).mockResolvedValueOnce({data:{snapshot_hash:'h',sku_catalog:[sku]}}).mockResolvedValueOnce({data:{snapshot_hash:'h',sku_catalog:[{...sku,status:'ready'}]}})
  const w=mount(Documents,{props});await flushPromises()
  await w.findAll('button').find(b=>b.text()==='单独核对 / 注册 ERP SKU')!.trigger('click');await flushPromises()
  expect(w.text()).toContain('ERP-102 · 新商品注册资料')
  const button=()=>w.findAll('button').find(b=>b.text().includes('确认核对 / 注册新 SKU'))!
  expect(button().attributes('disabled')).toBeDefined()
  expect(w.find('[aria-label="单品包装重量 g"]').exists()).toBe(false)
  expect(w.text()).toContain('单品包装重量 g：673')
  await w.find('fieldset input[type="checkbox"]').setValue(true)
  expect(button().attributes('disabled')).toBeDefined()
  await w.get('[aria-label="包装类型"]').setValue('H')
  await w.get('[aria-label="硬包装外形"]').setValue('RS')
  await w.get('[aria-label="自带物流包装"]').setValue('Y')
  await w.get('[aria-label="包装材质"]').setValue('PA')
  await w.find('fieldset input[type="checkbox"]').setValue(true)
  expect(button().attributes('disabled')).toBeUndefined()
  await button().trigger('click');await flushPromises()
  expect(axios.post).toHaveBeenLastCalledWith(base+'/sku-register',expect.objectContaining({snapshot_hash:'h',sku_profiles:{'ERP-102':{wrapping:'H',appearance:'RS',logistics_package:'Y',package_material:'PA',acknowledged:true}}}),expect.anything())
  expect(w.text()).toContain('ERP-102 · 已存在');w.unmount()
 })
 it('polls pending full package and downloads ZIP without source selection',async()=>{
  vi.resetAllMocks();vi.useFakeTimers()
  const create=vi.fn(()=> 'blob:fixture'), revoke=vi.fn()
  vi.stubGlobal('URL',{createObjectURL:create,revokeObjectURL:revoke})
  const click=vi.spyOn(HTMLAnchorElement.prototype,'click').mockImplementation(()=>{})
  vi.mocked(axios.get).mockResolvedValue({data:state})
  vi.mocked(axios.post).mockResolvedValueOnce({status:202,headers:{'retry-after':'5'},data:new Blob()}).mockResolvedValue({status:200,headers:{'content-type':'application/zip'},data:new Blob(['zip'])})
  const w=mount(Documents,{props});await flushPromises()
  await w.findAll('button').find(b=>b.text()==='下载完整备货 ZIP')!.trigger('click');await flushPromises()
  expect(w.text()).toContain('资料正在自动准备')
  expect(axios.post).toHaveBeenCalledTimes(1)
  await vi.advanceTimersByTimeAsync(5000);await flushPromises()
  expect(axios.post).toHaveBeenCalledTimes(2)
  expect(axios.post).toHaveBeenLastCalledWith(base+'/documents/all',{},expect.objectContaining({responseType:'blob'}))
  expect(click).toHaveBeenCalledOnce();expect(w.text()).toContain('资料已准备并下载')
  w.unmount();await vi.runAllTimersAsync();click.mockRestore();vi.unstubAllGlobals();vi.useRealTimers()
 })
 it('shows all final download rows while unbound and exposes a separate admin test link',async()=>{
  vi.resetAllMocks();vi.mocked(axios.get).mockResolvedValue({data:{inbound:{status:'not_created',label_ready:false}}})
  const w=mount(Documents,{props:{...props,testAvailable:true}});await flushPromises()
  expect(w.find('.download-row').attributes('href')).toBe('/logistics/independent-restock/5/versions/2/download')
  expect(w.findAll('button.download-row')).toHaveLength(3)
  expect(w.findAll('button.download-row').every(b=>b.attributes('disabled')!==undefined)).toBe(true)
  expect(w.find('.full-download').attributes('disabled')).toBeDefined()
  expect(w.find('.ca-review').attributes('open')).toBeUndefined()
  expect(w.find('.test-download a[href$="/test-download/all"]').exists()).toBe(true)
  expect(axios.post).not.toHaveBeenCalled();w.unmount()
 })
 it('read-only employee cannot submit or generate',async()=>{
  vi.resetAllMocks();vi.mocked(axios.get).mockResolvedValue({data:state})
  const w=mount(Documents,{props:{...props,canOperate:false}});await flushPromises()
  expect(w.text()).not.toContain('下载完整备货 ZIP');expect(w.text()).toContain('IC-TEST');expect(axios.post).not.toHaveBeenCalled();w.unmount()
 })
})
