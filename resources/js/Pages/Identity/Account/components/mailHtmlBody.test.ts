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
    it('permits exactly seven fixed company PNG URLs only in outgoing previews', () => {
        const wrap = mount(MailHtmlBody,{props:{html:'<div>Fixture</div>',outgoing:true}})
        const doc=wrap.get('iframe').attributes('srcdoc')!
        const policy=doc.match(/img-src ([^;]+);/)?.[1].split(' ')||[]
        expect(policy).toEqual(['data:',...['01','02','03','04','05','06','07'].map(n=>'https://www.beyourlover.com/wp-content/uploads/2025/08/email-icon'+n+'.png')])
        expect(wrap.get('iframe').attributes('sandbox')).toBe('')
        expect(wrap.get('iframe').attributes('referrerpolicy')).toBe('no-referrer')
        expect(doc).toContain('script-src &#39;none&#39;')
        const reader=mount(MailHtmlBody,{props:{html:'<div>Unread trusted projection</div>'}})
        expect(reader.get('iframe').attributes('srcdoc')).toContain('img-src data:;')
        expect(reader.get('iframe').attributes('srcdoc')).not.toContain('beyourlover.com')
        wrap.unmount();reader.unmount()
    })
})
