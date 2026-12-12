<script setup lang="ts">
import axios from 'axios'
import {onMounted,ref} from 'vue'
const props=defineProps<{orderId:number;canOperate:boolean}>()
const base='/logistics/independent-restock/'+props.orderId
type State={create_enabled?:boolean;bound:boolean;inbound_no:string|null;documents_enabled:boolean;preview_jobs_enabled:boolean;blue:string|null}
type SkuRow={sku:string;qty:number;status:string;registration_missing?:string[];registration_defaults?:Record<string,unknown>;registration_defaults_hash?:string;registration_claim?:string|null}
type Preview={snapshot_hash:string;payload_hash:string|null;sku_rows:SkuRow[];existing:{inbound_no:string}[];documents_enabled:boolean;create_enabled?:boolean;reference?:string;inbound_claim?:string|null}
const state=ref<State|null>(null),preview=ref<Preview|null>(null),busy=ref(false),ack=ref(false),message=ref('')
const selected=ref<SkuRow|null>(null),profile=ref<Record<string,string|number>>({}),confirmation=ref(''),loose=ref(false)
const dangerousLabels=['普货（非危险品）','内置电池（不可拆）','配套电池（可拆卸）','纯电池','液体','膏体','粉末','带磁']
const labels:Record<string,string>={approved:'商品审核通过',not_approved:'商品未审核通过',missing:'缺少商品',case_conflict:'大小写冲突',alias_conflict:'映射冲突',excluded:'不在本仓商品范围'}
async function load(){state.value=(await axios.get(base+'/de-inbound',{headers:{Accept:'application/json'}})).data}
async function run(fn:()=>Promise<void>){if(busy.value)return;busy.value=true;message.value='';try{await fn()}catch(e){message.value=axios.isAxiosError(e)?e.response?.data?.errors?.inbound?.[0]||e.response?.data?.message||'操作失败':'操作失败'}finally{busy.value=false}}
function check(){return run(async()=>{preview.value=null;ack.value=false;selected.value=null;confirmation.value='';loose.value=false;preview.value=(await axios.post(base+'/de-inbound/preview',{}, {headers:{Accept:'application/json'}})).data})}
function selectSku(r:SkuRow){selected.value=r;profile.value={};confirmation.value='';ack.value=false;loose.value=false}
function registerSku(){return run(async()=>{const r=selected.value;const p=preview.value;if(!r||!p?.create_enabled||p.existing.length||p.inbound_claim||r.registration_claim||!r.registration_defaults_hash||confirmation.value!==r.sku||!ack.value)return;await axios.post(base+'/de-inbound/sku-register',{snapshot_hash:p.snapshot_hash,defaults_hash:r.registration_defaults_hash,sku:r.sku,confirmation:confirmation.value,profile:profile.value,acknowledged:true},{headers:{Accept:'application/json'}});preview.value=null;selected.value=null;confirmation.value='';ack.value=false;message.value='已提交一次，等待商品审核，不得重复注册。'})}
function submitInbound(){return run(async()=>{const p=preview.value;if(!p?.create_enabled||!p.payload_hash||p.existing.length||p.inbound_claim||confirmation.value!==p.reference||!ack.value||!loose.value||p.sku_rows.some(r=>r.status!=='approved'))return;await axios.post(base+'/de-inbound/submit',{snapshot_hash:p.snapshot_hash,payload_hash:p.payload_hash,confirmation:confirmation.value,acknowledged:true,loose_cartons:true},{headers:{Accept:'application/json'}});preview.value=null;confirmation.value='';ack.value=false;loose.value=false;message.value='已提交一次，请重新核对仓库回执和官方 PDF，不得重复创建。'})}
function bind(){return run(async()=>{if(!preview.value?.payload_hash||!ack.value)return;await axios.post(base+'/de-inbound/bind',{snapshot_hash:preview.value.snapshot_hash,payload_hash:preview.value.payload_hash,acknowledged:true},{headers:{Accept:'application/json'}});await load();preview.value=null;message.value='官方原件核对并关联完成，未创建仓库入库。'})}
function blue(){return run(async()=>{await axios.post(base+'/de-inbound/blue',{}, {headers:{Accept:'application/json'}});await load();message.value='蓝标测试任务已提交。'})}
function download(k:'carton'|'sku'|'download'){return run(async()=>{const r=await axios.post(base+'/de-inbound/'+k,{}, {responseType:'blob',headers:{Accept:'application/json'}});if(r.status===202){message.value='蓝标尚未完成。';return}const url=URL.createObjectURL(r.data);const a=document.createElement('a');a.href=url;a.download='DE-TEST-ONLY-'+props.orderId+'-'+k+(k==='download'?'.zip':'.pdf');a.click();URL.revokeObjectURL(url)})}
onMounted(()=>run(load))
</script>
<template>
 <section class="mvp-card restock-summary">
  <h2>德国天运仓 · 备货资料</h2>
  <p>验收模式 · 官方箱唛和商品标签优先 · {{state?.create_enabled?"仅授权订单可提交一次":"新入库创建未启用"}}</p>
  <a class="mvp-button mvp-button-primary" :href="base+'/versions/2/download'">下载最终 PI / PL</a>
  <p v-if="state?.bound">已关联：{{state.inbound_no}} · 蓝标：{{state.blue??'未生成'}}</p>
  <p v-if="message" role="status">{{message}}</p>
  <div v-if="canOperate" class="de-actions">
   <button class="mvp-button" :disabled="busy" @click="check">核对 SKU 与已有入库单</button>
   <button class="mvp-button" :disabled="busy" @click="run(load)">刷新状态</button>
   <button class="mvp-button" :disabled="busy||!state?.bound" @click="download('carton')">下载官方箱唛（测试）</button>
   <button class="mvp-button" :disabled="busy||!state?.bound" @click="download('sku')">下载官方 SKU 标签（已按数量展开）</button>
   <button class="mvp-button" :disabled="busy||!state?.bound||!state.preview_jobs_enabled" @click="blue">生成测试蓝标</button>
   <button class="mvp-button mvp-button-primary" :disabled="busy||!state?.bound||!state.preview_jobs_enabled||state.blue!=='succeeded'" @click="download('download')">完整测试 ZIP</button>
  </div>
  <div v-if="preview">
   <p>已有精确业务参考号入库单：{{preview.existing.map(x=>x.inbound_no).join(', ')||'无'}} <span v-if="preview.inbound_claim">· 提交记录：{{preview.inbound_claim}}（仅核对，不得重发）</span></p>
   <table><thead><tr><th>SKU</th><th>数量</th><th>状态</th></tr></thead><tbody><tr v-for="r in preview.sku_rows" :key="r.sku"><td>{{r.sku}}</td><td>{{r.qty}}</td><td>{{labels[r.status]??r.status}} <small v-if="r.registration_missing?.length">缺少：{{r.registration_missing.join('、')}}</small><span v-if="r.registration_claim"> · 提交记录：{{r.registration_claim}}</span><button v-if="canOperate&&preview.create_enabled&&!preview.existing.length&&!preview.inbound_claim&&r.status==='missing'&&!r.registration_claim" class="mvp-button" :disabled="busy" @click="selectSku(r)">补齐注册资料</button></td></tr></tbody></table>
   <section v-if="canOperate&&selected&&preview.create_enabled">
    <h3>新 SKU 注册：{{selected.sku}}</h3>
    <p>仅补充缺失的真实产品资料，危险品类别须据实确认，不根据电池标记猜测。</p>
    <p v-for="(value,key) in selected.registration_defaults" :key="String(key)"><small v-if="value!==null">{{key}}：{{value}}</small></p>
    <label v-for="field in selected.registration_missing" :key="field" class="de-field">{{field}}
     <select v-if="field==='dangerousCargo'" v-model="profile[field]"><option v-for="(label,i) in dangerousLabels" :key="i" :value="i+1">{{label}}</option></select>
     <input v-else-if="field==='productName'" v-model="profile[field]" type="text">
     <input v-else v-model="profile[field]" type="number" min="0.001" step="0.001">
    </label>
    <label class="de-field">输入完整 SKU 确认 <input v-model="confirmation"></label>
    <label><input v-model="ack" type="checkbox"> 确认真实注册且只提交一次</label>
    <button class="mvp-button" :disabled="busy||confirmation!==selected.sku||!ack||selected.registration_missing?.some(f=>profile[f]===undefined||profile[f]==='')" @click="registerSku">确认注册一次</button>
    <button class="mvp-button" @click="selected=null;confirmation='';ack=false">取消</button>
   </section>
   <section v-else-if="canOperate&&preview.create_enabled&&!preview.existing.length&&!preview.inbound_claim&&preview.payload_hash&&preview.sku_rows.every(r=>r.status==='approved')">
    <label class="de-field">输入完整备货单号确认 <input v-model="confirmation"></label>
    <label class="de-field"><input v-model="loose" type="checkbox"> 确认实际到仓方式为箱（非托盘、货柜或其他）</label>
    <label class="de-field"><input v-model="ack" type="checkbox"> 确认按冻结 V2 真实创建并提交仓库，不重复提交</label>
    <button class="mvp-button" :disabled="busy||!ack||!loose||confirmation!==preview.reference" @click="submitInbound">确认创建入库一次</button>
   </section>
   <template v-if="canOperate&&preview.existing.length===1&&preview.payload_hash&&preview.documents_enabled&&!state?.bound">
    <label><input v-model="ack" type="checkbox"> 确认仅关联已有入库单</label>
    <button class="mvp-button" :disabled="busy||!ack" @click="bind">核对官方 PDF 并关联</button>
   </template>
  </div>
 </section>
</template>
<style scoped>
.de-field{display:flex;gap:8px;align-items:center;margin:6px 0}.de-actions{display:flex;flex-wrap:wrap;gap:8px;margin:12px 0}table{width:100%;border-collapse:collapse}th,td{text-align:left;padding:6px;border-bottom:1px solid var(--mvp-border,#ddd)}
</style>
