import type { ColumnState } from 'ag-grid-community'

export type OmsDensity = 'compact' | 'standard'
export type OmsGridPreference = {
  version: 1
  columns: ColumnState[]
  pinnedLeft: number
  pinnedRight: number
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
  return {
    version: 1,
    columns,
    pinnedLeft: count(value.pinnedLeft),
    pinnedRight: count(value.pinnedRight),
    density: value.density === 'standard' ? 'standard' : 'compact',
    pageSize,
  }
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
