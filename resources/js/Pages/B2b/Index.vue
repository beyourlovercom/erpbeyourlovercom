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
type Book={share_slug?:string|null;share_password_required?:boolean;selection_mode?:string;override_count?:number;inherit_terms?:boolean;id:number;entity_id:number|null;kind:string;title:string;published_revision_id:number|null;pending_revision_id:number|null;share_issued:boolean;share_expires_label:string|null;share_active:boolean;share_recoverable:boolean;share_expires_at:string|null}
type Row={catalogue_brand?:string|null;price_override?:boolean;moq?:number|null;public_tiers?:{msrp?:string;wholesale_price?:string;distributor_price?:string};product_id:number;sku:string;name:string;brand?:string|null;msrp?:string;wholesale_price?:string;distributor_price?:string;unit_price?:string;reference_revision_id?:number;reference_price?:string;specifications?:string;features?:string}
type Fees={operation_cost:string;estimated_shipping:string;tier_1:string;tier_2:string;tier_3:string;tier_4:string;promotion_price:string;promotion_enabled:boolean;effective_month:string}
type Terms={msrp_description?:string;wholesale_description?:string;distributor_description?:string;your_price_description?:string;show_standard_prices:boolean;sample_moq:number|null;wholesale_moq:number|null;distributor_moq:number|null;lead_time:string;payment:string;shipping:string;notes:string}
type Policy={scope:'all'|'custom';selected_ids:number[];excluded_ids:number[];inherit_terms:boolean}
type Payload={policy?:Policy;override_rows?:Row[];terms?:Terms;currency:string;rows:Row[];warehouse_ids:number[];fees?:Fees}
type Revision={id:number;payload:Payload;submitted_by:number;reviewed_at:string|null}
type Detail={book:Book;published:Revision|null;pending:Revision|null;can_edit:boolean;default_terms?:Partial<Terms>;warehouses:{id:number;name:string}[]}
type Product={catalogue_brand?:string|null;id:number;sku:string;name:string;brand?:string;specifications?:string;features?:string;reference:null|{distributor_price:string;currency:string;revision_id:number}}
type Entity={id:number;name:string;country_code?:string}
type ImportRow=Partial<Row>&{product_id:number|null;sku:string;source_name:string;source_sheet:string;source_row:number}
const props=defineProps<{mode:string;partnerId?:number|null;canB2bOperate:boolean;canPartnerOperate:boolean;canApprove:boolean;canProductOperate?:boolean}>()
const title=computed(()=>({standard:'产品报价总表',dealer:'经销商管理',quotes:'专属报价单',approvals:'价格审核',partner:'合作资料'} as Record<string,string>)[props.mode]??'B2B')
const kind=computed(()=>props.mode==='quotes'||props.mode==='dealer'?'dealer':props.mode)
const mayCreate=computed(()=>kind.value==='partner'?props.canPartnerOperate:props.canB2bOperate)
const books=ref<Book[]>([]), entities=ref<Entity[]>([]), selected=ref<number|null>(null), detail=ref<Detail|null>(null)
const editing=ref(false), busy=ref(false), error=ref(''), notice=ref(''), reviewNote=ref(''), shareLink=ref('')
const expiryOptions=[{value:'forever',label:'永久有效'},{value:'7',label:'7天'},{value:'30',label:'30天'},{value:'90',label:'90天'},{value:'365',label:'365天'},{value:'custom',label:'自定义截止日期'}]
const issuePeriod=ref('forever'),issueDate=ref('')
const activeBrand=ref<'BYL'|'MOMONII'>('BYL'), brandShares=ref<Record<string,Book|null>>({})
const brandNames={BYL:'BeYourLover',MOMONII:'MOMONII'}
const brandBook=computed(()=>brandShares.value[activeBrand.value]??null)
function rowBrand(r:{catalogue_brand?:string|null;brand?:string|null}){if(r.catalogue_brand)return r.catalogue_brand;const b=(r.brand??'').trim().toUpperCase();return ['BYL','BEYOURLOVER'].includes(b)?'BYL':['MOMONI','MOMONII'].includes(b)?'MOMONII':null}
async function loadBrandShares(){brandShares.value=(await axios.get('/b2b/data/brand-shares')).data.brands}
function switchBrand(b:'BYL'|'MOMONII'){if(busy.value||b===activeBrand.value||!mayLeave())return;resetEditing();activeBrand.value=b}

const expiryDialog=ref<HTMLDialogElement|null>(null),expiryTarget=ref<Book|null>(null),expiryPeriod=ref(''),expiryDate=ref('')
const todayCN=()=>new Intl.DateTimeFormat('sv-SE',{timeZone:'Asia/Shanghai',year:'numeric',month:'2-digit',day:'2-digit'}).format(new Date())
function shareStatus(b:Book){return !b.share_issued?'未启用':!b.share_active?'已过期 · '+b.share_expires_label:b.share_expires_at===null?'永久有效':'有效至 '+b.share_expires_label}
function expiryPayload(period:string,date:string){return {period,expires_on:period==='custom'?date:null}}
function showExpiry(b:Book){if(busy.value)return;expiryTarget.value=b;expiryPeriod.value='';expiryDate.value='';error.value='';expiryDialog.value?.showModal()}
async function saveExpiry(){const b=expiryTarget.value;if(!b||!expiryPeriod.value||busy.value)return;if(!b.share_active&&!window.confirm('恢复已过期的原共享链接？原持有人将重新获得访问权限。'))return;await act(async()=>{
 const {data}=await axios.post('/b2b/data/books/'+b.id+'/share-expiry',expiryPayload(expiryPeriod.value,expiryDate.value))
 books.value=books.value.map(x=>x.id===b.id?data.book:x)
 if(b.kind==='brand_share')await loadBrandShares()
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
const dynamic=ref(false),draftPreview=ref(false),policy=ref<Policy>({scope:'all',selected_ids:[],excluded_ids:[],inherit_terms:true}), overrides=ref<Row[]>([]),overrideId=ref<number|null>(null),dynamicQuery=ref(''),dynamicBrand=ref('')
const selectedProducts=computed(()=>catalogue.value.filter(p=>policy.value.scope==='all'?!policy.value.excluded_ids.includes(p.id):policy.value.selected_ids.includes(p.id)))
const dynamicProducts=computed(()=>catalogue.value.filter(p=>(!dynamicBrand.value||rowBrand(p)===dynamicBrand.value)&&[p.sku,p.name].join(' ').toLowerCase().includes(dynamicQuery.value.trim().toLowerCase())))
function changeScope(scope:'all'|'custom'){if(scope==='custom'&&policy.value.scope==='all')policy.value.selected_ids=selectedProducts.value.map(p=>p.id);policy.value.scope=scope}
function toggleProduct(id:number,on:boolean){const k=policy.value.scope==='all'?'excluded_ids':'selected_ids';const include=policy.value.scope==='all'?!on:on;policy.value[k]=policy.value[k].filter(x=>x!==id);if(include)policy.value[k].push(id)}
function allDynamic(){policy.value.scope='all';policy.value.excluded_ids=[]}
function addOverride(){const p=selectedProducts.value.find(p=>p.id===overrideId.value);if(!p||overrides.value.some(r=>r.product_id===p.id))return;overrides.value.push({product_id:p.id,sku:p.sku,name:p.name,unit_price:p.reference?.distributor_price??'',moq:null});overrideId.value=null}
async function initDynamic(){await act(async()=>{await readCatalogue();const old=detail.value?.published?.payload;if(old&&!old.policy){const missing=old.rows.filter(r=>!catalogue.value.some(p=>p.id===r.product_id&&p.sku===r.sku));if(missing.length){error.value='历史报价含未发布标准价商品，请先补充标准价表。原报价保持不变。';return}if(!window.confirm('转为动态继承？现有专属价和规则全部保留，之后可逐项取消覆盖。'))return;policy.value={scope:'custom',selected_ids:old.rows.map(r=>r.product_id),excluded_ids:[],inherit_terms:false};overrides.value=old.rows.map(r=>({...r}));}else{policy.value=old?.policy?JSON.parse(JSON.stringify(old.policy)):{scope:'all',selected_ids:[],excluded_ids:[],inherit_terms:true};overrides.value=(old?.override_rows??[]).map(r=>({...r}));}dynamic.value=true;dynamicQuery.value='';dynamicBrand.value='';overrideId.value=null;})}
async function submitDynamic(){if(!detail.value||!selectedProducts.value.length||busy.value)return;if(!window.confirm('确认保存并发布？客户继承最新标准报价，专属价格保持覆盖。'))return;await act(async()=>{await axios.post('/b2b/data/books/'+detail.value!.book.id+'/submit',{base_revision_id:detail.value!.published?.id??null,currency:'USD',policy:policy.value,rows:overrides.value.map(r=>({product_id:r.product_id,sku:r.sku,unit_price:r.unit_price||null,moq:r.moq||null})),terms:terms.value,warehouse_ids:warehouses.value});await loadBooks();await readBook();notice.value='已保存并发布。'})}
const catalogue=ref<Product[]>([]), catalogueRevision=ref<number|null>(null), catalogueTerms=ref<Partial<Terms>>({}), pickerOpen=ref(false), pickerSearch=ref(''), pickerBrand=ref(''), pickerIds=ref<number[]>([])
const pickerBrands=computed(()=>[...new Set(catalogue.value.map(p=>p.brand).filter(Boolean))].sort())
const pickerRows=computed(()=>catalogue.value.filter(p=>(!pickerBrand.value||p.brand===pickerBrand.value)&&[p.sku,p.name,p.brand].join(' ').toLowerCase().includes(pickerSearch.value.trim().toLowerCase())))
async function readCatalogue(){const {data}=await axios.get('/b2b/data/approved-catalogue');catalogue.value=data.products;catalogueRevision.value=data.revision_id;catalogueTerms.value=data.terms??{}}
async function openPicker(){await act(async()=>{await readCatalogue();pickerSearch.value='';pickerBrand.value='';pickerIds.value=[];pickerOpen.value=true})}
function selectFiltered(){pickerIds.value=[...new Set([...pickerIds.value,...pickerRows.value.filter(p=>!rows.value.some(r=>r.product_id===p.id)).map(p=>p.id)])]}
function appendApproved(items:Product[]){const existing=new Set(rows.value.map(r=>r.product_id));const additions=items.filter(p=>!existing.has(p.id));if(rows.value.length+additions.length>500){error.value='单份报价最多500款，请减少选品；未添加任何商品。';return false}for(const p of additions){rows.value.push({product_id:p.id,sku:p.sku,name:p.name,brand:p.brand,specifications:p.specifications??'',features:p.features??'',unit_price:p.reference?.distributor_price??'',reference_revision_id:p.reference?.revision_id,reference_price:p.reference?.distributor_price})}notice.value='已加入 '+additions.length+' 款，已有专属价格及规则保留。';return true}
async function selectAllProducts(){await act(async()=>{await readCatalogue();if(!catalogue.value.length){error.value='标准价表尚无已发布商品，请先确认发布标准价表。';return}appendApproved(catalogue.value)})}
function confirmPicker(){if(appendApproved(catalogue.value.filter(p=>pickerIds.value.includes(p.id))))pickerOpen.value=false}
async function inheritRules(){await act(async()=>{await readCatalogue();if(!catalogueRevision.value){error.value='请先发布标准价表。';return}if(!window.confirm('使用最新已发布通用订购规则替换当前编辑中的规则？'))return;terms.value={...defaultTerms(),...catalogueTerms.value};notice.value='已继承通用订购规则。'})}
async function copyGeneralShare(){if(!detail.value?.published||busy.value)return;const b=brandBook.value;if(b?.share_active&&b.share_recoverable&&b.share_slug){await accessExisting(b,'copy');return}if(b?.share_issued&&!b.share_active){error.value='已有共享链接，请先调整有效期。';return}if(!window.confirm('生成 '+brandNames[activeBrand.value]+' 长期通用报价链接？'))return;await act(async()=>{const {data}=await axios.post('/b2b/data/brand-shares',{brand:activeBrand.value});await loadBrandShares();shareLink.value=window.location.origin+data.path;await copyLink()})}
const shortDialog=ref<HTMLDialogElement|null>(null),shortTarget=ref<Book|null>(null),shortSlug=ref(''),shortPassword=ref(''),shortAction=ref<'keep'|'set'|'remove'>('keep'),shortCopy=ref(false)
function openShortSettings(b:Book,copy=false){shortTarget.value=b;shortSlug.value=b.share_slug||'';shortPassword.value='';shortAction.value='keep';shortCopy.value=copy;error.value='';shortDialog.value?.showModal()}
async function saveShortSettings(){const b=shortTarget.value;if(!b||!shortSlug.value)return;if(!b.share_password_required&&shortAction.value!=='set'&&!window.confirm('未设置访问密码，知道或猜到简称的人均可查看本客户报价。确认继续？'))return;if(shortAction.value==='remove'&&!window.confirm('移除密码后，本客户报价可直接访问。确认？'))return;await act(async()=>{const {data}=await axios.post('/b2b/data/books/'+b.id+'/short-share',{slug:shortSlug.value,password_action:shortAction.value,...(shortAction.value==='set'?{password:shortPassword.value}:{})});shortPassword.value='';shortDialog.value?.close();await loadBooks();if(detail.value?.book.id===b.id)await readBook();notice.value='短链接设置已保存。';if(shortCopy.value){if(data.book.share_active){shareLink.value=window.location.origin+'/b2b/share/'+data.book.share_slug;await copyLink()}else if(!data.book.share_issued){const {data:issued}=await axios.post('/b2b/data/books/'+b.id+'/share',{revoke:false,reuse:true,period:'forever'});await loadBooks();if(detail.value?.book.id===b.id)await readBook();shareLink.value=window.location.origin+issued.path;await copyLink()}}})}
async function copyDealerLink(b:Book){if(busy.value||!b.published_revision_id)return;if(!b.share_slug){openShortSettings(b,true);return}if(b.share_active&&b.share_recoverable){await accessExisting(b,'copy');return}if(b.share_issued){error.value='已有链接，请在管理页调整有效期或重新生成。';return}if(!window.confirm('生成 '+b.title+' 的长期专属报价链接？'))return;await act(async()=>{const {data}=await axios.post('/b2b/data/books/'+b.id+'/share',{revoke:false,reuse:true,period:'forever'});await loadBooks();if(detail.value?.book.id===b.id)await readBook();shareLink.value=window.location.origin+data.path;await copyLink()})}
async function revokeBrand(){const b=brandBook.value;if(!b||!window.confirm('撤销本品牌通用报价链接？'))return;await act(async()=>{await axios.post('/b2b/data/books/'+b.id+'/share',{revoke:true});await loadBrandShares();shareLink.value='';notice.value='本品牌链接已撤销。'})}


const file=ref<File|null>(null), importRows=ref<ImportRow[]>([]), importIssues=ref<{sheet:string;row:number;sku:string;reason:string}[]>([])
const importSelected=ref<number[]>([]), importOpen=ref(false)
const currentKind=computed(()=>detail.value?.book.kind??kind.value)
const standard=computed(()=>currentKind.value==='standard')
const visibleRevision=computed(()=>props.mode==='approvals'?detail.value?.pending:detail.value?.published)
const publishedRows=computed(()=>{const list=visibleRevision.value?.payload.rows??[];return standard.value?list.filter(r=>rowBrand(r)===activeBrand.value):list})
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
function resetEditing(){editing.value=false;dynamic.value=false;draftPreview.value=false;pickerOpen.value=false;pickerIds.value=[];issuePeriod.value='forever';issueDate.value='';rowSearch.value='';shareLink.value='';importOpen.value=false;importRows.value=[];importIssues.value=[];importSelected.value=[];query.value='';products.value=[]}
async function loadBooks(){const {data}=await axios.get('/b2b/data/books',{params:{kind:kind.value}});books.value=data.books}
async function fetchEntities(){const {data}=await axios.get('/b2b/data/entities',{params:{kind:kind.value,search:entityQuery.value}});entities.value=data.entities}
async function openBook(id:number,section?:'sku'|'rules'){if(busy.value||!mayLeave())return;await act(async()=>{const {data}=await axios.get('/b2b/data/books/'+id);selected.value=id;detail.value=data;resetEditing()});if(section&&selected.value===id&&!error.value)await focusEditor(section)}
async function readBook(){if(!selected.value){detail.value=null;return}const {data}=await axios.get('/b2b/data/books/'+selected.value);detail.value=data;resetEditing()}
async function load(){await act(async()=>{await loadBooks();if(kind.value==='standard'){selected.value=books.value[0]?.id??null;await readBook();await loadBrandShares()}else if(kind.value==='dealer'||kind.value==='partner'){await fetchEntities();if(kind.value==='partner'&&props.partnerId){entityId.value=props.partnerId;const existing=books.value.find(b=>b.entity_id===props.partnerId);if(existing){selected.value=existing.id;await readBook()}}}})}
async function createCompany(){if(!companyName.value.trim()||busy.value||!mayLeave())return;await act(async()=>{const {data}=await axios.post('/b2b/data/companies',{name:companyName.value,country_code:country.value||null});companyName.value='';country.value='';await fetchEntities();entityId.value=data.entity.id;notice.value='公司档案已创建。'})}
async function ensureBook(){if(!entityId.value||busy.value||!mayLeave())return;await act(async()=>{const {data}=await axios.post('/b2b/data/books',{kind:kind.value,entity_id:entityId.value});await loadBooks();selected.value=data.book.id;await readBook();notice.value='已打开专属价表。'})}
function showAddDealer(){if(busy.value)return;addMode.value='existing';entityId.value=null;entityQuery.value='';companyName.value='';country.value='';addDialog.value?.showModal();void act(fetchEntities)}
async function addDealer(){if(busy.value)return;await act(async()=>{
  const result=addMode.value==='new'?await axios.post('/b2b/data/companies',{name:companyName.value.trim(),country_code:country.value.trim().toUpperCase()||null,initialize_book:true}):await axios.post('/b2b/data/books',{kind:'dealer',entity_id:entityId.value})
  await loadBooks();selected.value=result.data.book.id;await readBook();addDialog.value?.close();notice.value='已打开专属价表。'
});if(!error.value&&detail.value?.can_edit&&!pending.value)edit()}
function edit(){if(busy.value||!detail.value?.can_edit||pending.value)return;rowSearch.value='';rows.value=(detail.value.published?.payload.rows??[]).map(r=>({...r}));warehouses.value=[...(detail.value.published?.payload.warehouse_ids??[])];fees.value=detail.value.published?.payload.fees?{...detail.value.published.payload.fees}:defaultFees();terms.value=detail.value.published?.payload.terms?{...defaultTerms(),...detail.value.published.payload.terms}:{...defaultTerms(),...detail.value.default_terms};editing.value=true;notice.value='';error.value='';if(currentKind.value==='dealer'&&(!detail.value.published||detail.value.published.payload.policy))void initDynamic()}
async function searchProducts(){if(!query.value.trim())return;await act(async()=>{const {data}=await axios.get('/b2b/data/products',{params:{search:query.value,kind:currentKind.value}});products.value=data.products})}
function addProduct(p:Product){if(rows.value.some(r=>r.product_id===p.id))return;const row:Row={product_id:p.id,sku:p.sku,name:p.name,brand:p.brand,specifications:'',features:''};if(standard.value)Object.assign(row,{catalogue_brand:activeBrand.value,msrp:'',wholesale_price:'',distributor_price:''});else Object.assign(row,{unit_price:p.reference?.distributor_price??'',reference_revision_id:p.reference?.revision_id,reference_price:p.reference?.distributor_price});rows.value.push(row);products.value=[];query.value=''}
function removeRow(id:number){rows.value=rows.value.filter(r=>r.product_id!==id)}
async function refreshReference(row:Row){await act(async()=>{const {data}=await axios.get('/b2b/data/products',{params:{search:row.sku,kind:currentKind.value}});const p=(data.products as Product[]).find(p=>p.id===row.product_id);if(!p?.reference){row.reference_revision_id=undefined;row.reference_price=undefined;notice.value='没有已发布经销商参考价，请人工报价。';return}row.reference_revision_id=p.reference.revision_id;row.reference_price=p.reference.distributor_price;notice.value='参考价已更新，拟报价保持不变。'})}
async function previewImport(){if(!file.value)return;await act(async()=>{const data=new FormData();data.append('file',file.value!);const result=await axios.post('/b2b/data/import-preview',data);importRows.value=result.data.rows;importIssues.value=result.data.issues;importSelected.value=importRows.value.filter(r=>r.product_id!==null).map(r=>r.product_id!);notice.value='已读取候选价格，尚未保存或发布。'})}
function applyImport(){for(const item of importRows.value){if(!item.product_id||!importSelected.value.includes(item.product_id))continue;const r:Row={product_id:item.product_id,sku:item.sku,name:item.name??item.source_name,brand:item.brand,catalogue_brand:activeBrand.value,msrp:item.msrp,wholesale_price:item.wholesale_price,distributor_price:item.distributor_price,specifications:item.specifications??'',features:item.features??''};const index=rows.value.findIndex(x=>x.product_id===r.product_id);if(index>=0)rows.value[index]=r;else rows.value.push(r)}importOpen.value=false;notice.value='已加入编辑区，确认后发布。'}
async function submit(){if(!detail.value||!rows.value.length)return;const direct=currentKind.value!=='partner';if(!window.confirm(direct?'确认发布当前完整价表？现有共享链接将显示本次发布版本。':'提交当前完整价表审核？审核前不会修改已发布价格。'))return;await act(async()=>{await axios.post('/b2b/data/books/'+detail.value!.book.id+'/submit',{base_revision_id:detail.value!.published?.id??null,currency:'USD',rows:rows.value.map(r=>({...r,moq:r.moq==null||String(r.moq)===''?null:r.moq})),warehouse_ids:warehouses.value,...(currentKind.value==='partner'?{fees:fees.value}:(currentKind.value==='dealer'||standard.value)?{terms:{...terms.value,sample_moq:terms.value.sample_moq==null||String(terms.value.sample_moq)===''?null:terms.value.sample_moq,wholesale_moq:terms.value.wholesale_moq==null||String(terms.value.wholesale_moq)===''?null:terms.value.wholesale_moq,distributor_moq:terms.value.distributor_moq==null||String(terms.value.distributor_moq)===''?null:terms.value.distributor_moq}}:{})});await loadBooks();await readBook();notice.value=direct?'已保存并发布。':'待管理员审核，已发布版本保持不变。'})}
async function review(approve:boolean){if(!detail.value?.pending||!reviewNote.value.trim())return;if(!window.confirm(approve?'批准并发布此版本？':'驳回此版本？'))return;await act(async()=>{await axios.post('/b2b/data/books/'+detail.value!.book.id+'/review',{revision_id:detail.value!.pending!.id,approve,note:reviewNote.value});reviewNote.value='';await loadBooks();await readBook();notice.value=approve?'已发布。':'已驳回，原发布版本不变。'})}
async function share(revoke:boolean){if(!detail.value)return;if(!revoke&&currentKind.value==='dealer'&&!detail.value.book.share_slug){openShortSettings(detail.value.book,true);return}if(!window.confirm(revoke?'撤销现有共享链接？':('生成共享链接（'+expiryOptions.find(o=>o.value===issuePeriod.value)?.label+'）？旧链接将失效。')))return;await act(async()=>{const {data}=await axios.post('/b2b/data/books/'+detail.value!.book.id+'/share',{revoke,...(revoke?{}:expiryPayload(issuePeriod.value,issueDate.value))});await loadBooks();await readBook();shareLink.value=data.path?window.location.origin+data.path:'';notice.value=revoke?'链接已撤销。':'共享链接已生成，可随时从后台查看或复制。'})}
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
const standardEditRows=computed(()=>rows.value.filter(r=>rowBrand(r)===activeBrand.value&&[r.sku,r.name].join(' ').toLowerCase().includes(rowSearch.value.toLowerCase())))
const gridRows=computed(()=>publishedRows.value.map(r=>({...r,id:r.product_id} as Record<string,unknown>)))
const gridColumns=computed<ColDef<Record<string,unknown>>[]>(()=>[
 {field:'sku',headerName:'SKU',width:120,pinned:'left'},{field:'name',headerName:'产品名称',width:200},{field:'brand',headerName:'品牌',width:130},
 ...(standard.value?[{field:'msrp',headerName:'MSRP USD',width:115},{field:'wholesale_price',headerName:'批发价 USD',width:115},{field:'distributor_price',headerName:'经销商价 USD',width:130}]:[{field:'unit_price',headerName:'专属价 USD',width:135},{field:'reference_price',headerName:'参考经销价 USD',width:145},...(currentKind.value==='dealer'?[{field:'moq',headerName:'SKU MOQ',width:100},{field:'public_tiers.msrp',headerName:'公开 MSRP',width:115},{field:'public_tiers.wholesale_price',headerName:'公开批发价',width:115},{field:'public_tiers.distributor_price',headerName:'公开经销价',width:115}]:[])]),
 {field:'specifications',headerName:'规格',width:210},{field:'features',headerName:'特点',width:210},
])
const currentUser=usePage().props.auth as {user?:{id?:number}}|undefined
const selfReview=computed(()=>currentKind.value==='partner'&&pending.value?.submitted_by===currentUser?.user?.id)
const canResolvePending=computed(()=>currentKind.value==='partner'?props.canApprove:!!detail.value?.can_edit)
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
          <button v-if="(isDealerPage||mode==='approvals')&&detail" class="mvp-button" :disabled="busy" @click="backToBooks">{{mode==='approvals'?'返回审核队列':'全部客户'}}</button>
          <template v-if="detail?.can_edit&&!editing&&!pending"><button class="mvp-button mvp-button-primary" :disabled="busy" @click="edit">编辑 / 添加商品</button><button v-if="currentKind==='dealer'&&!detail.published?.payload.policy" class="mvp-button" :disabled="busy" @click="focusEditor('rules')">编辑订购规则</button></template>
          <template v-if="editing"><button v-if="standard" class="mvp-button" @click="importOpen=!importOpen">导入原始价表 XLS/XLSX</button><button class="mvp-button" @click="resetEditing">取消</button><button class="mvp-button mvp-button-primary" :disabled="busy||(dynamic?!selectedProducts.length:!rows.length)" @click="dynamic?submitDynamic():submit()">{{currentKind==='partner'?'提交管理员审核':'保存并发布'}}</button></template>
          <template v-if="detail&&!standard&&detail.published&&!editing&&detail.can_edit"><button v-if="detail.book.share_active&&detail.book.share_recoverable" class="mvp-button" :disabled="busy" @click="accessExisting(detail.book,'view')">查看 Share 页面</button><button v-if="detail.book.share_active&&detail.book.share_recoverable" class="mvp-button" :disabled="busy" @click="accessExisting(detail.book,'copy')">复制共享链接</button><button class="mvp-button" :disabled="busy||(issuePeriod==='custom'&&!issueDate)" @click="share(false)">{{detail.book.share_issued?'重新生成共享链接':'生成共享链接'}}</button><button v-if="detail.book.share_issued" class="mvp-button" :disabled="busy" @click="showExpiry(detail.book)">修改有效期</button><button v-if="detail.book.share_issued" class="mvp-button" :disabled="busy" @click="share(true)">撤销链接</button></template>
        </div>
      </div>
      <div v-if="error" role="alert" class="price-error">{{error}}</div><div v-if="notice" role="status" class="price-notice">{{notice}}</div>
      <section v-if="kind!=='standard'&&!isDealerPage" class="price-panel selection-panel">
        <h3>{{mode==='approvals'?'审核队列':'选择合作价表'}}</h3><div class="pricing-toolbar">
        <template v-if="kind==='dealer'||kind==='partner'"><input v-model="entityQuery" placeholder="搜索已有公司 / 合作商" aria-label="搜索公司或合作商" @keyup.enter="act(fetchEntities)"><button class="mvp-button" @click="act(fetchEntities)">搜索</button><select v-model="entityId" aria-label="选择公司或合作商"><option :value="null">请选择</option><option v-for="e in entities" :key="e.id" :value="e.id">{{e.name}}</option></select><button v-if="mayCreate" class="mvp-button" :disabled="!entityId||busy" @click="ensureBook">打开专属价表</button></template>
        <select :disabled="busy" :value="selected??''" aria-label="选择已有价表" @change="selectExisting"><option value="" disabled>选择已有价表</option><option v-for="b in books" :key="b.id" :value="b.id">{{b.title}}{{b.pending_revision_id?' · 待审核':''}}</option></select>
      </div></section>
      <section v-if="mode==='approvals'&&!detail" class="price-panel">
        <div class="pricing-toolbar"><h3>待审核价表 · {{books.filter(b=>b.pending_revision_id).length}} 项</h3><input v-model="bookSearch" aria-label="筛选待审核价表" placeholder="搜索价表名称"></div>
        <div class="price-scroll"><table><thead><tr><th>价表名称</th><th>已发布版本</th><th>审核状态</th><th>操作</th></tr></thead><tbody>
          <tr v-for="b in filteredBooks.filter(b=>b.pending_revision_id)" :key="b.id"><td class="customer-name">{{b.title}}</td><td>{{b.published_revision_id?'V'+b.published_revision_id:'未发布'}}</td><td><span class="price-state waiting">待审核 V{{b.pending_revision_id}}</span></td><td><button class="mvp-button" :disabled="busy" @click="openBook(b.id)">查看待审版本</button></td></tr>
          <tr v-if="!filteredBooks.some(b=>b.pending_revision_id)"><td colspan="4" class="price-empty">暂无符合条件的待审核价表。</td></tr>
        </tbody></table></div>
      </section>
      <dialog v-if="isDealerPage&&mayCreate" ref="addDialog" class="dealer-add-dialog" aria-label="新增经销商">
        <div class="pricing-toolbar"><h3>新增经销商</h3><button class="mvp-button" :disabled="busy" @click="addDialog?.close()">关闭</button></div>
        <div class="pricing-toolbar"><label><input v-model="addMode" type="radio" value="existing"> 使用已有公司</label><label><input v-model="addMode" type="radio" value="new"> 创建新公司</label></div>
        <div v-if="error" role="alert" class="price-error">{{error}}</div>
        <div v-if="addMode==='existing'" class="pricing-toolbar"><input v-model="entityQuery" placeholder="搜索已有公司" aria-label="搜索公司或合作商" @keyup.enter="act(fetchEntities)"><button class="mvp-button" :disabled="busy" @click="act(fetchEntities)">搜索</button><select v-model="entityId" aria-label="选择公司或合作商"><option :value="null">请选择</option><option v-for="e in entities" :key="e.id" :value="e.id">{{e.name}}</option></select></div>
        <div v-else class="pricing-toolbar"><input v-model="companyName" maxlength="255" placeholder="经销商公司名称" aria-label="公司名称"><input v-model="country" maxlength="2" placeholder="国家代码" aria-label="国家代码"></div>
        <button class="mvp-button mvp-button-primary" :disabled="busy||(addMode==='new'?!companyName.trim():!entityId)" @click="addDealer">创建 / 打开专属价表</button>
        <p class="price-help">创建后直接进入 SKU 及规则编辑；已有专属价表不会重复建立。</p>
      </dialog>
      <div v-if="detail&&!standard&&detail.published&&!editing&&detail.can_edit" class="pricing-toolbar">
        <span>当前共享：{{shareStatus(detail.book)}}</span>
        <template v-if="currentKind==='dealer'"><span v-if="detail.book.share_slug">/b2b/share/{{detail.book.share_slug}} · {{detail.book.share_password_required?'密码保护':'无需密码'}}</span><button class="mvp-button" :disabled="busy" @click="openShortSettings(detail.book)">设置短链接</button></template>

        <label>生成链接有效期 <select v-model="issuePeriod" aria-label="生成链接有效期"><option v-for="o in expiryOptions" :key="o.value" :value="o.value">{{o.label}}</option></select></label>
        <input v-if="issuePeriod==='custom'" v-model="issueDate" type="date" :min="todayCN()" max="2037-12-31" aria-label="生成链接截止日期">
        <span class="price-help">修改现有链接请选择「修改有效期」，无需重新生成。</span>
      </div>
      <dialog ref="shortDialog" class="dealer-add-dialog" aria-label="设置短链接">
        <div class="pricing-toolbar"><h3>{{shortTarget?.title}} · 设置短链接</h3><button class="mvp-button" :disabled="busy" @click="shortPassword='';shortDialog?.close()">关闭</button></div>
        <div v-if="error" role="alert" class="price-error">{{error}}</div>
        <label>公司英文简称 <input v-model="shortSlug" aria-label="公司英文简称" maxlength="48" placeholder="cy" @input="shortSlug=shortSlug.toLowerCase().replace(/[^a-z0-9-]/g,'')"></label>
        <p class="price-help">/b2b/share/{{shortSlug||'简称'}} · 简称必须唯一。修改后原简称失效，旧长链接仍受原有有效期和密码保护。</p>
        <label>访问密码 <select v-model="shortAction" aria-label="访问密码设置"><option value="keep">{{shortTarget?.share_password_required?'保留已有密码':'不设置密码'}}</option><option value="set">设置 / 修改密码</option><option v-if="shortTarget?.share_password_required" value="remove">移除密码</option></select></label>
        <label v-if="shortAction==='set'">新密码 <input v-model="shortPassword" aria-label="新访问密码" type="password" maxlength="72" autocomplete="new-password"></label>
        <p class="price-help">客户简称容易猜到，特殊价格建议设置密码。密码不会写入链接。</p>
        <button class="mvp-button mvp-button-primary" :disabled="busy||!/^[a-z][a-z0-9-]{0,47}$/.test(shortSlug)||(shortAction==='set'&&shortPassword.length<6)" @click="saveShortSettings">{{shortCopy?'保存并复制链接':'保存短链接'}}</button>
      </dialog>
      <dialog ref="expiryDialog" class="dealer-add-dialog" aria-label="修改共享有效期">
        <div class="pricing-toolbar"><h3>{{expiryTarget?.title}} · 修改共享有效期</h3><button class="mvp-button" :disabled="busy" @click="expiryDialog?.close()">关闭</button></div>
        <p v-if="expiryTarget">当前：{{shareStatus(expiryTarget)}}</p>
        <div v-if="error" role="alert" class="price-error">{{error}}</div>
        <label>新有效期 <select v-model="expiryPeriod" aria-label="新有效期"><option value="" disabled>请选择</option><option v-for="o in expiryOptions" :key="o.value" :value="o.value">{{o.label}}</option></select></label>
        <input v-if="expiryPeriod==='custom'" v-model="expiryDate" type="date" :min="todayCN()" max="2037-12-31" aria-label="自定义截止日期">
        <p class="price-help">天数从保存时起算；自定义日期含当日（北京时间）。链接及已发布报价不变，仍然可以随时撤销。</p>
        <button class="mvp-button mvp-button-primary" :disabled="busy||!expiryPeriod||(expiryPeriod==='custom'&&!expiryDate)" @click="saveExpiry">保存有效期</button>
      </dialog>
      <div v-if="shareLink" class="pricing-toolbar share-panel"><label for="share-link">只读共享链接</label><input id="share-link" :value="shareLink" readonly class="share-input" @focus="($event.target as HTMLInputElement).select()"><button class="mvp-button" @click="copyLink">复制链接</button><a :href="shareLink" target="_blank" rel="noopener noreferrer">打开当前链接</a></div>
      <div v-if="isDealerPage&&!detail" class="pricing-stats">
        <div class="mvp-stat-card"><span>客户价表</span><strong>{{books.length}}</strong></div>
        <div class="mvp-stat-card"><span>已发布</span><strong>{{books.filter(b=>b.published_revision_id).length}}</strong></div>
        <div class="mvp-stat-card"><span>动态继承</span><strong>{{books.filter(b=>b.selection_mode==='all'||b.selection_mode==='custom').length}}</strong></div>
        <div class="mvp-stat-card"><span>有效共享</span><strong>{{books.filter(b=>b.share_active).length}}</strong></div>
      </div>
      <section v-if="isDealerPage&&!detail" class="price-panel">
        <div class="pricing-toolbar"><h3>客户专属共享价表</h3><input v-model="bookSearch" aria-label="筛选客户价表" placeholder="搜索客户名称"></div>
        <div class="price-scroll"><table><thead><tr><th>客户</th><th>商品范围</th><th>价格模式</th><th>订购规则</th><th>链接状态</th><th>操作</th></tr></thead><tbody>
          <tr v-for="b in filteredBooks" :key="b.id"><td class="customer-name">{{b.title}}</td><td>{{b.selection_mode==='all'?'全部产品':b.selection_mode==='custom'?'指定商品':'历史独立报价'}}</td><td>{{b.override_count?'特殊价格 '+b.override_count+' 款':'标准价格'}}</td><td>{{b.inherit_terms?'继承通用':'专属规则'}}</td><td>{{b.pending_revision_id?'历史待处理':b.published_revision_id?shareStatus(b):'未发布'}}</td><td><div class="dealer-actions"><button v-if="mayCreate&&!b.pending_revision_id" class="mvp-button" :disabled="busy" @click="openBook(b.id,'sku')">编辑报价</button><button v-else class="mvp-button" :disabled="busy" @click="openBook(b.id)">查看报价</button><button v-if="mayCreate||canApprove" class="mvp-button mvp-button-primary" :disabled="busy||!b.published_revision_id" @click="copyDealerLink(b)">复制共享链接</button><button v-if="b.share_active&&b.share_recoverable" class="mvp-button" :disabled="busy" @click="accessExisting(b,'view')">预览报价</button><button class="mvp-button" :disabled="busy" @click="openBook(b.id)">管理链接</button></div></td></tr>
          <tr v-if="!filteredBooks.length"><td colspan="6" class="price-empty">暂无客户报价。点击新增经销商。</td></tr>
        </tbody></table></div>
      </section>
      <div v-if="mode==='standard'&&detail" class="brand-tabs" role="tablist" aria-label="品牌报价表"><button v-for="b in (['BYL','MOMONII'] as const)" :key="b" role="tab" :aria-selected="activeBrand===b" :class="{active:activeBrand===b}" :disabled="busy" @click="switchBrand(b)"><strong>{{brandNames[b]}}</strong><span>{{(detail.published?.payload.rows??[]).filter(r=>rowBrand(r)===b).length}} 款已发布商品</span></button></div>
      <section v-if="mode==='standard'&&detail&&!editing" class="price-panel pricing-toolbar">
        <strong>{{brandNames[activeBrand]}} 通用报价表</strong><span>本品牌普通客户共用一个长期链接，确认发布后自动更新。</span>
        <button class="mvp-button mvp-button-primary" :disabled="busy||!publishedRows.length||!detail.can_edit" @click="copyGeneralShare">复制通用报价链接</button>
        <button v-if="brandBook?.share_active&&brandBook.share_recoverable&&detail.can_edit" class="mvp-button" :disabled="busy" @click="accessExisting(brandBook,'view')">预览通用报价</button>
        <button v-if="brandBook?.share_issued&&detail.can_edit" class="mvp-button" :disabled="busy" @click="showExpiry(brandBook)">修改有效期</button>
        <button v-if="brandBook?.share_issued&&detail.can_edit" class="mvp-button" :disabled="busy" @click="revokeBrand">撤销通用链接</button>
        <span v-if="brandBook?.share_issued">{{shareStatus(brandBook)}}</span>
        <Link class="mvp-button" href="/b2b/dealers">创建专属报价</Link>
        <span v-if="!publishedRows.length" class="price-help">请先发布本品牌标准报价。</span>
      </section>
      <B2bSourceWorkbooks :key="activeBrand" :active-brand="activeBrand" v-if="mode==='standard'&&detail&&!editing" :can-edit="detail.can_edit" :can-product-operate="!!canProductOperate" :can-approve="canApprove" :base-revision="detail.published?.id??null" :pending="!!detail.pending" @submitted="act(readBook)" />
      <template v-if="detail">
        <template v-if="editing&&currentKind==='dealer'&&dynamic">
          <div id="dealer-sku-editor" class="price-panel"><h3>1 · 商品范围</h3><div class="pricing-toolbar"><label><input type="radio" name="scope" :checked="policy.scope==='all'" @change="changeScope('all')">全部产品（未来新品自动包含）</label><label><input type="radio" name="scope" :checked="policy.scope==='custom'" @change="changeScope('custom')">自定义选品</label><button class="mvp-button mvp-button-primary" @click="allDynamic">一键选择全部产品</button><strong>已选 {{selectedProducts.length}} 款</strong></div><div class="pricing-toolbar"><input v-model="dynamicQuery" aria-label="选品搜索" placeholder="搜索 SKU / 产品名称"><select v-model="dynamicBrand" aria-label="品牌筛选"><option value="">全部品牌</option><option value="BYL">BeYourLover</option><option value="MOMONII">MOMONII</option></select></div><div class="price-scroll picker-table"><table><thead><tr><th>选择</th><th>SKU / 产品</th><th>品牌</th><th>标准经销价 USD</th></tr></thead><tbody><tr v-for="p in dynamicProducts" :key="p.id"><td><input type="checkbox" :aria-label="'选择 '+p.sku" :checked="selectedProducts.some(x=>x.id===p.id)" @change="toggleProduct(p.id,($event.target as HTMLInputElement).checked)"></td><td>{{p.sku}} · {{p.name}}</td><td>{{p.catalogue_brand?brandNames[p.catalogue_brand as keyof typeof brandNames]:p.brand}}</td><td>{{p.reference?.distributor_price}}</td></tr><tr v-if="!dynamicProducts.length"><td colspan="4">请先发布产品报价总表。</td></tr></tbody></table></div></div>
          <div class="price-panel"><h3>2 · 专属价格（仅维护差异）</h3><p>未设置专属价的商品自动使用最新标准经销价。</p><div class="pricing-toolbar"><select v-model="overrideId" aria-label="选择特殊价格商品"><option :value="null">选择商品</option><option v-for="p in selectedProducts.filter(x=>!overrides.some(r=>r.product_id===x.id))" :key="p.id" :value="p.id">{{p.sku}} · {{p.name}} · {{p.reference?.distributor_price}}</option></select><button class="mvp-button" :disabled="!overrideId" @click="addOverride">设置特殊价格</button></div><div class="price-scroll"><table><thead><tr><th>SKU</th><th>标准价 USD</th><th>专属价 USD</th><th>SKU MOQ</th><th>操作</th></tr></thead><tbody><tr v-for="r in overrides" :key="r.product_id"><td>{{r.sku}} <small v-if="!selectedProducts.some(p=>p.id===r.product_id)">当前未选中</small></td><td>{{catalogue.find(p=>p.id===r.product_id)?.reference?.distributor_price??'—'}}</td><td><input v-model="r.unit_price" :aria-label="r.sku+' 专属报价'" inputmode="decimal"></td><td><input v-model.number="r.moq" type="number" min="1" :aria-label="r.sku+' MOQ'"></td><td><button class="mvp-button" @click="overrides=overrides.filter(x=>x.product_id!==r.product_id)">恢复标准价</button></td></tr><tr v-if="!overrides.length"><td colspan="5">全部使用标准价格。</td></tr></tbody></table></div></div>
          <div id="dealer-rule-editor" class="price-panel"><h3>3 · 订购规则</h3><label><input v-model="policy.inherit_terms" type="checkbox">自动继承通用订购规则</label><div v-if="!policy.inherit_terms" class="fees-grid"><label>Sample MOQ（件）<input v-model.number="terms.sample_moq" type="number" min="1"></label><label>Wholesale MOQ（件）<input v-model.number="terms.wholesale_moq" type="number" min="1"></label><label>Distributor MOQ（件）<input v-model.number="terms.distributor_moq" type="number" min="1"></label><label>Lead time<input v-model="terms.lead_time"></label><label>Payment terms<input v-model="terms.payment"></label><label>Shipping terms<input v-model="terms.shipping"></label><label>补充订购规则<textarea v-model="terms.notes" maxlength="1000"/></label><label><input v-model="terms.show_standard_prices" type="checkbox">显示标准三档价格</label><label v-for="(label,key) in ruleLabels" :key="key">{{label}}<textarea v-model="terms[key]" maxlength="1000"/></label></div></div>
          <details class="price-panel"><summary>库存授权（可选）</summary><label v-for="w in detail.warehouses" :key="w.id" class="warehouse-choice"><input v-model="warehouses" type="checkbox" :value="w.id">{{w.name}}</label></details>
          <div class="pricing-toolbar dealer-submit-bar"><strong>已选 {{selectedProducts.length}} 款 · {{overrides.length}} 款特殊价格</strong><button class="mvp-button" @click="draftPreview=!draftPreview">{{draftPreview?'关闭预览':'预览当前报价'}}</button><button class="mvp-button mvp-button-primary" :disabled="busy||!selectedProducts.length" @click="submitDynamic">确认并发布</button></div>
          <section v-if="draftPreview" class="price-panel"><h3>当前报价预览（尚未发布）</h3><div class="price-scroll"><table><thead><tr><th>SKU</th><th>产品</th><th>报价 USD</th></tr></thead><tbody><tr v-for="p in selectedProducts" :key="p.id"><td>{{p.sku}}</td><td>{{p.name}}</td><td>{{overrides.find(r=>r.product_id===p.id)?.unit_price??p.reference?.distributor_price}}</td></tr></tbody></table></div></section>
        </template>
        <template v-else-if="editing">
          <div v-if="currentKind==='dealer'" class="pricing-toolbar"><strong>{{detail.book.title}} · 历史独立报价</strong><button class="mvp-button mvp-button-primary" @click="initDynamic">改用动态继承</button><button class="mvp-button" @click="focusEditor('sku')">SKU 清单（{{rows.length}}）</button><button class="mvp-button" @click="focusEditor('rules')">订购规则</button></div>
          <section v-if="currentKind==='dealer'" class="price-panel">
            <div class="pricing-toolbar"><strong>客户选品</strong><button class="mvp-button mvp-button-primary" :disabled="busy" @click="selectAllProducts">一键选择全部产品</button><button class="mvp-button" :disabled="busy" @click="openPicker">自定义选品</button><span>已选 {{rows.length}} 款 · 自动继承已发布经销价，保留已有专属价。</span></div>
            <div v-if="pickerOpen">
              <div class="pricing-toolbar"><input v-model="pickerSearch" aria-label="选品搜索" placeholder="搜索 SKU / 产品名称"><select v-model="pickerBrand" aria-label="品牌筛选"><option value="">全部品牌</option><option v-for="brand in pickerBrands" :key="brand" :value="brand">{{brand}}</option></select><button class="mvp-button" @click="selectFiltered">选择全部筛选结果</button><button class="mvp-button" @click="pickerIds=[]">清空待选</button><span>已勾选 {{pickerIds.length}} 款</span></div>
              <div class="price-scroll picker-table"><table><thead><tr><th>选择</th><th>SKU</th><th>产品</th><th>品牌</th><th>标准经销价 USD</th></tr></thead><tbody><tr v-for="p in pickerRows" :key="p.id"><td><input v-if="!rows.some(r=>r.product_id===p.id)" v-model="pickerIds" type="checkbox" :value="p.id" :aria-label="'选择 '+p.sku"><span v-else>已加入</span></td><td>{{p.sku}}</td><td>{{p.name}}</td><td>{{p.brand}}</td><td>{{p.reference?.distributor_price}}</td></tr><tr v-if="!pickerRows.length"><td colspan="5">{{catalogueRevision?'没有匹配商品':'标准价表尚未发布'}}</td></tr></tbody></table></div>
              <div class="pricing-toolbar"><button class="mvp-button mvp-button-primary" :disabled="!pickerIds.length" @click="confirmPicker">确认选品（{{pickerIds.length}}）</button><button class="mvp-button" @click="pickerOpen=false">取消选品</button></div>
            </div>
          </section>
          <div id="dealer-sku-editor" class="pricing-toolbar"><input v-model="query" placeholder="搜索 ERP SKU 或产品名称，例如 SF036C" aria-label="搜索ERP商品" @keyup.enter="searchProducts"><button class="mvp-button" :disabled="busy" @click="searchProducts">从商品库添加</button></div>
          <div v-if="products.length" class="price-pick"><button v-for="p in products" :key="p.id" class="mvp-button" :disabled="rows.some(r=>r.product_id===p.id)" @click="addProduct(p)">{{p.sku}} · {{p.name}}<span v-if="!standard"> · 参考价 {{p.reference?.distributor_price??'待确认'}}</span></button></div>
          <section v-if="importOpen" class="price-panel">
            <h3>原始价表导入预检</h3><div class="pricing-toolbar"><input type="file" accept=".xls,.xlsx" aria-label="原始价表文件" @change="file=($event.target as HTMLInputElement).files?.[0]??null"><button class="mvp-button" :disabled="!file||busy" @click="previewImport">读取文件</button><button class="mvp-button mvp-button-primary" :disabled="!importSelected.length" @click="applyImport">加入已勾选候选价</button></div>
            <div class="price-scroll"><table><thead><tr><th>选择</th><th>来源</th><th>SKU</th><th>MSRP</th><th>批发价</th><th>经销商价</th><th>匹配</th></tr></thead><tbody><tr v-for="(r,i) in importRows" :key="i"><td><input v-if="r.product_id" v-model="importSelected" type="checkbox" :value="r.product_id"></td><td>{{r.source_sheet}} #{{r.source_row}}</td><td>{{r.sku}}</td><td>{{r.msrp}}</td><td>{{r.wholesale_price}}</td><td>{{r.distributor_price}}</td><td>{{r.product_id?'已匹配':'未匹配'}}</td></tr></tbody></table></div>
            <p v-for="(i,n) in importIssues" :key="n" class="price-error">{{i.sheet}} 第{{i.row}}行 {{i.sku}}：{{i.reason}}</p>
          </section>
          <div v-if="currentKind==='dealer'||standard" class="pricing-toolbar"><input v-model="rowSearch" aria-label="筛选已选SKU" placeholder="筛选本客户已选 SKU"><span>{{filteredRows.length}} / {{rows.length}} 款商品</span></div><div class="price-scroll"><table class="price-edit"><thead><tr><th>SKU</th><th>产品</th><template v-if="standard"><th>MSRP</th><th>批发价</th><th>经销商价</th></template><template v-else><th>已审核参考价</th><th>拟合作 / 报价 USD</th></template><th v-if="currentKind==='dealer'">SKU MOQ</th><th>规格</th><th>特点</th><th>操作</th></tr></thead><tbody>
            <tr v-for="r in (standard?standardEditRows:currentKind==='dealer'?filteredRows:rows)" :key="r.product_id"><td>{{r.sku}}</td><td>{{r.name}}</td><template v-if="standard"><td><input v-model="r.msrp" :aria-label="r.sku+' MSRP'" inputmode="decimal"></td><td><input v-model="r.wholesale_price" :aria-label="r.sku+' 批发价'" inputmode="decimal"></td><td><input v-model="r.distributor_price" :aria-label="r.sku+' 经销商价'" inputmode="decimal"></td></template><template v-else><td>{{r.reference_price??'待确认'}} <button class="mvp-button" @click="refreshReference(r)">读取</button></td><td><input v-model="r.unit_price" :aria-label="r.sku+' 专属报价'" inputmode="decimal"></td></template><td v-if="currentKind==='dealer'"><input v-model.number="r.moq" type="number" min="1" :aria-label="r.sku+' MOQ'"></td><td><textarea v-model="r.specifications" rows="2" maxlength="4000"></textarea></td><td><textarea v-model="r.features" rows="2" maxlength="4000"></textarea></td><td><button class="mvp-button" @click="removeRow(r.product_id)">移除</button></td></tr>
            <tr v-if="!rows.length"><td colspan="8">请从 ERP 商品库添加商品，或导入标准价表。</td></tr><tr v-else-if="currentKind==='dealer'&&!filteredRows.length"><td colspan="8">没有匹配的已选 SKU。</td></tr></tbody></table></div>
          <section v-if="!standard" class="price-panel"><h3>授权共享库存</h3><label v-for="w in detail.warehouses" :key="w.id" class="warehouse-choice"><input v-model="warehouses" type="checkbox" :value="w.id">{{w.name}}</label><p>不选仓库则不对外展示库存；未确认数量显示 —。</p></section>
          <section v-if="currentKind==='dealer'||standard" id="dealer-rule-editor" class="price-panel">
            <div class="pricing-toolbar"><h3>{{standard?'通用订购规则':detail.book.title+' · 订购规则'}}</h3><button v-if="!standard" class="mvp-button" :disabled="busy" @click="inheritRules">继承通用订购规则</button></div>
            <label v-if="!standard"><input v-model="terms.show_standard_prices" type="checkbox"> 对此经销商展示已审核的 MSRP / Wholesale / Distributor 标准价快照</label>
            <div class="fees-grid rule-description-grid">
              <label v-for="(label,key) in (standard?{msrp_description:ruleLabels.msrp_description,wholesale_description:ruleLabels.wholesale_description,distributor_description:ruleLabels.distributor_description}:ruleLabels)" :key="key">{{label}}<textarea v-model="terms[key]" :aria-label="label" rows="3" maxlength="1000" placeholder="留空使用标准说明"></textarea></label>
            </div>
            <div class="fees-grid">
              <label>Sample MOQ（件）<input v-model.number="terms.sample_moq" type="number" min="1" placeholder="待确认"></label>
              <label>Wholesale MOQ（件）<input v-model.number="terms.wholesale_moq" type="number" min="1" placeholder="待确认"></label>
              <label>Distributor MOQ（件）<input v-model.number="terms.distributor_moq" type="number" min="1" placeholder="待确认"></label>
              <label>Lead time<input v-model="terms.lead_time" maxlength="1000" placeholder="待确认"></label>
              <label>Payment terms<input v-model="terms.payment" maxlength="1000" placeholder="待确认"></label>
              <label>Shipping terms<input v-model="terms.shipping" maxlength="1000" placeholder="待确认"></label>
            </div><label>补充订购规则<textarea v-model="terms.notes" maxlength="1000" rows="3" style="width:100%"></textarea></label>
            <p>MOQ 和商务条件没有已确认值时不自动编造；标准价与专属价一同确认发布。</p>
          </section>
          <section v-if="currentKind==='partner'" class="price-panel"><h3>合作收费规则（USD/单）</h3><div class="fees-grid"><label v-for="(label,key) in {operation_cost:'内部仓库操作成本',estimated_shipping:'未核销暂估运费',tier_1:'1–99 件',tier_2:'100–299 件',tier_3:'300–499 件',tier_4:'500 件以上',promotion_price:'优惠实收'}" :key="key">{{label}}<input v-model="fees[key as keyof Omit<Fees,'promotion_enabled'|'effective_month'>]" inputmode="decimal"></label><label>生效月份<input v-model="fees.effective_month" type="month"></label><label><input v-model="fees.promotion_enabled" type="checkbox">开启优惠</label></div></section>
          <div v-if="currentKind==='dealer'" class="pricing-toolbar dealer-submit-bar"><span>{{rows.length?'已选 '+rows.length+' 款商品 · 负责人确认即发布':'请先选择商品，再确认发布。'}}</span><button class="mvp-button mvp-button-primary" :disabled="busy||!rows.length" @click="submit">确认并发布</button></div>
        </template>
        <template v-else>
          <GlobalGrid v-if="visibleRevision" :key="detail.book.id+'-'+visibleRevision.id+'-'+(standard?activeBrand:'')" :namespace="'grid.b2b.'+currentKind+'.v1'" :title="props.mode==='approvals'?'待审核完整快照':'已发布价表'" :rows="gridRows" :columns="gridColumns" :required-column-ids="['sku','name']" :show-search="true" :client-csv-export="false" />
          <div v-else class="price-panel price-empty"><h3>{{mode==='approvals'?'暂无待审版本':'尚未发布价表'}}</h3><p>{{currentKind==='partner'?'员工提交后由管理员审核。':'负责人确认后直接发布。'}}</p></div>
          <section v-if="(isDealerPage||standard)&&detail.published" class="price-panel" aria-label="当前已发布订购规则">
            <div class="pricing-toolbar"><h3>当前已发布订购规则 · V{{detail.published.id}}</h3><button v-if="detail.can_edit&&!pending" class="mvp-button" @click="focusEditor('rules')">{{standard?'修改通用订购规则':'修改本客户规则'}}</button></div>
            <p>公开标准价：{{publishedTerms?.show_standard_prices?'是':'否'}} · Sample MOQ {{publishedTerms?.sample_moq??'待确认'}} · Wholesale MOQ {{publishedTerms?.wholesale_moq??'待确认'}} · Distributor MOQ {{publishedTerms?.distributor_moq??'待确认'}}</p>
            <div class="rule-summary" v-for="(label,key) in ruleLabels" :key="key"><template v-if="publishedTerms?.[key]"><strong>{{label}}</strong><p>{{publishedTerms[key]}}</p></template></div>
            <p>Lead time：{{publishedTerms?.lead_time||'待确认'}} · Payment：{{publishedTerms?.payment||'待确认'}} · Shipping：{{publishedTerms?.shipping||'待确认'}}</p><p v-if="publishedTerms?.notes" class="rule-summary">{{publishedTerms.notes}}</p>
          </section>
          <section v-if="pending" class="price-panel review-panel"><h3>待审版本 V{{pending.id}} · {{pending.payload.rows.length}} 项</h3><div v-if="mode!=='approvals'" class="price-scroll"><table><thead><tr><th>SKU</th><th>产品</th><th>拟发布价 USD</th></tr></thead><tbody><tr v-for="r in pending.payload.rows" :key="r.product_id"><td>{{r.sku}}</td><td>{{r.name}}</td><td>{{standard?r.distributor_price:r.unit_price}}</td></tr></tbody></table></div>
            <div v-if="pending.payload.terms" class="fee-summary">
              公开标准价：{{pending.payload.terms.show_standard_prices?'是':'否'}} · Sample MOQ {{pending.payload.terms.sample_moq??'待确认'}} · Wholesale MOQ {{pending.payload.terms.wholesale_moq??'待确认'}} · Distributor MOQ {{pending.payload.terms.distributor_moq??'待确认'}}<br>
              Lead time: {{pending.payload.terms.lead_time||'待确认'}} · Payment: {{pending.payload.terms.payment||'待确认'}} · Shipping: {{pending.payload.terms.shipping||'待确认'}} · {{pending.payload.terms.notes}}
              <div v-for="(label,key) in ruleLabels" :key="key" class="rule-summary"><template v-if="pending.payload.terms[key]"><strong>{{label}}</strong><p>{{pending.payload.terms[key]}}</p></template></div>
            </div>
            <div v-if="pending.payload.fees" class="fee-summary">待审收费：{{pending.payload.fees.effective_month}} · 暂估 {{pending.payload.fees.estimated_shipping}} · 标准 {{pending.payload.fees.tier_1}}/{{pending.payload.fees.tier_2}}/{{pending.payload.fees.tier_3}}/{{pending.payload.fees.tier_4}} · 优惠 {{pending.payload.fees.promotion_enabled?pending.payload.fees.promotion_price:'关闭'}} · 内部操作成本 {{pending.payload.fees.operation_cost}}</div>
            <div v-if="canResolvePending" class="pricing-toolbar review-actions"><input v-model="reviewNote" maxlength="500" placeholder="审核意见" aria-label="审核意见"><button class="mvp-button" :disabled="busy||selfReview||!reviewNote.trim()" @click="review(false)">驳回</button><button class="mvp-button mvp-button-primary" :disabled="busy||selfReview||!reviewNote.trim()" @click="review(true)">批准并发布</button><span v-if="selfReview">提交人不能审核自己的版本。</span></div>
          </section>
        </template>
      </template>
      <p class="price-help">价表仅引用 ERP 正式商品身份。标准价表和客户专属报价由负责人直接确认发布；合作收费仍独立审核；共享仅展示已发布标准价或专属价及获授权库存，不包含内部成本、其他客户报价。收费规则仅为价表版本资料，本期不执行财务结算。</p>
    </section>
  </PageLayout>
</template>
<style scoped>
.brand-tabs{display:flex;gap:12px;margin:12px 0}.brand-tabs button{display:flex;flex-direction:column;align-items:flex-start;gap:4px;padding:12px 22px;min-width:160px;background:var(--byl-surface);border:1px solid var(--byl-border-subtle);border-radius:8px}.brand-tabs button.active{border:2px solid var(--byl-accent);color:var(--byl-accent);padding:11px 21px}.brand-tabs span{font-size:12px;color:var(--byl-text-secondary)}.picker-table{max-height:360px;overflow:auto}.dealer-submit-bar{position:sticky;bottom:0;background:var(--byl-surface);border:1px solid var(--byl-border-subtle);border-radius:var(--byl-radius-md);padding:10px;justify-content:space-between;z-index:3}.pricing-page{font-size:var(--byl-font-size-14);line-height:var(--byl-line-normal);min-width:0}
.pricing-heading,.pricing-toolbar{display:flex;align-items:center;gap:var(--byl-space-8);flex-wrap:wrap;min-width:0}
.pricing-heading h2{margin:0}.pricing-heading span{font-size:var(--byl-font-size-12);color:var(--byl-text-secondary)}.pricing-heading .pending{color:var(--byl-status-ink);background:var(--byl-status-bg);border-radius:var(--byl-radius-sm);padding:4px 8px}
.pricing-toolbar{margin:var(--byl-space-8) 0}.pricing-toolbar label{display:flex;gap:8px;align-items:center;flex-wrap:wrap}
.pricing-page :is(input:not([type=checkbox]):not([type=radio]),select,textarea){border:1px solid var(--byl-border-subtle);border-radius:var(--byl-radius-md);padding:7px 10px;min-height:var(--byl-control-min-height);box-sizing:border-box;background:var(--byl-surface);color:var(--byl-text);font:inherit;font-size:var(--byl-font-size-12);max-width:100%}
.pricing-page :is(input,select,textarea,button,a):focus-visible{outline:2px solid var(--byl-focus-ring);outline-offset:2px}.pricing-page input:is([type=checkbox],[type=radio]){accent-color:var(--byl-accent);width:15px;height:15px}
.pricing-toolbar input:not([type=checkbox]):not([type=radio]){min-width:160px}.pricing-toolbar select{min-width:150px}.share-input{flex:1}.pricing-page .mvp-button:disabled{opacity:.48;cursor:not-allowed}.pricing-page .mvp-button:not(:disabled):hover{border-color:var(--byl-accent);color:var(--byl-accent)}.pricing-page .mvp-button-primary:not(:disabled):hover{background:var(--byl-accent-hover);color:var(--byl-accent-ink)}
.price-panel,.share-panel,.selection-panel{background:var(--byl-surface);border:1px solid var(--byl-border-subtle);border-radius:var(--byl-radius-xl);box-shadow:var(--byl-shadow-card);padding:var(--byl-space-16);margin:var(--byl-space-12) 0;min-width:0}
.price-panel h3{font-size:var(--byl-font-size-18);font-weight:var(--byl-font-weight-semibold);margin:0 0 var(--byl-space-8)}.price-panel .pricing-toolbar:first-child{margin-top:0}.price-panel .pricing-toolbar h3{margin:0;flex:1}.price-panel p{margin:8px 0;color:var(--byl-text-secondary)}
.pricing-stats{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:var(--byl-space-12);margin:12px 0}.pricing-stats .mvp-stat-card{padding:12px 16px}.pricing-stats strong{display:block;font-size:var(--byl-font-size-24);font-weight:var(--byl-font-weight-semibold);font-variant-numeric:tabular-nums}
.price-scroll{overflow:auto;max-height:62vh;background:var(--byl-surface);border:1px solid var(--byl-border-subtle);border-radius:var(--byl-radius-lg);min-width:0}.price-scroll table{width:100%;border-collapse:separate;border-spacing:0;font-size:var(--byl-font-size-12);min-width:620px}.price-scroll th,.price-scroll td{border-bottom:1px solid var(--byl-border-subtle);text-align:left;padding:10px 12px;vertical-align:middle}.price-scroll th{position:sticky;top:0;z-index:1;background:var(--byl-readonly-bg);color:var(--byl-text-muted);white-space:nowrap;font-weight:600}.price-scroll tbody tr:last-child td{border-bottom:0}.price-scroll tbody tr:hover td{background:var(--byl-readonly-bg)}.customer-name{font-weight:650;min-width:150px}.price-state{display:inline-block;padding:4px 8px;border-radius:var(--byl-radius-sm);font-size:var(--byl-font-size-12);background:var(--byl-readonly-bg);color:var(--byl-text-secondary)}.price-state.active{background:var(--byl-status-bg);color:var(--byl-status-ink)}.price-state.waiting{border:1px solid var(--byl-border-control);font-weight:600}.price-empty,.price-scroll .price-empty{text-align:center;padding:24px;color:var(--byl-text-secondary)}.price-edit input{width:105px}.price-edit textarea{min-width:150px;width:100%;resize:vertical}.price-edit td:first-child{white-space:nowrap}.price-pick{display:flex;flex-wrap:wrap;gap:8px;margin:8px 0;padding:12px;background:var(--byl-surface);border:1px solid var(--byl-border-subtle);border-radius:var(--byl-radius-lg)}
.price-error,.price-notice{padding:10px 12px;border:1px solid currentColor;border-radius:var(--byl-radius-lg);font-size:var(--byl-font-size-12);margin:8px 0}.price-error{color:var(--byl-danger);background:var(--byl-surface)}.price-notice{color:var(--byl-status-ink);background:var(--byl-status-bg)}.warehouse-choice{display:inline-flex;align-items:center;gap:6px;margin-right:12px;padding:6px 0}.fees-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:12px;margin:12px 0}.fees-grid label{display:flex;gap:6px;flex-direction:column;font-size:var(--byl-font-size-12);font-weight:500;min-width:0}.dealer-actions{display:flex;gap:6px;flex-wrap:wrap}.dealer-add-dialog{width:min(560px,92vw);max-height:85vh;overflow:auto;border:1px solid var(--byl-border-subtle);border-radius:var(--byl-radius-xl);padding:24px;color:var(--byl-text);background:var(--byl-surface);box-shadow:var(--byl-shadow-elevated)}.dealer-add-dialog::backdrop{background:var(--byl-color-shell-backdrop)}.dealer-add-dialog h3{flex:1;margin:0;font-size:var(--byl-font-size-18);font-weight:600}.rule-description-grid{margin:12px 0;grid-template-columns:repeat(auto-fit,minmax(220px,1fr))}.rule-description-grid textarea{width:100%;resize:vertical}.rule-summary{white-space:pre-wrap;overflow-wrap:anywhere}.rule-summary p{margin:4px 0 8px}.review-panel{border-left:3px solid var(--byl-accent)}.review-actions{border-top:1px solid var(--byl-border-subtle);padding-top:12px}.review-actions input{flex:1}.share-panel a{color:var(--byl-accent)}#dealer-sku-editor,#dealer-rule-editor{scroll-margin-top:15px}.price-help,.fee-summary{color:var(--byl-text-secondary);font-size:var(--byl-font-size-12);margin:12px 0}
@media(max-width:900px){.pricing-stats{grid-template-columns:repeat(2,minmax(0,1fr))}.price-panel,.share-panel{padding:12px}.pricing-heading{width:100%}.pricing-toolbar input:not([type=checkbox]):not([type=radio]),.pricing-toolbar select{min-width:0;max-width:100%}.dealer-actions{min-width:210px}}
</style>
