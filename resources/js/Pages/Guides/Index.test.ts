import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import Index from './Index.vue'
vi.mock('@inertiajs/vue3', () => ({ Head:{template:'<span />'}, Link:{props:['href'],template:'<a :href="href"><slot /></a>'} }))
vi.mock('../../Layouts/AuthenticatedLayout.vue', () => ({ default:{template:'<div><slot /></div>'} }))
describe('Guides index', () => {
  it('renders frozen knowledge-base sections and management action', () => {
    const wrapper=mount(Index,{props:{title:'全部教程',contentType:null,canManage:true,guides:[{id:1,slug:'shipping',content_type:'manual',title:'Shipping SOP',summary:'How to ship',status:'draft',published_at:null,updated_at:null}]}})
    for(const href of ['/guides','/guides/videos','/guides/manuals','/settings/changelog','/guides/create','/guides/shipping']) expect(wrapper.find(`a[href="${href}"]`).exists()).toBe(true)
    expect(wrapper.text()).toContain('Shipping SOP'); expect(wrapper.text()).toContain('草稿')
  })
  it('filters by category and full text without dropping unclassified articles', async () => {
    const guides = [
      {id:1,slug:'independent-restock-v1-v2',content_type:'manual',title:'备货手册',summary:'库存操作',markdown_body:'差异确认与缺货结转',status:'published',published_at:null,updated_at:null},
      {id:2,slug:'shipping',content_type:'manual',title:'发货手册',summary:'物流操作',markdown_body:'上传单号',status:'published',published_at:null,updated_at:null},
    ]
    const wrapper = mount(Index,{props:{title:'操作手册',contentType:'manual',canManage:false,guides}})
    const results = () => wrapper.find('.guide-results')
    expect(results().text()).toContain('发货手册')
    const category = wrapper.findAll('button.guide-category').find(button=>button.text().includes('库存与备货'))
    expect(category).toBeDefined()
    await category!.trigger('click')
    expect(results().text()).not.toContain('发货手册')
    await wrapper.find('#guide-search').setValue('上传单号')
    expect(results().text()).toContain('发货手册')
    expect(results().text()).not.toContain('备货手册')
    await wrapper.find('#guide-search').setValue('不存在的关键词')
    expect(results().text()).toContain('没有找到匹配教程')
    await wrapper.find('#guide-search').setValue('')
    expect(results().text()).toContain('备货手册')
    expect(results().text()).toContain('发货手册')
    expect(wrapper.find('a[href="/guides/create"]').exists()).toBe(false)
  })
})
