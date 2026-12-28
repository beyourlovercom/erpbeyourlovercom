import { flushPromises, mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import GretaAliasWorkspace from './GretaAliasWorkspace.vue'

const transport=vi.hoisted(()=>({get:vi.fn(),post:vi.fn()}))
vi.mock('axios',()=>({default:{...transport,isAxiosError:()=>false}}))
vi.mock('@inertiajs/vue3',()=>({Head:{template:'<i />'},Link:{template:'<a><slot/></a>'},usePage:()=>({props:{auth:{user:{id:123}}}})}))

describe('delegated mailbox original-format parity',()=>{
    it.each([true,false])('renders only the real available HTML (%s) and preserves plain quote confirmation',async rich=>{
        const row={id:'fixture',subject:'Synthetic mail',from:'sender@example.test',snippet:'plain',date_header:'2026-12-21'}
        transport.get.mockReset();transport.post.mockReset()
        transport.get.mockImplementation((url:string)=>Promise.resolve({data:url.endsWith('/current/greta')?{sender:'greta@example.test',html:'<div style="display:flex;align-items:center"><img src="https://www.beyourlover.com/wp-content/uploads/2025/08/email-icon07.png" width="18" alt="Website"><b>Greta approved fixture signature</b></div>',text:'Greta approved fixture signature'}:url.endsWith('/inbox')?{items:[row]}:{...row,to:'greta@example.test',text:'Real plain fallback',...(rich?{body_html:'<table><tr><td>Real original table<img src="data:image/png;base64,ZmFrZQ=="></td></tr></table>'}:{}),attachments:[]}}))
        const w=mount(GretaAliasWorkspace,{props:{address:'greta@example.test',canCompose:true},global:{stubs:{AuthenticatedLayout:{template:'<main><slot/></main>'}}}})
        try{
            await flushPromises()
            await w.get('.exmail-mailtap').trigger('click')
            await flushPromises()
            expect(w.find('iframe').exists()).toBe(rich)
            if(rich) expect(w.get('iframe').attributes('srcdoc')).toContain('Real original table')
            else expect(w.get('.exmail-body').text()).toContain('Real plain fallback')
            await w.findAll('.exmail-reader-bar button').find(b=>b.text()==='回复')!.trigger('click')
            await flushPromises()
            const quote=w.get('.greta-form .reply-quote details')
            ;(quote.element as HTMLDetailsElement).open=true
            await quote.trigger('toggle')
            expect(w.find('.greta-form .reply-quote iframe').exists()).toBe(rich)
            if(rich) expect(w.get('.greta-form .reply-quote iframe').attributes('sandbox')).toBe('')
            expect(w.get('.greta-form button[aria-label="添加附件"]').attributes('disabled')).toBeDefined()
            if(rich){const body=w.get('.greta-form [contenteditable]');body.element.innerHTML='<b>Synthetic reply</b>';await body.trigger('input')}
            else await editCompose(w,'Synthetic reply')
            await w.get('.greta-form').trigger('submit')
            await flushPromises()
            const preview=w.get('.greta-form iframe').attributes('srcdoc')!
            expect(preview).toContain('Greta approved fixture signature')
            expect(preview).toContain('Synthetic reply')
            expect(preview).toContain(rich?'Real original table':'Real plain fallback')
            await w.get('.greta-form .mail-html-toolbar button').trigger('click')
            expect(w.get('.greta-form .mail-html-plain').text()).toContain('Real plain fallback')
            expect(transport.post).not.toHaveBeenCalled()
            transport.post.mockResolvedValue({data:{id:'synthetic-receipt',status:'queued'}})
            await w.get('.greta-form').trigger('submit')
            await flushPromises()
            const [url,payload]=transport.post.mock.calls[0]
            expect(url).toBe('/exmail/greta/send')
            expect(preview).toContain("Greta approved fixture signature")
            expect(preview).toContain("data:image/png;base64,")
            expect(preview).not.toContain("https://www.beyourlover.com/wp-content/uploads")
            expect(payload.body_html.split('Greta approved fixture signature')).toHaveLength(2)
            expect(payload.body_html).toContain('data-byl-signature="v1"')
            expect(payload.body_html).toContain('<img src="https://www.beyourlover.com/wp-content/uploads/2025/08/email-icon07.png"')
            expect(payload.body_html).not.toContain('data:image/png')
            if(rich)expect(payload.body_html).toContain('<b>Synthetic reply</b>')
            expect(payload.body.split('Greta approved fixture signature')).toHaveLength(2)
            expect(payload.erp_signature).toBe(true)
            expect(payload).not.toHaveProperty('signature_token')
            expect(payload.reply_to).toBe('fixture')
            expect(payload).not.toHaveProperty('attachments')
        }finally{w.unmount()}
    })
})

async function editCompose(w:any,text:string){const el=w.get('.greta-form [contenteditable]');el.element.textContent=text;await el.trigger('input')}
