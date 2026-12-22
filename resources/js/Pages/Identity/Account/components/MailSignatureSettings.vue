<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import axios from 'axios'
import MailHtmlBody from './MailHtmlBody.vue'
type Signature = { key:string; sender:string; mailbox:string; html:string; text:string; revision:string; canSend:boolean }
const rows=ref<Signature[]>([]), selected=ref(''), html=ref(''), plain=ref(''), busy=ref(false), message=ref(''), failure=ref(false)
const preview=ref<{html:string;text:string}|null>(null)
const mode=ref<'text'|'html'>('text')
const current=computed(()=>rows.value.find(r=>r.key===selected.value))
function reset(r?:Signature){html.value=r?.html||'';plain.value=r?.text||'';preview.value=r?{html:r.html,text:r.text}:null;message.value='';mode.value='text'}
watch(selected,()=>reset(current.value))
function dirty(){preview.value=null}
// Source edits invalidate the previously generated plain-text alternative.
// The existing server canonicalizer derives a matching alternative when text is blank.
function sourceEdited(){plain.value='';dirty()}
function usePlain(){html.value='';mode.value='text';dirty()}
async function load(){
    busy.value=true;failure.value=false
    try{const {data}=await axios.get('/mail/settings/signatures');rows.value=data.signatures||[];if(!rows.value.some(r=>r.key===selected.value))selected.value=rows.value[0]?.key||'';reset(current.value)}
    catch{failure.value=true;message.value='暂时无法获取已授权发件身份，请刷新重试。';rows.value=[];selected.value=''}
    finally{busy.value=false}
}
onMounted(load)
function paste(event:ClipboardEvent){
    const rich=event.clipboardData?.getData('text/html')||'', text=event.clipboardData?.getData('text/plain')||''
    if(!rich)return
    event.preventDefault();html.value=rich;plain.value=text;mode.value='html';dirty();message.value='已粘贴富文本，请先预览净化后的签名。'
}
async function inspect(){
    if(!current.value||busy.value)return
    busy.value=true;failure.value=false
    try{const {data}=await axios.post('/mail/settings/signatures/'+current.value.key+'/preview',{html:html.value,text:plain.value});preview.value={html:data.html,text:data.text};message.value='已生成安全预览；尚未保存。'}
    catch{failure.value=true;message.value='签名预览失败，请检查内容或重试。'}
    finally{busy.value=false}
}
async function save(){
    if(!current.value||!preview.value||busy.value)return
    busy.value=true;failure.value=false
    try{
        const {data}=await axios.post('/mail/settings/signatures/'+current.value.key,{...preview.value,revision:current.value.revision})
        rows.value=rows.value.map(r=>r.key===data.key?data:r)
        const editingMode=mode.value;reset(data);mode.value=editingMode;message.value='签名已保存；仅影响之后新建的邮件和回复。'
    }catch(e){
        failure.value=true;message.value=axios.isAxiosError(e)&&e.response?.status===409?'签名已被修改，请刷新并重新确认。':'签名未保存，请核对权限或重试。'
    }finally{busy.value=false}
}
function clear(){html.value='';plain.value='';preview.value={html:'',text:''};message.value='清空已准备好，请点击保存签名。'}
</script>
<template>
 <section class="signature-settings" id="mail-signatures" aria-label="发件签名">
  <header><h2>发件签名</h2><button type="button" @click="load" :disabled="busy">刷新</button></header>
  <p>按实际发件身份保存个人签名。可从腾讯企业邮箱「设置→个性签名」复制并粘贴，也可直接编辑 HTML 源码及行内样式。不会改动腾讯原签名；仅保留已验证的7个公司签名图标；其他外部图片、脚本等内容将被移除。</p>
  <p v-if="message" role="status" :class="{error:failure}">{{message}}</p>
  <p v-if="!rows.length&&!busy&&!failure">尚无可配置的已授权发件身份。</p>
  <template v-if="current">
   <label>发件身份 <select v-model="selected" :disabled="busy"><option v-for="r in rows" :key="r.key" :value="r.key">{{r.sender}}</option></select></label>
   <div class="signature-grid">
    <div>
     <div class="editor-modes" role="group" aria-label="签名编辑模式">
      <button type="button" :aria-pressed="mode==='text'" @click="mode='text'" :disabled="busy">文字 / 富文本粘贴</button>
      <button type="button" :aria-pressed="mode==='html'" @click="mode='html'" :disabled="busy">HTML 源码</button>
     </div>
     <template v-if="mode==='html'">
      <label>签名 HTML 源码<textarea v-model="html" rows="9" class="signature-code" @input="sourceEdited" aria-label="签名HTML" placeholder="&lt;div style=&quot;color:#116354&quot;&gt;Your signature&lt;/div&gt;" spellcheck="false" :disabled="busy" /></label>
      <p>支持安全的表格、链接、行内 CSS（含常用横向排列）及公司签名图标。点击预览查看实际发送效果；收件方可能选择屏蔽远程图片。</p>
     </template>
     <label>{{mode==='html'||html?'纯文本兼容版（留空自动生成）':'签名文字（也可直接粘贴腾讯富文本签名）'}}<textarea v-model="plain" :rows="mode==='html'?3:5" aria-label="签名文字" @input="dirty" @paste="paste" :disabled="busy" /></label>
     <p v-if="mode==='text'&&html">当前有 HTML 格式；修改此处只影响纯文本兼容版。可切换源码修改样式。</p>
     <button v-if="html" type="button" @click="usePlain" :disabled="busy">改用纯文本</button>
     <div class="actions"><button type="button" @click="clear" :disabled="busy">清空签名</button><button type="button" @click="inspect" :disabled="busy">预览签名</button><button type="button" class="primary" @click="save" :disabled="busy||!preview">保存签名</button></div>
    </div>
    <div class="signature-preview"><h3>实际发送预览</h3><MailHtmlBody v-if="preview?.html" :html="preview.html" :plain="preview.text" outgoing/><p v-else>{{preview?'（不附带签名）':'请先预览'}}</p></div>
   </div>
  </template>
 </section>
</template>
<style scoped>
.signature-settings{margin:12px 0;padding:14px;border:1px solid #dfe8e2;border-radius:10px;background:white;color:#263b32}
.signature-settings header{display:flex;justify-content:space-between;align-items:center}.signature-settings h2{font-size:16px;font-weight:700}.signature-settings h3{font-weight:600}
.signature-settings p{font-size:12px;color:#526b5f;margin:5px 0 10px}.signature-settings p.error{color:#a63333}
.signature-settings label{display:block;font-size:12px;color:#42584d;margin:8px 0}.signature-settings select,.signature-settings textarea{display:block;width:100%;max-width:100%;border:1px solid #d4e0da;border-radius:6px;padding:6px;background:#fff;margin:4px 0}
.signature-grid{display:grid;grid-template-columns:1fr 1fr;gap:14px}.signature-preview{padding:10px;background:#f7f9f7;border-radius:7px;min-width:0}.signature-preview :deep(iframe){min-height:150px;height:200px}
.editor-modes{display:flex;flex-wrap:wrap;gap:6px;margin:6px 0 10px}.signature-settings .editor-modes button[aria-pressed=true]{color:#fff;background:#116354;border-color:#116354}.signature-code{font-family:ui-monospace,SFMono-Regular,Consolas,monospace;resize:vertical}
.actions{display:flex;justify-content:flex-end;flex-wrap:wrap;gap:7px}.signature-settings button{border:1px solid #d4e0da;border-radius:6px;padding:5px 9px;font-size:12px;background:#fff}.signature-settings button.primary{color:#fff;background:#116354}.signature-settings button:disabled{opacity:.55}
@media(max-width:720px){.signature-grid{grid-template-columns:1fr}}
</style>
