import {mount,flushPromises} from '@vue/test-utils'
import {describe,it,expect,vi} from 'vitest'
import axios from 'axios'
import Documents from './MorePlusRestockDocuments.vue'
vi.mock('axios',()=>({default:{get:vi.fn(),post:vi.fn(),isAxiosError:()=>false}}))
const base='/logistics/independent-restock/9/moreplus-inbound'
const props={orderId:9,canOperate:true}
const unbound={bound:false,create_enabled:false,carton_read_enabled:true,preview_jobs_enabled:false,blue:null}
const bound={...unbound,bound:true,inbound_no:'IB-TEST-1',preview_jobs_enabled:true,blue:'succeeded'}
describe('MorePlus restock documents',()=>{
 it('permits binding only after explicit review of existing inbound',async()=>{
  vi.resetAllMocks()
  vi.mocked(axios.get).mockResolvedValueOnce({data:unbound}).mockResolvedValue({data:bound})
  vi.mocked(axios.post).mockResolvedValueOnce({data:{snapshot_hash:'h1',payload_hash:'h2',carton_read_enabled:true,existing:[{inbound_no:'IB-TEST-1'}],sku_rows:[{sku:'TEST-A',qty:5,status:'catalog_active'}]}}).mockResolvedValueOnce({data:bound})
  const w=mount(Documents,{props});await flushPromises()
  await w.findAll('button').find(b=>b.text()==='核对 SKU 与已有入库单')!.trigger('click');await flushPromises()
  const b=()=>w.findAll('button').find(b=>b.text()==='核对官方 PDF 并关联')!
  expect(w.text()).toContain('目录存在，仓库审核待核实')
  expect(b().attributes('disabled')).toBeDefined()
  await w.find('input[type="checkbox"]').setValue(true)
  expect(b().attributes('disabled')).toBeUndefined()
  await b().trigger('click');await flushPromises()
  expect(axios.post).toHaveBeenLastCalledWith(base+'/bind',{snapshot_hash:'h1',payload_hash:'h2',acknowledged:true},expect.anything())
  expect(w.text()).toContain('未创建仓库入库')
  w.unmount()
 })
 it('never exposes new create or binding for absent inbound',async()=>{
  vi.resetAllMocks()
  vi.mocked(axios.get).mockResolvedValue({data:unbound})
  vi.mocked(axios.post).mockResolvedValue({data:{snapshot_hash:'h1',payload_hash:'h2',carton_read_enabled:true,existing:[],sku_rows:[]}})
  const w=mount(Documents,{props});await flushPromises()
  await w.findAll('button').find(b=>b.text()==='核对 SKU 与已有入库单')!.trigger('click');await flushPromises()
  expect(w.text()).toContain('新入库创建未启用')
  expect(w.find('input[type="checkbox"]').exists()).toBe(false)
  expect(w.findAll('button').find(b=>b.text()==='完整测试 ZIP')!.attributes('disabled')).toBeDefined()
  expect(axios.post).toHaveBeenCalledTimes(1);w.unmount()
 })
 it('does not expose operator actions to read-only employees',async()=>{
  vi.resetAllMocks();vi.mocked(axios.get).mockResolvedValue({data:bound})
  const w=mount(Documents,{props:{...props,canOperate:false}});await flushPromises()
  expect(w.text()).toContain('IB-TEST-1');expect(w.findAll('button')).toHaveLength(0)
  expect(axios.post).not.toHaveBeenCalled();w.unmount()
 })
})
