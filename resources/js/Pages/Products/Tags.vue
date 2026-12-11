<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3'
import { computed, ref, watch } from 'vue'
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue'
import { protectedLifecycle, type ProductTag, type TaggedProduct, type ProductTagsOptions } from '../../Components/Products/productTags'
type Filters = {search?:string; lifecycle_status?:string; supply_type?:string; tag_id?:number; per_page?:number}
type Paginated = {data:TaggedProduct[]; current_page:number; last_page:number; total:number; per_page:number; prev_page_url:string|null; next_page_url:string|null}
const props = defineProps<ProductTagsOptions & {products:Paginated;filters:Filters;canOperate:boolean;canManageDefinitions:boolean}>()
const filters = ref({search:props.filters.search??'',lifecycle_status:props.filters.lifecycle_status??'',supply_type:props.filters.supply_type??'',tag_id:props.filters.tag_id??'',per_page:props.products.per_page})
const selection = ref<number[]>([])
watch(()=>props.products.data,()=>{selection.value=[]})
const allSelected = computed(()=>props.products.data.length>0&&props.products.data.every(p=>selection.value.includes(p.id)))
function toggleAll(){selection.value=allSelected.value?[]:props.products.data.map(p=>p.id)}
function filter(){router.get('/products/tags',filters.value,{preserveState:true,replace:true})}
const batch = useForm({product_ids:[] as number[],action:'lifecycle',value:''})
const values = computed<Record<string,string>>(()=>batch.action==='lifecycle'?props.lifecycles:batch.action==='supply'?props.supplyTypes:Object.fromEntries(props.tags.filter(t=>batch.action==='remove_tag'||t.is_active).map(t=>[String(t.id),t.name])))
watch(()=>batch.action,()=>{batch.value=''},{flush:'sync'})
function applyBatch(){
  if(!props.canOperate||!selection.value.length||!batch.value||batch.processing)return
  if(!window.confirm('确认对本页选中的 '+selection.value.length+' 个产品执行「'+values.value[batch.value]+'」？'+(batch.action==='lifecycle'&&protectedLifecycle(batch.value)?'官网目标状态为 Sold Out，真实库存不变。':'')))return
  batch.product_ids=[...selection.value]
  batch.post('/products/tags/bulk',{preserveScroll:true,onSuccess:()=>{selection.value=[]}})
}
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
      <article class="erp-form-card">
        <form class="tag-filters" @submit.prevent="filter">
          <input v-model="filters.search" placeholder="搜索 SKU / 产品名称 / 69码" aria-label="搜索产品"/>
          <select v-model="filters.lifecycle_status" aria-label="生命周期"><option value="">全部生命周期</option><option value="unclassified">未分类</option><option v-for="(label,key) in lifecycles" :key="key" :value="key">{{label}}</option></select>
          <select v-model="filters.tag_id" aria-label="经营标签"><option value="">全部经营标签</option><option v-for="tag in tags" :key="tag.id" :value="tag.id">{{tag.name}}</option></select>
          <select v-model="filters.supply_type" aria-label="供应来源"><option value="">全部供应来源</option><option value="unclassified">未分类</option><option v-for="(label,key) in supplyTypes" :key="key" :value="key">{{label}}</option></select>
          <select v-model.number="filters.per_page" aria-label="每页数量"><option :value="20">20 / 页</option><option :value="50">50 / 页</option><option :value="100">100 / 页</option></select>
          <button class="mvp-button mvp-button-primary" type="submit">筛选</button>
        </form>
        <form v-if="canOperate" class="tag-filters tag-bulk" @submit.prevent="applyBatch">
          <strong>已选 {{selection.length}} 项</strong>
          <select v-model="batch.action" aria-label="批量操作"><option value="lifecycle">修改生命周期</option><option value="supply">修改供应来源</option><option value="add_tag">添加经营标签</option><option value="remove_tag">移除经营标签</option></select>
          <select v-model="batch.value" aria-label="批量目标"><option value="">请选择</option><option v-for="(label,key) in values" :key="key" :value="key">{{label}}</option></select>
          <button type="submit" class="mvp-button mvp-button-primary" :disabled="!selection.length||!batch.value||batch.processing">批量应用</button>
          <button type="button" class="mvp-button mvp-button-secondary" :disabled="!selection.length||batch.processing" @click="batch.action='lifecycle';batch.value='discontinued'">选择批量停产</button>
          <p v-for="(error,key) in batch.errors" :key="key" role="alert">{{error}}</p>
        </form>
        <div class="tag-table-scroll"><table class="mvp-table"><thead><tr><th v-if="canOperate"><input type="checkbox" aria-label="选择本页全部产品" :checked="allSelected" @change="toggleAll"/></th><th>SKU / 产品</th><th>生命周期</th><th>经营标签</th><th>供应来源</th><th>库存状态</th><th>官网状态</th></tr></thead>
          <tbody><tr v-for="p in products.data" :key="p.id"><td v-if="canOperate"><input v-model="selection" type="checkbox" :value="p.id" :aria-label="'选择 '+(p.sku||p.name)"/></td><td><Link :href="'/products/'+p.id"><strong>{{p.sku||'—'}}</strong><small>{{p.name}}</small></Link></td><td><span :class="['tag-label',{stopped:protectedLifecycle(p.lifecycle_status)}]">{{p.lifecycle_status?lifecycles[p.lifecycle_status]:'未分类'}}</span></td><td><div class="tag-labels"><span v-for="t in p.tags" :key="t.id" class="tag-label" :style="{borderColor:t.color}">{{t.name}}{{t.is_active?'':'（停用）'}}</span><span v-if="!p.tags.length">—</span></div></td><td>{{p.supply_type?supplyTypes[p.supply_type]:'未分类'}}</td><td>{{p.stock_labels.join('、')}}</td><td>{{p.woo_sale_state}}<small v-if="p.woo_checked_at">最近核实：{{p.woo_checked_at}}</small><Link v-if="canOperate&&p.woo_sync_status==='failed'" :href="'/products/'+p.id+'/tags/retry-sale-sync'" method="post" as="button" class="mvp-button mvp-button-secondary" preserve-scroll>重试</Link></td></tr>
          <tr v-if="!products.data.length"><td :colspan="canOperate?7:6" class="mvp-empty">没有符合条件的产品</td></tr></tbody>
        </table></div>
        <div class="tag-filters tag-pagination"><span>第 {{products.current_page}} / {{products.last_page}} 页 · {{products.total}} 个产品</span><Link v-if="products.prev_page_url" :href="products.prev_page_url" class="mvp-button mvp-button-secondary">上一页</Link><Link v-if="products.next_page_url" :href="products.next_page_url" class="mvp-button mvp-button-secondary">下一页</Link></div>
      </article>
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
.tag-bulk{border-top:1px solid #e8edef}
.tag-table-scroll{overflow:auto}
.tag-labels{display:flex;flex-wrap:wrap;gap:4px}
.tag-label{display:inline-block;font-size:12px;padding:4px 7px;border-radius:6px;border:1px solid #e0e5e8;background:#f8f9fa}
.tag-label.stopped{color:#a52a2a;background:#fde7e6;border-color:#edb9b6}
td small{display:block;color:#697981;min-width:120px}
.tag-pagination{justify-content:flex-end}
details summary{cursor:pointer}
</style>
