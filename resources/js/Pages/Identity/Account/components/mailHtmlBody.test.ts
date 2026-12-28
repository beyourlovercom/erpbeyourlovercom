import { describe, expect, it, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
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
    it('renders exact company PNGs locally with data-only CSP in every mode', () => {
        for(const outgoing of [false,true]){
            const wrap=mount(MailHtmlBody,{props:{html:'<img src="http://www.beyourlover.com/wp-content/uploads/2025/08/email-icon01.png"><img src="https://cdn.example.com/track.png">',outgoing}})
            const doc=wrap.get('iframe').attributes('srcdoc')!
            expect(doc).toContain('img-src data:;')
            expect(doc).toContain('data:image/png;base64,')
            expect(doc).not.toContain('beyourlover.com')
            expect(doc).not.toContain('track.png')
            wrap.unmount()
        }
    })
    it('does not fetch remote placeholders until explicitly requested and resets per message',async()=>{
        const original=globalThis.fetch
        const fetcher=vi.fn(async(_url:RequestInfo|URL,_options?:RequestInit)=>new Response(new Uint8Array([137,80,78,71,13,10,26,10]),{headers:{'content-type':'image/png'}}))
        globalThis.fetch=fetcher
        try{
            const wrap=mount(MailHtmlBody,{props:{html:'<span data-byl-remote-image="https://cdn.example.com/picture.png">External</span>'}})
            expect(fetcher).not.toHaveBeenCalled()
            expect(wrap.get('iframe').attributes('srcdoc')).not.toContain('cdn.example.com')
            await wrap.findAll('button').find(b=>b.text().includes('加载外部图片'))!.trigger('click')
            await flushPromises()
            expect(fetcher).toHaveBeenCalledTimes(1)
            expect(fetcher.mock.calls[0]?.[1]).toMatchObject({credentials:'omit',redirect:'error',referrerPolicy:'no-referrer',mode:'cors'})
            expect(wrap.get('iframe').attributes('srcdoc')).toContain('data:image/png;base64,')
            await wrap.setProps({html:'<span data-byl-remote-image="https://cdn.example.com/other.png">Other</span>'})
            expect(fetcher).toHaveBeenCalledTimes(1)
            expect(wrap.get('iframe').attributes('srcdoc')).not.toContain('data:image/png;base64,')
            wrap.unmount()
        }finally{globalThis.fetch=original}
    })
})
