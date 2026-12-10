import { beforeEach, describe, expect, it } from 'vitest'
import type { Page } from '@inertiajs/core'
import { clearPilotPages, forgetPilotPage, getPilotPage, isPilotPage, markPilotRestore, PILOT_MAX_AGE_MS, PILOT_MAX_INSTANCES, pilotCatalogue, pilotVisitStarted, pilotVisitFinished, pilotNavigationBusy, pilotWriteStarted, pilotWriteFinished, pilotCachedKeys, rememberPilotPage } from './workspaceKeepAlivePilot'
const page = (url:string,userId=1,version='v1',enabled=true) => ({
  url,component:url.split('?')[0]==='/orders'?'Orders/Master':'Orders/Index',version,
  props:{workspaceKeepAlivePilot:enabled,workspaceKeepAliveLease:{scope:'a'.repeat(64),issuedAt:Date.now(),full:true},auth:{user:{id:userId}},orders:{data:[{id:userId}]},errors:{}},
} as unknown as Page)
beforeEach(clearPilotPages)
describe('T0 isolated order page instance pilot',()=>{
  it('keeps customer and KOL instances separately despite a shared component',()=>{
    rememberPilotPage(page('/orders'))
    rememberPilotPage(page('/customers/orders?view=pending'))
    rememberPilotPage(page('/kol/orders'))
    expect(pilotCachedKeys.value).toEqual(['/orders','/customers/orders','/kol/orders'])
    expect(getPilotPage('/customers/orders?view=pending',1,'v1','a'.repeat(64))?.component).toBe('Orders/Index')
    expect(getPilotPage('/customers/orders',1,'v1','a'.repeat(64))).toBeNull()
    forgetPilotPage('/customers/orders')
    expect(pilotCachedKeys.value).toEqual(['/orders','/kol/orders'])
  })
  it('does not renew a server lease during cached visits and rejects changed scope',()=>{
    const p=page('/orders'),now=Date.now()
    rememberPilotPage(p,now)
    markPilotRestore('/orders')
    rememberPilotPage(p,now+PILOT_MAX_AGE_MS)
    expect(getPilotPage('/orders',1,'v1','a'.repeat(64),now+PILOT_MAX_AGE_MS+10)).toBeNull()
    expect(getPilotPage('/orders',1,'v1','b'.repeat(64),now)).toBeNull()
  })
  it('blocks concurrent network visits and invalidates stale pages on writes',()=>{
    rememberPilotPage(page('/orders'));rememberPilotPage(page('/customers/orders'))
    const req={}
    pilotVisitStarted(req)
    expect(getPilotPage('/orders',1,'v1','a'.repeat(64))).toBeNull()
    pilotVisitFinished(req)
    expect(getPilotPage('/orders',1,'v1','a'.repeat(64))).not.toBeNull()
    pilotWriteStarted(req)
    expect(getPilotPage('/customers/orders',1,'v1','a'.repeat(64))).toBeNull()
    pilotWriteFinished(req,'/orders')
    expect(pilotCachedKeys.value).toEqual(['/orders'])
    expect(getPilotPage('/orders',1,'v1','a'.repeat(64))).toBeNull()
  })
  it('evicts least recently used pages and never exceeds the instance budget',()=>{
    const routes=Object.keys(pilotCatalogue).slice(0,PILOT_MAX_INSTANCES+1)
    const admitted=(route:string)=>{
      const p=page(route)
      p.component=pilotCatalogue[route].component
      p.props.workspaceKeepAliveExpanded=true
      return p
    }
    for(const route of routes.slice(0,PILOT_MAX_INSTANCES))rememberPilotPage(admitted(route))
    expect(pilotCachedKeys.value).toHaveLength(PILOT_MAX_INSTANCES)
    expect(getPilotPage(routes[0],1,'v1','a'.repeat(64))).not.toBeNull()
    rememberPilotPage(admitted(routes[PILOT_MAX_INSTANCES]))
    expect(pilotCachedKeys.value).toHaveLength(PILOT_MAX_INSTANCES)
    expect(pilotCachedKeys.value).toContain(routes[0])
    expect(pilotCachedKeys.value).not.toContain(routes[1])
    clearPilotPages()
    expect(pilotCachedKeys.value).toEqual([])
  })
  it('never captures nonpilot routes or mismatched identities',()=>{
    expect(isPilotPage(page('/orders/123'))).toBe(false)
    expect(isPilotPage(page('/orders',1,'v1',false))).toBe(false)
    rememberPilotPage(page('/orders'))
    expect(getPilotPage('/orders',2,'v1','a'.repeat(64))).toBeNull()
    expect(getPilotPage('/orders',1,'v2','a'.repeat(64))).toBeNull()
    rememberPilotPage(page('/kol/orders',2,'v1'))
    expect(pilotCachedKeys.value).toEqual(['/kol/orders'])
  })
})

describe('V2 exact URL data leases and retained components',()=>{
  it('keeps bounded independent query variants with one retained component',()=>{
    const now=Date.now()
    const make=(view:string)=>{
      const p=page('/logistics/oversea/us-ny?view='+view)
      p.component='Logistics/Oversea/Show';p.props.workspaceKeepAliveExpanded=true
      p.props.workspaceKeepAliveLease={scope:'a'.repeat(64),issuedAt:now,full:true}
      return p
    }
    for(const view of ['review','pending','shipped','all'])rememberPilotPage(make(view),now)
    expect(pilotCachedKeys.value).toEqual(['/logistics/oversea/us-ny'])
    expect(getPilotPage('/logistics/oversea/us-ny?view=review',1,'v1','a'.repeat(64),now)).toBeNull()
    expect(getPilotPage('/logistics/oversea/us-ny?view=pending',1,'v1','a'.repeat(64),now)).not.toBeNull()
    expect(getPilotPage('/logistics/oversea/us-ny?view=pending&search=x',1,'v1','a'.repeat(64),now)).toBeNull()
    expect(getPilotPage('/logistics/oversea/us-ny?view=pending',1,'v1','a'.repeat(64),now+30001)).toBeNull()
    expect(pilotCachedKeys.value).toEqual(['/logistics/oversea/us-ny'])
    pilotWriteFinished({},'/logistics/oversea/us-ny')
    expect(getPilotPage('/logistics/oversea/us-ny?view=all',1,'v1','a'.repeat(64),now)).toBeNull()
  })
  it('never promotes an uncached partial response into a reusable full snapshot',()=>{
    const p=page('/orders?view=pending')
    p.props.workspaceKeepAliveLease={scope:'a'.repeat(64),issuedAt:Date.now(),full:false}
    rememberPilotPage(p)
    expect(getPilotPage(p.url,1,'v1','a'.repeat(64))).toBeNull()
  })
  it('restarts its clock and rejects previous query variants on permission change',()=>{
    const now=Date.now(),p=page('/orders?view=a')
    rememberPilotPage(p,now)
    const next=page('/orders?view=b')
    next.props.workspaceKeepAliveLease={scope:'b'.repeat(64),issuedAt:now+1000,full:true}
    rememberPilotPage(next,now+1000)
    expect(getPilotPage(p.url,1,'v1','a'.repeat(64),now+1000)).toBeNull()
    expect(getPilotPage(next.url,1,'v1','b'.repeat(64),now+1000)).not.toBeNull()
  })
})

it('matches server-canonical scalar order but never different query values or duplicate ordering',()=>{
  const now=Date.now(),p=page('/logistics/china?global_grid=1&view=review')
  p.component='Logistics/Domestic/Index';p.props.workspaceKeepAliveExpanded=true
  p.props.workspaceKeepAliveLease={scope:'a'.repeat(64),issuedAt:now,full:true}
  rememberPilotPage(p,now)
  expect(getPilotPage('/logistics/china?view=review&global_grid=1',1,'v1','a'.repeat(64),now)?.href).toBe(p.url)
  expect(getPilotPage('/logistics/china?view=review&global_grid=0',1,'v1','a'.repeat(64),now)).toBeNull()
  const q=page('/orders?view=a&view=b')
  rememberPilotPage(q,now)
  expect(getPilotPage('/orders?view=b&view=a',1,'v1','a'.repeat(64),now)).toBeNull()
})

it('reports pending authoritative visits and writes without relaxing navigation protection',()=>{
  const visit={},write={}
  expect(pilotNavigationBusy.value).toBe(false)
  pilotVisitStarted(visit);pilotWriteStarted(write)
  expect(pilotNavigationBusy.value).toBe(true)
  pilotVisitFinished(visit)
  expect(pilotNavigationBusy.value).toBe(true)
  pilotWriteFinished(write,null)
  expect(pilotNavigationBusy.value).toBe(false)
})
