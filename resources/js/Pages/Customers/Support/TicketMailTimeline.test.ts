import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import TicketMailTimeline from './TicketMailTimeline.vue'

describe('Ticket mail timeline', () => {
    it('renders the authorized total and shows how many timeline entries are visible', () => {
        const wrapper = mount(TicketMailTimeline, { props: { timeline: {
            total: 51,
            entries: [{ id: '1', subject: '包裹未收到 <img src="invalid">', receivedAt: 1767225600, direction: 'received' }],
        } } })
        expect(wrapper.text()).toContain('关联邮件（51 封）')
        expect(wrapper.text()).toContain('显示最近 1 封')
        expect(wrapper.text()).toContain('包裹未收到 <img src="invalid">')
        expect(wrapper.find('img').exists()).toBe(false)
        expect(wrapper.find('time').attributes('datetime')).toBe('2026-01-01T00:00:00.000Z')
    })

    it('renders a true empty state without dummy entries', () => {
        const wrapper = mount(TicketMailTimeline, { props: { timeline: { total: 0, entries: [] } } })
        expect(wrapper.text()).toContain('暂无可查看的关联邮件')
        expect(wrapper.find('ol').exists()).toBe(false)
    })
})
