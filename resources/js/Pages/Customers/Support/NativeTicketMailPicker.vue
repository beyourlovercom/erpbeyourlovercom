<script setup lang="ts">
import {ref,onBeforeUnmount} from 'vue'
import axios from 'axios'
const props=defineProps<{ticketId?:number;audience?:string;canOperate?:boolean}>()
const emit=defineEmits<{linked:[]}>()
type Box={id:string;address:string}
const boxes=ref<Box[]>([]), threads=ref<string[]>([]), messages=ref<{id:string}[]>([])
const mailbox=ref(''),thread=ref(''),message=ref(''),status=ref(''),busy=ref(false)
const preview=ref<{subject:string;from:string;to:string;text:string}|null>(null)
const truncated=ref(false)
let revision=0
onBeforeUnmount(()=>revision++)
const url='/ticket-os/mail/inbox'
async function load(level:'boxes'|'threads'|'messages'|'preview'){
 const rev=++revision;busy.value=true;status.value='';preview.value=null
 if(level==='boxes'){boxes.value=[];mailbox.value='';thread.value='';threads.value=[];messages.value=[]}
 if(level==='threads'){threads.value=[];thread.value='';messages.value=[];message.value=''}
 if(level==='messages'){messages.value=[];message.value=''}
 if((level==='threads'&&!mailbox.value)||(level==='messages'&&!thread.value)||(level==='preview'&&!message.value)){busy.value=false;return}
 try{
  const params=level==='boxes'?{}:level==='threads'?{mailbox_ref:mailbox.value}:level==='messages'?{mailbox_ref:mailbox.value,thread_ref:thread.value}:{mailbox_ref:mailbox.value,thread_ref:thread.value,message_ref:message.value}
  const {data}=await axios.get(url,{params})
  if(rev!==revision)return
  if(level==='boxes')boxes.value=data.mailboxes
  if(level==='threads')threads.value=data.threads
  if(level==='messages'){messages.value=data.messages;truncated.value=data.truncated===true}
  if(level==='preview')preview.value=data
 }catch{if(rev===revision){status.value='邮件读取失败或权限已变更，请重新读取。';boxes.value=[];threads.value=[];messages.value=[];mailbox.value='';thread.value='';message.value=''}}
 finally{if(rev===revision)busy.value=false}
}
async function link(){
 if(!props.ticketId||!props.audience||!mailbox.value||!thread.value||!preview.value||busy.value)return
 const rev=++revision;busy.value=true;status.value=''
 try{await axios.post('/ticket-os/'+props.ticketId+'/mail',{mailbox_ref:mailbox.value,thread_ref:thread.value,audience:props.audience})
 if(rev===revision){status.value='已关联会话。';emit('linked')}}
 catch{if(rev===revision){status.value='未关联：权限、用途冲突或邮件服务不可用。';preview.value=null}}
 finally{if(rev===revision)busy.value=false}
}
</script>
<template>
<div class="native-picker">
<button type="button" class="erp-btn erp-btn-secondary" :disabled="busy" @click="load('boxes')">读取已授权邮箱</button>
<label v-if="boxes.length">邮箱<select v-model="mailbox" aria-label="邮箱" class="erp-select" :disabled="busy" @change="load('threads')"><option value="">选择邮箱</option><option v-for="b in boxes" :key="b.id" :value="b.id">{{b.address}}</option></select></label>
<label v-if="threads.length">会话（首批候选，非时间排序）<select v-model="thread" aria-label="会话（首批候选，非时间排序）" class="erp-select" :disabled="busy" @change="load('messages')"><option value="">选择会话</option><option v-for="t in threads" :key="t" :value="t">{{t}}</option></select></label>
<label v-if="messages.length">邮件<select v-model="message" aria-label="邮件" class="erp-select" :disabled="busy" @change="load('preview')"><option value="">选择邮件核对</option><option v-for="m in messages" :key="m.id" :value="m.id">{{m.id}}</option></select></label>
<p v-if="truncated&&messages.length">仅展示50条邮件，尚未实现完整翻页。</p>
<div v-if="preview" class="native-preview"><strong>{{preview.subject}}</strong><p>发件人：{{preview.from}}</p><p>收件人：{{preview.to}}</p><pre>{{preview.text}}</pre><button v-if="ticketId&&canOperate" type="button" class="erp-btn erp-btn-primary" :disabled="busy" @click="link">确认关联至当前工单及当前邮件对象</button><p v-else>请在目标工单的沟通记录中核对并关联；不自动识别客户或新建工单。</p></div>
<p role="status">{{status}}</p>
</div>
</template>
<style scoped>.native-picker{display:grid;gap:7px;text-align:left}.native-picker label{display:grid;gap:4px}.native-preview{border:1px solid #dfe5e7;padding:8px;border-radius:5px;overflow-wrap:anywhere}.native-preview pre{white-space:pre-wrap;max-height:240px;overflow:auto;font:inherit}.native-picker p{font-size:12px}</style>
