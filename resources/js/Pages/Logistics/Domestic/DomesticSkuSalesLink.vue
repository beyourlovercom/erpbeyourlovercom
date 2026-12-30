<script setup lang="ts">
import {writeReadonlyCellText} from '../../../Components/DataGrid/readonlyCellClipboard'
import {publishGlobalFeedback} from '../../../lib/globalFeedback'
const props=defineProps<{sku:string;url?:string|null}>()
async function copy(){
  if(!props.url)return
  const ok=await writeReadonlyCellText(props.url)
  publishGlobalFeedback(ok
    ?{state:'SUCCESS',title:'复制成功',message:'产品销售链接已复制到剪贴板',copyable:false}
    :{state:'ERROR',title:'复制失败',message:'浏览器无法写入剪贴板，请重试'})
}
</script>
<template>
  <button v-if="url" type="button" class="domestic-sales-link" :title="'复制 '+sku+' 的网站销售链接'"
    :aria-label="'复制 '+sku+' 的网站销售链接'" data-testid="copy-product-sales-link" data-grid-no-copy
    @pointerdown.stop @mousedown.stop @click.stop="copy" @dblclick.stop @keydown.stop>
    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M10 13a5 5 0 0 0 7 .5l4-4a5 5 0 0 0-7-7l-2 2M14 11a5 5 0 0 0-7-.5l-4 4a5 5 0 0 0 7 7l2-2"/></svg>
  </button>
  <span v-else class="domestic-sales-link-unavailable" title="暂无已核实的网站销售链接" aria-label="暂无已核实的网站销售链接"></span>
</template>
<style>
button.domestic-sales-link{display:inline-flex;align-items:center;justify-content:center;width:22px;height:22px;padding:0;border:0;background:transparent;color:#64748b;cursor:pointer;vertical-align:middle;flex:none}
button.domestic-sales-link:hover,button.domestic-sales-link:focus-visible{color:#0f766e;background:#ecfdf5;border-radius:4px}
.domestic-sales-link-unavailable::before{content:"·";color:#94a3b8;font-size:12px;margin-left:3px}
.domestic-sales-sku-pair{display:inline-flex;align-items:center;gap:2px;white-space:nowrap;flex:none}
</style>
