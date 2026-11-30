import type { Page } from '@inertiajs/core'
import { computed, defineComponent, inject, ref, type InjectionKey, type Component } from 'vue'
import { safeWorkspaceHref, workspaceKey } from './workspaceTabs'

// T0/T1 isolated proof only. Never enabled by the production environment.
export const pilotRoutes = ['/orders', '/customers/orders', '/kol/orders'] as const
export const pilotTitle: Record<string, string> = {
  '/orders': '订单总表', '/customers/orders': '客户订单', '/kol/orders': '网红履约订单',
}
export const pilotContentKey: InjectionKey<boolean> = Symbol('workspace-pilot-content')
const BareLayout = defineComponent({ inheritAttrs: false, setup: (_, {slots}) => () => slots.default?.() })
export function pilotPageLayout(fallback: Component) { return inject(pilotContentKey, false) ? BareLayout : fallback }
export function isPilotPage(page: Page): boolean {
  const key=workspaceKey(page.url)
  return page.props.workspaceKeepAlivePilot === true &&
    (key === '/orders' ? page.component === 'Orders/Master' :
      (key === '/customers/orders' || key === '/kol/orders') && page.component === 'Orders/Index')
}
type Snapshot = { href: string; component: string; props: Page['props']; userId: number; version: string | null }
const snapshots = new Map<string, Snapshot>()
const epoch = ref(0)
export const pilotCachedKeys = computed(() => { void epoch.value; return [...snapshots.keys()] })
export function rememberPilotPage(page: Page) {
  if (!isPilotPage(page)) return
  const key = workspaceKey(page.url), href = safeWorkspaceHref(page.url)
  const userId = (page.props.auth as {user?:{id?:number}})?.user?.id
  if (!key || !href || !userId) return
  const previous = snapshots.values().next().value as Snapshot|undefined
  if (previous && (previous.userId !== userId || previous.version !== page.version)) clearPilotPages()
  try {
    const encoded = JSON.stringify(page.props)
    if (new TextEncoder().encode(encoded).length > 5_000_000) { forgetPilotPage(key); return }
    snapshots.set(key,{href,component:page.component,props:JSON.parse(encoded),userId,version:page.version})
    epoch.value++
  } catch { forgetPilotPage(key) }
}
export function getPilotPage(href:string,userId:number,version:string|null) {
  const key=workspaceKey(href), s=key?snapshots.get(key):undefined
  return s && s.href===href && s.userId===userId && s.version===version ? s : null
}
export function forgetPilotPage(key:string) { if(snapshots.delete(key)) epoch.value++ }
export function clearPilotPages() { snapshots.clear(); epoch.value++ }
