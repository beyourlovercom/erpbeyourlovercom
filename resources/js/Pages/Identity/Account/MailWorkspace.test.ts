import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, describe, expect, it, vi } from 'vitest'
import MailWorkspace from './MailWorkspace.vue'

const transport = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }))
vi.mock('axios', () => ({ default: { ...transport, isAxiosError: (error: unknown) => Boolean((error as { response?: unknown })?.response) } }))
vi.mock('@inertiajs/vue3', () => ({
    Head: { template: '<i />' },
    Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
    usePage: () => ({ props: { auth: { user: { id: 123 } } } }),
}))

function deferred<T>() {
    let resolve!: (value: T) => void
    let reject!: (reason?: unknown) => void
    const promise = new Promise<T>((yes, no) => { resolve = yes; reject = no })
    return { promise, resolve, reject }
}
const base = '/account/mailboxes/fixture/workspace'
const rows = [
    { id: 'fixture-a', subject: 'Synthetic A', from: 'A@example.test', to: 'support@example.test', date_header: '2026-12-21T00:00:00Z', snippet: 'A', files: 0 },
    { id: 'fixture-b', subject: 'Synthetic B', from: 'B@example.test', to: 'support@example.test', date_header: '2026-12-21T00:00:00Z', snippet: 'B', files: 0 },
]
const body = (text: string) => ({ data: { text, message_id: 'opaque', attachments: [], linked_orders: [] } })
const view = () => mount(MailWorkspace, { props: {
    account: { id: 'fixture', address: 'support@example.test', send: false, manage: false, sync_days: 30, enabled: true, support_readonly: true },
    canOrders: true,
}, global: { stubs: {
    AuthenticatedLayout: { template: '<main><slot /></main>' },
    MailOrderQuickView: true,
} } })
const rowButton = (w: ReturnType<typeof view>, name: string) => w.findAll('.exmail-mailtap').find(btn => btn.text().includes(name))!
let current: ReturnType<typeof view> | undefined
afterEach(() => {
    current?.unmount()
    current = undefined
    transport.get.mockReset()
    transport.post.mockReset()
})

describe('Mail Workspace performance and access scope', () => {
    it('renders selected metadata before detail, cancels prior reads and uses the combined order response', async () => {
        const a = deferred<ReturnType<typeof body>>(), b = deferred<ReturnType<typeof body>>()
        let signalA: AbortSignal | undefined
        transport.get.mockImplementation((url: string, options?: { signal?: AbortSignal }) => {
            if (url === base + '/folders/inbox') return Promise.resolve({ data: { items: rows } })
            if (url.endsWith('fixture-a')) { signalA = options?.signal; return a.promise }
            if (url.endsWith('fixture-b')) return b.promise
            throw Error('unexpected synthetic route')
        })
        const w = current = view()
        await flushPromises()
        await rowButton(w, 'Synthetic A').trigger('click')
        await flushPromises()
        expect(w.get('.exmail-readtitle h2').text()).toBe('Synthetic A')
        expect(w.get('.exmail-readscroll').text()).toContain('正在读取邮件')
        await rowButton(w, 'Synthetic B').trigger('click')
        await flushPromises()
        expect(signalA?.aborted).toBe(true)
        expect(w.get('.exmail-readtitle h2').text()).toBe('Synthetic B')
        b.resolve(body('Body B'))
        await flushPromises()
        expect(w.get('.exmail-body').text()).toBe('Body B')
        a.resolve(body('Late Body A'))
        await flushPromises()
        expect(w.get('.exmail-body').text()).toBe('Body B')
        expect(transport.post).not.toHaveBeenCalled()
    })

    it('shows a previously authorized body immediately but revalidates, then purges on denial', async () => {
        const fresh = deferred<ReturnType<typeof body>>()
        let reads = 0
        transport.get.mockImplementation((url: string) => {
            if (url === base + '/folders/inbox') return Promise.resolve({ data: { items: rows } })
            if (url.endsWith('fixture-b')) return ++reads === 1 ? Promise.resolve(body('Previously authorized body')) : fresh.promise
            throw Error('unexpected synthetic route')
        })
        const w = current = view()
        await flushPromises()
        await rowButton(w, 'Synthetic B').trigger('click')
        await flushPromises()
        expect(w.get('.exmail-body').text()).toBe('Previously authorized body')
        await rowButton(w, 'Synthetic B').trigger('click')
        await flushPromises()
        expect(reads).toBe(2)
        expect(w.get('.exmail-body').text()).toBe('Previously authorized body')
        fresh.reject({ response: { status: 403 } })
        await flushPromises()
        expect(w.find('.exmail-body').exists()).toBe(false)
        expect(w.text()).not.toContain('Previously authorized body')
        expect(w.text()).toContain('邮箱访问权限已变更')
        expect(w.findAll('.exmail-mailtap')).toHaveLength(0)
    })

    it('keeps authorized original-format HTML available on cache hit, but hides attachment actions until fresh validation', async () => {
        const html = { data: {
            text: '', body_html: '<table><tr><td>Synthetic original</td></tr></table>', message_id: 'opaque',
            attachments: [{ part: 1, name: 'fixture.pdf' }], linked_orders: [],
        } }
        const fresh = deferred<typeof html>()
        let reads = 0
        transport.get.mockImplementation((url: string) => {
            if (url === base + '/folders/inbox') return Promise.resolve({ data: { items: rows } })
            if (url.endsWith('fixture-b')) return ++reads === 1 ? Promise.resolve(html) : fresh.promise
            throw Error('unexpected synthetic route')
        })
        const w = current = view()
        await flushPromises()
        await rowButton(w, 'Synthetic B').trigger('click')
        await flushPromises()
        expect(w.get('iframe').attributes('srcdoc')).toContain('Synthetic original')
        expect(w.get('iframe').attributes('sandbox')).toBe('')
        expect(w.find('a[download]').exists()).toBe(true)
        await rowButton(w, 'Synthetic B').trigger('click')
        await flushPromises()
        expect(reads).toBe(2)
        expect(w.get('iframe').attributes('srcdoc')).toContain('Synthetic original')
        expect(w.find('a[download]').exists()).toBe(false)
        fresh.reject({ response: { status: 403 } })
        await flushPromises()
        expect(w.find('iframe').exists()).toBe(false)
        expect(w.find('a[download]').exists()).toBe(false)
        expect(w.text()).toContain('邮箱访问权限已变更')
    })
})
