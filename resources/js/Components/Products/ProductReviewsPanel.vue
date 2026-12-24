<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { Link } from '@inertiajs/vue3'
type Review={id:number;reviewer_alias:string;rating:number|null;original_content:string;reviewed_at:string|null;source_reference:string;audit_status:string;remote_status:string|null;verified_order_id:number|null}
const props=defineProps<{productId:number;managePath:string}>()
const records=ref<Review[]>([]), page=ref(1), last=ref(1), total=ref(0), loading=ref(false), error=ref('')
const states:Record<string,string>={pending:'待审核',verified_source:'来源已核验',rejected:'来源未通过',conflict:'冲突'}
const href=computed(()=>props.managePath+'?product_id='+props.productId)
let generation=0
async function load(n=1){
 const current=++generation;loading.value=true;error.value=''
 try{
  const response=await fetch('/products/'+props.productId+'/reviews?page='+n,{headers:{Accept:'application/json'}})
  if(!response.ok)throw new Error('读取失败')
  const data=await response.json()
  if(current!==generation)return
  if(!Array.isArray(data.data))throw new Error('响应格式错误')
  records.value=data.data;page.value=data.current_page;last.value=data.last_page;total.value=data.total
 }catch(e){if(current===generation)error.value='评价读取失败，请重试。'}finally{if(current===generation)loading.value=false}
}
onMounted(()=>load());watch(()=>props.productId,()=>load())
</script>
<template><article class="erp-form-card" role="tabpanel" tabindex="0"><div class="product-review-head"><div><h3>产品评价</h3><p>该商品历史评价、原文、来源及审核结果。共 {{total}} 条。</p></div><Link :href="href" class="mvp-button mvp-button-primary">管理 / 上传该产品评价</Link></div><p v-if="loading">加载中…</p><p v-else-if="error" role="alert">{{error}} <button @click="load()">重试</button></p><div v-else-if="records.length" class="product-review-table"><table class="mvp-table"><thead><tr><th>作者与星级</th><th>原始评价</th><th>来源</th><th>审核 / 官网</th></tr></thead><tbody><tr v-for="r in records" :key="r.id"><td>{{r.reviewer_alias}} · {{r.rating??'—'}}★<br/><small>{{r.reviewed_at??'—'}}</small></td><td class="original">{{r.original_content}}</td><td>{{r.source_reference}}</td><td>{{ states[r.audit_status]??r.audit_status }} / {{r.remote_status??'未发布'}}<br/><small>{{r.verified_order_id?'已核验订单':'未验证购买'}}</small></td></tr></tbody></table></div><p v-else class="mvp-empty">暂无历史评价记录；通过管理入口读取 Woo 原始评价或添加来源草稿。</p><div v-if="last>1" class="product-review-head"><button class="mvp-button" :disabled="page===1||loading" @click="load(page-1)">上一页</button><span>{{page}} / {{last}}</span><button class="mvp-button" :disabled="page===last||loading" @click="load(page+1)">下一页</button></div></article></template>
<style scoped>.product-review-head{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin:12px 0}.product-review-table{overflow:auto}.original{white-space:pre-wrap;overflow-wrap:anywhere;max-width:480px}.product-review-head p{color:#64748b}</style>
