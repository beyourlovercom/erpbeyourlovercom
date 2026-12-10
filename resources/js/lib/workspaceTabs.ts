/**
 * ERP V4 R3: bounded *navigation* tabs. This deliberately does not keep
 * AG Grid pages mounted; only the current Inertia page owns heavy components.
 * One browser tab stores its own workspace state via sessionStorage.
 */
export type WorkspaceTab = { key: string; href: string; title: string; lastUsed: number; pinned?: boolean; pinOrder?: number }
export const WORKSPACE_TAB_LIMIT = 30
export const WORKSPACE_PIN_LIMIT = 3

const domesticViews: Record<string, string> = {
  review: '待审核', stockout: '缺货', pending: '待发货', frozen: '冻结发货', outsource: '外采单',
  'today-4px': '今日速达', 'today-weship': '今日纬狮',
  exceptions: '异常订单', today: '今日订单', all: '全部国内订单',
}
const forbidden = /[\\\u0000-\u001f]/

// Never restore external links, logout actions, malformed URLs or auth endpoints.
export const safeWorkspaceHref = (raw: string): string | null => {
  if (typeof raw !== 'string' || !raw.startsWith('/') || raw.startsWith('//') || forbidden.test(raw)) return null
  try {
    const url = new URL(raw, 'https://erp-workspace.invalid')
    if (url.origin !== 'https://erp-workspace.invalid') return null
    if (/^\/(?:login|logout|password|sanctum|api)(?:\/|$)/i.test(url.pathname)) return null
    if (url.pathname === '/logistics/china') {
      const legacy = url.searchParams.get('view')?.toLowerCase()
      if (legacy === '4px' || legacy === 'weship') {
        url.searchParams.set('view', 'all')
        url.searchParams.set('filter_carrier', legacy)
      }
    }
    return url.pathname + url.search + url.hash
  } catch { return null }
}

// Laravel may reorder scalar query parameters in the canonical page URL.
 // Only ordinary unique scalar keys can share a cache identity; repeated or
 // structured parameters retain the exact raw address and ordering.
export const workspaceSnapshotIdentity = (href:string):string|null => {
  const safe=safeWorkspaceHref(href)
  if(!safe)return null
  const url=new URL(safe,'https://erp-workspace.invalid')
  const keys=[...url.searchParams.keys()]
  if(keys.some(key=>!(/^[A-Za-z0-9_]+$/).test(key))||new Set(keys).size!==keys.length)return safe
  url.searchParams.sort()
  return url.pathname+url.search+url.hash
}

export const workspaceKey = (href: string): string | null => {
  const safe = safeWorkspaceHref(href)
  if (!safe) return null
  const url = new URL(safe, 'https://erp-workspace.invalid')
  const view = url.pathname === '/logistics/china' ? url.searchParams.get('view') : null
  return url.pathname + (view && domesticViews[view] ? '?view=' + encodeURIComponent(view) : '')
}

export const workspaceTitle = (title: string, href: string): string => {
  const safe = safeWorkspaceHref(href)
  const view = safe ? new URL(safe, 'https://erp-workspace.invalid').searchParams.get('view') : null
  const suffix = safe?.startsWith('/logistics/china') && view ? domesticViews[view] : null
  const base = (title || '工作页面').trim().slice(0, 52)
  return suffix ? base + ' · ' + suffix : base
}

export const storageKeyForUser = (userId: number): string => 'byl:workspace:v4:user:' + userId

export function restoreWorkspaceTabs(raw: string | null): WorkspaceTab[] {
  if (!raw) return []
  try {
    const parsed: unknown = JSON.parse(raw)
    if (!Array.isArray(parsed)) return []
    const seen = new Set<string>()
    const tabs: WorkspaceTab[] = []
    let pinnedCount = 0
    for (const item of parsed.slice(-WORKSPACE_TAB_LIMIT * 3)) {
      if (!item || typeof item !== 'object') continue
      const tab = item as Record<string, unknown>
      const href = typeof tab.href === 'string' ? safeWorkspaceHref(tab.href) : null
      const key = href && workspaceKey(href)
      if (!href || !key || seen.has(key)) continue
      const title = typeof tab.title === 'string' ? tab.title.trim().slice(0, 80) : ''
      const lastUsed = typeof tab.lastUsed === 'number' && Number.isFinite(tab.lastUsed) ? tab.lastUsed : 0
      const pinned = tab.pinned === true && pinnedCount < WORKSPACE_PIN_LIMIT
      if (pinned) pinnedCount++
      tabs.push({ key, href, title: title || '工作页面', lastUsed, ...(pinned ? { pinned: true, pinOrder: typeof tab.pinOrder === 'number' && Number.isSafeInteger(tab.pinOrder) && tab.pinOrder > 0 && tab.pinOrder <= 1_000_000_000 ? tab.pinOrder : pinnedCount } : {}) })
      seen.add(key)
    }
    return tabs.slice(-WORKSPACE_TAB_LIMIT)
  } catch { return [] }
}

export function visitWorkspaceTab(
  existing: WorkspaceTab[], href: string, title: string, at = Date.now(),
): { tabs: WorkspaceTab[]; evicted: WorkspaceTab | null } {
  const safe = safeWorkspaceHref(href)
  const key = safe && workspaceKey(safe)
  if (!safe || !key) return { tabs: existing, evicted: null }
  const index = existing.findIndex(item => item.key === key)
  if (index >= 0) {
    const next = existing.slice()
    next[index] = { ...next[index], key, href: safe, title: workspaceTitle(title, safe), lastUsed: at }
    return { tabs: next, evicted: null }
  }
  const next: WorkspaceTab[] = [...existing, { key, href: safe, title: workspaceTitle(title, safe), lastUsed: at }]
  if (next.length <= WORKSPACE_TAB_LIMIT) return { tabs: next, evicted: null }
  // Evict only a *background navigation bookmark*. No hidden page is mounted,
  // and no background form content is destroyed by this data-structure operation.
  const evictable = existing.filter(tab => !tab.pinned)
  if (!evictable.length) return { tabs: existing, evicted: null }
  const victim = evictable.reduce((oldest, tab) => tab.lastUsed < oldest.lastUsed ? tab : oldest, evictable[0])
  return { tabs: next.filter(tab => tab.key !== victim.key), evicted: victim }
}

export function closeWorkspaceTab(
  existing: WorkspaceTab[], closingKey: string, activeKey: string | null,
): { tabs: WorkspaceTab[]; nextHref: string | null } {
  // Pinned tabs are locked against accidental close; unpin first.
  if (existing.some(tab => tab.key === closingKey && tab.pinned)) return { tabs: existing, nextHref: null }
  const tabs = existing.filter(tab => tab.key !== closingKey)
  if (closingKey !== activeKey) return { tabs, nextHref: null }
  const next = tabs.reduce<WorkspaceTab | null>(
    (mostRecent, tab) => !mostRecent || tab.lastUsed > mostRecent.lastUsed ? tab : mostRecent, null,
  )
  return { tabs, nextHref: next?.href ?? '/dashboard' }
}

// Pin age is independent of display order and last access. Old V3 records
// without an age are migrated in their original pinned display order.
function pinChronology(tabs: WorkspaceTab[]) {
  return tabs.filter(tab=>tab.pinned).map((tab,index)=>({tab,rank:tab.pinOrder??index+1}))
    .sort((a,b)=>a.rank-b.rank).map(item=>item.tab)
}
export function toggleWorkspacePin(
  tabs: WorkspaceTab[], key: string,
): { tabs: WorkspaceTab[]; blocked: boolean; released?: WorkspaceTab } {
  const selected = tabs.find(tab => tab.key === key)
  if (!selected) return { tabs, blocked: true }
  const ordered = pinChronology(tabs)
  const released = !selected.pinned && ordered.length >= WORKSPACE_PIN_LIMIT ? ordered[0] : undefined
  const nextOrder = ordered.filter(tab=>tab.key!==key&&tab.key!==released?.key)
  if (!selected.pinned) nextOrder.push(selected)
  const ranks=new Map(nextOrder.map((tab,index)=>[tab.key,index+1]))
  // Remain in the same workspace: no eviction, navigation or data changes.
  return {
    tabs: pinnedFirst(tabs.map(tab=>({...tab,pinned:ranks.has(tab.key),pinOrder:ranks.get(tab.key)}))),
    blocked:false,released,
  }
}

/** Reorder inside the pinned or normal group, never changing pin state. */
export function moveWorkspaceTab(tabs:WorkspaceTab[],source:string,target:string):WorkspaceTab[]{
  const from=tabs.findIndex(tab=>tab.key===source)
  const to=tabs.findIndex(tab=>tab.key===target)
  if(from<0||to<0||from===to||!!tabs[from].pinned!==!!tabs[to].pinned)return tabs
  const next=tabs.slice()
  const [moved]=next.splice(from,1)
  next.splice(to,0,moved)
  return next
}

/** Persistent preferences contain navigation keys only, not filters or business data. */
export const pinnedFirst = (tabs: WorkspaceTab[]): WorkspaceTab[] =>
  [...tabs.filter(tab=>tab.pinned),...tabs.filter(tab=>!tab.pinned)]
export function durableWorkspaceValue(tabs:WorkspaceTab[],active:string|null,userId:number) {
  return {version:3,userId,tabs:pinnedFirst(tabs).map(tab=>({
    href:tab.key,lastUsed:Math.max(0,Math.trunc(tab.lastUsed)),pinned:tab.pinned===true,...(tab.pinned?{pinOrder:tab.pinOrder??1}:{}),
  })),active}
}
