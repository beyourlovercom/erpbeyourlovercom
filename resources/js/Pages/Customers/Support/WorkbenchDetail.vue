<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3'
import { computed } from 'vue'
import AuthenticatedLayout from '../../../Layouts/AuthenticatedLayout.vue'
import {label,statuses,priorities} from './ticketWorkbenchLabels'
import ClaimCreatePanel from './ClaimCreatePanel.vue'
type Item={id:number;sku:string;name:string;quantity:number}
type Order={id:number;number:string;role:string|null;origin_id:number|null;shipment_id?:number|null;warehouse:string|null;carrier:string|null;tracking:string|null;items:Item[]}
type Diagnosis={id:number;category:string;symptom:string;root_cause:string|null;responsibility:string;evidence_reference:string|null;order_item_id:number|null;created_at:string}
const props=defineProps<{ticket:{id:number;number:string;subject:string;description:string|null;status:string;priority:string;assigned_user_id:number|null;customer_name:string|null;customer_id?:number|null};orders:Order[];diagnoses:Diagnosis[];notes:{id:number;body:string;recorded_by:number;created_at:string}[];categories:string[];responsibilities:string[];users:{id:number;name:string}[];canOperate:boolean;canViewClaims?:boolean;canManageClaims?:boolean;claimLinks?:{id:number;kind:string;state:string;counterparty_name:string}[]}>()
const url='/ticket-os/'+props.ticket.id
const edit=useForm({subject:props.ticket.subject,description:props.ticket.description??'',status:props.ticket.status,priority:props.ticket.priority,assigned_user_id:props.ticket.assigned_user_id??''})
const link=useForm({order_number:'',confirmed_customer_id:'',identity_evidence:''})
const diagnosis=useForm({category:'other',symptom:'',root_cause:'',responsibility:'unconfirmed',evidence_reference:'',order_item_id:'' as string|number})
const note=useForm({body:''})
const items=computed(()=>props.orders.flatMap(o=>o.items.map(i=>({...i,order:o.number}))))
const itemLabel=(id:number|null)=>id?items.value.find(i=>i.id===id)?.sku??'已关联商品':'整单/未定位商品'
const saveDiagnosis=()=>diagnosis.post(url+'/diagnoses',{preserveScroll:true,onSuccess:()=>diagnosis.reset()})
</script>
<template>
<Head :title="ticket.number+' · 工单中心'"/>
<AuthenticatedLayout title="工单详情" :breadcrumbs="['BYL ERP','工单中心',ticket.number]">
<div class="erp-form-page"><div class="erp-form-content">
<div class="erp-form-header-row"><div><p class="erp-form-subtitle">{{ticket.number}} · {{ticket.customer_name??'未绑定客户'}}</p><h1 class="erp-form-title">{{ticket.subject}}</h1></div><div class="erp-form-header-actions page-header-actions"><Link href="/ticket-os" class="erp-btn erp-btn-secondary">返回全部工单</Link></div></div>
<div class="columns">
<section>
<article class="erp-form-card"><h2 class="erp-form-card-title">01 售后登记</h2><form v-if="canOperate" class="fields" @submit.prevent="edit.patch(url,{preserveScroll:true})"><label class="wide">主题<input v-model="edit.subject" class="erp-input" required maxlength="255"/></label><label>状态<select v-model="edit.status" aria-label="状态" class="erp-select"><option v-for="s in statuses" :key="s" :value="s">{{label(s)}}</option></select></label><label>优先级<select v-model="edit.priority" class="erp-select"><option v-for="p in priorities" :key="p" :value="p">{{label(p)}}</option></select></label><label>负责人<select v-model="edit.assigned_user_id" class="erp-select"><option value="">未分配</option><option v-for="u in users" :key="u.id" :value="u.id">{{u.name}}</option></select></label><label class="wide">反馈描述<textarea v-model="edit.description" class="erp-textarea" rows="4" maxlength="10000"/></label><p v-for="(e,k) in edit.errors" :key="k" class="erp-field-error wide">{{e}}</p><div class="wide"><button class="erp-btn erp-btn-primary" :disabled="edit.processing">保存工单</button></div></form><div v-else><p>{{label(ticket.status)}} · {{label(ticket.priority)}}</p><p class="pre">{{ticket.description}}</p></div></article>
<article class="erp-form-card"><h2 class="erp-form-card-title">02 原因与责任</h2><p>客户反馈与确认责任分开；历史记录保留，不自动发起赔偿。</p>
<form v-if="canOperate" class="fields" @submit.prevent="saveDiagnosis"><label>问题分类<select v-model="diagnosis.category" class="erp-select"><option v-for="c in categories" :key="c" :value="c">{{label(c)}}</option></select></label><label>关联 SKU<select v-model="diagnosis.order_item_id" class="erp-select"><option value="">整单 / 未定位商品</option><option v-for="i in items" :key="i.id" :value="i.id">{{i.order}} · {{i.sku}}</option></select></label><label class="wide">故障现象<input v-model="diagnosis.symptom" required maxlength="255" class="erp-input"/></label><label>根因<input v-model="diagnosis.root_cause" maxlength="255" class="erp-input" :required="diagnosis.responsibility!=='unconfirmed'"/></label><label>责任方<select v-model="diagnosis.responsibility" class="erp-select"><option v-for="r in responsibilities" :key="r" :value="r">{{label(r)}}</option></select></label><label class="wide">证据编号或说明<textarea v-model="diagnosis.evidence_reference" class="erp-textarea" maxlength="4000" :required="diagnosis.responsibility!=='unconfirmed'"/></label><p v-for="(e,k) in diagnosis.errors" :key="k" class="erp-field-error wide">{{e}}</p><div class="wide"><button class="erp-btn erp-btn-primary" :disabled="diagnosis.processing">登记归因记录</button></div></form>
<div v-for="d in diagnoses" :key="d.id" class="record"><strong>{{label(d.category)}} · {{label(d.responsibility)}} · {{itemLabel(d.order_item_id)}}</strong><p>{{d.symptom}}</p><p>根因：{{d.root_cause||'待确认'}}</p><p class="pre">证据：{{d.evidence_reference||'未登记'}}</p><small>{{d.created_at}}</small></div><p v-if="!diagnoses.length">暂无归因记录</p>
</article>
<article class="erp-form-card"><h2 class="erp-form-card-title">内部备注</h2><form v-if="canOperate" @submit.prevent="note.post(url+'/notes',{preserveScroll:true,onSuccess:()=>note.reset()})"><textarea v-model="note.body" class="erp-textarea" required maxlength="4000" rows="3" placeholder="仅限 ERP 内部处理记录"/><p v-if="note.errors.body" class="erp-field-error">{{note.errors.body}}</p><button class="erp-btn erp-btn-secondary" :disabled="note.processing">添加备注</button></form><div v-for="n in notes" :key="n.id" class="record"><p class="pre">{{n.body}}</p><small>员工 #{{n.recorded_by}} · {{n.created_at}}</small></div></article>
</section>
<aside>
<article class="erp-form-card"><h2 class="erp-form-card-title">关联订单 ({{orders.length}})</h2><form v-if="canOperate" @submit.prevent="link.post(url+'/orders',{preserveScroll:true,onSuccess:()=>link.reset()})"><label>完整前台订单号<input v-model="link.order_number" required maxlength="100" class="erp-input"/></label><template v-if="!ticket.customer_id"><label>已核实客户档案 ID<input v-model="link.confirmed_customer_id" type="number" min="1" required class="erp-input"/></label><label>客户身份核对依据<textarea v-model="link.identity_evidence" required maxlength="1000" class="erp-textarea"/></label><p>仅首次绑定允许核实客户，不能替换已有客户。</p></template><p>仅允许唯一、同客户的已核实订单。</p><p v-for="(e,k) in link.errors" :key="k" class="erp-field-error">{{e}}</p><button class="erp-btn erp-btn-secondary" :disabled="link.processing">绑定订单</button></form><div v-for="o in orders" :key="o.id" class="record"><strong><Link :href="'/orders/'+o.id">{{o.number}}</Link> · {{label(o.role)}}</strong><p>{{o.warehouse??'—'}} · {{o.carrier??'—'}}</p><p>{{o.tracking??'暂无物流单号'}}</p><p v-if="o.origin_id">原履约 ID：{{o.origin_id}}</p><div v-for="i in o.items" :key="i.id">{{i.sku}} × {{i.quantity}} · {{i.name}}</div></div></article>
<article class="erp-form-card"><h2 class="erp-form-card-title">邮件会话</h2><p>等待 Mail Center 正式接口；当前不收发邮件。</p></article>
<ClaimCreatePanel v-if="canViewClaims" :ticket-id="ticket.id" :orders="orders" :diagnoses="diagnoses" :claim-links="claimLinks??[]" :can-manage="!!canManageClaims"/><article v-else class="erp-form-card"><h2 class="erp-form-card-title">损失与结算</h2><p>费用追偿仅限已授权员工；工单结案不代表费用已结清。</p></article>
</aside>
</div></div></div>
</AuthenticatedLayout>
</template>
<style scoped>.columns{display:grid;grid-template-columns:minmax(0,2fr) minmax(270px,1fr);gap:12px}.columns article{margin-bottom:12px}.fields{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}.fields label,aside label{display:grid;gap:5px}.wide{grid-column:1/-1}.record{border-top:1px solid #dfe5e7;margin-top:12px;padding-top:12px;overflow-wrap:anywhere}.record p{margin:4px 0}.pre{white-space:pre-wrap;overflow-wrap:anywhere}@media(max-width:850px){.columns,.fields{grid-template-columns:1fr}}</style>
