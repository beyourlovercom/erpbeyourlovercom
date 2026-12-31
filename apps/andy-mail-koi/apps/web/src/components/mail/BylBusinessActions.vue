<script setup lang="ts">
import { ref, watch, onMounted } from 'vue'
import type { EmailDetail } from '~/types/mail'
const props=defineProps<{source:EmailDetail,disabled?:boolean}>()
const emit=defineEmits<{changed:[]}>()
type Order={id:number,number:string,customer?:string,status?:string,openTickets?:number,match?:'exact_order_and_sender'|'exact_order_number'|'exact_sender_email'}
type State='loading'|'ready'|'unavailable'|'denied'
type Ticket={id:number,number?:string,subject?:string,status?:string}
const candidates=ref<Order[]>([]), result=ref<Order[]>([]), linked=ref<Order[]>([]), tickets=ref<Ticket[]>([]), ticketResults=ref<Ticket[]>([])
const selected=ref<number[]>([]), query=ref(''), ticketQuery=ref(''), orderRevision=ref<number|null>(null), ticketRevision=ref<number|null>(null), notice=ref(''), busy=ref(false), open=ref(true), valid=ref(false), canOrderLink=ref(false), canTicketLink=ref(false)
const orderState=ref<State>('loading'), recommendState=ref<State>('loading'), ticketState=ref<State>('loading'), refreshing=ref(false), searchPending=ref(false), ticketSearchPending=ref(false)
const searched=ref(false), searchNotice=ref(''), ticketSearchNotice=ref('')
type Overview={orders:{state:State,items?:Order[],revision?:number,canLink?:boolean},recommend:{state:State,items?:Order[]},tickets:{state:State,items?:Ticket[],revision?:number,boundOrders?:Order[],manualCreateEnabled?:boolean,manualLinksEnabled?:boolean}}
function matchLabel(match:Order['match']){return match==='exact_order_and_sender'?'两者命中':match==='exact_order_number'?'标题订单号':match==='exact_sender_email'?'发件人邮箱':''}
const create=ref(false), allowExisting=ref(false), noOrder=ref(false), createOrder=ref<number|null>(null), subject=ref(props.source.subject?.slice(0,120)||'客服咨询'), issue=ref('logistics'), priority=ref('normal'), note=ref('')
let epoch=0,refreshRun=0,searchRun=0,ticketSearchRun=0
async function call<T>(object:'orders'|'tickets',body:Record<string,unknown>) {
  return $fetch<T>('/api/emails/'+props.source.id+'/byl-'+object,{method:'POST',body})
}
async function refresh(initial=false) {
  const token=epoch,run=++refreshRun
  refreshing.value=true
  try {
    const x:Overview=initial&&props.source.bylBusinessOverview ? props.source.bylBusinessOverview : await $fetch<Overview>('/api/emails/'+props.source.id+'/byl-business-overview')
    if(token!==epoch||run!==refreshRun)return
    orderState.value=x.orders.state;recommendState.value=x.recommend.state;ticketState.value=x.tickets.state
    linked.value=x.orders.state==='ready'?x.orders.items??[]:[]
    candidates.value=x.recommend.state==='ready'?x.recommend.items??[]:[]
    tickets.value=x.tickets.state==='ready'?x.tickets.items??[]:[]
    orderRevision.value=x.orders.state==='ready'&&typeof x.orders.revision==='number'?x.orders.revision:null
    ticketRevision.value=x.tickets.state==='ready'&&typeof x.tickets.revision==='number'?x.tickets.revision:null
    canOrderLink.value=x.orders.state==='ready'&&x.orders.canLink===true&&orderRevision.value!==null
    canTicketLink.value=x.tickets.state==='ready'&&x.tickets.manualLinksEnabled===true&&ticketRevision.value!==null
    valid.value=x.tickets.state==='ready'&&x.tickets.manualCreateEnabled===true&&ticketRevision.value!==null
    linked.value=linked.value.map(o=>({...o,...x.tickets.boundOrders?.find(y=>y.id===o.id)}))
    if(linked.value.length===1)createOrder.value=linked.value[0]!.id
    notice.value=''
  }catch{if(token===epoch&&run===refreshRun){
    orderState.value='unavailable';recommendState.value='unavailable';ticketState.value='unavailable'
    linked.value=[];candidates.value=[];tickets.value=[];canOrderLink.value=false;canTicketLink.value=false;valid.value=false;orderRevision.value=null;ticketRevision.value=null
    notice.value='暂时无法核对邮件原件，请重试。'
  }}finally{if(token===epoch&&run===refreshRun)refreshing.value=false}
}
watch(()=>props.source.id,()=>{++epoch;open.value=true;create.value=false;valid.value=false;canOrderLink.value=false;canTicketLink.value=false;orderRevision.value=null;ticketRevision.value=null;orderState.value='loading';recommendState.value='loading';ticketState.value='loading';selected.value=[];query.value='';ticketQuery.value='';result.value=[];ticketResults.value=[];candidates.value=[];linked.value=[];tickets.value=[];notice.value='';searchNotice.value='';ticketSearchNotice.value='';searchPending.value=false;ticketSearchPending.value=false;searched.value=false;subject.value=props.source.subject?.slice(0,120)||'客服咨询';createOrder.value=null;noOrder.value=false;allowExisting.value=false;note.value='';void refresh(true)})
onMounted(()=>void refresh(true))
async function show(){open.value=!open.value;if(open.value)await refresh()}
async function search(){
  if(!query.value.trim())return
  const token=epoch,run=++searchRun
  searchPending.value=true;searchNotice.value='';searched.value=false;result.value=[]
  try{const x=await call<{orders:Order[],revision:number,canLink:boolean}>('orders',{op:'search',query:query.value.trim()});if(token===epoch&&run===searchRun){result.value=x.orders;searched.value=true;orderRevision.value=x.revision;canOrderLink.value=x.canLink===true&&typeof x.revision==='number'}}
  catch{if(token===epoch&&run===searchRun)searchNotice.value='订单搜索暂不可用，请重试。'}
  finally{if(token===epoch&&run===searchRun)searchPending.value=false}
}
async function searchTicket(){
  if(!ticketQuery.value.trim())return
  const token=epoch,run=++ticketSearchRun
  ticketSearchPending.value=true;ticketSearchNotice.value='';ticketResults.value=[]
  try{const x=await call<{tickets:Ticket[],revision:number,manualLinksEnabled:boolean}>('tickets',{op:'search',query:ticketQuery.value.trim()});if(token===epoch&&run===ticketSearchRun){ticketResults.value=x.tickets;ticketRevision.value=x.revision;canTicketLink.value=x.manualLinksEnabled===true&&typeof x.revision==='number'}}
  catch{if(token===epoch&&run===ticketSearchRun)ticketSearchNotice.value='工单搜索暂不可用，请重试。'}
  finally{if(token===epoch&&run===ticketSearchRun)ticketSearchPending.value=false}
}
async function mutate(object:'orders'|'tickets',body:Record<string,unknown>){
  const revision=object==='orders'?orderRevision.value:ticketRevision.value
  if(busy.value||props.disabled||revision===null||!(object==='orders'?canOrderLink.value:body.op==='create_ticket'?valid.value:canTicketLink.value))return
  const token=epoch;busy.value=true
  try{
    await call(object,{...body,revision})
    if(token!==epoch)return
    await refresh();selected.value=[];create.value=false;notice.value='已确认，原件关联已保存。';emit('changed')
  }catch{if(token===epoch){await refresh();notice.value='未确认成功：关联已经变化、权限不足或验证未通过。请核对后再执行，不会自动重试。'}}
  finally{if(token===epoch)busy.value=false}
}
function createTicket(){
  const order=linked.value.find(x=>x.id===createOrder.value)||result.value.find(x=>x.id===createOrder.value)||candidates.value.find(x=>x.id===createOrder.value)
  if(!noOrder.value&&!order){notice.value='请明确选择订单或暂不关联订单。';return}
  return mutate('tickets',{op:'create_ticket',subject:subject.value,issue:issue.value,priority:priority.value,note:note.value,
    allow_existing:allowExisting.value,...(noOrder.value?{without_order:true}:{order_id:order!.id,order_number:order!.number})})
}
</script>
<template>
  <section class="mt-3 rounded-[11px] border border-border/70 bg-[var(--koi-sheet-subtle)] p-3" data-testid="byl-business-actions" :aria-disabled="disabled" :class="disabled?'pointer-events-none opacity-70':''">
    <div class="text-sm font-medium">关联订单 / 工单</div>
    <div v-if="open" class="mt-3 grid gap-3 text-xs">
      <div class="flex items-center justify-between gap-2"><span class="font-medium">推荐订单（最多20条，勾选后确认）</span><button type="button" class="text-blue-600 disabled:opacity-40" :disabled="refreshing||disabled" @click="refresh()">{{refreshing ? '核对中…' : '刷新'}}</button></div>
      <label v-for="order in candidates" :key="order.id" class="flex items-center gap-2"><input v-model="selected" type="checkbox" :value="order.id"> #{{order.number}} · {{order.customer}}<small v-if="order.match" class="text-muted-foreground"> · {{matchLabel(order.match)}}</small></label>
      <p v-if="recommendState==='loading'" role="status" class="text-muted-foreground">正在核对订单号和发件邮箱…</p>
      <p v-else-if="recommendState==='unavailable'" role="alert" class="text-muted-foreground">推荐暂不可用，可手动搜索或刷新。</p>
      <p v-else-if="recommendState==='denied'" class="text-muted-foreground">当前账号无订单查看权限。</p>
      <p v-else-if="!candidates.length" class="text-muted-foreground">暂无匹配的推荐，请手动搜索。</p>
      <form class="flex flex-wrap gap-2" @submit.prevent="search"><input v-model="query" class="min-w-0 flex-1 rounded-md border border-border bg-background p-2" placeholder="订单号、邮箱、物流单号"><button class="rounded-md border border-border px-3" type="submit" :disabled="searchPending||disabled">{{searchPending?'搜索中…':'手动搜索'}}</button></form>
      <label v-for="order in result" :key="order.id" class="flex items-center gap-2"><input v-model="selected" type="checkbox" :value="order.id"> #{{order.number}} · {{order.customer}}</label>
      <p v-if="searchNotice" role="alert" class="text-muted-foreground">{{searchNotice}}</p>
      <p v-else-if="searched&&!result.length" class="text-muted-foreground">未找到匹配订单。</p>
      <button class="justify-self-start rounded-md bg-blue-600 px-3 py-2 text-white disabled:opacity-40" :disabled="!selected.length||busy||disabled||!canOrderLink" @click="mutate('orders',{op:'add',ids:selected})">确认关联所选订单</button>
      <p v-if="orderState==='unavailable'" role="alert" class="text-muted-foreground">已关联订单暂不可用，仍可手动搜索。</p>
      <div v-for="order in linked" :key="order.id" class="flex items-center justify-between gap-2"><span>已关联 #{{order.number}}</span><button class="text-red-600" :disabled="!canOrderLink||busy||disabled" @click="mutate('orders',{op:'remove',ids:[order.id]})">解除</button></div>
      <div class="border-t border-border pt-3 font-medium">客服工单</div>
      <p v-if="ticketState==='loading'" role="status" class="text-muted-foreground">正在核对工单…</p>
      <p v-else-if="ticketState==='unavailable'" role="alert" class="text-muted-foreground">工单暂不可用，请刷新后核对新建权限。</p>
      <div v-for="ticket in tickets" :key="ticket.id" class="flex items-center justify-between gap-2"><span>已关联 #{{String(ticket.number||ticket.id).replace(/^#/,'')}} · {{ticket.subject}}</span><button class="text-red-600" :disabled="!canTicketLink||busy||disabled" @click="mutate('tickets',{op:'remove',ids:[ticket.id]})">解除</button></div>
      <form class="flex flex-wrap gap-2" @submit.prevent="searchTicket"><input v-model="ticketQuery" class="min-w-0 flex-1 rounded-md border border-border bg-background p-2" placeholder="工单号或订单号"><button class="rounded-md border border-border px-3" type="submit" :disabled="ticketSearchPending||disabled">{{ticketSearchPending?'搜索中…':'搜索已有工单'}}</button></form>
      <p v-if="ticketSearchNotice" role="alert" class="text-muted-foreground">{{ticketSearchNotice}}</p>
      <button v-for="ticket in ticketResults" :key="ticket.id" class="text-left text-blue-600 hover:underline" :disabled="!canTicketLink||busy||disabled" @click="mutate('tickets',{op:'add',ids:[ticket.id]})">关联 #{{String(ticket.number||ticket.id).replace(/^#/,'')}} · {{ticket.subject}}</button>
      <button v-if="valid&&!tickets.length" class="justify-self-start rounded-md border border-border px-3 py-2" :disabled="busy||disabled" @click="create=!create">新建工单</button>
      <form v-if="create&&valid" class="grid gap-2" @submit.prevent="createTicket">
        <label>关联订单<select v-model="createOrder" :disabled="noOrder" class="ml-2 max-w-full rounded-md border border-border bg-background p-1"><option :value="null">请选择</option><option v-for="order in [...new Map([...linked,...candidates,...result].map(o=>[o.id,o])).values()]" :value="order.id" :key="order.id">#{{order.number}} {{order.openTickets? '已有未结工单 '+order.openTickets:''}}</option></select></label>
        <label><input v-model="noOrder" type="checkbox" :disabled="!!linked.length"> 暂不关联订单</label>
        <input v-model="subject" required maxlength="120" class="rounded-md border border-border bg-background p-2" placeholder="工单标题">
        <label>问题<select v-model="issue" class="ml-2 max-w-full rounded-md border border-border bg-background p-1"><option value="logistics">物流异常</option><option value="lost">物流丢件</option><option value="product_quality">产品质量</option><option value="return_refund">退货 / 退款</option><option value="other">其他</option></select></label>
        <label>优先级<select v-model="priority" class="ml-2 max-w-full rounded-md border border-border bg-background p-1"><option value="normal">普通</option><option value="high">高</option></select></label>
        <textarea v-model="note" maxlength="4000" class="rounded-md border border-border bg-background p-2" placeholder="备注"/>
        <label><input v-model="allowExisting" type="checkbox"> 已核对该订单已有未结工单，仍确认这是新问题</label>
        <button class="justify-self-start rounded-md bg-blue-600 px-3 py-2 text-white disabled:opacity-40" type="submit" :disabled="busy||disabled">确认创建工单</button>
      </form>
      <p v-if="notice" class="text-muted-foreground">{{notice}}</p>
    </div>
  </section>
</template>
