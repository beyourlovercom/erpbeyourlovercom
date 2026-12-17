<script setup lang="ts">
import {ref} from 'vue'

const props=withDefaults(defineProps<{
    files?: readonly File[]
    accept?: string
    multiple?: boolean
    maxFiles?: number
    maxBytes?: number
    disabled?: boolean
    label?: string
}>(),{files:()=>[],label:'选择文件'})
const emit=defineEmits<{select:[files:File[]]}>()
const picker=ref<HTMLInputElement|null>(null)
const dragDepth=ref(0),error=ref('')
const expected=(file:File)=>{
    const rules=(props.accept||'').toLowerCase().split(',').map(s=>s.trim()).filter(Boolean)
    const name=file.name.toLowerCase(),type=file.type.toLowerCase()
    return !rules.length||rules.some(rule=>rule.startsWith('.')?name.endsWith(rule):rule.endsWith('/*')?type.startsWith(rule.slice(0,-1)):type===rule)
}
function fail(message:string){error.value=message;emit('select',[])}
function select(files:File[]){
    if(props.disabled||!files.length)return
    error.value=''
    const count=props.multiple?props.maxFiles:1
    if(count&&files.length>count){fail(count===1?'一次只能选择一个文件。':'一次最多选择 '+count+' 个文件。');return}
    const unsupported=files.find(file=>!expected(file))
    if(unsupported){fail('不支持该文件格式：'+unsupported.name);return}
    const limit=props.maxBytes
    const oversized=limit&&files.find(file=>file.size>limit)
    if(oversized&&limit){fail('文件超过 '+(limit/1048576)+' MiB：'+oversized.name);return}
    emit('select',files)
}
function pick(event:Event){
    const target=event.target as HTMLInputElement
    select(Array.from(target.files??[]))
    target.value=''
}
function isFiles(event:DragEvent){
    return !!event.dataTransfer&&Array.from(event.dataTransfer.types||[]).includes('Files')
}
function enter(event:DragEvent){
    if(!isFiles(event))return
    event.preventDefault()
    if(!props.disabled)dragDepth.value++
}
function over(event:DragEvent){
    if(!isFiles(event))return
    event.preventDefault()
    if(event.dataTransfer)event.dataTransfer.dropEffect=props.disabled?'none':'copy'
}
function leave(event:DragEvent){if(isFiles(event))dragDepth.value=Math.max(0,dragDepth.value-1)}
function drop(event:DragEvent){
    dragDepth.value=0
    if(!isFiles(event))return
    event.preventDefault()
    if(props.disabled||!event.dataTransfer)return
    if(Array.from(event.dataTransfer.items??[]).some(item=>item.webkitGetAsEntry?.()?.isDirectory)){
        fail('请拖入文件，不支持拖入文件夹。');return
    }
    select(Array.from(event.dataTransfer.files??[]))
}
function clear(){error.value='';emit('select',[])}
</script>

<template>
    <div class="file-drop" :class="{'file-drop--active':dragDepth>0&&!disabled}" @dragenter="enter" @dragover="over" @dragleave="leave" @drop="drop">
        <div class="file-drop__actions">
            <span>{{ multiple?'拖拽文件到这里':'拖拽单个文件到这里' }}</span>
            <input ref="picker" type="file" class="file-drop__sr" :aria-label="label" tabindex="-1" :accept="accept" :multiple="multiple" :disabled="disabled" @change="pick">
            <button type="button" :disabled="disabled" @click="picker?.click()">{{ label }}</button>
            <button v-if="files.length" type="button" :disabled="disabled" @click="clear">清除</button>
        </div>
        <p v-if="error" class="file-drop__error" role="alert">{{error}}</p>
        <div v-if="files.length" aria-live="polite">
            <ul class="file-drop__names"><li v-for="(file,index) in files" :key="index">{{file.name}}</li></ul>
        </div>
    </div>
</template>

<style scoped>
.file-drop{min-width:0;max-width:100%;padding:10px 12px;border:1px dashed #9baec4;border-radius:8px;background:#f8fbfd;color:#425873;overflow-wrap:anywhere}
.file-drop--active{border-color:#087968;background:#edf9f5;outline:1px solid #087968}
.file-drop__actions{display:flex;align-items:center;flex-wrap:wrap;gap:6px 10px;font-size:12px}
.file-drop button{background:#fff;border:1px solid #b7c6d3;border-radius:6px;color:#223850;padding:5px 10px}
.file-drop button:disabled{opacity:.55}
.file-drop__sr{position:absolute;width:1px;height:1px;clip-path:inset(50%);white-space:nowrap;overflow:hidden}
.file-drop__error{margin:6px 0 0;color:#9b1c1c;font-size:12px}
.file-drop__names{font-size:12px;margin:6px 0 0;padding-inline-start:16px;max-height:100px;overflow:auto}
</style>
