<script setup lang="ts">
import { computed, ref } from 'vue'
import { Head, Link, router, useForm } from '@inertiajs/vue3'
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue'
type RecordRow = {
 id:number; department:string; ordered_on:string; product_name:string; material_number:string;
 monthly_average:string|null; order_quantity:number; remark:string|null; business_received_on:string|null;
 progress:string; revision:number
}
type Filters = { department:string; progress:string; search:string }
type Page = { data:RecordRow[]; total:number; current_page:number; last_page:number; prev_page_url:string|null; next_page_url:string|null }
const props=defineProps<{records:Page; filters:Filters; departments:string[]; progressLabels:Record<string,string>; canEdit:boolean; today:string}>()
const filters=ref({...props.filters})
const editing=ref<number|null>(null)
const showForm=ref(false)
const form=useForm({
 department:'007',ordered_on:props.today,product_name:'',material_number:'',monthly_average:'',
 order_quantity:1,remark:'',business_received_on:'',progress_status:'ordered',revision:1,
})
const downloadUrl=computed(()=>{
 const q=new URLSearchParams(Object.entries(props.filters).filter(([,v])=>v))
 return '/logistics/restock/records/export'+(q.size?'?'+q.toString():'')
})
const colors:Record<string,string>={ordered:'blue',communicating:'amber',production:'purple',received:'green'}
const progressClass=(p:string)=>colors[p]??'gray'
function search(){router.get('/logistics/restock/records',filters.value,{preserveState:true,preserveScroll:true,replace:true})}
function resetFilters(){filters.value={department:'',progress:'',search:''};search()}
function open(row?:RecordRow){
 if(!props.canEdit)return
 form.clearErrors();form.reset();editing.value=row?.id??null
 if(row)Object.assign(form,{department:row.department,ordered_on:row.ordered_on,product_name:row.product_name,material_number:row.material_number,monthly_average:row.monthly_average??'',order_quantity:row.order_quantity,remark:row.remark??'',business_received_on:row.business_received_on??'',progress_status:row.progress,revision:row.revision})
 showForm.value=true
}
const progressError=computed(()=>(form.errors as Record<string,string>).progress)
function save(){
 form.transform(({progress_status,...data})=>({...data,progress:progress_status}))
 const options={preserveScroll:true,onSuccess:()=>{showForm.value=false;form.reset()}}
 if(editing.value===null)form.post('/logistics/restock/records',options)
 else form.patch('/logistics/restock/records/'+editing.value,options)
}
</script>
<template>
 <Head title="备货记录"/>
 <AuthenticatedLayout title="备货记录" :breadcrumbs="['物流','备货','备货记录']">
  <div class="restock-records">
   <div class="header"><div><Link class="back" href="/logistics/restock">‹ 返回备货跟踪</Link><h1>备货记录</h1><p>人工登记下单与入库进度；不自动调整仓库库存或发货状态。</p></div><div class="actions"><a class="btn" :href="downloadUrl">↓ 下载备货记录</a><button v-if="canEdit" type="button" class="btn primary" @click="open()">＋ 新增备货记录</button></div></div>
   <section class="panel">
    <form class="toolbar" @submit.prevent="search"><input v-model="filters.search" placeholder="搜索产品名、物料号" aria-label="搜索产品名、物料号"><select v-model="filters.department" aria-label="下单部门"><option value="">全部部门</option><option v-for="dept in departments" :key="dept" :value="dept">{{dept}}</option></select><select v-model="filters.progress" aria-label="备货进度"><option value="">全部进度</option><option v-for="(label,key) in progressLabels" :key="key" :value="key">{{label}}</option></select><button class="btn" type="submit">搜索</button><button class="btn" type="button" @click="resetFilters">清除</button></form>
    <div class="table-scroll"><table><thead><tr><th>下单部门</th><th>下单时间</th><th>产品名</th><th>物料号</th><th class="number">月均（含分销）</th><th class="number">下单数量</th><th>备注</th><th>商务入库时间</th><th>备货进度</th><th v-if="canEdit">操作</th></tr></thead>
    <tbody><tr v-for="row in records.data" :key="row.id"><td><span class="dept">{{row.department}}</span></td><td>{{row.ordered_on}}</td><td class="product">{{row.product_name}}</td><td class="material">{{row.material_number}}</td><td class="number">{{row.monthly_average??'—'}}</td><td class="number strong">{{row.order_quantity.toLocaleString('zh-CN')}}</td><td class="remark">{{row.remark||'—'}}</td><td>{{row.business_received_on||'—'}}</td><td><span :class="['tag',progressClass(row.progress)]">{{progressLabels[row.progress]??row.progress}}</span></td><td v-if="canEdit"><button type="button" class="link" @click="open(row)">编辑</button></td></tr><tr v-if="records.data.length===0"><td :colspan="canEdit?10:9" class="empty">暂无备货记录{{canEdit?'，可从右上角新增。':'。'}}</td></tr></tbody></table></div>
    <footer class="foot"><span>共 {{records.total}} 条记录 · 按下单时间倒序</span><div class="actions"><Link v-if="records.prev_page_url" class="btn" :href="records.prev_page_url">上一页</Link><span>第 {{records.current_page}} / {{records.last_page}} 页</span><Link v-if="records.next_page_url" class="btn" :href="records.next_page_url">下一页</Link></div></footer>
   </section>
   <div v-if="showForm" class="overlay" @click.self="!form.processing&&(showForm=false)">
    <form class="editor" role="dialog" aria-modal="true" aria-labelledby="restock-record-form-title" @submit.prevent="save">
     <header class="modal-heading"><h2 id="restock-record-form-title">{{editing===null?'新增备货记录':'编辑备货记录'}}</h2><button class="link" type="button" :disabled="form.processing" @click="showForm=false" aria-label="关闭">×</button></header>
     <p v-if="form.errors.revision" class="error">{{form.errors.revision}}</p>
     <fieldset :disabled="form.processing" class="fields">
      <label>下单部门<select v-model="form.department" required><option v-for="dept in departments" :key="dept" :value="dept">{{dept}}</option></select><small v-if="form.errors.department">{{form.errors.department}}</small></label>
      <label>下单时间<input v-model="form.ordered_on" type="date" required><small v-if="form.errors.ordered_on">{{form.errors.ordered_on}}</small></label>
      <label class="wide">产品名<input v-model="form.product_name" required maxlength="255" placeholder="输入产品名称"><small v-if="form.errors.product_name">{{form.errors.product_name}}</small></label>
      <label>物料号<input v-model="form.material_number" required maxlength="128" placeholder="输入物料号"><small v-if="form.errors.material_number">{{form.errors.material_number}}</small></label>
      <label>月均（含分销）<input v-model="form.monthly_average" maxlength="32" placeholder="例如 318 或 1500+"><small v-if="form.errors.monthly_average">{{form.errors.monthly_average}}</small></label>
      <label>下单数量<input v-model.number="form.order_quantity" type="number" min="1" step="1" required><small v-if="form.errors.order_quantity">{{form.errors.order_quantity}}</small></label>
      <label>商务入库时间<input v-model="form.business_received_on" type="date"><small v-if="form.errors.business_received_on">{{form.errors.business_received_on}}</small></label>
      <label>备货进度<select v-model="form.progress_status" required><option v-for="(label,key) in progressLabels" :key="key" :value="key">{{label}}</option></select><small v-if="progressError">{{progressError}}</small></label>
      <label class="wide">备注<textarea v-model="form.remark" rows="3" maxlength="2000" placeholder="如加急、分批入库等"/><small v-if="form.errors.remark">{{form.errors.remark}}</small></label>
     </fieldset>
     <footer class="modal-footer"><button class="btn" type="button" :disabled="form.processing" @click="showForm=false">取消</button><button class="btn primary" type="submit" :disabled="form.processing">{{form.processing?'保存中…':'保存记录'}}</button></footer>
    </form>
   </div>
  </div>
 </AuthenticatedLayout>
</template>
<style scoped>
.restock-records{font-size:13px;color:#263b42;min-width:0}.header,.actions,.toolbar,.foot,.modal-heading,.modal-footer{display:flex;align-items:center;gap:8px;flex-wrap:wrap}.header{justify-content:space-between;margin:8px 0 16px}.header h1{font-size:24px;font-weight:700;margin:5px 0}.header p{color:#667e85;margin:0}.back,.link{color:#087f76;text-decoration:none;border:0;background:none;cursor:pointer;font:inherit;font-weight:600}.btn{border:1px solid #a4c5c5;border-radius:7px;background:white;color:#087f76;padding:8px 12px;font:inherit;font-weight:650;text-decoration:none;cursor:pointer;white-space:nowrap}.btn.primary{background:#0b887d;color:white;border-color:#0b887d}.btn:disabled{opacity:.5;cursor:not-allowed}.panel{border:1px solid #d7e2e5;background:white;border-radius:9px;overflow:hidden}.toolbar{padding:10px;background:#f8fafb;border-bottom:1px solid #d7e2e5}.toolbar input,.toolbar select,.fields input,.fields select,.fields textarea{border:1px solid #cad8dd;border-radius:6px;padding:7px 9px;background:white;font:inherit;color:inherit;min-width:0}.toolbar input{width:230px;max-width:100%}.table-scroll{overflow:auto}table{border-collapse:collapse;width:100%;min-width:1070px;font-size:13px}th,td{border-bottom:1px solid #e0e8ea;padding:11px 10px;text-align:left;white-space:nowrap}th{background:#eef4f5;color:#415b64;font-weight:700}td.product,td.remark{white-space:normal;min-width:180px;max-width:330px;overflow-wrap:anywhere}.material{font-variant-numeric:tabular-nums}.number{text-align:right;font-variant-numeric:tabular-nums}.strong{font-weight:700}.dept{font-weight:700;color:#0e7771}.tag{display:inline-block;padding:3px 8px;border-radius:5px;font-weight:600}.blue{background:#e7f1fe;color:#315f9b}.amber{background:#fff2d7;color:#9a650b}.purple{background:#f0eaff;color:#6a4bb1}.green{background:#e3f5e8;color:#267a47}.gray{background:#edf1f3;color:#52666e}.empty{text-align:center;padding:35px;color:#819399}.foot{justify-content:space-between;background:#fafcfc;padding:10px;color:#5a747c}.overlay{position:fixed;inset:0;background:#18373a66;z-index:50;display:flex;align-items:center;justify-content:center;padding:15px}.editor{width:min(680px,100%);background:white;border-radius:10px;box-shadow:0 12px 50px #062c3933;max-height:90vh;overflow:auto}.modal-heading,.modal-footer{justify-content:space-between;padding:15px 20px;border-bottom:1px solid #e0e8ea}.modal-heading h2{font-size:18px;margin:0}.modal-heading .link{font-size:24px}.fields{border:0;padding:18px 20px;display:grid;grid-template-columns:1fr 1fr;gap:15px}.fields label{display:flex;flex-direction:column;gap:5px;font-weight:600}.fields .wide{grid-column:1/-1}.fields small,.error{color:#a93d33}.error{padding:0 20px}.modal-footer{border-bottom:0;border-top:1px solid #e0e8ea;justify-content:flex-end}@media(max-width:650px){.header{align-items:flex-start}.fields{grid-template-columns:1fr}.fields .wide{grid-column:auto}.toolbar input{width:100%}.toolbar select{flex:1}.foot{gap:8px}}
</style>
