import { mount } from '@vue/test-utils'
import { describe,expect,it } from 'vitest'
import TrackingTimeline from './TrackingTimeline.vue'

describe('Tracking timeline',()=>{
 it('shows independent packages and historical events without inventing unsupported facts',()=>{
  const base={updated_at:null,description:null,days:null,source:null,events:[]}
  const wrapper=mount(TrackingTimeline,{props:{parcels:[
   {...base,order_id:1,label:'A',tracking_number:'TEST001',status:'派送中',source:'速达华磊 API',updated_at:'2026-12-10 12:00:00',days:4,events:[{time:'2026-12-10 12:00:00',description:'Out for delivery',location:'Synthetic hub'}]},
   {...base,order_id:2,label:'B',tracking_number:'TEST002',status:'暂不支持'}
  ]}})
  expect(wrapper.text()).toContain('派送中')
  expect(wrapper.text()).toContain('暂不支持')
  expect(wrapper.text()).toContain('Out for delivery')
  expect(wrapper.findAll('details')).toHaveLength(1)
 })
 it('does not render a new section without tracking numbers',()=>{
  expect(mount(TrackingTimeline,{props:{parcels:[]}}).find('section').exists()).toBe(false)
 })
})
