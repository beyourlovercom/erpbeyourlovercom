<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { Link } from '@inertiajs/vue3'
import { safeTicketUrl } from './supportMailAssociation'
import { label as ticketStatusLabel } from '../../../Customers/Support/ticketWorkbenchLabels'
import type { MailTicketAssociation } from './exmailWorkspaceTypes'

type Ticket = { id: number; number?: string; ticketNumber?: string; subject?: string; status?: string; url?: string; orderNumber?: string }
type Suggestion = { orderNumber: string; basis: 'existing_reply_chain' | 'exact_order_number'; automatic: false;
    revision: number; canConfirm: boolean; requiresChoice: boolean; truncated: boolean; candidates: Ticket[] }
type Operation = 'list' | 'search' | 'confirm_candidate' | 'add' | 'remove' | 'replace'
const props = defineProps<{ messageId: string; manualOnly?: boolean; initialSnapshot?:MailTicketAssociation|null }>()
const emit = defineEmits<{ (event: 'changed'): void; (event: 'busy', value:boolean): void; (event:'association',value:MailTicketAssociation|null):void }>()
const links=ref<Ticket[]>([]), results=ref<Ticket[]>([]), suggestion=ref<Suggestion|null>(null)
const enabled=ref(false), canManage=ref(false), busy=ref(false), notice=ref(''), query=ref('')
const manual=ref(false), revision=ref(0)
let generation=0
let controller:AbortController|null=null
const candidates=computed(()=>suggestion.value?.candidates??[])
function rows(value:unknown):Ticket[]{
    if(!Array.isArray(value))return []
    return value.filter((row):row is Ticket=>row && Number.isSafeInteger(row.id) && row.id>0
        && (typeof row.number==='string'||typeof row.ticketNumber==='string'))
}
function readSuggestion(value:unknown):Suggestion|null {
    if(!value || typeof value!=='object')return null
    const item=value as Suggestion
    if(item.automatic!==false || !['existing_reply_chain','exact_order_number'].includes(item.basis)
        || !Number.isSafeInteger(item.revision) || item.revision!==revision.value
        || typeof item.orderNumber!=='string' || !item.orderNumber.trim())return null
    const valid=rows(item.candidates).filter(t=>!!safeTicketUrl(t.url))
    return valid.length ? {...item,candidates:valid} : null
}
function reset(){
    generation++;controller?.abort();controller=null
    links.value=[];results.value=[];suggestion.value=null
    enabled.value=false;canManage.value=false;busy.value=false;notice.value='';query.value='';manual.value=false;revision.value=0;emit('busy',false)
}
async function request(op:Operation, ticket?:Ticket, term?:string) {
    const message=props.messageId, stamp=generation
    if(!/^[a-f0-9]{32}$/.test(message)||busy.value)return
    const write=['confirm_candidate','add','remove','replace'].includes(op)
    const signal=write?undefined:(controller=new AbortController()).signal
    const before=revision.value
    busy.value=true;notice.value='';emit('busy',true)
    try{
        const response=await fetch('/exmail/support-triage/'+encodeURIComponent(message)+'/tickets',{
            method:'POST',credentials:'same-origin',signal,
            headers:{'Content-Type':'application/json','Accept':'application/json',
                'X-CSRF-TOKEN':document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content??''},
            body:JSON.stringify({op,revision:before,...(ticket?{ids:[ticket.id]}:{}),...(term?{query:term}:{})})
        })
        if(stamp!==generation||message!==props.messageId)return
        if(!response.ok)throw new Error(response.status===403?'当前账号没有关联工单权限。':response.status===409?'关联状态已变化，请刷新核对。':response.status===404 && props.manualOnly && op==='list'?'此邮件尚未进入 Support 工单关联记录（可能是较早的历史邮件）。暂不能关联，请稍后刷新；不会自动创建工单。':response.status===404?'当前邮件索引或候选尚不可用。':'工单读取或操作未完成，请重试。')
        const data=await response.json()
        if(stamp!==generation||message!==props.messageId)return
        if(!Array.isArray(data.tickets)||!Number.isSafeInteger(data.revision))throw new Error('工单返回状态无效，请刷新。')
        enabled.value=props.manualOnly ? data.manualLinksEnabled===true : data.suggestionsEnabled===true
        canManage.value=props.manualOnly ? enabled.value : data.canManageTickets===true
        revision.value=data.revision
        if(op==='search'){
            if(before!==revision.value){results.value=[];notice.value='关联已变化，刷新后再操作。';return}
            results.value=rows(data.tickets)
            if(!results.value.length)notice.value='没有匹配的工单。'
        }else{
            links.value=rows(data.tickets)
            results.value=[];manual.value=!!props.manualOnly && canManage.value && links.value.length===0;query.value=''
            suggestion.value=op==='list' && !props.manualOnly ? readSuggestion(data.suggestion):null
            emit('association',data as MailTicketAssociation)
            if(write){notice.value=op==='remove'?'已解除关联。':op==='replace'?'已改绑。':'已确认关联。';emit('changed')}
        }
    }catch(error){
        if(stamp===generation && message===props.messageId && !(error instanceof DOMException && error.name==='AbortError')){
            if(write)emit('association',null)
            notice.value=error instanceof Error?error.message:'工单读取失败，请重试。'
        }
    }finally{
        if(stamp===generation){busy.value=false;emit('busy',false)}
    }
}
watch(()=>props.messageId,()=>{
    reset()
    const data=props.initialSnapshot
    if(data){
        revision.value=data.revision;links.value=rows(data.tickets)
        enabled.value=data.suggestionsEnabled===true
        canManage.value=data.canManageTickets===true
        suggestion.value=readSuggestion(data.suggestion)
    }else if(data===undefined)void request('list')
},{immediate:true})
onBeforeUnmount(reset)
function confirmCandidate(row:Ticket){
    const value=suggestion.value
    if(!canManage.value || !value?.canConfirm || !value.candidates.some(t=>t.id===row.id)
        || !window.confirm('确认将此邮件关联到工单 '+(row.ticketNumber||row.number)+'？'))return
    void request('confirm_candidate',row,value.orderNumber)
}
function selectManual(row:Ticket) {
    if(!canManage.value||!row.orderNumber||!results.value.some(t=>t.id===row.id) || links.value.length>1)return
    const op=links.value.length===1?'replace':'add'
    if(window.confirm((op==='replace'?'改绑到':'关联到')+'工单 '+(row.number||row.ticketNumber)+'？'))void request(op,row,row.orderNumber)
}
function remove(row:Ticket){
    if(canManage.value&&window.confirm('解除此邮件和工单 '+row.number+' 的关联？不会删除邮件或工单。'))void request('remove',row)
}
</script>

<template>
  <section v-if="manualOnly || enabled || notice" class="ticket-suggestion" aria-label="相关工单">
    <div class="ticket-title"><strong>相关工单</strong><button type="button" :disabled="busy" @click="request('list')">刷新</button></div>
    <p v-if="manualOnly">仅关联已存在的工单，不创建新工单。</p>
    <p v-if="manualOnly && busy && !enabled" role="status">正在读取工单关联…</p>
    <p v-if="manualOnly && !busy && !enabled && !notice" role="status">当前账号或业务入口未启用工单关联。</p>
    <p v-if="notice" role="status">{{notice}}</p>
    <div v-for="row in links" :key="row.id" class="ticket-candidate">
      <Link v-if="safeTicketUrl(row.url)" :href="safeTicketUrl(row.url) || ''">{{row.number}}</Link><span v-else>{{row.number}}</span>
      <span v-if="row.subject">{{row.subject}}</span><span v-if="row.status">{{ticketStatusLabel(row.status)}}</span>
      <button v-if="canManage" type="button" :disabled="busy" @click="remove(row)">解除关联</button>
    </div>
    <template v-if="suggestion && !links.length">
      <p>推荐原因：{{suggestion.basis==='existing_reply_chain'?'邮件是已关联来信的回复（待人工核实）':'主题包含唯一匹配的完整订单号'}} · {{suggestion.orderNumber}}</p>
      <p v-if="suggestion.requiresChoice">找到多个未结工单，请选择。</p>
      <div v-for="row in candidates" :key="row.id" class="ticket-candidate">
        <Link v-if="safeTicketUrl(row.url)" :href="safeTicketUrl(row.url) || ''">{{row.ticketNumber}}</Link>
        <span>{{row.subject}}</span><span v-if="row.status">{{ticketStatusLabel(row.status)}}</span>
        <button v-if="canManage && suggestion.canConfirm" type="button" :disabled="busy" @click="confirmCandidate(row)">确认关联</button>
      </div>
      <p v-if="suggestion.truncated">仅显示前 20 条，请人工搜索核对。</p>
    </template>
    <p v-if="!links.length && !suggestion && enabled && !manual">暂无可靠推荐，可手工搜索。</p>
    <button v-if="canManage && links.length<=1 && !manual" type="button" :disabled="busy" @click="manual=true">{{links.length?'改绑工单':'手工关联'}}</button>
    <p v-if="links.length>1 && canManage">已有多个关联，请逐条解除后再改绑。</p>
    <form v-if="manual && canManage" class="ticket-search" @submit.prevent="query.trim() && request('search',undefined,query.trim())">
      <input v-model="query" aria-label="搜索订单编号" placeholder="输入部分或完整订单号"/>
      <button type="submit" :disabled="busy || !query.trim()">搜索</button>
      <button type="button" :disabled="busy" @click="manual=false;results=[]">取消</button>
    </form>
    <div v-if="manual && canManage">
      <div v-for="row in results" :key="row.id" class="ticket-candidate">
        <Link v-if="safeTicketUrl(row.url)" :href="safeTicketUrl(row.url)||''">{{row.number}}</Link><span v-else>{{row.number}}</span>
        <span>{{row.orderNumber}} · {{row.subject}}</span>
        <button type="button" :disabled="busy || !row.orderNumber" @click="selectManual(row)">{{links.length?'确认改绑':'确认关联'}}</button>
      </div>
    </div>
  </section>
</template>
<style scoped>
.ticket-suggestion{display:grid;gap:5px;padding:7px;border:1px solid #dce7de;background:#f4f8f5;border-radius:7px;flex:1 1 100%;min-width:0;font-size:12px}
.ticket-title,.ticket-candidate,.ticket-search{display:flex;align-items:center;gap:7px;flex-wrap:wrap}.ticket-title{justify-content:space-between}.ticket-suggestion p{margin:0;color:#52645d}.ticket-suggestion button{border:1px solid #cbd9d0;border-radius:5px;background:white;padding:3px 6px}.ticket-suggestion button:disabled{opacity:.5}.ticket-candidate span{overflow-wrap:anywhere}.ticket-search input{border:1px solid #cbd9d0;border-radius:5px;min-width:0;padding:4px}
</style>
