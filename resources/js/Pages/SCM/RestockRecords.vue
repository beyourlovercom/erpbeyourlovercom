<script setup lang="ts">
import { computed, onBeforeUnmount, ref } from 'vue'
import { Head, Link, router, useForm } from '@inertiajs/vue3'
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue'
type RecordRow = {
 id:number; department:string; ordered_on:string; sku:string|null; product_id:number|null; material_version_id:number|null; product_name:string; material_number:string;
 monthly_average:string|null; order_quantity:number; remark:string|null; business_received_on:string|null;
 progress:string; revision:number
}
type Match = {sku:string;product_id:number;material_version_id:number|null;display_name:string;product_name:string;material_number:string|null;active:boolean;verified:boolean;exact:boolean}
type Filters = { department:string; progress:string; search:string }
type Page = { data:RecordRow[]; total:number; current_page:number; last_page:number; prev_page_url:string|null; next_page_url:string|null }
const props=defineProps<{records:Page; filters:Filters; departments:string[]; progressLabels:Record<string,string>; canEdit:boolean; today:string}>()
const filters=ref({...props.filters})
const editing=ref<number|null>(null)
const showForm=ref(false)
const form=useForm({
 department:'007',ordered_on:props.today,sku:'',product_id:null as number|null,material_version_id:null as number|null,product_name:'',material_number:'',monthly_average:'',
 order_quantity:1,remark:'',business_received_on:'',progress_status:'ordered',revision:1,
})
const matches=ref<Match[]>([])
const selectedKey=ref('')
const lookupBusy=ref(false)
const lookupError=ref('')
const lookupComplete=ref(false)
const lookupLimited=ref(false)
let lookupSequence=0
let lookupTimer:ReturnType<typeof setTimeout>|undefined
let lookupController:AbortController|null=null
const matchKey=(m:Match)=>String(m.product_id)+':'+String(m.material_version_id??'manual')
function resetLookup(){
 lookupSequence++;if(lookupTimer)clearTimeout(lookupTimer);lookupController?.abort();lookupController=null
 matches.value=[];selectedKey.value='';lookupBusy.value=false;lookupError.value='';lookupComplete.value=false;lookupLimited.value=false
}
onBeforeUnmount(resetLookup)
function applyMatch(m:Match){
 selectedKey.value=matchKey(m)
 form.sku=m.sku;form.product_id=m.product_id;form.material_version_id=m.material_version_id
 form.product_name=m.product_name;form.material_number=m.material_number??''
 form.clearErrors('sku','product_id','material_version_id','product_name','material_number')
}
function chooseMatch(){
 const m=matches.value.find(m=>matchKey(m)===selectedKey.value)
 if(m)applyMatch(m)
}
function onSkuInput(){
 resetLookup()
 form.product_id=null;form.material_version_id=null;form.product_name='';form.material_number=''
 const q=form.sku.trim()
 if(q.length<2)return
 lookupTimer=setTimeout(()=>void lookupSku(),250)
}
async function lookupSku(){
 const q=form.sku.trim();if(q.length<2)return
 if(lookupTimer)clearTimeout(lookupTimer)
 lookupController?.abort();const controller=new AbortController();lookupController=controller
 const seq=++lookupSequence
 lookupBusy.value=true;lookupError.value='';lookupComplete.value=false;lookupLimited.value=false;matches.value=[];selectedKey.value=''
 try{
  const response=await fetch('/logistics/restock/records/sku-search?'+new URLSearchParams({sku:q}),{credentials:'same-origin',headers:{Accept:'application/json'},signal:controller.signal})
  const data=await response.json()
  if(!response.ok)throw Error(data.message||'SKU 检索失败，请重试')
  if(seq!==lookupSequence||!showForm.value)return
  matches.value=data.matches??[];lookupLimited.value=Boolean(data.limited);lookupComplete.value=true
  if(matches.value.length===1&&matches.value[0].exact&&!lookupLimited.value)applyMatch(matches.value[0])
 }catch(e){if(seq===lookupSequence&&!controller.signal.aborted){lookupError.value=e instanceof Error?e.message:'SKU 检索失败'}}
 finally{if(seq===lookupSequence)lookupBusy.value=false}
}
function closeForm(){if(form.processing)return;resetLookup();showForm.value=false}
const downloadUrl=computed(()=>{
 const q=new URLSearchParams(Object.entries(props.filters).filter(([,v])=>v))
 return '/logistics/restock/records/export'+(q.size?'?'+q.toString():'')
})
const colors:Record<string,string>={ordered:'red',communicating:'blue',production:'amber',received:'green',cancelled:'gray'}
const progressClass=(p:string)=>colors[p]??'gray'
const progressMarkers:Record<string,string>={ordered:'🔴',communicating:'🔵',production:'🟡',received:'🟢',cancelled:'⚪'}
function search(){router.get('/logistics/restock/records',filters.value,{preserveState:true,preserveScroll:true,replace:true})}
function resetFilters(){filters.value={department:'',progress:'',search:''};search()}
function open(row?:RecordRow){
 if(!props.canEdit)return
 resetLookup();form.clearErrors();form.reset();editing.value=row?.id??null
 if(row)Object.assign(form,{department:row.department,ordered_on:row.ordered_on,sku:row.sku??'',product_id:row.product_id,material_version_id:row.material_version_id,product_name:row.product_name,material_number:row.material_number,monthly_average:row.monthly_average??'',order_quantity:row.order_quantity,remark:row.remark??'',business_received_on:row.business_received_on??'',progress_status:row.progress,revision:row.revision})
 showForm.value=true
}
const progressError=computed(()=>(form.errors as Record<string,string>).progress)
function save(){
 if(lookupBusy.value)return
 if(matches.value.length>0&&!selectedKey.value&&matches.value.some(m=>m.exact)){form.setError('sku','该 SKU 有多个匹配，请先选择库存产品名称。');return}
 form.transform(({progress_status,...data})=>({...data,progress:progress_status}))
 const options={preserveScroll:true,onSuccess:()=>{resetLookup();showForm.value=false;form.reset()}}
 if(editing.value===null)form.post('/logistics/restock/records',options)
 else form.patch('/logistics/restock/records/'+editing.value,options)
}
</script>
<template>
 <Head title="工厂下单"/>
 <AuthenticatedLayout title="工厂下单" :breadcrumbs="['物流','备货','工厂下单']">
  <div class="restock-records">
   <div class="header"><div><Link class="back" href="/logistics/restock">‹ 返回备货跟踪</Link><h1>工厂下单</h1><p>人工登记下单与入库进度；不自动调整仓库库存或发货状态。</p></div><div class="actions"><a class="btn" :href="downloadUrl">↓ 下载工厂下单</a><button v-if="canEdit" type="button" class="btn primary" @click="open()">＋ 新增工厂下单</button></div></div>
   <section class="panel">
    <form class="toolbar" @submit.prevent="search"><input v-model="filters.search" placeholder="搜索 SKU、产品名、物料号" aria-label="搜索 SKU、产品名、物料号"><select v-model="filters.department" aria-label="下单部门"><option value="">全部部门</option><option v-for="dept in departments" :key="dept" :value="dept">{{dept}}</option></select><select v-model="filters.progress" aria-label="备货进度" :class="['progress-select',filters.progress?progressClass(filters.progress):'']"><option value="">全部进度</option><option v-for="(label,key) in progressLabels" :key="key" :value="key" :class="progressClass(key)">{{progressMarkers[key]}} {{label}}</option></select><button class="btn" type="submit">搜索</button><button class="btn" type="button" @click="resetFilters">清除</button></form>
    <div class="table-scroll"><table><thead><tr><th>下单部门</th><th>下单时间</th><th>SKU</th><th>产品名</th><th>物料号</th><th class="number">月均（含分销）</th><th class="number">下单数量</th><th>备注</th><th>商务入库时间</th><th>备货进度</th><th v-if="canEdit">操作</th></tr></thead>
    <tbody><tr v-for="row in records.data" :key="row.id"><td><span class="dept">{{row.department}}</span></td><td>{{row.ordered_on}}</td><td class="material">{{row.sku||'—'}}</td><td class="product">{{row.product_name}}</td><td class="material">{{row.material_number}}</td><td class="number">{{row.monthly_average??'—'}}</td><td class="number strong">{{row.order_quantity.toLocaleString('zh-CN')}}</td><td class="remark">{{row.remark||'—'}}</td><td>{{row.business_received_on||'—'}}</td><td><span :class="['tag',progressClass(row.progress)]">{{progressLabels[row.progress]??row.progress}}</span></td><td v-if="canEdit"><button type="button" class="link" @click="open(row)">编辑</button></td></tr><tr v-if="records.data.length===0"><td :colspan="canEdit?11:10" class="empty">暂无工厂下单{{canEdit?'，可从右上角新增。':'。'}}</td></tr></tbody></table></div>
    <footer class="foot"><span>共 {{records.total}} 条记录 · 按下单时间倒序</span><div class="actions"><Link v-if="records.prev_page_url" class="btn" :href="records.prev_page_url">上一页</Link><span>第 {{records.current_page}} / {{records.last_page}} 页</span><Link v-if="records.next_page_url" class="btn" :href="records.next_page_url">下一页</Link></div></footer>
   </section>
   <div v-if="showForm" class="overlay" @click.self="closeForm">
    <form class="editor" role="dialog" aria-modal="true" aria-labelledby="restock-record-form-title" @submit.prevent="save">
     <header class="modal-heading"><h2 id="restock-record-form-title">{{editing===null?'新增工厂下单':'编辑工厂下单'}}</h2><button class="link" type="button" :disabled="form.processing" @click="closeForm" aria-label="关闭">×</button></header>
     <p v-if="form.errors.revision" class="error">{{form.errors.revision}}</p>
     <fieldset :disabled="form.processing" class="fields">
      <label>下单部门<select v-model="form.department" required><option v-for="dept in departments" :key="dept" :value="dept">{{dept}}</option></select><small v-if="form.errors.department">{{form.errors.department}}</small></label>
      <label>下单时间<input v-model="form.ordered_on" type="date" required><small v-if="form.errors.ordered_on">{{form.errors.ordered_on}}</small></label>
      <div class="wide sku-block">
       <label>SKU 查询<div class="sku-search"><input v-model="form.sku" :required="editing===null" maxlength="128" placeholder="输入库存 SKU，例如 TL278B" @input="onSkuInput" @keydown.enter.prevent="lookupSku"><button type="button" class="btn" :disabled="lookupBusy||form.sku.trim().length<2" @click="lookupSku">检索</button></div><small v-if="form.errors.sku">{{form.errors.sku}}</small></label>
       <p v-if="lookupBusy" class="lookup-hint" aria-live="polite">正在匹配库存产品和物料…</p>
       <p v-else-if="lookupError" class="error" role="alert">{{lookupError}}；可重试或手动填写。</p>
       <p v-else-if="lookupComplete&&!matches.length" class="lookup-hint">未找到库存 SKU，请检查拼写或手动填写产品名和物料号。</p>
       <label v-if="matches.length>1||(matches.length===1&&!matches[0].exact)">匹配库存产品名称<select v-model="selectedKey" @change="chooseMatch"><option value="">请选择对应物料版本</option><option v-for="m in matches" :key="matchKey(m)" :value="matchKey(m)">{{m.sku}} · {{m.product_name}} · {{m.material_number||'无物料号'}}{{m.active?'':'（停用）'}}</option></select><small v-if="lookupLimited" class="lookup-hint">结果较多，请输入完整 SKU。</small></label>
       <p v-if="form.product_id&&selectedKey" class="lookup-hint">已关联库存商品{{form.material_version_id?'和物料号':'，无物料号，请补充'}}。</p>
       <p v-if="form.errors.material_version_id" class="error">{{form.errors.material_version_id}}</p>
      </div>
      <label class="wide">产品名<input v-model="form.product_name" required maxlength="255" :readonly="!!form.material_version_id" placeholder="通过 SKU 自动匹配或手动输入"><small v-if="form.errors.product_name">{{form.errors.product_name}}</small></label>
      <label>物料号<input v-model="form.material_number" :readonly="!!form.material_version_id" required maxlength="128" placeholder="输入物料号"><small v-if="form.errors.material_number">{{form.errors.material_number}}</small></label>
      <label>月均（含分销）<input v-model="form.monthly_average" maxlength="32" placeholder="例如 318 或 1500+"><small v-if="form.errors.monthly_average">{{form.errors.monthly_average}}</small></label>
      <label>下单数量<input v-model.number="form.order_quantity" type="number" min="1" step="1" required><small v-if="form.errors.order_quantity">{{form.errors.order_quantity}}</small></label>
      <label>商务入库时间<input v-model="form.business_received_on" type="date"><small v-if="form.errors.business_received_on">{{form.errors.business_received_on}}</small></label>
      <label>备货进度<select v-model="form.progress_status" required aria-label="备货进度" :class="['progress-select',progressClass(form.progress_status)]"><option v-for="(label,key) in progressLabels" :key="key" :value="key" :class="progressClass(key)">{{progressMarkers[key]}} {{label}}</option></select><small v-if="progressError">{{progressError}}</small></label>
      <label class="wide">备注<textarea v-model="form.remark" rows="3" maxlength="2000" placeholder="如加急、分批入库等"/><small v-if="form.errors.remark">{{form.errors.remark}}</small></label>
     </fieldset>
     <footer class="modal-footer"><button class="btn" type="button" :disabled="form.processing" @click="closeForm">取消</button><button class="btn primary" type="submit" :disabled="form.processing||lookupBusy">{{form.processing?'保存中…':'保存记录'}}</button></footer>
    </form>
   </div>
  </div>
 </AuthenticatedLayout>
</template>
<style scoped>
.restock-records{font-size:13px;color:#263b42;min-width:0}.header,.actions,.toolbar,.foot,.modal-heading,.modal-footer{display:flex;align-items:center;gap:8px;flex-wrap:wrap}.header{justify-content:space-between;margin:8px 0 16px}.header h1{font-size:24px;font-weight:700;margin:5px 0}.header p{color:#667e85;margin:0}.back,.link{color:#087f76;text-decoration:none;border:0;background:none;cursor:pointer;font:inherit;font-weight:600}.btn{border:1px solid #a4c5c5;border-radius:7px;background:white;color:#087f76;padding:8px 12px;font:inherit;font-weight:650;text-decoration:none;cursor:pointer;white-space:nowrap}.btn.primary{background:#0b887d;color:white;border-color:#0b887d}.btn:disabled{opacity:.5;cursor:not-allowed}.panel{border:1px solid #d7e2e5;background:white;border-radius:9px;overflow:hidden}.toolbar{padding:10px;background:#f8fafb;border-bottom:1px solid #d7e2e5}.toolbar input,.toolbar select,.fields input,.fields select,.fields textarea{border:1px solid #cad8dd;border-radius:6px;padding:7px 9px;background:white;font:inherit;color:inherit;min-width:0}.toolbar input{width:230px;max-width:100%}.table-scroll{overflow:auto}table{border-collapse:collapse;width:100%;min-width:1070px;font-size:13px}th,td{border-bottom:1px solid #e0e8ea;padding:11px 10px;text-align:left;white-space:nowrap}th{background:#eef4f5;color:#415b64;font-weight:700}td.product,td.remark{white-space:normal;min-width:180px;max-width:330px;overflow-wrap:anywhere}.material{font-variant-numeric:tabular-nums}.number{text-align:right;font-variant-numeric:tabular-nums}.strong{font-weight:700}.dept{font-weight:700;color:#0e7771}.tag{display:inline-block;padding:3px 8px;border-radius:5px;font-weight:600}.red{background:#fee2e2;color:#991b1b}.blue{background:#e7f1fe;color:#245993}.amber{background:#fef3c7;color:#854d0e}.green{background:#e3f5e8;color:#166534}.gray{background:#edf1f3;color:#475569}.empty{text-align:center;padding:35px;color:#819399}.foot{justify-content:space-between;background:#fafcfc;padding:10px;color:#5a747c}.overlay{position:fixed;inset:0;background:#18373a66;z-index:50;display:flex;align-items:center;justify-content:center;padding:15px}.editor{width:min(680px,100%);background:white;border-radius:10px;box-shadow:0 12px 50px #062c3933;max-height:90vh;overflow:auto}.modal-heading,.modal-footer{justify-content:space-between;padding:15px 20px;border-bottom:1px solid #e0e8ea}.modal-heading h2{font-size:18px;margin:0}.modal-heading .link{font-size:24px}.fields{border:0;padding:18px 20px;display:grid;grid-template-columns:1fr 1fr;gap:15px}.fields label{display:flex;flex-direction:column;gap:5px;font-weight:600}.fields .wide{grid-column:1/-1}.fields small,.error{color:#a93d33}.error{padding:0 20px}.modal-footer{border-bottom:0;border-top:1px solid #e0e8ea;justify-content:flex-end}@media(max-width:650px){.header{align-items:flex-start}.fields{grid-template-columns:1fr}.fields .wide{grid-column:auto}.toolbar input{width:100%}.toolbar select{flex:1}.foot{gap:8px}}
.sku-block{display:grid;gap:8px}.sku-search{display:flex;gap:8px;align-items:center}.sku-search input{flex:1;min-width:0}.lookup-hint{font-size:12px;color:#527077;margin:2px 0}.sku-block label{min-width:0}.fields input[readonly]{background:#f0f5f5;color:#34545b}.restock-records select.progress-select.red{background:#fee2e2;color:#991b1b}.restock-records select.progress-select.blue{background:#e7f1fe;color:#245993}.restock-records select.progress-select.amber{background:#fef3c7;color:#854d0e}.restock-records select.progress-select.green{background:#e3f5e8;color:#166534}.restock-records select.progress-select.gray{background:#edf1f3;color:#475569}</style>
