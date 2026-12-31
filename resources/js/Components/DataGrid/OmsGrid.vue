<script setup lang="ts">
import axios from 'axios'
import { readonlyCellText, writeReadonlyCellText } from './readonlyCellClipboard'
import { publishGlobalFeedback } from '../../lib/globalFeedback'
import { usePage } from '@inertiajs/vue3'
import { computed, nextTick, onActivated, onDeactivated, onBeforeUnmount, ref, watch } from 'vue'
import { AgGridVue } from 'ag-grid-vue3'
import OmsServerFloatingFilter from './OmsServerFloatingFilter.vue'
import OmsServerOnlyFilter from './OmsServerOnlyFilter.vue'
import TrackingNumber from './TrackingNumber.vue'
import { trackingColumn } from '../../lib/trackingLinks'
import GridFieldSettings from './GridFieldSettings.vue'
import { resolveGridActionChoices, type GridActionChoice, type GridActionDefinition } from './gridActionPreference'
import { existingFieldCatalog,makeColumnDraft,type FieldGroups } from './gridFieldCatalog'
import {
  ClientSideRowModelModule, ColumnApiModule, RowApiModule, RenderApiModule,
  PaginationModule, RowSelectionModule, TextFilterModule, NumberFilterModule, CustomFilterModule,
  QuickFilterModule, CsvExportModule, TooltipModule, ColumnAutoSizeModule,
  GridStateModule, EventApiModule, CellApiModule, DragAndDropModule,
  CellStyleModule, LocaleModule, TextEditorModule, ModuleRegistry, themeBalham,
  type ColDef, type ColGroupDef, type ColumnState, type GridApi, type GridReadyEvent, type SortChangedEvent, type CellDoubleClickedEvent,
} from 'ag-grid-community'
import { pinnedStateForVisibleColumns, normalizeGridColumnWidth, restoreColumnWidths, resolveFixedColumnIds, verifyLegacyFixedIds, resizeFixedSide, retainOmsGridPreference, mergeUnavailableGridColumns, restoreSavedGridColumns, serializeOmsGridPreference, sanitizeLegacyNativeGridPreference, type OmsDensity, type OmsGridPreference } from './omsGridState'

// Only register features used by the shared table. Unused AG Grid community
// editors, infinite models and optional modules stay out of its lazy chunk.
// Tracking in the overseas workbench uses the native text editor.
const gridModules = [
  ClientSideRowModelModule, ColumnApiModule, RowApiModule, RenderApiModule,
  PaginationModule, RowSelectionModule, TextFilterModule, NumberFilterModule, CustomFilterModule,
  QuickFilterModule, CsvExportModule, TooltipModule, ColumnAutoSizeModule,
  GridStateModule, EventApiModule, CellApiModule, DragAndDropModule,
  CellStyleModule, LocaleModule, TextEditorModule,
]
ModuleRegistry.registerModules(gridModules)
type GridRow = Record<string, unknown>
type GridColumn = ColDef<GridRow> | ColGroupDef<GridRow>
type ServerPagination = { current_page: number; last_page: number; per_page: number; total: number; page_size_mode?: number | 'all' }
type ServerSort = { colId: string; direction: 'asc' | 'desc' }
const props = withDefaults(defineProps<{
  namespace: string
  columnSettingsVersion?: 1 | 2
  fieldGroups?: FieldGroups
  actionDefinitions?: GridActionDefinition[]
  columns: GridColumn[]
  rows: GridRow[]
  title?: string
  preferenceScope?: 'local' | 'account'
  legacyPreferenceNamespaces?: string[]
  columnPreferenceAliases?:Record<string,string>
  defaultPinnedLeft?: number
  defaultPinnedRight?: number
  requiredColumnIds?: string[]
  serverPagination?: ServerPagination
  serverPageSizeLocked?: boolean
  serverSort?: ServerSort
  serverSearch?: string
  serverColumnFilters?: Record<string, string>
  serverFilterColumns?: string[]
  compoundServerFilters?: boolean
  rowIdentityKey?: string
  selectionOrderKey?: string
  selectedOrderIds?: number[]
  showSearch?: boolean
  searchLabel?: string
  searchPlaceholder?: string
  enableSelection?: boolean
  cellTextSelection?: boolean
  allowAllRows?: boolean
  showClientCsvExport?: boolean
  rememberClientFilters?: boolean
}>(), {
  title: 'OMS Grid', preferenceScope: 'account', defaultPinnedLeft: 1,
  defaultPinnedRight: 1, requiredColumnIds: () => [], legacyPreferenceNamespaces: () => [],
  showSearch: true, enableSelection: true, cellTextSelection: false, allowAllRows: true, showClientCsvExport: true,
})

const emit = defineEmits<{
  (event: 'action-choices-change', choices: GridActionChoice[]): void
  (event: 'visible-columns-change', ids: string[]): void
  (event: 'selection-change', rows: GridRow[]): void
  (event: 'page-change', page: number): void
  (event: 'page-size-change', size: number | 'all'): void
  (event: 'sort-change', sort: { colId: string; direction: 'asc' | 'desc' | null }): void
  (event: 'search-change', value: string): void
  (event: 'column-search-change', filter: { colId: string; value: string }): void
}>()
const flatten = (definitions: GridColumn[]): ColDef<GridRow>[] =>
  definitions.flatMap(column => 'children' in column && column.children
    ? flatten(column.children as GridColumn[]) : [column as ColDef<GridRow>])
// Keep column definitions flat: no redundant first-level group header row.
const leafColumns = computed(() => flatten(props.columns).map(original => {
  const id=original.colId??original.field??''
  const col=trackingColumn(id,original.field)&&!original.cellRenderer&&!original.cellRendererSelector
    ? {...original,cellRenderer:TrackingNumber,cellRendererParams:{...original.cellRendererParams,suppressMouseEventHandling:(p:{event:Event})=>p.event.target instanceof Element&&!!p.event.target.closest('.erp-tracking-parts')},suppressKeyboardEvent:(p:Parameters<NonNullable<ColDef<GridRow>['suppressKeyboardEvent']>>[0])=>(p.event.target instanceof Element&&!!p.event.target.closest('.erp-tracking-parts'))||(original.suppressKeyboardEvent?.(p)??false)}
    : original
  if (!props.serverPagination) return col
  const key = col.colId ?? col.field ?? ''
  const filterEnabled = props.serverFilterColumns?.includes(key) ?? false
  return {
    ...col,
    // A paginated server grid must never apply a native client row predicate.
    filter: filterEnabled ? OmsServerOnlyFilter : false,
    suppressFloatingFilterButton: true,
    floatingFilter: filterEnabled,
    suppressHeaderFilterButton: true,
    suppressHeaderMenuButton: true,
    sort: props.serverSort?.colId === key ? props.serverSort.direction : null,
    ...(filterEnabled ? {
      // A column may supply a specialized server filter (e.g. a
      // controlled status dropdown); existing text filters remain default.
      floatingFilterComponent: col.floatingFilterComponent ?? OmsServerFloatingFilter,
      floatingFilterComponentParams: {
        ...(typeof col.floatingFilterComponentParams === 'object' && col.floatingFilterComponentParams !== null
          ? col.floatingFilterComponentParams : {}),
        filterValue: props.serverColumnFilters?.[key] ?? '',
        compoundEnabled: !!props.compoundServerFilters && !col.floatingFilterComponent,
        onServerFilter: (value: string) => emit('column-search-change', { colId: key, value }),
        suppressFilterButton: true,
      },
    } : {}),
  }
}))
const ids = computed(() => leafColumns.value.map(col => col.colId ?? col.field ?? '').filter(Boolean))
const names = computed(() => new Map(leafColumns.value.map(col => [col.colId ?? col.field ?? '', col.headerName ?? col.field ?? ''])))
const required = computed(() => new Set(props.requiredColumnIds))
const api = ref<GridApi<GridRow> | null>(null)
const states = ref<ColumnState[]>([])
const settingsOpen = ref(false)
// Stateful definition properties must never overwrite restored account state.
const knownLayoutIds = ref(new Set<string>())
const newOptionalIds = ref(new Set<string>())
const rememberKnownLayoutIds = (columns: ColumnState[]) => {
  const next = new Set(columns.map(c => c.colId))
  if (next.size !== knownLayoutIds.value.size || [...next].some(id => !knownLayoutIds.value.has(id))) {
    knownLayoutIds.value = next
  }
}
const renderColumns = computed(() => leafColumns.value.map(({hide,pinned,width,flex,minWidth:_minWidth,maxWidth:_maxWidth,...col}) => {
  const id = col.colId ?? col.field ?? ''
  const isNew = layoutReady.value && !knownLayoutIds.value.has(id) && !required.value.has(id)
  // Width and flex are stateful AG Grid definitions. Only use initial values;
  // otherwise a new Vue columnDefs array overwrites an in-progress drag.
  return {...col, resizable:true, minWidth:10, initialWidth:width ?? col.initialWidth,
    initialFlex:flex ?? col.initialFlex, initialHide:isNew ? true : hide ?? col.initialHide,
    initialPinned:isNew ? false : pinned ?? col.initialPinned}
}))
const fieldCatalog = computed(() => existingFieldCatalog(leafColumns.value.map(c=>newOptionalIds.value.has(c.colId??c.field??'')?{...c,hide:true,initialHide:true}:c), props.fieldGroups ?? {}, props.requiredColumnIds))
const settingsRequired = computed(() => fieldCatalog.value.filter(f=>f.required).map(f=>f.id))
const settingsWidths = computed(() => Object.fromEntries(leafColumns.value.map(c=>[c.colId??c.field??'',c.width])))
const actionPreferencePresent = ref(false)
const actionChoices = ref<GridActionChoice[]>(resolveGridActionChoices(props.actionDefinitions ?? []))
watch(actionChoices, choices => { emit('action-choices-change', choices); api.value?.refreshCells?.({columns:['actions'],force:true}) }, {immediate:true, deep:true})
watch(() => props.actionDefinitions, definitions => { actionChoices.value = resolveGridActionChoices(definitions ?? [], actionChoices.value) }, {deep:true})
const maximized = ref(false)
const density = ref<OmsDensity>('compact')
const pageSize = ref<number | 'all'>(50)
const pinnedLeft = ref(props.defaultPinnedLeft)
const pinnedRight = ref(props.defaultPinnedRight)
let fixedIds: {left:string[];right:string[]} | null = null
let lastLayout: OmsGridPreference | null = null
const query = ref(props.serverSearch ?? '')
const selectedCount = ref(0)
let restoringSelection = false
const visibleCount = ref(0)
const syncState = ref<'idle' | 'saving' | 'saved' | 'error' | 'conflict' | 'migration'>('idle')
const settingsBlocked = computed(() => syncState.value === 'conflict' || syncState.value === 'migration')
const layoutReady = ref(false)
const page = usePage()
const actorId = computed(() => {
  const value = (page.props as {auth?:{user?:{id?:number}}}).auth?.user?.id
  return Number.isSafeInteger(value) && Number(value) > 0 ? Number(value) : 0
})
const theme = themeBalham.withParams({ fontSize: 12, spacing: 5, headerFontSize: 12 })
const storageKey = computed(() => actorId.value > 0
  ? 'oms-grid-pref:user:' + actorId.value + ':' + props.namespace : null)
const scopedStorageKey = (namespace: string) => 'oms-grid-pref:user:' + actorId.value + ':' + namespace

const defaultColDef: ColDef<GridRow> = { sortable: true, filter: true, floatingFilter: true, resizable: true, minWidth: 10 }
const effectiveDefaultColDef = computed<ColDef<GridRow>>(() => props.serverPagination
  ? { ...defaultColDef, sortable: false, filter: false, floatingFilter: false }
  : defaultColDef)
const copyReadonlyCell=async(event:CellDoubleClickedEvent<GridRow>)=>{
  if(!event.node||!event.column)return
  const params=event.colDef.cellRendererParams
  const text=readonlyCellText({target:event.event?.target??null,editable:event.column.isCellEditable(event.node),columnId:event.column.getColId(),mode:params&&typeof params==='object'?params.mode:undefined,value:event.value})
  if(text===null)return
  const copied=await writeReadonlyCellText(text)
  publishGlobalFeedback({state:copied?'SUCCESS':'ERROR',title:copied?'已复制':'复制失败',message:copied?'':'剪切板不可用，请手动复制',copyable:false})
}
const rowSelection = { mode: 'multiRow' as const, selectAll: 'currentPage' as const }
const localeText = { page: '页', to: '至', of: '共', nextPage: '下一页', previousPage: '上一页', firstPage: '首页', lastPage: '末页', pageSizeSelectorLabel: '每页', noRowsToShow: '暂无数据' }
const rowHeight = computed(() => density.value === 'compact' ? 32 : 42)
const headerHeight = computed(() => density.value === 'compact' ? 31 : 38)
// Few loaded server rows: size the Grid to its content, not to the viewport.
// Full-screen mode and larger lists retain bounded height + row virtualization.
const autoHeight = computed(() => !!props.serverPagination && props.rows.length <= 10 && !maximized.value)
const isEmptyShortList = computed(() => autoHeight.value && props.rows.length === 0)
const orderedColumns = computed(() => states.value.filter(state => ids.value.includes(state.colId)))
const visibleColumns = computed(() => orderedColumns.value.filter(column => !column.hide))
watch([layoutReady, visibleColumns],([ready, columns])=>{if(ready)emit('visible-columns-change',columns.map(c=>c.colId))},{flush:'post'})
const resolvedPageSize = () => pageSize.value === 'all'
  ? Math.max(1, api.value?.getDisplayedRowCount() ?? props.rows.length)
  : pageSize.value
// "全部" applies to the loaded and filtered rows only; R3+ must preserve server-side paging contracts.
const clientFilterKey = () => props.rememberClientFilters && !props.serverPagination && storageKey.value ? storageKey.value + ':filters' : null
const saveClientFilters = () => {
  const key = clientFilterKey()
  if (!key || !api.value || restoring || !layoutReady.value) return
  try { window.localStorage.setItem(key, JSON.stringify({model:api.value.getFilterModel(),query:query.value})) } catch { /* optional cache */ }
}
const restoreClientFilters = () => {
  const key = clientFilterKey()
  if (!key || !api.value) return
  try {
    const saved = JSON.parse(window.localStorage.getItem(key) ?? 'null')
    if (saved && typeof saved.model === 'object' && saved.model !== null) api.value.setFilterModel(saved.model)
    if (typeof saved?.query === 'string') { query.value = saved.query; api.value.setGridOption('quickFilterText', query.value.trim()) }
  } catch { /* ignore invalid cache */ }
}
const onFiltered = () => {
  if (!props.serverPagination && pageSize.value === 'all' && api.value) {
    const count = resolvedPageSize()
    if (api.value.paginationGetPageSize() !== count) api.value.setGridOption('paginationPageSize', count)
  }
  refresh()
  saveClientFilters()
}
let restoring = false
let timer: ReturnType<typeof setTimeout> | undefined
let searchTimer: ReturnType<typeof setTimeout> | undefined
const submitSearch = () => {
  if (searchTimer) clearTimeout(searchTimer)
  const value = query.value.trim()
  if (props.serverPagination) {
    if (value !== (props.serverSearch ?? '').trim()) emit('search-change', value)
  } else { api.value?.setGridOption('quickFilterText', value); saveClientFilters() }
}
const searchInput = () => {
  if (!props.serverPagination && !props.rememberClientFilters) return
  if (searchTimer) clearTimeout(searchTimer)
  searchTimer = setTimeout(submitSearch, 450)
}
const clearSearch = () => {
  if (searchTimer) clearTimeout(searchTimer)
  query.value = ''
  submitSearch()
}
watch(() => props.serverSearch, value => {
  if (props.serverPagination && value !== undefined && value !== query.value) query.value = value
})
let dragged: string | null = null

let disposed = false
const refresh = () => {
  if (disposed || !api.value || api.value.isDestroyed?.()) return
  states.value = api.value.getColumnState() ?? []
  visibleCount.value = props.serverPagination?.total ?? api.value.getDisplayedRowCount()
  selectedCount.value = props.selectionOrderKey ? (props.selectedOrderIds?.length ?? 0) : (api.value.getSelectedRows()?.length ?? 0)
}
const orderKey = (row: GridRow | undefined): number | null => {
  const raw = row?.[props.selectionOrderKey ?? '']
  const id = Number(raw)
  return Number.isSafeInteger(id) && id > 0 ? id : null
}
const restoreSelections = () => {
  if (!props.selectionOrderKey || !api.value) return
  const selected = new Set(props.selectedOrderIds ?? [])
  restoringSelection = true
  try {
    api.value.forEachNode(node => {
      const shouldSelect = selected.has(orderKey(node.data) ?? -1)
      if (node.isSelected() !== shouldSelect) node.setSelected(shouldSelect)
    })
  } finally { restoringSelection = false }
  refresh()
}
const onRowSelected = (event: { node: { data?: GridRow; isSelected(): boolean }; api: GridApi<GridRow> }) => {
  if (!props.selectionOrderKey || restoringSelection) return
  const id = orderKey(event.node.data)
  if (id === null) return
  restoringSelection = true
  try {
    event.api.forEachNode(node => {
      if (node !== event.node && orderKey(node.data) === id && node.isSelected() !== event.node.isSelected()) {
        node.setSelected(event.node.isSelected())
      }
    })
  } finally { restoringSelection = false }
  // Some grid versions emit a selectionChanged source that is not in the
  // checkbox allowlist. Persist a real row toggle immediately, before a
  // model refresh can restore the previous controlled selection.
  emit('selection-change', event.api.getSelectedRows())
}
const onSelectionChanged = (event: { api: GridApi<GridRow>; source?: string }) => {
  if (restoringSelection) return
  if (props.selectionOrderKey) {
    // AG Grid emits selectionChanged when new server-page rows replace old
    // ones. That is NOT the user unchecking orders on the previous page.
    const userSources = ['checkboxSelected', 'rowClicked', 'spaceKey',
      'keyboardSelectAll', 'uiSelectAll', 'uiSelectAllFiltered', 'uiSelectAllCurrentPage']
    if (!userSources.includes(event.source ?? '')) return
  }
  refresh()
  emit('selection-change', event.api.getSelectedRows())
}
watch(() => props.selectedOrderIds, () => restoreSelections())
const getRowId = (params: { data: GridRow }) => String(params.data[props.rowIdentityKey ?? 'id'] ?? '')
const snapshot = (): OmsGridPreference => ({
  version: 1, columns: mergeUnavailableGridColumns((api.value?.getColumnState() ?? []).filter(c => ids.value.includes(c.colId)).map(c=>({colId:c.colId,hide:!!c.hide,width:normalizeGridColumnWidth(c.width),sort:c.sort??null})),lastLayout?.columns??[],new Set(ids.value)),
  pinnedLeft: pinnedLeft.value, pinnedRight: pinnedRight.value,
  density: density.value, pageSize: pageSize.value,
  ...(props.actionDefinitions?.length || lastLayout?.actionChoices ? {actionChoices: actionChoices.value} : {}),
  ...(fixedIds ? {fixedLeftIds: [...fixedIds.left], fixedRightIds: [...fixedIds.right]} : {}),
  ...(newOptionalIds.value.size ? {defaultHiddenIds:[...newOptionalIds.value]} : {}),
})
const readCache = (key: string): OmsGridPreference | null => {
  try {
    return retainOmsGridPreference(JSON.parse(window.localStorage.getItem(key) ?? 'null'),ids.value,props.columnPreferenceAliases)
  } catch { return null }
}
const cache = (value: OmsGridPreference) => {
  if (!storageKey.value) return
  try { window.localStorage.setItem(storageKey.value, JSON.stringify(value)) } catch { /* local cache is optional */ }
}
// Keep a durable account-scoped outbox until the server confirms the exact edit.
type PendingLayout = { value: OmsGridPreference; baseRevision: string | null }
let serverRevision: string | null = null
let saveInFlight = false
let pendingValue: OmsGridPreference | null = null
let retryTimer: ReturnType<typeof setTimeout> | undefined
let retryCount = 0
const outboxKey = computed(() => storageKey.value ? storageKey.value + ':pending-v2' : null)
const validRevision = (value: unknown): string | null => typeof value === 'string' && /^[a-f0-9]{64}$/.test(value) ? value : null
const readPending = (): PendingLayout | null => {
  try {
    if (!outboxKey.value) return null
    const raw = JSON.parse(window.localStorage.getItem(outboxKey.value) ?? 'null')
    const value = retainOmsGridPreference(raw?.value,ids.value,props.columnPreferenceAliases)
    return value ? {value,baseRevision:validRevision(raw.baseRevision)} : null
  } catch { return null }
}
const writePending = (value: OmsGridPreference) => {
  if (!outboxKey.value || props.preferenceScope !== 'account') return
  try { window.localStorage.setItem(outboxKey.value,JSON.stringify({value,baseRevision:serverRevision})) } catch { /* server confirmation still required */ }
}
const stableJson = (value: unknown): string => JSON.stringify(value,(_key,input) =>
  input && typeof input === 'object' && !Array.isArray(input)
    ? Object.fromEntries(Object.keys(input).sort().map(key=>[key,input[key]])) : input)
const sameLayout = (a: OmsGridPreference,b: OmsGridPreference) => stableJson(a) === stableJson(b)
const clearConfirmedPending = (value: OmsGridPreference) => {
  const stored = readPending()
  if (outboxKey.value && stored && sameLayout(stored.value,retainOmsGridPreference(value,ids.value,props.columnPreferenceAliases) ?? value)) {
    try { window.localStorage.removeItem(outboxKey.value) } catch { /* optional cache */ }
  }
}
const rememberRevision = (raw: unknown) => {
  serverRevision = validRevision(raw)
}
const save = async () => {
  if (props.preferenceScope === 'local') { syncState.value = 'saved'; pendingValue = null; return }
  if (saveInFlight || !pendingValue || settingsBlocked.value) return
  // Never send an unversioned write following a failed account read.
  if (!serverRevision) { syncState.value = 'error'; return }
  saveInFlight = true
  while (pendingValue) {
    const value = pendingValue
    pendingValue = null
    syncState.value = 'saving'
    try {
      const response = await axios.put('/ui/preferences/' + encodeURIComponent(props.namespace), {
        value:serializeOmsGridPreference(value),baseRevision:serverRevision,
      })
      if (!validRevision(response.data?.revision)) throw new Error('Missing account preference revision')
      rememberRevision(response.data?.revision)
      clearConfirmedPending(value)
      if (pendingValue) writePending(pendingValue)
      syncState.value = 'saved'
      retryCount = 0
    } catch (error) {
      const conflict = (error as {response?:{status?:number;data?:{value?:unknown;revision?:unknown}}}).response
      const confirmed = retainOmsGridPreference(conflict?.data?.value,ids.value,props.columnPreferenceAliases)
      if (conflict?.status === 409 && confirmed && sameLayout(confirmed,retainOmsGridPreference(value,ids.value,props.columnPreferenceAliases) ?? value)) {
        rememberRevision(conflict.data?.revision)
        clearConfirmedPending(value)
        if (pendingValue) writePending(pendingValue)
        syncState.value = 'saved'
        retryCount = 0
        continue
      }
      pendingValue ??= value
      syncState.value = conflict?.status === 409 ? 'conflict' : 'error'
      if (syncState.value === 'error' && !disposed && retryCount < 3) {
        const delay = 1000 * 2 ** retryCount++
        retryTimer = setTimeout(()=>{ void save() },delay)
      }
      break
    }
  }
  saveInFlight = false
}
const scheduleSave = () => {
  if (restoring || !api.value || !layoutReady.value || settingsBlocked.value) return
  refresh()
  pendingValue = snapshot()
  lastLayout = pendingValue
  rememberKnownLayoutIds(pendingValue.columns)
  cache(pendingValue)
  writePending(pendingValue)
  if (timer) clearTimeout(timer)
  timer = setTimeout(() => { void save() }, 450)
}
const lockedPins = () => ({
  left: leafColumns.value.filter(c => c.lockPinned && c.pinned === 'left').map(c => c.colId ?? c.field ?? ''),
  right: leafColumns.value.filter(c => c.lockPinned && c.pinned === 'right').map(c => c.colId ?? c.field ?? ''),
})
// Hide the optional parent action column without dropping its saved pin or
// affecting the V2.0 rule for other pinned and required columns.
const hideableFixedActions = () => new Set(props.actionDefinitions?.length || actionPreferencePresent.value ? ['actions'] : [])
const applyPins = (explicit = false) => {
  if (!api.value) return
  const raw = api.value.getColumnState()
  if (!Array.isArray(raw)) return
  const state = raw.filter(c => ids.value.includes(c.colId))
  if (explicit || !fixedIds) {
    const pinned = pinnedStateForVisibleColumns(state, pinnedLeft.value, pinnedRight.value, lockedPins())
    fixedIds = {left:pinned.filter(c => c.pinned === 'left').map(c => c.colId),
      right:pinned.filter(c => c.pinned === 'right').map(c => c.colId)}
  }
  pinnedLeft.value = fixedIds.left.length
  pinnedRight.value = fixedIds.right.length
  api.value.applyColumnState({ state: restoreSavedGridColumns(state,state,fixedIds,required.value,hideableFixedActions()), applyOrder: true })
  refresh()
}
const onColumnPinned = (event: {source?:string}) => {
  if (restoring || !api.value || !layoutReady.value || settingsBlocked.value) return
  if (event.source === 'uiColumnDragged' || event.source === 'columnMenu') {
    const visible = api.value.getColumnState().filter(c => ids.value.includes(c.colId) && !c.hide)
    const preserve=(side:'left'|'right')=>{
      const selected=visible.filter(c=>c.pinned===side).map(c=>({colId:c.colId}))
      return mergeUnavailableGridColumns(selected,(fixedIds?.[side]??[]).map(colId=>({colId})),new Set(ids.value)).map(c=>c.colId)
    }
    fixedIds = {left:preserve('left'),right:preserve('right')}
    pinnedLeft.value=fixedIds.left.length
    pinnedRight.value=fixedIds.right.length
    scheduleSave()
  }
}
const changePins = (side: 'left'|'right') => {
  if (!api.value || !fixedIds) return
  const requested = side === 'left' ? pinnedLeft.value : pinnedRight.value
  const state = api.value.getColumnState().filter(c => ids.value.includes(c.colId))
  fixedIds = resizeFixedSide(fixedIds,side,requested,state,lockedPins())
  restoring = true
  applyPins()
  restoring = false
  scheduleSave()
}
const restore = (value: OmsGridPreference) => {
  if (!api.value) return
  restoring = true
  actionPreferencePresent.value = value.actionChoices !== undefined
  actionChoices.value = resolveGridActionChoices(props.actionDefinitions ?? [], value.actionChoices)
  density.value = value.density
  if (!props.serverPagination) pageSize.value = value.pageSize
  pinnedLeft.value = value.pinnedLeft
  pinnedRight.value = value.pinnedRight
  const savedIds = new Set(value.columns.map(c=>c.colId))
  newOptionalIds.value = new Set([...newOptionalIds.value,...(value.defaultHiddenIds??[]),...ids.value.filter(id=>!savedIds.has(id) && !required.value.has(id))])
  fixedIds = resolveFixedColumnIds(value, lockedPins())
  const state = restoreColumnWidths(restoreSavedGridColumns(value.columns, api.value.getColumnState().filter(c => ids.value.includes(c.colId)), fixedIds, required.value,hideableFixedActions())).map(col => ({
    ...col,
    hide: required.value.has(col.colId) ? false : col.hide,
    sort: props.serverPagination
      ? (props.serverSort?.colId === col.colId ? props.serverSort.direction : null)
      : col.sort,
  }))
  api.value.applyColumnState({ state, applyOrder: true })
  applyPins()
  if (!props.serverPagination) api.value.setGridOption('paginationPageSize', resolvedPageSize())
  restoring = false
  refresh()
  lastLayout = value
  lastLayout = snapshot()
  rememberKnownLayoutIds(lastLayout.columns)
}
// R5: verify the actual V1 renderer on this authorized page while it is still
// hidden. A guessed list of historical field IDs is never sufficient to write.
const sameLayoutPins=(a:{left:string[];right:string[]},b:{left:string[];right:string[]})=>JSON.stringify(a)===JSON.stringify(b)
const renderedPins = (state: ColumnState[]) => ({
  left:state.filter(c=>!c.hide&&c.pinned==='left').map(c=>c.colId),
  right:state.filter(c=>!c.hide&&c.pinned==='right').map(c=>c.colId),
})
const restoreLegacyRuntime = (value:OmsGridPreference) => {
  if (!api.value) return null
  restoring = true
  const allowed=new Set(ids.value)
  // Apply the original V1 restore and pin algorithm using the live page's
  // actual authorized catalog and lock rules, not a server-side guess.
  const legacy=restoreColumnWidths(value.columns.filter(c=>allowed.has(c.colId))).map(c=>({
    ...c,hide:required.value.has(c.colId)?false:c.hide,
    sort:props.serverPagination?(props.serverSort?.colId===c.colId?props.serverSort.direction:null):c.sort,
  }))
  api.value.applyColumnState({state:legacy,applyOrder:true})
  const current=api.value.getColumnState().filter(c=>allowed.has(c.colId))
  api.value.applyColumnState({state:pinnedStateForVisibleColumns(current,value.pinnedLeft,value.pinnedRight,lockedPins())})
  const state=api.value.getColumnState().filter(c=>allowed.has(c.colId))
  const pins=renderedPins(state)
  // Keep the V1 display if migration is ambiguous; retain raw metadata without
  // persisting any guessed identities or allowing a normal edit to overwrite it.
  fixedIds=pins
  pinnedLeft.value=pins.left.length
  pinnedRight.value=pins.right.length
  density.value=value.density
  if(!props.serverPagination){pageSize.value=value.pageSize;api.value.setGridOption('paginationPageSize',resolvedPageSize())}
  lastLayout=value
  lastLayout=snapshot()
  rememberKnownLayoutIds(lastLayout.columns)
  restoring=false
  refresh()
  return {state,pins}
}
// Never expose AG Grid's default column order before personal settings are
// applied. The account copy wins over an older browser cache when available.
const load = async () => {
  const current = storageKey.value ? readCache(storageKey.value) : null
  if (props.preferenceScope === 'local' && current) { restore(current); return }
  const pending = readPending()
  let accountRead = false
  const account: {value:OmsGridPreference|null;raw:unknown} = {value:null,raw:null}
  const getServer = async (namespace: string, nativeLegacy = false): Promise<OmsGridPreference | null> => {
    if (props.preferenceScope !== 'account') return null
    try {
      const response = await axios.get('/ui/preferences/' + encodeURIComponent(namespace),{timeout:5000})
      const raw = response.data?.value
      const result = retainOmsGridPreference(raw,ids.value,props.columnPreferenceAliases)
        ?? (nativeLegacy ? sanitizeLegacyNativeGridPreference(raw,ids.value,props.defaultPinnedLeft,props.defaultPinnedRight) : null)
      if (namespace === props.namespace) {
        rememberRevision(response.data?.revision)
        accountRead = !!serverRevision
        account.value = result
        account.raw = raw
      }
      return result
    } catch { return null }
  }
  let value = await getServer(props.namespace) ?? current
  if (!value) {
    for (const namespace of props.legacyPreferenceNamespaces) {
      if (!namespace || namespace === props.namespace) continue
      value = await getServer(namespace,true)
        ?? (actorId.value > 0 ? readCache(scopedStorageKey(namespace)) : null)
      if (value) break
    }
  }
  if (disposed || !api.value || api.value.isDestroyed?.()) return
  // Acknowledged account state wins; replay a durable edit only on its original revision.
  const accountValue = account.value
  const rawAccountValue = account.raw
  if (accountRead && syncState.value==='migration') syncState.value='idle'
  if (pending && accountRead) {
    if (accountValue && sameLayout(accountValue,pending.value)) clearConfirmedPending(pending.value)
    else if (pending.baseRevision === serverRevision) {
      value = pending.value
      pendingValue = pending.value
    } else syncState.value = 'conflict'
  } else if (pending) {
    value = pending.value
    syncState.value = 'error'
  }
  let verifiedLegacy: {left:string[];right:string[]} | null = null
  let legacyRuntime: ReturnType<typeof restoreLegacyRuntime> = null
  if (accountRead && accountValue && accountValue.fixedLeftIds === undefined && !pending) {
    // Capture the current definitions before applying V1; otherwise absent
    // newly added fields could be mistaken for previously saved columns.
    const original=api.value.getColumnState().filter(c=>ids.value.includes(c.colId))
    verifiedLegacy = verifyLegacyFixedIds(rawAccountValue,accountValue,original,required.value,lockedPins(),props.columnPreferenceAliases)
    legacyRuntime=restoreLegacyRuntime(accountValue)
    if (verifiedLegacy && legacyRuntime && sameLayoutPins(verifiedLegacy,legacyRuntime.pins)) {
      value = {...accountValue,fixedLeftIds:verifiedLegacy.left,fixedRightIds:verifiedLegacy.right}
    } else {verifiedLegacy=null;syncState.value='migration'}
  }
  if (value && syncState.value !== 'migration') {
    restore(value)
    // The V2 render must reproduce the verified V1 identities on this actual
    // grid, not merely return matching metadata from a pure helper.
    if(verifiedLegacy&&legacyRuntime&&!sameLayoutPins(verifiedLegacy,renderedPins(api.value.getColumnState().filter(c=>ids.value.includes(c.colId))))){
      restoring=true
      api.value.applyColumnState({state:legacyRuntime.state,applyOrder:true})
      fixedIds=legacyRuntime.pins
      pinnedLeft.value=fixedIds.left.length
      pinnedRight.value=fixedIds.right.length
      lastLayout=accountValue
      lastLayout=snapshot()
      restoring=false
      refresh()
      verifiedLegacy=null
      syncState.value='migration'
    }
    if (!settingsBlocked.value) cache(snapshot())
  }
  else if (!value) { restoring = true; applyPins(); restoring = false; lastLayout = snapshot(); rememberKnownLayoutIds(lastLayout.columns) }
  if (pendingValue) { void save(); return }
  // Add identities to the exact V1 server record, without rewriting its columns.
  // CAS prevents this one-time migration from replacing a concurrent human edit.
  if (accountRead && accountValue && !pending && accountValue.fixedLeftIds === undefined && verifiedLegacy && rawAccountValue && typeof rawAccountValue === 'object') {
    try {
      const response = await axios.put('/ui/preferences/' + encodeURIComponent(props.namespace), {
        value:{...rawAccountValue,fixedLeftIds:verifiedLegacy.left,fixedRightIds:verifiedLegacy.right},baseRevision:serverRevision,
      })
      rememberRevision(response.data?.revision)
    } catch (error) {
      syncState.value = (error as {response?:{status?:number}}).response?.status === 409 ? 'conflict' : 'error'
    }
  }
  if (props.preferenceScope === 'account' && !accountRead) syncState.value = 'error'
}
const retryPreferences = async () => {
  if (settingsBlocked.value) return
  retryCount = 0
  if (pendingValue && serverRevision) { await save(); return }
  await load()
}
const reloadAccountLayout = async () => {
  if (!window.confirm('其他设备可能已保存更新的表格设置。确定放弃本机未保存的修改并重新读取服务器设置？')) return
  try {
    if (outboxKey.value) window.localStorage.removeItem(outboxKey.value)
    if (storageKey.value) window.localStorage.removeItem(storageKey.value)
  } catch { /* optional cache */ }
  pendingValue = null
  syncState.value = 'idle'
  await load()
}
const onReady = (event: GridReadyEvent<GridRow>) => {
  api.value = event.api
  restoring = true
  refresh()
  restoreSelections()
  void load().finally(() => {
    if (disposed || !api.value || api.value.isDestroyed?.()) return
    restoreClientFilters()
    restoring = false
    // A failed preference request still reveals a usable stable default.
    layoutReady.value = true
    refresh()
    // The layout preference service may move/reset horizontal columns
    // *after* Inertia's page mount. Notify D5 only once layout is stable.
    // Event is harmless outside the opted-in workspace.
    void nextTick(() => window.requestAnimationFrame(() => {
      window.dispatchEvent(new CustomEvent('erp:workspace-grid-layout-ready'))
    }))
  })
}
const toggleColumn = (colId: string, show: boolean) => {
  if (!api.value || (!show && (required.value.has(colId) || fixedIds?.left.includes(colId) || fixedIds?.right.includes(colId)))) return
  api.value.setColumnsVisible([colId], show)
  restoring = true
  applyPins()
  restoring = false
  scheduleSave()
}
const startDrag = (event: DragEvent, colId: string) => {
  dragged = colId
  event.dataTransfer?.setData('text/plain', colId)
  if (event.dataTransfer) event.dataTransfer.effectAllowed = 'move'
}
const dropColumn = (event: DragEvent, target: string) => {
  event.preventDefault()
  const source = dragged ?? event.dataTransfer?.getData('text/plain')
  dragged = null
  if (!source || source === target || !api.value) return
  const state = api.value.getColumnState()
  if (!Array.isArray(state)) return
  const from = state.findIndex(col => col.colId === source)
  const to = state.findIndex(col => col.colId === target)
  if (from < 0 || to < 0) return
  const [moved] = state.splice(from, 1)
  state.splice(to, 0, moved)
  restoring = true
  api.value.applyColumnState({ state, applyOrder: true })
  applyPins()
  restoring = false
  scheduleSave()
}
const saveFieldSettings = (value:{columns:ColumnState[];left:number;right:number;actionChoices:GridActionChoice[]}) => {
  if(!api.value||!layoutReady.value)return
  const current=new Map(api.value.getColumnState().map(c=>[c.colId,c]))
  const columns=makeColumnDraft(value.columns,fieldCatalog.value,settingsRequired.value).map(c=>({...current.get(c.colId),colId:c.colId,hide:c.hide,width:c.width??current.get(c.colId)?.width}))
  const previous = snapshot()
  let pins = fixedIds ?? resolveFixedColumnIds(previous,lockedPins())
  if (value.left !== previous.pinnedLeft) pins = resizeFixedSide(pins,'left',value.left,columns,lockedPins())
  if (value.right !== previous.pinnedRight) pins = resizeFixedSide(pins,'right',value.right,columns,lockedPins())
  restore({...previous,...(props.actionDefinitions?.length || previous.actionChoices ? {actionChoices:value.actionChoices} : {}),columns:mergeUnavailableGridColumns(columns,previous.columns,new Set(ids.value)),pinnedLeft:pins.left.length,pinnedRight:pins.right.length,fixedLeftIds:pins.left,fixedRightIds:pins.right})
  scheduleSave();settingsOpen.value=false
}
const resetGrid = () => {
  if (!api.value) return
  restoring = true
  const fixedWidths = api.value.getColumnState().filter(c=>fixedIds?.left.includes(c.colId)||fixedIds?.right.includes(c.colId)).map(c=>({colId:c.colId,width:c.width}))
  api.value.resetColumnState()
  // AG Grid's resetColumnState can retain a previously hidden column when a
  // locked pinned column becomes freely movable. "恢复默认" must explicitly
  // restore original per-definition visibility before recomputing pins.
  api.value.applyColumnState({ state: leafColumns.value.map(column => ({
    colId: column.colId ?? column.field ?? '',
    hide: newOptionalIds.value.has(column.colId??column.field??'') || (column.hide ?? column.initialHide) === true,
  })).filter(column => column.colId) })
  api.value.setFilterModel(null)
  api.value.setGridOption('quickFilterText', '')
  query.value = ''
  density.value = 'compact'
  pageSize.value = 50
  if (!props.serverPagination) api.value.setGridOption('paginationPageSize', 50)
  applyPins()
  api.value.applyColumnState({state:fixedWidths})
  // Explicit Grid API visibility is needed for formerly lockVisible columns:
  // resetting their state and pinning alone does not always re-show them.
  api.value.setColumnsVisible(leafColumns.value
    .filter(column => !newOptionalIds.value.has(column.colId??column.field??'') && (column.hide ?? column.initialHide) !== true)
    .map(column => column.colId ?? column.field ?? '').filter(Boolean), true)
  restoring = false
  // Commit the preference cache BEFORE a real server-page navigation.
  // Previously every reset emitted page-size-change(50), including when
  // already 50, immediately reloading an obsolete server-saved layout.
  scheduleSave()
  saveClientFilters()
  if (props.serverPagination && !props.serverPageSizeLocked && (props.serverPagination.page_size_mode ?? props.serverPagination.per_page) !== 50) {
    emit('page-size-change', 50)
  }
}
const changePageSize = (event: Event) => {
  const selector = event.target as HTMLSelectElement
  if (selector.value === 'all') {
    if (!props.allowAllRows) { selector.value = String(pageSize.value); return }
    const count = api.value?.getDisplayedRowCount() ?? props.rows.length
    const confirmed = window.confirm(`“全部”将展示当前筛选结果的 ${count} 条记录。数据过多可能使页面卡顿并增加浏览器负载。是否继续？`)
    if (!confirmed) { selector.value = String(pageSize.value); return }
    pageSize.value = 'all'
  } else {
    const next = Number(selector.value)
    if (![20, 50, 100].includes(next)) { selector.value = String(pageSize.value); return }
    pageSize.value = next
  }
  api.value?.setGridOption('paginationPageSize', resolvedPageSize())
  scheduleSave()
}
// Definition changes are not human edits. Reconcile from the previous layout.
watch(ids, (next, previous) => {
  if (!layoutReady.value || !lastLayout || !api.value || JSON.stringify(next) === JSON.stringify(previous)) return
  const saved = lastLayout
  void nextTick(() => { if (!disposed && api.value && syncState.value!=='migration') restore(saved) })
})
const onColumnLayoutEvent = (event: {source?:string;finished?:boolean}) => {
  if (!['uiColumnMoved','uiColumnResized','uiColumnDragged','toolPanelUi','toolPanelDragAndDrop','columnMenu'].includes(event.source ?? '')) return
  // Native drag emits many intermediate events. Persist once on release.
  if (event.source === 'uiColumnResized' && event.finished === false) return
  scheduleSave()
}
const preservePinnedColumns = () => []
const changeDensity = () => { density.value = density.value === 'compact' ? 'standard' : 'compact'; scheduleSave() }
const changeServerPageSize = (event: Event) => {
  const selector = event.target as HTMLSelectElement
  const previous = String(props.serverPagination?.page_size_mode ?? props.serverPagination?.per_page ?? 50)
  if (props.serverPageSizeLocked) { selector.value = previous; return }
  if (selector.value === 'all') {
    if (!props.allowAllRows) { selector.value = previous; return }
    const total = props.serverPagination?.total ?? 0
    if (total > 200) {
      window.alert('当前筛选共有 ' + total + ' 条订单，超过 200 条安全上限。请先缩小筛选范围，再选择“全部”；导出仍可使用原有服务器导出功能。')
      selector.value = previous
      return
    }
    if (!window.confirm('将加载当前筛选的全部 ' + total + ' 条订单，可能增加浏览器压力。是否继续？')) {
      selector.value = previous
      return
    }
    emit('page-size-change', 'all')
  } else {
    const next = Number(selector.value)
    if (![20, 50, 100].includes(next)) { selector.value = previous; return }
    emit('page-size-change', next)
  }
}
const onSortChanged = (event: SortChangedEvent<GridRow>) => {
  if (event.source === 'uiColumnSorted') scheduleSave()
  if (!props.serverPagination || restoring || !api.value) return
  const chosen = (event.api.getColumnState() ?? []).find(column => column.sort === 'asc' || column.sort === 'desc')
  const colId = chosen?.colId ?? 'date'
  const direction = chosen?.sort === 'asc' || chosen?.sort === 'desc' ? chosen.sort : null
  if (props.serverSort?.colId === colId && props.serverSort.direction === (direction ?? 'desc')) return
  emit('sort-change', { colId, direction })
}
const toggleMaximize = async () => {
  maximized.value = !maximized.value
  document.body.style.overflow = maximized.value ? 'hidden' : ''
  await nextTick()
  api.value?.refreshHeader()
}
watch(() => props.serverPagination, () => refresh(), { deep: true })
const onKeydown = (event: KeyboardEvent) => {
  if (event.key === 'Escape' && maximized.value) void toggleMaximize()
}
if (typeof window !== 'undefined') window.addEventListener('keydown', onKeydown)
onDeactivated(() => {
  if(searchTimer) {clearTimeout(searchTimer);searchTimer=undefined}
  if(typeof window!=='undefined') window.removeEventListener('keydown',onKeydown)
  if(maximized.value) document.body.style.overflow=''
})
onActivated(() => {
  if(typeof window!=='undefined') window.addEventListener('keydown',onKeydown)
  if(maximized.value) document.body.style.overflow='hidden'
})

onBeforeUnmount(() => {
  if (timer) { clearTimeout(timer); timer = undefined }
  if (retryTimer) clearTimeout(retryTimer)
  // An Inertia navigation or successful batch review may unmount this Grid
  // before the 450ms debounce expires. Persist the captured human edit now.
  if (pendingValue) void save()
  disposed = true
  api.value = null
  if (searchTimer) clearTimeout(searchTimer)
  if (typeof window !== 'undefined') window.removeEventListener('keydown', onKeydown)
  if (maximized.value) document.body.style.overflow = ''
})
</script>

<template>
  <section class="oms-grid" :class="{ 'is-maximized': maximized, 'is-auto-height': autoHeight, 'is-empty-short-list': isEmptyShortList }" aria-label="BYL ERP OMS 统一表格">
    <div class="oms-toolbar">
      <div class="oms-title"><strong>{{ title }}</strong></div>
      <div class="oms-actions"><slot name="actions" /></div>
      <div class="oms-spacer" />
      <input v-if="showSearch" v-model="query" class="oms-search" :aria-label="searchLabel ?? (serverPagination ? '搜索全部订单' : '搜索列表')" :placeholder="searchPlaceholder ?? (serverPagination ? '搜索全部订单 / 收件人 / 来源单号...' : '搜索当前列表...')" @input="searchInput" @keydown.enter.prevent="submitSearch" />
      <button v-if="showSearch" type="button" @click="submitSearch">搜索</button>
      <button v-if="showSearch && query" type="button" aria-label="清空表格搜索" @click="clearSearch">×</button>
      <button v-if="!serverPagination && showClientCsvExport" type="button" title="导出当前表格为 CSV" @click="api?.exportDataAsCsv()">导出 CSV</button>
      <span v-if="syncState === 'migration'" role="status">历史固定列待核验 · 原配置未覆盖</span>
      <button v-else-if="syncState === 'conflict'" type="button" @click="reloadAccountLayout">列设置存在版本冲突 · 重新读取</button>
      <button v-else-if="syncState === 'error'" type="button" @click="retryPreferences">列设置未确认 · 重试</button>
      <span v-else-if="syncState === 'saving'" role="status">保存列设置中…</span>
      <button type="button" :disabled="!layoutReady || settingsBlocked" :aria-pressed="settingsOpen" @click="settingsOpen = !settingsOpen">⚙ 列设置</button>
      <button type="button" :disabled="!layoutReady || settingsBlocked" @click="changeDensity">密度：{{ density === 'compact' ? '紧凑' : '标准' }}</button>
      <button type="button" :aria-label="maximized ? '退出最大化' : '最大化列表'" :title="maximized ? '退出最大化 (Esc)' : '最大化列表' " @click="toggleMaximize">{{ maximized ? '⤢ 退出' : '⛶ 最大化' }}</button>
    </div>
    <div class="oms-workspace">
      <div class="oms-main">
        <AgGridVue
          class="oms-ag-grid"
          :style="{visibility:layoutReady ? 'visible' : 'hidden'}"
          :dom-layout="autoHeight ? 'autoHeight' : 'normal'"
          :theme="theme"
          :modules="gridModules"
          :row-data="rows"
          :enable-cell-text-selection="cellTextSelection"
          :ensure-dom-order="cellTextSelection"
          :column-defs="renderColumns"
          :process-unpinned-columns="preservePinnedColumns"
          :maintain-column-order="true"
          :default-col-def="effectiveDefaultColDef"
          :row-selection="enableSelection ? rowSelection : undefined"
          :get-row-id="rowIdentityKey ? getRowId : undefined"
          :row-height="rowHeight"
          :header-height="headerHeight"
          :floating-filters-height="headerHeight"
          :pagination="!serverPagination"
          :pagination-page-size="50"
          :pagination-page-size-selector="false"
          :locale-text="localeText"
          :animate-rows="false"
          @grid-ready="onReady"
          @cell-double-clicked="copyReadonlyCell"
          @column-moved="onColumnLayoutEvent"
          @column-resized="onColumnLayoutEvent"
          @column-visible="onColumnLayoutEvent"
          @column-pinned="onColumnPinned"
          @sort-changed="onSortChanged"
          @filter-changed="onFiltered"
          @model-updated="() => { onFiltered(); restoreSelections() }"
          @row-selected="onRowSelected"
          @selection-changed="onSelectionChanged"
        />
        <div v-if="!layoutReady" class="oms-grid-layout-loading" role="status">正在恢复表格布局…</div>
        <div v-if="!serverPagination" class="oms-pagination-size"><label for="oms-grid-page-size">每页</label><select id="oms-grid-page-size" :value="pageSize" aria-label="每页显示条数" @change="changePageSize"><option value="20">20</option><option value="50">50</option><option value="100">100</option><option v-if="allowAllRows" value="all">全部</option></select></div>
        <div v-if="serverPagination" class="oms-server-pagination">
          <div class="oms-footer-left"><slot name="footer-left" :selected-count="selectedCount" /></div>
          <div class="oms-footer-right">
            <label v-if="!serverPageSizeLocked">每页 <select aria-label="服务端每页条数" :value="serverPagination.page_size_mode ?? serverPagination.per_page" @change="changeServerPageSize"><option value="20">20</option><option value="50">50</option><option value="100">100</option><option v-if="allowAllRows" value="all">全部</option></select></label>
            <span v-else>每页 {{ serverPagination.per_page }} 条</span>
            <span>共 {{ serverPagination.total }} 条 · 第 {{ serverPagination.current_page }} / {{ Math.max(1, serverPagination.last_page) }} 页</span>
            <button type="button" aria-label="上一页" :disabled="serverPagination.current_page <= 1" @click="emit('page-change', serverPagination.current_page - 1)">‹</button>
            <button type="button" aria-label="下一页" :disabled="serverPagination.current_page >= serverPagination.last_page" @click="emit('page-change', serverPagination.current_page + 1)">›</button>
          </div>
        </div>
      </div>
      <GridFieldSettings v-if="settingsOpen && (columnSettingsVersion === 2 || actionDefinitions?.length)" :catalog="fieldCatalog" :state="orderedColumns" :required-ids="settingsRequired" :left="pinnedLeft" :right="pinnedRight" :default-left="defaultPinnedLeft" :default-right="defaultPinnedRight" :default-widths="settingsWidths" :default-order="ids" :action-definitions="actionDefinitions" :action-choices="actionChoices" @cancel="settingsOpen=false" @save="saveFieldSettings" />
      <aside v-if="settingsOpen && columnSettingsVersion !== 2 && !actionDefinitions?.length" class="oms-side" aria-label="列设置">
        <div class="oms-side-head"><strong>列设置</strong><button type="button" aria-label="关闭列设置" @click="settingsOpen = false">×</button></div>
        <p class="oms-side-help">拖拽调整顺序；取消勾选隐藏列。</p>
        <div class="oms-pin-settings">
          <strong>固定列</strong>
          <div class="oms-pin-row"><label>左侧固定 <input v-model.number="pinnedLeft" type="number" min="0" :max="Math.max(0, visibleColumns.length - 1)" @change="changePins('left')" /> 列</label><label>右侧固定 <input v-model.number="pinnedRight" type="number" min="0" :max="Math.max(0, visibleColumns.length - 1)" @change="changePins('right')" /> 列</label></div>
          <small>固定列按字段身份保存；先取消固定，再隐藏固定字段。</small>
        </div>
        <div class="oms-column-list">
          <div v-for="column in orderedColumns" :key="column.colId" class="oms-column-row" draggable="true" @dragstart="startDrag($event, column.colId)" @dragover.prevent @drop="dropColumn($event, column.colId)">
            <span class="oms-drag" aria-hidden="true">⋮⋮</span>
            <input type="checkbox" :aria-label="'显示'+(names.get(column.colId)||column.colId)"
              :checked="!column.hide" :disabled="required.has(column.colId) || column.pinned === 'left' || column.pinned === 'right'" @change="toggleColumn(column.colId, ($event.target as HTMLInputElement).checked)" />
            <span>{{ names.get(column.colId) || column.colId }}</span>
            <small>{{ column.pinned === 'left' ? '左固定' : column.pinned === 'right' ? '右固定' : '' }}</small>
          </div>
        </div>
        <div class="oms-side-bottom"><button type="button" @click="resetGrid">恢复默认</button><button class="primary" type="button" @click="settingsOpen = false">完成</button></div>
      </aside>
    </div>
  </section>
</template>
<style scoped>
.oms-grid{display:flex;flex-direction:column;width:100%;height:calc(100vh - 164px);min-height:500px;background:#fff;border:1px solid #dbe1e9;border-radius:8px;overflow:hidden;color:#1e293b}
/* AG Grid's autoHeight includes only visible rows and keeps pager immediately
   below them, without the 500px minimum used for large virtualized lists. */
.oms-grid.is-auto-height{height:auto;min-height:0}
.oms-grid.is-auto-height .oms-workspace{flex:0 0 auto}
.oms-grid.is-auto-height .oms-ag-grid{flex:0 0 auto}
.oms-grid.is-maximized{position:fixed;inset:0;z-index:10000;width:100vw;height:100dvh;min-height:0;border:0;border-radius:0}
.oms-toolbar{display:flex;align-items:center;flex-wrap:wrap;gap:8px;padding:10px;background:#f8fafc;border-bottom:1px solid #dbe1e9}
.oms-toolbar button,.oms-pagination-size select,.oms-side button{border:1px solid #cbd5e1;background:white;border-radius:5px;padding:6px 10px;font-size:12px;cursor:pointer;color:#1e293b}
.oms-toolbar button:hover,.oms-side button:hover{border-color:#2563eb;color:#1d4ed8}
.oms-title{display:flex;flex-direction:column;min-width:155px;gap:2px;font-size:14px}.oms-title small{font-size:11px;color:#64748b}
.oms-spacer{flex:1}.oms-actions{display:flex;gap:6px}.oms-search{width:min(200px,35vw);height:30px;padding:5px 9px;border:1px solid #cbd5e1;border-radius:5px;font-size:12px}
.oms-workspace{display:flex;min-height:0;flex:1}.oms-main{position:relative;display:flex;flex-direction:column;min-width:0;flex:1}.oms-ag-grid{min-height:0;flex:1;width:100%}
/* AG Grid uses absolute positioning for OS overlay scrollbars. Keep the
   horizontal scrollbar in the document flow so it cannot cover data rows,
   including the last compact row. Its native calculated height and hidden
   state still control whether space is reserved; vertical scroll is unchanged. */
.oms-ag-grid :deep(.ag-body-horizontal-scroll.ag-scrollbar-invisible){position:relative;inset:auto;flex:none;background:var(--ag-data-background-color,#fff)}
.oms-ag-grid :deep(.ag-body-horizontal-scroll.ag-scrollbar-invisible.ag-apple-scrollbar){opacity:1;visibility:visible}
/* The AG theme's horizontal padding is 20px in total. Its 10px
 * column model otherwise renders a 20px box and overlaps the next column.
 * On native integer widths below 20px only, reduce padding so both header
 * and body use the exact model width (body has two 1px borders). */
:deep(:is(.ag-header-cell,.ag-cell):is([style*="width: 10px;"],[style*="width: 11px;"],[style*="width: 12px;"],[style*="width: 13px;"],[style*="width: 14px;"],[style*="width: 15px;"],[style*="width: 16px;"],[style*="width: 17px;"],[style*="width: 18px;"],[style*="width: 19px;"])){padding-inline:4px!important}
.oms-grid-layout-loading{position:absolute;inset:40px 0 40px;display:flex;align-items:center;justify-content:center;color:#64748b;font-size:12px;pointer-events:none}
.oms-pagination-size{position:absolute;left:12px;bottom:0;z-index:2;height:32px;display:flex;align-items:center;gap:6px;background:#fff;font-size:11px;color:#64748b}.oms-pagination-size select{padding:3px 5px;min-width:66px;font-size:12px}
.oms-server-pagination{height:38px;display:flex;align-items:center;justify-content:space-between;gap:8px;padding:0 14px;border-top:1px solid #dbe1e9;font-size:12px;color:#526072;white-space:nowrap}
.oms-footer-left{display:flex;align-items:center;min-width:0;flex:1;gap:8px}
.oms-footer-right{display:flex;align-items:center;justify-content:flex-end;gap:12px;flex-shrink:0}
.oms-server-pagination select,.oms-server-pagination button{padding:4px 8px;border:1px solid #cbd5e1;background:#fff;border-radius:5px;color:#1e293b}
.oms-server-pagination button:disabled{opacity:.4;cursor:default}
.oms-side{width:268px;flex:none;display:flex;flex-direction:column;min-height:0;border-left:1px solid #d6deea;background:#fff}
.oms-side-head{padding:12px;display:flex;justify-content:space-between;align-items:center;border-bottom:1px solid #e2e8f0}.oms-side-head button{border:none;font-size:20px;padding:0 5px}
.oms-side-help{font-size:11px;color:#64748b;margin:9px 12px}.oms-pin-settings{margin:0 10px 10px;padding:10px;background:#f1f5ff;border:1px solid #d4defa;border-radius:6px;font-size:12px}
.oms-pin-row{display:flex;gap:8px;margin:9px 0}.oms-pin-row label{font-size:11px;flex:1}.oms-pin-row input{width:47px;padding:3px;border:1px solid #cbd5e1;border-radius:4px}.oms-pin-settings small{color:#64748b;font-size:10px}
.oms-column-list{flex:1;overflow-y:auto;padding:0 10px}.oms-column-row{display:flex;align-items:center;gap:7px;min-height:29px;font-size:12px;cursor:grab}.oms-column-row input{accent-color:#2563eb}.oms-column-row small{margin-left:auto;color:#2563eb;font-size:10px}.oms-drag{color:#94a3b8;letter-spacing:-2px}
.oms-side-bottom{display:flex;gap:8px;padding:12px;border-top:1px solid #e2e8f0}.oms-side-bottom button{flex:1}.oms-side-bottom .primary{background:#155dfb;border-color:#155dfb;color:white}
@media(max-width:850px){.oms-side{width:215px}.oms-title{min-width:100px}.oms-toolbar{gap:5px}.oms-toolbar button{padding:5px 7px}}
</style>
