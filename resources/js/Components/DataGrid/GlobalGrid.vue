<script setup lang="ts">
import type { ColDef } from 'ag-grid-community'
import { computed, ref, watch } from 'vue'
import { router } from '@inertiajs/vue3'
import {orderRegistryColumns,orderRegistryGroups,registryAliases,encodeRegistrySelection,type OrderFieldRegistryProjection} from './orderFieldRegistry'
import OmsGrid from './OmsGrid.vue'
import type { GridActionChoice, GridActionDefinition } from './gridActionPreference'
import type { FieldGroups } from './gridFieldCatalog'

type Row = Record<string, unknown>
type Pager = { current_page: number; last_page: number; per_page: number; total: number }
const props = withDefaults(defineProps<{
  namespace: string
  columnSettingsVersion?: 1 | 2
  actionDefinitions?: GridActionDefinition[]
  fieldGroups?: FieldGroups
  legacyPreferenceNamespaces?: string[]
  title: string
  columns: ColDef<Row>[]
  rows: Row[]
  requiredColumnIds: string[]
  orderFields?: OrderFieldRegistryProjection|null
  registryDefaultVisible?: boolean
  orderFieldRowKey?:string
  registryQueryColumns?:string[]
  page?: Pager | null
  serverPageSizeLocked?: boolean
  rowIdentityKey?: string
  search?: string
  searchPlaceholder?: string
  sort?: { colId: string; direction: 'asc' | 'desc' }
  filterColumns?: string[]
  compoundServerFilters?: boolean
  filterValues?: Record<string, string>
  showSearch?: boolean
  enableSelection?: boolean
  pageLocalSelection?: boolean
  cellTextSelection?: boolean
  selectedOrderIds?: number[]
  clientCsvExport?: boolean
  defaultPinnedRight?: number
  defaultPinnedLeft?: number
  rememberClientFilters?: boolean
}>(), {
  page: null, rowIdentityKey: 'id', showSearch: true, enableSelection: false, cellTextSelection: false, clientCsvExport: false, defaultPinnedRight: 1, defaultPinnedLeft: 1, rememberClientFilters: false,
  filterColumns: () => [], filterValues: () => ({}),
})
// Catalogue metadata is stable between data-only requests; do not reset grid
// column state when the selected values arrive.
const registryCatalogue=ref<OrderFieldRegistryProjection|null>(null)
watch(()=>props.orderFields?.catalog, catalog=>{
  if(JSON.stringify(registryCatalogue.value?.catalog??null)!==JSON.stringify(catalog??null))
    registryCatalogue.value=catalog?{catalog,selected:[],values:{}}:null
},{immediate:true})
const aliases=computed(()=>registryAliases(props.namespace,props.columns,registryCatalogue.value))
const effectiveColumns=computed(()=>{
  const columns=orderRegistryColumns(props.columns,registryCatalogue.value,aliases.value,props.registryDefaultVisible)
  const ordered=props.registryDefaultVisible?[...columns.filter(c=>c.pinned!=='right'),...columns.filter(c=>c.pinned==='right')]:columns
  return ordered.map(c=>{
    const id=c.colId??c.field??''
    return props.page && props.registryQueryColumns?.includes(id) ? {...c,sortable:true} : c
  })
})
const effectiveRows=computed(()=>props.orderFields?props.rows.map(row=>({...row,__orderRegistryValues:props.orderFields?.values[String(row[props.orderFieldRowKey??'id'])]??{}})):props.rows)
let requestedKey:string|null=null
function requestVisibleOrderFields(ids:string[]){
  if(!props.orderFields)return
  const allowed=new Set(props.orderFields.catalog.map(f=>f.id))
  const selected=ids.filter(id=>allowed.has(id)).sort()
  const key=selected.join(',')
  if(key===[...props.orderFields.selected].sort().join(',')||key===requestedKey)return
  requestedKey=key
  router.reload({only:['orderFields'],data:{order_fields:encodeRegistrySelection(props.orderFields,selected)},onFinish:()=>{requestedKey=null}})
}
const effectiveGroups=computed(()=>orderRegistryGroups(props.fieldGroups,props.orderFields,aliases.value))
const effectiveRequired=computed(()=>props.orderFields?props.requiredColumnIds.filter(id=>id==='actions'||id==='line'):props.requiredColumnIds)
const emit = defineEmits<{
  (event: 'action-choices-change', choices: GridActionChoice[]): void
  (event: 'page-change', page: number): void
  (event: 'page-size-change', size: number | 'all'): void
  (event: 'sort-change', sort: { colId: string; direction: 'asc' | 'desc' | null }): void
  (event: 'search-change', value: string): void
  (event: 'column-search-change', filter: { colId: string; value: string }): void
  (event: 'selection-change', rows: Row[]): void
}>()
</script>

<template>
  <div data-testid="erp-global-grid-v1" class="erp-global-grid-v1">
    <OmsGrid :key="namespace"
      :action-definitions="actionDefinitions" @action-choices-change="emit('action-choices-change', $event)"
      :namespace="namespace" :column-settings-version="columnSettingsVersion" :field-groups="effectiveGroups"
      :legacy-preference-namespaces="legacyPreferenceNamespaces" :column-preference-aliases="aliases"
      :title="title"
      :columns="effectiveColumns"
      :rows="effectiveRows"
      :required-column-ids="effectiveRequired"
      :server-pagination="props.page ?? undefined"
      :server-page-size-locked="serverPageSizeLocked"
      :row-identity-key="rowIdentityKey"
      :server-search="search"
      :server-sort="sort"
      :server-filter-columns="filterColumns" :compound-server-filters="compoundServerFilters"
      :server-column-filters="filterValues"
      :show-search="showSearch"
      search-label="表格内搜索全部记录"
      :search-placeholder="searchPlaceholder ?? '搜索全部记录...'"
      :enable-selection="enableSelection"
      :cell-text-selection="cellTextSelection"
      :selection-order-key="enableSelection && !pageLocalSelection ? rowIdentityKey : undefined"
      :selected-order-ids="pageLocalSelection ? undefined : selectedOrderIds"
      :allow-all-rows="false"
      :show-client-csv-export="clientCsvExport"
      preference-scope="account"
      :default-pinned-left="defaultPinnedLeft"
      :remember-client-filters="rememberClientFilters"
      :default-pinned-right="defaultPinnedRight"
      @visible-columns-change="requestVisibleOrderFields"
      @selection-change="emit('selection-change', $event)"
      @page-change="emit('page-change', $event)"
      @page-size-change="emit('page-size-change', $event)"
      @search-change="emit('search-change', $event)"
      @sort-change="emit('sort-change', $event)"
      @column-search-change="emit('column-search-change', $event)"
    >
      <template #actions><slot name="actions" /></template>
      <template #footer-left="slotProps"><slot name="footer-left" v-bind="slotProps" /></template>
    </OmsGrid>
  </div>
</template>
<style scoped>
.erp-global-grid-v1{width:100%;min-width:0}
:deep(.oms-grid){height:clamp(460px,65vh,800px)}
/* Short server-backed lists override the large-list height. */
:deep(.oms-grid.is-auto-height){height:auto;min-height:0}
/* AG Grid autoHeight keeps a 150px internal scrolling-row minimum even
   when only one record exists. Override it ONLY for short server lists. */
:deep(.oms-grid.is-auto-height .ag-grid-scrolling-rows){min-height:0}
/* Empty results still need room for AG Grid's "暂无数据" overlay. */
:deep(.oms-grid.is-auto-height.is-empty-short-list .ag-grid-scrolling-rows){min-height:72px}
@media(max-width:767px){:deep(.oms-grid){height:clamp(400px,61vh,650px)}}
</style>
