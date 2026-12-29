<script setup lang="ts">
import { X } from 'lucide-vue-next'
import MailBody from '~/components/mail/MailBody.vue'
const props=defineProps<{accountId:string|null}>()
const emit=defineEmits<{saved:[],close:[]}>()
type Signature={key:string,mailbox:string,sender:string,html:string,text:string,revision:string}
const target=ref<Signature|null>(null),safe=ref(''),notice=ref(''),busy=ref(false)
async function load(){busy.value=true;try{const x=await $fetch<{signatures:Signature[]}>('/api/byl-signatures');target.value=x.signatures.find(s=>s.mailbox===props.accountId)??null;if(!target.value)notice.value='当前身份不允许修改签名。';else safe.value=target.value.html}catch{notice.value='签名服务暂不可用。'}finally{busy.value=false}}
async function preview(){const t=target.value;if(!t||busy.value)return;busy.value=true;try{const r=await $fetch<{html:string,text:string}>('/api/byl-signatures/'+t.key+'/preview',{method:'POST',body:{html:t.html,text:t.text}});safe.value=r.html;notice.value='已核对安全预览。'}catch{notice.value='无法预览，请核对内容。'}finally{busy.value=false}}
async function save(){const t=target.value;if(!t||busy.value)return;busy.value=true;try{target.value=await $fetch<Signature>('/api/byl-signatures/'+t.key,{method:'POST',body:{html:t.html,text:t.text,revision:t.revision}});safe.value=target.value.html;notice.value='原 ERP 签名已保存。';emit('saved')}catch{notice.value='保存失败或签名已被修改，请重新打开核对。'}finally{busy.value=false}}
watch(()=>props.accountId,load,{immediate:true})
</script>
<template>
  <div class="fixed inset-0 z-[70] grid place-items-center bg-black/30 p-4" role="dialog" aria-modal="true" aria-label="ERP 签名设置">
    <div class="koi-sheet max-h-[90vh] w-full max-w-[600px] overflow-y-auto rounded-2xl p-5 shadow-xl">
      <header class="mb-3 flex items-center justify-between"><h2 class="font-semibold">ERP 签名设置</h2><button aria-label="关闭签名设置" @click="emit('close')"><X class="size-5"/></button></header>
      <p class="mb-2 text-xs text-muted-foreground">与原 ERP 签名共用；发送时由原邮件服务应用签名，不重复插入正文。</p>
      <div v-if="target" class="grid gap-2">
        <p class="text-sm">{{target.sender}}</p>
        <label class="grid gap-1 text-xs">纯文本签名<textarea v-model="target.text" rows="4" class="rounded-lg border border-border bg-background p-2"/></label>
        <label class="grid gap-1 text-xs">HTML 签名<textarea v-model="target.html" rows="5" class="rounded-lg border border-border bg-background p-2 font-mono"/></label>
        <div class="rounded-lg border border-border p-2"><p class="mb-1 text-xs text-muted-foreground">安全预览（远程图片不会自动加载）</p><MailBody :html="safe" compact/></div>
        <div class="flex justify-end gap-2"><button class="rounded-lg border border-border px-3 py-2 text-xs" :disabled="busy" @click="preview">预览</button><button class="rounded-lg bg-primary px-3 py-2 text-xs text-primary-foreground" :disabled="busy" @click="save">保存签名</button></div>
      </div>
      <p v-if="notice" role="status" class="mt-2 text-sm text-muted-foreground">{{notice}}</p>
    </div>
  </div>
</template>
