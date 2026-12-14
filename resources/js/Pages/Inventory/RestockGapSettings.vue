<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3'
import { computed, ref, nextTick, watch } from 'vue'
import axios from 'axios'
import type { ColDef } from 'ag-grid-community'
import type { TemplateRow } from '../../Components/DataGrid/GridTemplateCell'
import GlobalGridTemplates from '../../Components/DataGrid/GlobalGridTemplates.vue'
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue'
import { pilotPageLayout } from '../../lib/workspaceKeepAlivePilot'
const PageLayout=pilotPageLayout(AuthenticatedLayout)
type Scope={revision:number;warehouse_ids:number[]|null;mode:'all'|'selected';product_ids:number[];exceptions:Record<string,number[]>}
type Product={id:number;sku:string;name:string;eligible:boolean;multi_sku:boolean;tag_ids:number[]}
type Impact={revision:number;pause:number;pending:number;resume:number;token:string}
const props=defineProps<{scope:Scope;products:Product[];warehouses:{id:number;name:string;code:string}[];tags:{id:number;name:string}[];paused:number}>()
const clone=(s:Scope):Scope=>JSON.parse(JSON.stringify({...s,exceptions:Object.fromEntries(Object.entries(s.exceptions))}))
const original=ref(clone(props.scope)), draft=ref(clone(props.scope)),paused=ref(props.paused)
const search=ref(''),tag=ref<number|null>(null),status=ref('all'),page=ref(1),perPage=ref(20),busy=ref(false),message=ref(''),error=ref('')
const dialog=ref<HTMLDialogElement|null>(null),dialogType=ref<'preview'|'warehouse'|'reset'>('preview'),impact=ref<Impact|null>(null),selected=ref<Product|null>(null),local=ref<number[]>([]),confirmed=ref(false)
const whOn=(id:number)=>draft.value.warehouse_ids===null||draft.value.warehouse_ids.includes(id)
const included=(id:number)=>draft.value.mode==='all'?!draft.value.product_ids.includes(id):draft.value.product_ids.includes(id)
const exclusions=(id:number)=>draft.value.exceptions[String(id)]||[]
const enabledWh=computed(()=>props.warehouses.filter(w=>whOn(w.id)))
const eligible=computed(()=>props.products.filter(p=>p.eligible))
const monitored=computed(()=>eligible.value.filter(p=>included(p.id)))
const combos=(id:number)=>included(id)?enabledWh.value.filter(w=>!exclusions(id).includes(w.id)).length:0
const totalCombos=computed(()=>monitored.value.reduce((sum,p)=>sum+combos(p.id),0))
const dirty=computed(()=>JSON.stringify(draft.value)!==JSON.stringify(original.value))
const sorted=(xs:number[])=>[...new Set(xs)].sort((a,b)=>a-b)
const toggleWarehouse=(id:number,on:boolean)=>{const a=enabledWh.value.map(w=>w.id);draft.value.warehouse_ids=sorted(on?[...a,id]:a.filter(x=>x!==id))}
const toggleAll=(on:boolean)=>{draft.value.warehouse_ids=on?null:[]}
const setMode=(mode:Scope['mode'])=>{if(mode===draft.value.mode)return;const current=props.products.filter(p=>p.eligible&&included(p.id)).map(p=>p.id);draft.value.mode=mode;draft.value.product_ids=sorted(mode==='selected'?current:props.products.filter(p=>p.eligible&&!current.includes(p.id)).map(p=>p.id))}
const setIncluded=(ids:number[],on:boolean)=>{const s=new Set(draft.value.product_ids);for(const id of ids){const add=draft.value.mode==='selected'?on:!on;if(add)s.add(id);else s.delete(id)}draft.value.product_ids=sorted([...s])}
const filtered=computed(()=>props.products.filter(p=>(!search.value||`${p.sku} ${p.name}`.toLowerCase().includes(search.value.toLowerCase()))&&(!tag.value||p.tag_ids.includes(tag.value))&&(status.value==='all'||(status.value==='on'&&included(p.id)&&p.eligible)||(status.value==='off'&&(!included(p.id)||!p.eligible))||(status.value==='partial'&&exclusions(p.id).length>0))))
watch(()=>filtered.value.length,()=>{page.value=Math.min(page.value,Math.max(1,Math.ceil(filtered.value.length/perPage.value)))})
const bulk=(on:boolean)=>setIncluded(filtered.value.filter(p=>p.eligible).map(p=>p.id),on)
const pageInfo=computed(()=>({current_page:page.value,last_page:Math.max(1,Math.ceil(filtered.value.length/perPage.value)),total:filtered.value.length,per_page:perPage.value}))
const rows=computed<TemplateRow[]>(()=>filtered.value.slice((page.value-1)*perPage.value,page.value*perPage.value).map(p=>({...p,scope_on:included(p.id),tags_label:props.tags.filter(t=>p.tag_ids.includes(t.id)).map(t=>t.name).join('、'),warehouse_label:`${p.eligible?combos(p.id):0}/${enabledWh.value.length}`,local_count:exclusions(p.id).length})))
const columns:ColDef<TemplateRow>[]=[{field:'scope_on',headerName:'纳入预警',width:105,pinned:'left',lockVisible:true,sortable:false},{field:'sku',headerName:'SKU',width:155,pinned:'left',lockVisible:true,sortable:false},{field:'name',headerName:'产品',minWidth:180,flex:1,sortable:false},{field:'tags_label',headerName:'产品标签',width:145,sortable:false},{field:'warehouse_label',headerName:'参与仓库',width:105,sortable:false},{colId:'actions',headerName:'单仓设置',width:130,pinned:'right',lockVisible:true,sortable:false}]
const resetFilters=()=>{search.value='';tag.value=null;status.value='all';page.value=1}
const open=async(type:typeof dialogType.value)=>{dialogType.value=type;await nextTick();dialog.value?.showModal()}
const close=()=>dialog.value?.close()
const openWarehouse=(r:Product)=>{selected.value=r;local.value=[...exclusions(r.id)];void open('warehouse')}
const localToggle=(id:number,exclude:boolean)=>{local.value=sorted(exclude?[...local.value,id]:local.value.filter(x=>x!==id))}
const saveLocal=()=>{if(selected.value){const id=String(selected.value.id);if(local.value.length)draft.value.exceptions[id]=local.value;else delete draft.value.exceptions[id]}close()}
const restore=()=>{draft.value={revision:original.value.revision,warehouse_ids:null,mode:'all',product_ids:[],exceptions:{}};close()}
const cancel=()=>{draft.value=clone(original.value);message.value='已取消未保存修改';error.value=''}
const errorText=(e:unknown)=>axios.isAxiosError(e)?(e.response?.status===409?'状态已变化，请刷新页面并重新预览。':e.response?.data?.message||'请求失败，请重试。'):'请求失败，请重试。'
const preview=async()=>{busy.value=true;error.value='';confirmed.value=false;try{const r=await axios.post<Impact>('/inventory/restock-gaps/settings/preview',draft.value);impact.value=r.data;await open('preview')}catch(e){error.value=errorText(e)}finally{busy.value=false}}
const save=async()=>{if(!impact.value||!confirmed.value)return;busy.value=true;error.value='';try{const r=await axios.post<{scope:Scope;paused:number}>('/inventory/restock-gaps/settings',{...draft.value,revision:impact.value.revision,token:impact.value.token,confirmed:true});original.value=clone(r.data.scope);draft.value=clone(r.data.scope);paused.value=r.data.paused;close();message.value='预警范围已保存，风险已重新计算。'}catch(e){error.value=errorText(e);close()}finally{busy.value=false}}
</script>
<template>
<Head v-if="PageLayout===AuthenticatedLayout" title="预警设置 · BYL ERP"/>
<PageLayout title="预警设置" :breadcrumbs="[{label:'BYL ERP',href:'/dashboard'},{label:'库存',href:'/inventory'},{label:'库存预警与补货跟进',href:'/inventory/restock-gaps'},'预警设置']">
<section class="mvp-page scope-workspace">
<header class="mvp-page-heading"><div><h2>预警设置</h2><p class="muted">设置参与库存预警的仓库、产品及单仓例外。</p></div><div class="mvp-actions"><Link class="mvp-button" href="/guides/help/restock-gap-settings-v11">操作指南</Link><Link class="mvp-button" href="/inventory/products?view=alerts">返回预警列表</Link></div></header>
<div class="scope-stats"><article v-for="s in [{label:'监控仓库',n:enabledWh.length+'/'+warehouses.length},{label:'纳入产品',n:monitored.length+'/'+eligible.length},{label:'监控组合',n:totalCombos},{label:'已暂停监控（已保存）',n:paused}]" :key="s.label" class="mvp-card"><small>{{s.label}}</small><strong>{{s.n}}</strong></article></div>
<div class="scope-columns">
<aside class="mvp-card scope-warehouses"><div class="scope-head"><h3>监控仓库</h3><div><button class="scope-link" @click="toggleAll(true)">全选</button><button class="scope-link" @click="toggleAll(false)">全不选</button></div></div><label v-for="w in warehouses" :key="w.id" class="scope-wh"><input type="checkbox" :checked="whOn(w.id)" @change="toggleWarehouse(w.id,($event.target as HTMLInputElement).checked)"/><span>{{w.name}}<small>{{w.code}}</small></span><small>{{whOn(w.id)?'已启用':'已停用'}}</small></label><p class="muted">五个海外履约仓及中国工厂均可独立启停；007统计仓、亚马逊人工分仓和合作仓不纳入。</p><div class="scope-note"><b>监控范围规则</b><p>仓库启用 ∩ SKU 纳入 ∩ 单仓未排除 ∩ 原预测资格。</p><p>停止监控不代表风险解除。保留原方案、库存快照及历史记录。</p></div></aside>
<section class="mvp-card scope-products"><h3>监控产品</h3><div class="scope-modes"><label><input type="radio" name="mode" :checked="draft.mode==='all'" @change="setMode('all')"/><span><b>全部符合条件的产品</b><small>新产品默认自动纳入，可单独排除</small></span></label><label><input type="radio" name="mode" :checked="draft.mode==='selected'" @change="setMode('selected')"/><span><b>仅选中的产品</b><small>仅明确选择的 SKU，新产品默认不参与</small></span></label></div>
<div class="scope-filters"><input v-model.trim="search" aria-label="搜索产品" placeholder="搜索 SKU / 产品名称" @input="page=1"/><select v-model="tag" aria-label="产品标签" @change="page=1"><option :value="null">全部标签</option><option v-for="t in tags" :key="t.id" :value="t.id">{{t.name}}</option></select><select v-model="status" aria-label="纳入状态" @change="page=1"><option value="all">全部状态</option><option value="on">已纳入</option><option value="off">未纳入</option><option value="partial">单仓例外</option></select><button class="mvp-button" @click="resetFilters">重置筛选</button></div>
<div class="scope-head"><small class="muted">筛选结果 {{filtered.length}} 个 · 批量操作针对全部筛选结果</small><div class="mvp-actions"><button class="mvp-button" @click="bulk(true)">纳入筛选结果</button><button class="mvp-button" @click="bulk(false)">排除筛选结果</button></div></div>
<GlobalGridTemplates namespace="grid.inventory.restock-gap-settings.v1" title="产品预警范围" :rows="rows" :columns="columns" :required-column-ids="['scope_on','sku','actions']" row-identity-key="id" :page="pageInfo" :show-search="false" @page-change="page=$event" @page-size-change="perPage=typeof $event==='number'?$event:100;page=1">
<template #cell-scope_on="{row}"><input type="checkbox" :aria-label="'纳入 '+row.sku" :checked="!!row.scope_on&&!!row.eligible" :disabled="!row.eligible" @change="setIncluded([Number(row.id)],($event.target as HTMLInputElement).checked)"/><small v-if="!row.eligible" class="muted">{{row.multi_sku?'组合 SKU，不参与备货':'原规则排除'}}</small></template>
<template #cell-actions="{row}"><button class="scope-link" :disabled="!row.eligible||!row.scope_on" @click="openWarehouse(row as unknown as Product)">单仓设置 {{row.local_count?`(${row.local_count})`:''}} ›</button></template>
</GlobalGridTemplates><p class="muted">标签仅用于筛选；含 &amp; 的组合 SKU 不参与备货和预警；停售、清仓等原有预测规则保持不变。组合数量是设置范围，不等于实际预警条数。</p></section>
</div>
<div v-if="error" role="alert" class="scope-error">{{error}}</div><div v-if="message" role="status" class="scope-note">{{message}}</div>
<footer class="mvp-card scope-footer"><span class="muted">{{dirty?'有未保存的修改':'当前设置已保存'}} · {{totalCombos}} 个监控组合</span><div class="mvp-actions"><button class="mvp-button" @click="open('reset')">恢复默认范围</button><button class="mvp-button" :disabled="!dirty||busy" @click="cancel">取消修改</button><button class="mvp-button mvp-button-primary" :disabled="!dirty||busy" @click="preview">{{busy?'处理中…':'预览并保存'}}</button></div></footer>
</section>
<dialog ref="dialog" class="scope-dialog" @cancel.prevent="close"><header class="scope-head"><h3>{{dialogType==='warehouse'?'单仓预警设置':dialogType==='reset'?'恢复默认监控范围':'保存前影响预览'}}</h3><button class="mvp-button" @click="close">关闭</button></header>
<div v-if="dialogType==='warehouse'&&selected" class="scope-dialog-body"><b>{{selected.sku}} · {{selected.name}}</b><p class="muted">勾选参与预警；全局停用的仓库不能单独启用，已有例外保留。</p><label v-for="w in warehouses" :key="w.id" class="scope-wh"><input type="checkbox" :checked="whOn(w.id)&&!local.includes(w.id)" :disabled="!whOn(w.id)" @change="localToggle(w.id,!($event.target as HTMLInputElement).checked)"/><span>{{w.name}}</span><small>{{!whOn(w.id)?'全局停用':local.includes(w.id)?'单独排除':'参与预警'}}</small></label><button class="mvp-button mvp-button-primary" @click="saveLocal">确认单仓设置</button></div>
<div v-else-if="dialogType==='reset'" class="scope-dialog-body"><p>恢复所有支持的仓库（含中国工厂）及全部符合条件的产品，清除单仓例外。仅修改草稿，仍需预览保存，历史不会删除。</p><button class="mvp-button mvp-button-primary" @click="restore">恢复默认</button></div>
<div v-else-if="impact" class="scope-dialog-body"><div class="scope-preview"><article><small>暂停已有记录</small><strong>{{impact.pause}}</strong></article><article><small>其中待办</small><strong>{{impact.pending}}</strong></article><article><small>恢复后重新评估</small><strong>{{impact.resume}}</strong></article></div><p>保存后暂停移出待办，清除对应未读通知，保留原风险与历史。恢复监控后重新计算，可能新增真实风险；缺少证据时不会视为已解除。</p><label class="scope-confirm"><input v-model="confirmed" type="checkbox"/>确认修改预警范围并重新计算</label><button class="mvp-button mvp-button-primary" :disabled="!confirmed||busy" @click="save">确认保存</button></div></dialog>
</PageLayout>
</template>
<style scoped>
.scope-workspace{display:flex;flex-direction:column;gap:12px}.scope-stats{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px}.scope-stats article,.scope-preview article{display:flex;flex-direction:column;gap:5px;padding:12px}.scope-stats strong,.scope-preview strong{font-size:25px;color:var(--byl-color-shell-accent)}.scope-columns{display:grid;grid-template-columns:minmax(230px,28%) minmax(0,1fr);gap:12px;align-items:start}.scope-columns h3,.scope-dialog h3{margin:0;font-size:15px}.scope-head,.scope-footer{display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap}.scope-wh{display:flex;align-items:center;gap:9px;padding:11px 0;border-bottom:1px solid var(--byl-color-shell-border-subtle)}.scope-wh span{flex:1}.scope-wh span small,.scope-modes small{display:block;color:var(--byl-color-shell-text-secondary);font-size:11px}.scope-link{border:0;background:transparent;color:var(--byl-color-shell-accent);cursor:pointer;font-size:12px}.scope-link:disabled{opacity:.45}.muted{color:var(--byl-color-shell-text-secondary);font-size:12px;margin:6px 0}.scope-note{background:var(--byl-color-shell-readonly-bg);padding:10px;border-radius:6px;font-size:12px}.scope-note p{margin:5px 0}.scope-products{min-width:0;display:grid;gap:10px}.scope-modes{display:grid;grid-template-columns:1fr 1fr;gap:8px}.scope-modes label{display:flex;align-items:center;gap:8px;border:1px solid var(--byl-color-shell-border-subtle);border-radius:6px;padding:12px}.scope-filters{display:flex;gap:6px;flex-wrap:wrap}.scope-filters input,.scope-filters select{border:1px solid var(--byl-color-shell-border-control);padding:7px;border-radius:6px;background:white}.scope-footer{position:sticky;bottom:0;z-index:2}.scope-dialog{border:1px solid var(--byl-color-shell-border-subtle);border-radius:10px;width:min(540px,95vw);padding:18px;color:var(--byl-color-shell-ink)}.scope-dialog::backdrop{background:var(--byl-color-shell-backdrop)}.scope-dialog-body{display:grid;gap:12px;margin-top:12px}.scope-preview{display:grid;grid-template-columns:repeat(3,1fr);gap:8px}.scope-preview article{background:var(--byl-color-shell-readonly-bg);border-radius:6px}.scope-confirm{display:flex;align-items:center;gap:8px}.scope-error{color:#b64040;padding:10px;background:#fff}.scope-dialog-body>button{justify-self:end}@media(max-width:850px){.scope-columns{grid-template-columns:1fr}.scope-stats{grid-template-columns:1fr 1fr}.scope-modes{grid-template-columns:1fr}.scope-footer{position:static}}
</style>
