<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3'
import { computed,ref } from 'vue'
import axios from 'axios'
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue'
type Entry={id:number;kind:string;amount_cents:number;wallet_order_id:number|null;created_at:string;actor_id?:number;evidence?:{bank_account_code?:string;bank_reference?:string;received_on?:string;note?:string;receipt?:{sha256:string;extension:string;bytes:number}}}
type WalletOrder={id:number;erp_order_id:string;state:string;quantity:number;product_cents:number;freight_cents:number;freight_source:string;reserved_cents:number}
const props=defineProps<{books:{id:number;title:string}[];book:number|null;summary:{account:{id:number;currency:string;portal_active?:boolean;portal_expires_at?:string|null}|null;balances:{posted_cents:number;reserved_cents:number;available_cents:number}|null;entries:Entry[];orders:WalletOrder[]}|null;canFinance:boolean;canOrder?:boolean;products?:{product_id:number;sku:string;name:string;unit_price:string}[]}>()
const book=ref(String(props.book??''))
const receipt=ref<File|null>(null),portalCode=ref(''),portalExpiry=ref('')
const amount=ref(''),bank=ref(''),reference=ref(''),date=ref(''),note=ref(''),confirmed=ref(false),busy=ref(false),error=ref('')
const money=(n:number|undefined)=>n===undefined?'—':(Number(n)/100).toLocaleString('en-US',{style:'currency',currency:'USD'})
const state=(s:string)=>({waiting:'余额不足 / 待预占',reserved:'已预占',partial:'部分已扣款',charged:'已扣款',cancelled:'已取消',refunded:'已退回余额'}[s]??s)
const fee=(s:string)=>({mixed:'混合费用 / 部分待校正',estimated:'预估运费',confirmed_bill:'正式账单',moreplus_api_provisional:'仓库 API · 待校正'}[s]??s)
const kind=(s:string)=>({recharge:'银行充值',shipment_charge:'发货扣款',freight_adjustment:'运费差额调整',recharge_reversal:'充值冲正',order_refund:'订单退款至余额',order_cancelled:'取消订单释放预占',portal_issued:'开通客户查询',portal_revoked:'撤销客户查询'}[s]??s)
function load(){portalCode.value='';router.get('/b2b/wallets',book.value?{book:book.value}:{},{replace:true})}
async function action(op:'open'|'recharge'){
 if(!props.book||busy.value)return
 if(op==='recharge'&&(!confirmed.value||!amount.value||!bank.value||!reference.value||!date.value||!note.value))return
 busy.value=true;error.value=''
 try{
  if(op==='recharge'){
   const data=new FormData()
   for(const [k,v] of Object.entries({amount:amount.value,bank_account_code:bank.value,bank_reference:reference.value,received_on:date.value,note:note.value,confirmed:'1'}))data.append(k,v)
   if(receipt.value)data.append('receipt',receipt.value)
   await axios.post('/b2b/wallets/'+props.book+'/'+op,data)
  }else await axios.post('/b2b/wallets/'+props.book+'/'+op,{})
  amount.value='';reference.value='';note.value='';receipt.value=null;confirmed.value=false;load()
 }catch(e:any){error.value=e?.response?.data?.message??'操作失败，未确认新增流水。'}finally{busy.value=false}
}
const orderOpen=ref(false),orderRef=ref(''),sku=ref<number|null>(null),quantity=ref(1),orderItems=ref<{product_id:number;quantity:number}[]>([])
const address=ref<Record<string,string>>({recipient_name:'',phone:'',email:'',country:'',province_state:'',city:'',address_line_1:'',address_line_2:'',postal_code:'',recipient_customs_id:''})
const addressLabels:Record<string,string>={recipient_name:'收件人',phone:'电话',email:'邮箱（选填）',country:'国家 / ISO 代码',province_state:'州省',city:'城市',address_line_1:'地址',address_line_2:'地址二（选填）',postal_code:'邮编',recipient_customs_id:'清关税号（按国家要求）'}
const optionalFields=['email','address_line_2','recipient_customs_id']
const product=(id:number)=>props.products?.find(p=>p.product_id===id)
const estimate=computed(()=>orderItems.value.reduce((n,r)=>n+(Math.round(Number(product(r.product_id)?.unit_price??0)*100)+1200)*r.quantity,0))
function addProduct(){if(!sku.value||!quantity.value||quantity.value<1||orderItems.value.some(r=>r.product_id===sku.value))return;orderItems.value.push({product_id:sku.value,quantity:quantity.value});sku.value=null;quantity.value=1}
async function submitOrder(){if(!props.book||busy.value||!orderItems.value.length)return;if(!window.confirm('确认按最新已发布代发报价创建订单？余额不足时将等待充值，不直接提交仓库。'))return;busy.value=true;error.value='';try{await axios.post('/b2b/wallets/'+props.book+'/orders',{reference:orderRef.value,address:address.value,items:orderItems.value});orderOpen.value=false;load()}catch(e:any){error.value=e?.response?.data?.message??'创建失败'}finally{busy.value=false}}
const correction=ref<{path:string;label:string}|null>(null),reason=ref(''),approved=ref(false)
function review(path:string,label:string){correction.value={path,label};reason.value='';approved.value=false}
async function submitCorrection(){if(!correction.value||!approved.value||reason.value.trim().length<3||busy.value)return;busy.value=true;error.value='';try{await axios.post(correction.value.path,{reason:reason.value,confirmed:true});correction.value=null;load()}catch(e:any){error.value=e?.response?.data?.message??'操作失败，未修改流水。'}finally{busy.value=false}}
async function portal(revoke:boolean){if(!props.book||busy.value)return;if(!window.confirm(revoke?'撤销客户查询？现有客户会话立即失效。':'生成独立查询访问码？以前的访问码和会话立即失效。'))return;busy.value=true;error.value='';portalCode.value='';try{const {data}=await axios.post('/b2b/wallets/'+props.book+'/portal',{revoke,confirmed:true});portalCode.value=data.code??'';portalExpiry.value=data.expires_at??'';if(revoke)load()}catch(e:any){error.value=e?.response?.data?.message??'操作失败'}finally{busy.value=false}}
</script>
<template>
 <Head title="经销商预存账户"/>
 <AuthenticatedLayout title="经销商预存账户" :breadcrumbs="['BYL ERP','B2B','预存账户']">
  <section class="mvp-page wallet">
   <div class="mvp-page-heading"><div><p class="mvp-kicker">B2B / DROPSHIPPING WALLET</p><h2>经销商预存账户</h2><p>银行到账人工确认 · USD · 资金流水不可直接改写</p></div><Link class="mvp-button" href="/b2b/dealers">经销商管理</Link></div>
   <div class="mvp-card panel"><label>经销商<select v-model="book" @change="load"><option value="">选择已发布代发报价的客户</option><option v-for="b in books" :key="b.id" :value="String(b.id)">{{b.title}}</option></select></label></div>
   <p v-if="error" role="alert" class="danger">{{error}}</p>
   <template v-if="summary">
    <div v-if="!summary.account" class="mvp-card panel"><h3>尚未开通预存账户</h3><button v-if="canFinance" class="mvp-button mvp-button-primary" :disabled="busy" @click="action('open')">财务开通 USD 账户</button><p v-else>请联系财务开通。</p></div>
    <template v-else>
     <div class="metrics"><div v-for="m in [{name:'可用余额',v:summary.balances?.available_cents},{name:'账面余额',v:summary.balances?.posted_cents},{name:'待发货预占',v:summary.balances?.reserved_cents}]" :key="m.name" class="mvp-card panel"><span>{{m.name}}</span><strong :class="Number(m.v)<0?'danger':''">{{money(m.v)}}</strong></div></div>
     <form v-if="canFinance" class="mvp-card panel" @submit.prevent="action('recharge')"><h3>银行到账确认</h3><div class="fields"><label>实际到账金额 USD<input v-model="amount" required type="number" step="0.01" min="0.01"/></label><label>收款银行账户代号<input v-model="bank" required maxlength="60" placeholder="公司银行账户内部代号"/></label><label>银行流水号<input v-model="reference" required maxlength="128"/></label><label>实际到账日期<input v-model="date" required type="date"/></label><label>凭证及备注<input v-model="note" required maxlength="500" placeholder="银行回单编号等可核验说明"/></label></div><label>银行回单（PDF / JPG / PNG，选填）<input type="file" accept=".pdf,.jpg,.jpeg,.png" @change="receipt=($event.target as HTMLInputElement).files?.[0]??null"/></label><label class="confirm"><input v-model="confirmed" type="checkbox" required/>已核对银行真实到账，确认入账</label><button class="mvp-button mvp-button-primary" :disabled="busy||!confirmed">确认充值</button></form>
     <div v-if="canFinance" class="mvp-card panel"><h3>客户独立查询中心</h3><p>客户通过独立访问码查看自己的余额、订单和资金流水，不使用公开报价密码。<a href="/b2b/wallet-portal" target="_blank" rel="noopener noreferrer">打开客户查询入口</a></p><p v-if="!portalCode">{{summary.account?.portal_active?'已开通，过期时间 UTC '+summary.account.portal_expires_at:'未开通或已过期'}}</p><div><button class="mvp-button" :disabled="busy" @click="portal(false)">生成 / 更换访问码</button> <button class="mvp-button" :disabled="busy" @click="portal(true)">撤销访问</button></div><div v-if="portalCode"><p>以下访问码只展示一次，请通过安全渠道单独交付客户。有效期至 {{portalExpiry}} UTC。</p><input readonly :value="portalCode" @focus="($event.target as HTMLInputElement).select()"/><button class="mvp-button" @click="portalCode='';load()">已妥善保存 / 关闭</button></div></div>
     <div v-if="canOrder" class="mvp-card panel"><h3>代发订单录入</h3><button class="mvp-button" @click="orderOpen=!orderOpen">{{orderOpen?'收起':'新增代发订单'}}</button><form v-if="orderOpen" @submit.prevent="submitOrder" class="panel"><label>客户订单号<input v-model="orderRef" required maxlength="64"/></label><div class="fields"><label v-for="(label,key) in addressLabels" :key="key">{{label}}<input v-model="address[key]" :required="!optionalFields.includes(key)" :maxlength="key==='postal_code'?32:255"/></label></div><div class="fields"><label>选择商品（客户已发布报价）<select v-model="sku"><option :value="null">选择商品</option><option v-for="p in products" :key="p.product_id" :value="p.product_id">{{p.sku}} · {{p.name}} · USD {{p.unit_price}}</option></select></label><label>数量<input v-model.number="quantity" type="number" min="1" max="1000"/></label><button type="button" class="mvp-button" @click="addProduct">添加商品</button></div><div v-for="(r,i) in orderItems" :key="r.product_id">{{product(r.product_id)?.sku}} × {{r.quantity}} · USD {{product(r.product_id)?.unit_price}} <button type="button" class="mvp-button" @click="orderItems.splice(i,1)">移除</button></div><p>预计预占 {{money(estimate)}}（每件预估尾程 $12，实际费用后续校正）</p><button class="mvp-button mvp-button-primary" :disabled="busy||!orderItems.length">创建代发订单</button></form></div>
     <form v-if="correction" class="mvp-card panel" @submit.prevent="submitCorrection"><h3>{{correction.label}}</h3><p>本操作保留原始流水；退款只退回预存账户，不发起银行退款。</p><label>原因<input v-model="reason" required minlength="3" maxlength="500"/></label><label class="confirm"><input v-model="approved" type="checkbox" required/>已核实并确认</label><div><button class="mvp-button mvp-button-primary" :disabled="busy||!approved">确认执行</button> <button type="button" class="mvp-button" @click="correction=null">取消</button></div></form>
     <div class="mvp-card panel"><div><h3>资金流水（最近 100 条）</h3><a class="mvp-button" :href="'/b2b/wallets/'+book+'/statement'">下载完整账单 Excel</a></div><div class="scroll"><table><thead><tr><th>时间</th><th>类型</th><th>金额 USD</th><th v-if="canFinance">银行流水 / 费用凭证</th></tr></thead><tbody><tr v-for="e in summary.entries" :key="e.id"><td>{{e.created_at}}</td><td>{{kind(e.kind)}}</td><td :class="e.amount_cents<0?'danger':''">{{money(e.amount_cents)}}</td><td v-if="canFinance">{{e.evidence?.bank_reference??'—'}} {{e.evidence?.note??''}} <a v-if="e.evidence?.receipt" :href="'/b2b/wallets/'+book+'/entries/'+e.id+'/receipt'">下载回单</a> <button v-if="e.kind==='recharge'" class="mvp-button" @click="review('/b2b/wallets/'+book+'/entries/'+e.id+'/reverse','冲正该笔充值')">冲正</button></td></tr><tr v-if="!summary.entries.length"><td colspan="4">暂无资金流水</td></tr></tbody></table></div></div>
     <div class="mvp-card panel"><h3>代发订单（最近 100 条）</h3><div class="scroll"><table><thead><tr><th>ERP 订单</th><th>件数</th><th>商品费</th><th>运费</th><th>运费来源</th><th>预占金额</th><th>状态</th><th>操作</th></tr></thead><tbody><tr v-for="o in summary.orders" :key="o.id"><td>{{o.erp_order_id}}</td><td>{{o.quantity}}</td><td>{{money(o.product_cents)}}</td><td>{{money(o.freight_cents)}}</td><td>{{fee(o.freight_source)}}</td><td>{{money(o.reserved_cents)}}</td><td>{{state(o.state)}}</td><td><button v-if="canOrder&&['waiting','reserved'].includes(o.state)" class="mvp-button" @click="review('/b2b/wallets/'+book+'/orders/'+o.id+'/cancel','取消未分仓订单')">取消订单</button><button v-if="canFinance&&o.state==='charged'" class="mvp-button" @click="review('/b2b/wallets/'+book+'/orders/'+o.id+'/refund','全额退回预存余额')">退款</button></td></tr><tr v-if="!summary.orders.length"><td colspan="7">暂无代发订单</td></tr></tbody></table></div></div>
    </template>
   </template>
  </section>
 </AuthenticatedLayout>
</template>
<style scoped>
.wallet{display:grid;gap:14px}.panel{padding:16px;display:grid;gap:12px}.panel label{display:flex;flex-direction:column;gap:5px;font-size:13px;font-weight:600}.panel input,.panel select{padding:8px;border:1px solid #cbd5e1;border-radius:6px;max-width:100%;background:var(--surface,#fff);color:inherit}.metrics,.fields{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:12px}.metrics strong{font-size:26px}.panel .confirm{flex-direction:row;align-items:center}.danger{color:#b91c1c}.scroll{overflow:auto}table{border-collapse:collapse;width:100%;font-size:13px}th,td{text-align:left;padding:9px;border-bottom:1px solid #e2e8f0;white-space:nowrap}th{background:#f1f5f9;color:#334155}
</style>
