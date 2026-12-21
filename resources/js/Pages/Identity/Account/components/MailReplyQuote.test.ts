import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import MailReplyQuote from './MailReplyQuote.vue'

const attribution = '2026-12-21，Sender <sender@example.test> 写道：'
const plain = attribution + '\n> Original plain line\n>'
const html = '<table><tr><td>Synthetic original layout</td></tr></table>'

const quoteView = (props: { html?: string; plain?: string; attribution: string; confirm?: boolean }) => mount(MailReplyQuote, { props })
async function toggle(w: ReturnType<typeof quoteView>, open: boolean) {
    const details = w.get('details')
    ;(details.element as HTMLDetailsElement).open = open
    await details.trigger('toggle')
}

describe('Reply quote original-format preview', () => {
    it('is collapsed by default and uses the inert reader on expand, with plain fallback and removal', async () => {
        const w = quoteView({ html, plain, attribution })
        expect(w.get('details').attributes('open')).toBeUndefined()
        expect(w.find('iframe').exists()).toBe(false)
        await toggle(w, true)
        expect(w.get('.reply-attribution').text()).toBe(attribution)
        expect(w.get('iframe').attributes('sandbox')).toBe('')
        expect(w.get('iframe').attributes('referrerpolicy')).toBe('no-referrer')
        expect(w.get('iframe').attributes('srcdoc')).toContain('Synthetic original layout')
        expect(w.text()).toContain('当前发送仍使用纯文本引用')
        await w.get('.mail-html-toolbar button').trigger('click')
        expect(w.find('iframe').exists()).toBe(false)
        expect(w.get('.mail-html-plain').text()).toContain('> Original plain line')
        expect(w.get('.mail-html-plain').text()).not.toContain(attribution)
        await w.get('.mail-html-toolbar button').trigger('click')
        expect(w.find('iframe').exists()).toBe(true)
        await toggle(w, false)
        expect(w.find('iframe').exists()).toBe(false)
        await w.findAll('button').find(b => b.text() === '移除引用')!.trigger('click')
        expect(w.emitted('remove')).toHaveLength(1)
        w.unmount()
    })

    it('renders plain-only and empty originals without an iframe or phantom quote', async () => {
        const w = quoteView({ plain, attribution })
        await toggle(w, true)
        expect(w.find('iframe').exists()).toBe(false)
        expect(w.get('pre').text()).toContain('Original plain line')
        expect(w.get('.reply-attribution').text()).toBe(attribution)
        await w.setProps({ plain: '', html: '' })
        expect(w.find('details').exists()).toBe(false)
        w.unmount()
    })

    it('does not represent HTML-only preview as deliverable content, and confirmation is plain-only', async () => {
        const w = quoteView({ html, plain: '', attribution })
        await toggle(w, true)
        expect(w.find('iframe').exists()).toBe(true)
        expect(w.text()).toContain('没有可发送的纯文本引用')
        await w.setProps({ confirm: true })
        expect(w.find('details').exists()).toBe(false)
        await w.setProps({ plain })
        await toggle(w, true)
        expect(w.find('iframe').exists()).toBe(false)
        expect(w.get('pre').text()).toContain('Original plain line')
        expect(w.text()).not.toContain('移除引用')
        w.unmount()
    })
})
