<script setup lang="ts">
import axios from 'axios'
import { computed, onMounted, reactive, ref } from 'vue'
import type { ColDef } from 'ag-grid-community'
import GlobalGridTemplates from '../DataGrid/GlobalGridTemplates.vue'
import ParameterFieldFilter from './ParameterFieldFilter.vue'
import type { TemplateRow } from '../DataGrid/GridTemplateCell'

type Input = Record<string, string | number | null | string[]>
type Source={source:string;actor_id?:number;actor_name?:string|null;updated_at?:string}
type Snapshot={revision:string;values:Input;sources:Record<string,Source>;derived:{carton_cbm:number|null}}
type Row = Snapshot & {id:number;sku:string;name:string;brand?:string|null;filled?:boolean;hidden?:boolean}
type Pager = {current_page:number;last_page:number;per_page:number;total:number}
type Field = {key:string;label:string;type?:'text'|'number';integer?:boolean}
type Group = {id:string;label:string;fields:Field[];width:number}
const props = withDefaults(defineProps<{initialSku?:string;productId?:number}>(),{initialSku:''})
const groups:Group[] = [
  {id:'product_size',label:'产品尺寸 (mm)',width:230,fields:['length','width','height'].map((a,i)=>({key:'product_'+a+'_mm',label:['长','宽','高'][i]}))},
  {id:'net_weight',label:'净重 (kg)',width:110,fields:[{key:'net_weight_kg',label:'净重'}]},
  {id:'formal_weight',label:'ERP 产品 / 运输参考重量 (kg)',width:210,fields:[{key:'weight_kg',label:'产品重量'},{key:'shipping_weight_kg',label:'运输参考重量'}]},
  {id:'product_material',label:'产品材质 / 重量组成',width:240,fields:[{key:'material',label:'材质',type:'text'},{key:'weight_composition',label:'重量组成',type:'text'}]},
  {id:'courier',label:'快递毛重 (kg)',width:120,fields:[{key:'courier_gross_kg',label:'快递毛重'}]},
  {id:'package_size',label:'包装尺寸 (mm)',width:230,fields:['length','width','height'].map((a,i)=>({key:'package_'+a+'_mm',label:['长','宽','高'][i]}))},
  {id:'color_box',label:'彩盒毛重 (kg)',width:130,fields:[{key:'color_box_gross_kg',label:'彩盒毛重'}]},
  {id:'layout',label:'装箱排列 (长×宽×高)',width:210,fields:['length','width','height'].map((a,i)=>({key:'layout_'+a,label:['长向','宽向','高向'][i],integer:true}))},
  {id:'carton_size',label:'外箱尺寸 (mm)',width:230,fields:['length','width','height'].map((a,i)=>({key:'carton_'+a+'_mm',label:['长','宽','高'][i]}))},
  {id:'flat_card',label:'平卡尺寸 (mm)',width:160,fields:[{key:'flat_card_length_mm',label:'长'},{key:'flat_card_width_mm',label:'宽'}]},
  {id:'material',label:'平卡材质',width:120,fields:[{key:'flat_card_material',label:'材质',type:'text'}]},
  {id:'layers',label:'平卡层数 (上/下)',width:150,fields:[{key:'flat_card_top',label:'上',integer:true},{key:'flat_card_bottom',label:'下',integer:true}]},
  {id:'weights',label:'预估重量 (内装 / 箱 kg)',width:190,fields:[{key:'estimated_contents_kg',label:'内装'},{key:'carton_auxiliary_kg',label:'箱及辅材'}]},
  {id:'count',label:'每箱 PCS',width:105,fields:[{key:'units_per_carton',label:'每箱数量',integer:true}]},
  {id:'gross',label:'整箱毛重 kg',width:125,fields:[{key:'carton_gross_weight_kg',label:'整箱毛重'}]},
  {id:'barcode',label:'69码',width:190,fields:[{key:'barcode_69',label:'69码',type:'text'}]},
]
const allFields=groups.flatMap(g=>g.fields)
const q=ref(props.initialSku), rows=ref<Row[]>([]), page=ref<Pager>({current_page:1,last_page:1,per_page:50,total:0})
const brand=ref(''), brands=ref<string[]>([])
const status=ref(''), visibility=ref('visible'), hiddenCount=ref(0)
const canAdoptWeight=ref(false)
const changed=reactive<Record<number,Set<string>>>({})
const history=ref<{id:number;actor:string|null;at:string;before:{fields?:Input};after:{fields?:Input}}[]>([])
const historyPage=ref(1),historyLast=ref(1),historyError=ref('')
const nativeKey=(k:string)=>/^(product|package|carton)_(length|width|height)_mm$/.test(k)?k.replace(/_mm$/,'_cm'):k
const displayValues=(r:Snapshot):Input=>Object.fromEntries(Object.entries(r.values).map(([k,v])=>[/^(product|package|carton)_(length|width|height)_cm$/.test(k)?k.replace(/_cm$/,'_mm'):k,/^(product|package|carton)_(length|width|height)_cm$/.test(k)&&v!=null?Number((Number(v)*10).toFixed(5)):v]))
const editable=(k:string)=>!['weight_kg','shipping_weight_kg'].includes(k)||canAdoptWeight.value
const values=reactive<Record<number,Input>>({})
const dirty=reactive(new Set<number>())
const errors=reactive<Record<number,string>>({})
const busy=ref(false), message=ref(''), detail=ref<Row|null>(null), pasteOpen=ref(false), pasted=ref('')
const latestSource=(r:Row)=>Object.values(r.sources).filter(v=>v.updated_at).sort((a,b)=>String(b.updated_at).localeCompare(String(a.updated_at)))[0]
const gridRows=computed<TemplateRow[]>(()=>rows.value.map(r=>({...r,status_label:statusLabel(r),designer:latestSource(r)?.actor_name??'—',updated_at:latestSource(r)?.updated_at??'—'})))
const fieldFilters=ref<Record<string,string>>({})
const scalarOptions=[{value:'empty',label:'为空'},{value:'filled',label:'不为空'}]
const filterControls:Record<string,{label:string;options:{value:string;label:string}[]}[]>={
 product_size:[{label:'产品尺寸',options:[{value:'empty',label:'为空'},{value:'partial',label:'不完整'},{value:'complete',label:'完整'}]}],
 net_weight:[{label:'净重',options:scalarOptions}],
 formal_weight:[{label:'ERP 产品重量',options:scalarOptions},{label:'运输参考重量',options:scalarOptions}],
}
function fieldQuery(){
 const [weight,shipping]=(fieldFilters.value.formal_weight??'').split('|')
 return Object.fromEntries(Object.entries({product_size:fieldFilters.value.product_size,net_weight_kg:fieldFilters.value.net_weight,weight_kg:weight,shipping_weight_kg:shipping}).filter(([,v])=>!!v))
}
function changeFieldFilter({colId,value}:{colId:string;value:string}){
 if(busy.value||dirty.size||!filterControls[colId])return
 fieldFilters.value={...fieldFilters.value,[colId]:value}
 void load(1)
}
const columns:ColDef<TemplateRow>[]=[
 {field:'sku',headerName:'SKU',width:120,pinned:'left'},
 {field:'name',headerName:'产品名称',width:230},
 {field:'brand',headerName:'品牌',width:125,sortable:false},
 {field:'status_label',headerName:'填写状态',width:120},
 ...groups.map(g=>({colId:g.id,headerName:g.label,width:g.width,sortable:false,...(filterControls[g.id]?{floatingFilterComponent:ParameterFieldFilter,floatingFilterComponentParams:{controls:filterControls[g.id],isDisabled:()=>busy.value||!!dirty.size}}:{})})),
 {field:'cbm',sortable:false,headerName:'CBM',width:100},
 {field:'designer',headerName:'最近修改人',width:130},
 {field:'updated_at',headerName:'更新时间（北京时间）',width:185},
 {colId:'actions',headerName:'操作',width:155,pinned:'right'},
]
const statusLabel=(r:Row)=>r.filled?'已填写':'未填写'
const source=(id:number)=>values[id]??{}
function fieldValue(id:number,key:string):string|number {const v=source(id)[key];return typeof v==='number'||typeof v==='string'?v:''}
function change(id:number,key:string,value:string|number|null|string[]){if(!editable(key))return;if(!values[id])values[id]={};values[id][key]=value;(changed[id]??=new Set()).add(key);dirty.add(id);delete errors[id]}
function fieldChanged(id:number,field:Field,e:Event){const v=(e.target as HTMLInputElement).value;change(id,field.key,v===''?null:field.type==='text'?v:Number(v))}
function derived(id:number){
 const a=source(id);const n=(key:string)=>a[key]===null||a[key]===undefined||a[key]===''?null:Number(a[key])
 const product=(keys:string[])=>{const nums=keys.map(n);return nums.some(v=>v===null||!Number.isFinite(v))?null:nums.reduce<number>((s,v)=>s*Number(v),1)}
 const dims=product(['carton_length_mm','carton_width_mm','carton_height_mm'])
 return {count:n('units_per_carton'),gross:n('carton_gross_weight_kg'),cbm:dims===null?null:Number((dims/1e9).toFixed(5)),warning:false}
}
function fieldSource(r:Row,k:string){return r.sources[nativeKey(k)]}
function sourceLabel(r:Row,k:string){const s=fieldSource(r,k);if(!s)return '尚未填写';const label:Record<string,string>={shared_edit:'人工维护',calculated_layout:'排列计算',calculated_estimate:'预估计算',legacy_design_estimate:'历史预估',product_master:'产品主档',approved:'已审核',restock_actual:'备货实测',restock_reference:'备货参考',profile:'包装档案'};return [label[s.source]??s.source,s.actor_name,s.updated_at?new Date(s.updated_at).toLocaleString('zh-CN',{timeZone:'Asia/Shanghai'}):null].filter(Boolean).join(' · ')}
async function openDetail(r:Row|null){detail.value=r;history.value=[];historyPage.value=1;historyLast.value=1;historyError.value='';if(r)await loadHistory(1)}
async function loadHistory(p:number){if(!detail.value)return;const id=detail.value.id;try{const {data}=await axios.get('/products/parameter-master/'+id+'/history',{params:{page:p}});if(detail.value?.id===id){history.value=data.data;historyPage.value=data.current_page;historyLast.value=data.last_page}}catch(e){historyError.value=errorText(e)}}
const labelFor=(key:string)=>allFields.find(f=>nativeKey(f.key)===key)?.label??key
const historyValue=(key:string,v:unknown)=>v==null?'空':/^(product|package|carton)_(length|width|height)_cm$/.test(key)?Number((Number(v)*10).toFixed(5))+' mm':String(v)
function errorText(e:unknown){if(axios.isAxiosError(e)){const x=e.response?.data;return x?.errors?Object.values(x.errors).flat().join('；'):x?.message??'保存失败，请重试。'}return '操作失败，请重试。'}
async function load(p=1,force=false){
 if(busy.value)return
 if(!force&&dirty.size){message.value='请先保存当前修改，或点击放弃修改。';return}
 busy.value=true;message.value=''
 try{
   const {data}=await axios.get('/products/parameter-master',{params:{q:q.value||undefined,...(brand.value?{brand:brand.value}:{}),...(status.value?{status:status.value}:{}),...(visibility.value!=='visible'?{visibility:visibility.value}:{}),...(Object.keys(fieldQuery()).length?{field_filters:fieldQuery()}:{}),product_id:props.productId,page:p,per_page:page.value.per_page}})
   rows.value=data.page.data;page.value=data.page;brands.value=data.brands??[];hiddenCount.value=data.hidden_count??0;canAdoptWeight.value=data.can_adopt_weight;dirty.clear()
   for(const key of Object.keys(changed))delete changed[Number(key)]
   for(const key of Object.keys(values))delete values[Number(key)]
   for(const key of Object.keys(errors))delete errors[Number(key)]
   for(const r of rows.value)values[r.id]=displayValues(r)
   if(detail.value)detail.value=rows.value.find(r=>r.id===detail.value?.id)??null
 }catch(e){message.value=errorText(e)}finally{busy.value=false}
}
async function save(ids?:number[]){
 const selected=(ids??[...dirty]).filter(id=>dirty.has(id));if(!selected.length){message.value='请先填写或选择需要保存的参数。';return}
 busy.value=true;message.value='';let success=0,failed=0
 for(const id of selected){
   const r=rows.value.find(x=>x.id===id);if(!r)continue
   try{
     const patch=Object.fromEntries([...(changed[id]??[])].map(k=>[nativeKey(k),nativeKey(k)!==k&&source(id)[k]!=null?Number(source(id)[k])/10:source(id)[k]]))
     const {data}=await axios.post('/products/parameter-master/'+id,{revision:r.revision,patch})
     Object.assign(r,data)
     values[id]=displayValues(r);dirty.delete(id);delete changed[id];delete errors[id];success++
     if(detail.value?.id===id)await loadHistory(1)
   }catch(e){errors[id]=errorText(e);failed++}
 }
 message.value='已保存 '+success+' 个 SKU'+(failed?'；失败 '+failed+' 个，错误保留在对应行。':'。')
 busy.value=false
 if((status.value||Object.keys(fieldQuery()).length)&&!dirty.size&&success){const savedMessage=message.value;await load(1);if(!message.value)message.value=savedMessage}
}
async function toggleHidden(id:number){
 if(busy.value||dirty.size||props.productId)return
 const row=rows.value.find(r=>r.id===id);if(!row)return
 busy.value=true
 try{
   await axios.put('/products/parameter-master/'+id+'/visibility',{hidden:!row.hidden})
 }catch(e){message.value=errorText(e);return}finally{busy.value=false}
 await load(1)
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
     if(field.key==='barcode_69'&&!/^\d{8,14}$/.test(raw)){message.value='粘贴未应用：'+sku+' 条码应为8–14位数字文本。';return}
     if(!editable(field.key)){message.value='粘贴未应用：当前账号无权修改 '+sku+' '+field.label+'。';return}
     staged.push({id:r.id,field,value:v})
   }
 }
 for(const item of staged)change(item.id,item.field.key,item.value)
 pasteOpen.value=false;message.value='已暂存 '+seen.size+' 个 SKU，请保存；空白单元格不覆盖原值。'
}
onMounted(()=>load())
</script>

<template>
  <section class="design-data">
    <div class="design-tools">
      <input v-if="!productId" v-model="q" placeholder="搜索 SKU / 产品名" aria-label="搜索 SKU / 产品名" @keydown.enter.prevent="load()"/>

      <select v-if="!productId" v-model="brand" aria-label="品牌筛选" :disabled="busy||!!dirty.size" @change="load(1)">
        <option value="">全部品牌</option>
        <option v-for="item in brands" :key="item" :value="item">{{item}}</option>
      </select>
      <select v-if="!productId" v-model="status" aria-label="填写状态筛选" :disabled="busy||!!dirty.size" @change="load(1)">
        <option value="">全部状态</option><option value="filled">已填写</option><option value="unfilled">未填写</option>
      </select>
      <select v-if="!productId" v-model="visibility" aria-label="SKU 屏蔽筛选" :disabled="busy||!!dirty.size" @change="load(1)">
        <option value="visible">未屏蔽</option><option value="hidden">已屏蔽 ({{hiddenCount}})</option><option value="all">全部 SKU</option>
      </select>
      <button type="button" :disabled="busy" class="mvp-button mvp-button-secondary" @click="load()">搜索</button>
      <button type="button" :disabled="busy" class="mvp-button mvp-button-secondary" @click="pasteOpen=!pasteOpen">批量粘贴</button>
      <span class="design-spacer"/>
      <span class="text-sm">待保存 {{dirty.size}} 行</span>
      <button type="button" :disabled="busy||!dirty.size" class="mvp-button mvp-button-primary" @click="save()">保存参数</button>
      <button type="button" :disabled="busy||!dirty.size" class="mvp-button mvp-button-secondary" @click="load(page.current_page,true)">放弃修改</button>
    </div>
    <p class="text-xs text-gray-500 mb-3">设计师、工厂、运营共同维护同一份参数。尺寸 mm、重量 kg；保存即更新当前值，历史出货记录不变。已填写指至少一项已维护参数，不代表全部填完；屏蔽仅影响本人清单。尺寸为空指三项皆空，不完整指部分缺失；列筛选可组合。预估重量仅在未人工确认时自动计算。</p>
    <p v-if="message" role="status" class="design-message">{{message}}</p>
    <div v-if="pasteOpen" class="design-paste">
      <p>Excel 按以下列顺序复制（含 SKU），仅匹配当前页精确 SKU，空白不覆盖。请将条码列设为文本。</p>
      <textarea class="design-header" readonly :value="pasteHeader.join('\t')" rows="2" aria-label="Excel 模板表头（可复制）"></textarea>
      <textarea v-model="pasted" rows="5" aria-label="Excel 粘贴区" placeholder="在此粘贴 Excel 单元格"></textarea>
      <button type="button" class="mvp-button mvp-button-primary" @click="applyPaste">应用到清单</button>
    </div>
    <GlobalGridTemplates namespace="grid.products.parameter-master.v12" title="产品参数" :columns="columns" :rows="gridRows" :required-column-ids="['sku','actions']" :page="page" :show-search="false" :filter-columns="productId?[]:Object.keys(filterControls)" :filter-values="fieldFilters" @column-search-change="changeFieldFilter" :default-pinned-right="1" row-identity-key="id" @page-change="load" @page-size-change="changePageSize">
      <template #cell-sku="{row}"><button type="button" class="design-link" @click="openDetail(rows.find(r=>r.id===Number(row.id))??null)">{{row.sku}}</button></template>
      <template #cell-brand="{row}">{{row.brand||'—'}}</template>
      <template #cell-status_label="{row}"><span :title="errors[Number(row.id)]||''" :class="errors[Number(row.id)]?'text-red-700':''">{{errors[Number(row.id)]?'保存失败':dirty.has(Number(row.id))?'待保存':row.status_label}}<span v-if="derived(Number(row.id)).warning" title="排列超过外箱尺寸"> ⚠</span></span></template>
      <template v-for="group in groups" :key="group.id" v-slot:[`cell-${group.id}`]="{row}">
        <div class="design-cell"><input v-for="field in group.fields" :key="field.key" :aria-label="String(row.sku)+' '+field.label" :title="sourceLabel(rows.find(r=>r.id===Number(row.id))!,field.key)" :placeholder="field.label" :type="field.type??'number'" :step="field.integer?'1':'any'" :min="field.type==='text'?undefined:0" :value="fieldValue(Number(row.id),field.key)" :disabled="busy||!editable(field.key)" @input="fieldChanged(Number(row.id),field,$event)"/></div>
      </template>
      <template #cell-updated_at="{row}">{{row.updated_at==='—'?'—':new Date(String(row.updated_at)).toLocaleString('zh-CN',{timeZone:'Asia/Shanghai',hour12:false})}}</template>
      <template #cell-cbm="{row}">{{derived(Number(row.id)).cbm??'—'}}</template>
      <template #cell-actions="{row}"><button type="button" class="design-link" @click="openDetail(rows.find(r=>r.id===Number(row.id))??null)" >详情</button><button v-if="!productId" type="button" class="design-link ml-2" :disabled="busy||!!dirty.size" @click="toggleHidden(Number(row.id))">{{row.hidden?'恢复':'屏蔽'}}</button></template>
    </GlobalGridTemplates>
    <div v-if="detail" class="design-overlay" @click.self="detail=null">
      <aside class="design-drawer" role="dialog" aria-modal="true" :aria-label="detail.sku+' 产品参数'">
        <div class="design-tools"><strong>{{detail.sku}} · {{detail.name}}</strong><span class="design-spacer"/><button type="button" class="mvp-button mvp-button-secondary" @click="detail=null">关闭</button></div>
        <p v-if="errors[detail.id]" role="alert" class="text-red-700">{{errors[detail.id]}} <button type="button" class="mvp-link" @click="load(page.current_page,true)">重新加载（放弃未保存修改）</button></p>
        <div v-for="group in groups" :key="group.id" class="design-section"><strong>{{group.label}}</strong>
          <div class="design-cell"><label v-for="f in group.fields" :key="f.key"><span>{{f.label}}</span><input :disabled="busy||!editable(f.key)" :type="f.type??'number'" :step="f.integer?'1':'any'" :value="fieldValue(detail.id,f.key)" @input="fieldChanged(detail.id,f,$event)"/><small class="text-gray-500">{{sourceLabel(detail,f.key)}}</small></label></div>
        </div>
        <label class="design-section block">参数备注<textarea :value="fieldValue(detail.id,'design_note')" @input="change(detail.id,'design_note',($event.target as HTMLTextAreaElement).value)"/></label>
        <p class="text-sm">每箱 {{derived(detail.id).count??'—'}} PCS · 整箱 {{derived(detail.id).gross??'—'}} kg · {{derived(detail.id).cbm??'—'}} CBM</p>
        <div class="design-tools"><button type="button" :disabled="busy||!dirty.has(detail.id)" class="mvp-button mvp-button-primary" @click="save([detail.id])">保存参数</button></div>
        <section class="design-section"><strong>字段修改历史</strong>
          <p v-if="historyError" role="alert">{{historyError}}</p><p v-else-if="!history.length">暂无共享修改记录</p>
          <div v-for="h in history" :key="h.id" class="border-b py-2"><p>{{h.actor??'—'}} · {{h.at}}</p>
            <p v-for="(v,k) in h.after?.fields??{}" :key="k">{{labelFor(String(k))}}：{{historyValue(String(k),h.before?.fields?.[k])}} → {{historyValue(String(k),v)}}</p>
          </div>
          <button type="button" :disabled="historyPage<=1" @click="loadHistory(historyPage-1)">上一页</button> {{historyPage}} / {{historyLast}} <button type="button" :disabled="historyPage>=historyLast" @click="loadHistory(historyPage+1)">下一页</button>
        </section>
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
