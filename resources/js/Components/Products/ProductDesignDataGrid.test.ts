import { mount, flushPromises } from '@vue/test-utils'
import { describe, expect, it, vi, beforeEach } from 'vitest'
import axios from 'axios'
import ProductDesignDataGrid from './ProductDesignDataGrid.vue'

vi.mock('axios',()=>({default:{get:vi.fn(),post:vi.fn(),put:vi.fn(),isAxiosError:vi.fn(()=>false)}}))
vi.mock('../DataGrid/GlobalGridTemplates.vue',()=>({default:{
 name:'GlobalGridTemplates',props:['rows','columns','page'],
 template:'<div><div v-for="row in rows" :key="row.id"><slot name="cell-sku" :row="row"/><slot name="cell-package_size" :row="row"/><slot name="cell-formal_weight" :row="row"/><slot name="cell-layout" :row="row"/><slot name="cell-weights" :row="row"/><slot name="cell-count" :row="row"/><slot name="cell-gross" :row="row"/><slot name="cell-actions" :row="row"/></div></div>'
}}))
const revision='a'.repeat(64)
const row={id:1,sku:'SF036C',name:'Fixture',brand:'Brand A',revision,values:{package_length_cm:33.8,carton_gross_weight_kg:14,units_per_carton:6,weight_kg:1.2,barcode_69:'6977291391350'},sources:{carton_gross_weight_kg:{source:'calculated_estimate',actor_name:'Mark'}},derived:{carton_cbm:null}}
const fixture={page:{data:[row],current_page:1,last_page:1,per_page:50,total:1},brands:['Brand A','Brand B'],can_adopt_weight:false}
describe('shared parameter workspace',()=>{
 beforeEach(()=>{
   vi.clearAllMocks()
   vi.mocked(axios.get).mockImplementation(async(url)=>({data:String(url).endsWith('/history')?{data:[{id:1,actor:'factory',at:'2026-12-12',before:{fields:{carton_gross_weight_kg:14}},after:{fields:{carton_gross_weight_kg:11.7}}}],current_page:1,last_page:1}:structuredClone(fixture)}))
 })
 it('uses the same current field and revision, converts mm to cm, sends only changed values and shows history',async()=>{
   const w=mount(ProductDesignDataGrid,{props:{productId:1,initialSku:'SF036C'}});await flushPromises()
   expect(axios.get).toHaveBeenCalledWith('/products/parameter-master',{params:{q:'SF036C',product_id:1,page:1,per_page:50}})
   expect((w.get('input[aria-label="SF036C 长"]').element as HTMLInputElement).value).toBe('338')
   expect((w.get('input[aria-label="SF036C 整箱毛重"]').element as HTMLInputElement).value).toBe('14')
   expect(w.get('input[aria-label="SF036C 产品重量"]').attributes('disabled')).toBeDefined()
   await w.get('input[aria-label="SF036C 长"]').setValue('337')
   await w.get('input[aria-label="SF036C 整箱毛重"]').setValue('11.7')
   const patch={package_length_cm:33.7,carton_gross_weight_kg:11.7}
   vi.mocked(axios.post).mockResolvedValue({data:{...row,revision:'b'.repeat(64),values:{...row.values,...patch},sources:{carton_gross_weight_kg:{source:'shared_edit',actor_name:'factory'}}}})
   await w.findAll('button').find(b=>b.text()==='保存参数')!.trigger('click');await flushPromises()
   expect(axios.post).toHaveBeenCalledWith('/products/parameter-master/1',{revision,patch})
   expect(w.text()).toContain('已保存 1 个 SKU')
   await w.findAll('button').find(b=>b.text()==='详情')!.trigger('click');await flushPromises()
   expect(w.get('[role="dialog"]').text()).toContain('整箱 11.7 kg')
   expect(w.get('[role="dialog"]').text()).toContain('14 → 11.7')
   expect(w.get('[role="dialog"]').text()).toContain('factory')
 })
 it('offers the brand column and filters the full list by brand without discarding edits',async()=>{
   const w=mount(ProductDesignDataGrid);await flushPromises()
   const grid=w.findComponent({name:'GlobalGridTemplates'})
   const props=grid.props()
   expect(props?.columns).toEqual(expect.arrayContaining([expect.objectContaining({field:'brand',headerName:'品牌'})]))
   await w.get('select[aria-label="品牌筛选"]').setValue('Brand A');await flushPromises()
   expect(axios.get).toHaveBeenLastCalledWith('/products/parameter-master',{params:{q:undefined,brand:'Brand A',product_id:undefined,page:1,per_page:50}})
   await w.get('input[aria-label="SF036C 整箱毛重"]').setValue('12')
   expect(w.get('select[aria-label="品牌筛选"]').attributes('disabled')).toBeDefined()
 })
 it('supports filled filtering and hides or restores a SKU without saving parameters',async()=>{
   const w=mount(ProductDesignDataGrid);await flushPromises()
   await w.get('select[aria-label="填写状态筛选"]').setValue('filled');await flushPromises()
   expect(axios.get).toHaveBeenLastCalledWith('/products/parameter-master',{params:{q:undefined,status:'filled',product_id:undefined,page:1,per_page:50}})
   vi.mocked(axios.put).mockResolvedValue({data:{hidden:true}})
   await w.findAll('button').find(b=>b.text()==='屏蔽')!.trigger('click');await flushPromises()
   expect(axios.put).toHaveBeenCalledWith('/products/parameter-master/1/visibility',{hidden:true})
   vi.mocked(axios.get).mockResolvedValue({data:{...fixture,hidden_count:1,page:{...fixture.page,data:[{...row,hidden:true,filled:true}]}}})
   await w.get('select[aria-label="SKU 屏蔽筛选"]').setValue('hidden');await flushPromises()
   expect(axios.get).toHaveBeenLastCalledWith('/products/parameter-master',{params:{q:undefined,status:'filled',visibility:'hidden',product_id:undefined,page:1,per_page:50}})
   await w.findAll('button').find(b=>b.text()==='恢复')!.trigger('click');await flushPromises()
   expect(axios.put).toHaveBeenLastCalledWith('/products/parameter-master/1/visibility',{hidden:false})
   expect(axios.post).not.toHaveBeenCalled()
 })
 it('combines per-column filters server-side and refuses changes while unsaved',async()=>{
   const w=mount(ProductDesignDataGrid);await flushPromises()
   const grid=w.findComponent({name:'GlobalGridTemplates'})
   grid.vm.$emit('column-search-change',{colId:'product_size',value:'partial'});await flushPromises()
   grid.vm.$emit('column-search-change',{colId:'formal_weight',value:'filled|empty'});await flushPromises()
   expect(axios.get).toHaveBeenLastCalledWith('/products/parameter-master',{params:{q:undefined,field_filters:{product_size:'partial',weight_kg:'filled',shipping_weight_kg:'empty'},product_id:undefined,page:1,per_page:50}})
   await w.get('input[aria-label="SF036C 整箱毛重"]').setValue('12')
   const n=vi.mocked(axios.get).mock.calls.length
   grid.vm.$emit('column-search-change',{colId:'net_weight',value:'empty'});await flushPromises()
   expect(axios.get).toHaveBeenCalledTimes(n)
 })
 it('rejects unknown SKU in batch paste without writing',async()=>{
   const w=mount(ProductDesignDataGrid);await flushPromises()
   await w.findAll('button').find(b=>b.text()==='批量粘贴')!.trigger('click')
   await w.get('textarea[aria-label="Excel 粘贴区"]').setValue('UNKNOWN\t338')
   await w.findAll('button').find(b=>b.text()==='应用到清单')!.trigger('click')
   expect(w.text()).toContain('粘贴未应用')
   expect(axios.post).not.toHaveBeenCalled()
 })
 it('saves explicit clear but never changes other fields',async()=>{
   const w=mount(ProductDesignDataGrid);await flushPromises()
   await w.get('input[aria-label="SF036C 整箱毛重"]').setValue('')
   vi.mocked(axios.post).mockResolvedValue({data:{...row,revision:'b'.repeat(64),values:{...row.values,carton_gross_weight_kg:null}}})
   await w.findAll('button').find(b=>b.text()==='保存参数')!.trigger('click');await flushPromises()
   expect(axios.post).toHaveBeenCalledWith('/products/parameter-master/1',{revision,patch:{carton_gross_weight_kg:null}})
 })
})
