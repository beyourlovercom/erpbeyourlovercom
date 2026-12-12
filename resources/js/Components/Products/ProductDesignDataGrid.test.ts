import { mount, flushPromises } from '@vue/test-utils'
import { describe, expect, it, vi, beforeEach } from 'vitest'
import axios from 'axios'
import ProductDesignDataGrid from './ProductDesignDataGrid.vue'

vi.mock('axios',()=>({default:{get:vi.fn(),post:vi.fn(),isAxiosError:vi.fn(()=>false)}}))
vi.mock('../DataGrid/GlobalGridTemplates.vue',()=>({default:{
 props:['rows','columns','page'],
 template:'<div><div v-for="row in rows" :key="row.id"><slot name="cell-sku" :row="row"/><slot name="cell-package_size" :row="row"/><slot name="cell-layout" :row="row"/><slot name="cell-weights" :row="row"/><slot name="cell-count" :row="row"/><slot name="cell-gross" :row="row"/><slot name="cell-actions" :row="row"/></div></div>'
}}))

const row={id:1,sku:'SF036C',name:'Fixture',barcode_69:'6977291391350',current:null,published:null,master_dimensions_cm:[null,null,null],master_weight_kg:null}
const fixture={page:{data:[row],current_page:1,last_page:1,per_page:50,total:1},summary:{empty:1,draft:0,published:0}}

describe('design parameter workspace',()=>{
 beforeEach(()=>{vi.clearAllMocks();vi.mocked(axios.get).mockResolvedValue({data:structuredClone(fixture)})})
 it('loads exact search, edits inline, and saves draft using product identity and revision',async()=>{
   const w=mount(ProductDesignDataGrid,{props:{initialSku:'SF036C'}});await flushPromises()
   expect(axios.get).toHaveBeenCalledWith('/products/weight-evidence/design-data',{params:{q:'SF036C',status:undefined,page:1,per_page:50}})
   await w.get('input[aria-label="SF036C 长"]').setValue('338')
   await w.get('input[aria-label="SF036C 长向"]').setValue('1')
   await w.get('input[aria-label="SF036C 宽向"]').setValue('2')
   await w.get('input[aria-label="SF036C 高向"]').setValue('3')
   await w.get('input[aria-label="SF036C 内装"]').setValue('12')
   await w.get('input[aria-label="SF036C 箱及辅材"]').setValue('2')
   const input={package_length_mm:338,layout_length:1,layout_width:2,layout_height:3,estimated_contents_kg:12,carton_auxiliary_kg:2}
   vi.mocked(axios.post).mockResolvedValue({data:{revision:7,status:'design_draft',input,derived:{units_per_carton:6,carton_gross_weight_kg:14},created_by:1,updated_at:null}})
   await w.findAll('button').find(b=>b.text()==='保存草稿')!.trigger('click');await flushPromises()
   expect(axios.post).toHaveBeenCalledWith('/products/weight-evidence/design-data/1',{revision:null,input,publish:false})
   expect(w.text()).toContain('已保存 1 个 SKU')
   await w.findAll('button').find(b=>b.text()==='详情')!.trigger('click')
   expect(w.get('[role="dialog"]').text()).toContain('每箱 6 PCS')
   expect(w.get('[role="dialog"]').text()).toContain('预估 14 kg')
   expect(w.get('[role="dialog"]').text()).toContain('6977291391350')
   vi.mocked(axios.post).mockResolvedValue({data:{revision:8,status:'design_ref',input,derived:{units_per_carton:6,carton_gross_weight_kg:14},created_by:1,updated_at:null}})
   await w.get('[role="dialog"]').findAll('button').find(b=>b.text()==='提交设计参考')!.trigger('click');await flushPromises()
   expect(axios.post).toHaveBeenLastCalledWith('/products/weight-evidence/design-data/1',{revision:7,input,publish:true})
 })
 it('rejects unknown SKU in batch paste without writing',async()=>{
   const w=mount(ProductDesignDataGrid);await flushPromises()
   await w.findAll('button').find(b=>b.text()==='批量粘贴')!.trigger('click')
   await w.get('textarea[aria-label="Excel 粘贴区"]').setValue('UNKNOWN\t338')
   await w.findAll('button').find(b=>b.text()==='应用到清单')!.trigger('click')
   expect(w.text()).toContain('粘贴未应用')
   expect(axios.post).not.toHaveBeenCalled()
 })
})
