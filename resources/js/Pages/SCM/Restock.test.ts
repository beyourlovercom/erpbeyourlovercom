import {mount} from '@vue/test-utils'
import {describe,it,expect,vi} from 'vitest'
import Restock from './Restock.vue'
vi.mock('@inertiajs/vue3',()=>({Head:{template:'<div />'}}))
vi.mock('../../Layouts/AuthenticatedLayout.vue',()=>({default:{template:'<main><slot /></main>'}}))
const record={id:'12345678-0000-4000-8000-000000000000',row:2,ship:'2026-11-20',country:'美国',warehouse:'MOREPLUS',site:'B站',department:'007',boxes:1,qty:10,channelRaw:'海运',tracking:'TRACK-TEST-001',arrived:'2026-11-25',remark:'原表备注',items:[{row:2,name:'产品 A',qty:10,boxes:1}]}
describe('SCM V4.1 approved real-only workspace',()=>{
 it('shows only real records and retains all original channel-specific steps',async()=>{
  const w=mount(Restock,{props:{importedBatches:[record],canImport:true}})
  expect(w.text()).toContain('备货跟踪')
  for(const name of ['模拟演示','隔离 Dev','流程模板设置','上架规则','采购 · 备货','路径与成本'])expect(w.text()).not.toContain(name)
  await w.findAll('button').find(b=>b.text()==='SCM-12345678')!.trigger('click')
  expect(w.findAll('.steps button')).toHaveLength(12)
  expect(w.text()).toContain('蓝标箱唛')
  await w.findAll('.steps button').find(b=>b.text().includes('仓库收货'))!.trigger('click')
  expect(w.findAll('button').find(b=>b.text()==='由仓库 API 核验')!.attributes('disabled')).toBeDefined()
  w.unmount()
 })
 it('does not create demo batches when no workbook exists',()=>{
  const w=mount(Restock)
  expect(w.text()).toContain('暂无匹配记录')
  expect(w.text()).not.toContain('DEMO-')
  w.unmount()
 })
})
