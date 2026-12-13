<script setup lang="ts">
import ParameterCenterNav from '../../Components/Products/ParameterCenterNav.vue'
import ProductDesignDataGrid from '../../Components/Products/ProductDesignDataGrid.vue'
import { Head, router, useForm } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue'
type Part={name:string;quantity:number|string;unit:string;notes?:string}
type Draft={id:number;shared_revision?:string|null;measurements:Record<string,string>;accessories:Part[];notes:string|null;media:{id:number;name:string;url:string}[]}
const props=defineProps<{parameterCenterTabs?:{key:string;label:string;href:string}[];canEditShared?:boolean;sharedValues?:Record<string,string|number|null>;product:{id:number;sku:string;name:string};task:{is_required:boolean;required_fields:string[]};draft:Draft|null;history:{id:number;status:string;review_note:string|null}[]}>()
const form=useForm({
 snapshot_shared:true,
 accessories:props.draft?.accessories?.map(a=>({...a}))??[] as Part[],
 notes:props.draft?.notes??''
})
const photo=ref<File|null>(null)
const uploading=ref(false)
const missing=computed(()=>props.task.is_required?props.task.required_fields.filter(k=>!String(props.draft?.measurements[k]??'').trim()):[])
function save(){form.post('/products/factory-parameters/'+props.product.id+'/draft',{preserveScroll:true})}
function submit(){if(!props.draft||form.isDirty||missing.value.length)return
 router.post('/products/factory-parameters/'+props.product.id+'/submissions/'+props.draft.id+'/submit',{}, {preserveScroll:true})}
function upload(){
 if(!photo.value||!props.draft||uploading.value)return
 const fd=new FormData();fd.append('photo',photo.value);uploading.value=true
 router.post('/products/factory-parameters/'+props.product.id+'/submissions/'+props.draft.id+'/photo',fd,{
  forceFormData:true,preserveScroll:true,onFinish:()=>{uploading.value=false;photo.value=null}
 })
}
</script>
<template>
<Head title="工厂产品参数填报"/>
<AuthenticatedLayout title="产品参数 · 工厂填报" :breadcrumbs="['BYL ERP','产品参数',product.sku]">
<ParameterCenterNav :tabs="parameterCenterTabs" active="factory"/>
<main class="factory-page">
 <header class="factory-card"><small>PRODUCT 360 · 指定产品填报</small><h1>{{ product.name }}</h1>
 <p>SKU {{ product.sku }} · 产品 ID {{ product.id }}</p>
 <span class="factory-badge">{{ task.is_required?'必填任务':'待填任务' }} · 图片选填</span>
 </header>
 <section v-if="canEditShared" class="factory-card"><h2>产品参数 · 共同维护</h2><p>与设计师、运营使用同一份当前参数。直接修正并保存，不需要重新填写另一套参数。</p>
  <ProductDesignDataGrid :product-id="product.id" :initial-sku="product.sku"/>
 </section>
 <section v-else class="factory-card"><h2>当前产品参数</h2><p>当前账号没有共享编辑权限。</p><a :href="'/products/'+product.id">查看产品详情</a></section>
 <form @submit.prevent="save">
  <p class="factory-muted">以下仅用于工厂任务完成、配件、照片与证据审核。保存证据时自动读取当前共享参数，不产生第二份可编辑的参数。</p>
  <section v-if="draft" class="factory-card"><h2>已保存的证据快照</h2><p>记录 #{{draft.id}} · 参数版本 {{draft.shared_revision?.slice(0,12)??"旧记录"}}；证据快照不会覆盖已维护的当前参数。</p></section>
  <section class="factory-card">
   <div class="factory-head"><h2>包装内含物 / 配件</h2><button type="button" class="factory-btn" @click="form.accessories.push({name:'',quantity:1,unit:'个'})">＋ 添加配件</button></div>
   <p class="factory-muted">只填写销售包装中的实际配件，不将外箱和填充材料混入。</p>
   <div v-for="(part,index) in form.accessories" :key="index" class="factory-part">
    <label>名称<input v-model="part.name" maxlength="200"/></label>
    <label>数量<input v-model="part.quantity" type="number" min="0.000001" step="any"/></label>
    <label>单位<input v-model="part.unit" maxlength="32"/></label>
    <button type="button" class="factory-btn danger" @click="form.accessories.splice(index,1)">×</button>
   </div>
  </section>
  <section class="factory-card"><h2>补充说明（选填）</h2><textarea v-model="form.notes" rows="2" maxlength="5000" placeholder="来源、测量方法、异常备注"/>
   <p v-if="Object.keys(form.errors).length" class="factory-error">{{Object.values(form.errors).join('；')}}</p>
   <div class="factory-actions"><button class="factory-btn primary" type="submit" :disabled="form.processing">保存证据快照</button>
    <button class="factory-btn" type="button" :disabled="!draft||form.isDirty||missing.length>0" @click="submit">提交证据审核</button></div>
   <p v-if="form.isDirty&&draft" class="factory-muted">配件或备注有变化，请先保存证据快照，再提交。</p>
   <p v-if="missing.length" class="factory-error">证据快照有 {{missing.length}} 项必填字段未填写；请更新共享参数，再保存证据快照。</p>
   <p class="factory-muted">证据提交后锁定；当前参数仍在统一表格中维护。</p>
  </section>
 </form>
 <section v-if="draft" class="factory-card">
  <h2>测量照片（非必填）</h2><p class="factory-muted">照片可直接拍摄或选择；不上传照片也能提交审核。最多 8 张，每张不超过 10MB。</p>
  <div class="factory-actions"><input type="file" accept="image/jpeg,image/png,image/webp" @change="photo=($event.target as HTMLInputElement).files?.[0]??null"/>
   <button type="button" class="factory-btn" :disabled="!photo||uploading" @click="upload">上传照片</button></div>
  <div v-for="item in draft.media" :key="item.id"><a :href="item.url" target="_blank" rel="noopener">{{item.name}}</a></div>
 </section>
 <section v-if="history.length" class="factory-card"><h2>提交记录</h2><p v-for="h in history" :key="h.id">#{{h.id}}　{{h.status}}　{{h.review_note??''}}</p></section>
</main>
</AuthenticatedLayout>
</template>
<style scoped>
.factory-page{max-width:1000px;margin:0 auto;padding:14px 12px 40px;color:#224431}
.factory-card{background:#fff;border:1px solid #e1eae3;border-radius:10px;padding:17px;margin:0 0 12px}
.factory-card small{color:#327b58;font-weight:700}.factory-card h1{font-size:21px;margin:8px 0 3px}
.factory-card h2{font-size:15px;margin:0 0 13px}.factory-card p{font-size:12px;color:#6d8374}
.factory-badge{display:inline-block;border-radius:6px;padding:6px 9px;background:#eaf6ee;color:#26734c;font-size:11px;font-weight:700}
.factory-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:11px}
.factory-grid label,.factory-part label{display:flex;flex-direction:column;gap:5px;color:#5e7668;font-size:11px;font-weight:600}
.factory-grid b{color:#c26739}.factory-grid input,.factory-part input,textarea{border:1px solid #d6e4db;border-radius:7px;padding:9px 10px;outline:0;min-width:0;width:100%;font:inherit}
.factory-grid input:focus,.factory-part input:focus,textarea:focus{border-color:#1b815b;box-shadow:0 0 0 2px #18815b15}
.factory-part{display:grid;grid-template-columns:2fr 1fr 1fr auto;gap:9px;margin:11px 0;align-items:end}
.factory-head,.factory-actions{display:flex;align-items:center;justify-content:space-between;gap:9px;flex-wrap:wrap}
.factory-actions{justify-content:flex-start;margin-top:14px}
.factory-btn{border:1px solid #d1dfd5;background:#fff;color:#236e50;border-radius:7px;padding:9px 13px;font-size:11px;font-weight:700;cursor:pointer}
.factory-btn.primary{background:#176c4e;border-color:#176c4e;color:#fff}.factory-btn.danger{color:#a45a46}
.factory-btn:disabled{opacity:.45;cursor:not-allowed}.factory-muted{font-size:11px;color:#7d9384;line-height:1.6}
.factory-error{padding:8px;color:#ad553b;background:#fff1eb;border-radius:6px}
@media(max-width:650px){.factory-grid{grid-template-columns:repeat(2,minmax(0,1fr))}.factory-card{padding:12px}.factory-part{grid-template-columns:1.7fr .8fr .8fr auto;gap:5px}}
</style>
