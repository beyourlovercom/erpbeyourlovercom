<script setup lang="ts">
import FileDropInput from '../../../Components/Uploads/FileDropInput.vue'
import axios from 'axios'
import { computed, ref, watch } from 'vue'
import type { ColDef } from 'ag-grid-community'
import GlobalGridTemplates from '../../../Components/DataGrid/GlobalGridTemplates.vue'
import type { TemplateRow } from '../../../Components/DataGrid/GridTemplateCell'
type Row={id:string;name:string;invoice?:string;currency?:string;total?:string;shipping?:string;handling?:string;storage?:string;other?:string;other_categories?:Record<string,string>;source_checksum?:string;plan_checksum?:string;status:string;reason?:string;code?:string}
const props=defineProps<{warehousePath:string;warehouseCode:string;expanded?:boolean}>()
const emit=defineEmits<{imported:[];busy:[boolean]}>()
const files=ref<File[]>([]), rows=ref<Row[]>([]), selected=ref<string[]>([]), busy=ref(false), confirmed=ref(false), enabled=ref(false), error=ref('')
watch(busy,v=>emit('busy',v))
const base=computed(()=>props.warehousePath+'/costs/batch-import')
const asRow=(r:TemplateRow)=>r as unknown as Row
const ready=computed(()=>rows.value.filter(r=>r.status==='ready'&&selected.value.includes(r.id)))
const labels:Record<string,string>={ready:'可导入',already_applied:'已导入',duplicate:'重复原件',review:'待核对',applied:'已导入',noop:'已存在'}
const cols:ColDef<TemplateRow>[]=[{colId:'select',headerName:'选择',width:68,sortable:false,filter:false},{field:'name',headerName:'原始文件',width:245},{field:'invoice',headerName:'账单编号',width:190},{field:'currency',headerName:'币种',width:80},{field:'total',headerName:'应付金额',width:115},{field:'shipping',headerName:'运费',width:100},{field:'handling',headerName:'操作费',width:100},{field:'storage',headerName:'仓租',width:100},{field:'other',headerName:'其他',width:100},{colId:'status',headerName:'状态',width:160},{field:'reason',headerName:'原因',width:240}]
function pick(chosen:File[]){files.value=chosen;rows.value=[];selected.value=[];confirmed.value=false;error.value=''}
function msg(e:unknown){if(axios.isAxiosError(e)){const d=e.response?.data;return [d?.message||'操作未完成，请重试。',d?.code].filter(Boolean).join(' · ')}return '操作未完成，请重试。'}
async function preview(){if(!files.value.length||files.value.length>12)return;busy.value=true;error.value='';confirmed.value=false;try{const body=new FormData;files.value.forEach(f=>body.append('bills[]',f));const {data}=await axios.post(base.value+'/preview',body);rows.value=data.rows;enabled.value=data.apply_enabled;selected.value=rows.value.filter(r=>r.status==='ready').map(r=>r.id)}catch(e){error.value=msg(e)}finally{busy.value=false}}
function toggle(r:Row,checked:boolean){if(busy.value||r.status!=='ready')return;confirmed.value=false;selected.value=checked?[...new Set([...selected.value,r.id])]:selected.value.filter(x=>x!==r.id)}
async function apply(){if(!confirmed.value||!enabled.value||!ready.value.length)return;busy.value=true;error.value='';try{const {data}=await axios.post(base.value+'/apply',{selected:ready.value.map(r=>({id:r.id,source_checksum:r.source_checksum,plan_checksum:r.plan_checksum})),confirm:true});for(const result of data.rows){const r=rows.value.find(x=>x.id===result.id);if(r){r.status=result.status;r.code=result.code;r.reason=result.code?'未导入，请重新核对原件和预览：'+result.code:undefined}}selected.value=[];confirmed.value=false;if(data.rows.some((r:Row)=>r.status==='applied'||r.status==='noop'))emit('imported')}catch(e){error.value=msg(e)}finally{busy.value=false}}
</script>
<template>
 <details class="batch-bill" :open="expanded||undefined">
  <summary v-if="!expanded"><strong>批量导入原始结算账单</strong> <small>最多12份 · 逐文件校验</small></summary><summary v-else class="expanded-summary">选择原始 Excel（最多12份 XLSX）</summary>
  <div class="bill-controls"><FileDropInput :files="files" accept=".xlsx" multiple :max-files="12" :disabled="busy" @select="pick"/><button type="button" class="mvp-button" :disabled="busy||!files.length||files.length>12" @click="preview">生成批量预览（{{files.length}}）</button><span v-if="busy">处理中</span></div>
  <p v-if="error" class="bill-error" role="alert">{{error}}</p>
  <GlobalGridTemplates v-if="rows.length" :namespace="'grid.inventory.warehouse.batch-bill.v1.'+warehouseCode.toLowerCase()" title="原始账单预览" :rows="rows" :columns="cols" :required-column-ids="['select','name','status']" row-identity-key="id" cell-text-selection>
   <template #cell-select="{row}"><input type="checkbox" :aria-label="'选择 '+asRow(row).name" :checked="selected.includes(asRow(row).id)" :disabled="busy||asRow(row).status!=='ready'" @change="toggle(asRow(row),($event.target as HTMLInputElement).checked)"></template>
   <template #cell-status="{row}">{{labels[asRow(row).status]||asRow(row).status}}</template>
  </GlobalGridTemplates>
  <div v-for="r in rows.filter(x=>x.other_categories&&Object.keys(x.other_categories).length)" :key="r.id" class="bill-controls"><small>{{r.invoice}}：{{Object.entries(r.other_categories||{}).map(([k,v])=>k+' '+r.currency+' '+v).join(' · ')}}</small></div>
  <div v-if="rows.length" class="bill-controls"><label><input v-model="confirmed" type="checkbox" :disabled="busy"> 已核对所选账单的业务归属、币种、合计和其他费用</label><button class="mvp-button mvp-button-primary" type="button" :disabled="busy||!confirmed||!enabled||!ready.length" @click="apply">确认导入（{{ready.length}}）</button><small v-if="!enabled">正式导入授权未开启</small></div>
  <small v-if="warehouseCode==='FACTORY'">国内账单仅识别 B站007 小包直发工作表；国内快递、海外仓头程和其他工作表不计入本次客户直发费用。</small>
  <small>导入保留原文件和原始收费证据；不会在此步骤直接回填客户订单利润。</small>
 </details>
</template>
<style scoped>
.batch-bill{border:1px solid #dce3ec;border-radius:6px;padding:8px 12px;margin:8px 0;display:grid;gap:6px}.batch-bill summary{cursor:pointer}.expanded-summary{pointer-events:none;list-style:none}.expanded-summary::-webkit-details-marker{display:none}.batch-bill small{color:#64748b}.bill-controls{display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin:8px 0}.bill-error{color:#b91c1c}
</style>
