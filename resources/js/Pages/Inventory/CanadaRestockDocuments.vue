<script setup lang="ts">
import {ref,computed,onMounted,onBeforeUnmount} from 'vue'
import axios from 'axios'
const props=defineProps<{orderId:number;canOperate:boolean;transportMode:string|null;testAvailable?:boolean}>()
const base='/logistics/independent-restock/'+props.orderId+'/ca-inbound'
type State={inbound:{status:string;consignment_no?:string;remote_status?:string;label_ready:boolean;sku_registration_enabled?:boolean};blue?:{status:string;status_label?:string;progress_percent?:number;status_detail?:string}|null}
type SkuProfile=Record<string,string|number|boolean|null>
type SkuRow={sku:string;product_id:number;status:string;defaults:SkuProfile}
type Preview={sku_catalog?:SkuRow[]|null;snapshot_hash:string;payload_hash:string;existing_consignment_no?:string|null;payload:{ref_no:string;total_weight:number;total_volume:number;transport_type:string;iconsignment_sku:{box_no:string;sku_code:string;plan_qty:number}[]}}
const state=ref<State|null>(null),preview=ref<Preview|null>(null),ack=ref(false),existing=ref(''),transport=ref(''),busy=ref(false),error=ref(''),notice=ref('')
type DocumentReview={consignment_no:string;reference:string;remote_status:string;cartons:number;quantity:number;differences:{carton:number;erp:Record<string,number>;warehouse:Record<string,number>}[];omitted_skus:string[];carton_ready:boolean;review_hash:string}
type CatalogReview={verified:{sku:string;quantity:number}[];missing:Record<string,string>;print_approved:boolean;sku_ready:boolean;blue_ready:boolean;review_hash:string}
const catalogReview=ref<CatalogReview|null>(null),catalogAck=ref(false),catalogOpen=ref(false)
const docReview=ref<DocumentReview|null>(null),docIC=ref(''),docAck=ref(false),docOpen=ref(false)
const bound=computed(()=>state.value?.inbound.status==='verified')
function resetDocument(){docReview.value=null;docAck.value=false}
function openDocument(){docOpen.value=true;if(!docIC.value)docIC.value=state.value?.inbound.consignment_no||existing.value||''}
function inspectCatalog(){catalogOpen.value=true;return run(async()=>{catalogReview.value=null;catalogAck.value=false;const r=await axios.post<CatalogReview>(base+'/catalog-document-preview',{}, {signal:aborter.signal});catalogReview.value=r.data})}
function inspectDocument(){return run(async()=>{resetDocument();const r=await axios.post<DocumentReview>(base+'/document-preview',{consignment_no:docIC.value.trim()},{signal:aborter.signal});docReview.value=r.data})}
function formatDiff(row:Record<string,number>){return Object.entries(row).map(([sku,n])=>sku+' × '+n).join('、')||'无'}
const profiles=ref<Record<string,SkuProfile>>({})
const skuOnly=ref<{snapshot_hash:string;sku_catalog:SkuRow[]}|null>(null)
const reviewRows=computed(()=>skuOnly.value?.sku_catalog??preview.value?.sku_catalog??[])
const missingReady=computed(()=>reviewRows.value.every(r=>r.status==='ready'||(r.status==='missing'&&profileReady(r))))
function hasErp(row:SkuRow,key:string){return row.defaults[key]!==null&&row.defaults[key]!==undefined&&row.defaults[key]!==''}
function setProfiles(rows:SkuRow[]){for(const row of rows){if(row.status==='missing'){const previous=profiles.value[row.sku]??{};profiles.value[row.sku]={...previous,...Object.fromEntries(Object.entries(row.defaults).filter(([key])=>hasErp(row,key))),acknowledged:false}}}}
function manualProfiles(){return Object.fromEntries(reviewRows.value.filter(r=>r.status==='missing').map(r=>[r.sku,Object.fromEntries(Object.entries(profiles.value[r.sku]??{}).filter(([key])=>!hasErp(r,key)))]))}
function profileReady(row:SkuRow){const p=profiles.value[row.sku];return !!p?.acknowledged&&fields.every(f=>!showField(p,f.key)||hasErp(row,f.key)||(p[f.key]!==null&&p[f.key]!==undefined&&String(p[f.key]).trim()!==''))}

function inspectSku(){return run(async()=>{clearReview();const r=await axios.post<{snapshot_hash:string;sku_catalog:SkuRow[]}>(base+'/sku-preview',{}, {signal:aborter.signal});skuOnly.value=r.data;setProfiles(r.data.sku_catalog)})}
function registerSku(){return run(async()=>{if(!skuOnly.value||!missingReady.value)return;try{const r=await axios.post<{snapshot_hash:string;sku_catalog:SkuRow[]}>(base+'/sku-register',{snapshot_hash:skuOnly.value.snapshot_hash,sku_profiles:manualProfiles(),acknowledged:true},{signal:aborter.signal});skuOnly.value=r.data;notice.value='仓库 SKU 已核对；入库单需另行核对。'}catch(e){skuOnly.value=null;throw e}})}
const skuStates:Record<string,string>={ready:'已存在',missing:'新建 SKU',pending_review:'待仓库审核',uncertain:'创建结果待核实'}
const fields:{key:string;label:string;options?:[string,string][];type?:string}[]=[
 {key:'sku_name',label:'商品英文名（字母和数字）'},
 {key:'weight',label:'单品包装重量 g',type:'number'},{key:'length',label:'长 cm',type:'number'},{key:'width',label:'宽 cm',type:'number'},{key:'height',label:'高 cm',type:'number'},
 {key:'wrapping',label:'包装类型',options:[['H','硬包装'],['S','软包装']]},
 {key:'appearance',label:'硬包装外形',options:[['SS','正方体'],['RS','长方体'],['CS','圆锥'],['TS','三角'],['LS','L形'],['OS','其他'],['DS','圆柱']]},
 {key:'logistics_package',label:'自带物流包装',options:[['Y','是'],['N','否']]},
 {key:'package_material',label:'包装材质',options:[['WO','木'],['PA','纸'],['PL','塑料'],['ME','金属'],['OT','其他']]},
 {key:'include_battery',label:'含电池',options:[['Y','是'],['N','否']]},
 {key:'battery_config',label:'电池配置',options:[['EB','配套'],['PB','纯电'],['IB','内置'],['NB','其他']]},
 {key:'battery_type',label:'电池类型',options:[['LI','锂'],['NI','镍氢'],['DR','干电池'],['BU','纽扣'],['OT','其他']]},
 {key:'battery_power',label:'电池功率（真实规格）'},{key:'battery_number',label:'电池数量',type:'number'},{key:'battery_resource',label:'电池资料 HTTPS ZIP/RAR 链接'}
]
function showField(p:SkuProfile,key:string){return key==='appearance'?p.wrapping==='H':key.startsWith('battery_')?p.include_battery==='Y':true}
let stopped=false,timer:ReturnType<typeof setTimeout>|null=null,wake:(()=>void)|null=null
const aborter=new AbortController()
function sleep(ms:number){return new Promise<void>(resolve=>{wake=resolve;timer=setTimeout(()=>{timer=null;wake=null;resolve()},ms)})}
const readable:Record<string,string>={
 CA_SKU_CREATE_CODE_UNSUPPORTED:'该 ERP SKU 不满足仓库新建编码要求（至少4字符），请联系仓库处理，不自动改码。',
 CA_SKU_CANONICAL_CONFLICT:'ERP SKU 与最终 V2 不一致，或 SKU 不符合仓库编码要求。',
 CA_SKU_PRODUCT_DATA_REQUIRED:'新商品资料不完整或电池属性与 ERP 不一致，请核实后填写。',
 CA_SKU_CREATE_RESPONSE_UNCERTAIN:'仓库创建结果未确认，请重新核对，不要重复创建。',
 CA_SKU_REGISTRATION_PENDING:'仓库商品尚未审核或上次创建结果未确认，请重新核对；系统不会重复创建。',
 CA_SKU_CATALOG_IDENTITY_CONFLICT:'仓库返回的 SKU 身份或管理属性异常，已阻止入库。',
 CA_SKU_CREATE_NOT_AUTHORIZED:'新 SKU 自动注册暂未启用。',
 CA_INBOUND_CREATE_DISABLED:'新建仓库入库暂未启用；可先核对关联已有正式入库号。',
 CA_INBOUND_SKU_UNVERIFIED:'存在尚未审核的仓库 SKU 映射，请先维护产品仓库 SKU。',
 CA_INBOUND_SKU_MAPPING_CHANGED:'仓库 SKU 映射已经变化，请核对 V2 快照。',
 CA_INBOUND_DIMENSIONS_REVIEW_REQUIRED:'实际箱重或尺寸不完整/异常，请先核对 V2。',
 CA_INBOUND_TRANSPORT_REQUIRED:'请填写真实运输方式。',
 CA_TRANSPORT_UNCERTAIN:'仓库请求结果待核实，请刷新仓库状态，不要重复创建。',
 CA_LABEL_FALLBACK_APPROVAL_REQUIRED:'ERP 备用箱唛尚未通过仓库实物验收。',
 CA_SKU_LABEL_APPROVAL_REQUIRED:'仓库 SKU 标签尚未通过实物打印验收。',
 CA_BLUE_JOB_FAILED:'蓝标任务失败，请技术人员核查。',
 CA_DOCUMENT_OTHER_ORDER:'该入库号已关联其他备货单，或与当前关联不一致。',
 CA_DOCUMENT_REVIEW_STALE:'仓库资料已变化，请重新读取官方资料。',
 CA_DOCUMENT_NOT_APPROVED:'仓库尚未审核入库单。',
 CA_LABEL_WAREHOUSE_BARCODE_UNCONFIRMED:'存在未核实仓库条码，不能生成完整标签。'
}
async function message(e:unknown):Promise<string>{
 if(axios.isAxiosError(e)){let d=e.response?.data;if(d instanceof Blob){try{d=JSON.parse(await d.text())}catch{d=null}}const m=Object.values(d?.errors??{}).flat().join('；')||d?.message||'操作失败，请刷新后重试。';return readable[m]||m}
 return e instanceof Error?e.message:'操作失败。'
}
async function refresh(){const r=await axios.get<State>(base+'/documents',{signal:aborter.signal});if(!stopped)state.value=r.data}
onMounted(async()=>{try{await refresh()}catch(e){if(!stopped)error.value=await message(e)}})
onBeforeUnmount(()=>{stopped=true;aborter.abort();if(timer)clearTimeout(timer);wake?.()})
async function run(fn:()=>Promise<void>){if(busy.value||stopped)return;busy.value=true;error.value='';notice.value='';try{await fn()}catch(e){if(!stopped)error.value=await message(e)}finally{busy.value=false}}
function clearReview(){preview.value=null;skuOnly.value=null;ack.value=false}
function requestFields(){return {transport:transport.value||null,existing_consignment_no:existing.value.trim()||null}}
function inspect(){return run(async()=>{clearReview();const r=await axios.post<Preview>(base+'/preview',requestFields(),{signal:aborter.signal});preview.value=r.data;setProfiles(r.data.sku_catalog??[])})}
function submit(){return run(async()=>{if(!preview.value||!ack.value)return;try{await axios.post(base+'/submit',{...requestFields(),snapshot_hash:preview.value.snapshot_hash,payload_hash:preview.value.payload_hash,acknowledged:true,sku_profiles:manualProfiles()},{signal:aborter.signal})}finally{clearReview();await refresh()}})}
function readback(){return run(async()=>{await axios.post(base+'/refresh',{}, {signal:aborter.signal});await refresh()})}
async function download(kind:'carton'|'sku'|'blue'|'all',independent=false){
 if(!independent){
  if(kind==='carton'&&!bound.value){openDocument();return}
  if(kind==='sku'||kind==='blue'){await inspectCatalog();return}
 }
 if(independent&&(kind==='carton'?(!docReview.value||!docAck.value):(!catalogReview.value||!catalogAck.value)))return
 return run(async()=>{
  const path=independent?'/independent-document/'+kind:kind==='carton'?'/labels':'/documents/'+kind
  const name=independent?(kind==='carton'?'official-'+docReview.value!.consignment_no+'-carton.pdf':'restock-'+props.orderId+'-verified-'+kind+'.zip'):'restock-'+props.orderId+'-'+(kind==='carton'?'carton-labels.pdf':kind+'.zip')
  for(let i=0;i<50&&!stopped;i++){
   const r=await axios.post<Blob>(base+path,independent?(kind==='carton'?{consignment_no:docReview.value!.consignment_no,review_hash:docReview.value!.review_hash,acknowledged:true}:{review_hash:catalogReview.value!.review_hash,acknowledged:true}):{}, {responseType:'blob',signal:aborter.signal,headers:{Accept:'application/json, application/pdf, application/zip'}})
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
  <div class="download-list">
   <a class="download-row" :href="'/logistics/independent-restock/'+orderId+'/versions/2/download'"><span><strong>下载最终 PI / PL</strong><small>Excel</small></span><span class="download-status">可下载 ↓</span></a>
   <template v-if="canOperate">
    <button v-for="item in [{kind:'carton',title:'下载箱唛 PDF',format:'PDF'},{kind:'sku',title:'下载仓库 SKU 标签',format:'PDF ZIP'},{kind:'blue',title:'下载蓝标（9.4）',format:'BarTender / PDF ZIP'}] as const" :key="item.kind" class="download-row" :disabled="busy" @click="download(item.kind)"><span><strong>{{item.title}}</strong><small>{{item.format}}</small></span><span class="download-status">{{item.kind==='carton'?(bound?'下载 ↓':'选择已有入库号 ↓'):'独立核对商品条码 ↓'}}</span></button>
    <button class="mvp-button mvp-button-primary full-download" :disabled="busy||state?.inbound.status!=='verified'" @click="download('all')">下载完整备货 ZIP</button><small v-if="!bound">完整包须齐备全部资料；不影响上方独立下载。</small>
    <button v-if="bound" class="mvp-button" :disabled="busy" @click="openDocument">独立读取官方箱唛原件</button>
   </template>
  </div>
  <section v-if="docOpen&&canOperate" class="ca-preview">
   <h3>独立下载仓库资料（不关联入库）</h3>
   <p>选择真实仓库入库号，仅下载仓库文件；不修改装箱清单、入库状态或库存。</p>
   <div class="ca-actions"><label>官方入库号 <input v-model="docIC" :disabled="busy" maxlength="32" @input="resetDocument"></label><button :disabled="busy||!docIC.trim()" @click="inspectDocument">读取官方资料</button></div>
   <template v-if="docReview">
    <p>{{docReview.consignment_no}} · {{docReview.reference}} · {{docReview.cartons}} 箱 · {{docReview.quantity}} 件</p>
    <p v-if="docReview.differences.length" class="error">装箱差异警告：不阻止官方箱唛原件下载。打印使用前请核对实际商品。</p>
    <p v-for="d in docReview.differences" :key="d.carton">第{{d.carton}}箱：ERP {{formatDiff(d.erp)}}；仓库 {{formatDiff(d.warehouse)}}</p>
    <label><input v-model="docAck" type="checkbox" :disabled="busy"> 已确认本入库号归属当前备货单并知悉差异，仅下载资料</label>
    <div class="ca-actions"><button :disabled="busy||!docAck||!docReview.carton_ready" @click="download('carton',true)">下载官方箱唛原件 PDF</button></div>
    <p v-if="!docReview.carton_ready">仓库尚未审核或生成官方资料。</p>

   </template>
  </section>
  <section v-if="catalogOpen&&canOperate" class="ca-preview ca-catalog">
   <h3>独立商品标签核对（无需关联入库）</h3>
   <p>从最终 V2 PL 和仓库商品目录获取精确条码及打印数量，不使用不匹配的入库商品。</p>
   <button :disabled="busy" @click="inspectCatalog">重新读取商品条码</button>
   <template v-if="catalogReview">
    <p>已核实 {{catalogReview.verified.length}} 个 SKU；待处理 {{Object.keys(catalogReview.missing).length}} 个。</p>
    <p v-for="(reason,sku) in catalogReview.missing" :key="sku" class="error">{{sku}}：{{reason}}</p>
    <p v-if="!catalogReview.print_approved" class="error">仓库 SKU 标签及蓝标尚未完成实物打印验收。该条件只影响生成标签，不影响官方箱唛下载。</p>
    <label><input v-model="catalogAck" type="checkbox" :disabled="busy"> 已确认商品标签范围及数量；未核实 SKU 不生成标签</label>
    <div class="ca-actions"><button :disabled="busy||!catalogAck||!catalogReview.sku_ready" @click="download('sku',true)">下载已核实 SKU 标签 ZIP</button><button :disabled="busy||!catalogAck||!catalogReview.blue_ready" @click="download('blue',true)">生成 / 下载完整蓝标 ZIP</button></div>
    <p v-if="Object.keys(catalogReview.missing).length">完整蓝标需要全部商品具备真实条码；已核实 SKU 标签可单独下载（实物打印验收通过后）。</p>
   </template>
  </section>
  <div v-if="testAvailable&&canOperate" class="test-download"><strong>指定人员验收 · 仅供打印扫码测试</strong><p>箱唛分组及字母规则待仓库确认。第4、6箱 SKU 存在差异，15款精确匹配，TL278A 单独目录样本，VA617A 缺编码。仅测试，不用于发货或收货。</p><a class="mvp-button" :href="base+'/test-download/warehouse'">下载兼容箱唛测试包</a><a class="mvp-button" :href="base+'/test-download/factory'">下载仓库编码 PDF / BTW 测试包</a><a class="mvp-button" :href="base+'/test-download/all'">下载完整测试 ZIP</a></div>
  <p v-if="error" role="alert" class="error">{{error}}</p><p v-if="notice" role="status">{{notice}}</p>
  <p v-if="!state">正在读取入库状态…</p>
  <template v-else>
   <p>入库状态：{{state.inbound.status==='verified'?'已核对':state.inbound.status==='not_created'?'尚未关联':state.inbound.status}} <strong>{{state.inbound.consignment_no}}</strong></p>
   <details v-if="canOperate&&state.inbound.status==='not_created'" class="ca-review"><summary>查看并处理仓库入库资料</summary>
    <p>使用已确认 V2 PL 创建入库单；已有仓库入库单时填写正式 IC 号，可核对关联而不重复创建。</p>
    <div class="ca-actions"><label>已有入库号（可选） <input v-model="existing" :disabled="busy" maxlength="32" @input="clearReview"></label><label v-if="!['sea','air'].includes(transportMode??'')">运输方式 <select v-model="transport" :disabled="busy" @change="clearReview"><option value="">请选择</option><option value="S">海运</option><option value="A">空运</option><option value="E">快递</option></select></label><button :disabled="busy" @click="inspect">核对入库资料</button></div>
    <div v-if="state.inbound.sku_registration_enabled" class="ca-actions"><button :disabled="busy" @click="inspectSku">单独核对 / 注册 ERP SKU</button><span>可先注册商品，不创建或修改入库单。</span></div>
    <template v-if="reviewRows.length">
      <h3>ERP SKU 精确核对</h3>
      <p v-for="row in reviewRows" :key="row.sku">{{row.sku}} · {{skuStates[row.status]||row.status}}</p>
      <template v-for="row in reviewRows" :key="'profile-'+row.sku">
       <fieldset v-if="row.status==='missing'&&profiles[row.sku]" class="ca-profile">
        <legend>{{row.sku}} · 新商品注册资料</legend>
        <p>已有 ERP 资料自动读取，无需重复填写。重量及尺寸为 ERP 参考值，请核实单品实际包装；缺失或不符请先维护商品主档。仅补充仓库必填的缺失资料。</p>
        <div class="ca-erp-source"><strong>ERP 已有资料（自动使用）</strong>
         <template v-for="f in fields" :key="'erp-'+f.key"><p v-if="hasErp(row,f.key)&&showField(profiles[row.sku],f.key)">{{f.label}}：{{f.options?.find(o=>o[0]===row.defaults[f.key])?.[1]??row.defaults[f.key]}}</p></template>
        </div>
        <template v-for="f in fields" :key="f.key"><label v-if="!hasErp(row,f.key)&&showField(profiles[row.sku],f.key)">{{f.label}}
         <select v-if="f.options" v-model="profiles[row.sku][f.key]" :aria-label="f.label" :disabled="busy" @change="profiles[row.sku].acknowledged=false"><option :value="null">请选择</option><option v-for="opt in f.options" :key="opt[0]" :value="opt[0]">{{opt[1]}}</option></select>
         <input v-else v-model="profiles[row.sku][f.key]" :aria-label="f.label" :type="f.type||'text'" :step="f.type==='number'?'any':undefined" :disabled="busy" @input="profiles[row.sku].acknowledged=false">
        </label></template>
        <label><input v-model="profiles[row.sku].acknowledged" type="checkbox" :disabled="busy">已核实上述商品、包装及电池资料</label>
       </fieldset>
      </template>
      </template>
    <button v-if="skuOnly&&reviewRows.length" :disabled="busy||!missingReady" @click="registerSku">确认核对 / 注册新 SKU（不创建入库单）</button>
    <div v-if="preview" class="ca-preview"><p>参考号 {{preview.payload.ref_no}} · {{new Set(preview.payload.iconsignment_sku.map(x=>x.box_no)).size}} 箱 · {{preview.payload.iconsignment_sku.reduce((n,x)=>n+x.plan_qty,0)}} 件 · {{preview.payload.total_weight}} kg · {{preview.payload.total_volume}} m³</p><p v-if="preview.existing_consignment_no">将关联既有入库单 {{preview.existing_consignment_no}}。</p><label><input v-model="ack" type="checkbox" :disabled="busy"> 已确认本次实际装箱及入库资料</label><button :disabled="busy||!ack||!missingReady" @click="submit">确认提交 / 关联入库</button></div>
   </details>
   <button v-if="canOperate&&state.inbound.status!=='not_created'" :disabled="busy" @click="readback">刷新仓库状态</button>
   <template v-if="state.inbound.status==='verified'">
    <p>蓝标：{{state.blue?.status_detail||state.blue?.status_label||'尚未生成'}} <span v-if="state.blue?.progress_percent!=null">{{state.blue.progress_percent}}%</span></p>
    <div v-if="canOperate&&!state.blue" class="ca-actions"><button :disabled="busy" @click="inspectCatalog">生成蓝标</button></div>
    <p>箱唛自动选择官方文件或 ERP 生成版；商品标签每 SKU 一份，打印数量见 ZIP 清单。</p>
   </template>
  </template>
 </section>
</template>
<style scoped>
.ca-docs{padding:16px;margin:12px 0}.ca-docs h2{margin-bottom:10px;font-weight:600}.ca-actions{display:flex;flex-wrap:wrap;gap:12px;align-items:center;margin:10px 0}.ca-actions button,.ca-preview button{border:1px solid #b7c1c6;border-radius:6px;padding:7px 12px}.ca-preview{padding:12px;border:1px solid #d5dadf;border-radius:8px}.ca-preview button{margin-left:12px}.error{color:#b91c1c}.ca-actions input,.ca-actions select{border:1px solid #aeb8bf;border-radius:5px;padding:6px}
.ca-profile{display:flex;flex-wrap:wrap;gap:12px;padding:12px;border:1px solid #d5dadf;margin:10px 0}.ca-profile p{width:100%}.ca-erp-source{width:100%;padding:8px;background:#f5f7fa;border-radius:4px;display:flex;flex-wrap:wrap;gap:6px 18px}.ca-erp-source strong{width:100%}.ca-erp-source p{width:auto;margin:0}.ca-profile label{display:flex;flex-direction:column;gap:4px}.ca-profile input,.ca-profile select{max-width:100%;border:1px solid #aeb8bf;border-radius:4px;padding:5px}
.download-list{display:grid;gap:8px;margin:12px 0}.download-row{display:flex;align-items:center;justify-content:space-between;gap:12px;border:1px solid #d5dadf;border-radius:7px;padding:12px;text-align:left;width:100%;background:#fff;color:inherit;text-decoration:none}.download-row small{display:block;color:#69767c;margin-top:3px}.download-row:disabled{opacity:.65;cursor:not-allowed}.download-status{font-size:12px;color:#52666e;white-space:nowrap}.full-download{width:100%;padding:10px}.test-download{background:#f6f8f9;border:1px solid #d5dadf;border-radius:7px;padding:12px;margin:12px 0}.test-download p{margin:6px 0}.test-download a{display:inline-block;margin:4px 8px 0 0}.ca-review summary{cursor:pointer;font-weight:600;padding:8px 0}
</style>
