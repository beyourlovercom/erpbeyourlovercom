import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import Index from './Index.vue'

vi.mock('@inertiajs/vue3', () => ({ Head:{template:'<span />'}, Link:{props:['href'],template:'<a :href="href"><slot /></a>'}, router:{put:vi.fn()} }))
vi.mock('../../Layouts/AuthenticatedLayout.vue', () => ({ default:{template:'<div><slot /></div>'} }))

describe('Settings changelog summary', () => {
  it('links the latest Markdown changelog without exposing an editor', () => {
    const release = { id: 20260907, version: '2026-09-07', title: 'ERP 开发记录', summary: null, released_on: '2026-09-07' }
    const wrapper = mount(Index, { props: { currentRelease: release, recentReleases: [release], health: {driver: 'mysql', measured_at: '2026-12-04T00:00:00Z', data_bytes: 420000000, index_bytes: 99000000, total_bytes: 519000000, table_count: 216, top_tables: [], daily_growth_bytes: null, last_maintenance: null, schedule_enabled: true, apply_enabled: false, mirror_configured: false, retention: {audit_records: 30}} } })

    expect(wrapper.text()).toContain('2026-09-07')
    expect(wrapper.find('#database-health').exists()).toBe(true)
    expect(wrapper.text()).toContain('519.0 MB')
    expect(wrapper.find('a[href="/settings/database-health"]').exists()).toBe(false)
    expect(wrapper.find('a[href="/settings/changelog"]').exists()).toBe(true)
    expect(wrapper.find('a[href="/settings/changelog?date=2026-09-07"]').exists()).toBe(true)
    expect(wrapper.find('a[href="/settings/fx"]').exists()).toBe(true)
    expect(wrapper.find('a[href="/settings/changelog/create"]').exists()).toBe(false)
  })
})
