<script setup lang="ts">
import {onMounted,ref} from 'vue'
import axios from 'axios'
type Version={id:number;brand:string;filename:string;extension:string;size_bytes:number;created_at:string;matched:number;rows:number;issues:number}
type Row={sku:string;name:string|null;product_id:number|null;msrp:string;wholesale_price:string;distributor_price:string;specifications:string;features:string;source_sheet:string;source_row:number;source_parameters?:Record<string,string>;measurement_candidates?:Record<string,string|number>}
const props=defineProps<{canEdit:boolean;canProductOperate:boolean;baseRevision:number|null;pending:boolean}>()
const includeParameters=ref(false)
const emit=defineEmits<{submitted:[]}>()
const versions=ref<Version[]>([]),current=ref<Version|null>(null),rows=ref<Row[]>([]),issues=ref<{sku:string;reason:string;sheet:string;row:number}[]>([]),selected=ref<number[]>([]),brand=ref('BYL'),file=ref<File|null>(null),busy=ref(false),error=ref(''),notice=ref('')
async function act(fn:()=>Promise<void>){busy.value=true;error.value='';notice.value='';try{await fn()}catch(e:any){error.value=e.response?.data?.message??'操作失败'}finally{busy.value=false}}
async function load(){versions.value=(await axios.get('/b2b/data/source-workbooks')).data.versions}
async function open(id:number){const {data}=await axios.get('/b2b/data/source-workbooks/'+id);current.value=data.version;rows.value=data.preview.rows;issues.value=data.preview.issues;selected.value=rows.value.flatMap((r,i)=>r.product_id?[i]:[])}
async function upload(){if(!file.value)return;await act(async()=>{const body=new FormData();body.append('brand',brand.value);body.append('file',file.value!);const {data}=await axios.post('/b2b/data/source-workbooks',body);await load();await open(data.version.id);file.value=null;notice.value='原件已保存，不会自动发布价格。'})}
async function submit(){if(!current.value||!window.confirm('将所选原表价格合并到标准价表并提交审核？'))return;await act(async()=>{await axios.post('/b2b/data/source-workbooks/'+current.value!.id+'/submit',{base_revision_id:props.baseRevision,include_parameters:includeParameters.value,rows:selected.value.map(index=>({index,product_id:rows.value[index].product_id}))});notice.value='已提交审核，现有价格不变。';emit('submitted')})}
onMounted(()=>act(load))
</script>
<template>
<section class="source-books">
<h3>原始报价文件 · 版本管理</h3><p>BYL / MOMONII 原件私有保存，上传不会覆盖旧版本。原件下载保留原始格式与图片。</p>
<div v-if="canEdit" class="source-tools"><select v-model="brand" aria-label="报价文件品牌"><option>BYL</option><option>MOMONII</option></select><input type="file" accept=".xls,.xlsx" aria-label="上传原始报价文件" @change="file=($event.target as HTMLInputElement).files?.[0]??null"><button class="mvp-button" :disabled="!file||busy" @click="upload">上传新版原件</button></div>
<div v-for="b in ['BYL','MOMONII']" :key="b"><h4>{{b}} 历史版本</h4><p v-if="!versions.some(v=>v.brand===b)">尚未上传</p><div v-for="v in versions.filter(x=>x.brand===b)" :key="v.id" class="source-tools"><strong>{{v.filename}}</strong><span>{{v.created_at}} · 匹配 {{v.matched}} / {{v.rows}} · 异常 {{v.issues}}</span><button class="mvp-button" :disabled="busy" @click="act(()=>open(v.id))">查看原件数据</button><a :href="'/b2b/data/source-workbooks/'+v.id+'/download'">下载原始文件</a><a v-if="v.extension==='xlsx'&&baseRevision" :href="'/b2b/data/source-workbooks/'+v.id+'/updated-download'">下载已审核价格版（XLSX）</a></div></div>
<div v-if="current"><h4>{{current.filename}} · 导入预检</h4><div class="source-scroll"><table><thead><tr><th>选择</th><th>SKU / 原表行</th><th>MSRP</th><th>Wholesale</th><th>Distributor</th><th>规格</th><th>特点</th><th>原表参数 / 审核候选</th></tr></thead><tbody><tr v-for="(r,i) in rows" :key="i"><td><input type="checkbox" v-model="selected" :value="i" :disabled="!r.product_id||!canEdit"></td><td>{{r.sku}} · {{r.source_sheet}}:{{r.source_row}}<br>{{r.name??'待匹配'}}</td><td>{{r.msrp}}</td><td>{{r.wholesale_price}}</td><td>{{r.distributor_price}}</td><td>{{r.specifications}}</td><td>{{r.features}}</td><td><div v-for="(value,key) in r.source_parameters" :key="key"><template v-if="value">{{key}}: {{value}}</template></div><div v-for="(value,key) in r.measurement_candidates" :key="key">{{key}}: {{value}}</div></td></tr></tbody></table></div>
<p v-for="(i,n) in issues" :key="n">{{i.sku}} · {{i.sheet}}:{{i.row}} · {{i.reason}}</p>
<label v-if="canEdit&&canProductOperate"><input type="checkbox" v-model="includeParameters">同时将明确材质和外箱参数提交工厂参数审核（不直接覆盖原值）</label><button v-if="canEdit" class="mvp-button mvp-button-primary" :disabled="busy||pending||!selected.length" @click="submit">合并所选商品并提交审核 ({{selected.length}})</button>
<p>修改标准价格请使用本页标准价表或产品详情。XLSX 更新版仅替换已审核的价格单元格；XLS 及其他字段的保真导出尚未开放。</p></div>
<p v-if="notice" role="status">{{notice}}</p><p v-if="error" role="alert">{{error}}</p>
</section>
</template>
<style scoped>
.source-books{border:1px solid #dce6e8;border-radius:9px;padding:14px;margin:12px 0}.source-tools{display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin:8px 0}.source-scroll{overflow:auto;max-height:480px}.source-scroll table{width:100%;border-collapse:collapse;font-size:12px}.source-scroll td,.source-scroll th{padding:8px;border-bottom:1px solid #dce6e8;text-align:left;vertical-align:top;min-width:90px;white-space:pre-wrap}.source-scroll th{position:sticky;top:0;background:#f5f5f7;color:#333}.source-scroll td:nth-last-child(-n+2){min-width:240px}
</style>
