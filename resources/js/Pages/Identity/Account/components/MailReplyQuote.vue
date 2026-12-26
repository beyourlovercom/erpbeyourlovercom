<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { forwardPlainBody } from '../mailWorkspacePresentation'
import MailHtmlBody from './MailHtmlBody.vue'

const props = withDefaults(defineProps<{ html?: string; plain?: string; attribution: string; confirm?: boolean; forward?: boolean }>(), {
    html: '', plain: '', confirm: false,
})
const emit = defineEmits<{ remove: [] }>()
const expanded = ref(false)
const hasQuote = computed(() => props.confirm ? Boolean(props.plain) : Boolean(props.html || props.plain))
watch(hasQuote, value => { if (!value) expanded.value = false })
const plainBody = computed(() => props.forward && !props.confirm ? forwardPlainBody(props.plain,props.attribution) : props.plain.startsWith(props.attribution + '\n')
    ? props.plain.slice(props.attribution.length + 1) : props.plain)
function updateExpanded(event: Event) { expanded.value = (event.currentTarget as HTMLDetailsElement).open }
</script>
<template>
    <div v-if="hasQuote" class="reply-quote">
        <details @toggle="updateExpanded">
            <summary :aria-label="confirm ? '展开或收起实际发送的纯文本引用' : '展开或收起原邮件引用'">{{ confirm ? '查看发送引用（纯文本）' : '…' }}</summary>
            <div v-if="expanded" class="reply-quote-content">
                <p class="reply-attribution">{{ attribution }}</p>
                <!-- body_html is the same inert, bounded projection used in the reader,
                     not the original untrusted sender HTML. Never v-html this string. -->
                <MailHtmlBody v-if="html && !confirm" :html="html" :plain="plainBody || null" />
                <pre v-else>{{ plainBody }}</pre>
                <small v-if="html && !confirm" class="reply-quote-note">发送时保留原格式引用；原邮件图片与附件不会自动附带。</small>
            </div>
        </details>
        <button v-if="!confirm" type="button" @click="emit('remove')">移除引用</button>
    </div>
</template>
<style scoped>
.reply-quote{display:flex;justify-content:space-between;gap:8px;align-items:flex-start;margin:6px 0}
.reply-quote details{flex:1;min-width:0}
.reply-quote>button{white-space:nowrap;border:1px solid #e1e9e4;border-radius:6px;background:white;color:#52645d;font:inherit;font-size:12px;padding:4px 8px}
.reply-quote summary{cursor:pointer;color:#435e55;font-size:12px}
.reply-quote-content{padding:6px 0 6px 8px;border-left:2px solid #e1e9e4;min-width:0}
.reply-attribution{color:#52645d;font-size:12px;margin:0 0 7px;overflow-wrap:anywhere}
.reply-quote pre{max-height:230px;overflow:auto;white-space:pre-wrap;overflow-wrap:anywhere;font:inherit;color:#52645d;margin:0}
.reply-quote-note{display:block;margin-top:6px;color:#687971;font-size:11px}
.reply-quote :deep(iframe){height:min(42vh,380px);min-height:180px}
</style>
