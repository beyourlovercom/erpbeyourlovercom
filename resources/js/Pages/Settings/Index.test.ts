import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import Index from './Index.vue'
import Database from './Database.vue'

vi.mock('@inertiajs/vue3', async () => {
  const { reactive } = await import('vue')
  return { Head:{template:'<span />'}, Link:{props:['href'],template:'<a :href="href"><slot /></a>'}, useForm:(initial:object)=>reactive({...initial, errors:{}, processing:false, recentlySuccessful:false, put:vi.fn()}) }
})
vi.mock('../../Layouts/AuthenticatedLayout.vue', () => ({ default:{template:'<div><slot /></div>'} }))

describe('Basic settings and independent database management', () => {
  it('keeps only the database link, all prior links, and a single release list', async () => {
    const release = { id: 20260907, version: '2026-09-07', title: 'ERP 开发记录', summary: null, released_on: '2026-09-07' }
    const wrapper = mount(Index, { props: { currentRelease: release, recentReleases: [release] } })
    expect(wrapper.text()).toContain('2026-09-07')
    expect(wrapper.find('#database-health').exists()).toBe(false)
    expect(wrapper.findAll('a[href="/settings/database/"]')).toHaveLength(1)
    expect(wrapper.findAll('a[href="/setting/api"]')).toHaveLength(1)
    expect(wrapper.get('a[href="/settings/database/"]').element.nextElementSibling?.getAttribute('href')).toBe('/setting/api')
    for (const path of ['users','roles-permissions','fx','warehouses','statuses','backup','changelog']) expect(wrapper.find('a[href="/settings/'+path+'"]').exists()).toBe(true)
    expect(wrapper.find('a[href="/settings/changelog?date=2026-09-07"]').exists()).toBe(true)
    expect(wrapper.find('a[href="/settings/changelog/create"]').exists()).toBe(false)
    await wrapper.get('input#order-prefix').setValue('007')
    expect(wrapper.get('output').text()).toBe('007-0901-c3721')
    expect(wrapper.get('button[form="order-identity-form"]').text()).toContain('保存设置')
  })
  it('shows real metrics and a return link only on the database detail page', () => {
    const wrapper = mount(Database, { props: { health: {driver:'mysql', measured_at:'2026-12-05T00:00:00Z', data_bytes:420000000, index_bytes:99000000, total_bytes:519000000, table_count:217, top_tables:[], daily_growth_bytes:null, last_maintenance:null, schedule_enabled:true, apply_enabled:false, mirror_configured:false, retention:{audit_records:30}} } })
    expect(wrapper.text()).toContain('519.0 MB')
    expect(wrapper.text()).toContain('未启用（只读预览）')
    expect(wrapper.find('a[href="/settings"]').exists()).toBe(true)
  })
})
