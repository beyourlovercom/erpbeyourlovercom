import {mount} from '@vue/test-utils'
import {it,expect,vi} from 'vitest'
import Index from './FactoryParameterTasks.vue'
vi.mock('@inertiajs/vue3',()=>({Head:{template:'<div/>'}}))
vi.mock('../../Layouts/AuthenticatedLayout.vue',()=>({default:{template:'<div><slot/></div>'}}))
vi.mock('../../Components/DataGrid/GlobalGrid.vue',async()=>({default:(await import('../../Components/DataGrid/testing/GlobalGridHarness')).default}))
it.each([true,false])('factory task search and required filter preserve assigned links (%s)',async(orderRegistryPilotEnabled)=>{
 const wrapper=mount(Index,{props:{orderRegistryPilotEnabled,tasks:[{product_id:1,sku:'A',name:'Assigned A',status:'必填',latest_status:null,required:true},{product_id:2,sku:'B',name:'Assigned B',status:'已填',latest_status:'approved',required:false}]}})
 expect(wrapper.find('a[href="/products/factory-parameters/1"]').exists()).toBe(true)
 expect(wrapper.find('a[href="/products/factory-parameters/2"]').exists()).toBe(true)
 await wrapper.findAll('button').find(b=>b.text().startsWith('必填'))!.trigger('click')
 expect(wrapper.find('a[href="/products/factory-parameters/2"]').exists()).toBe(false)
 await wrapper.get('input[type="search"]').setValue('not present')
 expect(wrapper.find('a[href="/products/factory-parameters/1"]').exists()).toBe(false)
 wrapper.unmount()
})
