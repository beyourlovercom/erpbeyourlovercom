import { safeWorkspaceHref, workspaceKey, workspaceSnapshotIdentity } from './workspaceTabs'

/**
 * D5 restores *view state*, not confidential form content.
 *
 * Filters, sorting and page number are already encoded by existing ERP
 * server-side grid navigation URLs; keep those URLs unchanged in each tab.
 * This stores a small, transient visual scroll snapshot per user/route.
 * No external persistence and no additional AG Grid component instances.
 */
export const WORKSPACE_VIEW_LIMIT = 30
export const WORKSPACE_VIEW_MAX_AGE_MS = 30 * 60 * 1000
export const workspaceViewStorageKey = (userId: number): string => 'byl:workspace:v4:view:' + userId

const SCROLL_SELECTORS = [
  '.shell-content',
  '.oms-grid .ag-body-horizontal-scroll-viewport',
  '.oms-grid .ag-center-cols-viewport',
  '.oms-grid .ag-body-viewport',
  '.table-wrap.orders',
] as const

type Position = { left: number; top: number }
export type WorkspaceViewSnapshot = {
  key: string
  href: string
  userId: number
  capturedAt: number
  windowX: number
  windowY: number
  scrolls: Record<string, Position>
}

const bounded = (value: number): number =>
  Number.isFinite(value) ? Math.max(0, Math.min(2_000_000, Math.round(value))) : 0

export class WorkspaceViewState {
  private snapshots = new Map<string, WorkspaceViewSnapshot>()

  get size(): number { return this.snapshots.size }

  capture(href: string, userId: number, doc: Document, win: Window, at = Date.now()): boolean {
    const safe = safeWorkspaceHref(href)
    const key = safe && workspaceKey(safe)
    if (!safe || !key || !Number.isSafeInteger(userId) || userId < 1) return false

    const scrolls: Record<string, Position> = {}
    for (const selector of SCROLL_SELECTORS) {
      const element = doc.querySelector<HTMLElement>(selector)
      if (!element) continue
      scrolls[selector] = { left: bounded(element.scrollLeft), top: bounded(element.scrollTop) }
    }
    const value: WorkspaceViewSnapshot = {
      key, href: safe, userId, capturedAt: at,
      windowX: bounded(win.scrollX), windowY: bounded(win.scrollY),
      scrolls,
    }
    const identity=workspaceSnapshotIdentity(safe)!
    this.snapshots.delete(identity)
    this.snapshots.set(identity, value)
    while (this.snapshots.size > WORKSPACE_VIEW_LIMIT) {
      const first = this.snapshots.keys().next().value
      if (first) this.snapshots.delete(first)
      else break
    }
    return true
  }

  snapshot(href: string, userId: number, now = Date.now()): WorkspaceViewSnapshot | null {
    const identity = workspaceSnapshotIdentity(href)
    const value = identity ? this.snapshots.get(identity) : undefined
    if (!identity || !value) return null
    if (value.userId !== userId || workspaceSnapshotIdentity(value.href) !== identity ||
        now - value.capturedAt > WORKSPACE_VIEW_MAX_AGE_MS) {
      this.snapshots.delete(identity)
      return null
    }
    return value
  }

  /**
   * Called only after Inertia finished navigation and a page mounted.
   * Reapply both axes to grid scrollports without changing AG Grid filters,
   * selections, permissions or backend order state.
   */
  restore(href: string, userId: number, doc: Document, win: Window, now = Date.now()): boolean {
    const value = this.snapshot(href, userId, now)
    if (!value) return false
    for (const [selector, position] of Object.entries(value.scrolls)) {
      const element = doc.querySelector<HTMLElement>(selector)
      if (!element) continue
      element.scrollLeft = position.left
      element.scrollTop = position.top
    }
    win.scrollTo(value.windowX, value.windowY)
    return true
  }

  evict(key: string): void {
    for(const [href,value] of this.snapshots)if(value.key===key)this.snapshots.delete(href)
  }

  // Scroll positions only, at most 30 entries. No form fields, selected
  // orders, row data or authentication tokens are stored. Best-effort per-tab.
  save(userId: number, storage: Storage): void {
    const values = [...this.snapshots.values()].filter(value => value.userId === userId)
    try { storage.setItem(workspaceViewStorageKey(userId), JSON.stringify(values)) }
    catch { /* private browsing/storage quota: memory-only restore */ }
  }

  hydrate(userId: number, storage: Storage, now = Date.now()): void {
    let raw: string | null
    try { raw = storage.getItem(workspaceViewStorageKey(userId)) }
    catch { return }
    if (!raw || raw.length > 150_000) return
    let values: unknown
    try { values = JSON.parse(raw) }
    catch { return }
    if (!Array.isArray(values)) return
    for (const record of values.slice(-WORKSPACE_VIEW_LIMIT)) {
      if (!record || typeof record !== 'object') continue
      const item = record as Partial<WorkspaceViewSnapshot>
      if (item.userId !== userId || typeof item.href !== 'string' ||
          typeof item.capturedAt !== 'number' ||
          now - item.capturedAt > WORKSPACE_VIEW_MAX_AGE_MS ||
          item.capturedAt > now + 5_000) continue
      const safe = safeWorkspaceHref(item.href)
      const key = safe && workspaceKey(safe)
      if (!safe || key !== item.key || !item.scrolls || typeof item.scrolls !== 'object') continue
      const scrolls: Record<string, Position> = {}
      for (const selector of SCROLL_SELECTORS) {
        const p = item.scrolls[selector]
        if (!p || typeof p !== 'object') continue
        scrolls[selector] = { left: bounded(p.left), top: bounded(p.top) }
      }
      const identity=workspaceSnapshotIdentity(safe)!
      this.snapshots.delete(identity)
      this.snapshots.set(identity, {
        key, href: safe, userId, capturedAt: item.capturedAt,
        windowX: bounded(item.windowX ?? 0), windowY: bounded(item.windowY ?? 0),
        scrolls,
      })
    }
  }

  clear(): void { this.snapshots.clear() }
}

export const workspaceViewState = new WorkspaceViewState()
