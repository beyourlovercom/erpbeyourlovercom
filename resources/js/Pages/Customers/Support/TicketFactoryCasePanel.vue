<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { currentCsrfHeaders } from '../../../lib/csrfHeaders'

type Diagnosis={id:number;order_item_id:number|null;category:string;responsibility:string;symptom:string;root_cause:string|null}
type FactoryChoice={diagnosis_id:number;external_order_number:string;sku:string;issue_reason:string}
type FactoryCase={id:number;diagnosis_id:number;external_order_number:string;sku:string;issue_reason:string;replacement_quantity:number;evidence_name:string}
const props=defineProps<{ticketId:number;diagnoses:Diagnosis[];canOperate:boolean}>()
const url=computed(()=>'/ticket-os/'+props.ticketId+'/factory-cases')
const cases=ref<FactoryCase[]>([])
const choices=ref<FactoryChoice[]>([])
const diagnosis=ref<number|''>('')
const selected=computed(()=>choices.value.find(d=>d.diagnosis_id===diagnosis.value))
const quantity=ref(1)
const evidence=ref<File|null>(null)
const uploader=ref<HTMLInputElement|null>(null)
const busy=ref(false)
const loading=ref(false)
const error=ref('')
const notice=ref('')
const exportNotes=ref<Record<number,string>>({})
const exportCaseId=ref<number|null>(null)
const dirty=computed(()=>!!diagnosis.value || quantity.value!==1 || !!evidence.value || Object.values(exportNotes.value).some(n=>!!n.trim()))
defineExpose({dirty,busy})
let loadSequence=0
function reset(){diagnosis.value='';quantity.value=1;evidence.value=null;if(uploader.value)uploader.value.value=''}
async function load(){
  const target=url.value
  const sequence=++loadSequence
  loading.value=true
  error.value=''
  try{
    const r=await fetch(target,{credentials:'same-origin',redirect:'error',headers:{Accept:'application/json'}})
    if(!r.ok)throw new Error('无法读取补产品记录，请刷新后重试。')
    const data=await r.json()
    if(url.value===target && sequence===loadSequence){cases.value=data.cases;choices.value=data.choices??[]}
  }catch(e){if(url.value===target && sequence===loadSequence){choices.value=[];error.value=(e as Error).message}}
  finally{if(url.value===target && sequence===loadSequence)loading.value=false}
}
watch(url,()=>{cases.value=[];choices.value=[];notice.value='';busy.value=false;exportNotes.value={};exportCaseId.value=null;reset();void load()},{immediate:true})
watch(()=>props.diagnoses,()=>{void load()})
async function submit(){
  if(!evidence.value || !selected.value || busy.value || loading.value)return
  const target=url.value
  const body=new FormData()
  body.append('diagnosis_id',String(diagnosis.value))
  body.append('replacement_quantity',String(quantity.value))
  body.append('evidence',evidence.value)
  busy.value=true;error.value='';notice.value=''
  try{
    const r=await fetch(target,{method:'POST',body,credentials:'same-origin',redirect:'error',
      headers:{Accept:'application/json',...currentCsrfHeaders()}})
    const data=await r.json()
    if(!r.ok)throw new Error((Object.values(data.errors??{}).flat()[0] as string | undefined)??data.message??'保存失败。')
    if(url.value===target){reset();await load();notice.value=data.created?'已登记，问题原因已追加到订单备注。':'这笔之前已登记，没有重复追加备注。'}
  }catch(e){if(url.value===target)error.value=(e as Error).message||'保存失败。'}
  finally{if(url.value===target)busy.value=false}
}
async function downloadFactoryWorkbook(caseId:number) {
  if(exportCaseId.value!==null)return
  const target=url.value
  exportCaseId.value=caseId
  error.value=''
  try {
    const r=await fetch(target+'/'+caseId+'/export',{
      method:'POST', credentials:'same-origin', redirect:'error',
      headers:{'Content-Type':'application/json', Accept:'application/json', ...currentCsrfHeaders()},
      body:JSON.stringify({factory_details:exportNotes.value[caseId]??''}),
    })
    if(!r.ok){
      const body=await r.json()
      throw new Error(body.errors?.factory_details?.[0]??'无法下载工厂售后登记表。')
    }
    if(url.value!==target)return
    const href=URL.createObjectURL(await r.blob())
    const link=document.createElement('a')
    link.href=href
    link.download='factory-after-sales.xlsx'
    link.click()
    window.setTimeout(()=>URL.revokeObjectURL(href),1000)
  }catch(e){if(url.value===target)error.value=(e as Error).message||'下载失败。'}
  finally{if(url.value===target)exportCaseId.value=null}
}
</script>

<template>
<article class="erp-form-card">
  <h2 class="erp-form-card-title">中国工厂补产品</h2>
  <p>登记补产品，不记赔偿金额。订单号、SKU 和问题原因取自关联订单和工单诊断。</p>
  <form v-if="canOperate && choices.length" class="factory-fields" @submit.prevent="submit">
    <label>问题记录
      <select v-model="diagnosis" required class="erp-select">
        <option disabled value="">选择已绑定商品的工单诊断</option>
        <option v-for="d in choices" :key="d.diagnosis_id" :value="d.diagnosis_id">{{ d.issue_reason }}</option>
      </select>
    </label>
    <dl v-if="selected" class="factory-preview" aria-label="补产品登记预览">
      <div><dt>原客户订单号</dt><dd>{{selected.external_order_number}}</dd></div>
      <div><dt>SKU</dt><dd>{{selected.sku}}</dd></div>
      <div><dt>工单问题原因</dt><dd>{{selected.issue_reason}}</dd></div>
    </dl>
    <label>补产品数量 <input v-model.number="quantity" class="erp-input" type="number" min="1" step="1" required></label>
    <label>问题证据（最多 10 MiB） <input ref="uploader" class="erp-input" type="file" accept=".jpg,.jpeg,.png,.webp,.pdf,.mp4,.mov" required @change="evidence=($event.target as HTMLInputElement).files?.[0]??null"></label>
    <div><button class="erp-btn erp-btn-primary" :disabled="busy || loading || !selected">{{busy?'保存中…':'登记工厂补产品'}}</button></div>
  </form>
  <p v-else-if="canOperate && !loading && !cases.length">请先登记一条关联原始订单商品的问题诊断。</p>
  <p v-if="loading">读取中…</p>
  <p v-if="error" role="alert" class="erp-field-error">{{error}}</p>
  <p v-if="notice" role="status">{{notice}}</p>
  <a v-if="cases.length" :href="url+'/export-csv'" class="erp-btn erp-btn-secondary">下载本工单工厂质量 CSV</a>
  <p v-if="cases.length" class="text-sm">CSV 按订单和 SKU 汇总，未登记赔偿结果留空。对外文件只含故障分类与证据登记号，原始证据仍在此页由人工核对下载。</p>
  <div v-for="row in cases" :key="row.id" class="factory-case">
    <strong>{{row.external_order_number}} · {{row.sku}} × {{row.replacement_quantity}}</strong>
    <p>{{row.issue_reason}}</p>
    <a :href="url+'/'+row.id+'/evidence'">下载证据：{{row.evidence_name}}</a>
    <form class="factory-export" @submit.prevent="downloadFactoryWorkbook(row.id)">
      <label>工厂可见的问题明细（选填）
        <textarea v-model="exportNotes[row.id]" class="erp-textarea" rows="2" maxlength="240" placeholder="留空则使用故障分类；请勿填写姓名、地址或联系方式。"></textarea>
      </label>
      <button type="submit" class="erp-btn erp-btn-secondary" :disabled="exportCaseId!==null">
        {{exportCaseId===row.id?'生成中…':'下载工厂售后登记表'}}
      </button>
      <small>仅写入下载文件，不保存、不自动发送。</small>
    </form>
  </div>
</article>
</template>

<style scoped>
.factory-fields,.factory-fields label{display:grid;gap:6px}.factory-fields{margin-bottom:12px}.factory-preview{display:grid;gap:6px;margin:0;padding:10px;background:#f6f8f9;overflow-wrap:anywhere}.factory-preview div{display:grid;grid-template-columns:7rem 1fr;gap:6px}.factory-preview dt{font-weight:600}.factory-preview dd{margin:0}.factory-export,.factory-export label{display:grid;gap:6px}.factory-export{margin-top:8px;justify-items:start}.factory-export label{width:100%}.factory-case{border-top:1px solid #dfe5e7;padding-top:8px;margin-top:10px;overflow-wrap:anywhere}
</style>
