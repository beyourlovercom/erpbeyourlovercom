<script setup lang="ts">
import { onMounted, onBeforeUnmount, ref, watch } from 'vue'
import { serializeComposeBody, type ComposeAttachment } from '../mailComposeBody'

const props=defineProps<{modelValue:string; rich:string; files?:ComposeAttachment[]; allowAttachments?:boolean; allowInlineImages?:boolean; disabled?:boolean; forwardedCount?:number}>()
const emit=defineEmits<{ 'update:modelValue':[string]; 'update:rich':[string]; 'update:files':[ComposeAttachment[]]; 'update:reading':[boolean] }>()
const editor=ref<HTMLDivElement|null>(null), picker=ref<HTMLInputElement|null>(null), error=ref(''), dragging=ref(false), loading=ref(false)
let lastRange:Range|null=null
const currentFiles=()=>props.files||[]
function previewHtml(html:string){
    const doc=document.createElement('template');doc.innerHTML=html
    for(const img of doc.content.querySelectorAll('img')){
        const cid=img.getAttribute('src')?.replace(/^cid:/,'')
        const item=currentFiles().find(f=>f.cid===cid)
        if(!item?.preview){img.remove();continue}
        img.src=item.preview
        img.dataset.cid=item.cid!
    }
    return doc.innerHTML
}
function restore(){
    if(!editor.value)return
    if(props.rich){
        const html=previewHtml(props.rich), template=document.createElement('template');template.innerHTML=html
        const body=template.content.firstElementChild
        // The serialized outer wrapper and its root div are deterministic; edit their children directly.
        const inner=body?.firstElementChild
        editor.value.innerHTML=inner?.tagName==='DIV'?inner.innerHTML:html
    }
    else editor.value.textContent=props.modelValue
}
onMounted(restore)
onBeforeUnmount(()=>{emit('update:reading',false)})
function remember(){
    const s=window.getSelection()
    if(s?.rangeCount&&editor.value?.contains(s.anchorNode))lastRange=s.getRangeAt(0).cloneRange()
}
function focusSelection(){
    editor.value?.focus()
    const s=window.getSelection()
    if(!s)return
    if(lastRange&&editor.value?.contains(lastRange.commonAncestorContainer)){s.removeAllRanges();s.addRange(lastRange)}
    else if(editor.value){const r=document.createRange();r.selectNodeContents(editor.value);r.collapse(false);s.removeAllRanges();s.addRange(r)}
}
function update(items=currentFiles()){
    if(!editor.value)return
    const result=serializeComposeBody(editor.value,items)
    emit('update:modelValue',result.plain)
    emit('update:rich',result.rich)
    const remaining=items.filter(f=>!f.cid||result.cids.has(f.cid))
    if(remaining.length!==currentFiles().length||items!==currentFiles())emit('update:files',remaining)
    remember()
}
function format(command:string,value?:string){
    if(props.disabled||loading.value)return
    focusSelection()
    document.execCommand(command,false,value)
    update()
}
function insertText(text:string){
    focusSelection()
    const s=window.getSelection()
    if(!s?.rangeCount)return
    const r=s.getRangeAt(0);r.deleteContents()
    const node=document.createTextNode(text);r.insertNode(node);r.setStartAfter(node);r.collapse(true);s.removeAllRanges();s.addRange(r)
    update()
}
function withinLimit(files:ComposeAttachment[]){
    return files.length+(props.forwardedCount||0)<=8 && files.reduce((n,f)=>n+f.file.size,0)<=5242880
}
function addFiles(newFiles:File[]){
    if(!props.allowAttachments){error.value='当前发件通道尚不支持附件或内联图片。';return}
    if(props.disabled||loading.value||!newFiles.length)return
    const items=[...currentFiles(),...newFiles.map(file=>({file}))]
    if(!withinLimit(items)){error.value='附件与正文图片合计最多 8 件、5 MB；未添加本批文件。';return}
    error.value='';emit('update:files',items)
}
function choose(e:Event){
    const input=e.target as HTMLInputElement
    addFiles(Array.from(input.files||[]));input.value=''
}
function drop(e:DragEvent){
    dragging.value=false
    if(e.dataTransfer?.files.length)addFiles(Array.from(e.dataTransfer.files))
    else if(!props.disabled)insertText(e.dataTransfer?.getData('text/plain')||'')
}
function remove(item:ComposeAttachment){
    if(props.disabled||loading.value)return
    if(item.cid)editor.value?.querySelectorAll('img[data-cid]').forEach(img=>{if((img as HTMLElement).dataset.cid===item.cid)img.remove()})
    update(currentFiles().filter(f=>f!==item))
}
function readFile(file:File){return new Promise<string>((resolve,reject)=>{const r=new FileReader();r.onload=()=>resolve(String(r.result));r.onerror=reject;r.readAsDataURL(file)})}
async function paste(e:ClipboardEvent){
    e.preventDefault()
    if(props.disabled||loading.value)return
    remember()
    const imageFiles=Array.from(e.clipboardData?.files||[])
    if(!imageFiles.length){
        const text=e.clipboardData?.getData('text/plain')||''
        if(/<img\b/i.test(e.clipboardData?.getData('text/html')||''))error.value='剪贴板未提供可嵌入的图片文件；请复制图片本身，不使用网页远程图片。'
        if(text)insertText(text)
        return
    }
    if(!props.allowInlineImages){error.value='当前发件通道尚不支持正文图片，请使用已支持的邮箱发送。';return}
    if(imageFiles.some(f=>!['image/png','image/jpeg','image/gif'].includes(f.type))){error.value='粘贴只支持 PNG、JPEG、GIF 正文图片；其他文件可用回形针上传。';return}
    if(!withinLimit([...currentFiles(),...imageFiles.map(file=>({file}))])){error.value='附件与正文图片合计最多 8 件、5 MB；未添加本批图片。';return}
    loading.value=true;emit('update:reading',true);error.value=''
    try{
        const additions=await Promise.all(imageFiles.map(async(file)=>({file,cid:'byl-'+crypto.randomUUID().replaceAll('-','')+'@inline.local',preview:await readFile(file)})))
        if(!editor.value||props.disabled)return
        focusSelection()
        const s=window.getSelection();if(!s?.rangeCount)return
        const r=s.getRangeAt(0);r.deleteContents()
        for(const item of additions){
            const img=document.createElement('img');img.src=item.preview;img.dataset.cid=item.cid;img.alt=item.file.name
            const space=document.createTextNode(' ')
            r.insertNode(img);r.setStartAfter(img);r.collapse(true);r.insertNode(space);r.setStartAfter(space);r.collapse(true)
        }
        s.removeAllRanges();s.addRange(r)
        update([...currentFiles(),...additions])
    }catch{error.value='图片读取失败，未添加，请重试。'}
    finally{loading.value=false;emit('update:reading',false)}
}
watch(()=>props.disabled,()=>{if(props.disabled)lastRange=null})
</script>
<template>
    <div class="compose-editor" :class="{dragging}" @dragover.prevent="dragging=true" @dragleave.self="dragging=false" @drop.prevent="drop">
        <div class="editor-label">正文</div>
        <div class="compose-tools" role="toolbar" aria-label="正文格式">
            <button type="button" title="加粗" aria-label="加粗" :disabled="disabled||loading" @mousedown.prevent @click="format('bold')"><b>B</b></button>
            <button type="button" title="斜体" aria-label="斜体" :disabled="disabled||loading" @mousedown.prevent @click="format('italic')"><i>I</i></button>
            <button type="button" title="下划线" aria-label="下划线" :disabled="disabled||loading" @mousedown.prevent @click="format('underline')"><u>U</u></button>
            <button type="button" title="无序列表" aria-label="无序列表" :disabled="disabled||loading" @mousedown.prevent @click="format('insertUnorderedList')">•≡</button>
            <button type="button" title="有序列表" aria-label="有序列表" :disabled="disabled||loading" @mousedown.prevent @click="format('insertOrderedList')">1≡</button>
            <label class="editor-color" title="字体颜色"><span>A</span><input type="color" value="#126354" aria-label="字体颜色" :disabled="disabled||loading" @mousedown="remember" @change="format('foreColor',($event.target as HTMLInputElement).value)" /></label>
            <button type="button" title="清除格式" aria-label="清除格式" :disabled="disabled||loading" @mousedown.prevent @click="format('removeFormat')">Tx</button>
            <span class="toolbar-divider" aria-hidden="true"></span>
            <button type="button" :title="allowAttachments?'添加附件':'当前发件通道尚不支持附件'" aria-label="添加附件" :disabled="disabled||loading||!allowAttachments" @click="picker?.click()">📎</button>
            <input v-if="allowAttachments" ref="picker" type="file" multiple hidden aria-label="选择附件" @change="choose" />
        </div>
        <div ref="editor" class="compose-editor-body" role="textbox" aria-label="正文" aria-multiline="true" :contenteditable="!disabled" @input="update()" @keyup="remember" @mouseup="remember" @blur="remember" @paste="paste"></div>
        <div v-if="currentFiles().length" class="compose-files">
            <span v-for="(item,index) in currentFiles()" :key="item.cid||index" class="compose-file">{{item.cid?'🖼':'📎'}} {{item.file.name}} ({{Math.ceil(item.file.size/1024)}} KB)<button type="button" :disabled="disabled||loading" :aria-label="'移除 '+item.file.name" @click="remove(item)">×</button></span>
        </div>
        <small v-if="allowAttachments">支持拖拽文件<span v-if="allowInlineImages">，粘贴 PNG/JPEG/GIF 到正文</span><span v-else>；当前暂未启用正文图片</span>；总计最多 8 件、5 MB。</small>
        <small v-else>当前发件通道暂不支持附件或正文图片；可正常发送富文本。</small>
        <small v-if="loading" role="status">正在读取图片…</small>
        <p v-if="error" class="compose-error" role="alert">{{error}}</p>
    </div>
</template>
<style scoped>
.compose-editor{min-width:0;border-radius:7px}.editor-label{font-size:12px;margin-bottom:4px}.compose-tools{display:flex;align-items:center;flex-wrap:wrap;gap:3px;border:1px solid #e1e9e4;border-bottom:0;border-radius:7px 7px 0 0;padding:4px;background:#f8faf9}.compose-tools button,.editor-color{border:0;border-radius:4px;background:transparent;min-width:28px;height:28px;padding:3px 6px;color:#182723;cursor:pointer;display:inline-flex;align-items:center;justify-content:center;font-size:13px}.compose-tools button:hover,.editor-color:hover{background:#e3efe9}.editor-color input{width:20px!important;height:20px!important;padding:0!important;border:0!important;background:transparent!important;cursor:pointer}.toolbar-divider{height:18px;border-left:1px solid #d9e4dc;margin:0 2px}.compose-tools input[hidden]{display:none}.compose-editor-body{min-height:112px;max-height:38vh;overflow:auto;border:1px solid #e1e9e4;border-radius:0 0 7px 7px;padding:8px;white-space:pre-wrap;overflow-wrap:anywhere;background:#fff;color:#182723;outline:none}.compose-editor-body:focus{border-color:#77af98}.compose-editor-body :deep(img){max-width:100%;max-height:320px;height:auto}.compose-editor-body :deep(ul){list-style:disc;padding-left:24px}.compose-editor-body :deep(ol){list-style:decimal;padding-left:24px}.dragging{outline:2px dashed #166354;outline-offset:3px}.compose-files{display:flex;flex-wrap:wrap;gap:4px;padding-top:5px}.compose-file{max-width:100%;overflow-wrap:anywhere;font-size:11px;background:#eef5f1;border-radius:5px;padding:3px 5px}.compose-file button{border:0;background:transparent;margin-left:5px;color:#52645d}.compose-editor small{display:block;font-size:11px;color:#65776d;margin:4px 0}.compose-error{font-size:12px;color:#a03830;margin:4px 0}
</style>
