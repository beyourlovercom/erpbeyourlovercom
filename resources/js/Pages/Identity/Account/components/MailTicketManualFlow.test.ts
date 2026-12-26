import { mount, flushPromises } from '@vue/test-utils'
import { afterEach,describe,expect,it,vi } from 'vitest'
import MailTicketManualFlow from './MailTicketManualFlow.vue'
vi.mock('@inertiajs/vue3',()=>({Link:{template:'<a><slot/></a>'}}))
const mid='a'.repeat(32)
const one={id:12,number:'WEB-42821',status:'completed',openTickets:0}
const snapshot=(orders:typeof one[])=>({revision:3,tickets:[],manualLinksEnabled:true,manualCreateEnabled:true,boundOrders:orders})
afterEach(()=>vi.unstubAllGlobals())
describe('Mail ticket order choices',()=>{
 it('preselects one existing exact link without sending or creating anything',async()=>{
  const request=vi.fn()
  vi.stubGlobal('fetch',request)
  const w=mount(MailTicketManualFlow,{props:{messageId:mid,subject:'Renamed mail',initialSnapshot:snapshot([one])}})
  expect(w.text()).toContain('已选择 ✓')
  expect(w.text()).toContain('WEB-42821')
  expect(request).not.toHaveBeenCalled()
  w.unmount()
 })
 it('does not select an ambiguous order; unbound must be explicit',async()=>{
  const w=mount(MailTicketManualFlow,{props:{messageId:mid,subject:'Unknown',initialSnapshot:snapshot([one,{...one,id:13,number:'OTHER-13'}])}})
  expect(w.text()).not.toContain('已选择 ✓')
  expect(w.find('input[type=checkbox]').exists()).toBe(false)
  await w.get('#manual-ticket-issue').setValue('other')
  expect(w.findAll('button').find(b=>b.text()==='确认新建并关联')!.attributes('disabled')).toBeDefined()
  w.unmount()
  const request=vi.fn().mockResolvedValue({ok:true,json:async()=>({revision:4,tickets:[{id:55,number:'#101'}],manualLinksEnabled:true,manualCreateEnabled:true})})
  vi.stubGlobal('fetch',request)
  const u=mount(MailTicketManualFlow,{props:{messageId:mid,subject:'Unknown',initialSnapshot:snapshot([])}})
  await u.get('#manual-ticket-issue').setValue('other')
  await u.get('input[type=checkbox]').setValue(true)
  await u.findAll('button').find(b=>b.text()==='确认新建并关联')!.trigger('click')
  await flushPromises()
  expect(JSON.parse(request.mock.calls[0][1].body)).toMatchObject({op:'create_ticket',without_order:true,revision:3})
  u.unmount()
 })
})
