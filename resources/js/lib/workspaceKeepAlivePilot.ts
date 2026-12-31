import type { Page } from '@inertiajs/core'
import { computed, defineComponent, inject, ref, watch, type InjectionKey, type Component } from 'vue'
import { safeWorkspaceHref, workspaceKey, workspaceSnapshotIdentity } from './workspaceTabs'

// T0/T1 isolated proof only. Never enabled by the production environment.
export const corePilotRoutes=['/orders','/customers/orders','/kol/orders']
export const pilotCatalogue:Record<string,{component:string;title:string}>={
  '/orders':{component:'Orders/Master',title:'订单总表'},
  '/customers/orders':{component:'Orders/Index',title:'客户订单'},
  '/kol/orders':{component:'Orders/Index',title:'网红履约订单'},
  "/dashboard":{component:"Dashboard/Index",title:"仪表盘"},
  "/orders/collaboration":{component:"Orders/Index",title:"合作订单"},
  "/orders/procurement":{component:"Orders/Index",title:"外采订单"},
  "/customers":{component:"Customers/Dashboard",title:"客户总览"},
  "/customers/library":{component:"Customers/Library/Index",title:"客户库"},
  "/customers/groups":{component:"Customers/Library/Index",title:"客户分组"},
  "/customers/companies":{component:"Customers/Companies/Index",title:"公司"},
  "/products/list":{component:"Products/Index",title:"产品列表"},
  "/products/skus":{component:"Products/Skus",title:"SKU 主档"},
  "/products/factory-parameters":{component:"Products/FactoryParameterTasks",title:"我的产品参数任务"},
  "/inventory":{component:"Inventory/Dashboard",title:"库存"},
  "/inventory/list":{component:"Inventory/WarehouseList",title:"仓库清单"},
  "/inventory/products":{component:"Inventory/Products",title:"产品库存"},
  "/inventory/overdue":{component:"Inventory/Overdue",title:"超期库存"},
  "/inventory/packaging":{component:"Inventory/Packaging/Index",title:"包装与测量"},
  "/accounting":{component:"Finance/ProfitDashboard",title:"算账总览"},
  "/purchase":{component:"Procurement/Orders/Index",title:"采购"},
  "/purchase/orders":{component:"Procurement/Orders/Index",title:"采购订单"},
  "/kol":{component:"Kol/Overview",title:"网红总览"},
  "/kol/library":{component:"Kol/Index",title:"红人库"},
  "/kol/collaborations":{component:"Kol/Collaborations",title:"合作记录"},
  "/kol/commissions":{component:"Kol/Commissions",title:"佣金与结算"},
  "/kol/payouts":{component:"Kol/Payouts",title:"结算工作流"},
  "/marketing":{component:"Marketing/Overview",title:"营销"},
  "/marketing/subscribers":{component:"Marketing/Subscribers/Index",title:"邮件订阅"},
  "/logistics/awaiting-tracking":{component:"Logistics/AwaitingTracking",title:"已发待单号"},
  "/logistics/exceptions":{component:"Logistics/Exceptions",title:"异常订单"},
  "/logistics/review":{component:"Logistics/Review",title:"复核单"},
  "/logistics/completed":{component:"Logistics/Completed",title:"已完成"},
  "/logistics/cancelled":{component:"Logistics/Cancelled",title:"已取消"},
  "/logistics/in-transit":{component:"Logistics/InTransit",title:"运输中"},
  "/sync":{component:"Sync/Index",title:"同步"},
  "/sync/kol":{component:"Sync/Kol",title:"网红同步"},
  "/sync/exports":{component:"Sync/Exports",title:"导出记录"},
  "/settings/changelog":{component:"Guides/Releases/Index",title:"版本记录"},
}
// Domestic workspaces have independent view keys; warehouse paths remain exact.
for(const view of ['review','stockout','pending','frozen','outsource','today-4px','today-weship','exceptions','today','all']){
  pilotCatalogue['/logistics/china?view='+view]={component:'Logistics/Domestic/Index',title:'国内发货'}
}
for(const warehouse of ['us-ny','us-moreplus','us-3sm','de-tianyun','ca','us-amz']){
  pilotCatalogue['/logistics/oversea/'+warehouse]={component:'Logistics/Oversea/Show',title:'海外仓发货'}
}
Object.assign(pilotCatalogue,{
  '/logistics/china':{component:'Logistics/Domestic/Index',title:'国内发货'},
  '/logistics/oversea':{component:'Logistics/Oversea/Show',title:'海外仓发货'},
  '/logistics/wait-stock':{component:'Logistics/FulfillmentAllocation',title:'待分仓'},
  '/purchase/external':{component:'Logistics/Domestic/Index',title:'外采单'},
  '/sync/warehouses':{component:'Sync/Warehouses',title:'同步仓库'},
  '/sync/orders':{component:'Sync/Orders',title:'同步订单'},
  '/marketing/emails':{component:'Marketing/EmailCenter/Index',title:'网站邮件设置'},
  '/orders/archive':{component:'Orders/Archive',title:'归档清单'},
  '/products':{component:'Products/Dashboard',title:'产品管理'},
  '/products/sku-aliases':{component:'Products/SkuAliases',title:'SKU 别名'},
  '/products/weight-evidence':{component:'Products/WeightEvidence',title:'产品参数中心'},
  '/products/parameter-center':{component:'Products/ParameterCenter',title:'产品参数中心'},
  '/accounting/order-costs':{component:'Finance/OrderAnalysis',title:'订单利润'},
  '/logistics/carriers':{component:'Logistics/Carriers/Index',title:'物流商'},
  '/logistics/rates':{component:'Logistics/RateCenter/Index',title:'物流报价'},
  '/logistics/tingon':{component:'Logistics/TingonFulfillment',title:'Tingon发货'},
  '/kol/affiliatewp':{component:'Kol/AffiliateWp/Index',title:'AffiliateWP'},
  '/marketing/traffic':{component:'Traffic/BossDashboard',title:'流量总览'},
  '/guides':{component:'Guides/Index',title:'全部教程'},
  '/guides/videos':{component:'Guides/Index',title:'视频教程'},
  '/guides/manuals':{component:'Guides/Index',title:'操作手册'},
  '/settings/users':{component:'Identity/Users/Index',title:'用户'},
})
export const pilotRoutes=Object.keys(pilotCatalogue)
export const pilotTitle=Object.fromEntries(Object.entries(pilotCatalogue).map(([route,v])=>[route,v.title]))
export const pilotContentKey: InjectionKey<boolean> = Symbol('workspace-pilot-content')
export type PilotShellMeta={title:string;breadcrumbs:(string|{label:string;href?:string})[]}
export const pilotShellMetaKey:InjectionKey<(meta:PilotShellMeta)=>void>=Symbol('workspace-pilot-shell-meta')
const BareLayout = defineComponent({
  inheritAttrs:false,
  props:{title:{type:String,required:true},breadcrumbs:{type:Array,required:true}},
  setup(props,{slots}){
    const update=inject(pilotShellMetaKey,null)
    watch(()=>[props.title,props.breadcrumbs],()=>update?.({title:props.title,breadcrumbs:props.breadcrumbs as PilotShellMeta['breadcrumbs']}),{immediate:true})
    return ()=>slots.default?.()
  }
})
export function pilotPageLayout(fallback: Component) { return inject(pilotContentKey, false) ? BareLayout : fallback }
export function isPilotPage(page: Page): boolean {
  const key=workspaceKey(page.url)
  return page.props.workspaceKeepAlivePilot===true && !!key &&
    (corePilotRoutes.includes(key)||page.props.workspaceKeepAliveExpanded===true) &&
    pilotCatalogue[key]?.component===page.component
}
// Authenticated forms/detail screens use the shared host, but are never cached.
const transientComponents=new Set([
  'Backup/Index',
  'Customers/Companies/Create',
  'Customers/Companies/Edit',
  'Customers/Companies/Show',
  'Customers/Import',
  'Customers/Library/Create',
  'Customers/Library/Edit',
  'Customers/Library/Show',
  'Customers/Support/Show',
  'Customers/Support/TicketForm',
  'Finance/OrderProfitShow',
  'Guides/Edit',
  'Guides/Releases/Edit',
  'Guides/Releases/Show',
  'Guides/Show',
  'Identity/Account/Mailboxes',
  'Identity/Account/Password',
  'Identity/Account/Profile',
  'Identity/RolesPermissions/Index',
  'Identity/Users/Create',
  'Identity/Users/Edit',
  'Inventory/Packaging/Form',
  'Inventory/Packaging/Show',
  'Inventory/Sync',
  'Inventory/WarehouseCreate',
  'Inventory/WarehouseShow',
  'Kol/AffiliateWp/BindingActivation',
  'Kol/AffiliateWp/Reconciliation',
  'Kol/AffiliateWp/TencentImport',
  'Kol/ApprovalCenter',
  'Kol/Content',
  'Kol/Create',
  'Kol/Edit',
  'Kol/ImportActivation',
  'Kol/ImportPreview',
  'Kol/OrderLinkPreview',
  'Kol/OwnerMapping',
  'Kol/PlaceholderPage',
  'Kol/Show',
  'Logistics/Carriers/Show',
  'Logistics/HistoricalImport',
  'Marketing/Planned',
  'Notifications/Index',
  'Notifications/Show',
  'Orders/Create',
  'Orders/KolLogistics',
  'Orders/Show',
  'Orders/Trash',
  'Procurement/Orders/Create',
  'Procurement/Orders/Show',
  'Products/Barcode69Import',
  'Products/Create',
  'Products/Edit',
  'Products/FactoryParameters',
  'Products/Import',
  'Products/MaterialNamesImport',
  'Products/MonthlyCostImport',
  'Products/Packaging',
  'Products/Show',
  'Settings/Fx',
  'Settings/Index',
  'Settings/Statuses',
  'Shell/ModuleOverview',
  'Shell/Placeholder',
  'Sync/RunShow',
  'Sync/WooCommerceInbound',
  'Sync/WpApi',
])
export function isPilotHostPage(page:Page):boolean {
  return isPilotPage(page)||(page.props.workspaceKeepAlivePilot===true&&page.props.workspaceKeepAliveExpanded===true&&
    !!(page.props.auth as {user?:{id?:number}})?.user?.id&&transientComponents.has(page.component))
}
export const PILOT_MAX_AGE_MS=60_000
export const PILOT_MAX_INSTANCES=8
export const PILOT_MAX_BYTES=16_000_000
type Lease={scope:string;issuedAt:number;full:boolean}
export function pilotLease(page:Page):Lease|null {
  const lease=page.props.workspaceKeepAliveLease as Lease|undefined
  return lease && typeof lease.scope==='string' && /^[a-f0-9]{64}$/.test(lease.scope) && Number.isFinite(lease.issuedAt) ? lease : null
}
type Snapshot = { href: string; key:string; component: string; props: Page['props']; userId: number; version: string | null; scope:string; issuedAt:number; capturedAt:number; bytes:number }
// Retain one component per workspace key, but admit several exact query
// snapshots independently. Expiring data never authorizes client replay.
const snapshots = new Map<string, Snapshot>()
const epoch = ref(0)
const componentKeys=()=>[...new Set([...snapshots.values()].map(s=>s.key))]
export const pilotCachedKeys = computed(() => { void epoch.value; return componentKeys() })
export const PILOT_MAX_VARIANTS=16
export const PILOT_MAX_VARIANTS_PER_COMPONENT=3
export const PILOT_OPERATIONAL_AGE_MS=30_000
export function pilotDataMaxAge(href:string){
  return /^\/(?:orders|customers\/orders|kol\/orders|logistics|inventory|sync)(?:\/|\?|$)/.test(href)
    ? PILOT_OPERATIONAL_AGE_MS : PILOT_MAX_AGE_MS
}
let serverOffset:number|null=null
let restoringKey:string|null=null
const activeWrites=new Set<object>()
const activeVisits=new Set<object>()
const activityEpoch=ref(0)
export const pilotBusy=()=>activeVisits.size>0||activeWrites.size>0
export const pilotNavigationBusy=computed(()=>{void activityEpoch.value;return pilotBusy()})
export function pilotVisitStarted(visit:object){activeVisits.add(visit);activityEpoch.value++}
export function pilotVisitFinished(visit:object){activeVisits.delete(visit);activityEpoch.value++}
export function pilotWriteStarted(request:object){activeWrites.add(request);activityEpoch.value++}
export function pilotWriteFinished(request:object,currentKey:string|null){
  activeWrites.delete(request)
  activityEpoch.value++
  for(const [href,snapshot] of snapshots){
    if(snapshot.key!==currentKey)snapshots.delete(href)
    else snapshot.capturedAt=Number.NEGATIVE_INFINITY
  }
  epoch.value++
}
export function markPilotRestore(key:string){restoringKey=key}
export function isPilotTarget(href:string,expanded=false){const key=workspaceKey(href);return !!key && (expanded?pilotRoutes:corePilotRoutes).includes(key)}
export function rememberPilotPage(page: Page,now=Date.now()) {
  if (!isPilotPage(page)) return
  const key = workspaceKey(page.url), href = safeWorkspaceHref(page.url), lease=pilotLease(page)
  const userId = (page.props.auth as {user?:{id?:number}})?.user?.id
  if (!key || !href || !userId || !lease) return
  const previous = snapshots.values().next().value as Snapshot|undefined
  if (previous && (previous.userId !== userId || previous.version !== page.version || previous.scope!==lease.scope)) clearPilotPages()
  if(restoringKey===key){restoringKey=null;return}
  const identity=workspaceSnapshotIdentity(href)!
  const existing=snapshots.get(identity)
  if(serverOffset===null)serverOffset=lease.issuedAt-now
  const capturedAt=lease.full ? Math.min(now,lease.issuedAt-serverOffset) : existing?.capturedAt??Number.NEGATIVE_INFINITY
  const age=existing?.issuedAt===lease.issuedAt?existing.capturedAt:capturedAt
  try {
    const encoded = JSON.stringify(page.props),bytes=new TextEncoder().encode(encoded).length
    if (bytes > 5_000_000) { forgetPilotPage(key); return }
    snapshots.delete(identity)
    snapshots.set(identity,{href,key,component:page.component,props:JSON.parse(encoded),userId,version:page.version,scope:lease.scope,issuedAt:lease.issuedAt,capturedAt:age,bytes})
    const variants=[...snapshots.values()].filter(s=>s.key===key)
    for(const s of variants.slice(0,Math.max(0,variants.length-PILOT_MAX_VARIANTS_PER_COMPONENT)))snapshots.delete(workspaceSnapshotIdentity(s.href)!)
    while(componentKeys().length>PILOT_MAX_INSTANCES){
      const oldest=snapshots.values().next().value
      if(!oldest)break
      forgetPilotPage(oldest.key)
    }
    while(snapshots.size>PILOT_MAX_VARIANTS||[...snapshots.values()].reduce((total,s)=>total+s.bytes,0)>PILOT_MAX_BYTES){
      const first=snapshots.keys().next().value
      if(!first||first===identity)break
      snapshots.delete(first)
    }
    epoch.value++
  } catch { forgetPilotPage(key) }
}
export function getPilotPage(href:string,userId:number,version:string|null,scope:string|null,now=Date.now()) {
  const safe=workspaceSnapshotIdentity(href),s=safe?snapshots.get(safe):undefined
  if(!s||!safe||!scope||s.userId!==userId||s.version!==version||s.scope!==scope||now-s.capturedAt>pilotDataMaxAge(safe)||pilotBusy()) return null
  snapshots.delete(safe);snapshots.set(safe,s)
  return s
}
export function forgetPilotPage(key:string) {
  let changed=false
  for(const [href,s] of snapshots)if(s.key===key){snapshots.delete(href);changed=true}
  if(changed)epoch.value++
}
export function clearPilotPages() { snapshots.clear(); restoringKey=null;serverOffset=null;epoch.value++ }
