<script setup lang="ts">
import TicketOrderPicker from './TicketOrderPicker.vue'
import { Link, useForm } from '@inertiajs/vue3'
import { computed,ref,watch } from 'vue'
import {label,statuses,priorities} from './ticketWorkbenchLabels'
import type { TicketDetailProps } from './ticketDetailTypes'
import TicketFactoryCasePanel from './TicketFactoryCasePanel.vue'
import TicketMailTimeline from './TicketMailTimeline.vue'
import OrderQuickView from '../../../Components/Orders/OrderQuickView.vue'
const props=defineProps<TicketDetailProps>()
const quickOrder=ref<{path:string;number:string}>()
const showOrder=(o:{id:number;number:string})=>{quickOrder.value={path:'/orders/'+o.id,number:o.number}}
const url='/ticket-os/'+props.ticket.id
const edit=useForm({subject:props.ticket.subject,description:props.ticket.description??'',status:props.ticket.status,priority:props.ticket.priority,assigned_user_id:props.ticket.assigned_user_id??''})
const syncingEdit=ref(false)
watch(()=>props.ticket, t=>{
  if(edit.isDirty && !syncingEdit.value)return
  edit.defaults({subject:t.subject,description:t.description??'',status:t.status,priority:t.priority,assigned_user_id:t.assigned_user_id??''})
  edit.reset()
})
const link=useForm({order_id:'' as number|string})
const diagnosis=useForm({category:'other',symptom:'',root_cause:'',responsibility:'unconfirmed',evidence_reference:'',order_item_id:'' as string|number,verified_defective_units:'' as string|number})
const note=useForm({body:''})
const factory = ref<InstanceType<typeof TicketFactoryCasePanel>|null>(null)
const inFlight = computed(() => edit.processing || link.processing || note.processing || diagnosis.processing || !!factory.value?.busy)
const dirty = computed(() => edit.isDirty || link.isDirty || diagnosis.isDirty || note.isDirty || !!factory.value?.dirty)
defineExpose({dirty,inFlight})
const withReturn = <T extends object>(data:T) => props.compact
  ? {...data,workbench_context:Object.fromEntries(new URLSearchParams(window.location.search))}
  : data
function saveEdit() {
  if(edit.processing)return
  syncingEdit.value=true
  edit.transform(withReturn).patch(url,{preserveScroll:true,
    onSuccess:()=>{edit.defaults({subject:props.ticket.subject,description:props.ticket.description??'',status:props.ticket.status,priority:props.ticket.priority,assigned_user_id:props.ticket.assigned_user_id??''});edit.reset()},
    onFinish:()=>{syncingEdit.value=false}})
}
function resolve() {
  if(edit.processing)return
  const reopen=['resolved','closed'].includes(props.ticket.status)
  if(!window.confirm((reopen?'重新打开':'标记为已解决')+' '+props.ticket.number+'？'+(edit.isDirty?'同时保存当前工单编辑。':'')))return
  edit.status=reopen?'open':'resolved'
  activeArea.value='registration'
  saveEdit()
}
const saveNote=()=>note.transform(withReturn).post(url+'/notes',{preserveScroll:true,onSuccess:()=>note.reset()})
const saveOrder=()=>link.transform(withReturn).post(url+'/orders',{preserveScroll:true,onSuccess:()=>link.reset()})
const items=computed(()=>props.orders.flatMap(o=>o.items.map(i=>({...i,order:o.number}))))
const itemLabel=(id:number|null)=>id?items.value.find(i=>i.id===id)?.sku??'已关联商品':'整单/未定位商品'
const saveDiagnosis=()=>diagnosis.transform(data=>withReturn({...data,verified_defective_units:data.responsibility==='factory'&&['charging','function','structure','appearance','packaging'].includes(data.category)?data.verified_defective_units:''})).post(url+'/diagnoses',{preserveScroll:true,onSuccess:()=>diagnosis.reset()})
const anchor=(part:string)=>'ticket-'+props.ticket.id+'-'+part
const activeArea=ref('conversation')
const factoryOpened=ref(!props.compact)
const jump=(part:string)=>{activeArea.value=part;if(part==='diagnosis')factoryOpened.value=true; if(!props.compact)document.getElementById(anchor(part))?.scrollIntoView({block:'start',behavior:'smooth'})}
const shown=(part:string)=>!props.compact||activeArea.value===part

</script>
<template>
<div class="ticket-detail-shell" :class="{compact:props.compact}"><div class="erp-form-header-row"><div><p class="erp-form-subtitle">{{ticket.number}} · {{ticket.customer_name??'订单工单'}}</p><h1 v-if="!compact" class="erp-form-title">{{ticket.subject}}</h1><h2 v-else class="erp-form-title">{{ticket.subject}}</h2><div class="detail-badges"><span>{{label(ticket.status)}}</span><span>{{label(ticket.priority)}}</span></div></div><div class="erp-form-header-actions page-header-actions"><Link v-if="compact" :href="url" class="erp-btn erp-btn-secondary">完整详情 ↗</Link><Link v-else href="/ticket-os" class="erp-btn erp-btn-secondary">返回全部工单</Link></div></div>
<div class="detail-nav" aria-label="工单处理区域"><button type="button" class="erp-btn erp-btn-secondary" @click="jump('orders')">关联订单</button><button type="button" class="erp-btn erp-btn-secondary" @click="jump('registration')">编辑工单</button><button type="button" class="erp-btn erp-btn-secondary" @click="jump('diagnosis')">责任与费用</button><button type="button" class="erp-btn erp-btn-secondary" @click="jump('conversation')">会话记录</button><button v-if="canOperate" type="button" class="erp-btn erp-btn-secondary" :disabled="edit.processing" @click="resolve">{{['resolved','closed'].includes(ticket.status)?'重新打开':'标记已解决'}}</button></div><template v-if="compact"><div class="compact-facts"><div><small>负责人</small><strong>{{users.find(u=>u.id===ticket.assigned_user_id)?.name??'未分配'}}</strong></div><div><small>处理状态</small><strong>{{label(ticket.status)}}</strong></div><div><small>问题分类（最新归因）</small><strong>{{diagnoses.length?label(diagnoses[0].category):'待归因'}}</strong></div><div><small>优先级</small><strong>{{label(ticket.priority)}}</strong></div></div>
<div class="order-summary"><div class="summary-head"><strong>关联订单 ({{orders.length}})</strong><button type="button" class="erp-btn erp-btn-secondary" @click="jump('orders')">{{orders.length?'查看 / 关联':'＋ 关联订单'}}</button></div><div v-for="o in orders" :key="o.id" class="summary-row"><button type="button" class="ticket-order-link" @click="showOrder(o)">{{o.number}}</button><Link :href="'/orders/'+o.id">订单详情 ↗</Link><small>{{label(o.role)}} · {{o.warehouse??'—'}} · {{o.carrier??'—'}}</small><small>物流单号：{{o.tracking??'暂无'}}</small><small>SKU：{{o.items.map(i=>i.sku+' × '+i.quantity).join('、')||'—'}}</small></div><p v-if="!orders.length">尚未关联 ERP 订单</p></div>
</template>
<div class="columns">
<section>
<article v-show="shown('registration')" :id="anchor('registration')" class="erp-form-card"><h2 class="erp-form-card-title">01 售后登记</h2><form v-if="canOperate" class="fields" @submit.prevent="saveEdit"><label class="wide">主题<input v-model="edit.subject" class="erp-input" required maxlength="255"/></label><label>状态<select v-model="edit.status" aria-label="状态" class="erp-select"><option v-for="s in statuses" :key="s" :value="s">{{label(s)}}</option></select></label><label>优先级<select v-model="edit.priority" class="erp-select"><option v-for="p in priorities" :key="p" :value="p">{{label(p)}}</option></select></label><label>负责人<select v-model="edit.assigned_user_id" class="erp-select"><option value="">未分配</option><option v-for="u in users" :key="u.id" :value="u.id">{{u.name}}</option></select></label><label class="wide">反馈描述<textarea v-model="edit.description" class="erp-textarea" rows="4" maxlength="10000"/></label><p v-for="(e,k) in edit.errors" :key="k" class="erp-field-error wide">{{e}}</p><div class="wide"><button class="erp-btn erp-btn-primary" :disabled="edit.processing">保存工单</button></div></form><div v-else><p>{{label(ticket.status)}} · {{label(ticket.priority)}}</p><p class="pre">{{ticket.description}}</p></div></article>
<article v-show="shown('diagnosis')" :id="anchor('diagnosis')" class="erp-form-card"><h2 class="erp-form-card-title">02 原因与责任</h2><p>客户反馈与确认责任分开；历史记录保留，不自动发起赔偿。</p>
<form v-if="canOperate" class="fields" @submit.prevent="saveDiagnosis"><label>问题分类<select v-model="diagnosis.category" class="erp-select"><option v-for="c in categories" :key="c" :value="c">{{label(c)}}</option></select></label><label>关联 SKU<select v-model="diagnosis.order_item_id" class="erp-select"><option value="">整单 / 未定位商品</option><option v-for="i in items" :key="i.id" :value="i.id">{{i.order}} · {{i.sku}}</option></select></label><label class="wide">故障现象<input v-model="diagnosis.symptom" required maxlength="255" class="erp-input"/></label><label>根因<input v-model="diagnosis.root_cause" maxlength="255" class="erp-input" :required="diagnosis.responsibility!=='unconfirmed'"/></label><label>责任方<select v-model="diagnosis.responsibility" class="erp-select"><option v-for="r in responsibilities" :key="r" :value="r">{{label(r)}}</option></select></label><label v-if="diagnosis.responsibility==='factory'&&['charging','function','structure','appearance','packaging'].includes(diagnosis.category)&&diagnosis.order_item_id">本次新增核实故障件数（同一原始商品行累计）<input v-model="diagnosis.verified_defective_units" type="number" min="0" class="erp-input" placeholder="未知请留空"/></label><label class="wide">证据编号或说明<textarea v-model="diagnosis.evidence_reference" class="erp-textarea" maxlength="4000" :required="diagnosis.responsibility!=='unconfirmed'"/></label><p v-for="(e,k) in diagnosis.errors" :key="k" class="erp-field-error wide">{{e}}</p><div class="wide"><button class="erp-btn erp-btn-primary" :disabled="diagnosis.processing">登记归因记录</button></div></form>
<div v-for="d in diagnoses" :key="d.id" class="record"><strong>{{label(d.category)}} · {{label(d.responsibility)}} · {{itemLabel(d.order_item_id)}}</strong><p>{{d.symptom}}</p><p v-if="d.verified_defective_units!=null">已核实故障件数：{{d.verified_defective_units}}</p><p>根因：{{d.root_cause||'待确认'}}</p><p class="pre">证据：{{d.evidence_reference||'未登记'}}</p><small>{{d.created_at}}</small></div><p v-if="!diagnoses.length">暂无归因记录</p>
</article>
<div v-if="simpleOperationsEnabled && factoryOpened" v-show="shown('diagnosis')"><TicketFactoryCasePanel ref="factory" :key="ticket.id" :ticket-id="ticket.id" :diagnoses="diagnoses" :can-operate="canOperate"/><Link v-if="canRegisterLostParcel" :href="'/ticket-os/lost-parcels?ticket_id='+ticket.id" class="erp-btn erp-btn-secondary">打开物流丢件登记</Link></div>
<div v-if="mailTimeline" v-show="shown('conversation')" :id="anchor('conversation')" class="ticket-mail-panel">
<TicketMailTimeline :timeline="mailTimeline" :notes="notes" :ticket-status="ticket.status"/>
</div>
<article v-show="shown('conversation')" :id="mailTimeline ? undefined : anchor('conversation')" class="erp-form-card internal-notes"><h2 class="erp-form-card-title">内部备注</h2><form v-if="canOperate" @submit.prevent="saveNote"><textarea v-model="note.body" class="erp-textarea" required maxlength="4000" rows="3" placeholder="仅限 ERP 内部处理记录"/><p v-if="note.errors.body" class="erp-field-error">{{note.errors.body}}</p><button class="erp-btn erp-btn-secondary" :disabled="note.processing">添加备注</button></form><template v-if="!mailTimeline"><div v-for="n in notes" :key="n.id" class="record"><p class="pre">{{n.body}}</p><small>员工 #{{n.recorded_by}} · {{n.created_at}}</small></div></template></article>
</section>
<aside>
<article v-show="shown('orders')" :id="anchor('orders')" class="erp-form-card"><h2 class="erp-form-card-title">关联订单 ({{orders.length}})</h2><form v-if="canOperate" @submit.prevent="saveOrder"><label>搜索并选择订单</label><TicketOrderPicker v-model="link.order_id" include-children :disabled="link.processing"/><p>无客户档案时仅关联同一原始订单及其履约子单。</p><p v-for="(e,k) in link.errors" :key="k" class="erp-field-error">{{e}}</p><button class="erp-btn erp-btn-secondary" :disabled="link.processing||!link.order_id">绑定订单</button></form><div v-for="o in orders" :key="o.id" class="record"><strong><button type="button" class="ticket-order-link" @click="showOrder(o)">{{o.number}}</button> · {{label(o.role)}}</strong><p>{{o.warehouse??'—'}} · {{o.carrier??'—'}}</p><p>{{o.tracking??'暂无物流单号'}}</p><p v-if="o.origin_id">原履约 ID：{{o.origin_id}}</p><div v-for="i in o.items" :key="i.id">{{i.sku}} × {{i.quantity}} · {{i.name}}</div></div></article>


</aside>
</div><OrderQuickView v-if="quickOrder" v-bind="quickOrder" @close="quickOrder=undefined"/></div>
</template>
<style scoped>.ticket-order-link{background:none;border:0;padding:0;color:#6651a4;font:inherit;font-weight:600;text-align:left;cursor:pointer;overflow-wrap:anywhere}.ticket-order-link:hover{text-decoration:underline}.ticket-order-link:focus-visible{outline:2px solid #7861bd;outline-offset:2px}.columns{display:grid;grid-template-columns:minmax(0,2fr) minmax(270px,1fr);gap:12px}.columns article{margin-bottom:12px}.fields{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}.fields label,aside label{display:grid;gap:5px}.wide{grid-column:1/-1}.record{border-top:1px solid #dfe5e7;margin-top:12px;padding-top:12px;overflow-wrap:anywhere}.record p{margin:4px 0}.pre{white-space:pre-wrap;overflow-wrap:anywhere}@media(max-width:850px){.columns,.fields{grid-template-columns:1fr}}.detail-nav,.detail-badges{display:flex;flex-wrap:wrap;gap:6px;margin:8px 0}.detail-badges span{font-size:12px;padding:3px 8px;border:1px solid #dfe5e7;border-radius:4px}.compact .fields{grid-template-columns:repeat(2,minmax(0,1fr))}.compact .columns>section,.compact .columns>aside{display:contents}.compact .columns{display:flex;flex-direction:column;gap:4px}.compact [id$="-registration"]{order:1}.compact [id$="-orders"]{order:2}.compact [id$="-diagnosis"]{order:3}.compact .claim-panel{order:4}.compact .ticket-mail-panel{order:5}.compact .internal-notes{order:6}.compact .erp-form-title{font-size:18px}.compact .erp-form-header-row{flex-wrap:wrap}.compact .columns article{margin-bottom:8px}.ticket-detail-shell{min-width:0}.ticket-detail-shell article,.ticket-mail-panel{scroll-margin-top:16px}.compact-facts{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:7px;margin:10px 0}.compact-facts>div,.order-summary{border:1px solid #dfe5e7;padding:9px;border-radius:6px}.compact-facts>div{display:grid;gap:4px}.compact-facts small,.summary-row small{color:#667980;font-size:12px}.summary-head{display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap}.order-summary{margin:8px 0}.order-summary p{margin:5px 0;color:#667980;font-size:12px}.summary-row{display:grid;gap:3px;padding:7px 0;border-top:1px solid #dfe5e7;margin-top:5px}.compact .detail-nav .erp-btn,.compact .summary-head .erp-btn{padding:5px 9px;min-height:28px;font-size:12px}@media(max-width:600px){.compact .fields{grid-template-columns:1fr}}</style>
