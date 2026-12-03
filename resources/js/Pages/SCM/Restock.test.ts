import {mount} from '@vue/test-utils'
import {describe,it,expect,vi} from 'vitest'
import Restock from './Restock.vue'
vi.mock('@inertiajs/vue3',()=>({Head:{template:'<div />'}}))
vi.mock('../../Layouts/AuthenticatedLayout.vue',()=>({default:{template:'<main><slot /></main>'}}))
const button=(w:ReturnType<typeof mount>,name:string)=>{const b=w.findAll('button').find(b=>b.text().trim()===name);if(!b)throw new Error('missing '+name);return b}
describe('P1 SCM page preview',()=>{
 it('shares the workflow on four views and preserves inferred dates',async()=>{
  const w=mount(Restock)
  expect(w.text()).toContain('备货物流')
  await button(w,'DEMO-SEA-001').trigger('click')
  expect(w.findAll('.steps button')).toHaveLength(12)
  await w.findAll('.steps button').find(b=>b.text().includes('清关完成'))!.trigger('click')
  await button(w,'模拟记录节点').trigger('click')
  await button(w,'确认模拟记录').trigger('click')
  const predecessor=w.findAll('.steps button').find(b=>b.text().includes('目的港到港'))!
  expect(predecessor.classes()).toContain('inferred')
  await predecessor.trigger('click')
  expect(w.find('.nodeinfo').text()).toContain('实际日期：未记录')
  await button(w,'采购 · 备货').trigger('click')
  expect(w.text()).toContain('缺货提醒与备货计划')
  await button(w,'库存 · 产品库存').trigger('click')
  expect(w.text()).toContain('SKU 在途查询')
  await button(w,'算账 · 头程成本').trigger('click')
  expect(w.text()).toContain('运输路线与批次')
  w.unmount()
 })
 it('new version applies only to new simulated batches',async()=>{
  const w=mount(Restock)
  await button(w,'流程模板设置').trigger('click')
  await w.find('input[placeholder="新节点名称"]').setValue('海关查验')
  await button(w,'添加').trigger('click')
  await button(w,'保存新模板（本次演示）').trigger('click')
  await button(w,'DEMO-SEA-001').trigger('click')
  expect(w.findAll('.steps button')).toHaveLength(12)
  await button(w,'‹ 返回备货列表').trigger('click')
  await button(w,'新增模拟批次（海运模板）').trigger('click')
  expect(w.findAll('.steps button')).toHaveLength(13)
  expect(w.text()).toContain('模板 V2')
  w.unmount()
 })
})
