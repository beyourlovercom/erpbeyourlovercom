import { mount,flushPromises } from '@vue/test-utils'
import { afterEach, describe, expect, it, vi } from 'vitest'
import TicketOrderPicker from './TicketOrderPicker.vue'
afterEach(()=>vi.unstubAllGlobals())
describe('Ticket order picker',()=>{
 it('requires an explicit choice, supports literal partial search and clear',async()=>{
  const row={id:42,number:'WEB-42821',customer:'Fixture',date:'2026-12-25',status:'completed'}
  const fetcher=vi.fn().mockResolvedValue({ok:true,json:async()=>({orders:[row]})})
  vi.stubGlobal('fetch',fetcher)
  const w=mount(TicketOrderPicker,{props:{modelValue:''}})
  await w.get('input').setValue('42821')
  await w.get('button').trigger('click')
  await flushPromises()
  expect(fetcher).toHaveBeenCalledWith('/ticket-os/orders/search',expect.objectContaining({method:'POST',body:JSON.stringify({q:'42821',include_children:false})}))
  expect(w.emitted('update:modelValue')).toBeUndefined()
  await w.findAll('button').find(b=>b.text()==='选择')!.trigger('click')
  expect(w.emitted('update:modelValue')).toEqual([[42]])
  expect(w.text()).toContain('WEB-42821')
  await w.get('button').trigger('click')
  expect(w.emitted('update:modelValue')).toEqual([[42],['']])
  w.unmount()
 })
})
