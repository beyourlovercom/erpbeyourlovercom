<script setup lang="ts">
import TicketOrderPicker from './TicketOrderPicker.vue'
import { Head, Link, router, useForm } from '@inertiajs/vue3'
import { computed,ref,onMounted,onUnmounted,nextTick } from 'vue'
import type { CellClickedEvent, ICellRendererParams, SuppressKeyboardEventParams } from 'ag-grid-community'
import GlobalGrid from '../../../Components/DataGrid/GlobalGrid.vue'
import { gridColumn,type GridListRow } from '../../../Components/DataGrid/useGlobalGridListAdapter'
import AuthenticatedLayout from '../../../Layouts/AuthenticatedLayout.vue'
import TicketDetailBody from './TicketDetailBody.vue'
import OrderQuickView from '../../../Components/Orders/OrderQuickView.vue'
import type {TicketDetailProps} from './ticketDetailTypes'
import { label, statuses, priorities } from './ticketWorkbenchLabels'
type User={id:number;name:string}
type OrderPreview={id:number;number:string}
type Ticket={id:number;number:string;subject:string;order_numbers:string[];order_previews:OrderPreview[];customer_name:string|null;status:string;priority:string;assignee:string|null;opened_at:string|null}
const props=defineProps<{tickets:{data:Ticket[];per_page:number;total:number;current_page:number;last_page:number};filters:{q?:string;status?:string;assignee?:number;per_page?:number;order?:number;view?:string;priority?:string;category?:string;unbound?:boolean;preview?:number};preview?:TicketDetailProps|null;actorId:number;categories:string[];unboundCount:number;counts:Record<string,number>;users:User[];canOperate:boolean;canViewReports?:boolean;orderContext?:{id:number;number:string;customer_id:number|null}|null}>()
const q=ref(props.filters.q??'')
const status=ref(props.filters.status??'')
const assignee=ref(props.filters.assignee??'')
const perPage=ref(props.filters.per_page??20)
const creating=ref(false)
const orderPending=ref(false)
const priority=ref(props.filters.priority??'')
const category=ref(props.filters.category??'')
const unbound=ref(!!props.filters.unbound)
const checked=ref<GridListRow[]>([])
const total=computed(()=>Object.values(props.counts).reduce((a,b)=>a+Number(b),0))
const activeTab=computed(()=>unbound.value?'unbound':String(assignee.value)===String(props.actorId)?'mine':status.value||'all')
const tabs=computed(()=>[{key:'all',name:'全部'},{key:'mine',name:'我的工单'},...statuses.map(s=>({key:s,name:label(s)})),{key:'unbound',name:'未绑定订单 ('+props.unboundCount+')'}])

const create=useForm({subject:'',description:'',priority:'normal',assigned_user_id:'',order_number:'',order_id:props.orderContext?.id??''})
const detailPane=ref<HTMLElement|null>(null)
const revealPreview=()=>{
  if(!window.matchMedia('(max-width: 1050px)').matches)return
  // Let Inertia finish restoring the outer shell's preserved scroll first.
  void nextTick(()=>requestAnimationFrame(()=>requestAnimationFrame(()=>{
    const heading=detailPane.value?.querySelector<HTMLElement>('h2.erp-form-title')
    if(!heading)return
    heading.tabIndex=-1
    heading.focus({preventScroll:true})
    heading.scrollIntoView({block:'center',inline:'nearest'})
  })))
}
const filter=(page=1,preview?:number)=>router.get('/ticket-os',{q:q.value,status:status.value,assignee:assignee.value,priority:priority.value,category:category.value,unbound:unbound.value?1:0,per_page:perPage.value,order:props.orderContext?.id,page,preview},{preserveState:true,preserveScroll:true,replace:true,onSuccess:()=>{if(preview)revealPreview()}})
const selectTab=(key:string)=>{status.value=statuses.includes(key)?key:'';assignee.value=key==='mine'?props.actorId:'';unbound.value=key==='unbound';checked.value=[];filter()}
const reset=()=>{q.value='';priority.value='';category.value='';selectTab('all')}
const panel=ref<InstanceType<typeof TicketDetailBody>|null>(null)
const quickOrder=ref<{path:string;number:string}>()
const showOrder=(o:OrderPreview)=>{if(Number.isSafeInteger(o.id)&&o.id>0)quickOrder.value={path:'/orders/'+o.id,number:o.number}}
function canLeave() {
  if(panel.value?.inFlight || create.processing)return false
  return !(panel.value?.dirty || (creating.value && create.isDirty)) || window.confirm('有尚未保存的内容，确定放弃并切换吗？')
}
const toggleCreate=()=>{if(!canLeave())return;if(creating.value)create.reset();orderPending.value=false;creating.value=!creating.value}
let stopBefore:(()=>void)|undefined
const unload=(e:BeforeUnloadEvent)=>{if(panel.value?.dirty || (creating.value && create.isDirty)){e.preventDefault();e.returnValue=''}}
onMounted(()=>{stopBefore=router.on('before',event=>{if(event.detail.visit.method==='get' && !canLeave())return false});window.addEventListener('beforeunload',unload)})
onUnmounted(()=>{stopBefore?.();window.removeEventListener('beforeunload',unload)})
const selectPreview=(id:number)=>{if(!id)return;if(id===props.preview?.ticket.id){revealPreview();return}filter(props.tickets.current_page,id)}
const selection=(rows:GridListRow[])=>{checked.value=rows}
const activateCell=(e:CellClickedEvent<GridListRow>|SuppressKeyboardEventParams<GridListRow>)=>{
  if(e.event instanceof KeyboardEvent && e.event.key!=='Enter')return
  if(!e.data || (e.event?.target instanceof Element && e.event.target.closest('a,button,input,select,textarea')) || window.getSelection()?.toString())return
  selectPreview(Number(e.data.id))
}
const keyboardPreview=(e:SuppressKeyboardEventParams<GridListRow>)=>{if(e.event.key!=='Enter')return false;activateCell(e);return true}
// AG Grid retains keyboard focus on the cell; the native text button is its mouse/screen-reader affordance.
const renderSubject=(p:ICellRendererParams<GridListRow>)=>{
  const button=document.createElement('button')
  button.type='button'
  button.className='ticket-subject-button'
  button.tabIndex=-1
  button.textContent=String(p.value??'—')
  button.title=button.textContent
  button.addEventListener('click',event=>{event.stopPropagation();selectPreview(Number(p.data?.id))})
  return button
}
const rowOrders=(row:GridListRow|undefined):OrderPreview[]=>Array.isArray(row?.order_previews)?row.order_previews as OrderPreview[]:[]
const renderOrders=(p:ICellRendererParams<GridListRow>)=>{
  const wrap=document.createElement('span')
  wrap.className='ticket-order-links'
  const orders=rowOrders(p.data)
  if(!orders.length){wrap.textContent=String(p.value??'—');return wrap}
  for(const order of orders){
    const button=document.createElement('button')
    button.type='button'
    button.className='ticket-order-button'
    button.textContent=order.number
    button.title='订单快看 · '+order.number
    button.addEventListener('click',event=>{event.stopPropagation();showOrder(order)})
    button.addEventListener('keydown',event=>{if(event.key==='Enter'||event.key===' ')event.stopPropagation()})
    wrap.append(button)
  }
  return wrap
}
const keyboardOrder=(e:SuppressKeyboardEventParams<GridListRow>)=>{
  if(e.event.key!=='Enter')return false
  const orders=rowOrders(e.data)
  if(orders.length===1){showOrder(orders[0]);return true}
  if(orders.length>1&&e.event.target instanceof Element){e.event.target.closest('.ag-cell')?.querySelector<HTMLElement>('.ticket-order-button')?.focus();return true}
  return false
}
const exportPage=()=>{const fields=['number','subject','order_number','customer_name','assignee','priority','status','opened_at'] as const;const cell=(v:unknown)=>{let text=String(v??'');if(/^(?:[\s]*[=+@-]|[\t\r\n])/.test(text))text="'"+text;return '"'+text.replace(/"/g,'""')+'"'};const lines=[['工单编号','主题','前台订单号','客户','负责人','优先级','状态','创建时间'].map(cell).join(','),...rows.value.map(r=>fields.map(k=>cell(r[k])).join(','))];const url=URL.createObjectURL(new Blob(['\uFEFF'+lines.join('\r\n')],{type:'text/csv;charset=utf-8'}));const a=document.createElement('a');a.href=url;a.download='ticket-page-'+props.tickets.current_page+'.csv';a.click();URL.revokeObjectURL(url)}

const submit=()=>{if(!orderPending.value)create.post('/ticket-os')}
const rows=computed(()=>props.tickets.data.map(t=>({...t,order_number:t.order_numbers.join('、')||'—',assignee:t.assignee??'未分配',status:label(t.status),priority:label(t.priority),opened_at:t.opened_at?.slice(0,10)??'—'})))
const columns=[
 gridColumn<GridListRow>({hide:false,field:'number',headerName:'工单编号',initialWidth:120,onCellClicked:activateCell,suppressKeyboardEvent:keyboardPreview}),
 gridColumn<GridListRow>({hide:false,field:'subject',headerName:'工单主题',initialWidth:230,lockVisible:true,cellRenderer:renderSubject,onCellClicked:activateCell,suppressKeyboardEvent:keyboardPreview}),
 gridColumn<GridListRow>({hide:false,field:'order_number',headerName:'前台订单号',initialWidth:165,cellRenderer:renderOrders,suppressKeyboardEvent:keyboardOrder}),
 gridColumn<GridListRow>({hide:false,field:'status',headerName:'状态',initialWidth:110,onCellClicked:activateCell,suppressKeyboardEvent:keyboardPreview}),
 gridColumn<GridListRow>({hide:false,field:'assignee',headerName:'负责人',initialWidth:115,onCellClicked:activateCell,suppressKeyboardEvent:keyboardPreview}),
 gridColumn<GridListRow>({hide:true,field:'customer_name',headerName:'客户',initialWidth:140,onCellClicked:activateCell,suppressKeyboardEvent:keyboardPreview}),
 gridColumn<GridListRow>({hide:true,field:'priority',headerName:'优先级',initialWidth:100,onCellClicked:activateCell,suppressKeyboardEvent:keyboardPreview}),
 gridColumn<GridListRow>({hide:true,field:'opened_at',headerName:'创建日期',initialWidth:120,onCellClicked:activateCell,suppressKeyboardEvent:keyboardPreview})
]
const pageSize=(v:number|'all')=>{if(typeof v==='number'&&[20,50,100].includes(v)){perPage.value=v;filter()}}
</script>
<template>
  <Head title="工单中心 · BYL ERP"/>
  <AuthenticatedLayout title="工单中心" :breadcrumbs="['BYL ERP','工单中心','全部工单']">
    <div class="erp-form-page"><div class="erp-form-content ticket-content">
      <div class="erp-form-header-row"><div><h1 class="erp-form-title">全部工单</h1><p class="erp-form-subtitle">客户服务 / 订单售后 / 物流异常统一工作台</p></div><div class="erp-form-header-actions page-header-actions"><Link v-if="canViewReports" href="/ticket-os/overview" class="erp-btn erp-btn-secondary">工单总表</Link><Link v-if="canViewReports" href="/ticket-os/reports" class="erp-btn erp-btn-secondary">周/月报表</Link><button v-if="canOperate" type="button" class="erp-btn erp-btn-primary" @click="toggleCreate">新建工单</button></div></div>
      <article v-if="orderContext" class="erp-form-card"><strong>当前关联订单：{{ orderContext.number }}</strong> · <Link href="/ticket-os">查看全部工单</Link></article>
      <div class="ticket-stats" aria-label="工单统计"><div class="erp-form-card stat"><span>工单总数</span><strong>{{total}}</strong></div><div v-for="s in statuses" :key="s" class="erp-form-card stat"><span>{{ label(s) }}</span><strong>{{ counts[s]??0 }}</strong></div></div>
      <article v-if="creating && canOperate" class="erp-form-card" aria-label="新建手工工单">
        <h2 class="erp-form-card-title">新建手工工单</h2>
        <form class="ticket-form" @submit.prevent="submit">
          <label>主题<input v-model="create.subject" required maxlength="255" class="erp-input"/></label>
          <label>优先级<select v-model="create.priority" class="erp-select"><option v-for="p in priorities" :key="p" :value="p">{{ label(p) }}</option></select></label>
          <label>负责人<select v-model="create.assigned_user_id" class="erp-select"><option value="">未分配</option><option v-for="u in users" :key="u.id" :value="u.id">{{ u.name }}</option></select></label>
          <div v-if="!orderContext" class="wide"><label>关联订单（可选）</label><TicketOrderPicker v-model="create.order_id" :disabled="create.processing" @pending="orderPending=$event"/><small v-if="orderPending">请先选择匹配订单，或清空搜索后不关联。</small></div>
          <label class="wide">客户反馈与处理描述<textarea v-model="create.description" class="erp-textarea" rows="3" maxlength="10000"/></label>
          <p v-for="(e,k) in create.errors" :key="k" class="erp-field-error wide">{{ e }}</p>
          <div class="wide"><button class="erp-btn erp-btn-primary" :disabled="create.processing||orderPending">保存工单</button> <button type="button" class="erp-btn erp-btn-secondary" @click="toggleCreate">取消</button></div>
        </form>
      </article>
      <article class="erp-form-card" v-if="!creating">
        <div class="ticket-tabs" role="group" aria-label="工单视图"><button v-for="t in tabs" :key="t.key" type="button" :class="{active:activeTab===t.key}" :aria-pressed="activeTab===t.key" @click="selectTab(t.key)">{{t.name}}</button></div>
        <form class="filters" @submit.prevent="filter()">
          <input v-model="q" class="erp-input" placeholder="搜索工单编号、前台订单号、主题、客户"/>
          <select v-model="assignee" class="erp-select"><option value="">全部负责人</option><option v-for="u in users" :key="u.id" :value="u.id">{{ u.name }}</option></select>
          <select v-model="category" aria-label="问题类型" class="erp-select"><option value="">历史归因分类</option><option v-for="c in categories" :key="c" :value="c">{{label(c)}}</option></select><select v-model="priority" aria-label="优先级筛选" class="erp-select"><option value="">全部优先级</option><option v-for="p in priorities" :key="p" :value="p">{{label(p)}}</option></select><button class="erp-btn erp-btn-secondary">筛选</button><button type="button" class="erp-btn erp-btn-secondary" @click="reset">重置</button><button type="button" class="erp-btn erp-btn-secondary" @click="exportPage">导出本页 CSV</button>
        </form>
        <div class="workspace"><div class="listpane"><div class="list-tools"><span>共 {{tickets.total}} 条 · 已选 {{checked.length}} 条</span><button type="button" class="erp-btn erp-btn-secondary" disabled title="批量写入尚未接入">批量处理（待接入）</button></div><GlobalGrid namespace="grid.ticket-os.all.v1" :column-settings-version="2" title="全部工单" :rows="rows" :columns="columns" :required-column-ids="['number','subject']" :default-pinned-right="0" :page="tickets" :show-search="false" :cell-text-selection="true" :enable-selection="true" :page-local-selection="true" @selection-change="selection" @page-change="filter" @page-size-change="pageSize"/></div><div ref="detailPane" class="detailpane" data-testid="ticket-detail-pane"><TicketDetailBody ref="panel" v-if="preview" :key="preview.ticket.id" v-bind="preview" compact/><div v-else class="empty">请选择本页工单</div></div></div>
      </article>
    </div></div>
    <OrderQuickView v-if="quickOrder" v-bind="quickOrder" @close="quickOrder=undefined"/>
  </AuthenticatedLayout>
</template>
<style scoped>
.ticket-stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(120px,1fr));gap:10px;margin-bottom:12px}.stat{display:grid;text-align:left;gap:8px}.stat strong{font-size:24px}.filters,.pagination{display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin:8px 0}.ticket-form{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}.ticket-form label{display:grid;gap:5px}.wide{grid-column:1/-1}.table-wrap{overflow:auto}.ticket-table{width:100%;border-collapse:collapse;font-size:13px;text-align:left}.ticket-table th,.ticket-table td{border-bottom:1px solid #dfe5e7;padding:10px 8px;vertical-align:top}.ticket-table a{color:#6251ad}.pagination{justify-content:flex-end}@media(max-width:700px){.ticket-form{grid-template-columns:1fr}}
.ticket-tabs{display:flex;flex-wrap:wrap;gap:4px;border-bottom:1px solid #dfe5e7;margin-bottom:8px}.ticket-tabs button{background:transparent;border:0;border-bottom:2px solid transparent;padding:8px 11px;color:inherit;cursor:pointer}.ticket-tabs button.active{border-bottom-color:#7861bd;color:#6651a4;font-weight:600}.stat.active{border-color:#7861bd}.stat small,.list-tools{font-size:12px;color:#667980}.ticket-content{max-width:none}.workspace{display:grid;grid-template-columns:minmax(0,1.05fr) minmax(0,1fr);gap:12px;align-items:start}.listpane,.detailpane{min-width:0}.detailpane{border-left:1px solid #dfe5e7;padding-left:12px;max-height:calc(100vh - 200px);overflow:auto}.list-tools{display:flex;gap:8px;justify-content:space-between;align-items:center;margin-bottom:6px}:deep(.ticket-order-links){display:inline-flex;gap:8px;align-items:center;vertical-align:middle;max-width:100%;overflow-x:auto;scrollbar-width:thin}:deep(.ticket-order-button){background:none;border:0;padding:0;font:inherit;text-align:left;color:#6651a4;cursor:pointer;flex:0 0 auto;white-space:nowrap}:deep(.ticket-order-button:hover){text-decoration:underline}:deep(.ticket-order-button:focus-visible){outline:2px solid #7861bd;outline-offset:2px}:deep(.ticket-subject-button){background:none;border:0;padding:0;max-width:100%;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;text-align:left;color:#6651a4;font:inherit;font-weight:600;cursor:pointer}:deep(.ticket-subject-button:hover){text-decoration:underline}:deep(.ticket-subject-button:focus-visible){outline:2px solid #7861bd;outline-offset:2px}.empty{padding:30px;text-align:center;color:#667980}@media(max-width:1050px){.workspace{grid-template-columns:1fr}.detailpane{border-left:0;padding-left:0;max-height:none;overflow:visible}}.ticket-content .filters .erp-input,.ticket-content .filters .erp-select{width:auto;min-width:118px;max-width:230px;flex:0 1 auto}.ticket-content .filters .erp-input{min-width:200px;flex:1 1 200px;max-width:350px}.ticket-stats .stat{padding:12px 14px;min-height:80px;gap:4px}.ticket-stats .stat strong{font-size:23px}.ticket-content .erp-form-header-row{margin-bottom:14px}.ticket-content .erp-form-card{margin-bottom:10px}@media(max-width:700px){.ticket-content .filters .erp-input,.ticket-content .filters .erp-select{max-width:none;flex:1 1 140px}}</style>
