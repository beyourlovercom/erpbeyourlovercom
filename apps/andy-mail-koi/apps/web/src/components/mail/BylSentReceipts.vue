<script setup lang="ts">
import type { AccountSummary } from '~/types/mail'
type Receipt={id:string,state:string,subject:string,to:string,date:string,sourceId:string|null,acceptedAt:number|null}
type Archive={state:'archived'|'pending_archive'|'unverified',originalId?:string}
const props=defineProps<{accounts:AccountSummary[]}>()
const emit=defineEmits<{open:[string]}>()
const eligible=computed(()=>props.accounts.filter(a=>a.access?.canSend))
const rows=ref<Array<Receipt & {account:string}>>([])
const archive=ref<Record<string,Archive>>({})
const notice=ref(''), loading=ref(false), expanded=ref(true)
let epoch=0
const states:Record<string,string>={accepted:'SMTP 已受理（不代表送达）',uncertain:'结果不明 · 不要重复发送',unknown:'结果不明 · 不要重复发送',submitted:'等待回执',queued:'等待提交',sending:'发送处理中',failed:'发送失败',blocked:'已阻止',rejected:'已拒绝'}
async function load(){
  const n=++epoch; rows.value=[];archive.value={};notice.value='';loading.value=true
  try {
    const found=await Promise.all(eligible.value.map(async a=>{const r=await $fetch<{items:Receipt[]}>('/api/byl-receipts/'+a.id);return r.items.map(x=>({...x,account:a.id}))}))
    if(n===epoch)rows.value=found.flat()
  } catch { if(n===epoch)notice.value='无法读取发件回执，已同步的原邮件不受影响。' }
  finally {if(n===epoch)loading.value=false}
}
async function confirmCopy(row:Receipt & {account:string}){
  const n=epoch,key=row.account+'~'+row.id
  try {const r=await $fetch<Archive>('/api/byl-receipts/'+row.account+'/'+row.id);if(n===epoch)archive.value={...archive.value,[key]:r}}
  catch {if(n===epoch)archive.value={...archive.value,[key]:{state:'unverified'}}}
}
watch(()=>eligible.value.map(a=>a.id).join(','),load,{immediate:true})
const key=(row:Receipt & {account:string})=>row.account+'~'+row.id
</script>
<template>
  <section v-if="eligible.length" class="mx-2.5 my-2 rounded-xl border border-border/70 bg-[var(--koi-sheet)] p-3 text-xs" aria-label="发件回执">
    <div class="flex items-center gap-2">
      <button class="min-w-0 flex-1 text-left font-medium" type="button" @click="expanded=!expanded">发件回执 {{ rows.length }} {{ expanded?'⌃':'⌄' }}</button>
      <button class="text-blue-600" type="button" @click="load">刷新</button>
    </div>
    <div v-if="expanded" class="mt-2 space-y-2">
      <p class="text-muted-foreground">近期操作回执与下方已同步原件分别显示；不是另一套发件箱。</p>
      <p v-if="loading">加载中…</p><p v-else-if="notice">{{ notice }}</p><p v-else-if="!rows.length">暂无近期发件回执。</p>
      <article v-for="row in rows" :key="key(row)" class="border-t border-border/60 pt-2">
        <p class="truncate font-medium" :title="row.subject">{{ row.subject || '无主题' }}</p>
        <p class="break-all text-muted-foreground">{{ row.to }}</p>
        <p :class="row.state==='accepted'?'text-emerald-700':'text-amber-700'">{{states[row.state] || '状态未核实'}}</p>
        <p class="text-muted-foreground">{{row.date}}</p>
        <div v-if="row.state==='accepted'" class="flex flex-wrap items-center gap-1">
          <button type="button" class="text-blue-600" @click="confirmCopy(row)">核实已发副本</button>
          <button v-if="archive[key(row)]?.state==='archived' && archive[key(row)]?.originalId" type="button" class="text-blue-600" @click="emit('open',archive[key(row)]!.originalId!)">打开唯一归档原件</button>
          <span v-else class="text-muted-foreground">{{archive[key(row)]?.state==='pending_archive'?'原件待归档':archive[key(row)]?'归档状态未核实':'归档待核实'}}</span>
        </div>
      </article>
    </div>
  </section>
</template>
