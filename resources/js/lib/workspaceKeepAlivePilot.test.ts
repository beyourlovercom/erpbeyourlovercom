import { beforeEach, describe, expect, it } from 'vitest'
import type { Page } from '@inertiajs/core'
import { clearPilotPages, forgetPilotPage, getPilotPage, isPilotPage, pilotCachedKeys, rememberPilotPage } from './workspaceKeepAlivePilot'
const page = (url:string,userId=1,version='v1',enabled=true) => ({
  url,component:url.split('?')[0]==='/orders'?'Orders/Master':'Orders/Index',version,
  props:{workspaceKeepAlivePilot:enabled,auth:{user:{id:userId}},orders:{data:[{id:userId}]},errors:{}},
} as unknown as Page)
beforeEach(clearPilotPages)
describe('T0 isolated order page instance pilot',()=>{
  it('keeps customer and KOL instances separately despite a shared component',()=>{
    rememberPilotPage(page('/orders'))
    rememberPilotPage(page('/customers/orders?view=pending'))
    rememberPilotPage(page('/kol/orders'))
    expect(pilotCachedKeys.value).toEqual(['/orders','/customers/orders','/kol/orders'])
    expect(getPilotPage('/customers/orders?view=pending',1,'v1')?.component).toBe('Orders/Index')
    expect(getPilotPage('/customers/orders',1,'v1')).toBeNull()
    forgetPilotPage('/customers/orders')
    expect(pilotCachedKeys.value).toEqual(['/orders','/kol/orders'])
  })
  it('never captures nonpilot routes or mismatched identities',()=>{
    expect(isPilotPage(page('/orders/123'))).toBe(false)
    expect(isPilotPage(page('/orders',1,'v1',false))).toBe(false)
    rememberPilotPage(page('/orders'))
    expect(getPilotPage('/orders',2,'v1')).toBeNull()
    expect(getPilotPage('/orders',1,'v2')).toBeNull()
    rememberPilotPage(page('/kol/orders',2,'v1'))
    expect(pilotCachedKeys.value).toEqual(['/kol/orders'])
  })
})
