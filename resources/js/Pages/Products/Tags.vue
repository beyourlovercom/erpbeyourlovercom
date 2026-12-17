<script setup lang="ts">
import { existingGridAction as historical, useGridActions } from '../../Components/DataGrid/useGridActions'
import { Head, Link, router, useForm } from '@inertiajs/vue3'
import { computed, defineAsyncComponent, ref, watch } from 'vue'
import type { ColDef } from 'ag-grid-community'
import GlobalGridCell from '../../Components/DataGrid/GlobalGridCell.vue'
import ProductTagGridCell from './ProductTagGridCell.vue'
const GlobalGrid=defineAsyncComponent(()=>import('../../Components/DataGrid/GlobalGrid.vue'))
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue'
import { protectedLifecycle, type ProductTag, type TaggedProduct, type ProductTagsOptions } from '../../Components/Products/productTags'
type Filters = {search?:string; lifecycle_status?:string; supply_type?:string; tag_id?:number; per_page?:number}
type Paginated = {data:TaggedProduct[]; current_page:number; last_page:number; total:number; per_page:number; prev_page_url:string|null; next_page_url:string|null}
const props = defineProps<ProductTagsOptions & {products:Paginated;filters:Filters;canOperate:boolean;canManageDefinitions:boolean}>()
const filters = ref({search:props.filters.search??'',lifecycle_status:props.filters.lifecycle_status??'',supply_type:props.filters.supply_type??'',tag_id:props.filters.tag_id??'',per_page:props.products.per_page})
const selection = ref<number[]>([])
const gridEpoch=ref(0)
watch(()=>props.products.data,()=>{selection.value=[];gridEpoch.value++})
type Row=Record<string,unknown>
type Action='lifecycle'|'supply'|'add_tag'|'remove_tag'
const gridRows=computed<Row[]>(()=>props.products.data.map(p=>({...p, lifecycle_label:p.lifecycle_status?props.lifecycles[p.lifecycle_status]:'未分类',supply_label:p.supply_type?props.supplyTypes[p.supply_type]:'未分类',tag_label:p.tags.map(t=>t.name+(t.is_active?'':'（停用）')).join('、')||'—',stock_label:p.stock_labels.join('、')})))
const pager=computed(()=>({current_page:props.products.current_page,last_page:props.products.last_page,per_page:props.products.per_page,total:props.products.total}))
function filter(page=1){router.get('/products/tags',{...filters.value,page},{preserveState:true,preserveScroll:true,replace:true})}
const requiredColumns=['sku','name']
function selectRows(rows:Row[]){
  const next=[...new Set(rows.map(r=>Number(r.id)).filter(id=>props.products.data.some(p=>p.id===id)))].sort((a,b)=>a-b)
  if(next.length!==selection.value.length||next.some((id,i)=>id!==selection.value[i]))selection.value=next
}
const editIds=ref<number[]>([])
const editOpen=ref(false)
const batch=useForm({product_ids:[] as number[],action:'lifecycle' as Action,value:'',tag_ids:[] as number[]})
const values=computed(()=>batch.action==='lifecycle'?props.lifecycles:props.supplyTypes)
const tagAction=computed(()=>batch.action==='add_tag'||batch.action==='remove_tag')
const tagChoices=computed(()=>props.tags.filter(t=>batch.action==='remove_tag'||t.is_active))
const actionLabel=computed(()=>({lifecycle:'修改生命周期',supply:'修改供应来源',add_tag:'添加经营标签',remove_tag:'移除经营标签'}[batch.action]))
watch(()=>batch.action,()=>{batch.value='';batch.tag_ids=[]},{flush:'sync'})
function openEdit(ids:number[],action:Action='lifecycle',value=''){
  if(!props.canOperate||!ids.length||batch.processing)return
  editIds.value=[...ids];batch.action=action;batch.value=value;batch.tag_ids=[];batch.clearErrors();editOpen.value=true
}
function openCell(row:Row,action:Action){openEdit([Number(row.id)],action,action==='lifecycle'?String(row.lifecycle_status??''):action==='supply'?String(row.supply_type??''):'')}
function toggleTag(id:number){batch.tag_ids=batch.tag_ids.includes(id)?batch.tag_ids.filter(t=>t!==id):[...batch.tag_ids,id]}
const canApply=computed(()=>editIds.value.length>0&&(tagAction.value?batch.tag_ids.length>0:!!batch.value)&&!batch.processing)
function applyBatch(){
  if(!props.canOperate||!canApply.value)return
  if(batch.action==='lifecycle'&&protectedLifecycle(batch.value)&&!window.confirm('确认对 '+editIds.value.length+' 个产品设置停售状态？官网目标 Sold Out，真实库存不变。'))return
  batch.product_ids=[...editIds.value]
  batch.transform(data=>tagAction.value?{product_ids:data.product_ids,action:data.action,tag_ids:data.tag_ids}:{product_ids:data.product_ids,action:data.action,value:data.value}).post('/products/tags/bulk',{preserveScroll:true,onSuccess:()=>{editOpen.value=false;selection.value=[]}})
}
const rowActions = useGridActions(() => [historical('view_product','详情'),...(props.canOperate?[historical('retry_tag_sync','重试')]:[])])
const columns=computed<ColDef<Row>[]>(()=>[
  {colId:'sku',field:'sku',headerName:'SKU',width:155,sortable:false,filter:false,cellRenderer:GlobalGridCell,cellRendererParams:{mode:'link',hrefFor:(r:Row)=>'/products/'+r.id}},
  {colId:'name',field:'name',headerName:'产品名称',width:230,sortable:false,filter:false,tooltipField:'name'},
  {colId:'lifecycle_status',field:'lifecycle_label',headerName:'生命周期',width:145,sortable:false,filter:false,cellRenderer:ProductTagGridCell,cellRendererParams:{action:'lifecycle',canOperate:props.canOperate,activate:openCell}},
  {colId:'tags',field:'tag_label',headerName:'经营标签',width:260,sortable:false,filter:false,cellRenderer:ProductTagGridCell,cellRendererParams:{action:'add_tag',canOperate:props.canOperate,activate:openCell}},
  {colId:'supply_type',field:'supply_label',headerName:'供应来源',width:145,sortable:false,filter:false,cellRenderer:ProductTagGridCell,cellRendererParams:{action:'supply',canOperate:props.canOperate,activate:openCell}},
  {colId:'stock_labels',field:'stock_label',headerName:'库存状态',width:180,sortable:false,filter:false,tooltipField:'stock_label'},
  {colId:'woo_sale_state',field:'woo_sale_state',headerName:'官网状态',width:230,sortable:false,filter:false,tooltipField:'woo_sale_state'},
  {colId:'woo_checked_at',field:'woo_checked_at',headerName:'最近核实',width:190,sortable:false,filter:false,initialHide:true},
  {colId:'actions',headerName:'操作',width:110,sortable:false,filter:false,cellRenderer:GlobalGridCell,cellRendererParams:{mode:'actions',...rowActions.renderer,actionsFor:(r:Row)=>[{id:'view_product',label:'详情',href:'/products/'+r.id},...(props.canOperate&&r.woo_sync_status==='failed'?[{id:'retry_tag_sync',label:'重试',onClick:()=>router.post('/products/'+r.id+'/tags/retry-sale-sync',{}, {preserveScroll:true})}]:[])]}},
])
const selectedDefinition=ref<number|null>(null)
const definition=useForm({name:'',color:'#64748b',sequence:0,is_active:true})
function editDefinition(tag:ProductTag|null){
  selectedDefinition.value=tag?.id??null
  definition.name=tag?.name??'';definition.color=tag?.color??'#64748b';definition.sequence=tag?.sequence??0;definition.is_active=tag?.is_active??true
  definition.clearErrors()
}
function saveDefinition(){
  if(!props.canManageDefinitions||definition.processing)return
  const options={preserveScroll:true,onSuccess:()=>editDefinition(null)}
  if(selectedDefinition.value!==null)definition.patch('/products/tags/definitions/'+selectedDefinition.value,options)
  else definition.post('/products/tags/definitions',options)
}
</script>
<template>
  <Head title="产品标签"/>
  <AuthenticatedLayout title="产品标签" :breadcrumbs="['BYL ERP','产品','产品标签']">
    <section class="mvp-page product-tags-page">
      <div class="tag-heading"><div><p class="mvp-kicker">PRODUCT OS · 产品主数据</p><h2>产品标签</h2><p>经营标签、生命周期及供应来源 · 共 {{products.total}} 个产品</p></div><Link href="/products" class="mvp-button mvp-button-secondary">产品工作台</Link></div>
      <details v-if="canManageDefinitions" class="erp-form-card">
        <summary>管理工具 · 标签定义</summary>
        <div class="tag-filters"><button type="button" class="mvp-button mvp-button-secondary" @click="editDefinition(null)">新增标签</button><button v-for="tag in tags" :key="tag.id" type="button" class="tag-label" :style="{borderColor:tag.color}" @click="editDefinition(tag)">{{tag.name}}{{tag.is_active?'':'（停用）'}}</button></div>
        <form class="tag-filters" @submit.prevent="saveDefinition">
          <label>名称 <input v-model.trim="definition.name" required maxlength="100"/></label>
          <label>颜色 <input v-model="definition.color" type="color"/></label>
          <label>排序 <input v-model.number="definition.sequence" type="number" min="0" max="100000" required/></label>
          <label><input v-model="definition.is_active" type="checkbox"/>启用</label>
          <button type="submit" class="mvp-button mvp-button-primary" :disabled="definition.processing">{{selectedDefinition?'保存修改':'新增标签'}}</button>
          <p v-for="(error,key) in definition.errors" :key="key" role="alert">{{error}}</p>
        </form>
      </details>
      <GlobalGrid :action-definitions="rowActions.definitions.value" @action-choices-change="rowActions.setChoices" :key="gridEpoch" namespace="grid.products.tags.v1" title="产品标签" :rows="gridRows" :columns="columns" :required-column-ids="requiredColumns" :page="pager"
        :search="filters.search" search-placeholder="搜索 SKU / 产品名称 / 69码" :enable-selection="canOperate" page-local-selection :default-pinned-right="0"
        @selection-change="selectRows" @search-change="value=>{filters.search=value;filter()}" @page-change="filter" @page-size-change="size=>{if(size!=='all'){filters.per_page=size;filter()}}">
        <template #actions>
          <div class="tag-filters">
            <select v-model="filters.lifecycle_status" aria-label="生命周期筛选" @change="filter()"><option value="">全部生命周期</option><option value="unclassified">未分类</option><option v-for="(label,key) in lifecycles" :key="key" :value="key">{{label}}</option></select>
            <select v-model="filters.tag_id" aria-label="经营标签筛选" @change="filter()"><option value="">全部经营标签</option><option v-for="tag in tags" :key="tag.id" :value="tag.id">{{tag.name}}</option></select>
            <select v-model="filters.supply_type" aria-label="供应来源筛选" @change="filter()"><option value="">全部供应来源</option><option value="unclassified">未分类</option><option v-for="(label,key) in supplyTypes" :key="key" :value="key">{{label}}</option></select>
          </div>
        </template>
        <template #footer-left>
          <div v-if="canOperate" class="tag-batch-footer"><strong>已选 {{selection.length}} 项</strong><button type="button" class="mvp-button mvp-button-secondary" :disabled="!selection.length||batch.processing" @click="openEdit(selection)">批量编辑标签</button><button type="button" class="mvp-button mvp-button-secondary" :disabled="!selection.length||batch.processing" @click="openEdit(selection,'lifecycle','discontinued')">选择批量停产</button></div>
        </template>
      </GlobalGrid>
      <p class="tag-help">点击生命周期、经营标签或供应来源单元格即可编辑；勾选本页多行后可批量操作。批量添加或移除不会覆盖其他标签。</p>
      <div v-if="editOpen" class="tag-dialog-backdrop" @click.self="!batch.processing&&(editOpen=false)" @keydown.esc="!batch.processing&&(editOpen=false)">
        <form class="tag-dialog erp-form-card" role="dialog" aria-modal="true" aria-label="编辑产品标签" @submit.prevent="applyBatch">
          <h3>编辑产品标签 · {{editIds.length}} 个产品</h3>
          <label>操作 <select v-model="batch.action" aria-label="批量操作" :disabled="batch.processing"><option value="lifecycle">修改生命周期</option><option value="supply">修改供应来源</option><option value="add_tag">添加经营标签</option><option value="remove_tag">移除经营标签</option></select></label>
          <div v-if="tagAction" class="tag-choices"><button v-for="tag in tagChoices" :key="tag.id" type="button" class="tag-label" :class="{chosen:batch.tag_ids.includes(tag.id)}" :aria-pressed="batch.tag_ids.includes(tag.id)" :disabled="batch.processing" @click="toggleTag(tag.id)">{{tag.name}}{{tag.is_active?'':'（停用）'}}</button></div>
          <label v-else>{{actionLabel}} <select v-model="batch.value" aria-label="批量目标" :disabled="batch.processing"><option value="">请选择</option><option v-for="(label,key) in values" :key="key" :value="key">{{label}}</option></select></label>
          <p v-if="batch.action==='lifecycle'&&protectedLifecycle(batch.value)" class="tag-help">将同步官网 Sold Out；保留真实库存。</p>
          <p v-for="(error,key) in batch.errors" :key="key" role="alert">{{error}}</p>
          <div class="tag-dialog-actions"><button type="button" class="mvp-button mvp-button-secondary" :disabled="batch.processing" @click="editOpen=false">取消</button><button type="submit" class="mvp-button mvp-button-primary" :disabled="!canApply">{{batch.processing?'保存中…':'批量应用'}}</button></div>
        </form>
      </div>
    </section>
  </AuthenticatedLayout>
</template>
<style scoped>
.tag-heading{display:flex;justify-content:space-between;align-items:center;gap:12px;margin-bottom:16px}
.tag-heading h2{margin:4px 0}
.tag-heading p{color:#68747b;font-size:13px}
.tag-filters{display:flex;flex-wrap:wrap;gap:8px;align-items:center;padding:12px 0}
.tag-filters input:not([type=checkbox]),.tag-filters select{padding:8px;border:1px solid #dfe4e7;border-radius:7px;max-width:100%}
.tag-filters label{display:flex;gap:5px;align-items:center}
.tag-label{display:inline-block;font-size:12px;padding:4px 7px;border-radius:6px;border:1px solid #e0e5e8;background:#f8f9fa}
.tag-label.stopped{color:#a52a2a;background:#fde7e6;border-color:#edb9b6}
.tag-batch-footer{display:flex;align-items:center;gap:6px;flex-wrap:wrap}.tag-batch-footer button{font-size:12px;padding:4px 8px}
.tag-help{font-size:12px;color:#68747b;margin:10px 0}
.tag-dialog-backdrop{position:fixed;inset:0;background:#0006;z-index:1000;display:grid;place-items:center;padding:16px}
.tag-dialog{width:min(560px,100%);max-height:85vh;overflow:auto;display:grid;gap:16px;background:white;padding:22px}
.tag-dialog label{display:grid;gap:6px}.tag-dialog select{border:1px solid #dfe4e7;border-radius:6px;padding:8px}
.tag-choices,.tag-dialog-actions{display:flex;gap:8px;flex-wrap:wrap}.tag-dialog-actions{justify-content:flex-end}
.tag-label.chosen{background:#e2f1ec;color:#17675d;border-color:#257b77;font-weight:600}
details summary{cursor:pointer}
</style>
