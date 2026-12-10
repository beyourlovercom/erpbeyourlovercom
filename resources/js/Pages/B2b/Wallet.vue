<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3'
import { ref } from 'vue'
import axios from 'axios'
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue'
type Entry={id:number;kind:string;amount_cents:number;wallet_order_id:number|null;created_at:string;actor_id?:number;evidence?:{bank_account_code?:string;bank_reference?:string;received_on?:string;note?:string}}
type WalletOrder={id:number;erp_order_id:string;state:string;quantity:number;product_cents:number;freight_cents:number;freight_source:string;reserved_cents:number}
const props=defineProps<{books:{id:number;title:string}[];book:number|null;summary:{account:{id:number;currency:string}|null;balances:{posted_cents:number;reserved_cents:number;available_cents:number}|null;entries:Entry[];orders:WalletOrder[]}|null;canFinance:boolean}>()
const book=ref(String(props.book??''))
const amount=ref(''),bank=ref(''),reference=ref(''),date=ref(''),note=ref(''),confirmed=ref(false),busy=ref(false),error=ref('')
const money=(n:number|undefined)=>n===undefined?'—':(Number(n)/100).toLocaleString('en-US',{style:'currency',currency:'USD'})
const state=(s:string)=>({waiting:'余额不足 / 待预占',reserved:'已预占',charged:'已扣款',cancelled:'已取消'}[s]??s)
const fee=(s:string)=>({estimated:'预估运费',confirmed_bill:'正式账单',moreplus_api_provisional:'仓库 API · 待校正'}[s]??s)
const kind=(s:string)=>({recharge:'银行充值',shipment_charge:'发货扣款',freight_adjustment:'运费差额调整'}[s]??s)
function load(){router.get('/b2b/wallets',book.value?{book:book.value}:{},{replace:true})}
async function action(op:'open'|'recharge'){
 if(!props.book||busy.value)return
 if(op==='recharge'&&(!confirmed.value||!amount.value||!bank.value||!reference.value||!date.value||!note.value))return
 busy.value=true;error.value=''
 try{await axios.post('/b2b/wallets/'+props.book+'/'+op,op==='recharge'?{amount:amount.value,bank_account_code:bank.value,bank_reference:reference.value,received_on:date.value,note:note.value,confirmed:confirmed.value}:{})
 amount.value='';reference.value='';note.value='';confirmed.value=false;load()
 }catch(e:any){error.value=e?.response?.data?.message??'操作失败，未确认新增流水。'}finally{busy.value=false}
}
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
     <form v-if="canFinance" class="mvp-card panel" @submit.prevent="action('recharge')"><h3>银行到账确认</h3><div class="fields"><label>实际到账金额 USD<input v-model="amount" required type="number" step="0.01" min="0.01"/></label><label>收款银行账户代号<input v-model="bank" required maxlength="60" placeholder="公司银行账户内部代号"/></label><label>银行流水号<input v-model="reference" required maxlength="128"/></label><label>实际到账日期<input v-model="date" required type="date"/></label><label>凭证及备注<input v-model="note" required maxlength="500" placeholder="银行回单编号等可核验说明"/></label></div><label class="confirm"><input v-model="confirmed" type="checkbox" required/>已核对银行真实到账，确认入账</label><button class="mvp-button mvp-button-primary" :disabled="busy||!confirmed">确认充值</button></form>
     <div class="mvp-card panel"><h3>资金流水（最近 100 条）</h3><div class="scroll"><table><thead><tr><th>时间</th><th>类型</th><th>金额 USD</th><th v-if="canFinance">银行流水 / 费用凭证</th></tr></thead><tbody><tr v-for="e in summary.entries" :key="e.id"><td>{{e.created_at}}</td><td>{{kind(e.kind)}}</td><td :class="e.amount_cents<0?'danger':''">{{money(e.amount_cents)}}</td><td v-if="canFinance">{{e.evidence?.bank_reference??'—'}} {{e.evidence?.note??''}}</td></tr><tr v-if="!summary.entries.length"><td colspan="4">暂无资金流水</td></tr></tbody></table></div></div>
     <div class="mvp-card panel"><h3>代发订单（最近 100 条）</h3><div class="scroll"><table><thead><tr><th>ERP 订单</th><th>件数</th><th>商品费</th><th>运费</th><th>运费来源</th><th>预占金额</th><th>状态</th></tr></thead><tbody><tr v-for="o in summary.orders" :key="o.id"><td>{{o.erp_order_id}}</td><td>{{o.quantity}}</td><td>{{money(o.product_cents)}}</td><td>{{money(o.freight_cents)}}</td><td>{{fee(o.freight_source)}}</td><td>{{money(o.reserved_cents)}}</td><td>{{state(o.state)}}</td></tr><tr v-if="!summary.orders.length"><td colspan="7">暂无代发订单</td></tr></tbody></table></div></div>
    </template>
   </template>
  </section>
 </AuthenticatedLayout>
</template>
<style scoped>
.wallet{display:grid;gap:14px}.panel{padding:16px;display:grid;gap:12px}.panel label{display:flex;flex-direction:column;gap:5px;font-size:13px;font-weight:600}.panel input,.panel select{padding:8px;border:1px solid #cbd5e1;border-radius:6px;max-width:100%;background:var(--surface,#fff);color:inherit}.metrics,.fields{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:12px}.metrics strong{font-size:26px}.panel .confirm{flex-direction:row;align-items:center}.danger{color:#b91c1c}.scroll{overflow:auto}table{border-collapse:collapse;width:100%;font-size:13px}th,td{text-align:left;padding:9px;border-bottom:1px solid #e2e8f0;white-space:nowrap}th{background:#f1f5f9;color:#334155}
</style>
