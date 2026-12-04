import {mount,flushPromises} from '@vue/test-utils'
import {describe,it,expect,vi} from 'vitest'
import axios from 'axios'
import Restock from './Restock.vue'
vi.mock('@inertiajs/vue3',()=>({Head:{template:'<div />'}}))
vi.mock('../../Layouts/AuthenticatedLayout.vue',()=>({default:{template:'<main><slot /></main>'}}))
vi.mock('axios',()=>({default:{post:vi.fn(),isAxiosError:vi.fn(()=>false)}}))
const record={id:'12345678-0000-4000-8000-000000000000',row:2,ship:'2026-11-20',country:'美国',warehouse:'MOREPLUS',site:'B站',department:'007',boxes:1,qty:10,channelRaw:'快递',tracking:'IB001',arrived:'2026-11-25',remark:'原表备注',items:[{row:2,name:'A',qty:10,boxes:1}],canClose:true,warehouseEvidence:[{kind:'provider_match',provider:'ShipOut',reference:'IB001',status:'完结',putStatus:'全部上架',received:10,putaway:10,damaged:0,checkedAt:'2026-12-04 01:00:00 UTC',basis:'真实 API',items:[{sku:'A',expected:10,received:10,standard:10,damaged:0}]}]}
const button=(w:ReturnType<typeof mount>,name:string)=>{const b=w.findAll('button').find(b=>b.text().trim()===name);if(!b)throw Error('missing '+name);return b}
describe('V4.1 evidence and manual closure',()=>{
 it('keeps 11 express nodes and differentiates shelved and manually closed',async()=>{
  const w=mount(Restock,{props:{importedBatches:[record],canImport:true}})
  expect(w.find('tbody').text()).toContain('已上架')
  await button(w,'SCM-12345678').trigger('click')
  expect(w.findAll('.steps button')).toHaveLength(11)
  const close=w.findAll('button').filter(b=>b.text().trim()==='确认备货完成').at(-1)!
  await close.trigger('click')
  expect(w.get('.dialog').text()).toContain('不更新库存')
  expect(w.get('.dialog button.primary').attributes('disabled')).toBeDefined()
  await w.get('.dialog input[type=checkbox]').setValue(true)
  vi.mocked(axios.post).mockResolvedValueOnce({data:{records:[{...record,canClose:false,manualEvents:{closed:{date:'2026-12-04',actor:'UAT',source:'人工确认',note:'已校对'}}}]}})
  await w.get('.dialog button.primary').trigger('click');await flushPromises()
  expect(axios.post).toHaveBeenCalledWith('/logistics/restock/'+record.id+'/milestone',expect.objectContaining({node:'closed',acknowledged:true}),expect.anything())
  expect(w.text()).toContain('已核对结案')
  await button(w,'‹ 返回备货列表').trigger('click')
  await w.findAll('.tabs button').find(b=>b.text().startsWith('已完成'))!.trigger('click')
  expect(w.find('tbody').text()).toContain('SCM-12345678')
  w.unmount()
 })
 it('does not show an actionable close when warehouse proof has a difference',async()=>{
  const w=mount(Restock,{props:{importedBatches:[{...record,canClose:false,warehouseEvidence:[{...record.warehouseEvidence[0]!,kind:'conflict',putaway:null,received:null,providerReportedReceived:9,warning:'SKU 差异'}]}],canImport:true}})
  await button(w,'SCM-12345678').trigger('click')
  expect(w.text()).toContain('存在差异')
  await w.findAll('.steps button').find(b=>b.text().includes('备货结案'))!.trigger('click')
  expect(button(w,'确认备货完成').attributes('disabled')).toBeDefined()
  expect(w.text()).not.toContain('人工数量核验')
  w.unmount()
 })
})
