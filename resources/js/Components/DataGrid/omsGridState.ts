import type { ColumnState } from 'ag-grid-community'
import { resolveGridActionChoices, type GridActionChoice } from './gridActionPreference'

export type OmsDensity = 'compact' | 'standard'
export type OmsGridPreference = {
  version: 1
  columns: ColumnState[]
  pinnedLeft: number
  pinnedRight: number
  fixedLeftIds?: string[]
  fixedRightIds?: string[]
  defaultHiddenIds?: string[]
  actionChoices?: GridActionChoice[]
  density: OmsDensity
  pageSize: number | 'all'
}

const count = (n: unknown): number => Number.isFinite(Number(n)) ? Math.max(0, Math.floor(Number(n))) : 0

export function clampPinnedCounts(total: number, requestedLeft: number, requestedRight: number) {
  const size = Math.max(0, Math.floor(total))
  // Always preserve at least one unpinned data column when possible.
  const maxPinned = Math.max(0, size - 1)
  const left = Math.min(count(requestedLeft), maxPinned)
  const right = Math.min(count(requestedRight), maxPinned - left)
  return { left, right }
}

export function pinnedStateForVisibleColumns(
  columns: Pick<ColumnState, 'colId' | 'hide'>[],
  left: number,
  right: number,
  locked: { left?: string[]; right?: string[] } = {},
): Array<{ colId: string; pinned: 'left' | 'right' | null }> {
  const visible = columns.filter(column => !column.hide).map(column => column.colId)
  const visibleSet = new Set(visible)
  const fixedLeft = new Set((locked.left ?? []).filter(id => visibleSet.has(id)))
  const fixedRight = new Set((locked.right ?? []).filter(id => visibleSet.has(id) && !fixedLeft.has(id)))
  const counts = clampPinnedCounts(visible.length,
    Math.max(left, fixedLeft.size),Math.max(right,fixedRight.size))
  const free = visible.filter(id => !fixedLeft.has(id) && !fixedRight.has(id))
  const leftIds = new Set([...fixedLeft,...free.slice(0,Math.max(0,counts.left-fixedLeft.size))])
  const available = free.filter(id => !leftIds.has(id))
  const rightIds = new Set([...fixedRight,
    ...available.slice(Math.max(0,available.length-Math.max(0,counts.right-fixedRight.size)))])
  return columns.map(column => ({
    colId: column.colId,
    pinned: leftIds.has(column.colId) ? 'left' : rightIds.has(column.colId) ? 'right' : null,
  }))
}

/** Freeze V1 pins using saved order, not the current definition order. */
export function resolveFixedColumnIds(value: OmsGridPreference, locked: {left?: string[]; right?: string[]} = {}) {
  if (value.fixedLeftIds !== undefined && value.fixedRightIds !== undefined)
    return {left: [...value.fixedLeftIds], right: [...value.fixedRightIds]}
  const known = new Set(value.columns.map(c => c.colId))
  const state = pinnedStateForVisibleColumns(value.columns, value.pinnedLeft, value.pinnedRight, {
    left: (locked.left ?? []).filter(id => known.has(id)),
    right: (locked.right ?? []).filter(id => known.has(id)),
  })
  return {left: state.filter(c => c.pinned === 'left').map(c => c.colId),
    right: state.filter(c => c.pinned === 'right').map(c => c.colId)}
}

/**
 * A V1 row never stored identities. Only migrate when its saved visible order
 * and the current V1 renderer's required/locked/default rules imply the same
 * left/right identities. A missing visible field or alias collision is not
 * evidence of permission to replace a pinned field.
 */
export function verifyLegacyFixedIds(raw: unknown, value: OmsGridPreference, current: ColumnState[],
  required: ReadonlySet<string>, locked: {left?:string[];right?:string[]}={}, aliases:Record<string,string>={}) {
  if (!raw || typeof raw !== 'object') return null
  const record=raw as {columns?:unknown[];compactColumns?:unknown[];pinnedLeft?:unknown;pinnedRight?:unknown}
  if (!Number.isSafeInteger(record.pinnedLeft) || !Number.isSafeInteger(record.pinnedRight)
    || Number(record.pinnedLeft)<0 || Number(record.pinnedRight)<0) return null
  const input=Array.isArray(record.compactColumns)
    ? record.compactColumns.map(c=>Array.isArray(c)?{colId:c[0],hide:c[1]===1}:null)
    : record.columns
  if (!Array.isArray(input)) return null
  const allowed=new Set(current.map(c=>c.colId)), seen=new Set<string>(), visible:string[]=[]
  for (const entry of input) {
    if (!entry || typeof entry!=='object' || !('colId' in entry) || typeof entry.colId!=='string') return null
    const id=aliases[entry.colId]??entry.colId
    if (seen.has(id)) return null
    seen.add(id)
    if (!('hide' in entry) || entry.hide!==true) {
      if (!allowed.has(id)) return null
      visible.push(id)
    }
  }
  const left=Number(record.pinnedLeft), right=Number(record.pinnedRight)
  if (left+right>=visible.length) return null
  const expected={left:visible.slice(0,left),right:right?visible.slice(-right):[]}
  const savedIds=new Set(value.columns.map(c=>c.colId))
  const legacyState=[...value.columns.filter(c=>allowed.has(c.colId)).map(c=>({...c,hide:required.has(c.colId)?false:c.hide})),
    ...current.filter(c=>!savedIds.has(c.colId))]
  const actual=pinnedStateForVisibleColumns(legacyState,left,right,locked)
  const rendered={left:actual.filter(c=>c.pinned==='left').map(c=>c.colId),right:actual.filter(c=>c.pinned==='right').map(c=>c.colId)}
  if (JSON.stringify(expected)!==JSON.stringify(rendered)) return null
  return expected
}

/** Resize only the side explicitly edited; never make room by unpinning the opposite side. */
export function resizeFixedSide(fixed: {left:string[];right:string[]}, side:'left'|'right', requested:number, columns: Pick<ColumnState,'colId'|'hide'>[], locked: {left?:string[];right?:string[]}={}) {
  const other = side === 'left' ? 'right' : 'left'
  const visible = columns.filter(c => !c.hide).map(c=>c.colId)
  const unavailable = fixed[side].filter(id => !visible.includes(id))
  const retained = fixed[side].filter(id => visible.includes(id))
  const mandatory = (locked[side] ?? []).filter(id => visible.includes(id) && !fixed[other].includes(id))
  const maximum = Math.max(0,visible.length-fixed[other].filter(id=>visible.includes(id)).length-1)
  const target = Math.max(mandatory.length,Math.min(maximum,Math.max(0,count(requested)-unavailable.length)))
  // Preserve the saved order of retained pins, even when some are domain-locked.
  const optional = retained.filter(id => !mandatory.includes(id)).slice(0,Math.max(0,target-mandatory.length))
  const selected = retained.filter(id => mandatory.includes(id) || optional.includes(id))
  for (const id of mandatory) if (!selected.includes(id)) selected.push(id)
  const free = visible.filter(id => !fixed[other].includes(id) && !selected.includes(id))
  const need = Math.max(0,target-selected.length)
  const extra = side === 'left' ? free.slice(0,need) : free.slice(free.length-need)
  return {...fixed,[side]:[...selected,...extra,...unavailable]}
}

export function restoreSavedGridColumns(saved: ColumnState[], current: ColumnState[], fixed: {left: string[]; right: string[]}, required: ReadonlySet<string>, hideableFixed: ReadonlySet<string> = new Set()) {
  const known = new Set(current.map(c => c.colId))
  const savedIds = new Set(saved.map(c => c.colId))
  const left = new Set(fixed.left), right = new Set(fixed.right)
  const columns = [...saved.filter(c => known.has(c.colId)), ...current.filter(c => !savedIds.has(c.colId)).map(c => ({...c, hide: true}))].map(c => ({
    ...c, hide: required.has(c.colId) || ((left.has(c.colId) || right.has(c.colId)) && !hideableFixed.has(c.colId)) ? false : !!c.hide,
    pinned: left.has(c.colId) ? 'left' as const : right.has(c.colId) ? 'right' as const : null,
  }))
  const byId = new Map(columns.map(c => [c.colId,c]))
  return [...fixed.left.flatMap(id => byId.has(id) ? [byId.get(id)!] : []),
    ...columns.filter(c => !left.has(c.colId) && !right.has(c.colId)),
    ...fixed.right.flatMap(id => byId.has(id) ? [byId.get(id)!] : [])]
}

/**
 * Clamp only out-of-contract saved widths to the current column definition.
 * A previous pinned operation column could store a 350px width. Removing its
 * lock alone would keep that width forever in the account preference.
 * Do not change other columns or the user's chosen pin counts/order.
 */
export function restoreColumnWidths(
  columns: ColumnState[],
  limits: Record<string, { minWidth?: number; maxWidth?: number }>,
): ColumnState[] {
  return columns.map(column => {
    if (typeof column.width !== 'number' || !Number.isFinite(column.width)) return column
    const limit = limits[column.colId]
    if (!limit) return column
    const low = limit.minWidth ?? 65
    const high = Math.max(low, limit.maxWidth ?? 800)
    const width = Math.min(high, Math.max(low, column.width))
    return width === column.width ? column : { ...column, width }
  })
}

export function sanitizeOmsGridPreference(
  raw: unknown,
  allowedIds: string[],
  aliases:Record<string,string>={},
): OmsGridPreference | null {
  if (!raw || typeof raw !== 'object') return null
  const value = raw as Partial<OmsGridPreference> & {compactColumns?:unknown[]}
  const inputColumns=Array.isArray(value.compactColumns)
    ? value.compactColumns.map(c=>Array.isArray(c)?{colId:c[0],hide:c[1]===1,width:c[2],sort:c[3]}:null)
    : value.columns
  if (!Array.isArray(inputColumns)) return null
  const valid = new Set(allowedIds)
  const used = new Set<string>()
  const columns: ColumnState[] = []
  for (const input of inputColumns) {
    if (!input || typeof input !== 'object' || typeof input.colId !== 'string') continue
    const id=aliases[input.colId]??input.colId
    if (!valid.has(id)) continue
    if(used.has(id)){
      // A formerly separate canonical extra was visible: preserve its visibility
      // on the surviving rendered field, without moving or overwriting its width.
      if(input.hide!==true){const prior=columns.find(c=>c.colId===id);if(prior)prior.hide=false}
      continue
    }
    used.add(id)
    columns.push({
      colId: id,
      hide: input.hide === true,
      width: typeof input.width === 'number' && Number.isFinite(input.width) ? Math.max(65, Math.min(800, input.width)) : undefined,
      sort: input.sort === 'asc' || input.sort === 'desc' ? input.sort : null,
    })
  }
  if (!columns.length) return null
  const pageSize = value.pageSize === 'all' ? 'all' : [20, 50, 100].includes(Number(value.pageSize)) ? Number(value.pageSize) : 50
  const fixedIds = (input: unknown) => Array.isArray(input)
    ? [...new Set(input.filter((id): id is string => typeof id === 'string').map(id => aliases[id] ?? id).filter(id => /^[A-Za-z0-9_.:-]{1,200}$/.test(id)))]
    : undefined
  const fixedLeftIds = fixedIds(value.fixedLeftIds)
  const fixedRightIds = fixedIds(value.fixedRightIds)?.filter(id => !fixedLeftIds?.includes(id))
  const defaultHiddenIds = fixedIds(value.defaultHiddenIds)
  return {
    version: 1,
    columns,
    ...(Array.isArray(value.actionChoices) ? {actionChoices: resolveGridActionChoices([], value.actionChoices)} : {}),
    ...(fixedLeftIds !== undefined && fixedRightIds !== undefined ? {fixedLeftIds, fixedRightIds} : {}),
    ...(defaultHiddenIds?.length ? {defaultHiddenIds} : {}),
    pinnedLeft: count(value.pinnedLeft),
    pinnedRight: count(value.pinnedRight),
    density: value.density === 'standard' ? 'standard' : 'compact',
    pageSize,
  }
}

/**
 * Retain non-rendered metadata from the account record. Permission changes
 * must not delete another day's layout; the renderer still filters current IDs.
 */
export function retainOmsGridPreference(raw:unknown, allowedIds:string[], aliases:Record<string,string>={}):OmsGridPreference|null {
  if(!raw||typeof raw!=='object')return null
  const v=raw as {columns?:unknown[];compactColumns?:unknown[]}
  const source=Array.isArray(v.compactColumns)?v.compactColumns.map(c=>Array.isArray(c)?c[0]:null)
    : Array.isArray(v.columns)?v.columns.map(c=>c&&typeof c==='object'&&'colId' in c?c.colId:null):[]
  const retained=source.filter((id):id is string=>typeof id==='string'&&/^[A-Za-z0-9_.:-]{1,200}$/.test(id))
  return sanitizeOmsGridPreference(raw,[...new Set([...allowedIds,...retained.map(id=>aliases[id]??id)])],aliases)
}

/** Reinsert unavailable fields at their original slots without changing the order of the currently editable fields. */
export function mergeUnavailableGridColumns(current:ColumnState[], previous:ColumnState[], available:ReadonlySet<string>):ColumnState[] {
  const next=[...current], out:ColumnState[]=[]
  for(const column of previous){
    if(!available.has(column.colId))out.push({...column})
    else if(next.length)out.push(next.shift()!)
  }
  return [...out,...next]
}

/** Import the authorized account's old native column order only via an explicit legacy namespace. */
export function sanitizeLegacyNativeGridPreference(raw: unknown, allowedIds: string[], pinnedLeft: number, pinnedRight: number): OmsGridPreference | null {
  if (!raw || typeof raw !== 'object') return null
  const input = (raw as {columns?: unknown}).columns
  if (!Array.isArray(input)) return null
  const allowed = new Set(allowedIds)
  const seen = new Set<string>()
  const columns: ColumnState[] = []
  for (const c of input) {
    if (!c || typeof c.key !== 'string' || typeof c.visible !== 'boolean' || !allowed.has(c.key) || seen.has(c.key)) continue
    seen.add(c.key)
    columns.push({colId:c.key,hide:!c.visible})
  }
  if (!columns.length) return null
  return {version:1,columns,pinnedLeft,pinnedRight,density:'compact',pageSize:50}
}


/** Compact only large registry layouts; retain stable IDs, order and width.
 * The old format remains readable, and revoked/unknown IDs still sanitize. */
export function serializeOmsGridPreference(value:OmsGridPreference) {
 if(value.columns.length<400)return value
 const {columns,...rest}=value
 return {...rest,compactColumns:columns.map(c=>[c.colId,c.hide?1:0,c.width??null,c.sort??null])}
}
