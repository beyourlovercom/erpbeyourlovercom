import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, describe, expect, it, vi } from 'vitest'
import SupportTriage from './SupportTriage.vue'

vi.mock('@inertiajs/vue3', () => ({
    Head: { template: '<i />' },
    Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
    router: { reload: vi.fn(), visit: vi.fn() },
}))

const result = { id: 9, number: 'TKT-TEST', subject: 'Synthetic issue', mailCount: 26, status: 'open', url: '/ticket-os/9' }
const other = { id: 10, number: 'TKT-NEXT', subject: 'Another synthetic issue', url: '/ticket-os/10' }
const index = { data: [{ id: 'fixture', subject: 'Synthetic email', direction: 'received', receivedAt: 1767225600, associationStage: 'order_only' as const }], total: 1, prev_page_url: null, next_page_url: null }
const reply = (tickets: unknown[], revision: number) => ({ ok: true, json: async () => ({ tickets, revision }) })
const findButton = (w: ReturnType<typeof view>, label: string) => w.findAll('button').find(x => x.text().trim() === label)!
const view = (enabled: boolean, all = false) => mount(SupportTriage, { props: {
    messages: index, all, canSwitch: false, canLink: true, ticketLinksEnabled: enabled,
}, global: { stubs: {
    AuthenticatedLayout: { template: '<main><slot /></main>' },
    ExmailWorkspace: { props: ['activeId', 'rows'], emits: ['action', 'open'], template:
        '<section><button type="button" @click="$emit(\'open\', rows[0].id)">打开测试邮件</button><button type="button" @click="$emit(\'action\', { kind: \'ticket\', messageId: activeId })">打开工单关联</button><button type="button" @click="$emit(\'action\', { kind: \'order\', messageId: activeId })">打开订单关联</button><p>{{ rows[0].labels[0]?.text }}</p><nav><slot name="folder-links" /></nav><slot name="panels" /></section>' },
} } })

afterEach(() => vi.unstubAllGlobals())

describe('Support Mail manual ticket relationships', () => {
    it('puts all mail in the top folder links and marks the current view', () => {
        const w = view(true, true)
        const tab = w.get('nav a[href="/exmail/support-triage?view=all"]')
        expect(tab.text()).toBe('全部邮件')
        expect(tab.attributes('aria-current')).toBe('page')
        w.unmount()
    })

    it('reassigns with exactly one atomic replace rather than unlink then add', async () => {
        const fetch = vi.fn().mockResolvedValueOnce(reply([result], 5)).mockResolvedValueOnce(reply([{ ...other, orderNumber: '43503-VA617A' }], 5))
            .mockResolvedValueOnce(reply([other], 6))
        vi.stubGlobal('fetch', fetch)
        const w = view(true)
        expect(w.text()).toContain('已关联订单，待选工单')
        await findButton(w, '打开测试邮件').trigger('click')
        await findButton(w, '打开工单关联').trigger('click')
        await flushPromises()
        expect(w.text()).toContain('已关联 26 封邮件')
        expect(w.get('a[href="/ticket-os/9"]').text()).toBe('查看工单')
        await findButton(w, '改派工单').trigger('click')
        await w.get('input').setValue('435')
        await w.get('form').trigger('submit')
        await flushPromises()
        expect(w.text()).not.toContain('已关联 0 封邮件')
        expect(w.text()).toContain('订单 43503-VA617A')
        await findButton(w, '确认改派').trigger('click')
        await flushPromises()
        expect(fetch.mock.calls.map(([url, options]) => [url, JSON.parse(options.body)])).toEqual([
            ['/exmail/support-triage/fixture/tickets', { op: 'list', revision: 0 }],
            ['/exmail/support-triage/fixture/tickets', { op: 'search', revision: 5, query: '435' }],
            ['/exmail/support-triage/fixture/tickets', { op: 'replace', revision: 5, query: '43503-VA617A', ids: [10] }],
        ])
        expect(w.text()).toContain('已改派')
        w.unmount()
    })

    it('does not open the ticket dialog or show new badges when the feature is off', async () => {
        const fetch = vi.fn()
        vi.stubGlobal('fetch', fetch)
        const w = view(false)
        await findButton(w, '打开测试邮件').trigger('click')
        await findButton(w, '打开工单关联').trigger('click')
        expect(w.find('[role=dialog]').exists()).toBe(false)
        expect(w.text()).not.toContain('已关联订单，待选工单')
        expect(fetch).not.toHaveBeenCalled()
        w.unmount()
    })
})

describe('Support Mail linked orders', () => {
    it('keeps the association chooser open and only unlinks the confirmed current revision', async () => {
        const confirm = vi.fn().mockReturnValueOnce(false).mockReturnValueOnce(true)
        const fetch = vi.fn().mockResolvedValueOnce({
            ok: true, json: async () => ({ orders: [{ id: 43, number: 'ORDER-43', url: '/orders/43' }], revision: 8 }),
        }).mockResolvedValueOnce({
            ok: true, json: async () => ({ orders: [], revision: 9 }),
        })
        vi.stubGlobal('confirm', confirm)
        vi.stubGlobal('fetch', fetch)
        const w = view(true)
        await findButton(w, '打开测试邮件').trigger('click')
        await findButton(w, '打开订单关联').trigger('click')
        await flushPromises()
        expect(w.find('[role=dialog]').exists()).toBe(true)
        expect(findButton(w, '看订单')).toBeDefined()
        await findButton(w, '取消关联').trigger('click')
        expect(fetch).toHaveBeenCalledTimes(1)
        await findButton(w, '取消关联').trigger('click')
        await flushPromises()
        expect(fetch.mock.calls.map(([url, options]) => [url, JSON.parse(options.body)])).toEqual([
            ['/exmail/support-triage/fixture/orders', { op: 'list', revision: 0 }],
            ['/exmail/support-triage/fixture/orders', { op: 'remove', revision: 8, ids: [43] }],
        ])
        expect(w.text()).toContain('已撤回')
        expect(w.find('[role=dialog]').exists()).toBe(true)
        w.unmount()
    })
})
