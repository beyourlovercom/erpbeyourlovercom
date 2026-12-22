<script setup lang="ts">
import MailHtmlBody from './MailHtmlBody.vue'
defineProps<{ signature:{html:string;text:string}|null; loading:boolean; error:string }>()
defineEmits<{remove:[]}>()
</script>
<template>
 <div v-if="signature?.html||loading||error" class="draft-signature">
  <div class="signature-head"><strong>发件签名</strong><button type="button" @click="$emit('remove')">{{loading||error?'本封不附签名':'移除签名'}}</button></div>
  <p v-if="loading">正在读取当前发件身份的签名…</p>
  <p v-else-if="error" role="alert">{{error}}</p>
  <MailHtmlBody v-else-if="signature?.html" :html="signature.html" :plain="signature.text" outgoing />
 </div>
</template>
<style scoped>
.draft-signature{border:1px solid #dce6df;border-radius:7px;padding:8px;background:#f8faf8;margin:6px 0;font-size:12px}
.signature-head{display:flex;justify-content:space-between;align-items:center;margin-bottom:5px}.signature-head button{border:1px solid #dce4dd;background:white;border-radius:5px;padding:4px 8px;font-size:12px}
.draft-signature :deep(iframe){min-height:110px;height:150px}
</style>
