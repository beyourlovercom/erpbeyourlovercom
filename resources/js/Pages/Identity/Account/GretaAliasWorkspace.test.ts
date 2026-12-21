import { flushPromises, mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import GretaAliasWorkspace from './GretaAliasWorkspace.vue'

const transport=vi.hoisted(()=>({get:vi.fn(),post:vi.fn()}))
vi.mock('axios',()=>({default:{...transport,isAxiosError:()=>false}}))
vi.mock('@inertiajs/vue3',()=>({Head:{template:'<i />'},Link:{template:'<a><slot/></a>'},usePage:()=>({props:{auth:{user:{id:123}}}})}))

describe('delegated mailbox original-format parity',()=>{
    it.each([true,false])('renders only the real available HTML (%s) and preserves plain quote confirmation',async rich=>{
        const row={id:'fixture',subject:'Synthetic mail',from:'sender@example.test',snippet:'plain',date_header:'2026-12-21'}
        transport.get.mockReset()
        transport.get.mockImplementation((url:string)=>Promise.resolve({data:url.endsWith('/inbox')?{items:[row]}:{...row,to:'greta@example.test',text:'Real plain fallback',...(rich?{body_html:'<table><tr><td>Real original table</td></tr></table>'}:{}),attachments:[]}}))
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
            await w.get('.greta-form textarea').setValue('Synthetic reply')
            await w.get('.greta-form').trigger('submit')
            await flushPromises()
            expect(w.find('.greta-form .reply-quote iframe').exists()).toBe(false)
            const confirmation=w.get('.greta-form .reply-quote details')
            ;(confirmation.element as HTMLDetailsElement).open=true
            await confirmation.trigger('toggle')
            expect(w.get('.greta-form .reply-quote pre').text()).toContain('Real plain fallback')
            expect(transport.post).not.toHaveBeenCalled()
        }finally{w.unmount()}
    })
})

