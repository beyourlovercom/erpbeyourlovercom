import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import Filter from './OmsServerFloatingFilter.vue'
import OnlyFilter from './OmsServerOnlyFilter.vue'

describe('server column filters', () => {
  it('uses the parent filter only as a no-op, never hiding a loaded row', () => {
    const wrapper = mount(OnlyFilter)
    const vm = wrapper.vm as unknown as {isFilterActive:()=>boolean;doesFilterPass:()=>boolean;getModel:()=>unknown}
    expect(vm.isFilterActive()).toBe(false)
    expect(vm.doesFilterPass()).toBe(true)
    expect(vm.getModel()).toBeNull()
  })
  it('emits ordinary server search and no native compound UI on unadapted pages', async () => {
    const send = vi.fn()
    const wrapper = mount(Filter, {props:{params:{onServerFilter:send}}})
    await wrapper.find('input').setValue('4PX')
    await wrapper.find('input').trigger('keydown.enter')
    expect(send).toHaveBeenCalledWith('4PX')
    expect(wrapper.find('.oms-advanced-trigger').exists()).toBe(false)
    wrapper.unmount()
  })
  it('sends two conditions once, restores their label and clears the server query', async () => {
    const send = vi.fn()
    const wrapper = mount(Filter, {attachTo:document.body,props:{params:{compoundEnabled:true,filterValue:'速',onServerFilter:send}}})
    try {
      await wrapper.find('.oms-advanced-trigger').trigger('click')
      const input = document.body.querySelector<HTMLInputElement>('[aria-label="第二条件"]')!
      input.value = '4'; input.dispatchEvent(new Event('input',{bubbles:true}))
      document.body.querySelector('form.oms-advanced-popup')!.dispatchEvent(new Event('submit',{bubbles:true,cancelable:true}))
      const encoded = '@grid:'+JSON.stringify({op:'or',terms:['速','4']})
      expect(send).toHaveBeenCalledWith(encoded)
      await wrapper.setProps({params:{compoundEnabled:true,filterValue:encoded,onServerFilter:send}})
      expect(wrapper.find('input').attributes('readonly')).toBeDefined()
      expect(wrapper.find('.oms-advanced-trigger').text()).toBe('OR')
      await wrapper.find('button[aria-label^="清空"]').trigger('click')
      expect(send).toHaveBeenLastCalledWith('')
    } finally { wrapper.unmount() }
  })
})
