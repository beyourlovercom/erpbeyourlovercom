import {mount,flushPromises} from '@vue/test-utils'
import {describe,it,expect,vi} from 'vitest'
import axios from 'axios'
import Restock from './Restock.vue'
vi.mock('@inertiajs/vue3',()=>({Head:{template:'<div />'}}))
vi.mock('../../Layouts/AuthenticatedLayout.vue',()=>({default:{template:'<main><slot /></main>'}}))
vi.mock('axios',()=>({default:{post:vi.fn(),isAxiosError:vi.fn(()=>false)}}))
const record={id:'12345678-0000-4000-8000-000000000000',row:2,ship:'2026-11-20',country:'美国',warehouse:'MOREPLUS',site:'B站',department:'007',boxes:1,qty:10,channelRaw:'海运',tracking:'IB001',arrived:'',remark:'原始物流备注',items:[{row:2,name:'产品A',qty:10,boxes:1}],activityLog:[]}
describe('SCM transport notes and activity',()=>{
 it('appends a saved note and displays it with actor and Beijing time in both locations',async()=>{
  const w=mount(Restock,{props:{importedBatches:[record],canImport:true}})
  await w.findAll('button').find(b=>b.text()==='SCM-12345678')!.trigger('click')
  expect(w.get('.scm-audit').text()).toContain('操作记录')
  await w.findAll('button').find(b=>b.text().includes('添加运输备注'))!.trigger('click')
  expect(w.get('.note-save button').attributes('disabled')).toBeDefined()
  await w.get('textarea').setValue('要求加钱送货')
  vi.mocked(axios.post).mockResolvedValueOnce({data:{record:{...record,activityLog:[{id:'activity-1',action:'添加运输备注',actor:'Liang',note:'要求加钱送货',createdAt:'2026-12-04T03:00:00Z'}]}}})
  await w.get('.note-save button').trigger('click');await flushPromises()
  expect(axios.post).toHaveBeenCalledWith('/logistics/restock/'+record.id+'/note',{note:'要求加钱送货'},expect.anything())
  expect(w.get('.transport-latest').text()).toContain('要求加钱送货')
  expect(w.get('.scm-audit').text()).toContain('Liang · 2026-12-04 11:00:00')
  expect(w.text()).toContain('原始物流备注')
  w.unmount()
 })
 it('shows no note write actions to read-only users',async()=>{
  const w=mount(Restock,{props:{importedBatches:[record],canImport:false}})
  await w.findAll('button').find(b=>b.text()==='SCM-12345678')!.trigger('click')
  expect(w.text()).not.toContain('添加运输备注')
  w.unmount()
 })
})
