<script setup lang="ts">
import { computed } from 'vue'
type Option={id:number;label:string;code:string}
type Source={warehouse_id:number;warehouse_name:string|null;review_status:string;shipment_status:string;tracking_number:string|null}
type Params={
  data:{id:number}; options:Option[]
  source:(id:number)=>Source|undefined
  busy:(id:number)=>boolean
  canReview:boolean; view:string
  save:(id:number,warehouseId:number)=>Promise<unknown>
}
const props=defineProps<{params:Params}>()
const id=computed(()=>Number(props.params.data.id))
const row=computed(()=>props.params.source(id.value))
const eligible=computed(()=>props.params.canReview&&(props.params.view==='exceptions'||row.value?.review_status==='pending')
  &&row.value?.shipment_status==='pending'&&!row.value.tracking_number)
async function update(event:Event){
  const select=event.target as HTMLSelectElement
  const next=Number(select.value)
  const previous=row.value?.warehouse_id
  select.value=String(previous??'')
  if(!eligible.value||props.params.busy(id.value)||!props.params.options.some(o=>o.id===next)||next===previous)return
  await props.params.save(id.value,next)
  select.value=String(row.value?.warehouse_id??'')
}
</script>
<template>
  <select v-if="eligible" class="oversea-review-warehouse-select"
    :aria-label="'发货仓库 '+id" :title="row?.warehouse_name??''"
    :value="row?.warehouse_id" :disabled="params.busy(id)" @change.stop="update" @click.stop @mousedown.stop>
    <option v-for="option in params.options" :key="option.id" :value="option.id">{{option.label}}</option>
  </select>
  <span v-else :title="row?.warehouse_name??''">{{row?.warehouse_name??'—'}}</span>
</template>
<style scoped>
.oversea-review-warehouse-select{width:100%;min-width:0;height:27px;border:1px solid #cbd5e1;border-radius:4px;background:white;color:#334155;font-size:12px;padding:2px 4px;cursor:pointer}
.oversea-review-warehouse-select:disabled{opacity:.6;cursor:wait}
.oversea-review-warehouse-select:focus{outline:2px solid #99ddd0;outline-offset:0}
</style>
