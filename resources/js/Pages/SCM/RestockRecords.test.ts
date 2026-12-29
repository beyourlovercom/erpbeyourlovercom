import { mount } from '@vue/test-utils'
import { expect, it, vi } from 'vitest'
import RestockRecords from './RestockRecords.vue'
vi.mock('@inertiajs/vue3', async () => {
  const {reactive}=await import('vue')
  return {Head:{template:'<span/>'},Link:{template:'<a><slot/></a>'},router:{get:vi.fn()},useForm:(initial:Record<string,unknown>)=>reactive({...initial,errors:{},processing:false,reset:vi.fn(),clearErrors:vi.fn(),transform:vi.fn(),post:vi.fn(),patch:vi.fn()})}
})
vi.mock('../../Layouts/AuthenticatedLayout.vue',()=>({default:{template:'<main><slot/></main>'}}))
const labels={ordered:'已下单',communicating:'沟通中',production:'正生产',received:'已入库',cancelled:'已取消'}
const colors=['red','blue','amber','green','gray']
it('uses five distinct colors in table, filter, and edit control, including cancelled',async()=>{
  const records=Object.keys(labels).map((progress,i)=>({id:i+1,department:'007',ordered_on:'2026-12-29',sku:'TEST',product_id:null,material_version_id:null,product_name:'Synthetic',material_number:'M1',monthly_average:null,order_quantity:1,remark:null,business_received_on:null,progress,revision:1}))
  const w=mount(RestockRecords,{props:{records:{data:records,total:5,current_page:1,last_page:1,prev_page_url:null,next_page_url:null},filters:{department:'',progress:'',search:''},departments:['007','b2b'],progressLabels:labels,canEdit:true,today:'2026-12-29'}})
  expect(w.findAll('.tag').map(t=>colors.find(c=>t.classes().includes(c)))).toEqual(colors)
  const filter=w.get('select[aria-label="备货进度"]')
  expect(filter.findAll('option').slice(1).map(o=>o.attributes('value'))).toEqual(Object.keys(labels))
  await filter.setValue('cancelled')
  expect(filter.classes()).toContain('gray')
  await w.findAll('button').find(b=>b.text()==='编辑')!.trigger('click')
  const edit=w.get('.editor select[aria-label="备货进度"]')
  expect(edit.classes()).toContain('red')
  expect(edit.findAll('option').map(o=>colors.find(c=>o.classes().includes(c)))).toEqual(colors)
  for(const [i,progress] of Object.keys(labels).entries()){await edit.setValue(progress);expect(edit.classes()).toContain(colors[i])}
  expect(edit.findAll('option').at(-1)?.text()).toContain('已取消')
  w.unmount()
})

