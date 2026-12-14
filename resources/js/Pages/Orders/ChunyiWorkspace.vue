<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3'
import { computed,ref,defineAsyncComponent } from 'vue'
import axios from 'axios'
import type {ColDef} from 'ag-grid-community'
import ChunyiMinimalLayout from '../../Components/Orders/ChunyiMinimalLayout.vue'
const GlobalGrid=defineAsyncComponent(()=>import('../../Components/DataGrid/GlobalGrid.vue'))
type StockReport={warehouses:{code:string;name:string}[];rows:{sku:string;name:string;stock:Record<string,number|null>;total:number|null}[];quote_revision:number|null;as_of:string;message:string}
type Row=Record<string,string>
type Quote={revision:number|null;rows:{sku:string;name:string;unit_price:string}[];message:string}
type Pager={data:Record<string,unknown>[];current_page:number;last_page:number;per_page:number;total:number}
type Report={terms_pending?:boolean;month:string;timezone:string;earliest_order:string|null;totals:{orders:number;goods_cents:number;actual_cents:number;api_cents:number;estimate_cents:number;operation_cents:number;total_cents:number;review_count:number};rows:{order_id:number;erp_order_id:string;sku:string;quantity:number;shipped_at:string;goods_cents:number;actual_cents:number|null;api_cents:number|null;estimate_cents:number;operation_cents:number;total_cents:number}[];review:{shipment_id:number;erp_order_id:string;reason:string}[]}
const props=defineProps<{tab:string;external:boolean;workspace?:{key:string;name:string;prefix:string;base:string};quote?:Quote;orders?:Pager;counts?:Record<string,number>;filters?:Record<string,string>;report?:Report;stockReport?:StockReport;canImport?:boolean;canPrice?:boolean;canAccounting?:boolean;wooConnection?:{configured:boolean;enabled:boolean;url:string|null}|null;canConfigureWoo?:boolean}>()
const workspace=props.workspace??{key:'cy',name:'春意',prefix:'CY',base:'/orders/collaboration/cy'}
const base=workspace.base
const dealerName=workspace.name
const importModes=[...(workspace.key==='mtzn'?[['woo','WooCommerce 导入']]:[]),['amazon','Amazon 订单导入'],['paste','复制粘贴订单'],['file','上传订单文件'],['manual','手工创建订单']]
const gridNamespace='grid.orders.'+(workspace.key==='cy'?'chunyi':workspace.key)+'.external.v1'
const views=[['all','全部订单'],['pending','待发货'],['shipped','已发货']]
const selected=computed(()=>props.filters?.view_state??'all')
const filter=(data:Record<string,string|number>)=>router.get(base+'/order',{...props.filters,...data},{preserveScroll:true})
const columns:ColDef<Record<string,unknown>>[]=[['order_number','ERP订单号'],['external_number','来源订单号'],['date','下单日期'],['sku','商品 / 数量'],['recipient','收件人'],['country','国家'],['warehouse','发货仓'],['carrier','物流商'],['tracking','物流单号'],['status','状态']].map(([field,headerName])=>({field,colId:field,headerName,minWidth:field==='sku'||field==='tracking'?190:110,sortable:['order_number','date','status'].includes(field),...(field==='status'?{valueFormatter:(p:any)=>({pending_shipment:'待发货',shipped:'已发货',completed:'已完结',completed_delivered:'已送达',cancelled:'已取消'} as Record<string,string>)[String(p.value)]??String(p.value)}:{})}))
const editId=ref<number|null>(null),editData=ref<Row>({}),editReason=ref(''),editMessage=ref('')
async function editOrder(id:number){editMessage.value='';try{const {data}=await axios.get(base+'/order/'+id+'/edit');editId.value=id;editData.value={...data.address,order_note:data.order_note??''};editReason.value=''}catch(e:any){editMessage.value=e?.response?.data?.message??'该订单不能修改'}}
async function saveEdit(){if(editId.value===null)return;try{await axios.patch(base+'/order/'+editId.value,{...editData.value,reason:editReason.value});editId.value=null;editMessage.value='修改已保存';router.reload({only:['orders']})}catch(e:any){editMessage.value=e?.response?.data?.message??'修改失败'}}
columns.push({colId:'actions',headerName:'操作',minWidth:100,sortable:false,cellRenderer:(p:any)=>{if(!p.data?.editable)return '—';const b=document.createElement('button');b.type='button';b.textContent='修改地址';b.className='mvp-button';b.addEventListener('click',()=>editOrder(Number(p.data.id)));return b}})
const exportOrders=computed(()=>base+'/order/export?'+new URLSearchParams({view_state:selected.value,search:props.filters?.search??''}))
const fields=[['external_order_number','来源订单号'],['order_date','下单日期'],['sku','SKU'],['quantity','数量'],['recipient_name','收件人'],['phone','电话'],['country','国家'],['province_state','州 / 省'],['city','城市'],['address_line_1','地址'],['address_line_2','地址2'],['postal_code','邮编'],['email','邮箱（选填）'],['order_note','备注']]
const empty=()=>Object.fromEntries(fields.map(([k])=>[k,k==='quantity'?'1':'']))
const mode=ref('amazon'),raw=ref(''),rows=ref<Row[]>([empty()]),file=ref<File|null>(null),format=ref('amazon_fbm'),result=ref<{preview:any[];errors:{row:number;message:string}[];token:string|null;count:number;quote_revision:number}|null>(null),busy=ref(false),message=ref(''),confirmed=ref(false)
const woo=ref(props.wooConnection??{configured:false,enabled:false,url:null})
type WooStatus='pending'|'approved'|'rejected'
type WooRow={id:number;number:string;date:string;lines:{id:number;sku:string;quantity:number;unit_price:string}[];mixed:boolean;status:WooStatus;order_id:number|null}
const wooOrders=ref<WooRow[]>([]),wooPage=ref(1),wooLastPage=ref(1),wooLoaded=ref(false),wooStatus=ref('all'),wooCounts=ref<Record<WooStatus,number>>({pending:0,approved:0,rejected:0})
const sourcePage=ref(1),sourceMore=ref(false)
const wooLabels:Record<WooStatus,string>={pending:'待审核',approved:'已通过',rejected:'拒绝发货'}
function wooError(e:any){message.value=Object.values(e?.response?.data?.errors??{}).flat().join('；')||e?.response?.data?.message||'WooCommerce 操作失败'}
async function readWoo(page=1){const {data}=await axios.get(base+'/import/woo/list',{params:{page,status:wooStatus.value}});wooOrders.value=data.orders;wooPage.value=data.page;wooLastPage.value=data.last_page;wooCounts.value=data.counts;wooLoaded.value=true}
async function loadWoo(page=1){if(busy.value)return;busy.value=true;message.value='';try{await readWoo(page)}catch(e:any){wooError(e)}finally{busy.value=false}}
async function syncWoo(page=1){if(busy.value||!woo.value.enabled)return;busy.value=true;message.value='';try{const {data}=await axios.post(base+'/import/woo/sync',{page});sourcePage.value=data.source_page;sourceMore.value=data.has_more;wooStatus.value='all';await readWoo(1);message.value='本页匹配 '+data.matched+' 笔合作订单，新增 '+data.added+' 笔；未审核订单不会进入分仓。'}catch(e:any){wooError(e)}finally{busy.value=false}}
async function decideWoo(o:WooRow,decision:'approve'|'reject'){if(busy.value||!props.external||o.status==='approved')return;busy.value=true;message.value='';try{const {data}=await axios.post(base+'/import/woo/decision',{id:o.id,decision});o.status=data.status;o.order_id=data.order_id;await readWoo(wooPage.value);message.value=decision==='approve'?'审核通过，已进入 Vita 待分仓。':'已拒绝发货，可重新通过审核。'}catch(e:any){wooError(e)}finally{busy.value=false}}
const aliases:Record<string,string>={'订单号':'external_order_number','客户订单号':'external_order_number','来源订单号':'external_order_number','日期':'order_date','下单日期':'order_date','ds':'order_date','SKU':'sku','数量':'quantity','收件人':'recipient_name','电话':'phone','电话号码':'phone','国家':'country','州':'province_state','省':'province_state','城市':'city','地址':'address_line_1','地址2':'address_line_2','邮编':'postal_code','邮箱':'email','备注':'order_note'}
function reset(){result.value=null;confirmed.value=false;message.value=''}
function changeMode(v:string){if(busy.value||(v==='woo'&&workspace.key!=='mtzn'))return;mode.value=v;file.value=null;format.value=v==='amazon'?'amazon_fbm':'standard';reset();if(v==='woo')void loadWoo(1)}
function parse(){
 reset();const lines=raw.value.trim().split(/\r?\n/).filter(Boolean)
 if(!lines.length){message.value='请先粘贴订单内容';return}
 if(lines[0].includes('\t')){
  const h=lines[0].split('\t').map(s=>aliases[s.trim()]??s.trim())
  if(!h.includes('external_order_number')||!h.includes('sku')){message.value='请包含订单号与 SKU 表头';return}
  rows.value=lines.slice(1).map(l=>({...empty(),...Object.fromEntries(l.split('\t').map((v,i)=>[h[i],v.trim()]).filter(([k])=>fields.some(f=>f[0]===k)))}))
 }else{
  rows.value=raw.value.trim().split(/\n\s*\n/).map(block=>{
   const r=empty()
   for(const l of block.split(/\r?\n/)){const i=l.search(/[:：]/);if(i<0)continue;const key=aliases[l.slice(0,i).trim()]??l.slice(0,i).trim();if(key in r)r[key]=l.slice(i+1).trim()}
   return r
  })
 }
 message.value='已解析，请核对缺失字段并进行预检。'
}
function body(commit:boolean){
 const d=new FormData()
 if(mode.value==='file'||mode.value==='amazon'){if(!file.value)throw Error('请选择文件');d.append('file',file.value);d.append('format',format.value)}
 else rows.value.forEach((r,i)=>fields.forEach(([k])=>d.append('rows['+i+']['+k+']',r[k]??'')))
 if(commit){d.append('token',result.value?.token??'');d.append('confirmed','1')}
 return d
}
async function submit(commit=false){
 if(mode.value==='woo')return
 if(busy.value)return
 if(commit&&(!confirmed.value||!result.value?.token))return
 busy.value=true;message.value=''
 try{const r=await axios.post(base+'/import/'+(commit?'confirm':'preview'),body(commit))
 if(commit){message.value='成功创建 '+r.data.created+' 笔'+dealerName+'订单，已进入待发货列表。';result.value=null;confirmed.value=false;rows.value=[empty()];raw.value='';file.value=null}
 else{result.value=r.data;confirmed.value=false}}
 catch(e:any){message.value=Object.values(e?.response?.data?.errors??{}).flat().join('；')||e?.response?.data?.message||e.message||'操作失败';result.value=null}
 finally{busy.value=false}
}
const month=ref(props.report?.month??''),timezone=ref(props.report?.timezone??'UTC')
const money=(n:number|null|undefined)=>n==null?'—':'$'+(n/100).toFixed(2)
const accountingUrl=computed(()=>base+'/accounting/export?'+new URLSearchParams({month:props.report?.month??'',timezone:props.report?.timezone??'UTC'}))
const stockSearch=ref(''),stockFilter=ref('all')
const stockRows=computed(()=> (props.stockReport?.rows??[]).filter(r=>{
 const any=Object.values(r.stock).some(n=>n!==null&&n>0)
 return (r.sku+' '+r.name).toLowerCase().includes(stockSearch.value.trim().toLowerCase())&&(stockFilter.value==='all'||(stockFilter.value==='available'?any:stockFilter.value==='unknown'?r.total===null:r.total===0))
}))
const stockClass=(n:number|null)=>n===null?'stock-unknown':n===0?'stock-zero':n<10?'stock-low':'stock-ok'
</script>
<template>
<Head :title="dealerName+'合作工作台'"/>
<ChunyiMinimalLayout :dealer-name="dealerName" :prefix="workspace.prefix" :base="base" :active="tab" :external="external" :can-import="canImport" :can-price="canPrice" :can-accounting="canAccounting">
<main v-if="tab==='import'">
<h2>导入 / 复制订单</h2><p class="muted">确认创建后进入{{dealerName}}订单列表；ERP 内部团队负责分仓发货。</p>
<p v-if="quote?.message" class="notice">{{quote.message}}</p>
<div class="choices"><button v-for="[v,label] in importModes" :key="v" :class="{active:mode===v}" @click="changeMode(v)">{{label}}</button></div>
<section v-if="workspace.key==='mtzn'&&mode==='woo'" class="panel">
<div class="actions"><div><h3>WooCommerce 网站连接</h3><p class="muted">{{woo.url??'尚未配置'}} · {{woo.enabled?'已启用（待实际读取验证）':'未启用'}}</p></div><Link v-if="canConfigureWoo" :href="base+'/settings'" class="mvp-button">连接设置</Link></div>
<p class="muted">只同步已付款、处理中且无退款的合作商品；混合订单仅同步合作 SKU。通过审核后才进入 Vita 待分仓，拒绝发货后仍可重新通过。</p>
<div class="actions"><button class="mvp-button mvp-button-primary" :disabled="busy||!woo.enabled" @click="syncWoo(1)">同步订单</button><button v-if="sourceMore" class="mvp-button" :disabled="busy||!woo.enabled||sourcePage>=100" @click="syncWoo(sourcePage+1)">同步下一页（{{sourcePage+1}}）</button></div>
<div class="choices"><button v-for="[v,label] in [['all','全部订单'],['pending','待审核'],['approved','已通过'],['rejected','拒绝发货']]" :key="v" :class="{active:wooStatus===v}" :disabled="busy" @click="wooStatus=v;loadWoo(1)">{{label}} {{v==='all'?Object.values(wooCounts).reduce((a,b)=>a+b,0):wooCounts[v as WooStatus]}}</button></div>
<div v-if="wooLoaded" class="scroll"><table><thead><tr><th>网站订单号</th><th>日期</th><th>合作 SKU / 数量</th><th>状态</th><th>操作</th></tr></thead><tbody>
<tr v-for="o in wooOrders" :key="o.id"><td>{{o.number}} (#{{o.id}})<small v-if="o.mixed" style="display:block">混合订单 · 仅合作商品</small></td><td>{{o.date}}</td><td><div v-for="line in o.lines" :key="line.id">{{line.sku}} × {{line.quantity}}</div></td><td :class="o.status==='approved'?'stock-ok':o.status==='rejected'?'stock-zero':'stock-low'">{{wooLabels[o.status]}}</td><td><span v-if="o.status==='approved'" class="stock-ok">已交付分仓</span><template v-else-if="external"><button class="mvp-button mvp-button-primary" :disabled="busy||!woo.enabled" @click="decideWoo(o,'approve')">通过审核</button> <button v-if="o.status==='pending'" class="mvp-button" :disabled="busy" @click="decideWoo(o,'reject')">拒绝发货</button></template><span v-else>等待经销商审核</span></td></tr>
<tr v-if="!wooOrders.length"><td colspan="5">暂无符合条件的同步订单</td></tr></tbody></table><button class="mvp-button" :disabled="busy||wooPage<=1" @click="loadWoo(wooPage-1)">上一页</button> <small>第 {{wooPage}} / {{wooLastPage}} 页</small> <button class="mvp-button" :disabled="busy||wooPage>=wooLastPage" @click="loadWoo(wooPage+1)">下一页</button></div>
</section>
<section v-if="mode==='paste'" class="panel"><label>粘贴原始订单信息<textarea v-model="raw" rows="7" @input="reset" placeholder="支持含表头的 Excel 多行复制，或订单号：… / SKU：… 等逐行字段；多笔用空行分隔。"></textarea></label><button class="mvp-button" @click="parse">解析订单信息</button></section>
<section v-if="mode==='amazon'||mode==='file'" :key="mode" class="panel"><h3>{{mode==='amazon'?'上传 Amazon FBM 原始报表':'上传标准订单表'}}</h3><p class="muted" v-if="mode==='amazon'">直接上传 Amazon 导出的待发货订单文件，不需转换格式。自动匹配已发布{{dealerName}}报价，保留原始订单号及商品行编号。</p><label>选择订单文件 <input type="file" accept=".xlsx,.txt,.csv,.tsv" :disabled="busy" @change="file=($event.target as HTMLInputElement).files?.[0]??null;reset()"></label><a v-if="mode==='file'" :href="base+'/import/template'">下载标准 Excel 模板</a></section>
<section v-if="mode!=='file'&&mode!=='amazon'&&mode!=='woo'" class="panel scroll"><table><thead><tr><th v-for="[k,label] in fields" :key="k">{{label}}</th><th>操作</th></tr></thead><tbody><tr v-for="(row,i) in rows" :key="i"><td v-for="[k] in fields" :key="k"><input v-model="row[k]" :type="k==='order_date'?'date':'text'" :aria-label="k+'-'+i" @input="reset"></td><td><button class="mvp-button" @click="rows.splice(i,1);reset()">删除</button></td></tr></tbody></table><button class="mvp-button" @click="rows.push(empty());reset()">添加商品行</button><small>同一来源订单号可录入多个 SKU 行；订单首行需完整地址。</small></section>
<button v-if="mode!=='woo'" class="mvp-button mvp-button-primary" :disabled="busy||!quote?.revision||((mode==='file'||mode==='amazon')&&!file)" @click="submit()">预检订单</button>
<section v-if="result" class="panel scroll"><h3>预检 {{result.count}} 笔订单 · 报价版本 {{result.quote_revision}}</h3><p v-for="e in result.errors" :key="e.row+e.message" class="notice">第 {{e.row}} 行：{{e.message}}</p><table><thead><tr><th>来源订单</th><th>收件人</th><th>SKU × 数量</th><th>合作单价 USD</th></tr></thead><tbody><tr v-for="r in result.preview" :key="r.row"><td>{{r.order_number}}</td><td>{{r.customer}}</td><td>{{r.sku_detail}}</td><td>{{r.unit_price}}</td></tr></tbody></table><label v-if="result.token"><input type="checkbox" v-model="confirmed">已核对订单及当前合作价格</label><button class="mvp-button mvp-button-primary" :disabled="busy||!confirmed||!result.token" @click="submit(true)">确认创建{{dealerName}}订单</button></section>
<p v-if="message" role="status" class="notice">{{message}} <Link :href="base+'/order'">查看订单列表</Link></p>
</main>
<main v-if="tab==='order'&&orders">
<div class="choices"><button v-for="[v,label] in views" :key="v" :class="{active:selected===v}" @click="filter({view_state:v,page:1})">{{label}} <strong>{{counts?.[v]??0}}</strong></button></div>
<p v-if="editMessage" class="notice">{{editMessage}}</p><form v-if="editId!==null" class="panel" @submit.prevent="saveEdit"><h3>修改尚未分仓订单的收件资料</h3><div class="choices"><label v-for="[k,label] in fields.filter(f=>!['external_order_number','order_date','sku','quantity'].includes(f[0]))" :key="k">{{label}} <input v-model="editData[k]"></label></div><label>修改原因 <input v-model="editReason" minlength="3" required></label><button class="mvp-button mvp-button-primary">保存</button> <button type="button" class="mvp-button" @click="editId=null">取消</button></form>
<GlobalGrid :namespace="gridNamespace" :title="dealerName+'订单列表'" :columns="columns" :rows="orders.data" :page="orders" :required-column-ids="['order_number']" :search="filters?.search??''" :sort="{colId:filters?.sort??'date',direction:filters?.direction==='asc'?'asc':'desc'}" @page-change="p=>filter({page:p})" @page-size-change="s=>filter({per_page:s,page:1})" @search-change="s=>filter({search:s,page:1})" @sort-change="s=>filter({sort:s.colId,direction:s.direction??'desc',page:1})"><template #actions><a class="mvp-button" :href="exportOrders">导出当前视图 CSV</a></template></GlobalGrid>
</main>
<main v-if="tab==='price'"><h2>{{dealerName}}合作报价</h2><p class="muted">直接读取已发布合作报价，不显示内部价格。<span v-if="workspace.key==='cy'">暂估尾程 USD 12/单。</span></p><p v-if="quote?.message" class="notice">{{quote.message}}</p><section class="panel scroll"><table><thead><tr><th>SKU</th><th>产品</th><th>合作单价 USD</th></tr></thead><tbody><tr v-for="r in quote?.rows" :key="r.sku"><td>{{r.sku}}</td><td>{{r.name}}</td><td>${{r.unit_price}}</td></tr></tbody></table></section></main>
<main v-if="tab==='inventory'&&stockReport">
<div class="actions"><div><h2>合作商品库存</h2><p class="muted">仅显示当前合作报价商品及授权仓库的 ERP 可用库存；非独占库存。</p></div><button class="mvp-button" @click="router.reload({only:['stockReport']})">刷新库存</button></div>
<p v-if="stockReport.message" class="notice">{{stockReport.message}}</p>
<div class="choices"><button v-for="[v,label] in [['all','全部商品'],['available','有货商品'],['empty','缺货商品'],['unknown','待核对']]" :key="v" :class="{active:stockFilter===v}" @click="stockFilter=v">{{label}}</button><input v-model="stockSearch" placeholder="搜索 SKU / 产品" aria-label="搜索库存商品"></div>
<section class="panel scroll"><table><thead><tr><th>SKU</th><th>产品</th><th v-for="w in stockReport.warehouses" :key="w.code">{{w.name}}</th><th>合计</th></tr></thead><tbody><tr v-for="r in stockRows" :key="r.sku"><td>{{r.sku}}</td><td>{{r.name}}</td><td v-for="w in stockReport.warehouses" :key="w.code" :class="stockClass(r.stock[w.code])">{{r.stock[w.code]??'待核对'}}</td><td :class="stockClass(r.total)">{{r.total??'待核对'}}</td></tr><tr v-if="!stockRows.length"><td :colspan="stockReport.warehouses.length+3">暂无符合条件的商品</td></tr></tbody></table></section>
<p class="muted">ERP 查询时间：{{new Date(stockReport.as_of).toLocaleString()}}（不是仓库实时同步时间）。0 = 当前无可用库存；待核对 = 未确认或不可用，不计入合计。</p>
</main>
<main v-if="tab==='accounting'&&report"><h2>财务结算</h2><p class="notice"><span v-if="report.terms_pending">尾程、操作费及应付总额待确认；仅复核已出库商品金额。</span><span v-else>复核稿，非正式付款通知。</span> ERP 最早订单 {{report.earliest_order??'无'}}<span v-if="!report.terms_pending">；API 与暂估费用仍待核销。</span></p><section class="panel actions"><label>账期 <input type="month" v-model="month"></label><label>时区 <select v-model="timezone"><option>UTC</option><option>Asia/Shanghai</option></select></label><button class="mvp-button" @click="router.get(base+'/accounting',{month,timezone})">查询</button><a class="mvp-button mvp-button-primary" :href="accountingUrl">下载财务 Excel</a></section><div class="choices"><div v-for="[k,label] in [['goods_cents',report.terms_pending?'商品金额':'商品货本'],['actual_cents','正式尾程'],['api_cents','API尾程'],['estimate_cents','暂估尾程'],['operation_cents','操作费'],['total_cents','合计试算']]" :key="k" class="metric">{{label}} <strong>{{money((report.totals as any)[k])}}</strong></div></div><section class="panel scroll"><table><thead><tr><th>订单</th><th>商品</th><th>出库时间 UTC</th><th>货本</th><th>正式尾程</th><th>API尾程</th><th>暂估</th><th>操作费</th><th>{{report.terms_pending?'应付总额（待确认）':'合计'}}</th></tr></thead><tbody><tr v-for="r in report.rows" :key="r.order_id"><td>{{r.erp_order_id}}</td><td>{{r.sku}} × {{r.quantity}}</td><td>{{r.shipped_at}}</td><td>{{money(r.goods_cents)}}</td><td>{{money(r.actual_cents)}}</td><td>{{money(r.api_cents)}}</td><td>{{money(r.estimate_cents)}}</td><td>{{money(r.operation_cents)}}</td><td>{{money(r.total_cents)}}</td></tr></tbody></table><p>待复核：{{report.totals.review_count}} 笔</p></section></main>
</ChunyiMinimalLayout>
</template>
<style scoped>
.cy-shell{min-height:100vh;background:#f6f7fa;padding:24px;max-width:1800px;margin:auto;color:#242b3a}.cy-shell header,.identity,.actions{display:flex;align-items:center;gap:14px;justify-content:space-between}.identity{justify-content:flex-start}.mark{background:#47365f;color:white;font-weight:700;padding:12px;border-radius:8px}.cy-shell h1{font-size:22px;margin:0}.cy-shell h2{font-size:18px;margin:12px 0}.cy-shell header{margin-bottom:20px}.muted,small{color:#64748b;font-size:12px}.panel{background:white;border:1px solid #dfe3eb;border-radius:8px;padding:14px;margin:12px 0}.choices{display:flex;flex-wrap:wrap;gap:10px;margin:14px 0}.choices button,.metric{border:1px solid #dfe3eb;background:white;padding:13px 20px;border-radius:8px}.choices button.active{border-color:#7563b5;color:#6751a6;background:#f0ebfb}.choices strong,.metric strong{display:block;font-size:20px;margin-top:6px}.notice{background:#fffaf0;color:#855e20;padding:12px;border-radius:6px}.scroll{overflow:auto}table{width:100%;border-collapse:collapse;white-space:nowrap}td,th{padding:9px;border-bottom:1px solid #e8ebf0;text-align:left}th{background:#f8fafc;color:#566175}input:not([type=checkbox]),textarea,select{border:1px solid #d6dbe5;border-radius:5px;padding:8px}textarea{width:100%;display:block;margin:8px 0}td input{width:140px}.panel label{margin-right:12px}.actions{flex-wrap:wrap;justify-content:flex-start}@media(max-width:600px){.cy-shell{padding:12px}.cy-shell h1{font-size:17px}.choices button{padding:10px}.cy-shell header{align-items:flex-start}}
.stock-zero{color:#b42318;font-weight:600}.stock-low{color:#b54708;font-weight:600}.stock-ok{color:#18794e;font-weight:600}.stock-unknown{color:#667085}</style>
