<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { Link } from '@inertiajs/vue3'
import { safeTicketUrl } from './supportMailAssociation'
import { label as ticketStatusLabel } from '../../../Customers/Support/ticketWorkbenchLabels'
import type { MailTicketAssociation,MailTicketLink } from './exmailWorkspaceTypes'

type Ticket = { id:number;number:string;subject?:string;status?:string;orderNumber?:string;url?:string }
type Order = { id:number;number:string;status:string;openTickets:number }
type Mode = 'new'|'old'
type Op = 'list'|'search_orders'|'create_ticket'|'search'|'add'|'remove'|'replace'
const props=defineProps<{messageId:string;subject:string;sender?:string;date?:string;initialSnapshot?:MailTicketAssociation|null}>()
const emit=defineEmits<{(event:'busy',value:boolean):void;(event:'changed'):void;(event:'close'):void;(event:'association',value:MailTicketAssociation|null):void;(event:'view',value:MailTicketLink):void}>()
const mode=ref<Mode>('new'),busy=ref(false),ready=ref(false),canManage=ref(false),canCreate=ref(false),restricted=ref(false),notice=ref('')
const links=ref<Ticket[]>([]),orders=ref<Order[]>([]),tickets=ref<Ticket[]>([])
const selectedOrder=ref<Order>(),selectedTicket=ref<Ticket>(),revision=ref(0),rebind=ref(false)
const withoutOrder=ref(false), existingOrderCount=ref(0)
const query=ref(''),oldQuery=ref(''),subject=ref(''),issue=ref(''),priority=ref('normal'),note=ref('')
let generation=0,controller:AbortController|null=null
const issueTypes=[['return_refund','退货 / 退款'],['product_quality','产品质量'],['lost','物流丢件'],['logistics','物流异常'],['other','其他']]
const linked=computed(()=>links.value.length>0 && !rebind.value)
const validNew=computed(()=>canCreate.value && (!!selectedOrder.value || withoutOrder.value) && !!subject.value.trim() && !!issue.value)
const validOld=computed(()=>canManage.value && !!selectedTicket.value)
const extractedOrder=(value:string)=>value.match(/#([A-Za-z0-9-]{3,100})/)?.[1]??''
function reset(){
 generation++;controller?.abort();controller=null
 busy.value=false;emit('busy',false);ready.value=false;canManage.value=false;canCreate.value=false;restricted.value=false;notice.value=''
 links.value=[];orders.value=[];tickets.value=[];selectedOrder.value=undefined;selectedTicket.value=undefined;revision.value=0;rebind.value=false
 query.value=extractedOrder(props.subject);oldQuery.value=query.value;subject.value=props.subject.slice(0,120)
 issue.value='';priority.value='normal';note.value='';mode.value='new';withoutOrder.value=false;existingOrderCount.value=0
}
function ticketRows(value:unknown):Ticket[]{
 return Array.isArray(value)?value.filter((x):x is Ticket=>x && Number.isSafeInteger(x.id) && x.id>0 && typeof x.number==='string'):[]
}
function orderRows(value:unknown):Order[]{
 return Array.isArray(value)?value.filter((x):x is Order=>x && Number.isSafeInteger(x.id) && x.id>0 && typeof x.number==='string' && Number.isSafeInteger(x.openTickets)):[]
}
async function request(op:Op,extra:Record<string,unknown>={}){
 const stamp=generation,mid=props.messageId,before=revision.value
 if(busy.value || !/^[a-f0-9]{32}$/.test(mid))return
 const writing=['create_ticket','add','remove','replace'].includes(op)
 const signal=writing?undefined:(controller=new AbortController()).signal
 busy.value=true;emit('busy',true);notice.value=''
 try {
  const res=await fetch('/exmail/support-triage/'+encodeURIComponent(mid)+'/tickets',{
   method:'POST',credentials:'same-origin',signal,headers:{'Content-Type':'application/json','Accept':'application/json',
    'X-CSRF-TOKEN':document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content??''},
   body:JSON.stringify({op,revision:before,...extra})
  })
  if(stamp!==generation||mid!==props.messageId)return
  if(!res.ok){
   if(res.status===409){emit('association',null);selectedOrder.value=undefined;selectedTicket.value=undefined;orders.value=[];tickets.value=[];ready.value=false;notice.value='关联状态已变化。请刷新工单状态后再操作，不要重复提交。';return}
   throw new Error(res.status===403?'当前账号没有工单操作权限。':res.status===404 && op==='list'?'此邮件尚未进入 Support 工单关联记录（可能是较早的历史邮件）。暂不能关联；不会自动创建工单。':res.status===404?'所选订单或工单已不可用，请重新搜索。':'操作未完成，请刷新核实。')
  }
  const data=await res.json()
  if(stamp!==generation||mid!==props.messageId)return
  if(!Number.isSafeInteger(data.revision))throw new Error('关联状态无效，请刷新核实。')
  if(op==='search_orders'||op==='search'){
   if(before!==data.revision){ready.value=false;orders.value=[];tickets.value=[];notice.value='关联状态已变化，请刷新后再操作。';return}
   if(op==='search_orders'){orders.value=orderRows(data.orders);selectedOrder.value=undefined;if(!orders.value.length)notice.value='没有匹配订单，请尝试部分订单号。'}
   else{tickets.value=ticketRows(data.tickets);selectedTicket.value=undefined;if(!tickets.value.length)notice.value='未找到匹配工单。'}
   return
  }
  if(!Array.isArray(data.tickets))throw new Error('工单状态无效，请刷新核实。')
  applySnapshot(data)
  emit('association',data as MailTicketAssociation)
  if(writing){notice.value=op==='create_ticket'?'已新建并关联工单。':op==='remove'?'已解除关联。':op==='replace'?'已改绑。':'已确认关联。';emit('changed')}
 }catch(e){
  if(stamp!==generation || (e instanceof DOMException && e.name==='AbortError'))return
  if(writing){emit('association',null);ready.value=false;notice.value='未能确认操作结果，请刷新工单状态后核实，勿重复提交。'}
  else notice.value=e instanceof Error?e.message:'操作未完成，请重试。'
 }finally{if(stamp===generation){busy.value=false;emit('busy',false)}}
}
function applySnapshot(data:MailTicketAssociation){
 revision.value=data.revision;links.value=ticketRows(data.tickets);restricted.value=data.restricted===true
 canManage.value=data.manualLinksEnabled===true&&!restricted.value;canCreate.value=data.manualCreateEnabled===true&&!restricted.value
 ready.value=true;rebind.value=false;selectedOrder.value=undefined;selectedTicket.value=undefined;orders.value=orderRows(data.boundOrders);tickets.value=[];existingOrderCount.value=orders.value.length;withoutOrder.value=false
 if(canCreate.value&&!links.value.length&&orders.value.length===1){selectedOrder.value=orders.value[0];query.value=selectedOrder.value.number}
 if(!canCreate.value)mode.value='old'
}
watch(()=>props.messageId,()=>{reset();if(props.initialSnapshot){applySnapshot(props.initialSnapshot)}else{void request('list')}},{immediate:true})
onBeforeUnmount(reset)
function switchMode(value:Mode){
 if(busy.value || (value==='new' && !canCreate.value))return
 mode.value=value;selectedOrder.value=undefined;selectedTicket.value=undefined;notice.value=''
 if(value==='old' && query.value.trim())oldQuery.value=query.value
}
function submit(){
 if(!ready.value || busy.value)return
 if(mode.value==='new' && validNew.value && !links.value.length){
  const order=selectedOrder.value
  void request('create_ticket',{...(order ? {order_id:order.id,order_number:order.number} : {without_order:true}),subject:subject.value.trim(),issue:issue.value,priority:priority.value,note:note.value.trim(),allow_existing:!!order?.openTickets})
 }else if(mode.value==='old' && validOld.value && selectedTicket.value?.orderNumber){
  void request(rebind.value?'replace':'add',{ids:[selectedTicket.value.id],query:selectedTicket.value.orderNumber})
 }
}
function remove(row:Ticket){
 if(canManage.value && window.confirm('撤回这封邮件与 '+row.number+' 的关联？工单与邮件均保留。'))void request('remove',{ids:[row.id]})
}
function startRebind(){if(links.value.length===1&&canManage.value){rebind.value=true;switchMode('old')}}
async function searchOrder(){if(ready.value&&canCreate.value&&query.value.trim())await request('search_orders',{query:query.value.trim()})}
async function searchTicket(){if(ready.value&&canManage.value&&oldQuery.value.trim())await request('search',{query:oldQuery.value.trim()})}
</script>
<template>
<section class="ticket-flow" aria-label="转工单">
 <div class="ticket-source"><div><strong>当前邮件 · {{props.subject || '（无主题）'}}</strong><small>{{props.sender}}<template v-if="props.date"> · {{props.date}}</template></small></div><span class="ticket-pill">邮件原文保留</span></div>
 <p v-if="notice" role="status" :class="['ticket-message',{'ticket-alert':ready}]">{{notice}}</p>
 <p v-if="busy && !ready" role="status">正在读取工单关联…</p>
 <div v-if="!ready && !busy"><button type="button" @click="request('list')">刷新工单状态</button></div>
 <template v-if="ready">
  <div v-if="restricted && !links.length" class="ticket-alert" role="status">本邮件已关联工单，但当前账号没有完整工单访问权限。</div>
  <div v-else-if="linked" class="ticket-alert" aria-label="当前已关联工单">
   <div v-for="row in links" :key="row.id" class="ticket-result chosen"><div><Link v-if="safeTicketUrl(row.url)" :href="safeTicketUrl(row.url)||''">{{row.number}} · {{row.subject}}</Link><strong v-else>{{row.number}} · {{row.subject}}</strong><small>当前邮件已关联 · {{row.status?ticketStatusLabel(row.status):''}}</small></div><button v-if="canManage" type="button" :disabled="busy" @click="remove(row)">撤回关联</button></div>
   <div class="ticket-view-primary"><button v-for="row in links" :key="'view-'+row.id" class="primary" type="button" :disabled="busy" @click="emit('view',row)">{{links.length===1?'查看工单':'查看工单 '+row.number}}</button></div>
   <p v-if="restricted" role="status">另有工单当前账号无权查看，不显示其内容。</p>
   <p class="ticket-mute">原工单及邮件保留。需要改绑时请人工选择。</p>
   <button v-if="canManage && links.length===1" type="button" :disabled="busy" @click="startRebind">改绑工单</button><button type="button" :disabled="busy" @click="emit('close')">关闭</button>
  </div>
  <template v-else>
   <div class="ticket-choices" role="tablist" aria-label="工单操作">
    <button type="button" role="tab" :aria-selected="mode==='new'" :class="{'selected':mode==='new'}" :disabled="busy||!canCreate||rebind" @click="switchMode('new')"><strong>＋ 新建工单</strong><small>第一次处理这个订单的新问题</small></button>
    <button type="button" role="tab" :aria-selected="mode==='old'" :class="{'selected':mode==='old'}" :disabled="busy||!canManage" @click="switchMode('old')"><strong>关联已有工单</strong><small>后续补充来信，归入原工单</small></button>
   </div>
   <template v-if="!canManage"><p role="status">当前账号或业务入口未启用工单关联。</p></template>
   <section v-else-if="mode==='new'" role="tabpanel" aria-label="新建工单">
    <div class="ticket-field"><label for="ticket-order-query">关联订单（可选）</label><form class="ticket-search" @submit.prevent="searchOrder"><input id="ticket-order-query" v-model="query" aria-label="搜索订单号" placeholder="邮箱 / 部分订单号 / 物流单号" maxlength="100" :disabled="busy"><button type="submit" :disabled="busy||!query.trim()">搜索</button></form>
     <div v-for="order in orders" :key="order.id" :class="['ticket-result',{'chosen':selectedOrder?.id===order.id}]"><div><strong>{{order.number}}</strong><small>{{ticketStatusLabel(order.status)}} · 官网订单</small></div><button type="button" :disabled="busy" @click="selectedOrder=order;withoutOrder=false">{{selectedOrder?.id===order.id?'已选择 ✓':'选择订单'}}</button></div>
     <p class="ticket-mute">已有关联订单优先使用；多个订单请人工选择。</p><label v-if="!existingOrderCount" class="ticket-optional"><input type="checkbox" v-model="withoutOrder" @change="withoutOrder && (selectedOrder=undefined)" :disabled="busy"> 暂不关联订单，稍后补充</label>
    </div>
    <div v-if="selectedOrder?.openTickets" class="ticket-warning">该订单已有 {{selectedOrder.openTickets}} 个未完结工单。若是同一售后问题，建议 <button type="button" class="link-btn" @click="query=selectedOrder?.number||query;switchMode('old')">关联已有工单</button>；不同问题仍可人工创建。</div>
    <div class="ticket-field"><label for="manual-ticket-subject">工单主题 *</label><input id="manual-ticket-subject" v-model="subject" maxlength="120" :disabled="busy"></div>
    <div class="ticket-grid"><div class="ticket-field"><label for="manual-ticket-issue">问题类型 *</label><select id="manual-ticket-issue" v-model="issue" :disabled="busy"><option value="">请选择</option><option v-for="item in issueTypes" :key="item[0]" :value="item[0]">{{item[1]}}</option></select></div><div class="ticket-field"><label for="manual-ticket-priority">优先级</label><select id="manual-ticket-priority" v-model="priority" :disabled="busy"><option value="normal">普通</option><option value="urgent">紧急</option><option value="low">低</option><option value="high">高</option></select></div></div>
    <div class="ticket-field"><label for="manual-ticket-note">问题描述 / 内部备注</label><textarea id="manual-ticket-note" v-model="note" maxlength="4000" :disabled="busy"></textarea></div>
    <p class="ticket-mute">确认后创建下一顺序编号并关联当前邮件；已选择订单一并关联。邮件不会触发自动建单。</p>
   </section>
   <section v-else role="tabpanel" aria-label="关联已有工单">
    <div class="ticket-field"><label for="ticket-existing-query">搜索已有工单</label><form class="ticket-search" @submit.prevent="searchTicket"><input id="ticket-existing-query" v-model="oldQuery" aria-label="搜索订单编号" placeholder="订单号（支持部分号码）或工单号（如 #101）" maxlength="100" :disabled="busy"><button type="submit" :disabled="busy||!oldQuery.trim()">搜索</button></form><p class="ticket-mute">以订单号匹配工单，人工确认正确目标。</p></div>
    <div v-for="row in tickets" :key="row.id" :class="['ticket-result',{'chosen':selectedTicket?.id===row.id}]"><div><strong>{{row.number}} · {{row.subject}}</strong><small>{{row.orderNumber}} · {{row.status?ticketStatusLabel(row.status):''}}</small></div><button type="button" :disabled="busy||!row.orderNumber" @click="selectedTicket=row">{{selectedTicket?.id===row.id?'已选择 ✓':'选择工单'}}</button></div>
    <p v-if="selectedTicket" class="ticket-alert">确认后仅关联已有工单，不创建新工单。</p>
   </section>
   <footer class="ticket-footer"><small>{{mode==='new'?'仅在点击确认时创建工单':'只关联现有工单，不创建新工单'}}</small><div><button v-if="rebind" type="button" :disabled="busy" @click="request('list')">取消改绑</button><button v-else type="button" :disabled="busy" @click="emit('close')">取消</button><button class="primary" type="button" :disabled="busy || (mode==='new'?!validNew:!validOld)" @click="submit">{{mode==='new'?'确认新建并关联':rebind?'确认改绑':'确认关联已有工单'}}</button></div></footer>
  </template>
 </template>
</section>
</template>
<style scoped>
.ticket-flow{--green:#116354;--ink:#24352f;--muted:#718079;--line:#e1e8e4;--pale:#f5f8f6;color:var(--ink);font-size:13px}.ticket-flow *{box-sizing:border-box}.ticket-source{display:flex;justify-content:space-between;align-items:center;gap:8px;padding:10px 11px;background:var(--pale);border:1px solid var(--line);border-radius:7px;margin-bottom:13px}.ticket-source strong{display:block;font-size:13px;overflow-wrap:anywhere}.ticket-source small,.ticket-mute{color:var(--muted);font-size:12px;overflow-wrap:anywhere}.ticket-pill{border-radius:4px;background:#f1f4f2;color:#60736a;padding:3px 7px;white-space:nowrap;font-size:12px}.ticket-choices,.ticket-grid{display:grid;grid-template-columns:1fr 1fr;gap:8px}.ticket-choices{margin-bottom:14px}.ticket-choices button{text-align:left;display:grid;gap:3px;padding:11px 12px;border:1px solid #cbd8d0;border-radius:7px;background:white}.ticket-choices button strong{font-size:14px}.ticket-choices button small{font-size:12px;color:var(--muted);line-height:1.5}.ticket-choices button.selected{background:#ecf6f0;border-color:#45967e;color:var(--green);outline:1px solid #45967e}.ticket-field{margin-bottom:12px}.ticket-field label{display:block;font-size:12px;font-weight:650;color:#40564a;margin-bottom:5px}.ticket-field input,.ticket-field select,.ticket-field textarea{border:1px solid #d4dfd9;border-radius:6px;min-width:0;width:100%;padding:8px 10px;color:var(--ink);background:white}.ticket-optional{display:flex!important;align-items:center;gap:6px}.ticket-optional input{width:auto!important}.ticket-field textarea{resize:vertical;min-height:62px}.ticket-search{display:flex;gap:7px;align-items:center}.ticket-search input{flex:1;min-width:0}.ticket-search button{white-space:nowrap}.ticket-result{display:flex;align-items:center;justify-content:space-between;gap:10px;border:1px solid var(--line);border-radius:6px;padding:9px 10px;margin-top:7px;overflow-wrap:anywhere}.ticket-result small{display:block;color:var(--muted);font-size:12px;margin-top:3px}.ticket-result button{white-space:nowrap}.ticket-result.chosen{border-color:#8bbda8;background:#f0f7f2}.ticket-warning{margin:8px 0 12px;background:#fff6e7;border:1px solid #ecd9b9;padding:9px 11px;border-radius:6px;color:#7d531a;font-size:12px}.ticket-alert{background:#e8f4ed;border:1px solid #c7ddce;border-radius:6px;padding:10px 11px;color:#164c42;margin-bottom:12px}.ticket-message{margin:7px 0 12px}.ticket-view-primary{display:flex;justify-content:center;flex-wrap:wrap;gap:8px;padding:12px 0 8px}.ticket-view-primary button{min-width:150px}.ticket-footer{position:sticky;bottom:0;background:white;padding:11px 0 0;border-top:1px solid var(--line);display:flex;align-items:center;justify-content:space-between;gap:8px}.ticket-footer small{font-size:11px;color:var(--muted)}.ticket-footer>div{display:flex;gap:7px}.ticket-flow button.primary{color:white;background:var(--green);border:1px solid var(--green);font-weight:600;padding:8px 12px}.ticket-flow button:disabled{opacity:.5;cursor:not-allowed}.ticket-flow .link-btn{border:0;color:var(--green);background:none;padding:0;font-weight:650}.ticket-result a{color:var(--green);font-weight:650}@media(max-width:600px){.ticket-choices button{padding:9px}.ticket-choices button small{font-size:11px}.ticket-footer small{max-width:108px}.ticket-source{align-items:flex-start}.ticket-pill{white-space:normal;max-width:80px}}
</style>
