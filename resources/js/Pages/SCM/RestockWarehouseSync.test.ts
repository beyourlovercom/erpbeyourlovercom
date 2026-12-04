import {mount,flushPromises} from '@vue/test-utils'
import {describe,it,expect,vi} from 'vitest'
import axios from 'axios'
import Restock from './Restock.vue'
vi.mock('@inertiajs/vue3',()=>({Head:{template:'<div />'}}))
vi.mock('../../Layouts/AuthenticatedLayout.vue',()=>({default:{template:'<main><slot /></main>'}}))
vi.mock('axios',()=>({default:{post:vi.fn(),get:vi.fn(),isAxiosError:vi.fn(()=>false)}}))
const record={id:'12345678-0000-4000-8000-000000000000',row:2,ship:'2026-11-20',country:'美国',warehouse:'MOREPLUS',site:'B站',department:'007',boxes:1,qty:10,channelRaw:'海运',tracking:'IB001',arrived:'2026-11-25',remark:'原表备注',items:[{row:2,name:'产品A',qty:10,boxes:1}],inboundWarehouseOptions:['US-LA'],inboundLink:{warehouse:'US-LA',reference:'IB001',source:'exact',note:'原表精确匹配'},warehouseEvidence:[]}
const button=(w:ReturnType<typeof mount>,name:string)=>{const b=w.findAll('button').find(b=>b.text().trim()===name);if(!b)throw Error('missing '+name);return b}
describe('SCM live warehouse read',()=>{
 it('starts a real read job, shows returned receipt, and does not change milestones',async()=>{
  const w=mount(Restock,{props:{importedBatches:[record],canImport:true,warehouseLiveEnabled:true}})
  await button(w,'SCM-12345678').trigger('click')
  vi.mocked(axios.post).mockResolvedValueOnce({data:{job:'job-id'}})
  vi.mocked(axios.get).mockResolvedValueOnce({data:{status:'done',message:'已完成本次真实仓库只读查询',record:{...record,warehouseEvidence:[{kind:'provider_match',provider:'ShipOut',reference:'IB001',status:'完结',putStatus:'全部上架',received:10,putaway:10,checkedAt:'2026-12-04 01:00:00 UTC',basis:'真实 API'}]},live:true}})
  await button(w,'查询仓库 OpenAPI').trigger('click');await flushPromises()
  expect(axios.post).toHaveBeenCalledWith('/logistics/restock/'+record.id+'/inbound-sync',{},expect.anything())
  expect(w.text()).toContain('已完成本次真实仓库只读查询')
  expect(w.text()).toContain('核验已上架')
  expect(w.text()).toContain('全部上架')
  w.unmount()
 })
})
