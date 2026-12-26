<script setup lang="ts">
import { ref,watch,onBeforeUnmount } from 'vue'
type Candidate={id:number;number:string;customer:string|null;date:string|null;status:string}
const props=defineProps<{modelValue:number|string;disabled?:boolean;includeChildren?:boolean}>()
const emit=defineEmits<{(e:'update:modelValue',value:number|string):void;(e:'pending',value:boolean):void}>()
const query=ref(''),results=ref<Candidate[]>([]),selected=ref<Candidate>(),busy=ref(false),notice=ref('')
let generation=0, controller:AbortController|undefined
function clear(){generation++;controller?.abort();busy.value=false;selected.value=undefined;query.value='';results.value=[];notice.value='';emit('update:modelValue','');emit('pending',false)}
watch(()=>props.modelValue,value=>{if(value===''){selected.value=undefined}})
watch(query,value=>{generation++;controller?.abort();busy.value=false;results.value=[];notice.value='';emit('pending',!selected.value&&!!value.trim())})
async function search(){
 if(busy.value||query.value.trim().replace(/^#/,'').length<3)return
 const stamp=++generation
 controller?.abort();controller=new AbortController();busy.value=true;notice.value='';results.value=[]
 try{
  const response=await fetch('/ticket-os/orders/search',{method:'POST',credentials:'same-origin',signal:controller.signal,headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content??''},body:JSON.stringify({q:query.value.trim(),include_children:props.includeChildren===true})})
  if(!response.ok)throw Error('订单检索失败，请重试。')
  const data=await response.json()
  if(stamp!==generation)return
  results.value=Array.isArray(data.orders)?data.orders:[]
  if(!results.value.length)notice.value='未找到匹配订单。'
 }catch(e){if(stamp===generation)notice.value=e instanceof Error?e.message:'订单检索失败。'}
 finally{if(stamp===generation)busy.value=false}
}
function choose(row:Candidate){selected.value=row;emit('update:modelValue',row.id);emit('pending',false);results.value=[];notice.value=''}
onBeforeUnmount(()=>{generation++;controller?.abort()})
</script>
<template>
<div class="ticket-order-picker">
 <div v-if="selected" class="picked"><strong>{{selected.number}}</strong><span>{{selected.customer??''}} · {{selected.date??''}}</span><button type="button" class="erp-btn erp-btn-secondary" :disabled="disabled" @click="clear">清除</button></div>
 <template v-else>
 <div class="search-row"><input v-model="query" aria-label="搜索关联订单" placeholder="邮箱 / 部分订单号 / 物流单号" maxlength="100" class="erp-input" :disabled="disabled" @keydown.enter.prevent="search"><button type="button" class="erp-btn erp-btn-secondary" :disabled="disabled||busy||query.trim().replace(/^#/,'').length<3" @click="search">{{busy?'搜索中…':'搜索'}}</button></div>
 <p v-if="notice" role="status">{{notice}}</p>
 <div v-for="row in results" :key="row.id" class="picked"><span><strong>{{row.number}}</strong><small>{{row.customer??''}} · {{row.date??''}}</small></span><button type="button" class="erp-btn erp-btn-secondary" :disabled="disabled" @click="choose(row)">选择</button></div>
 </template>
</div>
</template>
<style scoped>
.ticket-order-picker{min-width:0;display:grid;gap:5px}.search-row,.picked{display:flex;align-items:center;gap:6px;flex-wrap:wrap}.search-row input{flex:1;min-width:0}.picked{justify-content:space-between;border:1px solid #dce5df;border-radius:5px;padding:6px;overflow-wrap:anywhere}.picked small{display:block;color:#68796f}
</style>
