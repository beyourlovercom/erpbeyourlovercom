<script setup lang="ts">
import {ref,onMounted,onBeforeUnmount} from 'vue'
import axios from 'axios'
const props=defineProps<{orderId:number;canOperate:boolean;transportMode:string|null}>()
const base='/logistics/independent-restock/'+props.orderId+'/ca-inbound'
type State={inbound:{status:string;consignment_no?:string;remote_status?:string;label_ready:boolean};blue?:{status:string;status_label?:string;progress_percent?:number;status_detail?:string}|null}
type Preview={snapshot_hash:string;payload_hash:string;existing_consignment_no?:string|null;payload:{ref_no:string;total_weight:number;total_volume:number;transport_type:string;iconsignment_sku:{box_no:string;sku_code:string;plan_qty:number}[]}}
const state=ref<State|null>(null),preview=ref<Preview|null>(null),ack=ref(false),existing=ref(''),transport=ref(''),busy=ref(false),error=ref(''),notice=ref('')
let stopped=false,timer:ReturnType<typeof setTimeout>|null=null,wake:(()=>void)|null=null
const aborter=new AbortController()
function sleep(ms:number){return new Promise<void>(resolve=>{wake=resolve;timer=setTimeout(()=>{timer=null;wake=null;resolve()},ms)})}
const readable:Record<string,string>={
 CA_INBOUND_CREATE_DISABLED:'新建仓库入库暂未启用；可先核对关联已有正式入库号。',
 CA_INBOUND_SKU_UNVERIFIED:'存在尚未审核的仓库 SKU 映射，请先维护产品仓库 SKU。',
 CA_INBOUND_SKU_MAPPING_CHANGED:'仓库 SKU 映射已经变化，请核对 V2 快照。',
 CA_INBOUND_DIMENSIONS_REVIEW_REQUIRED:'实际箱重或尺寸不完整/异常，请先核对 V2。',
 CA_INBOUND_TRANSPORT_REQUIRED:'请填写真实运输方式。',
 CA_TRANSPORT_UNCERTAIN:'仓库请求结果待核实，请刷新仓库状态，不要重复创建。',
 CA_LABEL_FALLBACK_APPROVAL_REQUIRED:'ERP 备用箱唛尚未通过仓库实物验收。',
 CA_SKU_LABEL_APPROVAL_REQUIRED:'仓库 SKU 标签尚未通过实物打印验收。',
 CA_BLUE_JOB_FAILED:'蓝标任务失败，请技术人员核查。'
}
async function message(e:unknown):Promise<string>{
 if(axios.isAxiosError(e)){let d=e.response?.data;if(d instanceof Blob){try{d=JSON.parse(await d.text())}catch{d=null}}const m=Object.values(d?.errors??{}).flat().join('；')||d?.message||'操作失败，请刷新后重试。';return readable[m]||m}
 return e instanceof Error?e.message:'操作失败。'
}
async function refresh(){const r=await axios.get<State>(base+'/documents',{signal:aborter.signal});if(!stopped)state.value=r.data}
onMounted(async()=>{try{await refresh()}catch(e){if(!stopped)error.value=await message(e)}})
onBeforeUnmount(()=>{stopped=true;aborter.abort();if(timer)clearTimeout(timer);wake?.()})
async function run(fn:()=>Promise<void>){if(busy.value||stopped)return;busy.value=true;error.value='';notice.value='';try{await fn()}catch(e){if(!stopped)error.value=await message(e)}finally{busy.value=false}}
function clearReview(){preview.value=null;ack.value=false}
function requestFields(){return {transport:transport.value||null,existing_consignment_no:existing.value.trim()||null}}
function inspect(){return run(async()=>{clearReview();const r=await axios.post<Preview>(base+'/preview',requestFields(),{signal:aborter.signal});preview.value=r.data})}
function submit(){return run(async()=>{if(!preview.value||!ack.value)return;try{await axios.post(base+'/submit',{...requestFields(),snapshot_hash:preview.value.snapshot_hash,payload_hash:preview.value.payload_hash,acknowledged:true},{signal:aborter.signal})}finally{clearReview();await refresh()}})}
function readback(){return run(async()=>{await axios.post(base+'/refresh',{}, {signal:aborter.signal});await refresh()})}
function requestBlue(){return run(async()=>{await axios.post(base+'/blue',{}, {signal:aborter.signal});await refresh();notice.value='蓝标任务已提交。';for(let i=0;i<30&&!stopped&&state.value?.blue&&['queued','claimed','running'].includes(state.value.blue.status);i++){await sleep(10000);if(stopped)return;await refresh()}if(state.value?.blue?.status==='succeeded')notice.value='蓝标已生成，可下载。';else if(state.value?.blue?.status==='failed')error.value='蓝标任务失败，请技术人员核查。'})}
async function download(kind:'carton'|'sku'|'blue'|'all'){
 return run(async()=>{
  const path=kind==='carton'?'/labels':'/documents/'+kind
  const name='restock-'+props.orderId+'-'+(kind==='carton'?'carton-labels.pdf':kind+'.zip')
  for(let i=0;i<50&&!stopped;i++){
   const r=await axios.post<Blob>(base+path,{}, {responseType:'blob',signal:aborter.signal,headers:{Accept:'application/json, application/pdf, application/zip'}})
   if(r.status===202){
    notice.value='资料正在自动准备；可稍后重新点击下载。'
    await refresh()
    const sec=Math.max(5,Math.min(30,Number(r.headers['retry-after'])||15))
    await sleep(sec*1000);continue
   }
   if(stopped)return
   const expected=kind==='carton'?'application/pdf':'application/zip'
   if(!String(r.headers['content-type']||'').includes(expected))throw new Error('返回文件类型异常，未下载。')
   const url=URL.createObjectURL(r.data);const a=document.createElement('a');a.href=url;a.download=name;document.body.appendChild(a);a.click();a.remove();setTimeout(()=>URL.revokeObjectURL(url),1000)
   notice.value='资料已准备并下载。';await refresh();return
  }
  if(!stopped)notice.value='资料尚在准备中，请稍后重新点击下载。已有任务不会重复创建。'
 })
}
</script>
<template>
 <section class="mvp-card ca-docs">
  <h2>加拿大仓 · 入库及备货资料</h2>
  <p v-if="error" role="alert" class="error">{{error}}</p><p v-if="notice" role="status">{{notice}}</p>
  <p v-if="!state">正在读取入库状态…</p>
  <template v-else>
   <p>入库状态：{{state.inbound.status==='verified'?'已核对':state.inbound.status==='not_created'?'尚未关联':state.inbound.status}} <strong>{{state.inbound.consignment_no}}</strong></p>
   <template v-if="canOperate&&state.inbound.status==='not_created'">
    <p>使用已确认 V2 PL 创建入库单；已有仓库入库单时填写正式 IC 号，可核对关联而不重复创建。</p>
    <div class="ca-actions"><label>已有入库号（可选） <input v-model="existing" :disabled="busy" maxlength="32" @input="clearReview"></label><label v-if="!['sea','air'].includes(transportMode??'')">运输方式 <select v-model="transport" :disabled="busy" @change="clearReview"><option value="">请选择</option><option value="S">海运</option><option value="A">空运</option><option value="E">快递</option></select></label><button :disabled="busy" @click="inspect">核对入库资料</button></div>
    <div v-if="preview" class="ca-preview"><p>参考号 {{preview.payload.ref_no}} · {{new Set(preview.payload.iconsignment_sku.map(x=>x.box_no)).size}} 箱 · {{preview.payload.iconsignment_sku.reduce((n,x)=>n+x.plan_qty,0)}} 件 · {{preview.payload.total_weight}} kg · {{preview.payload.total_volume}} m³</p><p v-if="preview.existing_consignment_no">将关联既有入库单 {{preview.existing_consignment_no}}。</p><label><input v-model="ack" type="checkbox" :disabled="busy"> 已确认本次实际装箱及入库资料</label><button :disabled="busy||!ack" @click="submit">确认提交 / 关联入库</button></div>
   </template>
   <button v-if="canOperate&&state.inbound.status!=='not_created'" :disabled="busy" @click="readback">刷新仓库状态</button>
   <template v-if="state.inbound.status==='verified'">
    <p>蓝标：{{state.blue?.status_detail||state.blue?.status_label||'尚未生成'}} <span v-if="state.blue?.progress_percent!=null">{{state.blue.progress_percent}}%</span></p>
    <div v-if="canOperate" class="ca-actions">
     <a :href="'/logistics/independent-restock/'+orderId+'/versions/2/download'">下载最终 PI / PL</a>
     <button :disabled="busy" @click="download('carton')">下载箱唛 PDF</button>
     <button :disabled="busy" @click="download('sku')">下载仓库 SKU 标签</button>
     <button v-if="!state.blue" :disabled="busy" @click="requestBlue">生成蓝标</button>
     <button :disabled="busy" @click="download('blue')">下载蓝标（9.4）</button>
     <button class="mvp-button mvp-button-primary" :disabled="busy" @click="download('all')">下载完整备货 ZIP</button>
    </div>
    <p>箱唛自动选择官方文件或 ERP 生成版；商品标签每 SKU 一份，打印数量见 ZIP 清单。</p>
   </template>
  </template>
 </section>
</template>
<style scoped>
.ca-docs{padding:16px;margin:12px 0}.ca-docs h2{margin-bottom:10px;font-weight:600}.ca-actions{display:flex;flex-wrap:wrap;gap:12px;align-items:center;margin:10px 0}.ca-actions button,.ca-preview button{border:1px solid #b7c1c6;border-radius:6px;padding:7px 12px}.ca-preview{padding:12px;border:1px solid #d5dadf;border-radius:8px}.ca-preview button{margin-left:12px}.error{color:#b91c1c}.ca-actions input,.ca-actions select{border:1px solid #aeb8bf;border-radius:5px;padding:6px}
</style>
