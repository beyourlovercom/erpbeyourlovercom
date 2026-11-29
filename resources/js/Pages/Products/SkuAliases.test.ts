import {mount} from '@vue/test-utils'
import {it,expect,vi} from 'vitest'
import Index from './SkuAliases.vue'
const {post,del}=vi.hoisted(()=>({post:vi.fn(),del:vi.fn()}))
vi.mock('@inertiajs/vue3',()=>({Head:{template:'<div/>'},router:{get:vi.fn(),post,delete:del},useForm:(x:object)=>({...x,errors:{},reset:vi.fn(),post,processing:false})}))
vi.mock('../../Layouts/AuthenticatedLayout.vue',()=>({default:{template:'<div><slot/></div>'}}))
vi.mock('../../Components/Products/SkuCombobox.vue',()=>({default:{template:'<input/>'}}))
vi.mock('../../Components/DataGrid/GlobalGrid.vue',async()=>({default:(await import('../../Components/DataGrid/testing/GlobalGridHarness')).default}))
it.each([true,false])('pilot aliases and reconciliation preserve permissions (%s)',async(canOperate)=>{
 const page={current_page:1,last_page:1,per_page:50,total:1,links:[]}
 const wrapper=mount(Index,{props:{orderRegistryPilotEnabled:true,canOperate,aliasFilters:{},reconcileFilters:{status:'open'},aliases:{...page,data:[{id:12,alias_sku:'ALIAS',match_key:'alias',source_type:'manual',product:{id:1,sku:'P1',name:'Product'},created_at:null}]},reconciliations:{...page,data:[{id:21,raw_sku:'UNKNOWN',match_key:'unknown',status:'open',occurrence_count:3,source_counts:{manual:3},last_seen_at:null,resolved_product:null}]}}})
 let grid=wrapper.get('[data-testid="grid-harness"]')
 const remove=grid.findAll('button').find(b=>b.text()==='删除')
 expect(!!remove).toBe(canOperate)
 if(remove){await remove.trigger('click');expect(wrapper.text()).toContain('确认删除此 SKU 别名');await wrapper.findAll('button').find(b=>b.text()==='取消')!.trigger('click')}
 await wrapper.findAll('button').find(b=>b.text().includes('待解析 SKU ('))!.trigger('click')
 grid=wrapper.get('[data-testid="grid-harness"]')
 expect(grid.text()).toContain('UNKNOWN')
 const resolve=grid.findAll('button').find(b=>b.text()==='解析')
 expect(!!resolve).toBe(canOperate)
 expect(grid.findAll('button').some(b=>b.text()==='忽略')).toBe(canOperate)
 if(resolve){await resolve.trigger('click');expect(wrapper.text()).toContain('解析 SKU：UNKNOWN')}
 expect(post).not.toHaveBeenCalled();expect(del).not.toHaveBeenCalled()
 wrapper.unmount()
})
