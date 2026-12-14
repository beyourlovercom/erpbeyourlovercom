<script setup lang="ts">
import { Head,Link,router } from '@inertiajs/vue3'
import { computed,ref } from 'vue'
import AuthenticatedLayout from '../../../Layouts/AuthenticatedLayout.vue'
import { claimKind,claimState,money } from './claimLabels'
type Claim={id:number;kind:string;counterparty_name:string;root_number:string;state:string;currency:string|null;requested_minor:number;confirmed_minor:number;received_minor:number;deadline:string|null}
const props=defineProps<{claims:{data:Claim[];total:number;current_page:number;last_page:number};filters:{kind?:string;state?:string;q?:string;overdue?:boolean;warehouse_id?:number};today:string}>()
const kind=ref(props.filters.kind??'')
const state=ref(props.filters.state??'')
const q=ref(props.filters.q??'')
const overdue=ref(!!props.filters.overdue)
const title=computed(()=>kind.value?claimKind(kind.value):'费用追偿台账')
const states=['draft','ready','submitted','acknowledged','disputed','confirmed','partial','settled','rejected']
const search=(page=1)=>router.get('/ticket-os/claims',{kind:kind.value,state:state.value,q:q.value,overdue:overdue.value?1:0,warehouse_id:props.filters.warehouse_id,page},{preserveState:true,replace:true})
</script>
<template>
<Head :title="title+' · BYL ERP'"/><AuthenticatedLayout :title="title" :breadcrumbs="['BYL ERP','工单中心',title]"><div class="erp-form-page"><div class="erp-form-content">
<div class="erp-form-header-row"><div><h1 class="erp-form-title">{{title}}</h1><p class="erp-form-subtitle">各币种分别列账；已确认未赔付 ≠ 未确认申请。新建追偿请先进入关联工单。</p></div><div class="erp-form-header-actions page-header-actions"><Link href="/ticket-os" class="erp-btn erp-btn-secondary">全部工单</Link></div></div>
<article class="erp-form-card"><form class="filters" @submit.prevent="search()"><select v-model="kind" class="erp-select"><option value="">全部类型</option><option value="factory">工厂追偿</option><option value="logistics">物流丢件追偿</option></select><select v-model="state" class="erp-select"><option value="">全部状态</option><option v-for="s in states" :key="s" :value="s">{{claimState(s)}}</option></select><input v-model="q" class="erp-input" placeholder="订单号 / 工厂 / 仓库"/><label><input v-model="overdue" type="checkbox"/> 已超过索赔截止日</label><button class="erp-btn erp-btn-secondary">筛选</button></form>
<div class="table-wrap"><table><thead><tr><th>编号</th><th>原订单</th><th>追偿对象</th><th>状态</th><th>申请</th><th>确认</th><th>已赔付</th><th>已确认未赔付</th><th>截止日</th></tr></thead><tbody><tr v-for="c in claims.data" :key="c.id"><td><Link :href="'/ticket-os/claims/'+c.id">CLM-{{c.id}}</Link></td><td>{{c.root_number}}</td><td>{{c.counterparty_name}}<small>{{claimKind(c.kind)}}</small></td><td>{{claimState(c.state)}}</td><td>{{money(c.requested_minor,c.currency)}}</td><td>{{money(c.confirmed_minor,c.currency)}}</td><td>{{money(c.received_minor,c.currency)}}</td><td>{{money(c.confirmed_minor-c.received_minor,c.currency)}}</td><td :class="{overdue:c.deadline&&c.deadline<today&&!['settled','rejected'].includes(c.state)}">{{c.deadline??'未核实'}}</td></tr><tr v-if="!claims.data.length"><td colspan="9">暂无符合条件的追偿</td></tr></tbody></table></div>
<div class="filters"><span>共 {{claims.total}} 条 · {{claims.current_page}}/{{claims.last_page}} 页</span><button class="erp-btn erp-btn-secondary" :disabled="claims.current_page<=1" @click="search(claims.current_page-1)">上一页</button><button class="erp-btn erp-btn-secondary" :disabled="claims.current_page>=claims.last_page" @click="search(claims.current_page+1)">下一页</button></div></article>
</div></div></AuthenticatedLayout>
</template>
<style scoped>.filters{display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin:8px 0}.table-wrap{overflow:auto}table{width:100%;border-collapse:collapse;white-space:nowrap;font-size:13px;text-align:left}th,td{padding:10px 8px;border-bottom:1px solid #dfe5e7}small{display:block;color:#667980}.overdue{color:#b53c34;font-weight:600}</style>
