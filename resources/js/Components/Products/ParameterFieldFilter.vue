<script setup lang="ts">
import { computed } from 'vue'
type Option={value:string;label:string}
type Control={label:string;options:Option[]}
const props=defineProps<{params:{controls:Control[];filterValue?:string;onServerFilter?:(v:string)=>void;isDisabled?:()=>boolean}}>()
const values=computed(()=> (props.params.filterValue??'').split('|'))
function choose(i:number,event:Event){
 if(props.params.isDisabled?.())return
 const next=props.params.controls.map((_,j)=>j===i?(event.target as HTMLSelectElement).value:values.value[j]??'')
 props.params.onServerFilter?.(next.some(Boolean)?next.join('|'):'')
}
</script>
<template>
 <div class="parameter-field-filter" @click.stop @mousedown.stop @keydown.stop>
  <select v-for="(control,i) in params.controls" :key="control.label" :aria-label="control.label+'筛选'" :title="control.label+'筛选'" :value="values[i]??''" :disabled="params.isDisabled?.()" @change="choose(i,$event)">
   <option value="">{{params.controls.length>1?(i===0?'产品重量':'运输重量')+'：全部':'全部'}}</option>
   <option v-for="option in control.options" :key="option.value" :value="option.value">{{option.label}}</option>
  </select>
 </div>
</template>
<style scoped>
.parameter-field-filter{display:flex;gap:4px;width:100%;min-width:0}
.parameter-field-filter select{flex:1;min-width:0;width:0;height:24px;padding:0 2px;border:1px solid #cbd5e1;border-radius:3px;background:#fff;color:#253146;font-size:11px}
</style>
