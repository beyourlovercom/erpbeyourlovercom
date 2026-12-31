<script setup lang="ts">
import MailBody from './MailBody.vue'
import {vitaScoped} from '~/lib/vita-scope'
type Original={id:string,message_id:string,original_source:'vita_local_sent',folder:'local_sent',subject:string,from:string,to:string,snippet?:string,text?:string,body_html?:string,accepted_at:number,fixture_only?:boolean}
const props=defineProps<{query:string,remoteIds:string[]}>()
const rows=ref<Original[]>([]), detail=ref<Original|null>(null),available=ref(false),loading=ref(false),notice=ref(''),expanded=ref(false),next=ref<number|null>(null),total=ref(0)
let epoch=0,detailEpoch=0
let timer:ReturnType<typeof setTimeout>|null=null
const visibleRows=computed(()=>rows.value.filter(row=>!props.remoteIds.includes(row.message_id)))
function valid(row:Original){return row?.original_source==='vita_local_sent'&&row.folder==='local_sent'&&/^[a-f0-9]{32}$/.test(row.id)&&row.message_id==='<'+row.id+'@beyourlover.com>'}
async function load(offset=0){
  if(!vitaScoped||document.visibilityState==='hidden')return
  const n=++epoch;detailEpoch++;loading.value=true;notice.value='';detail.value=null
  try{
    const data=await $fetch<{source:string,items:Original[],next:number|null,total:number}>('/api/vita-local-sent',{query:{q:props.query.trim(),offset,limit:20}})
    if(n!==epoch)return
    if(data.source!=='vita_local_sent'||!data.items.every(valid))throw Error('原件身份未核实')
    available.value=true;rows.value=offset?[...rows.value,...data.items.filter(r=>!rows.value.some(x=>x.id===r.id))]:data.items;next.value=data.next;total.value=data.total
    if(props.query.trim()&&visibleRows.value.length)expanded.value=true
  }catch(e){if(n===epoch){rows.value=[];detail.value=null;next.value=null;total.value=0;const s=e as {statusCode?:number,status?:number};if((s.statusCode??s.status)===403)available.value=false;else{available.value=true;notice.value='本地已发送暂不可用，未确认的原件不会展示。'}}}
  finally{if(n===epoch)loading.value=false}
}
async function open(row:Original){
  const n=epoch,d=++detailEpoch;detail.value=null
  try{
    const original=await $fetch<Original>('/api/vita-local-sent/'+row.id)
    if(n===epoch&&d===detailEpoch&&valid(original)&&original.id===row.id)detail.value=original
  }catch(e){if(n===epoch&&d===detailEpoch){detail.value=null;notice.value='无法读取此本地原件。';const status=e as {statusCode?:number,status?:number};if((status.statusCode??status.status)===403){rows.value=[];available.value=false}}}
}
function closeDetail(){detailEpoch++;detail.value=null}
function clearVisible(){epoch++;detailEpoch++;rows.value=[];detail.value=null;next.value=null;total.value=0;loading.value=false}
function toggle(){expanded.value=!expanded.value;closeDetail();if(expanded.value)void load()}
function visibility(){
  if(document.visibilityState==='hidden'){if(timer)clearTimeout(timer);clearVisible()}
  else void load()
}
onMounted(()=>document.addEventListener('visibilitychange',visibility))

watch(()=>props.query,()=>{clearVisible();expanded.value=false;if(timer)clearTimeout(timer);timer=setTimeout(()=>void load(),250)},{immediate:true})
onBeforeUnmount(()=>{document.removeEventListener('visibilitychange',visibility);if(timer)clearTimeout(timer);clearVisible()})
</script>
<template>
  <section v-if="available" class="mx-2.5 my-2 rounded-xl border border-border/70 bg-[var(--koi-sheet)] p-3 text-xs" aria-label="Vita 本地已发送">
    <button type="button" class="w-full text-left font-medium" :aria-expanded="expanded" @click="toggle">Vita 本地已发送（独立原件） {{total}} {{expanded?'⌃':'⌄'}}</button>
    <div v-if="expanded" class="mt-2 space-y-2">
      <p class="text-muted-foreground">仅记录启用后 SMTP 已受理的加密原始邮件，不代表送达，也不是腾讯已同步邮件。保留90天，最多500封及64MiB。当前列表已显示的相同原件不会重复列出。</p>
      <p v-if="loading">加载中…</p><p v-if="notice" role="status">{{notice}}</p><p v-if="!loading&&!visibleRows.length&&!notice">没有匹配的本地原件。</p>
      <button v-for="row in visibleRows" :key="row.id" type="button" class="block w-full rounded-lg border border-border/60 p-2 text-left hover:bg-muted" @click="open(row)">
        <span class="block truncate font-medium">{{row.subject||'无主题'}}</span><span v-if="row.fixture_only" class="block text-amber-700">限时历史验收原件（不归档、不补发）</span><span class="block truncate text-muted-foreground">{{row.to}}</span><span class="block truncate">{{row.snippet}}</span>
      </button>
      <button v-if="next!==null" type="button" class="text-blue-600" :disabled="loading" @click="load(next)">加载更多本地原件</button>
      <div v-if="detail" class="min-w-0 rounded-lg border border-border p-2">
        <button type="button" class="text-blue-600" @click="closeDetail">关闭原件详情</button>
        <h3 class="my-2 break-words font-semibold">{{detail.subject}}</h3>
        <p class="break-all">{{detail.from}} → {{detail.to}}</p>
        <p class="my-1 text-muted-foreground">SMTP 已受理 · 本地真实原件 <span v-if="detail.fixture_only"> · 限时历史验收</span></p>
        <MailBody v-if="detail.body_html" :html="detail.body_html" compact />
        <p v-else class="whitespace-pre-wrap break-words">{{detail.text}}</p>
      </div>
    </div>
  </section>
</template>
