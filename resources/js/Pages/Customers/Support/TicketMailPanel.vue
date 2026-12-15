<script setup lang="ts">
import {computed,ref,watch,onBeforeUnmount} from 'vue'
import axios from 'axios'
import NativeTicketMailPicker from './NativeTicketMailPicker.vue'
import {Link} from '@inertiajs/vue3'
const props=defineProps<{canOperate:boolean;ticketId?:number;mailIntegration?:boolean}>()
const audiences=[{key:'customer',name:'客户邮件'},{key:'factory',name:'工厂邮件'},{key:'warehouse',name:'仓库邮件'}] as const
type Audience=typeof audiences[number]['key']
const selected=ref<Audience>('customer')
const drafts=ref<Record<Audience,string>>({customer:'',factory:'',warehouse:''})
const current=computed(()=>audiences.find(a=>a.key===selected.value)?.name)
const panel=ref<'conversation'|'log'>('conversation')
const links=ref<{id:number;audience:string;mailbox_ref:string;thread_ref:string}[]>([])
const available=ref(false), error=ref(''), busy=ref(false)
const opened=ref<number|null>(null), messageIds=ref<{id:string}[]>([])
const body=ref<{subject:string;from:string;to:string;text:string}|null>(null)
let rev=0
function clear(){rev++;busy.value=false;body.value=null;opened.value=null;messageIds.value=[];links.value=[];available.value=false;error.value=''}
watch(selected,clear)
onBeforeUnmount(clear)
async function refresh(){clear();const n=rev;busy.value=true
 try{const {data}=await axios.get('/ticket-os/'+props.ticketId+'/mail');if(n!==rev)return;available.value=data.available===true;links.value=available.value?data.links:[];if(!available.value)error.value='邮件服务暂不可用'}
 catch{if(n===rev)error.value='邮件服务暂不可用'}
 finally{if(n===rev)busy.value=false}
}
async function read(id:number,message?:string){const n=++rev;busy.value=true;body.value=null;if(!message)messageIds.value=[];opened.value=id
 try{const {data}=await axios.get('/ticket-os/'+props.ticketId+'/mail/'+id,{params:message?{message_ref:message}:{}});if(n!==rev)return;if(message)body.value=data;else messageIds.value=data.messages}
 catch{if(n===rev){clear();error.value='邮件权限已变更或服务不可用，请重新读取。'}}
 finally{if(n===rev)busy.value=false}
}
</script>
<template>
<article class="erp-form-card ticket-mail-panel">
<div class="mail-header"><h2 class="erp-form-card-title">沟通记录</h2><span class="offline">{{mailIntegration?'Mail Center 隔离接口':'Mail Center 待接入'}}</span></div>
<div class="ticket-tabs" role="group" aria-label="会话与日志"><button v-for="t in [{key:'conversation',name:'会话记录'},{key:'log',name:'处理日志'}] as const" :key="t.key" type="button" :class="{active:panel===t.key}" :aria-pressed="panel===t.key" @click="panel=t.key">{{t.name}}</button></div>
<template v-if="panel==='conversation'">
<div class="ticket-tabs audience" role="group" aria-label="邮件对象"><button v-for="a in audiences" :key="a.key" type="button" :class="{active:selected===a.key}" :aria-pressed="selected===a.key" @click="selected=a.key">{{a.name}}</button></div>
<div v-if="!mailIntegration" class="empty-state"><strong>尚未读取{{current}}</strong><p>等待正式会话授权 API。当前没有可确认的邮件记录，不展示模拟邮件为真实记录。</p><Link href="/ticket-os?view=mail">打开邮件收件箱</Link></div>
<div v-if="mailIntegration&&ticketId" class="native-panel">
<button type="button" class="erp-btn erp-btn-secondary" :disabled="busy" @click="refresh">读取当前工单关联会话</button>
<p v-if="error" role="status">{{error}}</p>
<div v-for="l in links.filter(x=>x.audience===selected)" :key="l.id">
<button type="button" class="erp-btn erp-btn-secondary" :disabled="busy" @click="read(l.id)">查看会话 {{l.thread_ref}}</button>
<div v-if="opened===l.id"><button v-for="m in messageIds" :key="m.id" type="button" class="erp-btn erp-btn-secondary" :disabled="busy" @click="read(l.id,m.id)">邮件 {{m.id}}</button><div v-if="body"><strong>{{body.subject}}</strong><p>{{body.from}} → {{body.to}}</p><pre class="mail-body">{{body.text}}</pre></div></div></div>
<p v-if="available&&!links.some(x=>x.audience===selected)">当前对象暂无授权关联会话。</p>
<NativeTicketMailPicker v-if="canOperate" :key="selected" :ticket-id="ticketId" :audience="selected" :can-operate="canOperate" @linked="refresh"/>
</div>
<div class="composer"><label>收件人 <span class="muted">待 Mail Center 授权确认</span></label>
<textarea v-model="drafts[selected]" :disabled="!canOperate" aria-label="邮件回复草稿" class="erp-textarea" rows="4" maxlength="10000" :placeholder="'编辑'+current+'回复草稿（仅当前页面）'"/>
<p class="muted">对象分别保留临时草稿，不跨会话复制；切换工单或离开页面后不保存。尚不支持真实附件、草稿同步、发送。</p>
<div class="mail-actions"><button type="button" class="erp-btn erp-btn-secondary" disabled>＋ 附件</button><button type="button" class="erp-btn erp-btn-secondary" :disabled="!canOperate||!drafts[selected]" @click="drafts[selected]=''">清空草稿</button><button type="button" class="erp-btn erp-btn-primary" disabled>发送邮件（待接入）</button></div></div>
</template>
<div v-else class="empty-state"><strong>处理日志</strong><p>真实内部备注及责任归因记录见本工单对应区域。完整跨模块事件时间线待接口确认，不生成模拟审计事件。</p></div>
</article>
</template>
<style scoped>
.mail-header,.mail-actions{display:flex;align-items:center;gap:8px;flex-wrap:wrap}.mail-header{justify-content:space-between}.offline{font-size:12px;color:#946119;background:#f8f0df;border-radius:4px;padding:4px 8px}.ticket-tabs{display:flex;gap:3px;flex-wrap:wrap;border-bottom:1px solid #dfe5e7;margin:8px 0}.ticket-tabs button{border:0;background:transparent;padding:9px 10px;color:inherit;cursor:pointer;border-bottom:2px solid transparent}.ticket-tabs button.active{border-bottom-color:#7861bd;color:#6651a4;font-weight:600}.empty-state{border:1px dashed #dfe5e7;border-radius:6px;padding:20px 12px;text-align:center;margin:10px 0;color:#52626e}.empty-state p{margin:6px 0}.composer{border-top:1px solid #dfe5e7;padding-top:10px;display:grid;gap:8px}.muted{font-size:12px;color:#6b7280}.mail-actions{justify-content:flex-end}
.native-panel{display:grid;gap:8px}.mail-body{white-space:pre-wrap;overflow-wrap:anywhere;max-height:240px;overflow:auto;font:inherit}</style>
