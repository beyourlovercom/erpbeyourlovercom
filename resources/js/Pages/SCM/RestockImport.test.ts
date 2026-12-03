import {mount,flushPromises} from '@vue/test-utils'
import {describe,it,expect,vi} from 'vitest'
import axios from 'axios'
import Restock from './Restock.vue'
vi.mock('@inertiajs/vue3',()=>({Head:{template:'<div />'}}))
vi.mock('../../Layouts/AuthenticatedLayout.vue',()=>({default:{template:'<main><slot /></main>'}}))
vi.mock('axios',()=>({default:{post:vi.fn(),isAxiosError:vi.fn(()=>false)}}))
const record={id:'12345678-0000-4000-8000-000000000000',row:2,ship:'2026-11-20',country:'美国',warehouse:'MOREPLUS',site:'B站',department:'007',boxes:1,qty:10,channelRaw:'海运',tracking:'TRACK-TEST-001',arrived:'2026-11-25',remark:'原表备注',items:[{row:2,name:'产品 A',qty:10,boxes:1}]}
const button=(w:ReturnType<typeof mount>,name:string)=>{const b=w.findAll('button').find(b=>b.text().trim()===name);if(!b)throw Error('missing '+name);return b}
describe('SCM P2 import UI',()=>{
 it('uploads, previews, applies and displays real records separately from demo',async()=>{
  vi.mocked(axios.post).mockResolvedValueOnce({data:{token:'preview',duplicate:false,plan:[{action:'new',reason:'',id:null,batch:record}]}}).mockResolvedValueOnce({data:{records:[record],result:{count:1,duplicate:false}}})
  const w=mount(Restock,{props:{importedBatches:[],canImport:true}})
  expect(w.text()).not.toContain('DEMO-SEA-001')
  await button(w,'↑ 上传最新运单表').trigger('click')
  const file=w.get('input[type=file]')
  Object.defineProperty(file.element,'files',{value:[new File(['test'],'tracking.xlsx')]})
  await file.trigger('change')
  await button(w,'解析预览').trigger('click');await flushPromises()
  expect(w.text()).toContain('新增 1 批')
  expect(w.text()).not.toContain('SCM-12345678')
  await button(w,'确认导入并保存').trigger('click');await flushPromises()
  expect(w.text()).toContain('成功保存 1 个批次')
  await button(w,'SCM-12345678').trigger('click')
  expect(w.text()).toContain('TRACK-TEST-001')
  expect(w.text()).toContain('原表备注')
  expect(w.text()).toContain('SKU 未映射')
  expect(button(w,'人工数量核验').attributes('disabled')).toBeDefined()
  w.unmount()
 })
 it('read-only users have no upload button; conflicting preview cannot apply',async()=>{
  const readonly=mount(Restock,{props:{importedBatches:[record],canImport:false}})
  expect(readonly.text()).not.toContain('上传最新运单表')
  readonly.unmount()
  vi.mocked(axios.post).mockResolvedValueOnce({data:{token:'conflict',duplicate:false,plan:[{action:'conflict',reason:'运单冲突',id:null,batch:record}]}})
  const w=mount(Restock,{props:{importedBatches:[],canImport:true}})
  await button(w,'↑ 上传最新运单表').trigger('click')
  const file=w.get('input[type=file]')
  Object.defineProperty(file.element,'files',{value:[new File(['test'],'tracking.xlsx')]})
  await file.trigger('change');await button(w,'解析预览').trigger('click');await flushPromises()
  expect(w.text()).toContain('运单冲突')
  expect(button(w,'确认导入并保存').attributes('disabled')).toBeDefined()
  w.unmount()
 })

 it('historical records leave overdue queue and each missing milestone can be confirmed',async()=>{
  const old={...record,ship:'2026-03-01',arrived:'2026-04-08',historicallyCompleted:true,lastActivityOn:'2026-04-08'}
  const w=mount(Restock,{props:{importedBatches:[old],canImport:true}})
  expect(w.text()).toContain('历史推定完成')
  expect(w.text()).toContain('100%')
  await button(w,'待催办').trigger('click')
  expect(w.text()).toContain('暂无匹配记录')
  await button(w,'已完成').trigger('click')
  await button(w,'SCM-12345678').trigger('click')
  expect(w.text()).toContain('无需催办')
  const row=w.findAll('.timeline').find(x=>x.text().includes('清关完成'))!
  await row.get('button').trigger('click')
  expect(w.get('.dialog').text()).toContain('清关完成')
  await w.get('.dialog input[type=checkbox]').setValue(true)
  vi.mocked(axios.post).mockResolvedValueOnce({data:{records:[{...old,historicallyCompleted:false,manualEvents:{customs:{date:'',actor:'UAT',source:'人工确认',note:'',recordedAt:'2026-12-03 12:00:00'}}}]}})
  await w.get('.dialog button.primary').trigger('click');await flushPromises()
  expect(w.findAll('.timeline').find(x=>x.text().includes('清关完成'))!.text()).toContain('已确认')
  expect(w.text()).toContain('确认时间：2026-12-03 12:00:00')
  w.unmount()
 })
})
