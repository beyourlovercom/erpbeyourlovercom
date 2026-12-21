import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import MailHtmlBody from './MailHtmlBody.vue'
describe('Original-format email reader', () => {
    it('isolates HTML and preserves the original-format versus plain-text toggle', async () => {
        const wrapped = mount(MailHtmlBody, { props: { html: '<table><tr><td style="color:red">Order</td></tr></table>', plain: 'original quote' } })
        const frame = wrapped.get('iframe')
        expect(frame.attributes('sandbox')).toBe('')
        expect(frame.attributes('referrerpolicy')).toBe('no-referrer')
        expect(frame.attributes('srcdoc')).toContain('Content-Security-Policy')
        expect(frame.attributes('srcdoc')).toContain('img-src data:')
        expect(frame.attributes('srcdoc')).toContain('<table>')
        await wrapped.get('button').trigger('click')
        expect(wrapped.find('iframe').exists()).toBe(false)
        expect(wrapped.text()).toContain('original quote')
        await wrapped.get('button').trigger('click')
        expect(wrapped.find('iframe').exists()).toBe(true)
        wrapped.unmount()
    })
})
