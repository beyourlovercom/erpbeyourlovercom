import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import MailOrderQuickView from './MailOrderQuickView.vue'

describe('Mail order quick view', () => {
    beforeEach(() => {
        Object.defineProperty(HTMLDialogElement.prototype, 'showModal', { configurable: true, value() { this.setAttribute('open','') } })
        Object.defineProperty(HTMLDialogElement.prototype, 'close', { configurable: true, value() { this.removeAttribute('open') } })
    })
    afterEach(() => vi.unstubAllGlobals())
    it('shows order data, keeps a canonical option to open the full order, and dismisses on close', async () => {
        const request = vi.fn().mockResolvedValue({ ok: true, json: async () => ({
            date: '2026-12-18', status:'completed', carrier:'USPS', tracking:'FIXTURE', items:[{ sku:'SKU-01', summary:'<b>fixture</b>', quantity:2 }],
        }) })
        vi.stubGlobal('fetch', request)
        const view = mount(MailOrderQuickView, { props: { path:'/orders/43', number:'ORDER-43' } })
        await flushPromises()
        expect(request).toHaveBeenCalledWith('/orders/43?preview=1', expect.objectContaining({ redirect:'error', cache:'no-store' }))
        expect(view.text()).toContain('SKU-01 <b>fixture</b> × 2')
        expect(view.find('b').exists()).toBe(false)
        expect(view.get('a').attributes('href')).toBe('/orders/43')
        await view.get('button').trigger('click')
        expect(view.emitted('close')).toHaveLength(1)
        view.unmount()
    })
    it('rejects unrecognized paths without requesting or showing an order', async () => {
        const request = vi.fn()
        vi.stubGlobal('fetch', request)
        const view = mount(MailOrderQuickView, { props: { path:'//external.invalid/orders/43', number:'ORDER-43' } })
        await flushPromises()
        expect(request).not.toHaveBeenCalled()
        expect(view.find('[role=alert]').exists()).toBe(true)
        expect(view.find('a').exists()).toBe(false)
        view.unmount()
    })
    it('does not render an order after a permission error, and closes on Esc event', async () => {
        vi.stubGlobal('fetch', vi.fn().mockResolvedValue({ok:false,status:403}))
        const view = mount(MailOrderQuickView, { props: { path:'/orders/43', number:'ORDER-43' } })
        await flushPromises()
        expect(view.text()).toContain('无法加载订单快看')
        expect(view.find('a').exists()).toBe(false)
        await view.get('dialog').trigger('cancel')
        expect(view.emitted('close')).toHaveLength(1)
        view.unmount()
    })
})
