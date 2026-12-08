import { mount, flushPromises } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import Skus from './Skus.vue'
import SkuMappingGridCell from './SkuMappingGridCell.vue'
import GlobalGrid from '../../Components/DataGrid/GlobalGrid.vue'
import { router } from '@inertiajs/vue3'
import axios from 'axios'
vi.mock('axios',()=>({default:{get:vi.fn(),put:vi.fn(),post:vi.fn()}}))

vi.mock('@inertiajs/vue3',()=>({
  Head:{template:'<span/>'},router:{get:vi.fn(),put:vi.fn(),reload:vi.fn()},
}))
vi.mock('../../Layouts/AuthenticatedLayout.vue',()=>({default:{template:'<div><slot/></div>'}}))
vi.mock('../../Components/DataGrid/OmsGrid.vue',()=>({default:{
  name:'OmsGrid',props:['namespace','columns','rows','serverPagination','serverSort','serverSearch','requiredColumnIds','preferenceScope'],
  emits:['page-change','page-size-change','search-change','sort-change'],
  template:'<div data-testid="actual-shared-grid-contract"><slot name="actions"/></div>',
}}))
const product={id:5,sku:'TEST-A',is_active:true,material_name:null,image_url:'/products/media/1',
  material_versions:[{id:1,material_code:'001-A',material_name:'完整名称 A'},{id:2,material_code:'002-A',material_name:'完整名称 B'}],
  website_skus:['SITE-A'],mappings:{FACTORY:{warehouse_id:5,sku:'TEST-A',status:'factory_default'},DE:{warehouse_id:6,sku:'DE-A',status:'verified'}},alias_count:3}
const props={products:{data:[product],current_page:1,last_page:3,total:101,per_page:50,links:[]},
  filters:{search:'',missing:''},unmappedMaterialCount:1,unmappedMaterials:[{id:3,material_code:'RAW-A',material_name:'待绑定物料',factory_physical_qty:1}],
  productOptions:[{id:5,sku:'TEST-A'}],canOperate:true,canApproveStock:true}

describe('SKU matrix shared Grid regression',()=>{
  it('uses shared grid by default, all fourteen columns, and server pagination',async()=>{
    const w=mount(Skus,{props});await flushPromises()
    const grid=w.findComponent(GlobalGrid)
    expect(grid.exists()).toBe(true)
    expect(w.find('table').exists()).toBe(false)
    expect(grid.props('columns').map((c:any)=>c.headerName)).toEqual(['产品图片','ERP SKU','库存表代码','库存表名称','名称核对','原表物料名称','网站 SKU','中国工厂','德国仓','加拿大仓','美西 MorePlus','美东','美世迈仓','别名数量'])
    expect(grid.props('rows')[0].material_code).toBe('001-A / 002-A')
    expect(grid.props('rows')[0].material_name).toBe('未登记')
    expect(grid.props('rows')[0].source_material_name).toBe('完整名称 A / 完整名称 B')
    const rawNameColumn=grid.props('columns').find((c:any)=>c.colId==='source_material_name')
    expect(rawNameColumn?.initialHide).toBe(true)
    expect(rawNameColumn?.hide).toBeUndefined()

    expect(grid.props('rows')[0].name_status).toBe('缺少名称')
    expect(grid.props('filterColumns')).toContain('material_name')
    grid.vm.$emit('column-search-change',{colId:'material_name',value:'为空'})
    expect(router.get).toHaveBeenLastCalledWith('/products/skus',expect.objectContaining({column_filters:{material_name:'为空'},page:1}),expect.anything())
    await w.get('[aria-label="名称核对筛选"]').setValue('mismatch')
    expect(router.get).toHaveBeenLastCalledWith('/products/skus',expect.objectContaining({name_status:'mismatch',page:1}),expect.anything())
    expect(w.find('a[href*="export"]').attributes('href')).toContain('name_status=mismatch')
    const filterGroup=w.get('.sku-matrix-filters')
    expect(filterGroup.findAll('select')).toHaveLength(2)
    expect(filterGroup.get('[aria-label="清空筛选"]').text()).toBe('清空筛选')
    expect(grid.props('page')).toEqual({current_page:1,last_page:3,total:101,per_page:50})
    expect(w.findComponent({name:'OmsGrid'}).props('preferenceScope')).toBe('account')
    grid.vm.$emit('page-size-change',100)
    expect(router.get).toHaveBeenLastCalledWith('/products/skus',expect.objectContaining({per_page:100,page:1}),expect.anything())
    grid.vm.$emit('search-change','001-A')
    expect(router.get).toHaveBeenLastCalledWith('/products/skus',expect.objectContaining({search:'001-A',page:1}),expect.anything())
    grid.vm.$emit('sort-change',{colId:'alias_count',direction:'desc'})
    expect(router.get).toHaveBeenLastCalledWith('/products/skus',expect.objectContaining({sort:'alias_count',direction:'desc'}),expect.anything())
    w.unmount()
  })
  it('preserves multi-version detail, edit, warehouse and unbound actions',async()=>{
    const w=mount(Skus,{props});await flushPromises()
    const grid=w.findComponent(GlobalGrid);const columns=grid.props('columns') as any[]
    const row=grid.props('rows')[0]
    columns.find(c=>c.colId==='material_code').cellRendererParams.activate(row)
    await w.vm.$nextTick()
    expect(w.get('[role=dialog]').text()).toContain('002-A')
    await w.get('[role=dialog]').findAll('button').find(b=>b.text()==='002-A')!.trigger('click')
    expect(w.get('[role=dialog]').text()).toContain('编辑库存表信息')
    await w.get('[role=dialog]').findAll('button').find(b=>b.text()==='取消')!.trigger('click')
    columns.find(c=>c.colId==='DE').cellRendererParams.activate(row)
    await w.vm.$nextTick()
    expect(w.get('[role=dialog]').text()).toContain('德国仓 SKU 核实')
    await w.get('[role=dialog]').findAll('button').find(b=>b.text()==='取消')!.trigger('click')
    await w.findAll('button').find(b=>b.text().startsWith('待绑定物料 ·'))!.trigger('click')
    await flushPromises()
    expect(w.findComponent(GlobalGrid).props('namespace')).toBe('grid.products.sku-unbound.v1')
    expect(w.find('table').exists()).toBe(false)
    w.unmount()
  })
  it('allows manual display name editing despite selected material and inactive catalogue state',async()=>{
    const w=mount(Skus,{props:{...props,products:{...props.products,data:[{...product,is_active:false,selected_material_code_key:'001-A'}]}}})
    await flushPromises()
    const grid=w.findComponent(GlobalGrid)
    const name=grid.props('columns').find((c:any)=>c.colId==='material_name') as any
    const row=grid.props('rows')[0]
    expect(name.cellRendererParams.canActivate(row)).toBe(true)
    name.cellRendererParams.activate(row)
    await w.vm.$nextTick()
    expect(w.get('[role=dialog]').get('textarea').attributes('readonly')).toBeUndefined()
    w.unmount()
  })
  it('edits an already bound code and display name without transferring stock approval',async()=>{
    vi.mocked(axios.put).mockResolvedValueOnce({data:{message:'saved'}})
    const single={...product,material_name:'Business name',material_versions:[{...product.material_versions[0],factory_stock_approved:true}]}
    const w=mount(Skus,{props:{...props,products:{...props.products,data:[single]}}})
    await flushPromises()
    const grid=w.findComponent(GlobalGrid);const cols=grid.props('columns') as any[]
    cols.find(c=>c.colId==='material_code').cellRendererParams.activate(grid.props('rows')[0])
    await w.vm.$nextTick()
    const dialog=w.get('[role=dialog]')
    const code=dialog.get('input[maxlength="128"]')
    const name=dialog.get('textarea')
    expect(code.attributes('readonly')).toBeUndefined()
    expect(name.attributes('readonly')).toBeUndefined()
    expect((name.element as HTMLTextAreaElement).value).toBe('Business name')
    await code.setValue('CORRECTED')
    await name.setValue('New business name')
    expect(dialog.find('input[type=checkbox]').exists()).toBe(false)
    await dialog.get('form').trigger('submit')
    await flushPromises()
    expect(axios.put).toHaveBeenLastCalledWith('/products/5/material-info',{
      manual_material_edit:true,material_id:1,expected_material_code:'001-A',expected_display_name:'Business name',
      material_code:'CORRECTED',material_name:'New business name',binding_evidence:'',
    })
    expect(w.find('[role=dialog]').exists()).toBe(false)
    w.unmount()
  })
  it('opens name-only editor and optional code flow without mandatory evidence',async()=>{
    const w=mount(Skus,{props});await flushPromises()
    const grid=w.findComponent(GlobalGrid);const cols=grid.props('columns') as any[];const row=grid.props('rows')[0]
    cols.find(c=>c.colId==='material_name').cellRendererParams.activate(row)
    await w.vm.$nextTick()
    let dialog=w.get('[role=dialog]')
    expect((dialog.get('input[readonly]').element as HTMLInputElement).value).toBe('TEST-A')
    expect(dialog.text()).not.toContain('计入工厂可用库存')
    expect(dialog.find('textarea[minlength]').exists()).toBe(false)
    await dialog.findAll('button').find(b=>b.text()==='取消')!.trigger('click')
    cols.find(c=>c.colId==='material_code').cellRendererParams.add(row)
    await w.vm.$nextTick()
    dialog=w.get('[role=dialog]')
    const code=dialog.get('input[maxlength="128"]')
    expect(code.attributes('required')).toBeUndefined()
    expect(dialog.text()).not.toContain('计入工厂可用库存')
    await code.setValue('NEW-CODE')
    expect(dialog.text()).toContain('计入工厂可用库存')
    expect((dialog.get('input[type=checkbox]').element as HTMLInputElement).checked).toBe(false)
    expect(dialog.text()).not.toContain('确认属于同一实际商品')
    w.unmount()
  })
  it('loads the complete visibility list and saves only changed selections',async()=>{
    vi.mocked(axios.get).mockResolvedValueOnce({data:{products:[
      {id:5,sku:'TEST-A',name:'A',material_name:null,is_active:true,hidden:false},
      {id:7,sku:'TEMP-B',name:'B',material_name:'Raw B',is_active:false,hidden:true},
      {id:8,sku:'TEMP-C',name:'C',material_name:'Raw C',is_active:true,hidden:false},
    ]}})
    vi.mocked(axios.put).mockResolvedValueOnce({data:{updated:2}})
    const w=mount(Skus,{props});await flushPromises()
    await w.findAll('button').find(b=>b.text()==='隐藏产品')!.trigger('click');await flushPromises()
    const dialog=w.get('[aria-label="隐藏产品管理"]')
    expect(dialog.text()).toContain('正常显示（2）')
    expect(dialog.text()).toContain('已隐藏（1）')
    await dialog.get('[aria-label="搜索隐藏管理产品"]').setValue('Raw')
    expect(dialog.text()).not.toContain('TEST-A')
    await dialog.get('[aria-label="选择 TEMP-C"]').setValue(true)
    await dialog.findAll('button').find(b=>b.text()==='批量隐藏')!.trigger('click')
    await dialog.get('[aria-label="恢复 TEMP-B"]').trigger('click')
    await dialog.findAll('button').find(b=>b.text()==='保存')!.trigger('click');await flushPromises()
    expect(axios.put).toHaveBeenLastCalledWith('/products/skus/visibility',{changes:[
      {id:7,hidden:false,expected_hidden:true},{id:8,hidden:true,expected_hidden:false},
    ]})
    expect(router.get).toHaveBeenLastCalledWith('/products/skus',expect.objectContaining({page:1}),expect.anything())
    w.unmount()
  })
  it('selects exactly one version and submits the expected complete version list',async()=>{
    vi.mocked(axios.put).mockResolvedValueOnce({data:{removed:1,factory_availability_held:false}})
    const w=mount(Skus,{props});await flushPromises()
    const grid=w.findComponent(GlobalGrid);const cols=grid.props('columns') as any[]
    cols.find(c=>c.colId==='material_code').cellRendererParams.activate(grid.props('rows')[0])
    await w.vm.$nextTick()
    const dialog=w.get('[role=dialog]')
    const save=()=>dialog.findAll('button').find(b=>b.text()==='确定选择版本')!
    expect(save().attributes('disabled')).toBeDefined()
    await dialog.get('[aria-label="选择 001-A"]').setValue(true)
    await dialog.get('[aria-label="选择 002-A"]').setValue(true)
    expect((dialog.get('[aria-label="选择 001-A"]').element as HTMLInputElement).checked).toBe(false)
    await save().trigger('click');await flushPromises()
    expect(axios.put).toHaveBeenLastCalledWith('/products/5/material-version-selection',{material_id:2,expected_ids:[1,2]})
    w.unmount()
  })
  it('does not expose edit or add controls when permission is denied',async()=>{
    const w=mount(Skus,{props:{...props,canOperate:false}});await flushPromises()
    const grid=w.findComponent(GlobalGrid);const cols=grid.props('columns') as any[]
    const row=grid.props('rows')[0]
    expect(cols.find(c=>c.colId==='material_code').cellRendererParams.canAdd(row)).toBe(false)
    expect(cols.find(c=>c.colId==='DE').cellRendererParams.canActivate(row)).toBe(false)
    expect(w.text()).not.toContain('Excel 批量维护')
    expect(w.text()).not.toContain('隐藏产品')
    w.unmount()
  })
  it('cell buttons dispatch existing callbacks and reject unsafe image URLs',async()=>{
    const activate=vi.fn(),add=vi.fn()
    const cell=mount(SkuMappingGridCell,{props:{params:{data:{id:5},value:'001-A',mode:'text',activate,canAdd:()=>true,add}}})
    await cell.get('.sku-grid-link').trigger('click');await cell.get('.sku-grid-add').trigger('click')
    expect(activate).toHaveBeenCalledWith({id:5});expect(add).toHaveBeenCalledWith({id:5})
    const image=mount(SkuMappingGridCell,{props:{params:{value:'//invalid.example/image',mode:'image',activate}}})
    expect(image.find('img').exists()).toBe(false)
  })
})
