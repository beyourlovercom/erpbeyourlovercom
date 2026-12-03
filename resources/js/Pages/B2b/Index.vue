<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3'
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import axios from 'axios'
import B2bSourceWorkbooks from '../../Components/Products/B2bSourceWorkbooks.vue'
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue'
import { pilotPageLayout } from '../../lib/workspaceKeepAlivePilot'
import GlobalGrid from '../../Components/DataGrid/GlobalGrid.vue'
import type { ColDef } from 'ag-grid-community'
const PageLayout = pilotPageLayout(AuthenticatedLayout)
type Book={id:number;entity_id:number|null;kind:string;title:string;published_revision_id:number|null;pending_revision_id:number|null;share_issued:boolean;share_expires_label:string|null;share_active:boolean;share_recoverable:boolean;share_expires_at:string|null}
type Row={moq?:number|null;public_tiers?:{msrp?:string;wholesale_price?:string;distributor_price?:string};product_id:number;sku:string;name:string;brand?:string|null;msrp?:string;wholesale_price?:string;distributor_price?:string;unit_price?:string;reference_revision_id?:number;reference_price?:string;specifications?:string;features?:string}
type Fees={operation_cost:string;estimated_shipping:string;tier_1:string;tier_2:string;tier_3:string;tier_4:string;promotion_price:string;promotion_enabled:boolean;effective_month:string}
type Terms={msrp_description?:string;wholesale_description?:string;distributor_description?:string;your_price_description?:string;show_standard_prices:boolean;sample_moq:number|null;wholesale_moq:number|null;distributor_moq:number|null;lead_time:string;payment:string;shipping:string;notes:string}
type Payload={terms?:Terms;currency:string;rows:Row[];warehouse_ids:number[];fees?:Fees}
type Revision={id:number;payload:Payload;submitted_by:number;reviewed_at:string|null}
type Detail={book:Book;published:Revision|null;pending:Revision|null;can_edit:boolean;warehouses:{id:number;name:string}[]}
type Product={id:number;sku:string;name:string;brand?:string;reference:null|{distributor_price:string;currency:string;revision_id:number}}
type Entity={id:number;name:string;country_code?:string}
type ImportRow=Partial<Row>&{product_id:number|null;sku:string;source_name:string;source_sheet:string;source_row:number}
const props=defineProps<{mode:string;partnerId?:number|null;canB2bOperate:boolean;canPartnerOperate:boolean;canApprove:boolean;canProductOperate?:boolean}>()
const title=computed(()=>({standard:'B2B 产品价表',dealer:'经销商管理',quotes:'专属报价单',approvals:'价格审核',partner:'合作资料'} as Record<string,string>)[props.mode]??'B2B')
const kind=computed(()=>props.mode==='quotes'||props.mode==='dealer'?'dealer':props.mode)
const mayCreate=computed(()=>kind.value==='partner'?props.canPartnerOperate:props.canB2bOperate)
const books=ref<Book[]>([]), entities=ref<Entity[]>([]), selected=ref<number|null>(null), detail=ref<Detail|null>(null)
const editing=ref(false), busy=ref(false), error=ref(''), notice=ref(''), reviewNote=ref(''), shareLink=ref('')
const expiryOptions=[{value:'forever',label:'永久有效'},{value:'7',label:'7天'},{value:'30',label:'30天'},{value:'90',label:'90天'},{value:'365',label:'365天'},{value:'custom',label:'自定义截止日期'}]
const issuePeriod=ref('forever'),issueDate=ref('')
const expiryDialog=ref<HTMLDialogElement|null>(null),expiryTarget=ref<Book|null>(null),expiryPeriod=ref(''),expiryDate=ref('')
const todayCN=()=>new Intl.DateTimeFormat('sv-SE',{timeZone:'Asia/Shanghai',year:'numeric',month:'2-digit',day:'2-digit'}).format(new Date())
function shareStatus(b:Book){return !b.share_issued?'未启用':!b.share_active?'已过期 · '+b.share_expires_label:b.share_expires_at===null?'永久有效':'有效至 '+b.share_expires_label}
function expiryPayload(period:string,date:string){return {period,expires_on:period==='custom'?date:null}}
function showExpiry(b:Book){if(busy.value)return;expiryTarget.value=b;expiryPeriod.value='';expiryDate.value='';error.value='';expiryDialog.value?.showModal()}
async function saveExpiry(){const b=expiryTarget.value;if(!b||!expiryPeriod.value||busy.value)return;if(!b.share_active&&!window.confirm('恢复已过期的原共享链接？原持有人将重新获得访问权限。'))return;await act(async()=>{
 const {data}=await axios.post('/b2b/data/books/'+b.id+'/share-expiry',expiryPayload(expiryPeriod.value,expiryDate.value))
 books.value=books.value.map(x=>x.id===b.id?data.book:x)
 if(detail.value?.book.id===b.id)detail.value={...detail.value,book:data.book}
 expiryDialog.value?.close();notice.value='有效期已更新，原共享链接保持不变。'
})}
const bookSearch=ref(''), rowSearch=ref(''), addDialog=ref<HTMLDialogElement|null>(null), addMode=ref<'existing'|'new'>('existing')
const query=ref(''), products=ref<Product[]>([]), entityQuery=ref(''), entityId=ref<number|null>(null), companyName=ref(''), country=ref('')
const rows=ref<Row[]>([]), warehouses=ref<number[]>([])
const defaultFees=():Fees=>({operation_cost:'1.00',estimated_shipping:'12.00',tier_1:'8.00',tier_2:'7.00',tier_3:'6.00',tier_4:'5.00',promotion_price:'1.00',promotion_enabled:true,effective_month:new Intl.DateTimeFormat('sv-SE',{year:'numeric',month:'2-digit',timeZone:'Asia/Shanghai'}).format(new Date())})
const fees=ref<Fees>(defaultFees())
const defaultTerms=():Terms=>({show_standard_prices:true,msrp_description:'',wholesale_description:'',distributor_description:'',your_price_description:'',sample_moq:null,wholesale_moq:null,distributor_moq:null,lead_time:'',payment:'',shipping:'',notes:''})
const terms=ref<Terms>(defaultTerms())
const file=ref<File|null>(null), importRows=ref<ImportRow[]>([]), importIssues=ref<{sheet:string;row:number;sku:string;reason:string}[]>([])
const importSelected=ref<number[]>([]), importOpen=ref(false)
const currentKind=computed(()=>detail.value?.book.kind??kind.value)
const standard=computed(()=>currentKind.value==='standard')
const visibleRevision=computed(()=>props.mode==='approvals'?detail.value?.pending:detail.value?.published)
const publishedRows=computed(()=>visibleRevision.value?.payload.rows??[])
const pending=computed(()=>detail.value?.pending)
const hasChanges=computed(()=>editing.value)
const isDealerPage=computed(()=>kind.value==='dealer')
const filteredBooks=computed(()=>books.value.filter(b=>b.title.toLowerCase().includes(bookSearch.value.trim().toLowerCase())))
const filteredRows=computed(()=>rows.value.filter(r=>[r.sku,r.name,r.brand].join(' ').toLowerCase().includes(rowSearch.value.trim().toLowerCase())))
const publishedTerms=computed(()=>detail.value?.published?.payload.terms)
const ruleLabels={msrp_description:'MSRP 说明',wholesale_description:'Wholesale Price 说明',distributor_description:'Distributor Price 说明',your_price_description:'Your Price 说明'} as const
function mayLeave(){return !hasChanges.value||window.confirm('放弃尚未提交的修改？')}
function backToBooks(){if(busy.value||!mayLeave())return;selected.value=null;detail.value=null;resetEditing()}
async function focusEditor(section:'sku'|'rules'){if(busy.value)return;if(!editing.value)edit();await nextTick();document.getElementById(section==='sku'?'dealer-sku-editor':'dealer-rule-editor')?.scrollIntoView({block:'start',behavior:'smooth'})}
function selectExisting(event:Event){const control=event.target as HTMLSelectElement;const id=Number(control.value);control.value=String(selected.value??'');void openBook(id)}

function showError(e:unknown){const data=axios.isAxiosError(e)?e.response?.data:null;error.value=String(data?.errors?Object.values(data.errors).flat()[0]:data?.message??'操作失败，请核对网络、权限或重新加载。')}
async function act(fn:()=>Promise<void>){if(busy.value)return;busy.value=true;error.value='';notice.value='';try{await fn()}catch(e){showError(e)}finally{busy.value=false}}
function resetEditing(){editing.value=false;issuePeriod.value='forever';issueDate.value='';rowSearch.value='';shareLink.value='';importOpen.value=false;importRows.value=[];importIssues.value=[];importSelected.value=[];query.value='';products.value=[]}
async function loadBooks(){const {data}=await axios.get('/b2b/data/books',{params:{kind:kind.value}});books.value=data.books}
async function fetchEntities(){const {data}=await axios.get('/b2b/data/entities',{params:{kind:kind.value,search:entityQuery.value}});entities.value=data.entities}
async function openBook(id:number,section?:'sku'|'rules'){if(busy.value||!mayLeave())return;await act(async()=>{const {data}=await axios.get('/b2b/data/books/'+id);selected.value=id;detail.value=data;resetEditing()});if(section&&selected.value===id&&!error.value)await focusEditor(section)}
async function readBook(){if(!selected.value){detail.value=null;return}const {data}=await axios.get('/b2b/data/books/'+selected.value);detail.value=data;resetEditing()}
async function load(){await act(async()=>{await loadBooks();if(kind.value==='standard'){selected.value=books.value[0]?.id??null;await readBook()}else if(kind.value==='dealer'||kind.value==='partner'){await fetchEntities();if(kind.value==='partner'&&props.partnerId){entityId.value=props.partnerId;const existing=books.value.find(b=>b.entity_id===props.partnerId);if(existing){selected.value=existing.id;await readBook()}}}})}
async function createCompany(){if(!companyName.value.trim()||busy.value||!mayLeave())return;await act(async()=>{const {data}=await axios.post('/b2b/data/companies',{name:companyName.value,country_code:country.value||null});companyName.value='';country.value='';await fetchEntities();entityId.value=data.entity.id;notice.value='公司档案已创建。'})}
async function ensureBook(){if(!entityId.value||busy.value||!mayLeave())return;await act(async()=>{const {data}=await axios.post('/b2b/data/books',{kind:kind.value,entity_id:entityId.value});await loadBooks();selected.value=data.book.id;await readBook();notice.value='已打开专属价表。'})}
function showAddDealer(){if(busy.value)return;addMode.value='existing';entityId.value=null;entityQuery.value='';companyName.value='';country.value='';addDialog.value?.showModal();void act(fetchEntities)}
async function addDealer(){if(busy.value)return;await act(async()=>{
  const result=addMode.value==='new'?await axios.post('/b2b/data/companies',{name:companyName.value.trim(),country_code:country.value.trim().toUpperCase()||null,initialize_book:true}):await axios.post('/b2b/data/books',{kind:'dealer',entity_id:entityId.value})
  await loadBooks();selected.value=result.data.book.id;await readBook();addDialog.value?.close();notice.value='已打开专属价表。'
});if(!error.value&&detail.value?.can_edit&&!pending.value)edit()}
function edit(){if(busy.value||!detail.value?.can_edit||pending.value)return;rowSearch.value='';rows.value=(detail.value.published?.payload.rows??[]).map(r=>({...r}));warehouses.value=[...(detail.value.published?.payload.warehouse_ids??[])];fees.value=detail.value.published?.payload.fees?{...detail.value.published.payload.fees}:defaultFees();terms.value=detail.value.published?.payload.terms?{...defaultTerms(),...detail.value.published.payload.terms}:defaultTerms();editing.value=true;notice.value='';error.value=''}
async function searchProducts(){if(!query.value.trim())return;await act(async()=>{const {data}=await axios.get('/b2b/data/products',{params:{search:query.value,kind:currentKind.value}});products.value=data.products})}
function addProduct(p:Product){if(rows.value.some(r=>r.product_id===p.id))return;const row:Row={product_id:p.id,sku:p.sku,name:p.name,brand:p.brand,specifications:'',features:''};if(standard.value)Object.assign(row,{msrp:'',wholesale_price:'',distributor_price:''});else Object.assign(row,{unit_price:p.reference?.distributor_price??'',reference_revision_id:p.reference?.revision_id,reference_price:p.reference?.distributor_price});rows.value.push(row);products.value=[];query.value=''}
function removeRow(id:number){rows.value=rows.value.filter(r=>r.product_id!==id)}
async function refreshReference(row:Row){await act(async()=>{const {data}=await axios.get('/b2b/data/products',{params:{search:row.sku,kind:currentKind.value}});const p=(data.products as Product[]).find(p=>p.id===row.product_id);if(!p?.reference){row.reference_revision_id=undefined;row.reference_price=undefined;notice.value='没有已审核经销商参考价，请人工报价。';return}row.reference_revision_id=p.reference.revision_id;row.reference_price=p.reference.distributor_price;notice.value='参考价已更新，拟报价保持不变。'})}
async function previewImport(){if(!file.value)return;await act(async()=>{const data=new FormData();data.append('file',file.value!);const result=await axios.post('/b2b/data/import-preview',data);importRows.value=result.data.rows;importIssues.value=result.data.issues;importSelected.value=importRows.value.filter(r=>r.product_id!==null).map(r=>r.product_id!);notice.value='已读取候选价格，尚未保存或发布。'})}
function applyImport(){for(const item of importRows.value){if(!item.product_id||!importSelected.value.includes(item.product_id))continue;const r:Row={product_id:item.product_id,sku:item.sku,name:item.name??item.source_name,brand:item.brand,msrp:item.msrp,wholesale_price:item.wholesale_price,distributor_price:item.distributor_price,specifications:item.specifications??'',features:item.features??''};const index=rows.value.findIndex(x=>x.product_id===r.product_id);if(index>=0)rows.value[index]=r;else rows.value.push(r)}importOpen.value=false;notice.value='已加入编辑区，提交后仍需独立审核。'}
async function submit(){if(!detail.value||!rows.value.length)return;if(!window.confirm('提交当前完整价表审核？审核前不会修改已发布价格。'))return;await act(async()=>{await axios.post('/b2b/data/books/'+detail.value!.book.id+'/submit',{base_revision_id:detail.value!.published?.id??null,currency:'USD',rows:rows.value.map(r=>({...r,moq:r.moq==null||String(r.moq)===''?null:r.moq})),warehouse_ids:warehouses.value,...(currentKind.value==='partner'?{fees:fees.value}:currentKind.value==='dealer'?{terms:{...terms.value,sample_moq:terms.value.sample_moq==null||String(terms.value.sample_moq)===''?null:terms.value.sample_moq,wholesale_moq:terms.value.wholesale_moq==null||String(terms.value.wholesale_moq)===''?null:terms.value.wholesale_moq,distributor_moq:terms.value.distributor_moq==null||String(terms.value.distributor_moq)===''?null:terms.value.distributor_moq}}:{})});await loadBooks();await readBook();notice.value='待管理员审核，已发布版本保持不变。'})}
async function review(approve:boolean){if(!detail.value?.pending||!reviewNote.value.trim())return;if(!window.confirm(approve?'批准并发布此版本？':'驳回此版本？'))return;await act(async()=>{await axios.post('/b2b/data/books/'+detail.value!.book.id+'/review',{revision_id:detail.value!.pending!.id,approve,note:reviewNote.value});reviewNote.value='';await loadBooks();await readBook();notice.value=approve?'已发布。':'已驳回，原发布版本不变。'})}
async function share(revoke:boolean){if(!detail.value)return;if(!window.confirm(revoke?'撤销现有共享链接？':('生成共享链接（'+expiryOptions.find(o=>o.value===issuePeriod.value)?.label+'）？旧链接将失效。')))return;await act(async()=>{const {data}=await axios.post('/b2b/data/books/'+detail.value!.book.id+'/share',{revoke,...(revoke?{}:expiryPayload(issuePeriod.value,issueDate.value))});await loadBooks();await readBook();shareLink.value=data.path?window.location.origin+data.path:'';notice.value=revoke?'链接已撤销。':'共享链接已生成，可随时从后台查看或复制。'})}
async function accessExisting(b:Book,action:'view'|'copy'){
  if(busy.value)return
  shareLink.value=''
  const popup=action==='view'?window.open('about:blank','_blank'):null
  if(popup)popup.opener=null
  await act(async()=>{try{
    const {data}=await axios.post('/b2b/data/books/'+b.id+'/existing-share')
    const url=window.location.origin+data.path
    shareLink.value=url
    if(action==='view'){if(popup){popup.location.replace(url);notice.value='已打开共享页面。'}else{notice.value='浏览器阻止了新标签页，请点击下方链接打开。'}}
    else await copyLink()
  }catch(e){popup?.close();throw e}})
}
async function copyLink(){try{await navigator.clipboard.writeText(shareLink.value);notice.value='已复制链接'}catch{notice.value='请手工复制'}}
const gridRows=computed(()=>publishedRows.value.map(r=>({...r,id:r.product_id} as Record<string,unknown>)))
const gridColumns=computed<ColDef<Record<string,unknown>>[]>(()=>[
 {field:'sku',headerName:'SKU',width:120,pinned:'left'},{field:'name',headerName:'产品名称',width:200},{field:'brand',headerName:'品牌',width:130},
 ...(standard.value?[{field:'msrp',headerName:'MSRP USD',width:115},{field:'wholesale_price',headerName:'批发价 USD',width:115},{field:'distributor_price',headerName:'经销商价 USD',width:130}]:[{field:'unit_price',headerName:'专属价 USD',width:135},{field:'reference_price',headerName:'参考经销价 USD',width:145},...(currentKind.value==='dealer'?[{field:'moq',headerName:'SKU MOQ',width:100},{field:'public_tiers.msrp',headerName:'公开 MSRP',width:115},{field:'public_tiers.wholesale_price',headerName:'公开批发价',width:115},{field:'public_tiers.distributor_price',headerName:'公开经销价',width:115}]:[])]),
 {field:'specifications',headerName:'规格',width:210},{field:'features',headerName:'特点',width:210},
])
const currentUser=usePage().props.auth as {user?:{id?:number}}|undefined
const selfReview=computed(()=>pending.value?.submitted_by===currentUser?.user?.id)
onMounted(load)
watch(()=>props.mode,()=>{selected.value=null;detail.value=null;resetEditing();void load()})
</script>
<template>
  <Head :title="title"/>
  <PageLayout :title="title" :breadcrumbs="['BYL ERP',title]">
    <section class="mvp-page pricing-page">
      <div class="mvp-page-heading">
        <div class="pricing-heading"><h2>{{ title }}</h2><span v-if="detail">{{ detail.book.title }} · {{ detail.published ? '已发布 V'+detail.published.id : '尚未发布' }}</span><span v-if="pending" class="pending">待审核 V{{pending.id}}</span></div>
        <div class="mvp-actions page-header-actions">
          <Link v-if="mode==='partner'" class="mvp-button" href="/orders/collaboration">返回合作订单</Link>
          <button v-if="isDealerPage&&!detail&&mayCreate" class="mvp-button mvp-button-primary" :disabled="busy" @click="showAddDealer">+ 新增经销商</button>
          <button v-if="isDealerPage&&detail" class="mvp-button" :disabled="busy" @click="backToBooks">全部客户</button>
          <template v-if="detail?.can_edit&&!editing&&!pending"><button class="mvp-button mvp-button-primary" :disabled="busy" @click="edit">编辑 / 添加商品</button><button v-if="currentKind==='dealer'" class="mvp-button" :disabled="busy" @click="focusEditor('rules')">编辑订购规则</button></template>
          <template v-if="editing"><button v-if="standard" class="mvp-button" @click="importOpen=!importOpen">导入原始价表 XLS/XLSX</button><button class="mvp-button" @click="resetEditing">取消</button><button class="mvp-button mvp-button-primary" :disabled="busy||!rows.length" @click="submit">提交管理员审核</button></template>
          <template v-if="detail&&detail.book.kind!=='standard'&&detail.published&&!editing&&detail.can_edit"><button v-if="detail.book.share_active&&detail.book.share_recoverable" class="mvp-button" :disabled="busy" @click="accessExisting(detail.book,'view')">查看 Share 页面</button><button v-if="detail.book.share_active&&detail.book.share_recoverable" class="mvp-button" :disabled="busy" @click="accessExisting(detail.book,'copy')">复制共享链接</button><button class="mvp-button" :disabled="busy||(issuePeriod==='custom'&&!issueDate)" @click="share(false)">{{detail.book.share_issued?'重新生成共享链接':'生成共享链接'}}</button><button v-if="detail.book.share_issued" class="mvp-button" :disabled="busy" @click="showExpiry(detail.book)">修改有效期</button><button v-if="detail.book.share_issued" class="mvp-button" :disabled="busy" @click="share(true)">撤销链接</button></template>
        </div>
      </div>
      <div v-if="error" role="alert" class="price-error">{{error}}</div><div v-if="notice" role="status" class="price-notice">{{notice}}</div>
      <div v-if="kind!=='standard'&&!isDealerPage" class="pricing-toolbar">
        <template v-if="kind==='dealer'||kind==='partner'"><input v-model="entityQuery" placeholder="搜索已有公司 / 合作商" aria-label="搜索公司或合作商" @keyup.enter="act(fetchEntities)"><button class="mvp-button" @click="act(fetchEntities)">搜索</button><select v-model="entityId" aria-label="选择公司或合作商"><option :value="null">请选择</option><option v-for="e in entities" :key="e.id" :value="e.id">{{e.name}}</option></select><button v-if="mayCreate" class="mvp-button" :disabled="!entityId||busy" @click="ensureBook">打开专属价表</button></template>
        <select :disabled="busy" :value="selected??''" aria-label="选择已有价表" @change="selectExisting"><option value="" disabled>选择已有价表</option><option v-for="b in books" :key="b.id" :value="b.id">{{b.title}}{{b.pending_revision_id?' · 待审核':''}}</option></select>
      </div>
      <dialog v-if="isDealerPage&&mayCreate" ref="addDialog" class="dealer-add-dialog" aria-label="新增经销商">
        <div class="pricing-toolbar"><h3>新增经销商</h3><button class="mvp-button" :disabled="busy" @click="addDialog?.close()">关闭</button></div>
        <div class="pricing-toolbar"><label><input v-model="addMode" type="radio" value="existing"> 使用已有公司</label><label><input v-model="addMode" type="radio" value="new"> 创建新公司</label></div>
        <div v-if="error" role="alert" class="price-error">{{error}}</div>
        <div v-if="addMode==='existing'" class="pricing-toolbar"><input v-model="entityQuery" placeholder="搜索已有公司" aria-label="搜索公司或合作商" @keyup.enter="act(fetchEntities)"><button class="mvp-button" :disabled="busy" @click="act(fetchEntities)">搜索</button><select v-model="entityId" aria-label="选择公司或合作商"><option :value="null">请选择</option><option v-for="e in entities" :key="e.id" :value="e.id">{{e.name}}</option></select></div>
        <div v-else class="pricing-toolbar"><input v-model="companyName" maxlength="255" placeholder="经销商公司名称" aria-label="公司名称"><input v-model="country" maxlength="2" placeholder="国家代码" aria-label="国家代码"></div>
        <button class="mvp-button mvp-button-primary" :disabled="busy||(addMode==='new'?!companyName.trim():!entityId)" @click="addDealer">创建 / 打开专属价表</button>
        <p class="price-help">创建后直接进入 SKU 及规则编辑；已有专属价表不会重复建立。</p>
      </dialog>
      <div v-if="detail&&detail.book.kind!=='standard'&&detail.published&&!editing&&detail.can_edit" class="pricing-toolbar">
        <span>当前共享：{{shareStatus(detail.book)}}</span>
        <label>生成链接有效期 <select v-model="issuePeriod" aria-label="生成链接有效期"><option v-for="o in expiryOptions" :key="o.value" :value="o.value">{{o.label}}</option></select></label>
        <input v-if="issuePeriod==='custom'" v-model="issueDate" type="date" :min="todayCN()" max="2037-12-31" aria-label="生成链接截止日期">
        <span class="price-help">修改现有链接请选择「修改有效期」，无需重新生成。</span>
      </div>
      <dialog ref="expiryDialog" class="dealer-add-dialog" aria-label="修改共享有效期">
        <div class="pricing-toolbar"><h3>{{expiryTarget?.title}} · 修改共享有效期</h3><button class="mvp-button" :disabled="busy" @click="expiryDialog?.close()">关闭</button></div>
        <p v-if="expiryTarget">当前：{{shareStatus(expiryTarget)}}</p>
        <div v-if="error" role="alert" class="price-error">{{error}}</div>
        <label>新有效期 <select v-model="expiryPeriod" aria-label="新有效期"><option value="" disabled>请选择</option><option v-for="o in expiryOptions" :key="o.value" :value="o.value">{{o.label}}</option></select></label>
        <input v-if="expiryPeriod==='custom'" v-model="expiryDate" type="date" :min="todayCN()" max="2037-12-31" aria-label="自定义截止日期">
        <p class="price-help">天数从保存时起算；自定义日期含当日（北京时间）。链接及已发布报价不变，仍然可以随时撤销。</p>
        <button class="mvp-button mvp-button-primary" :disabled="busy||!expiryPeriod||(expiryPeriod==='custom'&&!expiryDate)" @click="saveExpiry">保存有效期</button>
      </dialog>
      <div v-if="shareLink" class="pricing-toolbar"><label for="share-link">只读共享链接</label><input id="share-link" :value="shareLink" readonly class="share-input" @focus="($event.target as HTMLInputElement).select()"><button class="mvp-button" @click="copyLink">复制链接</button><a :href="shareLink" target="_blank" rel="noopener noreferrer">打开当前链接</a></div>
      <section v-if="isDealerPage&&!detail" class="price-panel">
        <div class="pricing-toolbar"><h3>客户专属共享价表</h3><input v-model="bookSearch" aria-label="筛选客户价表" placeholder="搜索客户名称"></div>
        <div class="price-scroll"><table><thead><tr><th>客户</th><th>发布版本</th><th>审核状态</th><th>共享授权</th><th>操作</th></tr></thead><tbody>
          <tr v-for="b in filteredBooks" :key="b.id"><td>{{b.title}}</td><td>{{b.published_revision_id?'V'+b.published_revision_id:'未发布'}}</td><td>{{b.pending_revision_id?'待审核 V'+b.pending_revision_id:'—'}}</td><td>{{shareStatus(b)}}</td><td><div class="dealer-actions"><button class="mvp-button" :disabled="busy" @click="openBook(b.id)">打开 / 管理</button><button v-if="mayCreate" class="mvp-button" :disabled="busy||!!b.pending_revision_id" @click="openBook(b.id,'sku')">编辑 SKU</button><button v-if="mayCreate" class="mvp-button" :disabled="busy||!!b.pending_revision_id" @click="openBook(b.id,'rules')">编辑规则</button><template v-if="mayCreate||canApprove"><button v-if="b.share_issued" class="mvp-button" :disabled="busy" @click="showExpiry(b)">修改有效期</button><button class="mvp-button mvp-button-primary" :disabled="busy||!b.share_active||!b.share_recoverable" @click="accessExisting(b,'view')">查看 Share 页面</button><button class="mvp-button" :disabled="busy||!b.share_active||!b.share_recoverable" @click="accessExisting(b,'copy')">复制共享链接</button></template></div><span v-if="b.share_active&&!b.share_recoverable" class="price-help">历史链接仍有效，无法取回；可进入管理页明确确认重新生成。</span></td></tr>
          <tr v-if="!filteredBooks.length"><td colspan="5">暂无符合条件的价表。选择已有公司后可创建专属价表。</td></tr>
        </tbody></table></div>
      </section>
      <B2bSourceWorkbooks v-if="mode==='standard'&&detail&&!editing" :can-edit="detail.can_edit" :can-product-operate="!!canProductOperate" :can-approve="canApprove" :base-revision="detail.published?.id??null" :pending="!!detail.pending" @submitted="act(readBook)" />
      <template v-if="detail">
        <template v-if="editing">
          <div v-if="currentKind==='dealer'" class="pricing-toolbar"><strong>{{detail.book.title}} · 编辑专属共享页面</strong><button class="mvp-button" @click="focusEditor('sku')">SKU 清单（{{rows.length}}）</button><button class="mvp-button" @click="focusEditor('rules')">订购规则</button></div>
          <div id="dealer-sku-editor" class="pricing-toolbar"><input v-model="query" placeholder="搜索 ERP SKU 或产品名称，例如 SF036C" aria-label="搜索ERP商品" @keyup.enter="searchProducts"><button class="mvp-button" :disabled="busy" @click="searchProducts">从商品库添加</button></div>
          <div v-if="products.length" class="price-pick"><button v-for="p in products" :key="p.id" class="mvp-button" :disabled="rows.some(r=>r.product_id===p.id)" @click="addProduct(p)">{{p.sku}} · {{p.name}}<span v-if="!standard"> · 参考价 {{p.reference?.distributor_price??'待确认'}}</span></button></div>
          <section v-if="importOpen" class="price-panel">
            <h3>原始价表导入预检</h3><div class="pricing-toolbar"><input type="file" accept=".xls,.xlsx" aria-label="原始价表文件" @change="file=($event.target as HTMLInputElement).files?.[0]??null"><button class="mvp-button" :disabled="!file||busy" @click="previewImport">读取文件</button><button class="mvp-button mvp-button-primary" :disabled="!importSelected.length" @click="applyImport">加入已勾选候选价</button></div>
            <div class="price-scroll"><table><thead><tr><th>选择</th><th>来源</th><th>SKU</th><th>MSRP</th><th>批发价</th><th>经销商价</th><th>匹配</th></tr></thead><tbody><tr v-for="(r,i) in importRows" :key="i"><td><input v-if="r.product_id" v-model="importSelected" type="checkbox" :value="r.product_id"></td><td>{{r.source_sheet}} #{{r.source_row}}</td><td>{{r.sku}}</td><td>{{r.msrp}}</td><td>{{r.wholesale_price}}</td><td>{{r.distributor_price}}</td><td>{{r.product_id?'已匹配':'未匹配'}}</td></tr></tbody></table></div>
            <p v-for="(i,n) in importIssues" :key="n" class="price-error">{{i.sheet}} 第{{i.row}}行 {{i.sku}}：{{i.reason}}</p>
          </section>
          <div v-if="currentKind==='dealer'" class="pricing-toolbar"><input v-model="rowSearch" aria-label="筛选已选SKU" placeholder="筛选本客户已选 SKU"><span>{{filteredRows.length}} / {{rows.length}} 款商品</span></div><div class="price-scroll"><table class="price-edit"><thead><tr><th>SKU</th><th>产品</th><template v-if="standard"><th>MSRP</th><th>批发价</th><th>经销商价</th></template><template v-else><th>已审核参考价</th><th>拟合作 / 报价 USD</th></template><th v-if="currentKind==='dealer'">SKU MOQ</th><th>规格</th><th>特点</th><th>操作</th></tr></thead><tbody>
            <tr v-for="r in (currentKind==='dealer'?filteredRows:rows)" :key="r.product_id"><td>{{r.sku}}</td><td>{{r.name}}</td><template v-if="standard"><td><input v-model="r.msrp" :aria-label="r.sku+' MSRP'" inputmode="decimal"></td><td><input v-model="r.wholesale_price" :aria-label="r.sku+' 批发价'" inputmode="decimal"></td><td><input v-model="r.distributor_price" :aria-label="r.sku+' 经销商价'" inputmode="decimal"></td></template><template v-else><td>{{r.reference_price??'待确认'}} <button class="mvp-button" @click="refreshReference(r)">读取</button></td><td><input v-model="r.unit_price" :aria-label="r.sku+' 专属报价'" inputmode="decimal"></td></template><td v-if="currentKind==='dealer'"><input v-model.number="r.moq" type="number" min="1" :aria-label="r.sku+' MOQ'"></td><td><textarea v-model="r.specifications" rows="2" maxlength="4000"></textarea></td><td><textarea v-model="r.features" rows="2" maxlength="4000"></textarea></td><td><button class="mvp-button" @click="removeRow(r.product_id)">移除</button></td></tr>
            <tr v-if="!rows.length"><td colspan="8">请从 ERP 商品库添加商品，或导入标准价表。</td></tr><tr v-else-if="currentKind==='dealer'&&!filteredRows.length"><td colspan="8">没有匹配的已选 SKU。</td></tr></tbody></table></div>
          <section v-if="!standard" class="price-panel"><h3>授权共享库存</h3><label v-for="w in detail.warehouses" :key="w.id" class="warehouse-choice"><input v-model="warehouses" type="checkbox" :value="w.id">{{w.name}}</label><p>不选仓库则不对外展示库存；未确认数量显示 —。</p></section>
          <section v-if="currentKind==='dealer'" id="dealer-rule-editor" class="price-panel">
            <h3>{{detail.book.title}} · 经销商公开价表与订购规则</h3>
            <label><input v-model="terms.show_standard_prices" type="checkbox"> 对此经销商展示已审核的 MSRP / Wholesale / Distributor 标准价快照</label>
            <div class="fees-grid rule-description-grid">
              <label v-for="(label,key) in ruleLabels" :key="key">{{label}}<textarea v-model="terms[key]" :aria-label="label" rows="3" maxlength="1000" placeholder="留空使用标准说明"></textarea></label>
            </div>
            <div class="fees-grid">
              <label>Sample MOQ（件）<input v-model.number="terms.sample_moq" type="number" min="1" placeholder="待确认"></label>
              <label>Wholesale MOQ（件）<input v-model.number="terms.wholesale_moq" type="number" min="1" placeholder="待确认"></label>
              <label>Distributor MOQ（件）<input v-model.number="terms.distributor_moq" type="number" min="1" placeholder="待确认"></label>
              <label>Lead time<input v-model="terms.lead_time" maxlength="1000" placeholder="待确认"></label>
              <label>Payment terms<input v-model="terms.payment" maxlength="1000" placeholder="待确认"></label>
              <label>Shipping terms<input v-model="terms.shipping" maxlength="1000" placeholder="待确认"></label>
            </div><label>补充订购规则<textarea v-model="terms.notes" maxlength="1000" rows="3" style="width:100%"></textarea></label>
            <p>MOQ 和商务条件没有已确认值时不自动编造；标准价与专属价一同提交审核。</p>
          </section>
          <section v-if="currentKind==='partner'" class="price-panel"><h3>合作收费规则（USD/单）</h3><div class="fees-grid"><label v-for="(label,key) in {operation_cost:'内部仓库操作成本',estimated_shipping:'未核销暂估运费',tier_1:'1–99 件',tier_2:'100–299 件',tier_3:'300–499 件',tier_4:'500 件以上',promotion_price:'优惠实收'}" :key="key">{{label}}<input v-model="fees[key as keyof Omit<Fees,'promotion_enabled'|'effective_month'>]" inputmode="decimal"></label><label>生效月份<input v-model="fees.effective_month" type="month"></label><label><input v-model="fees.promotion_enabled" type="checkbox">开启优惠</label></div></section>
        </template>
        <template v-else>
          <GlobalGrid v-if="visibleRevision" :key="detail.book.id+'-'+visibleRevision.id" :namespace="'grid.b2b.'+currentKind+'.v1'" :title="props.mode==='approvals'?'待审核完整快照':'已发布价表'" :rows="gridRows" :columns="gridColumns" :required-column-ids="['sku','name']" :show-search="true" :client-csv-export="false" />
          <div v-else class="price-panel">尚未发布价表。员工提交后由管理员审核。</div>
          <section v-if="isDealerPage&&detail.published" class="price-panel" aria-label="当前已发布订购规则">
            <div class="pricing-toolbar"><h3>当前已发布订购规则 · V{{detail.published.id}}</h3><button v-if="detail.can_edit&&!pending" class="mvp-button" @click="focusEditor('rules')">修改本客户规则</button></div>
            <p>公开标准价：{{publishedTerms?.show_standard_prices?'是':'否'}} · Sample MOQ {{publishedTerms?.sample_moq??'待确认'}} · Wholesale MOQ {{publishedTerms?.wholesale_moq??'待确认'}} · Distributor MOQ {{publishedTerms?.distributor_moq??'待确认'}}</p>
            <div class="rule-summary" v-for="(label,key) in ruleLabels" :key="key"><template v-if="publishedTerms?.[key]"><strong>{{label}}</strong><p>{{publishedTerms[key]}}</p></template></div>
            <p>Lead time：{{publishedTerms?.lead_time||'待确认'}} · Payment：{{publishedTerms?.payment||'待确认'}} · Shipping：{{publishedTerms?.shipping||'待确认'}}</p><p v-if="publishedTerms?.notes" class="rule-summary">{{publishedTerms.notes}}</p>
          </section>
          <section v-if="pending" class="price-panel"><h3>待审版本 V{{pending.id}} · {{pending.payload.rows.length}} 项</h3><div v-if="mode!=='approvals'" class="price-scroll"><table><thead><tr><th>SKU</th><th>产品</th><th>拟发布价 USD</th></tr></thead><tbody><tr v-for="r in pending.payload.rows" :key="r.product_id"><td>{{r.sku}}</td><td>{{r.name}}</td><td>{{standard?r.distributor_price:r.unit_price}}</td></tr></tbody></table></div>
            <div v-if="pending.payload.terms" class="fee-summary">
              公开标准价：{{pending.payload.terms.show_standard_prices?'是':'否'}} · Sample MOQ {{pending.payload.terms.sample_moq??'待确认'}} · Wholesale MOQ {{pending.payload.terms.wholesale_moq??'待确认'}} · Distributor MOQ {{pending.payload.terms.distributor_moq??'待确认'}}<br>
              Lead time: {{pending.payload.terms.lead_time||'待确认'}} · Payment: {{pending.payload.terms.payment||'待确认'}} · Shipping: {{pending.payload.terms.shipping||'待确认'}} · {{pending.payload.terms.notes}}
              <div v-for="(label,key) in ruleLabels" :key="key" class="rule-summary"><template v-if="pending.payload.terms[key]"><strong>{{label}}</strong><p>{{pending.payload.terms[key]}}</p></template></div>
            </div>
            <div v-if="pending.payload.fees" class="fee-summary">待审收费：{{pending.payload.fees.effective_month}} · 暂估 {{pending.payload.fees.estimated_shipping}} · 标准 {{pending.payload.fees.tier_1}}/{{pending.payload.fees.tier_2}}/{{pending.payload.fees.tier_3}}/{{pending.payload.fees.tier_4}} · 优惠 {{pending.payload.fees.promotion_enabled?pending.payload.fees.promotion_price:'关闭'}} · 内部操作成本 {{pending.payload.fees.operation_cost}}</div>
            <div v-if="canApprove" class="pricing-toolbar"><input v-model="reviewNote" maxlength="500" placeholder="审核意见" aria-label="审核意见"><button class="mvp-button" :disabled="busy||selfReview||!reviewNote.trim()" @click="review(false)">驳回</button><button class="mvp-button mvp-button-primary" :disabled="busy||selfReview||!reviewNote.trim()" @click="review(true)">批准并发布</button><span v-if="selfReview">提交人不能审核自己的版本。</span></div>
          </section>
        </template>
      </template>
      <p class="price-help">价表仅引用 ERP 正式商品身份。员工提交的修改需独立审核；共享仅展示已发布专属价及获授权库存，不包含内部成本、其他客户报价。收费规则仅为价表版本资料，本期不执行财务结算。</p>
    </section>
  </PageLayout>
</template>
<style scoped>
.pricing-heading,.pricing-toolbar{display:flex;align-items:center;gap:8px;flex-wrap:wrap}.pricing-heading h2{margin:0}.pricing-heading span{font-size:12px;color:#64748b}.pricing-heading .pending{color:#a16207}.pricing-toolbar{margin:8px 0}.pricing-toolbar input,.pricing-toolbar select,.price-edit input,.price-edit textarea,.fees-grid input:not([type=checkbox]){border:1px solid #cbd5e1;border-radius:4px;padding:6px 8px;background:var(--erp-surface,#fff);color:inherit}.pricing-toolbar input{min-width:160px}.share-input{flex:1}.price-panel{border:1px solid #e2e8f0;border-radius:6px;padding:10px;margin:10px 0}.price-panel h3{font-size:14px;margin:0 0 8px}.price-scroll{overflow:auto;max-height:62vh}.price-scroll table{width:100%;border-collapse:collapse;font-size:12px}.price-scroll th,.price-scroll td{border-bottom:1px solid #e2e8f0;text-align:left;padding:6px;vertical-align:middle}.price-scroll th{position:sticky;top:0;background:#f1f5f9;color:#334155}.price-edit input{width:105px}.price-edit textarea{min-width:160px;width:100%}.price-edit td:first-child{white-space:nowrap}.price-pick{display:flex;flex-wrap:wrap;gap:5px;margin:8px 0}.price-error{color:#b91c1c;font-size:13px}.price-notice{color:#166534;font-size:13px}.warehouse-choice{display:inline-flex;gap:4px;margin-right:10px}.fees-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(145px,1fr));gap:8px}.fees-grid label{display:flex;gap:4px;flex-direction:column;font-size:12px}.dealer-actions{display:flex;gap:5px;flex-wrap:wrap}.dealer-add-dialog{width:min(560px,92vw);border:1px solid #cbd5e1;border-radius:10px;padding:20px;color:inherit;background:var(--erp-surface,#fff)}.dealer-add-dialog::backdrop{background:#0006}.dealer-add-dialog h3{flex:1;margin:0}.rule-description-grid{margin:10px 0;grid-template-columns:repeat(auto-fit,minmax(220px,1fr))}.rule-description-grid textarea{width:100%;resize:vertical;border:1px solid #cbd5e1;border-radius:4px;padding:6px 8px;color:inherit;background:var(--erp-surface,#fff)}.rule-summary{white-space:pre-wrap;overflow-wrap:anywhere}.rule-summary p{margin:3px 0 8px}#dealer-sku-editor,#dealer-rule-editor{scroll-margin-top:15px}.price-help,.fee-summary{color:#64748b;font-size:12px;margin:12px 0}
</style>
