<script setup lang="ts">
import axios from 'axios'
import { computed, onMounted, reactive, ref } from 'vue'
import type { ColDef } from 'ag-grid-community'
import GlobalGridTemplates from '../DataGrid/GlobalGridTemplates.vue'
import type { TemplateRow } from '../DataGrid/GridTemplateCell'

type Input = Record<string, string | number | null | string[]>
type Snapshot = {revision:number;status:string;input:Input;derived:Record<string,number|boolean|null>;created_by:number;created_by_name?:string|null;updated_at:string|null}
type Row = {id:number;sku:string;name:string;barcode_69:string|null;master_dimensions_cm:(string|null)[];master_weight_kg:string|null;current:Snapshot|null;published:Snapshot|null}
type Pager = {current_page:number;last_page:number;per_page:number;total:number}
type Field = {key:string;label:string;type?:'text'|'number';integer?:boolean}
type Group = {id:string;label:string;fields:Field[];width:number}
const props = withDefaults(defineProps<{initialSku?:string}>(),{initialSku:''})
const groups:Group[] = [
  {id:'product_size',label:'产品尺寸 (mm)',width:230,fields:['length','width','height'].map((a,i)=>({key:'product_'+a+'_mm',label:['长','宽','高'][i]}))},
  {id:'net_weight',label:'净重 (kg)',width:110,fields:[{key:'net_weight_kg',label:'净重'}]},
  {id:'package_size',label:'包装尺寸 (mm)',width:230,fields:['length','width','height'].map((a,i)=>({key:'package_'+a+'_mm',label:['长','宽','高'][i]}))},
  {id:'color_box',label:'彩盒毛重 (kg)',width:130,fields:[{key:'color_box_gross_kg',label:'彩盒毛重'}]},
  {id:'layout',label:'装箱排列 (长×宽×高)',width:210,fields:['length','width','height'].map((a,i)=>({key:'layout_'+a,label:['长向','宽向','高向'][i],integer:true}))},
  {id:'carton_size',label:'外箱尺寸 (mm)',width:230,fields:['length','width','height'].map((a,i)=>({key:'carton_'+a+'_mm',label:['长','宽','高'][i]}))},
  {id:'flat_card',label:'平卡尺寸 (mm)',width:160,fields:[{key:'flat_card_length_mm',label:'长'},{key:'flat_card_width_mm',label:'宽'}]},
  {id:'material',label:'平卡材质',width:120,fields:[{key:'flat_card_material',label:'材质',type:'text'}]},
  {id:'layers',label:'平卡层数 (上/下)',width:150,fields:[{key:'flat_card_top',label:'上',integer:true},{key:'flat_card_bottom',label:'下',integer:true}]},
  {id:'weights',label:'预估重量 (内装 / 箱 kg)',width:190,fields:[{key:'estimated_contents_kg',label:'内装'},{key:'carton_auxiliary_kg',label:'箱及辅材'}]},
  {id:'barcode',label:'建议69码（如缺失）',width:190,fields:[{key:'proposed_barcode_69',label:'建议69码',type:'text'}]},
]
const allFields=groups.flatMap(g=>g.fields)
const q=ref(props.initialSku), status=ref(''), rows=ref<Row[]>([]), page=ref<Pager>({current_page:1,last_page:1,per_page:50,total:0})
const summary=ref({empty:0,draft:0,published:0})
const values=reactive<Record<number,Input>>({})
const dirty=reactive(new Set<number>())
const errors=reactive<Record<number,string>>({})
const busy=ref(false), message=ref(''), detail=ref<Row|null>(null), pasteOpen=ref(false), pasted=ref('')
const gridRows=computed<TemplateRow[]>(()=>rows.value.map(r=>({...r,status_label:statusLabel(r),designer:r.current?.created_by_name??(r.current?'#'+r.current.created_by:'—'),updated_at:r.current?.updated_at??'—'})))
const columns:ColDef<TemplateRow>[]=[
 {field:'sku',headerName:'SKU',width:120,pinned:'left'},
 {field:'name',headerName:'产品名称',width:230},
 {field:'status_label',headerName:'填写状态',width:120},
 ...groups.map(g=>({colId:g.id,headerName:g.label,width:g.width,sortable:false})),
 {field:'count',sortable:false,headerName:'每箱 PCS',width:105},
 {field:'gross',sortable:false,headerName:'预估整箱 kg',width:125},
 {field:'cbm',sortable:false,headerName:'CBM',width:100},
 {field:'barcode_69',headerName:'现有69码',width:170},
 {field:'designer',headerName:'设计人员',width:130},
 {field:'updated_at',headerName:'更新时间（北京时间）',width:185},
 {colId:'actions',headerName:'操作',width:112,pinned:'right'},
]
const statusLabel=(r:Row)=>r.current?.status==='design_ref'?'已提交':r.current?.status==='design_draft'?'填写中':'未填写'
const source=(id:number)=>values[id]??{}
function fieldValue(id:number,key:string):string|number {const v=source(id)[key];return typeof v==='number'||typeof v==='string'?v:''}
function change(id:number,key:string,value:string|number|null|string[]){if(!values[id])values[id]={};values[id][key]=value;dirty.add(id);delete errors[id]}
function fieldChanged(id:number,field:Field,e:Event){const v=(e.target as HTMLInputElement).value;change(id,field.key,v===''?null:field.type==='text'?v:Number(v))}
function derived(id:number){
 const a=source(id);const n=(key:string)=>a[key]===null||a[key]===undefined||a[key]===''?null:Number(a[key])
 const product=(keys:string[])=>{const nums=keys.map(n);return nums.some(v=>v===null||!Number.isFinite(v))?null:nums.reduce<number>((s,v)=>s*Number(v),1)}
 const count=product(['layout_length','layout_width','layout_height'])
 const dims=product(['carton_length_mm','carton_width_mm','carton_height_mm'])
 const inner=n('estimated_contents_kg'),tare=n('carton_auxiliary_kg')
 const warning=['length','width','height'].some(axis=>{const p=n('package_'+axis+'_mm'),l=n('layout_'+axis),c=n('carton_'+axis+'_mm');return p!==null&&l!==null&&c!==null&&p*l>c})
 return {count,gross:inner!==null&&tare!==null?Number((inner+tare).toFixed(4)):null,cbm:dims===null?null:Number((dims/1e9).toFixed(5)),warning}
}
function setNA(id:number,key:string,checked:boolean){
 const selected=Array.isArray(source(id).not_applicable)?[...source(id).not_applicable as string[]]:[]
 change(id,'not_applicable',checked?[...new Set([...selected,key])]:selected.filter(v=>v!==key))
}
function hasNA(id:number,key:string){return Array.isArray(source(id).not_applicable)&&(source(id).not_applicable as string[]).includes(key)}
function errorText(e:unknown){if(axios.isAxiosError(e)){const x=e.response?.data;return x?.errors?Object.values(x.errors).flat().join('；'):x?.message??'保存失败，请重试。'}return '操作失败，请重试。'}
async function load(p=1,force=false){
 if(busy.value)return
 if(!force&&dirty.size){message.value='请先保存当前修改，或点击放弃修改。';return}
 busy.value=true;message.value=''
 try{
   const {data}=await axios.get('/products/weight-evidence/design-data',{params:{q:q.value,status:status.value||undefined,page:p,per_page:page.value.per_page}})
   rows.value=data.page.data;page.value=data.page;summary.value=data.summary;dirty.clear()
   for(const key of Object.keys(values))delete values[Number(key)]
   for(const key of Object.keys(errors))delete errors[Number(key)]
   for(const r of rows.value)values[r.id]={...(r.current?.input??{})}
   if(detail.value)detail.value=rows.value.find(r=>r.id===detail.value?.id)??null
 }catch(e){message.value=errorText(e)}finally{busy.value=false}
}
async function save(publish:boolean,ids?:number[]){
 const selected=ids??[...dirty];if(!selected.length){message.value='请先填写或选择需要保存的参数。';return}
 busy.value=true;message.value='';let success=0,failed=0
 for(const id of selected){
   const r=rows.value.find(x=>x.id===id);if(!r)continue
   try{
     const {data}=await axios.post('/products/weight-evidence/design-data/'+id,{revision:r.current?.revision??null,input:source(id),publish})
     const old=r.current?.status??'empty';const next=data.status
     const key=(s:string)=>s==='design_ref'?'published':s==='design_draft'?'draft':'empty'
     if(old!==next){summary.value[key(old)]--;summary.value[key(next)]++}
     r.current=data;if(publish)r.published=data
     values[id]={...data.input};dirty.delete(id);delete errors[id];success++
   }catch(e){errors[id]=errorText(e);failed++}
 }
 message.value='已保存 '+success+' 个 SKU'+(failed?'；失败 '+failed+' 个，错误保留在对应行。':'。')
 busy.value=false
}
function changePageSize(size:number|'all'){if(size!=='all'&&!dirty.size){page.value.per_page=size;void load(1)}}
const pasteHeader=['SKU',...groups.flatMap(g=>g.fields.map(f=>g.label+' · '+f.label))]
function applyPaste(){
 const lines=pasted.value.split(/\r?\n/).filter(x=>x.trim()!=='').map(x=>x.split('\t'))
 if(lines[0]?.[0]?.trim().toUpperCase()==='SKU')lines.shift()
 const seen=new Set<string>(),staged:{id:number;field:Field;value:string|number|null}[]=[]
 for(const cells of lines){
   const sku=(cells.shift()??'').trim();const r=rows.value.find(x=>x.sku===sku)
   if(!r||seen.has(sku)||cells.length!==allFields.length){message.value='粘贴未应用：SKU 不在当前页、重复，或列数不匹配（'+sku+'）。';return}
   seen.add(sku)
   for(let i=0;i<allFields.length;i++){
     const field=allFields[i],raw=cells[i].trim();if(raw==='')continue
     const v=field.type==='text'?raw:Number(raw)
     if(typeof v==='number'&&(!Number.isFinite(v)||v<0||(field.integer&&!Number.isInteger(v)))){message.value='粘贴未应用：'+sku+' '+field.label+' 数值不正确。';return}
     if(field.key==='proposed_barcode_69'&&!/^\d{8,14}$/.test(raw)){message.value='粘贴未应用：'+sku+' 条码应为8–14位数字文本。';return}
     staged.push({id:r.id,field,value:v})
   }
 }
 for(const item of staged)change(item.id,item.field.key,item.value)
 pasteOpen.value=false;message.value='已暂存 '+seen.size+' 个 SKU，请保存或提交；空白单元格不覆盖原值。'
}
onMounted(()=>load())
</script>

<template>
  <section class="design-data">
    <div class="grid grid-cols-3 gap-3 mb-4">
      <div v-for="s in [{key:'empty',label:'未填写'},{key:'draft',label:'填写中'},{key:'published',label:'已提交'}] as const" :key="s.key" class="bg-white border rounded p-3">
        <div class="text-sm text-gray-500">{{s.label}}</div><div class="text-2xl font-semibold">{{summary[s.key]}}</div>
      </div>
    </div>
    <div class="design-tools">
      <input v-model="q" placeholder="搜索 SKU / 产品名" aria-label="搜索 SKU / 产品名" @keyup.enter="load()"/>
      <select v-model="status" :disabled="busy" aria-label="填写状态" @change="load()"><option value="">全部状态</option><option value="empty">未填写</option><option value="design_draft">填写中</option><option value="design_ref">已提交</option></select>
      <button :disabled="busy" class="mvp-button mvp-button-secondary" @click="load()">搜索</button>
      <button :disabled="busy" class="mvp-button mvp-button-secondary" @click="pasteOpen=!pasteOpen">批量粘贴</button>
      <span class="design-spacer"/>
      <span class="text-sm">待保存 {{dirty.size}} 行</span>
      <button :disabled="busy||!dirty.size" class="mvp-button mvp-button-secondary" @click="save(false)">保存草稿</button>
      <button :disabled="busy||!dirty.size" class="mvp-button mvp-button-primary" @click="save(true)">提交设计参考</button>
      <button :disabled="busy||!dirty.size" class="mvp-button mvp-button-secondary" @click="load(page.current_page,true)">放弃修改</button>
    </div>
    <p class="text-xs text-gray-500 mb-3">设计参考不等于工厂实测。现有产品重量、69码及历史实际出货数据不会被覆盖。尺寸使用 mm、重量使用 kg，系统自动计算。</p>
    <p v-if="message" role="status" class="design-message">{{message}}</p>
    <div v-if="pasteOpen" class="design-paste">
      <p>Excel 按以下列顺序复制（含 SKU），仅匹配当前页精确 SKU，空白不覆盖。请将条码列设为文本。</p>
      <textarea class="design-header" readonly :value="pasteHeader.join('\t')" rows="2" aria-label="Excel 模板表头（可复制）"></textarea>
      <textarea v-model="pasted" rows="5" aria-label="Excel 粘贴区" placeholder="在此粘贴 Excel 单元格"></textarea>
      <button class="mvp-button mvp-button-primary" @click="applyPaste">应用到清单</button>
    </div>
    <GlobalGridTemplates namespace="grid.products.design-data.v1" title="设计参数" :columns="columns" :rows="gridRows" :required-column-ids="['sku','actions']" :page="page" :show-search="false" :default-pinned-right="1" row-identity-key="id" @page-change="load" @page-size-change="changePageSize">
      <template #cell-sku="{row}"><button type="button" class="design-link" @click="detail=rows.find(r=>r.id===Number(row.id))??null">{{row.sku}}</button></template>
      <template #cell-status_label="{row}"><span :title="errors[Number(row.id)]||''" :class="errors[Number(row.id)]?'text-red-700':''">{{errors[Number(row.id)]?'保存失败':dirty.has(Number(row.id))?'待保存':row.status_label}}<span v-if="derived(Number(row.id)).warning" title="排列超过外箱尺寸"> ⚠</span></span></template>
      <template v-for="group in groups" :key="group.id" v-slot:[`cell-${group.id}`]="{row}">
        <div class="design-cell"><input v-for="field in group.fields" :key="field.key" :aria-label="String(row.sku)+' '+field.label" :title="field.label" :placeholder="field.label" :type="field.type??'number'" :step="field.integer?'1':'any'" :min="field.type==='text'?undefined:0" :value="fieldValue(Number(row.id),field.key)" :disabled="busy" @input="fieldChanged(Number(row.id),field,$event)"/></div>
      </template>
      <template #cell-updated_at="{row}">{{row.updated_at==='—'?'—':new Date(String(row.updated_at)).toLocaleString('zh-CN',{timeZone:'Asia/Shanghai',hour12:false})}}</template>
      <template #cell-count="{row}">{{derived(Number(row.id)).count??'—'}}</template>
      <template #cell-gross="{row}">{{derived(Number(row.id)).gross??'—'}}</template>
      <template #cell-cbm="{row}">{{derived(Number(row.id)).cbm??'—'}}</template>
      <template #cell-actions="{row}"><button class="design-link" @click="detail=rows.find(r=>r.id===Number(row.id))??null">详情</button></template>
    </GlobalGridTemplates>
    <div v-if="detail" class="design-overlay" @click.self="detail=null">
      <aside class="design-drawer" role="dialog" aria-modal="true" :aria-label="detail.sku+' 设计参数'">
        <div class="design-tools"><strong>{{detail.sku}} · {{detail.name}}</strong><span class="design-spacer"/><button class="mvp-button mvp-button-secondary" @click="detail=null">关闭</button></div>
        <p class="text-sm text-gray-600">现有69码：{{detail.barcode_69||'待补充'}}；现有 ERP 产品重量：{{detail.master_weight_kg??'待补充'}} kg；主档尺寸：{{detail.master_dimensions_cm.map(v=>v??'—').join(' × ')}} cm（只读）</p>
        <p v-if="errors[detail.id]" role="alert" class="text-red-700">{{errors[detail.id]}}</p>
        <div v-for="group in groups" :key="group.id" class="design-section"><strong>{{group.label}}</strong>
          <div class="design-cell"><label v-for="f in group.fields" :key="f.key"><span>{{f.label}}</span><input :type="f.type??'number'" :step="f.integer?'1':'any'" :value="fieldValue(detail.id,f.key)" @input="fieldChanged(detail.id,f,$event)"/></label></div>
        </div>
        <div class="design-section"><strong>不适用（先清除对应已填写参数）</strong>
          <label v-for="n in [{id:'flat_card',label:'平卡'},{id:'color_box',label:'彩盒'},{id:'product_dimensions',label:'产品尺寸'}]" :key="n.id" class="block text-sm"><input type="checkbox" :checked="hasNA(detail.id,n.id)" @change="setNA(detail.id,n.id,($event.target as HTMLInputElement).checked)"/> {{n.label}}</label>
        </div>
        <label class="design-section block">设计备注<textarea :value="fieldValue(detail.id,'design_note')" @input="change(detail.id,'design_note',($event.target as HTMLTextAreaElement).value)"/></label>
        <p class="text-sm">每箱 {{derived(detail.id).count??'—'}} PCS · 预估 {{derived(detail.id).gross??'—'}} kg · {{derived(detail.id).cbm??'—'}} CBM</p>
        <p v-if="derived(detail.id).warning" class="text-amber-700">理论排列尺寸超过外箱尺寸，请核对；设计估算不代表实际装箱。</p>
        <p v-if="detail.published" class="text-xs text-gray-500">已提交版本 #{{detail.published.revision}} · {{detail.published.updated_at}}</p>
        <div class="design-tools"><button :disabled="busy" class="mvp-button mvp-button-secondary" @click="save(false,[detail.id])">保存草稿</button><button :disabled="busy" class="mvp-button mvp-button-primary" @click="save(true,[detail.id])">提交设计参考</button></div>
      </aside>
    </div>
  </section>
</template>
<style scoped>
.design-data{min-width:0}.design-tools{display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin-bottom:12px}.design-spacer{flex:1}
.design-data input:not([type=checkbox]),.design-data select,.design-data textarea{border:1px solid #ccd5da;background:#fff;border-radius:4px;padding:4px 6px;min-width:0;font-size:12px;color:#21323b}
.design-cell{display:flex;width:100%;gap:3px;align-items:center}.design-cell input{width:0;flex:1;min-width:0}.design-link{color:#216e77;text-decoration:underline;font-size:12px}
.design-message{padding:9px 12px;border:1px solid #ccd5da;background:#fff;border-radius:4px;margin:8px 0;font-size:13px}
.design-paste{background:#fff;border:1px solid #ccd5da;padding:12px;margin:8px 0;font-size:12px}.design-header{display:block;overflow:auto;white-space:nowrap;margin:6px 0}.design-paste textarea{display:block;width:100%;margin:8px 0}
.design-overlay{position:fixed;inset:0;background:#20323b55;z-index:10000;display:flex;justify-content:flex-end}.design-drawer{width:min(560px,100%);height:100%;overflow:auto;background:white;padding:18px;box-shadow:-8px 0 30px #0002}.design-section{padding:9px 0;border-bottom:1px solid #e6eaed;font-size:13px}.design-section .design-cell label{min-width:0;flex:1;display:grid;gap:4px}.design-section .design-cell input{width:100%}.design-section textarea{width:100%;min-height:60px}.design-section strong{display:block;margin-bottom:5px}
</style>
