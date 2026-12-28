<script setup lang="ts">
import { computed, ref, watch, onBeforeUnmount } from 'vue'
import { explicitRemoteImage, localMailImages, remoteImageUrls } from '../mailSignatureImages'
const props = defineProps<{ html: string; plain?: string | null; outgoing?: boolean; disableRemote?:boolean }>()
const plainMode = ref(false)
const remote = computed(()=>props.outgoing||props.disableRemote?[]:remoteImageUrls(props.html))
const loaded=ref<Record<string,string>>({}),loading=ref(false),requested=ref(false),failures=ref(0)
let controller:AbortController|undefined
function reset(){controller?.abort();controller=undefined;loaded.value={};requested.value=false;loading.value=false;failures.value=0;plainMode.value=false}
watch(()=>props.html,reset)
onBeforeUnmount(()=>controller?.abort())
async function loadImages(){
    if(loading.value||requested.value||!remote.value.length)return
    requested.value=true;loading.value=true
    const current=new AbortController();controller=current
    const timer=window.setTimeout(()=>current.abort(),12000)
    let budget=1024*1024, failed=0
    for(const url of remote.value){
        if(current.signal.aborted)break
        try{const image=await explicitRemoteImage(url,current.signal,budget);if(current.signal.aborted)break;budget-=image.size;loaded.value={...loaded.value,[url]:image.data}}
        catch{failed++}
    }
    window.clearTimeout(timer)
    if(controller===current){failures.value=failed+(current.signal.aborted?1:0);loading.value=false}
}
// Never grant remote network access inside the email iframe, even for outgoing
// previews. Only fixed local raster bytes and explicitly fetched images render.
const srcdoc = computed(() => '<!doctype html><html><head><meta charset="utf-8"><meta http-equiv="Content-Security-Policy" content="default-src &#39;none&#39;; script-src &#39;none&#39;; style-src &#39;unsafe-inline&#39;; img-src data:; base-uri &#39;none&#39;; form-action &#39;none&#39;; frame-src &#39;none&#39;"><meta name="referrer" content="no-referrer"><style>html,body{margin:0;padding:0;overflow-wrap:anywhere}body{font:14px Arial,sans-serif;background:white;color:#242424}img{max-width:100%;height:auto}table{max-width:100%}a{pointer-events:none}</style></head><body>' + localMailImages(props.html,loaded.value) + '</body></html>')
</script>
<template>
    <div class="mail-html-body">
        <div class="mail-html-toolbar"><button type="button" @click="plainMode = !plainMode">{{ plainMode ? '恢复原格式' : '查看纯文本' }}</button><span v-if="!plainMode">公司签名图标与本地正文图片已安全显示；外部图片默认阻止</span><button v-if="!plainMode && remote.length && !requested" type="button" title="加载会向图片站点发出匿名请求，仍可能被对方识别" @click="loadImages">加载外部图片（{{remote.length}}）</button><span v-if="loading">加载中…</span><span v-else-if="failures">部分外部图片不可安全加载</span></div>
        <p v-if="plainMode" class="mail-html-plain">{{ plain || '（无纯文本正文）' }}</p>
        <iframe v-else title="邮件原格式正文" :tabindex="outgoing ? -1 : undefined" :inert="outgoing || undefined" sandbox="" referrerpolicy="no-referrer" :srcdoc="srcdoc"></iframe>
    </div>
</template>
<style scoped>
.mail-html-body {min-width:0}
.mail-html-toolbar {display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:0 0 7px;color:#697a78;font-size:11px}
.mail-html-toolbar button {border:1px solid #d9e2de;background:#fff;color:#14695b;padding:3px 8px;border-radius:5px}
iframe {display:block;width:100%;height: min(65vh, 800px);min-height:320px;border:1px solid #e2e8e3;border-radius:4px;background:#fff}
.mail-html-plain {white-space:pre-wrap;overflow-wrap:anywhere;margin:0}
</style>
