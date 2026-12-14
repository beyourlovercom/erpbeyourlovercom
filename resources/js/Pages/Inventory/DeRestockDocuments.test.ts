import {mount,flushPromises} from '@vue/test-utils'
import {describe,it,expect,vi,beforeEach} from 'vitest'
import axios from 'axios'
import Documents from './DeRestockDocuments.vue'
vi.mock('axios',()=>({default:{get:vi.fn(),post:vi.fn(),isAxiosError:()=>false}}))
const base='/logistics/independent-restock/9/de-inbound'
const props={orderId:9,canOperate:true}
const unbound={bound:false,create_enabled:false,documents_enabled:true,preview_jobs_enabled:false,blue:null}
const bound={...unbound,bound:true,inbound_no:'IB-TEST-1',preview_jobs_enabled:true,blue:'succeeded'}
const ready={snapshot_hash:'h1',payload_hash:'h2',documents_enabled:true,reference:'TEST-DE-1',existing:[],sku_rows:[{sku:'TEST-A',qty:5,status:'approved'}]}
const button=(w:ReturnType<typeof mount>,name:string)=>w.findAll('button').find(b=>b.text()===name)!
async function check(w:ReturnType<typeof mount>){await button(w,'核对 SKU 与已有入库单').trigger('click');await flushPromises()}
beforeEach(()=>vi.resetAllMocks())
describe('DE restock documents',()=>{
 it('binds only after explicit review of exact existing inbound',async()=>{
  vi.mocked(axios.get).mockResolvedValueOnce({data:unbound}).mockResolvedValue({data:bound})
  vi.mocked(axios.post).mockResolvedValueOnce({data:{...ready,existing:[{inbound_no:'IB-TEST-1'}]}}).mockResolvedValueOnce({data:bound})
  const w=mount(Documents,{props});await flushPromises();await check(w)
  expect(button(w,'核对官方 PDF 并关联').attributes('disabled')).toBeDefined()
  await w.find('input[type="checkbox"]').setValue(true)
  expect(button(w,'核对官方 PDF 并关联').attributes('disabled')).toBeUndefined()
  await button(w,'核对官方 PDF 并关联').trigger('click');await flushPromises()
  expect(axios.post).toHaveBeenLastCalledWith(base+'/bind',{snapshot_hash:'h1',payload_hash:'h2',acknowledged:true},expect.anything())
  expect(w.text()).toContain('未创建仓库入库');w.unmount()
 })
 it('keeps new writes and incomplete ZIP disabled by default',async()=>{
  vi.mocked(axios.get).mockResolvedValue({data:unbound});vi.mocked(axios.post).mockResolvedValue({data:ready})
  const w=mount(Documents,{props});await flushPromises();await check(w)
  expect(w.text()).toContain('新入库创建未启用')
  expect(button(w,'确认创建入库一次')).toBeUndefined()
  expect(button(w,'完整测试 ZIP').attributes('disabled')).toBeDefined()
  expect(button(w,'下载官方 SKU 标签（已按数量展开）').attributes('disabled')).toBeDefined()
  expect(axios.post).toHaveBeenCalledTimes(1);w.unmount()
 })
 it('requires exact reference, loose carton mode and acknowledgement for authorized submission',async()=>{
  vi.mocked(axios.get).mockResolvedValue({data:{...unbound,create_enabled:true}})
  vi.mocked(axios.post).mockResolvedValueOnce({data:{...ready,create_enabled:true}}).mockResolvedValueOnce({data:{state:'acknowledged'}})
  const w=mount(Documents,{props});await flushPromises();await check(w)
  expect(button(w,'确认创建入库一次').attributes('disabled')).toBeDefined()
  await w.find('input:not([type])').setValue('TEST-DE-1')
  const checks=w.findAll('input[type="checkbox"]')
  await checks[0].setValue(true);expect(button(w,'确认创建入库一次').attributes('disabled')).toBeDefined()
  await checks[1].setValue(true);expect(button(w,'确认创建入库一次').attributes('disabled')).toBeUndefined()
  await button(w,'确认创建入库一次').trigger('click');await flushPromises()
  expect(axios.post).toHaveBeenLastCalledWith(base+'/submit',{snapshot_hash:'h1',payload_hash:'h2',confirmation:'TEST-DE-1',acknowledged:true,loose_cartons:true},expect.anything())
  expect(button(w,'确认创建入库一次')).toBeUndefined();w.unmount()
 })
 it('prevents uncertain or case-conflicting records from being resubmitted',async()=>{
  vi.mocked(axios.get).mockResolvedValue({data:{...unbound,create_enabled:true}})
  vi.mocked(axios.post).mockResolvedValue({data:{...ready,create_enabled:true,inbound_claim:'uncertain',sku_rows:[{sku:'TEST-A',qty:5,status:'case_conflict'}]}})
  const w=mount(Documents,{props});await flushPromises();await check(w)
  expect(w.text()).toContain('大小写冲突');expect(w.text()).toContain('不得重发')
  expect(button(w,'确认创建入库一次')).toBeUndefined();expect(button(w,'补齐注册资料')).toBeUndefined();w.unmount()
 })
 it('registers missing profile fields only, preserving exact SKU and ERP values',async()=>{
  vi.mocked(axios.get).mockResolvedValue({data:{...unbound,create_enabled:true}})
  vi.mocked(axios.post).mockResolvedValueOnce({data:{...ready,payload_hash:null,create_enabled:true,sku_rows:[{sku:'TEST-A',qty:5,status:'missing',registration_defaults:{sku:'TEST-A',weight:'0.673',dangerousCargo:null},registration_defaults_hash:'d1',registration_missing:['dangerousCargo']}]}}).mockResolvedValueOnce({data:{state:'acknowledged'}})
  const w=mount(Documents,{props});await flushPromises();await check(w)
  await button(w,'补齐注册资料').trigger('click')
  expect(w.text()).toContain('0.673');expect(button(w,'确认注册一次').attributes('disabled')).toBeDefined()
  await w.find('select').setValue('2');await w.find('input:not([type])').setValue('TEST-A')
  await w.find('input[type="checkbox"]').setValue(true)
  await button(w,'确认注册一次').trigger('click');await flushPromises()
  expect(axios.post).toHaveBeenLastCalledWith(base+'/sku-register',{snapshot_hash:'h1',defaults_hash:'d1',sku:'TEST-A',confirmation:'TEST-A',profile:{dangerousCargo:2},acknowledged:true},expect.anything())
  w.unmount()
 })
 it('does not expose operator actions to read-only employees',async()=>{
  vi.mocked(axios.get).mockResolvedValue({data:bound})
  const w=mount(Documents,{props:{...props,canOperate:false}});await flushPromises()
  expect(w.text()).toContain('IB-TEST-1');expect(w.findAll('button')).toHaveLength(0)
  expect(axios.post).not.toHaveBeenCalled();w.unmount()
 })
})
