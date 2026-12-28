<script setup lang="ts">
import axios from 'axios'
import { computed, onMounted, ref } from 'vue'
import AuthenticatedLayout from '../../../Layouts/AuthenticatedLayout.vue'
import ExmailWorkspace from './components/ExmailWorkspace.vue'
import MailReplyQuote from './components/MailReplyQuote.vue'
import MailHtmlBody from './components/MailHtmlBody.vue'
import DraftMailSignature from './components/DraftMailSignature.vue'
import MailFrequentContacts from './components/MailFrequentContacts.vue'
import { buildOutgoingMail } from './mailOutgoingHtml'
import MailComposeEditor from './components/MailComposeEditor.vue'
import type { ExmailAction, ExmailMessage, ExmailRow } from './components/exmailWorkspaceTypes'
import { mailSnippet, makeMailQuote, mailQuoteAttribution } from './mailWorkspacePresentation'

const props = defineProps<{ address: string; canCompose?: boolean }>()
type Row = { id: string; subject: string; from: string; snippet: string; date_header?: string; shared_by_andy?: boolean }
type Message = { shared_by_andy?: boolean; subject: string; from: string; to: string; text: string; body_html?: string; date_header?:string; attachments: { part: number; name: string }[] }
const rows = ref<Row[]>([]), next = ref<string | null>(null)
const message = ref<Message | null>(null), active = ref(''), error = ref(''), busy = ref(false), search = ref('')
const matching = computed(() => rows.value.filter(r =>
  [r.subject, r.from, r.snippet].some(value => String(value ?? '').toLowerCase().includes(search.value.trim().toLowerCase()))
))
async function run(fn: () => Promise<unknown>) {
  if (busy.value) return
  busy.value = true
  error.value = ''
  try { await fn() } catch { error.value = '暂时无法读取已验证的邮件，请刷新重试。' } finally { busy.value = false }
}
async function load(more = false) {
  await run(async () => {
    const res = await axios.get('/exmail/greta/inbox' + (more && next.value ? '/' + next.value : ''))
    rows.value = more ? [...rows.value, ...res.data.items] : res.data.items
    next.value = res.data.next ?? null
  })
}
async function open(id: string) {
  await run(async () => {
    message.value = null
    active.value = ''
    message.value = (await axios.get('/exmail/greta/messages/' + id)).data
    active.value = id
  })
}
const view = ref<'inbox'|'compose'|'sent'|'outbox'>('inbox'), previousFolder = ref<'inbox'|'sent'|'outbox'>('inbox')
type Draft = { to:string; subject:string; body:string; rich:string; replyTo:string }
type Receipt = { id:string; status:string }
type SentRow = { id:string; subject:string; to:string[]; text:string; body_html?:string; accepted_at:number }
const composeVersion=ref(0)
const composeExpanded=ref(false),composeMinimized=ref(false),recipientOpen=ref(false)
const inlineReply=computed(()=>view.value==='compose'&&!!draft.value.replyTo&&active.value===draft.value.replyTo&&!!message.value)
function closeCompose(){
  if(busy.value)return
  if(!frozen.value&&(draft.value.body.trim()||draft.value.rich)&&!window.confirm('放弃本次未发送草稿？'))return
  view.value=previousFolder.value
}
const draft=ref<Draft>({to:'',subject:'',body:'',rich:'',replyTo:''}), receipt=ref<Receipt|null>(null), frozen=ref<Record<string,unknown>|null>(null)
const sent=ref<SentRow[]>([]), sentOpen=ref<SentRow|null>(null), validation=ref(false), quote=ref(''), quoteHtml=ref(''), quoteAttribution=ref(''), outboxSelected=ref(false), sort=ref<'asc'|'desc'>('desc')
const outgoing=ref<{plain:string;html:string;basePlain:string}|null>(null)
const signature=ref<{html:string;text:string}|null>(null),signatureLoading=ref(false),signatureError=ref('')
let signatureEpoch=0
function omitSignature(){signatureEpoch++;signature.value=null;signatureLoading.value=false;signatureError.value=''}
async function loadDraftSignature(){
  const epoch=++signatureEpoch
  signature.value=null;signatureLoading.value=true;signatureError.value=''
  try{
    const {data}=await axios.get('/mail/signatures/current/greta')
    if(epoch!==signatureEpoch)return
    if(data.sender!==props.address||typeof data.html!=='string'||typeof data.text!=='string')throw Error('signature scope')
    signature.value={html:data.html,text:data.text}
  }catch{if(epoch===signatureEpoch)signatureError.value='签名暂时无法读取，可关闭重试或选择本封不附签名。'}
  finally{if(epoch===signatureEpoch)signatureLoading.value=false}
}
const labels:Record<string,string>={queued:'已排队，尚未发送',sending:'正在发送',accepted:'腾讯 SMTP 已接受',failed:'发送失败，未自动重发',uncertain:'投递结果不确定，请先对账，勿重发'}
function clearQuote(){ if (!frozen.value) { quote.value=''; quoteHtml.value=''; quoteAttribution.value='' } }
function composeNew(reply=false){
  if(!props.canCompose) return
  if(view.value==='inbox'||view.value==='sent'||view.value==='outbox') previousFolder.value=view.value
  if(frozen.value){view.value='compose';return}
  composeExpanded.value=false;composeMinimized.value=false;recipientOpen.value=false
  if(reply&&(!active.value||!message.value))return
  composeVersion.value++
  draft.value={to:'',subject:reply?message.value!.subject:'',body:'',rich:'',replyTo:reply?active.value:''}
  clearQuote();outgoing.value=null
  if(reply&&message.value){
    quote.value=makeMailQuote(message.value.from,message.value.date_header??'',message.value.text)
    quoteHtml.value=typeof message.value.body_html==='string'?message.value.body_html:''
    quoteAttribution.value=mailQuoteAttribution(message.value.from,message.value.date_header??'')
  }
  validation.value=false; receipt.value=null; error.value=''; view.value='compose';void loadDraftSignature()
}
async function goSent(){
  view.value='sent';sentOpen.value=null
  await run(async()=>{sent.value=(await axios.get('/exmail/greta/sent')).data.items})
}
async function openSent(id:string){await run(async()=>{sentOpen.value=(await axios.get('/exmail/greta/sent/'+id)).data})}
async function checkReceipt(){
  const id=receipt.value?.id
  if(!id)return
  await run(async()=>{receipt.value=(await axios.get('/exmail/greta/send-status/'+id)).data})
}
async function queue(){
  if(!props.canCompose||busy.value||receipt.value)return
  if(!frozen.value){
    if(!draft.value.body.trim()||(!draft.value.replyTo&&(!draft.value.to.trim()||!draft.value.subject.trim())))return
    if(!validation.value){
      if(signatureLoading.value||signatureError.value){error.value='请等签名读取完成，或选择本封不附签名。';return}
      try{outgoing.value=buildOutgoingMail(draft.value.body,quote.value,quoteHtml.value,quoteAttribution.value,signature.value||'',false,draft.value.rich);validation.value=true}
      catch(e){error.value=e instanceof Error?e.message:'签名或正文预览失败'}
      return
    }
    if(!outgoing.value)return
    const body=outgoing.value.plain
    const idem=crypto.randomUUID().replaceAll('-','')
    frozen.value=draft.value.replyTo
      ? {body,body_html:outgoing.value.html,erp_signature:true,idempotency_key:idem,reply_to:draft.value.replyTo}
      : {body,body_html:outgoing.value.html,erp_signature:true,idempotency_key:idem,subject:draft.value.subject,to:draft.value.to.split(/[;,，]/).map(v=>v.trim()).filter(Boolean)}
  }
  busy.value=true;error.value=''
  try{receipt.value=(await axios.post('/exmail/greta/send',frozen.value)).data}
  catch(e){if(axios.isAxiosError(e)&&e.response?.status===422){frozen.value=null;error.value='未入队：请检查收件地址和内容。'}else{error.value='入队未确认；如需核对，请用本页同一请求查询，勿另发。'}}
  finally{busy.value=false}
}
function clearReceipt(){
  if(!receipt.value||!['accepted','failed'].includes(receipt.value.status))return
  frozen.value=null;receipt.value=null;validation.value=false;composeNew()
}
onMounted(() => void load())

const mailboxFolder = computed(() => view.value==='compose'?previousFolder.value:view.value)
const folders = computed(() => [
  {id:'inbox',label:'收件箱'}, {id:'sent',label:'已发送',disabled:!props.canCompose},
  {id:'outbox',label:'发送记录',disabled:!props.canCompose||!receipt.value?.id},
])
const mailRows = computed<ExmailRow[]>(() => {
  let raw:ExmailRow[]
  if(mailboxFolder.value==='sent') raw=sent.value.map(r=>({id:r.id,subject:r.subject,person:r.to.join(', '),
    datetime:r.accepted_at?new Date(r.accepted_at*1000).toISOString():undefined,snippet:mailSnippet(r.text)}))
  else if(mailboxFolder.value==='outbox') raw=receipt.value?[{id:receipt.value.id,subject:draft.value.subject||'发送记录',
    status:labels[receipt.value.status]||'未知状态'}]:[]
  else raw=matching.value.map(r=>({id:r.id,subject:r.subject,person:r.from,snippet:mailSnippet(r.snippet),
    time:r.date_header,labels:r.shared_by_andy?[{text:'Andy 共享'}]:[]}))
  return sort.value==='asc'?raw.slice().reverse():raw
})
const displayedMessage = computed<ExmailMessage|undefined>(() => {
  if(mailboxFolder.value==='sent'){
    const m=sentOpen.value
    return m?{id:m.id,subject:m.subject,person:m.to.join(', '),address:props.address,body:m.text,bodyHtml:m.body_html||null,direction:'sent',
      datetime:m.accepted_at?new Date(m.accepted_at*1000).toISOString():undefined}:undefined
  }
  if(mailboxFolder.value==='outbox'){
    const r=receipt.value
    return r&&outboxSelected.value?{id:r.id,subject:draft.value.subject||'发送记录',status:labels[r.status]||'未知状态',
      body:'发送状态由腾讯企业邮箱返回，提交成功不代表对方已收到。',direction:'outbox'}:undefined
  }
  const m=message.value
  return m&&active.value?{id:active.value,subject:m.subject,person:m.from,address:m.to,time:m.date_header,body:m.text,bodyHtml:m.body_html||null,direction:'inbox',
    labels:m.shared_by_andy?[{text:'Andy 共享'}]:[],attachments:(m.attachments||[]).map(a=>({
      id:a.part,label:a.name,href:'/exmail/greta/messages/'+encodeURIComponent(active.value)+'/attachments/'+a.part,
    }))}:undefined
})
async function switchFolder(folder:string){
  if(busy.value||view.value==='compose')return
  if(folder==='inbox'){view.value='inbox';await load()}
  else if(folder==='sent'&&props.canCompose)await goSent()
  else if(folder==='outbox'&&props.canCompose&&receipt.value){view.value='outbox';outboxSelected.value=false}
}
async function readRow(id:string){
  if(view.value==='compose')return
  if(mailboxFolder.value==='sent')return openSent(id)
  if(mailboxFolder.value==='outbox'){outboxSelected.value=true;return checkReceipt()}
  return open(id)
}
function handleAction(a:ExmailAction){
  if(!props.canCompose||busy.value||view.value==='compose')return
  if(a.kind==='compose')composeNew()
  if(a.kind==='reply'&&mailboxFolder.value==='inbox'&&a.messageId===active.value)composeNew(true)
}
</script>
<template>
  <AuthenticatedLayout title="Greta 邮箱" :breadcrumbs="['BYL ERP','邮件','Greta']">
    <ExmailWorkspace title="Greta" :address="address" subtitle="腾讯企业邮箱 · 已验证邮件及 Andy 授权共享"
      :inline-panel="inlineReply" :folders="folders" :folder="mailboxFolder" :rows="mailRows" :message="displayedMessage" :active-id="displayedMessage?.id"
      :capabilities="{compose:canCompose,reply:canCompose&&mailboxFolder==='inbox'&&!!message,download:!!displayedMessage?.attachments?.length}"
       :busy="busy||inlineReply" :search="search" search-placeholder="在已加载的邮件中查找" :error="error"
      can-select :can-next="mailboxFolder==='inbox'&&!!next" :sort-direction="sort"
      @folder="switchFolder" @search="search=$event" @sort="sort=$event"
      @open="readRow" @page="$event==='next' && load(true)" @action="handleAction">
      <template #header-actions><a v-if="canCompose" class="exmail-button" href="/mail/settings#mail-signatures">签名设置</a></template>
      <template #reader-bottom>
        <button v-if="canCompose&&mailboxFolder==='inbox'&&message&&view!=='compose'" type="button" class="exmail-button" @click="composeNew(true)">↩ 回复</button>

      </template>
      <template #panels>
        <div v-if="view==='compose'" class="greta-dialog" :class="{'greta-inline':inlineReply&&!composeExpanded,'greta-expanded':inlineReply&&composeExpanded}" role="dialog" :aria-modal="!inlineReply||composeExpanded"
             :aria-label="draft.replyTo?'回复邮件':'写邮件'"
             @keydown.esc.stop="inlineReply ? (composeExpanded=false) : closeCompose()">
          <form v-if="view==='compose'" class="greta-form" @submit.prevent="queue">
            <header><h2>{{ draft.replyTo ? '回复邮件' : '写邮件' }}</h2><div>
            <button v-if="inlineReply" type="button" :disabled="busy" :aria-label="composeMinimized?'展开草稿':'收起草稿'" @click="composeMinimized=!composeMinimized">{{composeMinimized?'＋':'−'}}</button>
            <button v-if="inlineReply" type="button" :disabled="busy" :aria-label="composeExpanded?'还原回复窗口':'放大回复窗口'" @click="composeExpanded=!composeExpanded;composeMinimized=false">{{composeExpanded?'↙':'⤢'}}</button>
            <button type="button" :disabled="busy" @click="closeCompose">关闭</button></div></header>
            <div v-show="!inlineReply||!composeMinimized">
            <p v-if="error" role="alert">{{error}}</p>
            <button v-if="inlineReply&&!recipientOpen" type="button" class="greta-recipient-line" @click="recipientOpen=true">↩ 回复原来信 ▾</button>
            <div v-show="!inlineReply||recipientOpen"><label>发件人和回复地址<input :value="address" readonly /></label></div>
            <div v-if="validation && !frozen">
              <h3>确认发送</h3><p v-if="!draft.replyTo">收件人：{{ draft.to }}</p><p v-else>使用原邮件的已核验回复地址。</p>
              <p>主题：{{draft.subject}}</p>
              <div v-if="outgoing"><strong>本次实际发送正文（HTML，附纯文本兼容版）</strong><MailHtmlBody :html="outgoing.html" :plain="outgoing.plain" outgoing /></div>
            </div>
            <template v-else>
              <template v-if="!draft.replyTo">
                <label>收件人<input v-model="draft.to" :disabled="!!frozen" required placeholder="多个地址用逗号分隔" /></label>
                <MailFrequentContacts v-model="draft.to" :disabled="busy || !!frozen" />
                <label>主题<input v-model="draft.subject" :disabled="!!frozen" maxlength="250" required /></label>
              </template>
              <p v-else v-show="recipientOpen">回复「{{ draft.subject }}」；使用原信的回复地址，不能手改。</p>
              <MailComposeEditor :key="composeVersion" v-model="draft.body" v-model:rich="draft.rich" :disabled="!!frozen" />
              <DraftMailSignature v-if="!frozen" :signature="signature" :loading="signatureLoading" :error="signatureError" @remove="omitSignature" />
              <MailReplyQuote v-if="(quote || quoteHtml) && !frozen" :html="quoteHtml" :plain="quote" :attribution="quoteAttribution" @remove="clearQuote" />
            </template>
            <div class="greta-actions">
              <button v-if="validation && !frozen" type="button" @click="validation=false">返回编辑</button>
              <button v-if="!receipt" class="primary" :disabled="busy" type="submit">{{ frozen?'核对同一发送请求':validation?'确认发送':'下一步：确认发送' }}</button>
              <button v-else :disabled="busy" type="button" @click="checkReceipt">查看发送状态</button>
              <button v-if="receipt && ['accepted','failed'].includes(receipt.status)" type="button" @click="clearReceipt">写下一封</button>
            </div><p v-if="receipt" role="status">{{ labels[receipt.status] ?? '未知状态' }}</p>
            </div>
          </form>

        </div>
      </template>
    </ExmailWorkspace>
  </AuthenticatedLayout>
</template>
<style scoped>
.greta-dialog{display:grid;place-items:center;position:fixed;inset:0;z-index:10020;background:#142b2675;padding:12px}
.greta-form{width:min(565px,100%);max-height:92dvh;overflow:auto;background:#fff;color:#182723;border:1px solid #e1e9e4;border-radius:16px;display:grid;gap:10px;padding:16px}
.greta-form header,.greta-actions{display:flex;gap:8px;align-items:center;justify-content:space-between}.greta-form h2{font-size:20px;margin:0}.greta-form label{display:grid;gap:4px}.greta-form pre{white-space:pre-wrap;overflow-wrap:anywhere;max-height:180px;overflow:auto}
.greta-form button,.exmail-button{border:1px solid #e1e9e4;background:white;border-radius:7px;padding:5px 9px}.greta-form input,.greta-form textarea{border:1px solid #e1e9e4;border-radius:7px;padding:5px 9px}.greta-form .primary{background:#116354;color:#fff}.greta-form button:disabled{opacity:.55}
.greta-inline.greta-dialog{position:static;inset:auto;z-index:auto;background:none;padding:0;display:block;margin:12px 0}.greta-inline .greta-form{width:100%;max-height:none;border-radius:9px;padding:8px 10px}.greta-inline .greta-form h2{font-size:13px}.greta-inline .greta-recipient-line{border:none;text-align:left;width:100%}.greta-expanded .greta-form{width:min(850px,100%)}
</style>
