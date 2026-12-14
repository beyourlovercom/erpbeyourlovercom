<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3'
import { ref } from 'vue'
import AuthenticatedLayout from '../../../Layouts/AuthenticatedLayout.vue'
import { label, statuses, priorities } from './ticketWorkbenchLabels'
type User={id:number;name:string}
type Ticket={id:number;number:string;subject:string;customer_name:string|null;status:string;priority:string;assignee:string|null;opened_at:string|null}
const props=defineProps<{tickets:{data:Ticket[];total:number;current_page:number;last_page:number};filters:{q?:string;status?:string;assignee?:number;per_page?:number;order?:number};counts:Record<string,number>;users:User[];canOperate:boolean;orderContext?:{id:number;number:string;customer_id:number|null}|null}>()
const q=ref(props.filters.q??'')
const status=ref(props.filters.status??'')
const assignee=ref(props.filters.assignee??'')
const perPage=ref(props.filters.per_page??20)
const creating=ref(false)
const create=useForm({subject:'',description:'',priority:'normal',assigned_user_id:'',customer_id:props.orderContext?.customer_id??'',order_id:props.orderContext?.id??''})
const filter=(page=1)=>router.get('/ticket-os',{q:q.value,status:status.value,assignee:assignee.value,per_page:perPage.value,order:props.orderContext?.id,page},{preserveState:true,replace:true})
const submit=()=>create.post('/ticket-os')
</script>
<template>
  <Head title="工单中心 · BYL ERP"/>
  <AuthenticatedLayout title="工单中心" :breadcrumbs="['BYL ERP','工单中心','全部工单']">
    <div class="erp-form-page"><div class="erp-form-content">
      <div class="erp-form-header-row"><div><h1 class="erp-form-title">全部工单</h1><p class="erp-form-subtitle">售后处理与问题归因 · 邮件、追偿及结算接口尚未启用</p></div><div class="erp-form-header-actions page-header-actions"><Link href="/ticket-os/quality" class="erp-btn erp-btn-secondary">产品质量分析</Link><button v-if="canOperate" type="button" class="erp-btn erp-btn-primary" @click="creating=!creating">新建工单</button></div></div>
      <article v-if="orderContext" class="erp-form-card"><strong>当前关联订单：{{ orderContext.number }}</strong> · <Link href="/ticket-os">查看全部工单</Link></article>
      <div class="ticket-stats"><button v-for="s in statuses" :key="s" type="button" class="erp-form-card stat" @click="status=s;filter()"><span>{{ label(s) }}</span><strong>{{ counts[s]??0 }}</strong></button></div>
      <article v-if="creating && canOperate" class="erp-form-card">
        <h2 class="erp-form-card-title">新建手工工单</h2>
        <form class="ticket-form" @submit.prevent="submit">
          <label>主题<input v-model="create.subject" required maxlength="255" class="erp-input"/></label>
          <label>优先级<select v-model="create.priority" class="erp-select"><option v-for="p in priorities" :key="p" :value="p">{{ label(p) }}</option></select></label>
          <label>负责人<select v-model="create.assigned_user_id" class="erp-select"><option value="">未分配</option><option v-for="u in users" :key="u.id" :value="u.id">{{ u.name }}</option></select></label>
          <label v-if="!orderContext">已核实客户 ID（可暂不绑定）<input v-model="create.customer_id" type="number" min="1" class="erp-input"/></label>
          <label class="wide">客户反馈与处理描述<textarea v-model="create.description" class="erp-textarea" rows="3" maxlength="10000"/></label>
          <p v-for="(e,k) in create.errors" :key="k" class="erp-field-error wide">{{ e }}</p>
          <div class="wide"><button class="erp-btn erp-btn-primary" :disabled="create.processing">保存工单</button> <button type="button" class="erp-btn erp-btn-secondary" @click="creating=false">取消</button></div>
        </form>
      </article>
      <article class="erp-form-card">
        <form class="filters" @submit.prevent="filter()">
          <input v-model="q" class="erp-input" placeholder="搜索工单编号、主题、客户"/>
          <select v-model="status" class="erp-select"><option value="">全部状态</option><option v-for="s in statuses" :key="s" :value="s">{{ label(s) }}</option></select>
          <select v-model="assignee" class="erp-select"><option value="">全部负责人</option><option v-for="u in users" :key="u.id" :value="u.id">{{ u.name }}</option></select>
          <button class="erp-btn erp-btn-secondary">筛选</button>
        </form>
        <div class="table-wrap"><table class="ticket-table"><thead><tr><th>工单编号</th><th>主题</th><th>客户</th><th>优先级</th><th>负责人</th><th>状态</th><th>创建时间</th></tr></thead><tbody><tr v-for="t in tickets.data" :key="t.id"><td><Link :href="'/ticket-os/'+t.id">{{ t.number }}</Link></td><td>{{ t.subject }}</td><td>{{ t.customer_name??'未绑定' }}</td><td>{{ label(t.priority) }}</td><td>{{ t.assignee??'未分配' }}</td><td>{{ label(t.status) }}</td><td>{{ t.opened_at?.slice(0,10)??'—' }}</td></tr><tr v-if="!tickets.data.length"><td colspan="7">没有匹配工单</td></tr></tbody></table></div>
        <div class="pagination"><span>共 {{ tickets.total }} 条 · {{ tickets.current_page }}/{{ tickets.last_page }} 页</span><select v-model="perPage" class="erp-select" @change="filter()"><option v-for="n in [20,50,100]" :key="n" :value="n">{{n}} 条/页</option></select><button class="erp-btn erp-btn-secondary" :disabled="tickets.current_page<=1" @click="filter(tickets.current_page-1)">上一页</button><button class="erp-btn erp-btn-secondary" :disabled="tickets.current_page>=tickets.last_page" @click="filter(tickets.current_page+1)">下一页</button></div>
      </article>
    </div></div>
  </AuthenticatedLayout>
</template>
<style scoped>
.ticket-stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(120px,1fr));gap:10px;margin-bottom:12px}.stat{display:grid;text-align:left;gap:8px;cursor:pointer}.stat strong{font-size:24px}.filters,.pagination{display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin:8px 0}.ticket-form{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}.ticket-form label{display:grid;gap:5px}.wide{grid-column:1/-1}.table-wrap{overflow:auto}.ticket-table{width:100%;border-collapse:collapse;font-size:13px;text-align:left}.ticket-table th,.ticket-table td{border-bottom:1px solid #dfe5e7;padding:10px 8px;vertical-align:top}.ticket-table a{color:#6251ad}.pagination{justify-content:flex-end}@media(max-width:700px){.ticket-form{grid-template-columns:1fr}}
</style>
