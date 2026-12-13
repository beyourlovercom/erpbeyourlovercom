<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3'
import { ref } from 'vue'
import { pilotPageLayout } from '../../lib/workspaceKeepAlivePilot'
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue'
import ParameterCenterNav from '../../Components/Products/ParameterCenterNav.vue'
import GlobalGridTemplates from '../../Components/DataGrid/GlobalGridTemplates.vue'
import type { ColDef } from 'ag-grid-community'
import type { TemplateRow } from '../../Components/DataGrid/GridTemplateCell'
const PageLayout=pilotPageLayout(AuthenticatedLayout)
const inPilotHost=PageLayout!==AuthenticatedLayout
type Row={id:number;sku:string;name:string;design_status:string|null;design_published:boolean;factory_status:string;weight_kg:number|null;shipping_weight_kg:number|null;barcode_69:string|null}
const props=defineProps<{parameterCenterTabs:{key:string;label:string;href:string}[];page:{data:Row[];current_page:number;last_page:number;per_page:number;total:number};q:string;factory:boolean;canManage:boolean;summary:{total:number;design_missing:number;factory_assigned:number;factory_missing:number;factory_pending_review:number}}>()
const search=ref(props.q)
const columns:ColDef<TemplateRow>[]=[{field:'sku',headerName:'SKU',width:130,pinned:'left'},{field:'name',headerName:'产品名称',width:240},{field:'design_status',headerName:'共享参数',width:125},{field:'factory_status',headerName:'工厂填报',width:125},{field:'weight_kg',headerName:'正式产品重量 kg',width:160},{field:'shipping_weight_kg',headerName:'运输参考重量 kg',width:160},{field:'barcode_69',headerName:'69码',width:170},{colId:'actions',headerName:'操作',width:130,pinned:'right'}]
const statuses:Record<string,string>={parameter_master:'已填写',unassigned:'未指派',not_started:'待填报',draft:'草稿',submitted:'待审核',approved:'已审核',rejected:'待修正'}
function load(page=1,size=props.page.per_page){router.get('/products/parameter-center',{q:search.value||undefined,page,per_page:size,view:props.factory?'factory':undefined},{preserveScroll:true,preserveState:true})}
function changeSize(size:number|'all'){if(typeof size==='number')load(1,size)}
</script>
<template>
 <Head v-if="!inPilotHost" title="产品参数中心"/>
 <PageLayout title="产品参数中心" :breadcrumbs="['BYL ERP','产品','产品参数中心']">
  <ParameterCenterNav :tabs="parameterCenterTabs" :active="factory?'factory':'overview'"/>
  <div class="grid grid-cols-2 md:grid-cols-4 gap-3 mb-4">
   <div v-for="s in [{label:'产品总数',v:summary.total},{label:'共享参数未填写',v:summary.design_missing},{label:'工厂待填报',v:summary.factory_missing},{label:'工厂待审核记录',v:summary.factory_pending_review}]" :key="s.label" class="bg-white border rounded p-3"><div class="text-sm text-gray-500">{{s.label}}</div><strong class="text-2xl">{{s.v}}</strong></div>
  </div>
  <div class="flex gap-2 mb-3"><input v-model="search" class="border rounded px-2" placeholder="搜索 SKU / 产品名" @keyup.enter="load()"/><button class="mvp-button mvp-button-secondary" @click="load()">搜索</button></div>
  <p class="text-xs text-gray-500 mb-3">正式产品重量和运输参考重量独立显示；三方共同维护同一份参数。已填写指至少一项有效维护值，不代表全部字段填写完成。工厂任务及审核在产品360管理。</p>
  <GlobalGridTemplates namespace="grid.products.parameter-center.v1" :title="factory?'工厂任务管理':'参数总览'" :columns="columns" :rows="page.data" :page="page" :required-column-ids="['sku','actions']" :show-search="false" row-identity-key="id" @page-change="load" @page-size-change="changeSize">
   <template #cell-design_status="{row}">{{statuses[String(row.design_status)]??'未填写'}}</template>
   <template #cell-factory_status="{row}">{{statuses[String(row.factory_status)]??'—'}}</template>
   <template #cell-actions="{row}"><Link :href="factory||!canManage?'/products/'+row.id:'/products/weight-evidence?tab=design&sku='+encodeURIComponent(String(row.sku))" class="mvp-link">{{factory?'任务 / 审核':'查看参数'}}</Link></template>
  </GlobalGridTemplates>
 </PageLayout>
</template>
