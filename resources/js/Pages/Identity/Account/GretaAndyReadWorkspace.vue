<script setup lang="ts">
import axios from 'axios'
import { computed, ref, onMounted } from 'vue'
import AuthenticatedLayout from '../../../Layouts/AuthenticatedLayout.vue'
import ExmailWorkspace from './components/ExmailWorkspace.vue'
import type { ExmailMessage, ExmailRow } from './components/exmailWorkspaceTypes'
type Folder = 'inbox'|'sent'
type Row = {id:string; subject:string; from:string; to:string; date_header:string; snippet:string}
type Detail = {subject:string; from:string; to:string; text:string; body_html?:string; date_header?:string; attachments:{part:number;name:string}[]}
const base='/exmail/greta/andy-read'
const folder=ref<Folder>('inbox'), rows=ref<Row[]>([]), next=ref<string|null>(null), active=ref('')
const message=ref<Detail|null>(null), busy=ref(false), error=ref(''), search=ref(''), sort=ref<'asc'|'desc'>('desc')
const folders=[{id:'inbox',label:'Andy 收件箱'},{id:'sent',label:'Andy 已发送'}]
async function run(fn:()=>Promise<void>){if(busy.value)return;busy.value=true;error.value='';try{await fn()}catch{error.value='授权邮箱暂时无法读取，请重试。'}finally{busy.value=false}}
async function load(more=false){await run(async()=>{const {data}=await axios.get(base+'/'+folder.value+(more&&next.value?'/'+next.value:''));rows.value=more?[...rows.value,...data.items]:data.items;next.value=data.next??null})}
async function changeFolder(value:string){if(busy.value||!['inbox','sent'].includes(value))return;folder.value=value as Folder;active.value='';message.value=null;rows.value=[];next.value=null;await load()}
async function open(id:string){await run(async()=>{active.value='';message.value=null;message.value=(await axios.get(base+'/'+folder.value+'/messages/'+id)).data;active.value=id})}
const mailRows=computed<ExmailRow[]>(()=>{const q=search.value.toLowerCase().trim();const r=rows.value.filter(r=>[r.subject,r.from,r.to,r.snippet].some(v=>String(v??'').toLowerCase().includes(q))).map(r=>({id:r.id,subject:r.subject,person:folder.value==='sent'?r.to:r.from,time:r.date_header,snippet:r.snippet}));return sort.value==='asc'?r.reverse():r})
const displayedMessage=computed<ExmailMessage|undefined>(()=>{const m=message.value;return m?{id:active.value,subject:m.subject,person:folder.value==='sent'?m.to:m.from,address:'andy@beyourlover.com',time:m.date_header,body:m.text,bodyHtml:m.body_html||null,direction:folder.value,attachments:(m.attachments||[]).map(a=>({id:a.part,label:a.name,href:base+'/'+folder.value+'/'+encodeURIComponent(active.value)+'/attachments/'+a.part}))}:undefined})
onMounted(()=>void load())
</script>
<template>
  <AuthenticatedLayout title="Andy 邮箱（Greta 授权只读）" :breadcrumbs="['BYL ERP','邮件','Andy 授权邮箱']">
    <ExmailWorkspace title="Andy 邮箱" address="andy@beyourlover.com" subtitle="Greta 授权只读：已同步的收件与已发送邮件"
      :folders="folders" :folder="folder" :rows="mailRows" :message="displayedMessage" :active-id="active"
      :capabilities="{compose:false,reply:false,download:!!displayedMessage?.attachments?.length}" :busy="busy" :search="search"
      search-placeholder="在已加载的邮件中查找" :error="error" :can-next="!!next" :sort-direction="sort"
      @folder="changeFolder" @search="search=$event" @sort="sort=$event" @open="open" @page="$event==='next' && load(true)">
      <template #header-actions><a class="exmail-button" href="/exmail/greta">Greta 自己的邮件与发送</a></template>
    </ExmailWorkspace>
  </AuthenticatedLayout>
</template>
