<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import type { ColDef } from 'ag-grid-community'
import GlobalGrid from '../../Components/DataGrid/GlobalGrid.vue'
import GlobalGridCell from '../../Components/DataGrid/GlobalGridCell.vue'
import { Head, Link, router } from '@inertiajs/vue3'
import axios from 'axios'
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue'

type Product = { id:number; sku:string|null; name:string; units_per_carton?:number|null }
type Line = { product_id:number; sku:string|null; requested_qty:number; units_per_carton:number|null; rounding:'up'|'down'|'exact'; actual_qty:number; code:string|null }
type Box = { carton_no:number; lines:{product_id:number; qty:number}[]; weight_kg:number|null; length_cm:number|null; width_cm:number|null; height_cm:number|null }
type Payload = {reference:string; warehouse_id:number|null; transport_mode:string|null; lines:Line[]; cartons:Box[]}
type Detail = {order:{id:number; status:string; current_revision:number; draft_payload:Payload}; versions:{version:number; payload:Payload; created_at:string}[]}
type Row = {id:number;reference:string;status:string;current_revision:number;updated_at:string;warehouse_name:string}
type Page = {data:Row[]; links:{url:string|null;label:string;active:boolean}[]; current_page?:number; last_page?:number; per_page?:number; total?:number}
const props=defineProps<{orders:Page|null; detail:Detail|null; warehouses:{id:number;name:string}[]; canOperate:boolean}>()
const base='/logistics/independent-restock'
const editing=ref(!!props.detail), detail=ref(props.detail), busy=ref(false), error=ref(''), notice=ref('')
const empty=():Payload=>({reference:'',warehouse_id:null,transport_mode:null,lines:[],cartons:[]})
const clone=(p:Payload):Payload=>JSON.parse(JSON.stringify(p)) as Payload
const form=ref<Payload>(props.detail?clone(props.detail.order.draft_payload):empty())
const statusLabel:Record<string,string>={draft:'草稿',arranged:'已安排',final:'最终出货版已确认',cancelled:'已取消'}
type GridRow=Record<string,unknown>
const gridRows=computed<GridRow[]>(()=> (props.orders?.data??[]).map(r=>({...r,status_label:statusLabel[r.status]??r.status})))
const gridPager=computed(()=>props.orders?{current_page:props.orders.current_page??1,last_page:props.orders.last_page??1,per_page:props.orders.per_page??50,total:props.orders.total??props.orders.data.length}:null)
const gridCols:ColDef<GridRow>[]=[
 {colId:'reference',field:'reference',headerName:'备货单号',width:250,cellRenderer:GlobalGridCell,cellRendererParams:{mode:'link',hrefFor:(r:GridRow)=>base+'/'+r.id}},
 {colId:'warehouse',field:'warehouse_name',headerName:'仓库',width:180},
 {colId:'status',field:'status_label',headerName:'状态',width:120,cellRenderer:GlobalGridCell,cellRendererParams:{mode:'badge'}},
 {colId:'revision',field:'current_revision',headerName:'修订',width:90},
 {colId:'updated_at',field:'updated_at',headerName:'更新时间',width:190},
]
const gridPage=(page:number)=>router.get(base,{page},{preserveState:false})
watch(()=>props.detail,(value)=>{detail.value=value;editing.value=!!value;form.value=value?clone(value.order.draft_payload):empty();error.value='';notice.value='';results.value=[];query.value=''})
const status=computed(()=>detail.value?.order.status??'draft')
const editable=computed(()=>props.canOperate&&['draft','arranged'].includes(status.value))
const query=ref(''), results=ref<Product[]>([]), searching=ref(false)
let searchSeq=0
async function search(){const seq=++searchSeq; if(!query.value.trim()){results.value=[];return} searching.value=true;try{const {data}=await axios.get<Product[]>(base+'/products',{params:{q:query.value.trim()},headers:{Accept:'application/json'}});if(seq===searchSeq)results.value=data}catch{if(seq===searchSeq)error.value='商品搜索失败，请重试。'}finally{if(seq===searchSeq)searching.value=false}}
function addProduct(p:Product){if(form.value.lines.some(l=>l.product_id===p.id))return;form.value.lines.push({product_id:p.id,sku:p.sku,requested_qty:0,units_per_carton:p.units_per_carton??null,rounding:'exact',actual_qty:0,code:null});results.value=[];query.value=''}
function actual(l:Line){if(status.value==='arranged'||status.value==='final'||status.value==='cancelled')return Number(l.actual_qty);const n=Number(l.requested_qty),p=Number(l.units_per_carton);if(!p||l.rounding==='exact')return n;return (l.rounding==='up'?Math.ceil(n/p):Math.floor(n/p))*p}
function removeLine(id:number){form.value.lines=form.value.lines.filter(l=>l.product_id!==id);form.value.cartons.forEach(b=>b.lines=b.lines.filter(l=>l.product_id!==id));form.value.cartons=form.value.cartons.filter(b=>b.lines.length);form.value.cartons.forEach((b,i)=>b.carton_no=i+1)}
function newBox():Box{return {carton_no:form.value.cartons.length+1,lines:[],weight_kg:null,length_cm:null,width_cm:null,height_cm:null}}
function addBox(){form.value.cartons.push(newBox())}
function removeBox(i:number){form.value.cartons.splice(i,1);form.value.cartons.forEach((b,n)=>b.carton_no=n+1)}
function addBoxLine(b:Box){const line=form.value.lines.find(l=>!b.lines.some(x=>x.product_id===l.product_id));if(line)b.lines.push({product_id:line.product_id,qty:1})}
function generate(){if(form.value.cartons.length&&!window.confirm('自动生成会替换当前箱明细，确认继续？'))return;const boxes:Box[]=[];for(const l of form.value.lines){const p=Number(l.units_per_carton);let remaining=actual(l);if(!Number.isSafeInteger(p)||p<1||!Number.isSafeInteger(remaining)||remaining<0)continue;if(boxes.length+Math.ceil(remaining/p)>10000){error.value='自动生成超过 10000 箱，请调整数量。';return}while(remaining>0){const qty=Math.min(p,remaining);boxes.push({carton_no:boxes.length+1,lines:[{product_id:l.product_id,qty}],weight_kg:null,length_cm:null,width_cm:null,height_cm:null});remaining-=qty}}form.value.cartons=boxes}
const totalQty=computed(()=>form.value.lines.reduce((n,l)=>n+actual(l),0))
const mismatch=computed(()=>form.value.lines.flatMap(l=>{const entries=form.value.cartons.flatMap(b=>b.lines).filter(x=>Number(x.product_id)===l.product_id);const sum=entries.reduce((n,x)=>n+Number(x.qty||0),0);return entries.length&&sum!==actual(l)?[`${l.sku||l.product_id}: 箱内 ${sum} / 实际 ${actual(l)}`]:[]}))
async function submit(action:'save'|'arrange'|'finalize'){if(busy.value||!editable.value)return;if(action!=='save'&&!window.confirm(action==='arrange'?'确认安排并冻结 V1？':'确认完成并冻结 V2？'))return;busy.value=true;error.value='';notice.value='';try{const payload={...form.value,action,revision:detail.value?.order.current_revision};const response=detail.value?await axios.put(base+'/'+detail.value.order.id,payload,{headers:{Accept:'application/json'}}):await axios.post(base,payload,{headers:{Accept:'application/json'}});router.visit(base+'/'+response.data.id)}catch(e){if(axios.isAxiosError(e)){const data=e.response?.data;error.value=Object.values(data?.errors??{}).flat().join('；')||data?.message||'保存失败，请重试。'}else error.value='保存失败，请重试。'}finally{busy.value=false}}
type ScmBatch={id:string;tracking:string;warehouse:string;ship:string;qty:number;arrived:string|null;closed:boolean}
const scm=ref<{bound:ScmBatch[];candidates:ScmBatch[]}|null>(null),batchId=ref(''),scmBusy=ref(false),scmError=ref('')
let scmSeq=0
async function loadScm(){const seq=++scmSeq;scm.value=null;batchId.value='';scmError.value='';const id=detail.value?.order.id;if(!id){scmBusy.value=false;return}scmBusy.value=true;try{const {data}=await axios.get(base+'/'+id+'/scm',{headers:{Accept:'application/json'}});if(seq===scmSeq)scm.value=data}catch{if(seq===scmSeq)scmError.value='无法读取 SCM 批次，请刷新重试。'}finally{if(seq===scmSeq)scmBusy.value=false}}
watch(()=>[detail.value?.order.id,detail.value?.order.status],loadScm,{immediate:true})
async function bindScm(){if(!detail.value||!batchId.value||scmBusy.value||!window.confirm('确认关联此真实 SCM 运输批次？同一批次只计一次。'))return;scmBusy.value=true;scmError.value='';try{const {data}=await axios.post(base+'/'+detail.value.order.id+'/scm',{batch_id:batchId.value},{headers:{Accept:'application/json'}});scm.value=data;batchId.value=''}catch(e){scmError.value=axios.isAxiosError(e)?Object.values(e.response?.data?.errors??{}).flat().join('；')||e.response?.data?.message||'关联失败':'关联失败'}finally{scmBusy.value=false}}
async function cancelOrder(){if(!detail.value||scmBusy.value||!window.confirm('仅确认未发出、无需继续备货时取消。取消后不再计入预计供货，历史文件保留。'))return;scmBusy.value=true;scmError.value='';try{const id=detail.value.order.id;await axios.post(base+'/'+id+'/cancel',{revision:detail.value.order.current_revision,acknowledged:true},{headers:{Accept:'application/json'}});router.visit(base+'/'+id)}catch(e){scmError.value=axios.isAxiosError(e)?e.response?.data?.message||'取消失败':'取消失败'}finally{scmBusy.value=false}}
function create(){detail.value=null;form.value=empty();editing.value=true;error.value=''}
</script>
<template>
<Head title="独立备货单"/><AuthenticatedLayout title="独立备货单" :breadcrumbs="['物流','备货','独立备货单']">
<div class="workspace">
 <div class="head"><h1>独立备货单</h1><div class="actions"><Link href="/logistics/restock">返回备货跟踪</Link><button v-if="!editing&&canOperate" class="mvp-button mvp-button-primary" @click="create">新建备货单</button><Link v-if="editing" :href="base">返回列表</Link><button v-if="canOperate&&detail&&scm&&status!=='cancelled'&&!scm.bound.length" class="mvp-button cancel-action" :disabled="scmBusy" @click="cancelOrder">取消未发出备货</button><template v-if="detail"><a v-for="v in detail.versions" :key="v.version" class="mvp-button" :href="base+'/'+detail.order.id+'/versions/'+v.version+'/download'">下载 {{v.version===1?'V1 初始备货需求版':'V2 最终工厂校对版'}} PI / PL</a></template><template v-if="editing&&editable"><button :class="detail?'mvp-button':'mvp-button mvp-button-primary'" :disabled="busy" @click="submit('save')">保存草稿</button><button v-if="detail && status==='draft'" class="mvp-button mvp-button-primary" :disabled="busy" @click="submit('arrange')">确认安排并冻结 V1</button><button v-if="status==='arranged'" class="mvp-button mvp-button-primary" :disabled="busy" @click="submit('finalize')">确认完成并冻结 V2</button></template></div></div>
 <p v-if="error" class="error" role="alert">{{error}}</p><p v-if="notice" role="status">{{notice}}</p>
 <GlobalGrid v-if="!editing && orders" namespace="grid.logistics.independent-restock.v1" title="备货单列表" :rows="gridRows" :columns="gridCols" :required-column-ids="['reference','warehouse','status']" :page="gridPager" :show-search="false" :server-page-size-locked="true" :default-pinned-right="0" @page-change="gridPage" />
 <template v-if="editing"><p>状态：{{statusLabel[status]??status}} · 修订 {{detail?.order.current_revision ?? 0}}</p>
 <fieldset class="mvp-card editor" :disabled="!editable||busy"><div class="fields"><label>备货单号 <input v-model="form.reference" maxlength="96" :disabled="status!=='draft'"></label><label>目标仓库 <select v-model="form.warehouse_id" :disabled="status!=='draft'"><option :value="null">请选择</option><option v-for="w in warehouses" :key="w.id" :value="w.id">{{w.name}}</option></select></label><label>运输方式 <select v-model="form.transport_mode"><option :value="null">未填写</option><option value="sea">海运</option><option value="air">空运</option><option value="other">其他</option></select></label></div>
 <h2>商品（实际备货 {{totalQty}} 件）</h2><div v-if="editable" class="search"><label>搜索 SKU / 商品名称 <input v-model="query" @keyup.enter.prevent="search"></label><button type="button" @click="search">{{searching?'搜索中…':'搜索'}}</button><div v-if="results.length" class="results"><button v-for="p in results" :key="p.id" type="button" @click="addProduct(p)">{{p.sku || '无 SKU'}} · {{p.name}}</button></div></div>
 <div class="scroll"><table><thead><tr><th>SKU</th><th>需求数量</th><th>每箱数量</th><th>取整</th><th>实际数量</th><th>代码（可选）</th><th></th></tr></thead><tbody><tr v-for="l in form.lines" :key="l.product_id"><td>{{l.sku||'无 SKU'}} (#{{l.product_id}})</td><td><input v-model.number="l.requested_qty" type="number" min="0"></td><td><input v-model.number="l.units_per_carton" type="number" min="1" placeholder="未知"></td><td><select v-model="l.rounding"><option value="up">向上</option><option value="down">向下</option><option value="exact">精确</option></select></td><td><input v-if="status==='arranged'" v-model.number="l.actual_qty" type="number" min="0"><span v-else>{{actual(l)}}</span></td><td><input v-model="l.code"></td><td><button v-if="editable" type="button" @click="removeLine(l.product_id)">移除</button></td></tr></tbody></table></div><p v-if="form.lines.some(l=>!l.units_per_carton)">未填写每箱数量的商品箱数未知，可稍后手工填写。</p>
 <div class="head"><h2>箱明细（{{form.cartons.length}} 箱）</h2><div v-if="editable" class="actions"><button type="button" @click="generate">按每箱数量自动生成</button><button type="button" @click="addBox">添加箱</button></div></div><p v-if="mismatch.length" class="error">箱内数量与实际数量不一致：{{mismatch.join('；')}}</p>
 <div v-for="(box,i) in form.cartons" :key="i" class="box"><div class="head"><strong>第 {{box.carton_no}} 箱</strong><button v-if="editable" type="button" @click="removeBox(i)">删除箱</button></div><div v-for="(item,j) in box.lines" :key="j" class="boxline"><select v-model.number="item.product_id"><option v-for="l in form.lines" :key="l.product_id" :value="l.product_id">{{l.sku||l.product_id}}</option></select><label>数量 <input v-model.number="item.qty" type="number" min="1"></label><button v-if="editable" type="button" @click="box.lines.splice(j,1)">移除商品</button></div><button v-if="editable" type="button" @click="addBoxLine(box)">添加箱内商品</button><div class="fields"><label>重量 kg <input v-model.number="box.weight_kg" type="number" min="0.01" step="any"></label><label>长 cm <input v-model.number="box.length_cm" type="number" min="0.01" step="any"></label><label>宽 cm <input v-model.number="box.width_cm" type="number" min="0.01" step="any"></label><label>高 cm <input v-model.number="box.height_cm" type="number" min="0.01" step="any"></label></div></div>
 </fieldset>
 <section v-if="detail" class="mvp-card history">
 <div class="head"><h2>SCM 物流关联</h2><Link href="/logistics/restock">打开现有备货物流跟踪</Link></div>
 <p v-if="scmError" class="error" role="alert">{{scmError}}</p>
 <p v-if="scmBusy">处理中…</p>
 <p v-if="status==='arranged'">已确认备货，按 V1 预计数量计入未来供货。确认 V2 后关联实际运输批次。</p>
 <template v-if="scm"><div v-for="b in scm.bound" :key="b.id" class="box"><strong>{{b.warehouse}} · {{b.qty}} 件</strong><p>{{b.tracking}} · {{b.ship}}</p><p>{{b.closed?'已结案':b.arrived?'已到仓':'运输批次'}} · 详细进度在现有 SCM 查看</p></div>
 <p v-if="!scm.bound.length">尚未关联 SCM 运输批次。</p>
 <div v-if="canOperate&&status==='final'" class="actions"><label>关联已有批次 <select v-model="batchId"><option value="">请选择符合 V2 数量的批次</option><option v-for="b in scm.candidates" :key="b.id" :value="b.id">{{b.ship}} · {{b.tracking}} · {{b.qty}}件</option></select></label><button class="mvp-button mvp-button-primary" :disabled="!batchId||scmBusy" @click="bindScm">关联运输批次</button></div>

 </template>
 </section><section v-if="detail?.versions.length" class="mvp-card history"><h2>冻结版本</h2><details v-for="v in detail.versions" :key="v.version"><summary>V{{v.version}} · {{v.version===1?'安排':'完成'}} · {{v.created_at}}</summary><p>{{v.payload.reference}} · {{v.payload.lines.length}} 个商品 · {{v.payload.cartons.length}} 箱</p><table><thead><tr><th>SKU</th><th>需求</th><th>实际</th><th>每箱</th></tr></thead><tbody><tr v-for="l in v.payload.lines" :key="l.product_id"><td>{{l.sku}}</td><td>{{l.requested_qty}}</td><td>{{l.actual_qty}}</td><td>{{l.units_per_carton??'未知'}}</td></tr></tbody></table><div v-for="b in v.payload.cartons" :key="b.carton_no">箱 {{b.carton_no}}：{{b.lines.map(x => `${v.payload.lines.find(l=>l.product_id===x.product_id)?.sku || x.product_id} × ${x.qty}`).join('，')}} · {{b.weight_kg??'未填'}} kg · {{b.length_cm??'—'}} × {{b.width_cm??'—'}} × {{b.height_cm??'—'}} cm</div></details></section>
 </template>
</div></AuthenticatedLayout>
</template>
<style scoped>
.workspace{min-width:0;color:var(--byl-text);font-family:var(--byl-font-sans)}
.head,.actions,.fields,.boxline,.search{display:flex;align-items:center;gap:var(--byl-space-12);flex-wrap:wrap}
.head{justify-content:space-between;margin-bottom:var(--byl-space-12)}
h1{font-size:var(--byl-font-size-20);font-weight:var(--byl-font-weight-semibold)}
h2{font-size:var(--byl-font-size-18);font-weight:var(--byl-font-weight-semibold);margin:var(--byl-space-16) 0 var(--byl-space-8)}
button:not(.mvp-button),input,select{min-height:var(--byl-control-min-height);border:1px solid var(--byl-border-control);border-radius:var(--byl-radius-md);padding:var(--byl-space-6) var(--byl-space-8);background:var(--byl-surface);color:var(--byl-text)}
button{cursor:pointer}button:disabled,fieldset:disabled{opacity:.7;cursor:not-allowed}
label{display:inline-flex;align-items:center;gap:var(--byl-space-6);flex-wrap:wrap}
fieldset{min-width:0;margin:0;padding:var(--byl-space-16)}
table{width:100%;border-collapse:collapse;background:var(--byl-surface)}
th,td{padding:var(--byl-space-8);border-bottom:1px solid var(--byl-border-subtle);text-align:left}
td input{width:100px}td select{max-width:120px}.scroll{overflow-x:auto}
.box{background:var(--byl-surface);border:1px solid var(--byl-border-subtle);border-radius:var(--byl-radius-md);padding:var(--byl-space-12);margin:var(--byl-space-8) 0}
.boxline,.box .fields{margin:var(--byl-space-8) 0}.box input{width:90px}
.cancel-action{color:#b91c1c}.error{color:#b91c1c}.results{display:flex;flex-direction:column;align-items:stretch}
.history{margin-top:var(--byl-space-16)}
details{padding:var(--byl-space-12);margin:var(--byl-space-8) 0;border:1px solid var(--byl-border-subtle);border-radius:var(--byl-radius-md)}
</style>
