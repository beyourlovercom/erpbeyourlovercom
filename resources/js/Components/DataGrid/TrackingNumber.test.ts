import { mount,flushPromises } from '@vue/test-utils'
import { describe,it,expect,vi,beforeEach } from 'vitest'
import TrackingNumber from './TrackingNumber.vue'
const {copy,feedback}=vi.hoisted(()=>({copy:vi.fn().mockResolvedValue(true),feedback:vi.fn()}))
vi.mock('@inertiajs/vue3',()=>({usePage:()=>({props:{trackingRules:[]}})}))
vi.mock('./readonlyCellClipboard',()=>({writeReadonlyCellText:copy}))
vi.mock('../../lib/globalFeedback',()=>({publishGlobalFeedback:feedback}))
describe('TrackingNumber',()=>{
 beforeEach(()=>{copy.mockClear();feedback.mockClear()})
 it('copies complete number with one click, leaves only query icon and does not navigate',async()=>{
  const number='9434650899561017298457'
  const w=mount(TrackingNumber,{props:{value:number,carrier:'USPS'}})
  expect(w.findAll('button')).toHaveLength(1)
  await w.get('button').trigger('click');await flushPromises()
  expect(copy).toHaveBeenCalledWith(number);expect(feedback).toHaveBeenCalledWith(expect.objectContaining({state:'SUCCESS',title:'已复制物流单号'}))
  expect(w.get('a').attributes('href')).toBe('https://tools.usps.com/go/TrackConfirmAction?tLabels='+number)
  expect(w.get('a').attributes('target')).toBe('_blank');expect(w.get('a').attributes('rel')).toBe('noopener noreferrer')
 })
 it('opens 17TRACK for the visible 4PX shortcut but copies the original value',async()=>{
  const number='WY3006 0179 0594'
  const w=mount(TrackingNumber,{props:{value:number,carrier:'4PX'}})
  expect(w.get('button').text()).toBe(number)
  expect(w.get('a').attributes('href')).toBe('https://t.17track.net/en#nums=WY300601790594')
  expect(w.get('a').attributes('title')).toBe('通用物流查询（17TRACK）')
  await w.get('button').trigger('click');await flushPromises()
  expect(copy).toHaveBeenCalledWith(number)
 })
 it('does not pretend a fallback is the official carrier page',()=>{const w=mount(TrackingNumber,{props:{value:'ABC123',carrier:'Unknown'}});expect(w.get('a').attributes('title')).toBe('通用物流查询（17TRACK）')})
 it('shows no control for blank value',()=>{const w=mount(TrackingNumber,{props:{value:''}});expect(w.text()).toBe('—');expect(w.find('a').exists()).toBe(false);expect(w.find('button').exists()).toBe(false)})
})
