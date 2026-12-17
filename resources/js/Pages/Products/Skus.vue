<script setup lang="ts">
import { existingGridAction as historical, useGridActions } from '../../Components/DataGrid/useGridActions'
import { Head, router } from '@inertiajs/vue3'
import { computed, defineAsyncComponent, ref } from 'vue'
import type { ColDef } from 'ag-grid-community'
import GlobalGridCell from '../../Components/DataGrid/GlobalGridCell.vue'
import SkuMappingGridCell from './SkuMappingGridCell.vue'
const GlobalGrid = defineAsyncComponent(() => import('../../Components/DataGrid/GlobalGrid.vue'))
import axios from 'axios'
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue'
import { pilotPageLayout } from '../../lib/workspaceKeepAlivePilot'
const PageLayout = pilotPageLayout(AuthenticatedLayout)
const inPilotHost = PageLayout !== AuthenticatedLayout
import { publishGlobalFeedback } from '../../lib/globalFeedback'

type Material = {id:number;material_code:string;material_name:string;factory_stock_approved?:boolean;factory_physical_qty?:number|null}
type Mapping = {warehouse_id:number|null;sku:string|null;status:string}
type ProductSku = {id:number;selected_material_code_key?:string|null;sku:string|null;is_active:boolean;material_name:string|null;source_material_name?:string;name_status?:string;multiple_names?:boolean;image_url:string|null;material_versions:Material[];website_skus:string[];mappings:Record<string,Mapping>;alias_count:number}
type Paginated<T> = {data:T[];current_page:number;last_page:number;total:number;per_page:number;links:{url:string|null;label:string;active:boolean}[]}
const props = defineProps<{products:Paginated<ProductSku>;filters:{search?:string;missing?:string;per_page?:number|string;sort?:string;direction?:string;name_status?:string;column_filters?:Record<string,string>};unmappedMaterialCount:number;unmappedMaterials:Material[];productOptions:{id:number;sku:string}[];canOperate:boolean;canApproveStock:boolean;hiddenProductCount?:number}>()
const search = ref(props.filters.search ?? '')
const missing=ref(props.filters.missing??'')
const nameStatus=ref(props.filters.name_status??'')
const columnFilters=ref<Record<string,string>>({...props.filters.column_filters})
const filterColumns=['sku','material_code','material_name','source_material_name','name_status','website_sku','FACTORY','DE','CA','US-LA','US-NY','US-SM','alias_count']
const statusLabels:Record<string,string>={missing:'缺少名称',mismatch:'名称不一致',unverified:'无原表记录',matched:'已匹配'}
const batchFile=ref<File|null>(null)
const batchOpen=ref(false)
const exportUrl=()=>{
  const query=new URLSearchParams({search:search.value,missing:missing.value,name_status:nameStatus.value,sort:props.filters.sort??'sku',direction:props.filters.direction??'asc'})
  Object.entries(columnFilters.value).forEach(([key,value])=>query.set('column_filters['+key+']',value))
  return '/products/skus/export?'+query.toString()
}
const warehouses = [{key:'FACTORY',label:'中国工厂'},{key:'DE',label:'德国仓'},{key:'CA',label:'加拿大仓'},{key:'US-LA',label:'美西 MorePlus'},{key:'US-NY',label:'美东'},{key:'US-SM',label:'美世迈仓'}]
const go=(extra:Record<string,string|number>={})=>router.get('/products/skus',{
  search:search.value,missing:missing.value,name_status:nameStatus.value,column_filters:columnFilters.value,per_page:props.products.per_page??50,sort:props.filters.sort??'sku',direction:props.filters.direction??'asc',...extra,
},{preserveState:true,replace:true,preserveScroll:true})
const applySearch=()=>go({page:1})
const gridSearch=(value:string)=>{search.value=value;applySearch()}
const gridSort=(sort:{colId:string;direction:'asc'|'desc'|null})=>go({sort:sort.direction?sort.colId:'sku',direction:sort.direction??'asc',page:1})
const gridPager=computed(()=>({current_page:props.products.current_page,last_page:props.products.last_page,total:props.products.total,per_page:props.products.per_page??50}))
const gridColumnSearch=({colId,value}:{colId:string;value:string})=>{
  if(!filterColumns.includes(colId))return
  const next={...columnFilters.value}
  if(value)next[colId]=value;else delete next[colId]
  columnFilters.value=next;go({page:1})
}
const clearFilters=()=>{columnFilters.value={};nameStatus.value='';missing.value='';search.value='';go({page:1})}
const gridSortState=computed(()=>({colId:filterColumns.includes(props.filters.sort??'')?props.filters.sort!:'sku',direction:props.filters.direction==='desc'?'desc' as const:'asc' as const}))
const activeView=ref<'matrix'|'unmapped'>('matrix')
const materialDetail=ref<ProductSku|null>(null)
const selectedVersion=ref<number|null>(null)
const selectionError=ref('')
const removesApprovedStock=computed(()=>!!materialDetail.value?.material_versions.some(m=>m.id!==selectedVersion.value&&m.factory_stock_approved))
async function confirmVersion() {
  const p=materialDetail.value
  if(!p||!selectedVersion.value||busy.value||p.material_versions.length<2||(!props.canApproveStock&&removesApprovedStock.value))return
  busy.value=true;selectionError.value=''
  try {
    const {data}=await axios.put('/products/'+p.id+'/material-version-selection',{material_id:selectedVersion.value,expected_ids:p.material_versions.map(m=>m.id)})
    materialDetail.value=null
    publishGlobalFeedback({state:'SUCCESS',title:'已确认唯一物料版本',message:data.factory_availability_held?'原库存数量保留，工厂可用库存暂停至选定版本完成核准及有效同步。':'其他版本已解除关联，原始记录保留。'})
    router.reload()
  } catch(e:any) {
    selectionError.value=e?.response?.data?.message??'确认失败，请刷新后重试。'
  } finally {busy.value=false}
}

const materialEdit = ref<{productId:number|null;material_code:string;material_name:string;binding_evidence:string;factory_stock_approved:boolean;lockedMaterial:boolean;nameOnly:boolean;originalApproval:boolean;fixedSku:boolean;materialId:number|null;originalCode:string|null;expectedDisplayName:string|null}|null>(null)
const materialCodeChanged=computed(()=>!!materialEdit.value?.materialId && (materialEdit.value.material_code.trim().toUpperCase()!==(materialEdit.value.originalCode??'').trim().toUpperCase()))
const warehouseEdit=ref<{productId:number;warehouseId:number;label:string;sku:string;verification_evidence:string;same_physical_product_confirmed:boolean}|null>(null)
const busy=ref(false)
const imagePreview=ref<string|null>(null)
type VisibilityProduct = {id:number;sku:string|null;name:string;material_name:string|null;is_active:boolean;hidden:boolean}
const visibilityOpen=ref(false)
const visibilityLoading=ref(false)
const visibilityError=ref('')
const visibilityRows=ref<VisibilityProduct[]>([])
const visibilityDraft=ref<Record<number,boolean>>({})
const visibilitySearch=ref('')
const visibilitySelected=ref<number[]>([])
const visibilityFiltered=computed(()=>visibilityRows.value.filter(p=>[p.sku,p.name,p.material_name].some(v=>String(v??'').toLowerCase().includes(visibilitySearch.value.trim().toLowerCase()))))
const visibleRows=computed(()=>visibilityFiltered.value.filter(p=>!visibilityDraft.value[p.id]))
const hiddenRows=computed(()=>visibilityFiltered.value.filter(p=>visibilityDraft.value[p.id]))
const draftHiddenCount=computed(()=>visibilityRows.value.filter(p=>visibilityDraft.value[p.id]).length)
const visibilityChanges=computed(()=>visibilityRows.value.filter(p=>visibilityDraft.value[p.id]!==p.hidden).map(p=>({id:p.id,hidden:visibilityDraft.value[p.id],expected_hidden:p.hidden})))
async function openVisibility() {
  if(busy.value || visibilityLoading.value) return
  visibilityOpen.value=true;visibilityLoading.value=true;visibilityError.value='';visibilitySearch.value='';visibilitySelected.value=[];visibilityRows.value=[];visibilityDraft.value={}
  try {
    const {data}=await axios.get('/products/skus/visibility')
    visibilityRows.value=data.products
    visibilityDraft.value=Object.fromEntries(visibilityRows.value.map(p=>[p.id,p.hidden]))
  } catch(e:any) {
    visibilityError.value=e?.response?.data?.message??'读取产品名单失败，请重新打开。'
  } finally {visibilityLoading.value=false}
}
function moveVisibility(ids:number[],hidden:boolean) {
  const next={...visibilityDraft.value}
  ids.forEach(id=>{next[id]=hidden})
  visibilityDraft.value=next
  visibilitySelected.value=visibilitySelected.value.filter(id=>!ids.includes(id))
}
function selectedIn(rows:VisibilityProduct[]) {return rows.filter(p=>visibilitySelected.value.includes(p.id)).map(p=>p.id)}
function selectVisibility(rows:VisibilityProduct[],checked:boolean) {
  const ids=rows.map(p=>p.id)
  visibilitySelected.value=checked?[...new Set([...visibilitySelected.value,...ids])]:visibilitySelected.value.filter(id=>!ids.includes(id))
}
async function saveVisibility() {
  if(busy.value||!visibilityChanges.value.length) return
  busy.value=true;visibilityError.value=''
  try {
    const {data}=await axios.put('/products/skus/visibility',{changes:visibilityChanges.value})
    visibilityOpen.value=false
    publishGlobalFeedback({state:'SUCCESS',title:'隐藏产品设置已保存',message:'已更新 '+data.updated+' 个产品的显示状态；库存及商品状态未改变。'})
    go({page:1})
  } catch(e:any) {
    visibilityError.value=e?.response?.data?.message??'保存失败，请重试。'
  } finally {busy.value=false}
}

async function autoMatch() {
  if (busy.value) return
  busy.value=true
  try {
    const {data}=await axios.post('/products/skus/auto-match')
    publishGlobalFeedback({state:'SUCCESS',title:'物料自动匹配完成',message:'新增关联 '+data.matched+' 条；剩余 '+data.remaining+' 条；冲突 '+data.conflicts+' 条。库存数量未改变。'})
    router.reload()
  } catch(e:any) {
    publishGlobalFeedback({state:'BLOCKED',title:'自动匹配失败',message:e?.response?.data?.message??'请检查权限。'})
  } finally {busy.value=false}
}
async function saveBatch() {
  if (!batchFile.value || busy.value) return
  busy.value=true
  try {
    const fd=new FormData();fd.append('file',batchFile.value)
    const {data}=await axios.post('/products/skus/batch',fd)
    publishGlobalFeedback({state:'SUCCESS',title:'批量映射已保存',message:'已维护 '+data.updated+' 条'})
    batchOpen.value=false;batchFile.value=null;router.reload()
  } catch(e:any) {
    publishGlobalFeedback({state:'BLOCKED',title:'批量维护未保存',message:e?.response?.data?.message??'请检查模板及核实证据。'})
  } finally {busy.value=false}
}
function editMaterial(productId:number|null,material?:Material,nameOnly=false) {
  const product=props.products.data.find(p=>p.id===productId)
  materialEdit.value={productId,material_code:material?.material_code??'',material_name:productId!==null?(product?.material_name??''):(material?.material_name??''),binding_evidence:'',factory_stock_approved:!!material?.factory_stock_approved,lockedMaterial:!!material&&productId===null,nameOnly,originalApproval:!!material?.factory_stock_approved,fixedSku:productId!==null,materialId:productId!==null?(material?.id??null):null,originalCode:productId!==null?(material?.material_code??null):null,expectedDisplayName:product?.material_name??null}
}
function editWarehouse(p:ProductSku,w:{key:string;label:string}) {
  const mapping=p.mappings[w.key]
  if (!mapping?.warehouse_id) return
  warehouseEdit.value={productId:p.id,warehouseId:mapping.warehouse_id,label:w.label,sku:mapping.sku??'',verification_evidence:'',same_physical_product_confirmed:false}
}
async function saveMaterial() {
  const m=materialEdit.value
  if (!m?.productId || busy.value) return
  busy.value=true
  try {
    const code=m.nameOnly?'':m.material_code.trim()
    const payload={material_code:code,material_name:m.material_name,binding_evidence:m.binding_evidence,
      ...(m.fixedSku&&!m.nameOnly&&(code||m.materialId)?{manual_material_edit:true,material_id:m.materialId,expected_material_code:m.originalCode,expected_display_name:m.expectedDisplayName}:{}),
      ...(code&&!materialCodeChanged.value&&props.canApproveStock&&m.factory_stock_approved!==m.originalApproval?{factory_stock_approved:m.factory_stock_approved}:{})}
    const {data}=await axios.put('/products/'+m.productId+'/material-info',payload)
    publishGlobalFeedback({state:'SUCCESS',title:'库存表信息已保存',message:data.message??''})
    materialEdit.value=null
    router.reload()
  } catch(e:any) {
    publishGlobalFeedback({state:'BLOCKED',title:'物料映射未保存',message:e?.response?.data?.message??'请检查权限和物料身份。'})
  } finally {busy.value=false}
}
function saveWarehouse() {
  const m=warehouseEdit.value
  if(!m || busy.value) return
  busy.value=true
  router.put('/products/'+m.productId+'/warehouse-skus/'+m.warehouseId,
    {sku:m.sku,verification_evidence:m.verification_evidence,same_physical_product_confirmed:m.same_physical_product_confirmed},
    {preserveScroll:true,onSuccess:()=>{warehouseEdit.value=null;publishGlobalFeedback({state:'SUCCESS',title:'仓库 SKU 已核实',message:''})},
     onError:(errors)=>publishGlobalFeedback({state:'BLOCKED',title:'映射未保存',message:Object.values(errors).join('；')}),
     onFinish:()=>{busy.value=false}})
}
type GridRow=Record<string,unknown>
const matrixRows=computed<GridRow[]>(()=>props.products.data.map(p=>({
  ...p, product:p, material_code:p.material_versions.map(m=>m.material_code).join(' / ')||'未登记',
  material_name:p.material_name||'未登记',
  source_material_name:p.source_material_name??p.material_versions.map(m=>m.material_name).join(' / '),
  name_status:statusLabels[p.name_status??(p.material_name?'unverified':'missing')],
  website_sku:p.website_skus.join(' / ')||'待同步',
  ...Object.fromEntries(warehouses.map(w=>[w.key,p.mappings[w.key]?.sku??'待核实'])),
})))
const showMaterial=(p:ProductSku)=>{
  if(p.material_versions.length===1&&props.canOperate&&p.is_active)editMaterial(p.id,p.material_versions[0])
  else {selectedVersion.value=null;selectionError.value='';materialDetail.value=p}
}
const matrixColumns=computed<ColDef<GridRow>[]>(()=>[
  {colId:'image_url',field:'image_url',headerName:'产品图片',width:86,minWidth:72,sortable:false,filter:false,
    cellRenderer:SkuMappingGridCell,cellRendererParams:{mode:'image',activate:(r:GridRow)=>{imagePreview.value=(r.product as ProductSku).image_url}}},
  {colId:'sku',field:'sku',headerName:'ERP SKU',width:148,sortable:true,filter:false,
    cellRenderer:GlobalGridCell,cellRendererParams:{mode:'link',hrefFor:(r:GridRow)=>'/products/'+r.id,labelFor:(r:GridRow)=>String(r.sku??'—')+(r.is_active?'':'（停用）')}},
  {colId:'material_code',field:'material_code',headerName:'库存表代码',width:196,sortable:true,filter:false,tooltipField:'material_code',
    cellRenderer:SkuMappingGridCell,cellRendererParams:{mode:'text',activate:(r:GridRow)=>showMaterial(r.product as ProductSku),
      canAdd:(r:GridRow)=>props.canOperate&&!!r.is_active&&!r.selected_material_code_key,add:(r:GridRow)=>editMaterial(Number(r.id))}},
  {colId:'material_name',field:'material_name',headerName:'库存表名称',width:320,sortable:true,filter:false,tooltipField:'material_name',
    cellRenderer:SkuMappingGridCell,cellRendererParams:{mode:'text',canActivate:(r:GridRow)=>props.canOperate,activate:(r:GridRow)=>editMaterial(Number(r.id),undefined,true)}},
  {colId:'name_status',field:'name_status',headerName:'名称核对',width:135,sortable:true,filter:false},
  {colId:'source_material_name',field:'source_material_name',headerName:'原表物料名称',width:300,sortable:true,filter:false,initialHide:true,tooltipField:'source_material_name',
    cellRenderer:SkuMappingGridCell,cellRendererParams:{mode:'text',activate:(r:GridRow)=>showMaterial(r.product as ProductSku)}},
  {colId:'website_sku',field:'website_sku',headerName:'网站 SKU',width:160,sortable:true,filter:false,tooltipField:'website_sku'},
  ...warehouses.map(w=>({colId:w.key,field:w.key,headerName:w.label,width:145,sortable:true,filter:false,tooltipField:w.key,
    cellRenderer:SkuMappingGridCell,cellRendererParams:{mode:'text',
      label:(r:GridRow)=>{const p=r.product as ProductSku;const m=p.mappings[w.key];return (m?.sku??'待核实')+(m?.status==='factory_default'?'（默认）':'')},
      canActivate:(r:GridRow)=>props.canOperate&&!!r.is_active&&!!(r.product as ProductSku).mappings[w.key]?.warehouse_id,
      activate:(r:GridRow)=>editWarehouse(r.product as ProductSku,w)}})),
  {colId:'alias_count',field:'alias_count',headerName:'别名数量',width:105,sortable:true,filter:false,
    cellRenderer:GlobalGridCell,cellRendererParams:{mode:'link',hrefFor:(r:GridRow)=>'/products/sku-aliases?search='+encodeURIComponent(String(r.sku??''))}},
])
const unboundRows=computed<GridRow[]>(()=>props.unmappedMaterials.map(m=>({...m,material:m})))
const rowActions = useGridActions(() => props.canOperate?[historical('edit_material_link','核实关联')]:[])
const unboundColumns:ColDef<GridRow>[]=[
  {colId:'material_code',field:'material_code',headerName:'库存代码',width:210},
  {colId:'material_name',field:'material_name',headerName:'库存名称',width:420,tooltipField:'material_name'},
  {colId:'factory_physical_qty',field:'factory_physical_qty',headerName:'原表工厂数量',width:150},
  {colId:'actions',headerName:'操作',width:110,sortable:false,filter:false,cellRenderer:GlobalGridCell,
    cellRendererParams:{mode:'actions',...rowActions.renderer,actionsFor:(r:GridRow)=>props.canOperate?[{id:'edit_material_link',label:'核实关联',onClick:()=>editMaterial(null,r.material as Material)}]:[]}},
]
</script>

<template>
  <Head v-if="!inPilotHost" title="SKU 映射中心" />
  <PageLayout title="SKU 映射中心" :breadcrumbs="[{label:'产品',href:'/products'},'SKU 映射中心']">
    <section class="mvp-page">
      <div class="mvp-page-heading">
        <div class="flex items-center gap-2 flex-wrap">
          <button type="button" class="mvp-button" :class="{'mvp-button-secondary':activeView!=='matrix'}" @click="activeView='matrix'">SKU 映射中心 · {{products.total}}</button>
          <button type="button" class="mvp-button" :class="{'mvp-button-secondary':activeView!=='unmapped'}" @click="activeView='unmapped'">待绑定物料 · {{unmappedMaterialCount}}</button>
        </div>
        <div class="mvp-page-actions page-header-actions">
          <a :href="exportUrl()" class="mvp-button mvp-button-secondary">Excel 导出 / 模板</a>
          <button v-if="canOperate && unmappedMaterialCount" class="mvp-button" :disabled="busy" @click="autoMatch">自动匹配全部待绑定物料</button>
          <button v-if="canOperate" class="mvp-button mvp-button-secondary" @click="batchOpen=true">Excel 批量维护</button>
          <a href="/products/sku-aliases" class="mvp-button mvp-button-secondary">别名与待解析</a>
          <a href="/inventory/sync" class="mvp-button mvp-button-secondary">库存导入</a>
        </div>
      </div>
      <GlobalGrid v-if="activeView==='matrix'" namespace="grid.products.sku-matrix.v1" title="SKU 映射"
        :rows="matrixRows" :columns="matrixColumns" :required-column-ids="['sku']"
        :page="gridPager" :sort="gridSortState" :filter-columns="filterColumns" :filter-values="columnFilters" :search="filters.search??''" :default-pinned-right="0"
        search-placeholder="搜索 SKU、库存代码、名称" cell-text-selection
        @search-change="gridSearch" @page-change="page=>go({page})"
        @page-size-change="size=>go({per_page:size==='all'?100:size,page:1})" @sort-change="gridSort" @column-search-change="gridColumnSearch">
        <template #actions>
          <div class="sku-matrix-filters">
          <button v-if="canOperate" type="button" class="mvp-button mvp-button-secondary sku-clear-filters" aria-label="隐藏产品" @click="openVisibility">隐藏产品{{hiddenProductCount?' · '+hiddenProductCount:''}}</button>
          <select v-model="missing" class="erp-select" aria-label="映射筛选" @change="applySearch">
            <option value="">全部映射</option><option value="material">缺少库存代码</option>
            <option v-for="w in warehouses" :key="w.key" :value="w.key">{{w.label}}未核实</option>
          </select>
          <select v-model="nameStatus" class="erp-select" aria-label="名称核对筛选" @change="applySearch">
            <option value="">全部名称</option><option value="issues">名称待核对</option><option value="missing">缺少库存表名称</option>
            <option value="mismatch">名称与原表不一致</option><option value="multiple">多个原表名称</option><option value="unverified">无原表记录</option><option value="matched">已匹配原表</option>
          </select>
          <button v-if="nameStatus||missing||search||Object.keys(columnFilters).length" type="button" class="mvp-button mvp-button-secondary sku-clear-filters" aria-label="清空筛选" @click="clearFilters">清空筛选</button>
          </div>
        </template>
      </GlobalGrid>
      <GlobalGrid :action-definitions="rowActions.definitions.value" @action-choices-change="rowActions.setChoices" v-else namespace="grid.products.sku-unbound.v1" title="待绑定工厂物料（当前搜索前 50 条）"
        :rows="unboundRows" :columns="unboundColumns" :required-column-ids="['material_code']" :show-search="false" cell-text-selection>
        <template #actions><form class="flex gap-2" @submit.prevent="applySearch"><input v-model="search" type="search" placeholder="搜索库存代码、名称" class="mvp-search-input"/><button class="mvp-button">搜索</button></form></template>
      </GlobalGrid>
      <p class="text-xs text-gray-500 mt-3">列筛选可输入「为空」或「非空」；库存表名称为实际业务使用的主数据，原表物料名称可通过列设置查看。工厂物理库存不等于可发货库存；网站 SKU 只显示实际同步证据。一个商品可关联多个物料版本。</p>
    </section>
    <div v-if="visibilityOpen" role="dialog" aria-modal="true" aria-label="隐藏产品管理" class="fixed inset-0 z-50 bg-black/40 flex items-center justify-center p-4" @click.self="!busy&&(visibilityOpen=false)">
      <div class="bg-white rounded-lg p-5 w-full max-w-5xl max-h-[90vh] overflow-y-auto space-y-3 text-gray-900">
        <h3 class="font-semibold">隐藏产品管理</h3>
        <input v-model="visibilitySearch" type="search" class="mvp-search-input w-full" placeholder="搜索 SKU、库存表名称、产品名称" aria-label="搜索隐藏管理产品"/>
        <p v-if="visibilityLoading" class="text-sm text-gray-500">正在读取产品名单…</p>
        <p v-if="visibilityError" role="alert" class="text-sm text-red-600">{{visibilityError}}</p>
        <div v-if="!visibilityLoading" class="grid grid-cols-2 gap-3">
          <section v-for="side in [{hidden:false,title:'正常显示',rows:visibleRows,count:visibilityRows.length-draftHiddenCount},{hidden:true,title:'已隐藏',rows:hiddenRows,count:draftHiddenCount}]" :key="side.title" class="border rounded-md min-w-0">
            <div class="flex items-center justify-between gap-2 p-2 border-b flex-wrap">
              <strong class="text-sm">{{side.title}}（{{side.count}}）</strong>
              <button type="button" class="mvp-button sku-clear-filters" :disabled="busy||!selectedIn(side.rows).length" @click="moveVisibility(selectedIn(side.rows),!side.hidden)">{{side.hidden?'批量恢复':'批量隐藏'}}</button>
            </div>
            <label class="flex items-center gap-2 p-2 border-b text-xs"><input type="checkbox" :checked="side.rows.length>0&&selectedIn(side.rows).length===side.rows.length" :disabled="busy||!side.rows.length" @change="selectVisibility(side.rows,($event.target as HTMLInputElement).checked)"/>全选筛选结果（{{side.rows.length}}）</label>
            <div class="h-[46vh] overflow-y-auto">
              <div v-for="p in side.rows" :key="p.id" class="flex items-center gap-2 p-2 border-b min-w-0">
                <input v-model="visibilitySelected" type="checkbox" :value="p.id" :disabled="busy" :aria-label="'选择 '+p.sku"/>
                <div class="flex-1 min-w-0">
                  <div class="font-medium text-sm truncate" :title="p.sku??''">{{p.sku||'—'}}<span v-if="!p.is_active" class="text-xs text-gray-500">（停用）</span></div>
                  <div class="text-xs text-gray-500 truncate" :title="p.material_name||p.name">{{p.material_name||p.name||'未登记'}}</div>
                </div>
                <button type="button" class="mvp-button sku-clear-filters" :disabled="busy" :aria-label="(side.hidden?'恢复 ':'隐藏 ')+p.sku" @click="moveVisibility([p.id],!side.hidden)">{{side.hidden?'恢复':'隐藏'}}</button>
              </div>
              <p v-if="!side.rows.length" class="p-3 text-sm text-gray-500">没有符合条件的产品</p>
            </div>
          </section>
        </div>
        <div class="flex items-center justify-between gap-2 flex-wrap">
          <p class="text-xs text-gray-500">仅影响 SKU 映射表及其导出。已隐藏 {{draftHiddenCount}} 个，待保存 {{visibilityChanges.length}} 项。</p>
          <div class="flex gap-2"><button type="button" class="mvp-button mvp-button-secondary sku-clear-filters" :disabled="busy" @click="visibilityOpen=false">取消</button><button type="button" class="mvp-button mvp-button-primary sku-clear-filters" :disabled="busy||visibilityLoading||!visibilityChanges.length" @click="saveVisibility">保存</button></div>
        </div>
      </div>
    </div>
    <div v-if="materialDetail" role="dialog" aria-modal="true" class="fixed inset-0 z-50 bg-black/40 flex items-center justify-center" @click.self="!busy&&(materialDetail=null)">
      <div class="bg-white rounded-lg p-5 w-full max-w-xl max-h-[80vh] overflow-y-auto space-y-3 text-gray-900">
        <h3 class="font-semibold">{{materialDetail.sku}} · 物料版本</h3>
        <p v-if="canOperate && materialDetail.is_active && materialDetail.material_versions.length>1" class="text-sm text-gray-500">选择该 SKU 后续唯一使用的物料版本，其他版本解除关联，保留原始记录。</p>
        <div v-for="m in materialDetail.material_versions" :key="m.id" class="border-b pb-2 flex items-center gap-3">
          <div class="flex-1 min-w-0">
            <button v-if="canOperate && materialDetail.is_active" type="button" class="mvp-link" :disabled="busy" @click="editMaterial(materialDetail.id,m);materialDetail=null">{{m.material_code}}</button>
            <span v-else>{{m.material_code}}</span><div>{{m.material_name}}</div>
            <small v-if="m.factory_stock_approved" class="text-gray-500">已核准工厂可用库存</small>
          </div>
          <input v-if="canOperate && materialDetail.is_active && materialDetail.material_versions.length>1" v-model="selectedVersion" type="radio" name="material-version-choice" :value="m.id" :aria-label="'选择 '+m.material_code" :disabled="busy"/>
        </div>
        <p v-if="!materialDetail.material_versions.length">尚未登记物料版本</p>
        <template v-if="selectedVersion!==null">
          <p class="text-sm">确认后保留选中版本，解除其他 {{materialDetail.material_versions.length-1}} 个版本的关联。</p>
          <p v-if="removesApprovedStock" class="text-sm text-amber-700">将移除已核准库存版本。现有数量及预留不变，工厂可用库存暂停至选定版本核准并完成有效库存同步。{{canApproveStock?'':'需要库存操作权限。'}}</p>
        </template>
        <p v-if="selectionError" role="alert" class="text-sm text-red-600">{{selectionError}}</p>
        <div class="flex justify-end gap-2 flex-wrap">
          <button v-if="canOperate && materialDetail.is_active && materialDetail.material_versions.length>1" type="button" class="mvp-button sku-clear-filters" :disabled="busy||selectedVersion===null||(!canApproveStock&&removesApprovedStock)" @click="confirmVersion">确定选择版本</button>
          <button type="button" class="mvp-button mvp-button-secondary sku-clear-filters" :disabled="busy" @click="materialDetail=null">关闭</button>
          <button v-if="canOperate && materialDetail.is_active && !materialDetail.selected_material_code_key" class="mvp-button sku-clear-filters" :disabled="busy" @click="editMaterial(materialDetail.id);materialDetail=null">新增物料版本</button>
        </div>
      </div>
    </div>
    <div v-if="batchOpen" role="dialog" aria-modal="true" class="fixed inset-0 z-50 bg-black/40 flex items-center justify-center">
      <form class="bg-white rounded-lg p-5 w-full max-w-lg space-y-3" @submit.prevent="saveBatch">
        <h3 class="font-semibold">Excel 批量维护</h3>
        <p class="text-sm">下载最新模板，在「批量维护」工作表逐行填写物料或仓库映射及真实核实依据。确认同一商品填「是」；物料库存范围填「是」或「否」。空白行不覆盖。任一行错误则整批回滚。</p>
        <a :href="exportUrl()" class="mvp-link">下载模板</a>
        <input type="file" accept=".xlsx" @change="batchFile=($event.target as HTMLInputElement).files?.[0]??null"/>
        <div class="flex justify-end gap-2"><button type="button" class="mvp-button mvp-button-secondary" :disabled="busy" @click="batchOpen=false;batchFile=null">取消</button><button class="mvp-button" :disabled="busy||!batchFile">核实并批量保存</button></div>
      </form>
    </div>
    <div v-if="materialEdit" role="dialog" aria-modal="true" class="fixed inset-0 z-50 bg-black/40 flex items-center justify-center" @click.self="!busy&&(materialEdit=null)">
      <form class="bg-white rounded-lg p-5 w-full max-w-lg space-y-3 text-gray-900" @submit.prevent="saveMaterial">
        <h3 class="font-semibold">编辑库存表信息</h3>
        <label class="block">ERP SKU
          <input v-if="materialEdit.fixedSku" :value="productOptions.find(p=>p.id===materialEdit?.productId)?.sku??''" readonly class="erp-input w-full"/>
          <select v-else v-model="materialEdit.productId" required class="erp-select w-full"><option :value="null">选择商品</option><option v-for="p in productOptions" :key="p.id" :value="p.id">{{p.sku}}</option></select>
        </label>
        <label v-if="!materialEdit.nameOnly" class="block">库存表代码{{materialEdit.materialId?'':'（选填）'}}<input v-model="materialEdit.material_code" :readonly="materialEdit.lockedMaterial" :required="!!materialEdit.materialId" maxlength="128" placeholder="没有代码可以留空" class="erp-input w-full"/></label>
        <label class="block">库存表名称<textarea v-model="materialEdit.material_name" :readonly="materialEdit.lockedMaterial" class="erp-textarea w-full" rows="2" placeholder="填写业务使用的库存表名称"/></label>
        <label class="block">备注（选填）<textarea v-model="materialEdit.binding_evidence" class="erp-textarea w-full" rows="2" placeholder="如有需要，可填写备注"/></label>
        <template v-if="!materialEdit.nameOnly && materialEdit.material_code.trim()">
          <label v-if="canApproveStock && !materialCodeChanged" class="flex gap-2"><input type="checkbox" v-model="materialEdit.factory_stock_approved"/>计入工厂可用库存</label>
          <p v-if="canApproveStock && !materialCodeChanged" class="text-xs text-gray-500">勾选后，下次上传库存表时，该物料将纳入工厂可用库存计算。</p>
          <p v-if="materialCodeChanged" class="text-xs text-amber-700">修改代码将替换当前物料关联，保留原始记录及库存数量；新物料库存范围需独立核准。{{materialEdit.originalApproval&&!canApproveStock?'原物料已核准，需要库存操作权限。':''}}</p>
          <p v-if="materialEdit.lockedMaterial" class="text-xs text-gray-500">待绑定物料的原表信息保留原样；关联后可维护商品库存表信息。</p>
          <p v-else class="text-xs text-gray-500">库存表名称为商品业务名称，保留工厂原表名称。</p>
        </template>
        <p v-else class="text-xs text-gray-500">仅保存库存表名称，不改变物料映射及库存数量。</p>
        <div class="flex justify-end gap-2"><button type="button" class="mvp-button mvp-button-secondary" :disabled="busy" @click="materialEdit=null">取消</button><button class="mvp-button" :disabled="busy">保存</button></div>
      </form>
    </div>
    <div v-if="warehouseEdit" role="dialog" aria-modal="true" class="fixed inset-0 z-50 bg-black/40 flex items-center justify-center" @click.self="!busy&&(warehouseEdit=null)">
      <form class="bg-white rounded-lg p-5 w-full max-w-lg space-y-3 text-gray-900" @submit.prevent="saveWarehouse">
        <h3 class="font-semibold">{{warehouseEdit.label}} SKU 核实</h3>
        <label class="block">仓库真实 SKU<input v-model="warehouseEdit.sku" required maxlength="128" class="erp-input w-full"/></label>
        <label class="block">仓库核实依据（至少20字）<textarea v-model="warehouseEdit.verification_evidence" minlength="20" required rows="3" class="erp-textarea w-full"/></label>
        <label class="flex gap-2"><input type="checkbox" v-model="warehouseEdit.same_physical_product_confirmed" required/>确认同一物理商品</label>
        <div class="flex justify-end gap-2"><button type="button" class="mvp-button mvp-button-secondary" :disabled="busy" @click="warehouseEdit=null">取消</button><button class="mvp-button" :disabled="busy">保存</button></div>
      </form>
    </div>
    <div v-if="imagePreview" role="dialog" class="fixed inset-0 z-50 bg-black/70 flex items-center justify-center" @click="imagePreview=null"><img :src="imagePreview" class="max-h-[80vh] max-w-[90vw]" alt="产品图片"/></div>
  </PageLayout>
</template>

<style scoped>
.sku-matrix-filters {
  display: inline-flex;
  align-items: center;
  flex: 0 0 auto;
  flex-wrap: nowrap;
  gap: 6px;
  max-width: 100%;
}
.sku-matrix-filters .erp-select {
  width: 150px;
  height: 32px;
  min-width: 0;
  flex: 0 0 auto;
  font-size: 12px;
  padding: 0 8px;
  border-radius: 5px;
}
.sku-clear-filters {
  flex: 0 0 auto;
  width: auto;
  min-width: max-content;
  height: 32px;
  min-height: 32px;
  white-space: nowrap;
  word-break: keep-all;
  padding: 0 10px;
}
@media (max-width: 600px) {
  .sku-matrix-filters .erp-select { width: 112px; }
}
</style>
