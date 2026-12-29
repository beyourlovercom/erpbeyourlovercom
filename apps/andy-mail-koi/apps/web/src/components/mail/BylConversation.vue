<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { ChevronDown, ChevronRight } from 'lucide-vue-next'
import type { EmailDetail, EmailListItem } from '~/types/mail'
import { formatEmailDate } from '~/composables/useMailFormatters'
const props=defineProps<{source:EmailDetail}>()
const emit=defineEmits<{open:[email:EmailListItem]}>()
type Result={items:EmailListItem[],total:number,next:number|null,complete:boolean,outgoing:Array<{jobId:string,sourceMessageId:string,date:string,state:string}>}
const items=ref<EmailListItem[]>([])
const outgoing=ref<Result['outgoing']>([])
const next=ref<number|null>(null)
const complete=ref(false)
const notice=ref('')
const loading=ref(false)
const opened=ref<Record<string,boolean>>({})
const details=ref<Record<string,EmailDetail>>({})
let epoch=0
const older=computed(()=>items.value.filter(x=>x.id!==props.source.id))
const latest=computed(()=>items.value[items.value.length-1]?.id)
async function load(page=0) {
  const source=props.source.id, token=epoch
  loading.value=true
  try {
    const result=await $fetch<Result>('/api/emails/'+source+'/byl-conversation?page='+page)
    if(token!==epoch||source!==props.source.id)return
    const map=new Map([...items.value,...result.items].map(x=>[x.id,x]))
    items.value=[...map.values()].sort((a,b)=>a.date.localeCompare(b.date)||a.id.localeCompare(b.id))
    outgoing.value=result.outgoing
    next.value=result.next
    complete.value=result.complete
    notice.value=''
    if(page===0&&latest.value&&latest.value!==source)void toggle(items.value[items.value.length-1]!)
  } catch { if(token===epoch)notice.value='会话暂时无法核实，当前原件不受影响。' }
  finally { if(token===epoch)loading.value=false }
}
async function toggle(item:EmailListItem) {
  if(opened.value[item.id]) {opened.value[item.id]=false;return}
  opened.value[item.id]=true
  if(details.value[item.id])return
  const token=epoch
  try{
    const result=await $fetch<{email:EmailDetail}>('/api/emails/'+item.id)
    if(token===epoch&&result.email.id===item.id)details.value[item.id]=result.email
  }catch{if(token===epoch){opened.value[item.id]=false;notice.value='该原件不可用或权限已变化。'}}
}
watch(()=>[props.source.id,props.source.bylConversationAvailable],()=>{
  ++epoch
  items.value=[];outgoing.value=[];opened.value={};details.value={};next.value=null;notice.value=''
  if(props.source.bylConversationAvailable)void load()
},{immediate:true})
</script>
<template>
  <section v-if="source.bylConversationAvailable" class="mt-4 grid gap-1.5 rounded-[11px] border border-border/70 bg-[var(--koi-sheet-subtle)] p-3" data-testid="byl-conversation">
    <div class="flex items-center justify-between gap-2 text-xs text-muted-foreground">
      <span class="font-medium">RFC 精确会话 · {{ items.length }} 封</span>
      <span v-if="loading">核对中</span><span v-else-if="!complete">仅已核实记录</span>
    </div>
    <button v-if="next!==null" class="text-left text-xs text-blue-600 hover:underline" :disabled="loading" @click="load(next)">加载更早的会话原件</button>
    <div v-for="item in older" :key="item.id" class="rounded-lg border border-border/60 bg-[var(--koi-sheet)]">
      <button type="button" class="flex w-full items-center gap-2 p-2 text-left text-xs" :aria-expanded="!!opened[item.id]" @click="toggle(item)">
        <ChevronDown v-if="opened[item.id]" class="size-4 shrink-0"/><ChevronRight v-else class="size-4 shrink-0"/>
        <span class="min-w-0 flex-1 truncate"><strong>{{ item.fromName || item.fromAddress }}</strong> · {{ item.subject }}</span>
        <span class="shrink-0 text-muted-foreground">{{ formatEmailDate(item.date) }}</span>
      </button>
      <div v-if="opened[item.id]" class="px-3 pb-3 text-xs">
        <p v-if="details[item.id]" class="whitespace-pre-wrap break-words">{{ details[item.id]?.bodyText }}</p>
        <p v-else class="text-muted-foreground">正在核对原件…</p>
        <button v-if="details[item.id]" type="button" class="mt-2 text-blue-600 hover:underline" @click="emit('open',item)">打开此原件与附件</button>
      </div>
    </div>
    <div v-if="items.some(x=>x.id===source.id)" class="p-2 text-xs font-medium text-muted-foreground">当前原件 · {{ formatEmailDate(source.date) }}</div>
    <p v-for="receipt in outgoing" :key="receipt.jobId" class="p-2 text-xs text-muted-foreground">已受理回复 · {{ formatEmailDate(receipt.date) }}（不代表已送达）</p>
    <p v-if="notice" class="text-xs text-muted-foreground">{{ notice }}</p>
  </section>
</template>
