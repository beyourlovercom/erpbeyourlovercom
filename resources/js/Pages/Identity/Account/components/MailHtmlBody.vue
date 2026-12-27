<script setup lang="ts">
import { computed, ref } from 'vue'
const props = defineProps<{ html: string; plain?: string | null; outgoing?: boolean }>()
const plainMode = ref(false)
// Only the seven verified, static company signature PNG URLs. Normal inbound
// mail retains img-src data: (MIME CID projection) and never loads remote images.
const signatureIcons = ['email-icon01.png','email-icon02.png','email-icon03.png','email-icon04.png','email-icon05.png','email-icon06.png','email-icon07.png']
    .map(name=>'https://www.beyourlover.com/wp-content/uploads/2025/08/'+name).join(' ')
const imagePolicy = computed(()=>props.outgoing?'data: '+signatureIcons:'data:')
// The service allowlists body_html. A no-permissions iframe and CSP are an additional
// independent barrier: no scripts, origin, forms, popups, arbitrary external images or CSS.
const srcdoc = computed(() => '<!doctype html><html><head><meta charset="utf-8"><meta http-equiv="Content-Security-Policy" content="default-src &#39;none&#39;; script-src &#39;none&#39;; style-src &#39;unsafe-inline&#39;; img-src ' + imagePolicy.value + '; base-uri &#39;none&#39;; form-action &#39;none&#39;; frame-src &#39;none&#39;"><meta name="referrer" content="no-referrer"><style>html,body{margin:0;padding:0;overflow-wrap:anywhere}body{font:14px Arial,sans-serif;background:white;color:#242424}img{max-width:100%;height:auto}table{max-width:100%}a{pointer-events:none}</style></head><body>' + props.html + '</body></html>')
</script>
<template>
    <div class="mail-html-body">
        <div class="mail-html-toolbar"><button type="button" @click="plainMode = !plainMode">{{ plainMode ? '原格式' : '纯文本' }}</button><span v-if="!plainMode">{{outgoing?'本次正文图片与公司签名图标；其他外部图片与活动内容已隔离':'外部图片与活动内容已隔离'}}</span></div>
        <p v-if="plainMode" class="mail-html-plain">{{ plain || '（无纯文本正文）' }}</p>
        <iframe v-else title="邮件原格式正文" :tabindex="outgoing ? -1 : undefined" :inert="outgoing || undefined" sandbox="" referrerpolicy="no-referrer" :srcdoc="srcdoc"></iframe>
    </div>
</template>
<style scoped>
.mail-html-body {min-width:0}
.mail-html-toolbar {display:flex;gap:8px;align-items:center;margin:0 0 7px;color:#697a78;font-size:11px}
.mail-html-toolbar button {border:1px solid #d9e2de;background:#fff;color:#14695b;padding:3px 8px;border-radius:5px}
iframe {display:block;width:100%;height: min(65vh, 800px);min-height:320px;border:1px solid #e2e8e3;border-radius:4px;background:#fff}
.mail-html-plain {white-space:pre-wrap;overflow-wrap:anywhere;margin:0}
</style>
