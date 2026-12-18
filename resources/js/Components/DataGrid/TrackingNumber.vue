<script setup lang="ts">
import { computed } from 'vue'
import { usePage } from '@inertiajs/vue3'
import { trackingLink, trackingParts, type TrackingRule } from '../../lib/trackingLinks'
import { writeReadonlyCellText } from './readonlyCellClipboard'
import { publishGlobalFeedback } from '../../lib/globalFeedback'
const props=defineProps<{value?:unknown;carrier?:unknown;row?:Record<string,unknown>;registry?:boolean;params?:{value?:unknown;data?:Record<string,unknown>;colDef?:{colId?:string}}}>()
const page=usePage()
const rules=computed(()=>((page.props as {trackingRules?:TrackingRule[]}).trackingRules??[]))
const parts=computed(()=>trackingParts(props.params?.value??props.value,{...props.params?.data,...props.row,...(props.carrier===undefined?{}:{tracking_carrier:props.carrier})},props.registry||props.params?.colDef?.colId==='of__shipments__tracking_number',rules.value))
const links=computed(()=>parts.value.map(p=>({...p,link:trackingLink(p.carrier,p.number,rules.value)})))
async function copy(number:string){
 const ok=await writeReadonlyCellText(number)
 publishGlobalFeedback({state:ok?'SUCCESS':'ERROR',title:ok?'已复制物流单号':'复制失败',message:ok?'':'剪切板不可用，请手动复制',copyable:false})
}
</script>
<template>
 <span v-if="links.length" class="erp-tracking-parts" data-grid-no-copy>
  <span v-for="(p,i) in links" :key="i" class="erp-tracking-part">
   <button type="button" class="erp-tracking-copy" :title="p.number+' · 点击复制'" :aria-label="'复制物流单号 '+p.number" @click.stop="copy(p.number)" @dblclick.stop>{{p.number}}</button>
   <a v-if="p.link" :href="p.link.url" target="_blank" rel="noopener noreferrer" :title="p.link.fallback?'通用物流查询（17TRACK）':'承运商官网查询'" :aria-label="(p.link.fallback?'通用物流查询 ':'官网物流查询 ')+p.number" class="erp-tracking-open" @click.stop @dblclick.stop>
    <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M13 5h6v6M19 5l-9 9M19 13v6H5V5h6"/></svg>
   </a>
  </span>
 </span>
 <span v-else>{{params?.value||value||'—'}}</span>
</template>
<style>
.erp-tracking-parts{display:inline-flex;align-items:center;gap:8px;max-width:100%;vertical-align:middle;min-width:0}
.erp-tracking-part{display:inline-flex;align-items:center;gap:8px;min-width:0;max-width:100%;flex:1 1 0}
.erp-tracking-copy{color:#2563eb;text-decoration:underline;background:none;border:0;padding:0;cursor:pointer;font:inherit;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.erp-tracking-open{color:#2563eb;display:inline-flex;align-items:center;justify-content:center;flex:0 0 22px;min-height:22px}
.erp-tracking-copy:focus-visible,.erp-tracking-open:focus-visible{outline:2px solid #2563eb;outline-offset:2px}
</style>
