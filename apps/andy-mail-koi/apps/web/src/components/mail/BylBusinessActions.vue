<script setup lang="ts">
import { ref, watch, onMounted } from 'vue'
import type { EmailDetail } from '~/types/mail'
const props=defineProps<{source:EmailDetail,disabled?:boolean}>()
const emit=defineEmits<{changed:[]}>()
type Order={id:number,number:string,customer?:string,status?:string,openTickets?:number}
type Ticket={id:number,number?:string,subject?:string,status?:string}
const candidates=ref<Order[]>([]), result=ref<Order[]>([]), linked=ref<Order[]>([]), tickets=ref<Ticket[]>([]), ticketResults=ref<Ticket[]>([])
const selected=ref<number[]>([]), query=ref(''), ticketQuery=ref(''), revision=ref(0), notice=ref(''), busy=ref(false), open=ref(true), valid=ref(false)
const create=ref(false), allowExisting=ref(false), noOrder=ref(false), createOrder=ref<number|null>(null), subject=ref(props.source.subject?.slice(0,120)||'客服咨询'), issue=ref('logistics'), priority=ref('normal'), note=ref('')
let epoch=0
async function call<T>(object:'orders'|'tickets',body:Record<string,unknown>) {
  return $fetch<T>('/api/emails/'+props.source.id+'/byl-'+object,{method:'POST',body})
}
async function refresh() {
  const token=epoch
  try {
    const [a,b,c]=await Promise.all([
      call<{orders:Order[],revision:number}>('orders',{op:'list'}),
      call<{orders:Order[]}>('orders',{op:'recommend'}),
      call<{tickets:Ticket[],revision:number,boundOrders?:Order[],manualCreateEnabled:boolean}>('tickets',{op:'list'}),
    ])
    if(token!==epoch)return
    linked.value=a.orders; candidates.value=b.orders; tickets.value=c.tickets; revision.value=c.revision
    valid.value=c.manualCreateEnabled; linked.value=linked.value.map(x=>({...x,...c.boundOrders?.find(y=>y.id===x.id)}))
    if(linked.value.length===1)createOrder.value=linked.value[0]!.id
    notice.value=''
  }catch{if(token===epoch){valid.value=false;notice.value='订单或工单权限/服务不可用，请重新打开核对。'}}
}
watch(()=>props.source.id,()=>{++epoch;open.value=true;create.value=false;valid.value=false;selected.value=[];query.value='';ticketQuery.value='';result.value=[];ticketResults.value=[];candidates.value=[];linked.value=[];tickets.value=[];notice.value='';subject.value=props.source.subject?.slice(0,120)||'客服咨询';createOrder.value=null;noOrder.value=false;allowExisting.value=false;note.value='';void refresh()})
onMounted(()=>void refresh())
async function show(){open.value=!open.value;if(open.value)await refresh()}
async function search(){
  if(!query.value.trim())return
  const token=epoch
  try{const x=await call<{orders:Order[]}>('orders',{op:'search',query:query.value.trim()});if(token===epoch)result.value=x.orders}
  catch{if(token===epoch)notice.value='搜索失败，请重新核对权限。'}
}
async function searchTicket(){
  if(!ticketQuery.value.trim())return
  const token=epoch
  try{const x=await call<{tickets:Ticket[]}>('tickets',{op:'search',query:ticketQuery.value.trim()});if(token===epoch)ticketResults.value=x.tickets}
  catch{if(token===epoch)notice.value='工单搜索失败。'}
}
async function mutate(object:'orders'|'tickets',body:Record<string,unknown>){
  if(busy.value||props.disabled)return
  const token=epoch;busy.value=true
  try{
    await call(object,{...body,revision:revision.value})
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
      <div class="font-medium">推荐订单（仅候选，勾选后确认）</div>
      <label v-for="order in candidates" :key="order.id" class="flex items-center gap-2"><input v-model="selected" type="checkbox" :value="order.id"> #{{order.number}} · {{order.customer}}</label>
      <p v-if="!candidates.length" class="text-muted-foreground">暂无满足双条件的推荐，请手动查找。</p>
      <form class="flex flex-wrap gap-2" @submit.prevent="search"><input v-model="query" class="min-w-0 flex-1 rounded-md border border-border bg-background p-2" placeholder="订单号、邮箱、物流单号"><button class="rounded-md border border-border px-3" type="submit">手动搜索</button></form>
      <label v-for="order in result" :key="order.id" class="flex items-center gap-2"><input v-model="selected" type="checkbox" :value="order.id"> #{{order.number}} · {{order.customer}}</label>
      <button class="justify-self-start rounded-md bg-blue-600 px-3 py-2 text-white disabled:opacity-40" :disabled="!selected.length||busy||disabled" @click="mutate('orders',{op:'add',ids:selected})">确认关联所选订单</button>
      <div v-for="order in linked" :key="order.id" class="flex items-center justify-between gap-2"><span>已关联 #{{order.number}}</span><button class="text-red-600" :disabled="busy||disabled" @click="mutate('orders',{op:'remove',ids:[order.id]})">解除</button></div>
      <div class="border-t border-border pt-3 font-medium">客服工单</div>
      <div v-for="ticket in tickets" :key="ticket.id" class="flex items-center justify-between gap-2"><span>已关联 #{{String(ticket.number||ticket.id).replace(/^#/,'')}} · {{ticket.subject}}</span><button class="text-red-600" :disabled="busy||disabled" @click="mutate('tickets',{op:'remove',ids:[ticket.id]})">解除</button></div>
      <form class="flex flex-wrap gap-2" @submit.prevent="searchTicket"><input v-model="ticketQuery" class="min-w-0 flex-1 rounded-md border border-border bg-background p-2" placeholder="工单号或订单号"><button class="rounded-md border border-border px-3" type="submit">搜索已有工单</button></form>
      <button v-for="ticket in ticketResults" :key="ticket.id" class="text-left text-blue-600 hover:underline" :disabled="busy||disabled" @click="mutate('tickets',{op:'add',ids:[ticket.id]})">关联 #{{String(ticket.number||ticket.id).replace(/^#/,'')}} · {{ticket.subject}}</button>
      <button v-if="valid&&!tickets.length" class="justify-self-start rounded-md border border-border px-3 py-2" @click="create=!create">新建工单</button>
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
