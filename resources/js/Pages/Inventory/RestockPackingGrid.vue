<script setup lang="ts">
import {computed} from 'vue'
import type {ColDef} from 'ag-grid-community'
import GlobalGrid from '../../Components/DataGrid/GlobalGrid.vue'
import GlobalGridCell from '../../Components/DataGrid/GlobalGridCell.vue'
type Row=Record<string,unknown>
const props=defineProps<{rows:Row[];editable?:boolean;copyable?:boolean;namespace:string}>()
const emit=defineEmits<{(event:'edit',cartonNo:number):void;(event:'remove',cartonNo:number):void;(event:'copy',cartonNo:number):void}>()
const fields=[['carton_no','Carton# 箱号',90],['sku','SKU',210],['description','Description 品名',280],['boxes','Boxes 箱数',95],['per_carton','Qua 每箱数量',110],['qty','QTY 整体数量',110],['weight_kg','G.W 毛重KG',110],['length_cm','长CM',85],['width_cm','宽CM',85],['height_cm','高CM',85],['cbm','体积CBM',100]] as const
const cols=computed<ColDef<Row>[]>(()=>[
 ...fields.map(([field,headerName,width])=>({colId:field,field,headerName,width,sortable:false,valueFormatter:({value}:{value:unknown})=>value==null?'':field==='cbm'?Number(value).toFixed(4):String(value)})),
 ...(props.editable?[{colId:'actions',headerName:'操作',width:props.copyable?230:135,minWidth:props.copyable?230:100,...(props.copyable?{pinned:'right' as const,lockPinned:true,filter:false,floatingFilter:false}:{}),sortable:false,cellRenderer:GlobalGridCell,cellRendererParams:{mode:'actions',actionsFor:(r:Row)=>r.carton_no==null?[]:[{label:'编辑',onClick:()=>emit('edit',Number(r.carton_no))},...(props.copyable?[{label:'复制此箱',onClick:()=>emit('copy',Number(r.carton_no))}]:[]),{label:'删除',danger:true,onClick:()=>emit('remove',Number(r.carton_no))}]}}]:[])
])
const totals=computed(()=>({boxes:props.rows.reduce((a,r)=>a+Number(r.boxes??0),0),qty:props.rows.reduce((a,r)=>a+Number(r.qty??0),0),weight:props.rows.length&&props.rows.every(r=>r.weight_kg!=null)?props.rows.reduce((a,r)=>a+Number(r.weight_kg),0).toFixed(3):null,cbm:props.rows.length&&props.rows.every(r=>r.cbm!=null)?props.rows.reduce((a,r)=>a+Number(r.cbm),0).toFixed(4):null}))
</script>
<template>
 <GlobalGrid :namespace="namespace" :column-settings-version="2" title="Packing List" :rows="rows" :columns="cols" :required-column-ids="['carton_no','sku','qty',...(editable?['actions']:[])]" :show-search="false" :default-pinned-left="1" :default-pinned-right="editable?1:0" :cell-text-selection="true"/>
 <div class="pl-totals">合计：{{totals.boxes}} 箱 · {{totals.qty}} 件<span v-if="totals.weight!==null"> · {{totals.weight}} kg</span><span v-if="totals.cbm!==null"> · {{totals.cbm}} CBM</span><span v-if="rows.some(r=>r.carton_no==null)"> · 有未分配装箱数量</span></div>
</template>
<style scoped>
.pl-totals{padding:8px 12px;font-weight:600;background:var(--byl-surface);border:1px solid var(--byl-border-subtle);border-top:0}
</style>
