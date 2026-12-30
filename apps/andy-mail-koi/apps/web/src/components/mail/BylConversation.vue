<script setup lang="ts">
import CopyEmail from "./CopyEmail.vue"
import { computed, ref, watch } from 'vue'
import { ChevronDown, ChevronRight } from 'lucide-vue-next'
import type { EmailDetail, EmailListItem } from '~/types/mail'
import { formatEmailDate } from '~/composables/useMailFormatters'
import { textToHtml } from '~/composables/compose-utils'
import MailBody from './MailBody.vue'
const props=defineProps<{source:EmailDetail}>()
const emit=defineEmits<{open:[email:EmailListItem]}>()
type Receipt={jobId:string,sourceMessageId:string|null,date:string,state:string,subject?:string}
type Result={items:EmailListItem[],memberIds:string[],total:number,next:number|null,complete:boolean,outgoing:Receipt[]}
type CustomerResult={items:EmailListItem[],choices:string[],address:string|null,next:number|null,complete:boolean,outgoing:Receipt[]}
type Timeline={kind:'original',key:string,date:string,item:EmailListItem}|{kind:'receipt',key:string,date:string,receipt:Receipt}
const items=ref<EmailListItem[]>([]),memberIds=ref<string[]>([]),outgoing=ref<Receipt[]>([])
const next=ref<number|null>(null),complete=ref(false),total=ref(0),notice=ref(''),loading=ref(false)
const customerOpen=ref(true),customerChoices=ref<string[]>([]),customerAddress=ref(''),customerRows=ref<EmailListItem[]>([]),customerOutgoing=ref<Receipt[]>([]),customerNext=ref<number|null>(null),customerNotice=ref(''),customerLoading=ref(false)
const opened=ref<Record<string,boolean>>({}),details=ref<Record<string,EmailDetail>>({})
let epoch=0, customerGeneration=0
function mergeRows(a:EmailListItem[],b:EmailListItem[]){return [...new Map([...a,...b].map(x=>[x.id,x])).values()].sort((a,b)=>a.date.localeCompare(b.date)||a.id.localeCompare(b.id))}
function timeline(rows:EmailListItem[],receipts:Receipt[]):Timeline[]{
  return [...rows.map(item=>({kind:'original' as const,key:item.id,date:item.date,item})),...receipts.map(receipt=>({kind:'receipt' as const,key:'receipt:'+receipt.jobId,date:receipt.date,receipt}))].sort((a,b)=>a.date.localeCompare(b.date)||a.key.localeCompare(b.key))
}
const rfcTimeline=computed(()=>timeline(mergeRows(items.value,[props.source]),outgoing.value))
const customerTimeline=computed(()=>{
  const originals=new Set([...memberIds.value,...items.value.map(x=>x.id.split('~')[1]),props.source.id.split('~')[1]])
  const jobs=new Set(outgoing.value.map(x=>x.jobId))
  return timeline(customerRows.value.filter(x=>!originals.has(x.id.split('~')[1])),customerOutgoing.value.filter(x=>!jobs.has(x.jobId)))
})
function body(detail:EmailDetail){return detail.bodyHtml?.trim()||textToHtml(detail.bodyText??'')||'<p>暂无内容。</p>'}
async function ensureDetail(item:EmailListItem) {
  if(details.value[item.id])return
  const token=epoch,source=props.source.id
  try{const r=await $fetch<{email:EmailDetail}>('/api/emails/'+item.id);if(token===epoch&&source===props.source.id&&r.email.id===item.id)details.value[item.id]=r.email}
  catch{if(token===epoch){opened.value[item.id]=false;notice.value='该原件不可用或权限已变化。'}}
}
function toggle(item:EmailListItem){opened.value[item.id]=!opened.value[item.id];if(opened.value[item.id])void ensureDetail(item)}
async function load(page=0){
  const source=props.source.id, token=epoch
  loading.value=true
  try{
    const result=await $fetch<Result>('/api/emails/'+source+'/byl-conversation?page='+page)
    if(token!==epoch||source!==props.source.id)return
    items.value=mergeRows(page?items.value:[],result.items);memberIds.value=result.memberIds??[];outgoing.value=result.outgoing;next.value=result.next;complete.value=result.complete;total.value=result.total;notice.value=''
    if(page===0){const last=items.value.at(-1);if(last&&last.id!==source){opened.value[last.id]=true;void ensureDetail(last)}}
  }catch{if(token===epoch)notice.value='会话暂时无法核实，当前原件不受影响。'}
  finally{if(token===epoch)loading.value=false}
}
async function loadCustomer(page=0, auto=true){
  const token=epoch,source=props.source.id,generation=++customerGeneration
  customerLoading.value=true
  try{
    const req=async(address:string)=>$fetch<CustomerResult>('/api/emails/'+source+'/byl-customer',{query:{page,address:address||undefined}})
    let x=await req(customerAddress.value)
    if(token!==epoch||generation!==customerGeneration||source!==props.source.id)return
    customerChoices.value=x.choices
    // Only auto-select a sole canonical participant, never infer direction or address from subject.
    if(auto&&page===0&&!customerAddress.value&&x.choices.length===1){customerAddress.value=x.choices[0]!;x=await req(customerAddress.value)}
    if(token!==epoch||generation!==customerGeneration||source!==props.source.id)return
    customerChoices.value=x.choices;customerRows.value=mergeRows(page?customerRows.value:[],x.items);customerOutgoing.value=x.outgoing??[];customerNext.value=x.next
    customerNotice.value=x.complete?'':'仅显示已核实客户往来（其他发送记录可能尚未归档）。'
  }catch{if(token===epoch&&generation===customerGeneration){customerRows.value=[];customerOutgoing.value=[];customerNotice.value='客户往来暂不可核实。'}}
  finally{if(token===epoch&&generation===customerGeneration)customerLoading.value=false}
}
function changeCustomer(){customerRows.value=[];customerOutgoing.value=[];customerNext.value=null;void loadCustomer(0,false)}
function toggleCustomer(){customerOpen.value=!customerOpen.value;if(customerOpen.value&&!customerChoices.value.length)void loadCustomer()}
watch(()=>[props.source.id,props.source.bylConversationAvailable,props.source.bylCustomerAvailable],()=>{
  ++epoch;++customerGeneration
  customerOpen.value=true;customerChoices.value=[];customerRows.value=[];customerOutgoing.value=[];customerAddress.value='';customerNext.value=null;customerNotice.value=''
  items.value=[];memberIds.value=[];outgoing.value=[];opened.value={};details.value={};next.value=null;notice.value=''
  if(props.source.bylConversationAvailable)void load()
  if(props.source.bylCustomerAvailable)void loadCustomer()
},{immediate:true})
</script>
<template>
  <section class="grid gap-1.5" data-testid="byl-conversation">
    <div class="flex items-center justify-between gap-2 text-xs text-muted-foreground">
      <span class="font-medium">RFC 精确会话 · {{ total || rfcTimeline.filter(x=>x.kind==='original').length }} 封</span>
      <span v-if="loading">核对中</span><span v-else-if="!complete">仅已核实记录</span>
    </div>
    <button v-if="next!==null" class="text-left text-xs text-blue-600 hover:underline" :disabled="loading" @click="load(next)">加载更多会话原件</button>
    <template v-for="entry in rfcTimeline" :key="entry.key">
      <div v-if="entry.kind==='receipt'" class="rounded-lg border border-border/60 p-2 text-xs text-muted-foreground">发送已受理 · {{ formatEmailDate(entry.date) }}（原件待归档，不代表已送达）</div>
      <div v-else-if="entry.item.id===source.id" data-testid="byl-current-original" class="min-w-0">
        <div class="text-xs text-muted-foreground">当前原件 · {{ formatEmailDate(source.date) }}</div>
        <slot />
      </div>
      <div v-else class="rounded-lg border border-border/60 bg-[var(--koi-sheet)]">
        <button type="button" class="flex w-full items-center gap-2 p-2 text-left text-xs" :aria-expanded="!!opened[entry.item.id]" @click="toggle(entry.item)">
          <ChevronDown v-if="opened[entry.item.id]" class="size-4 shrink-0"/><ChevronRight v-else class="size-4 shrink-0"/>
          <span class="min-w-0 flex-1 truncate"><strong>{{ entry.item.folder==='sent'?'发出 · ':'收到 · ' }}{{ entry.item.fromName || entry.item.fromAddress }}</strong> · {{ entry.item.subject }}</span>
          <span class="shrink-0 text-muted-foreground">{{ formatEmailDate(entry.date) }}</span>
        </button>
        <div v-if="opened[entry.item.id]" class="min-w-0 px-3 pb-3 text-xs">
          <div v-if="details[entry.item.id]" class="mb-1 text-xs text-muted-foreground">发件人 <CopyEmail :email="entry.item.fromAddress"/></div><MailBody v-if="details[entry.item.id]" :html="body(details[entry.item.id]!)" compact />
          <p v-else class="text-muted-foreground">正在核对原件…</p>
          <button v-if="details[entry.item.id]" type="button" class="mt-2 text-blue-600 hover:underline" @click="emit('open',entry.item)">打开此原件与附件</button>
        </div>
      </div>
    </template>
    <p v-if="notice" class="text-xs text-muted-foreground">{{notice}}</p>
    <div v-if="source.bylCustomerAvailable" class="mt-3 border-t border-border pt-2" data-testid="byl-customer-timeline">
      <button type="button" class="flex items-center gap-1 text-xs font-medium text-blue-600 hover:underline" :aria-expanded="customerOpen" @click="toggleCustomer">
        <ChevronDown v-if="customerOpen" class="size-3.5"/><ChevronRight v-else class="size-3.5"/>客户其他往来（独立于 RFC 会话）
      </button>
      <div v-if="customerOpen" class="mt-2 grid gap-1 text-xs">
        <div class="flex min-w-0 flex-wrap items-center gap-1"><span>核实客户邮箱</span><CopyEmail :email="customerAddress"/><select v-model="customerAddress" aria-label="选择客户邮箱" class="max-w-full rounded-md border border-border bg-background p-1" :class="customerAddress ? 'w-7' : ''" @change="changeCustomer"><option value="">请选择</option><option v-for="address in customerChoices" :key="address" :value="address">{{address}}</option></select></div>
        <span v-if="customerLoading" class="text-muted-foreground">核对客户往来…</span>
        <template v-for="entry in customerTimeline" :key="entry.key">
          <div v-if="entry.kind==='receipt'" class="rounded-lg border border-border/60 p-2 text-muted-foreground">发出 · {{entry.receipt.subject||'发送已受理'}} · {{formatEmailDate(entry.date)}}（原件待归档）</div>
          <div v-else class="rounded-lg border border-border/60">
            <button type="button" class="flex w-full items-center gap-2 p-2 text-left" :aria-expanded="!!opened[entry.item.id]" @click="toggle(entry.item)">
              <ChevronDown v-if="opened[entry.item.id]" class="size-4 shrink-0"/><ChevronRight v-else class="size-4 shrink-0"/>
              <span class="min-w-0 flex-1 truncate">{{entry.item.folder==='sent'?'发出':'收到'}} · {{entry.item.subject}}</span><span class="shrink-0 text-muted-foreground">{{formatEmailDate(entry.date)}}</span>
            </button>
            <div v-if="opened[entry.item.id]" class="min-w-0 px-3 pb-3"><div v-if="details[entry.item.id]" class="mb-1 text-xs text-muted-foreground">发件人 <CopyEmail :email="entry.item.fromAddress"/></div><MailBody v-if="details[entry.item.id]" :html="body(details[entry.item.id]!)" compact/><p v-else>正在核对原件…</p><button v-if="details[entry.item.id]" type="button" class="mt-2 text-blue-600 hover:underline" @click="emit('open',entry.item)">打开此原件与附件</button></div>
          </div>
        </template>
        <span v-if="!customerLoading&&customerAddress&&!customerTimeline.length&&!customerNotice" class="text-muted-foreground">没有其他已核实往来。</span>
        <button v-if="customerNext!==null" type="button" class="text-left text-blue-600" :disabled="customerLoading" @click="loadCustomer(customerNext)">更多客户往来</button>
        <span v-if="customerNotice" class="text-muted-foreground">{{customerNotice}}</span>
      </div>
    </div>
  </section>
</template>
