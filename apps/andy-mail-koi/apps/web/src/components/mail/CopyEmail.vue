<script setup lang="ts">
const props=defineProps<{email?:string|null,label?:string|null}>()
const notice=ref('')
let timer:number|undefined
const exact=computed(()=>{const e=props.email||'';return /^[^\s@<>;,]+@[^\s@<>;,]+\.[^\s@<>;,]+$/.test(e)&&e.length<=254?e:''})
async function copy(){
 if(!exact.value)return
 const value=exact.value
 let ok=false
 try{if(navigator.clipboard&&window.isSecureContext){await navigator.clipboard.writeText(value);ok=true}}catch{}
 if(!ok){
  const active=document.activeElement as HTMLElement|null
  const box=document.createElement('textarea');box.value=value;box.readOnly=true
  box.style.cssText='position:fixed;left:-9999px;top:0;opacity:0'
  document.body.append(box)
  try{box.focus();box.select();ok=document.execCommand('copy')}catch{}finally{box.remove();active?.focus({preventScroll:true})}
 }
 if(exact.value!==value)return
 notice.value=ok?'已复制':'复制失败'
 clearTimeout(timer);timer=window.setTimeout(()=>notice.value='',1400)
}
watch(exact,()=>{clearTimeout(timer);notice.value=''})
onBeforeUnmount(()=>clearTimeout(timer))
</script>
<template>
  <span v-if="exact" class="relative inline-flex min-w-0 max-w-full align-baseline">
    <button type="button" class="min-w-0 max-w-full truncate text-left text-inherit hover:underline focus-visible:underline focus-visible:outline focus-visible:outline-1" :title="'点击复制 '+exact" :aria-label="'复制邮箱 '+exact" @click.stop.prevent="copy" @keydown.stop>{{label || exact}}</button>
    <span v-if="notice" role="status" class="pointer-events-none absolute left-0 top-full z-30 whitespace-nowrap rounded bg-neutral-800 px-1.5 py-0.5 text-[10px] text-white shadow">{{notice}}</span>
  </span>
  <span v-else>{{label || email}}</span>
</template>
