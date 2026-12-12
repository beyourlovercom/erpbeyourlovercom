<script setup lang="ts">
import axios from 'axios'
import { onMounted, ref } from 'vue'
const props=defineProps<{orderId:number;canOperate:boolean}>()
const base='/logistics/independent-restock/'+props.orderId
type State={bound:boolean;inbound_no:string|null;label_ready:boolean;create_enabled:boolean;carton_read_enabled:boolean;blue:string|null;preview_jobs_enabled:boolean}
type Preview={snapshot_hash:string;payload_hash:string|null;sku_rows:{sku:string;qty:number;status:string;sku_id:string|null}[];existing:{inbound_no:string;inbound_id:string;status:string}[];carton_read_enabled:boolean}
const state=ref<State|null>(null),preview=ref<Preview|null>(null),busy=ref(false),error=ref(''),notice=ref(''),ack=ref(false)
const labels:Record<string,string>={missing:'缺少商品',inactive:'商品冻结',catalog_active:'目录存在，仓库审核待核实',warehouse_listed:'目录含目标仓',alias_conflict:'SKU 映射冲突'}
async function load(){state.value=(await axios.get(base+'/moreplus-inbound',{headers:{Accept:'application/json'}})).data}
async function run(fn:()=>Promise<void>){if(busy.value)return;busy.value=true;error.value='';notice.value='';try{await fn()}catch(e){error.value=axios.isAxiosError(e)?e.response?.data?.errors?.inbound?.[0]||e.response?.data?.message||'操作失败':'操作失败'}finally{busy.value=false}}
function check(){return run(async()=>{preview.value=null;ack.value=false;preview.value=(await axios.post(base+'/moreplus-inbound/preview',{}, {headers:{Accept:'application/json'}})).data})}
function bind(){return run(async()=>{if(!preview.value?.payload_hash||!ack.value)return;await axios.post(base+'/moreplus-inbound/bind',{snapshot_hash:preview.value.snapshot_hash,payload_hash:preview.value.payload_hash,acknowledged:true},{headers:{Accept:'application/json'}});await load();notice.value='已核对正式原件并关联已有入库单；未创建仓库入库。';preview.value=null;ack.value=false})}
function blue(){return run(async()=>{await axios.post(base+'/moreplus-inbound/blue',{}, {headers:{Accept:'application/json'}});await load();notice.value='测试蓝标任务已提交，请刷新状态。'})}
function download(kind:'carton'|'download'){return run(async()=>{const r=await axios.post(base+'/moreplus-inbound/'+kind,{}, {responseType:'blob',headers:{Accept:'application/json'}});if(r.status===202){notice.value='蓝标尚未完成，请稍后刷新。';return}const url=URL.createObjectURL(r.data);const a=document.createElement('a');a.href=url;a.download='MOREPLUS-TEST-ONLY-'+props.orderId+(kind==='carton'?'-official.pdf':'.zip');a.click();URL.revokeObjectURL(url)})}
onMounted(()=>run(load))
</script>
<template>
 <section class="mvp-card restock-summary">
  <h2>MorePlus 美西仓 · 备货资料</h2>
  <p>验收模式 · 官方箱唛优先 · 不创建或修改仓库入库单</p>
  <a class="mvp-button mvp-button-primary" :href="base+'/versions/2/download'">下载最终 PI / PL</a>
  <p v-if="state?.bound">已关联入库单：{{state.inbound_no}} · 蓝标：{{state.blue??'未生成'}}</p>
  <p v-if="error" role="alert">{{error}}</p><p v-if="notice" role="status">{{notice}}</p>
  <div v-if="canOperate" class="mp-actions">
   <button class="mvp-button" :disabled="busy" @click="check">核对 SKU 与已有入库单</button>
   <button class="mvp-button" :disabled="busy" @click="run(load)">刷新状态</button>
   <button class="mvp-button" :disabled="busy||!state?.bound" @click="download('carton')">下载官方箱唛（测试）</button>
   <button class="mvp-button" :disabled="busy||!state?.bound||!state.preview_jobs_enabled" @click="blue">生成测试蓝标</button>
   <button class="mvp-button mvp-button-primary" :disabled="busy||!state?.bound||!state.preview_jobs_enabled||state.blue!=='succeeded'" @click="download('download')">完整测试 ZIP</button>
  </div>
  <div v-if="preview" class="mp-preview">
   <p>已有精确业务编号入库单：{{preview.existing.length?preview.existing.map(x=>x.inbound_no).join(', '):'无'}}。新入库创建未启用。</p>
   <table><thead><tr><th>SKU</th><th>数量</th><th>核对状态</th></tr></thead><tbody><tr v-for="r in preview.sku_rows" :key="r.sku"><td>{{r.sku}}</td><td>{{r.qty}}</td><td>{{labels[r.status]??r.status}}</td></tr></tbody></table>
   <template v-if="preview.existing.length===1&&preview.payload_hash&&preview.carton_read_enabled&&!state?.bound">
    <label><input v-model="ack" type="checkbox"> 确认仅关联已有仓库入库单，不新建</label>
    <button class="mvp-button mvp-button-primary" :disabled="busy||!ack" @click="bind">核对官方 PDF 并关联</button>
   </template>
   <p v-else-if="!preview.carton_read_enabled">官方 PDF 下载尚未启用。</p>
  </div>
 </section>
</template>
<style scoped>
.mp-actions{display:flex;flex-wrap:wrap;gap:8px;margin-top:12px}.mp-preview{margin-top:12px;overflow:auto}.mp-preview table{width:100%;border-collapse:collapse}.mp-preview th,.mp-preview td{text-align:left;padding:6px;border-bottom:1px solid var(--mvp-border,#ddd)}
</style>
