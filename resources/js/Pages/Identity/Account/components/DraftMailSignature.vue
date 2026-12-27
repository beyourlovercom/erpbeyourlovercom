<script setup lang="ts">
import { ref } from 'vue'
import MailHtmlBody from './MailHtmlBody.vue'
defineProps<{ signature:{html:string;text:string}|null; loading:boolean; error:string }>()
defineEmits<{remove:[]}>()
const expanded=ref(false)
function updateExpanded(event: Event) { expanded.value=(event.currentTarget as HTMLDetailsElement).open }
</script>
<template>
 <div v-if="signature?.html||loading||error" class="draft-signature">
  <div class="signature-head">
   <details @toggle="updateExpanded">
    <summary>发件签名<span v-if="signature?.html && !loading && !error">（已附加）</span></summary>
    <MailHtmlBody v-if="expanded && !loading && !error && signature?.html" :html="signature.html" :plain="signature.text" outgoing />
   </details>
   <button type="button" @click="$emit('remove')">{{loading||error?'本封不附签名':'移除签名'}}</button>
  </div>
  <p v-if="loading">正在读取当前发件身份的签名…</p>
  <p v-else-if="error" role="alert">{{error}}</p>
 </div>
</template>
<style scoped>
.draft-signature{border:1px solid #dce6df;border-radius:7px;padding:8px;background:#f8faf8;margin:6px 0;font-size:12px}
.signature-head{display:flex;justify-content:space-between;align-items:flex-start;gap:8px}
.signature-head details{flex:1;min-width:0}.signature-head summary{cursor:pointer;color:#435e55;line-height:24px;font-weight:600}.signature-head summary span{font-weight:400;color:#17633f}
.signature-head button{border:1px solid #dce4dd;background:white;border-radius:5px;padding:4px 8px;font-size:12px;flex-shrink:0}
.draft-signature p{margin:4px 0 0}.draft-signature :deep(iframe){min-height:110px;height:150px}
</style>
