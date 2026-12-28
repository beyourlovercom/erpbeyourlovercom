<script setup lang="ts">
import {computed} from 'vue'
import type {ColDef} from 'ag-grid-community'
import GlobalGridTemplates from '../../Components/DataGrid/GlobalGridTemplates.vue'
import type {OrderFieldRegistryProjection} from '../../Components/DataGrid/orderFieldRegistry'
import {currentContactQuery} from '../../Components/Orders/orderContactQuery'
import { Head, Link, router } from '@inertiajs/vue3'
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue'
import { pilotPageLayout } from '../../lib/workspaceKeepAlivePilot'
const PageLayout = pilotPageLayout(AuthenticatedLayout)
const inPilotHost = PageLayout !== AuthenticatedLayout
import StatusBar from '../../Components/Logistics/StatusBar.vue'
import ColumnSettingsHeader from '../../Components/DataGrid/ColumnSettingsHeader.vue'
import { useAccountGridPreferences, type GridColumnDefinition } from '../../Composables/useAccountGridPreferences'
type Row={ shipment_id?:number;order_id?:number; contact_user_name?: string | null;order_url:string|null;external_order_number:string|null;erp_order_id:string|null;tracking_number:string|null}
const props=defineProps<{canBrowseLegacyArchive?:boolean;orderFields?:OrderFieldRegistryProjection|null;shipments:{data:Row[];current_page?:number;last_page?:number;per_page?:number;total?:number};statusBar:{key:string;label:string;url:string;count:number}[]}>()
type ColumnKey = 'order_number' | 'contact' | 'tracking'
const definitions: GridColumnDefinition<ColumnKey>[] = [{ key: 'order_number', label: '订单号' }, { key: 'contact', label: '订单联络人' }, { key: 'tracking', label: '追踪号' }]
const { columns, visibleColumns, syncState, toggle, startDrag, drop, reset } = useAccountGridPreferences<ColumnKey>({ namespace: 'grid.logistics.completed.v1', definitions, requiredKeys: ['order_number'] })
const completedRows=computed(()=>props.shipments.data.map(row=>({...row,id:row.shipment_id,number:row.erp_order_id??'—',contact:row.contact_user_name??'未分配'})))
const completedColumns:ColDef<Record<string,unknown>>[]=[{field:'number',headerName:'订单号',width:190},{field:'contact',headerName:'订单联络人',width:140},{field:'tracking_number',headerName:'追踪号',width:190},{colId:'actions',headerName:'操作',width:140,lockVisible:true}]
const completedPager=computed(()=>({current_page:props.shipments.current_page??1,last_page:props.shipments.last_page??1,per_page:props.shipments.per_page??50,total:props.shipments.total??props.shipments.data.length}))
const goToPage=(page:number)=>router.get('/logistics/completed',{...currentContactQuery(),page},{preserveState:true,replace:true})
</script>
<template><Head v-if="!inPilotHost" title="已完结 · BYL ERP"/><PageLayout title="物流" :breadcrumbs="['BYL ERP','物流','已完结']"><section class="mvp-page">
      <StatusBar :statuses="statusBar"/><h2>已完结</h2><Link v-if="canBrowseLegacyArchive" class="mvp-button" href="/logistics/historical-archive">历史发货档案（按订单/运单查询）</Link><GlobalGridTemplates v-if="orderFields" namespace="grid.logistics.completed.v2" title="已完结" :order-fields="orderFields" order-field-row-key="order_id" :rows="completedRows" :columns="completedColumns" :page="completedPager" :required-column-ids="['actions']" :show-search="false" server-page-size-locked cell-text-selection @page-change="goToPage"><template #cell-number="{row}"><Link v-if="row.order_url" :href="String(row.order_url)">{{ row.number }}</Link><span v-else>{{ row.number }}</span></template><template #cell-actions="{row}"><Link v-if="row.order_url" :href="String(row.order_url)">查看订单</Link><span v-else>—</span></template></GlobalGridTemplates><div v-else class="mvp-table-wrap"><table class="mvp-table"><thead><tr><th v-for="column in visibleColumns" :key="column.key">{{ column.label }}</th><th>操作</th><ColumnSettingsHeader :columns="columns" :required-keys="['order_number']" :sync-state="syncState" @toggle="toggle" @start-drag="startDrag" @drop="drop" @reset="reset" /></tr></thead><tbody><tr v-for="(row,index) in shipments.data" :key="index"><td v-for="column in visibleColumns" :key="column.key"><template v-if="column.key === 'order_number'"><Link v-if="row.order_url" :href="row.order_url" class="mvp-link">{{ row.erp_order_id ?? '—' }}</Link><span v-else>{{ row.erp_order_id ?? '—' }}</span></template><template v-else-if="column.key === 'contact'">{{ row.contact_user_name ?? '未分配' }}</template><template v-else>{{ row.tracking_number ?? '—' }}</template></td><td>—</td></tr><tr v-if="shipments.data.length === 0"><td :colspan="visibleColumns.length + 2" class="mvp-empty">暂无已完结物流单</td></tr></tbody></table></div></section></PageLayout></template>
