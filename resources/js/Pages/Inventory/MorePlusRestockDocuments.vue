<script setup lang="ts">
import axios from 'axios'
import { onMounted, ref } from 'vue'
const props=defineProps<{orderId:number;canOperate:boolean}>()
const base='/logistics/independent-restock/'+props.orderId
type State={bound:boolean;inbound_no:string|null;label_ready:boolean;create_enabled:boolean;carton_read_enabled:boolean;blue:string|null;preview_jobs_enabled:boolean}
type SkuRow={sku:string;qty:number;status:string;sku_id:string|null;registration_missing?:string[];registration_defaults?:Record<string,unknown>;registration_defaults_hash?:string;registration_claim?:string|null}
type Preview={snapshot_hash:string;payload_hash:string|null;sku_rows:SkuRow[];existing:{inbound_no:string;inbound_id:string;status:string}[];carton_read_enabled:boolean;create_enabled?:boolean;reference?:string;inbound_claim?:string|null}
const state=ref<State|null>(null),preview=ref<Preview|null>(null),busy=ref(false),error=ref(''),notice=ref(''),ack=ref(false)
const selectedSku=ref<SkuRow|null>(null), profile=ref<Record<string,string|number|boolean>>({}),confirmation=ref('')
const labels:Record<string,string>={missing:'缺少商品',inactive:'商品冻结',catalog_active:'目录存在，仓库审核待核实',warehouse_listed:'目录含目标仓',alias_conflict:'SKU 映射冲突',case_conflict:'大小写冲突，需仓库核实',warehouse_approved:'仓库审核通过'}
async function load(){state.value=(await axios.get(base+'/moreplus-inbound',{headers:{Accept:'application/json'}})).data}
async function run(fn:()=>Promise<void>){if(busy.value)return;busy.value=true;error.value='';notice.value='';try{await fn()}catch(e){error.value=axios.isAxiosError(e)?e.response?.data?.errors?.inbound?.[0]||e.response?.data?.message||'操作失败':'操作失败'}finally{busy.value=false}}
function check(){return run(async()=>{preview.value=null;ack.value=false;selectedSku.value=null;confirmation.value='';preview.value=(await axios.post(base+'/moreplus-inbound/preview',{}, {headers:{Accept:'application/json'}})).data})}
function selectSku(row:SkuRow){selectedSku.value=row;profile.value={};confirmation.value='';ack.value=false}
function skuFields(){const f=[...(selectedSku.value?.registration_missing??[])];if(profile.value.batteryFlag===true&&!f.includes('batteryType'))f.push('batteryType');return f}
function registerSku(){return run(async()=>{const r=selectedSku.value;if(!r||!preview.value?.create_enabled||r.registration_claim||confirmation.value!==r.sku||!ack.value||!r.registration_defaults_hash)return;await axios.post(base+'/moreplus-inbound/sku-register',{snapshot_hash:preview.value.snapshot_hash,defaults_hash:r.registration_defaults_hash,sku:r.sku,confirmation:confirmation.value,profile:profile.value,acknowledged:true},{headers:{Accept:'application/json'}});preview.value=null;selectedSku.value=null;ack.value=false;confirmation.value='';notice.value='已提交一次，等待仓库审核；不得重复提交。'})}
function submitInbound(){return run(async()=>{const p=preview.value;if(!p?.create_enabled||!p.payload_hash||p.existing.length||p.inbound_claim||confirmation.value!==p.reference||!ack.value||p.sku_rows.some(r=>r.status!=='warehouse_approved'))return;await axios.post(base+'/moreplus-inbound/submit',{snapshot_hash:p.snapshot_hash,payload_hash:p.payload_hash,confirmation:confirmation.value,acknowledged:true},{headers:{Accept:'application/json'}});preview.value=null;ack.value=false;confirmation.value='';notice.value='已提交一次；请重新核对并下载官方 PDF，不得重复创建。'})}
function bind(){return run(async()=>{if(!preview.value?.payload_hash||!ack.value)return;await axios.post(base+'/moreplus-inbound/bind',{snapshot_hash:preview.value.snapshot_hash,payload_hash:preview.value.payload_hash,acknowledged:true},{headers:{Accept:'application/json'}});await load();notice.value='已核对正式原件并关联已有入库单；未创建仓库入库。';preview.value=null;ack.value=false})}
function blue(){return run(async()=>{await axios.post(base+'/moreplus-inbound/blue',{}, {headers:{Accept:'application/json'}});await load();notice.value='测试蓝标任务已提交，请刷新状态。'})}
function download(kind:'carton'|'download'){return run(async()=>{const r=await axios.post(base+'/moreplus-inbound/'+kind,{}, {responseType:'blob',headers:{Accept:'application/json'}});if(r.status===202){notice.value='蓝标尚未完成，请稍后刷新。';return}const url=URL.createObjectURL(r.data);const a=document.createElement('a');a.href=url;a.download='MOREPLUS-TEST-ONLY-'+props.orderId+(kind==='carton'?'-official.pdf':'.zip');a.click();URL.revokeObjectURL(url)})}
onMounted(()=>run(load))
</script>
<template>
 <section class="mvp-card restock-summary">
  <h2>MorePlus 美西仓 · 备货资料</h2>
  <p>验收模式 · 官方箱唛优先 · {{state?.create_enabled?"仅授权备货单可提交一次":"新入库创建未启用"}}</p>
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
   <p>已有精确业务编号入库单：{{preview.existing.length?preview.existing.map(x=>x.inbound_no).join(', '):'无'}}。{{preview.create_enabled?"仅授权备货单可提交一次":"新入库创建未启用"}}。<span v-if="preview.inbound_claim">提交记录：{{preview.inbound_claim}}，只可核对，不得重发。</span></p>
   <table><thead><tr><th>SKU</th><th>数量</th><th>核对状态</th></tr></thead><tbody><tr v-for="r in preview.sku_rows" :key="r.sku"><td>{{r.sku}}</td><td>{{r.qty}}</td><td>{{labels[r.status]??r.status}}<small v-if="r.registration_missing?.length"> · 缺少：{{r.registration_missing.join('、')}}</small><span v-if="r.registration_claim"> · 提交记录：{{r.registration_claim}}</span><button v-if="canOperate&&preview.create_enabled&&!preview.existing.length&&!preview.inbound_claim&&r.status==='missing'&&!r.registration_claim" class="mvp-button" :disabled="busy" @click="selectSku(r)">补齐注册资料</button></td></tr></tbody></table>
   <section v-if="selectedSku&&preview.create_enabled">
    <h3>新 SKU 注册：{{selectedSku.sku}}</h3>
    <p>已有 ERP 字段自动带入，只填写缺失字段。此操作会真实创建仓库商品，提交后不允许重复。</p>
    <p v-for="(value,key) in selectedSku.registration_defaults" :key="String(key)"><small v-if="value!==null">{{key}}：{{value}}</small></p>
    <label v-for="field in skuFields()" :key="field" class="mp-field">{{field}}
     <select v-if="field==='type'" v-model="profile[field]"><option :value="1">单个产品</option></select>
     <select v-else-if="field==='shippingType'" v-model="profile[field]"><option :value="1">直接运输</option><option :value="2">仓库另行打包</option></select>
     <select v-else-if="field==='batteryFlag'" v-model="profile[field]"><option :value="true">含电池</option><option :value="false">不含电池</option></select>
     <select v-else-if="field==='batteryType'" v-model="profile[field]"><option value="1">锂离子电池单独</option><option value="2">锂离子电池与设备同包装</option><option value="3">锂离子电池装在设备中</option><option value="4">锂金属电池单独</option><option value="5">锂金属电池与设备同包装</option><option value="6">锂金属电池装在设备中</option></select>
     <input v-else-if="field==='skuNameEN'" v-model="profile[field]" type="text">
     <input v-else v-model.number="profile[field]" type="number" min="0" :step="field.startsWith('weight')?1:0.001">
    </label>
    <label class="mp-field">输入完整 SKU 确认 <input v-model="confirmation"></label>
    <label><input v-model="ack" type="checkbox"> 确认真实注册且不重复提交</label>
    <button class="mvp-button mvp-button-primary" :disabled="busy||confirmation!==selectedSku.sku||!ack||skuFields().some(f=>profile[f]===undefined||profile[f]==='')" @click="registerSku">确认注册一次</button>
    <button class="mvp-button" @click="selectedSku=null;ack=false;confirmation=''">取消</button>
   </section>
   <section v-else-if="canOperate&&preview.create_enabled&&!preview.inbound_claim&&!preview.existing.length&&preview.payload_hash&&preview.sku_rows.every(r=>r.status==='warehouse_approved')">
    <label class="mp-field">输入完整备货单号确认 <input v-model="confirmation"></label>
    <label><input v-model="ack" type="checkbox"> 确认按冻结 V2 真实创建入库，不重复提交</label>
    <button class="mvp-button mvp-button-primary" :disabled="busy||!ack||confirmation!==preview.reference" @click="submitInbound">确认创建入库一次</button>
   </section>
   <template v-if="preview.existing.length===1&&preview.payload_hash&&preview.carton_read_enabled&&!state?.bound">
    <label><input v-model="ack" type="checkbox"> 确认仅关联已有仓库入库单，不新建</label>
    <button class="mvp-button mvp-button-primary" :disabled="busy||!ack" @click="bind">核对官方 PDF 并关联</button>
   </template>
   <p v-else-if="!preview.carton_read_enabled">官方 PDF 下载尚未启用。</p>
  </div>
 </section>
</template>
<style scoped>
.mp-field{display:flex;flex-wrap:wrap;gap:8px;margin:6px 0}.mp-actions{display:flex;flex-wrap:wrap;gap:8px;margin-top:12px}.mp-preview{margin-top:12px;overflow:auto}.mp-preview table{width:100%;border-collapse:collapse}.mp-preview th,.mp-preview td{text-align:left;padding:6px;border-bottom:1px solid var(--mvp-border,#ddd)}
</style>
