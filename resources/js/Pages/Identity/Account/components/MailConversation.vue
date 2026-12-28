<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import MailHtmlBody from './MailHtmlBody.vue'
import {splitConversationQuote} from './mailConversationQuote'
import type {ConversationCard,ConversationBody} from './mailConversationTypes'
const props=withDefaults(defineProps<{heading?:string;ariaLabel?:string;defaultExpand?:boolean;anchor:string;entries:ConversationCard[];bodies:Record<string,ConversationBody>;busyIds:string[];errors:Record<string,string>;base:string;canReply:boolean;canForward?:boolean;canReplyAll?:boolean;replyAllExcluded?:string[];complete:boolean;hasMore:boolean;loading:boolean}>(),{heading:'邮件会话',ariaLabel:'邮件会话',defaultExpand:true})
const emit=defineEmits<{expand:[id:string];reply:[id:string];forward:[id:string];replyAll:[id:string];more:[]}>()
const opened=ref<string[]>([])
const quoteOpened=ref<string[]>([])
const displayed=computed(()=>Object.fromEntries(Object.entries(props.bodies).map(([id,body])=>[id,splitConversationQuote(body)])))
let previousLatest=''
const sorted=computed(()=>[...props.entries].sort((a,b)=>(a.sort_at||Date.parse(a.date_header||'')/1000||0)-(b.sort_at||Date.parse(b.date_header||'')/1000||0)||a.id.localeCompare(b.id)))
watch(()=>props.anchor,()=>{opened.value=[];quoteOpened.value=[];previousLatest=''},{immediate:true})
watch(()=>sorted.value.map(r=>r.id).join(','),()=>{
    const latest=sorted.value.at(-1)
    opened.value=opened.value.filter(id=>sorted.value.some(r=>r.id===id))
    if(props.defaultExpand&&latest&&latest.id!==previousLatest){opened.value=[latest.id,...opened.value.filter(id=>id!==latest.id&&id!==previousLatest)];emit('expand',latest.id);previousLatest=latest.id}
},{immediate:true})
function toggle(id:string){if(opened.value.includes(id)){opened.value=opened.value.filter(x=>x!==id);return}opened.value=[...opened.value,id];emit('expand',id)}
function toggleQuote(id:string,event:Event){const open=(event.currentTarget as HTMLDetailsElement).open;quoteOpened.value=open?[...new Set([...quoteOpened.value,id])]:quoteOpened.value.filter(x=>x!==id)}
function retry(id:string){emit('expand',id)}
function date(row:ConversationCard){if(row.time_source==='unknown')return '时间待核实';const ms=row.sort_at?row.sort_at*1000:Date.parse(row.date_header||'');return Number.isFinite(ms)&&ms>0?new Date(ms).toLocaleString('zh-CN',{timeZone:'Asia/Shanghai'})+(row.time_source==='provider_internaldate'?' · 腾讯接收':''):'时间待核实'}
function attachment(id:string,part:number){return /^[a-f0-9]{32}$/.test(id)&&Number.isInteger(part)&&part>=0?props.base+'/messages/'+id+'/attachments/'+part:undefined}
</script>
<template>
<section class="mail-conversation" :aria-label="ariaLabel">
    <header class="conversation-heading"><strong>{{ heading }} · {{ entries.length }} 封{{ hasMore?'（还有更多）':'' }}</strong><small v-if="!complete">仅显示当前已同步、可核实的邮件；历史或部分关系未完整确认。</small></header>
    <button v-if="hasMore" type="button" class="exmail-button" :disabled="loading" @click="emit('more')">加载更早邮件</button>
    <article v-for="row in sorted" :key="row.id" class="conversation-card" :class="{'conversation-sent':row.folder==='sent'}">
        <div class="conversation-row">
            <button type="button" class="conversation-toggle" :aria-expanded="opened.includes(row.id)" @click="toggle(row.id)">
                <span>{{ opened.includes(row.id)?'▾':'▸' }} {{ row.folder==='sent'?'已发送':'来信' }} · {{ bodies[row.id]?.subject || row.subject || '（无主题）' }}</span>
                <time>{{ date(row) }}</time>
                <small v-if="row.from||row.to||bodies[row.id]?.from||bodies[row.id]?.to">{{ row.folder==='sent'?'收件人：'+(row.to||bodies[row.id]?.to||''):(row.from||bodies[row.id]?.from||'') }}</small>
            </button>
            <button v-if="row.folder==='inbox'&&canReply" type="button" class="exmail-button" @click="emit('reply',row.id)">回复此封</button>
            <button v-if="row.folder==='inbox'&&canReplyAll&&bodies[row.id]?.reply_all_addresses?.some(a=>!replyAllExcluded?.includes(a.toLowerCase())&&a.toLowerCase()!==bodies[row.id]?.reply_target?.toLowerCase())" type="button" class="exmail-button" @click="emit('replyAll',row.id)">回复全部</button>
            <button v-if="row.folder==='inbox'&&canForward" type="button" class="exmail-button" @click="emit('forward',row.id)">转发</button>
        </div>
        <div class="conversation-badges">
            <span v-if="row.unread===true">✉ 未读</span><span v-else-if="row.unread===false&&row.folder==='inbox'">▱ 已读</span>
            <span v-if="row.files">📎 {{ row.files }} 个附件</span><span v-if="row.reply_accepted_at||row.accepted_at">↩ {{ row.folder==='sent'&&row.accepted_at?'已发送 · SMTP 接受':'已回复' }}</span>
            <span v-for="order in row.orders" :key="order.id">订单 {{ order.number }}</span><span v-if="row.relation?.includes('order')">订单关联</span><span v-if="row.relation?.includes('support_ticket')">工单关联</span><span v-if="row.origin==='search'">当前搜索命中</span>
            <span v-if="row.forward_accepted_at">↪ 已转发</span><span v-if="row.send_pending">◷ 待确认</span><span v-if="row.send_failed">! 发送失败</span>
        </div>
        <div v-if="opened.includes(row.id)" class="conversation-body">
            <p v-if="busyIds.includes(row.id)" role="status">读取邮件…</p>
            <p v-else-if="errors[row.id]">{{ errors[row.id] }} <button class="exmail-button" type="button" @click="retry(row.id)">重试</button></p>
            <template v-else-if="bodies[row.id]">
                <p v-if="row.job_id" class="conversation-note">SMTP 已接受，不代表对方已收到。</p>
                <MailHtmlBody v-if="displayed[row.id].html" :html="displayed[row.id].html" :plain="displayed[row.id].plain" :outgoing="!!row.job_id" />
                <p v-else-if="bodies[row.id].text!=null" class="conversation-plain">{{ displayed[row.id].plain }}</p>
                <p v-else>正文尚未同步或未保留。</p>
                <details v-if="displayed[row.id].quoteHtml||displayed[row.id].quotePlain" class="conversation-quote" @toggle="toggleQuote(row.id,$event)">
                    <summary>… 展开原邮件引用</summary>
                    <template v-if="quoteOpened.includes(row.id)">
                    <MailHtmlBody v-if="displayed[row.id].quoteHtml" :html="displayed[row.id].quoteHtml" :plain="displayed[row.id].quotePlain" :outgoing="!!row.job_id" />
                    <p v-else class="conversation-plain">{{displayed[row.id].quotePlain}}</p>
                    </template>
                </details>
                <div v-if="!row.job_id&&bodies[row.id].attachments?.length" class="conversation-attachments">
                    <strong>附件</strong><a v-for="a in bodies[row.id].attachments" :key="a.part" :href="attachment(row.id,a.part)" class="exmail-button" download>↓ {{ a.name }}</a>
                </div>
            </template>
            <p v-else>正文尚未读取。</p>
        </div>
    </article>
</section>
</template>
<style scoped>
.mail-conversation{display:grid;gap:.65rem;margin:.75rem 0}.conversation-heading{display:flex;flex-direction:column;gap:.25rem}.conversation-heading small,.conversation-note{color:#667085}.conversation-card{border:1px solid #dbe1e8;border-radius:8px;overflow:hidden;background:#fff}.conversation-sent{border-left:3px solid #7763bf}.conversation-row{display:flex;align-items:center;flex-wrap:wrap;gap:.5rem;padding:.65rem}.conversation-toggle{border:0;background:none;flex:1;min-width:0;text-align:left;display:grid;gap:.2rem;cursor:pointer}.conversation-toggle span,.conversation-toggle small{overflow-wrap:anywhere}.conversation-toggle time,.conversation-toggle small{font-size:.78rem;color:#667085}.conversation-badges{display:flex;flex-wrap:wrap;gap:.6rem;padding:0 .75rem .5rem;color:#475467;font-size:.78rem}.conversation-body{padding:.75rem;border-top:1px solid #e5e7eb;background:#fafafa;overflow-wrap:anywhere}.conversation-plain{white-space:pre-wrap}.conversation-quote{border-left:2px solid #dbe1e8;padding-left:8px;margin-top:8px}.conversation-quote summary{cursor:pointer;color:#52645d;font-size:.78rem}.conversation-attachments{display:flex;align-items:center;flex-wrap:wrap;gap:.5rem;margin-top:.65rem}
</style>
