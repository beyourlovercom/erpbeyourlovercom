<script setup lang="ts">
import {computed} from 'vue'
type Row=Record<string,unknown>
type Action='lifecycle'|'supply'|'add_tag'
const props=defineProps<{params:{data?:Row;value?:unknown;action:Action;canOperate:boolean;activate:(row:Row,action:Action)=>void}}>()
const label=computed(()=>String(props.params.value??'—'))
const stopped=computed(()=>props.params.action==='lifecycle'&&['paused','discontinued','obsolete'].includes(String(props.params.data?.lifecycle_status)))
</script>
<template>
  <div class="tag-grid-cell">
    <button v-if="params.canOperate&&params.data" type="button" class="tag-grid-edit" :class="{stopped}" :title="label" :aria-label="'编辑'+({lifecycle:'生命周期',supply:'供应来源',add_tag:'经营标签'}[params.action])+' '+String(params.data.sku??'')" @click.stop="params.activate(params.data,params.action)"><span>{{label}}</span><span aria-hidden="true">✎</span></button>
    <span v-else class="tag-grid-read" :title="label" :class="{stopped}">{{label}}</span>
  </div>
</template>
<style scoped>
.tag-grid-cell{display:flex;align-items:center;height:100%;min-width:0}
.tag-grid-edit,.tag-grid-read{display:flex;align-items:center;gap:6px;max-width:100%;min-width:0;border:1px solid #dfe4e7;border-radius:5px;background:#f8faf9;padding:2px 6px;font-size:12px;color:#35534d;line-height:20px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.tag-grid-edit span:first-child{min-width:0;overflow:hidden;text-overflow:ellipsis}.tag-grid-edit{cursor:pointer}.tag-grid-edit:hover{border-color:#257b77}.stopped{background:#fde7e6;color:#a52a2a;border-color:#edb9b6}
</style>
