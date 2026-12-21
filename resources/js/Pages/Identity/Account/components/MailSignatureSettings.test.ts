import { flushPromises, mount } from '@vue/test-utils'
import { describe,expect,it,vi } from 'vitest'
import MailSignatureSettings from './MailSignatureSettings.vue'
const transport=vi.hoisted(()=>({get:vi.fn(),post:vi.fn()}))
vi.mock('axios',()=>({default:{...transport,isAxiosError:()=>false}}))
const row={key:'a'.repeat(64),sender:'vita@example.test',mailbox:'b'.repeat(32),html:'',text:'',revision:'c'.repeat(64),canSend:true}
describe('unified signature settings',()=>{
 it('pastes rich content, previews the server canonical output, and saves only confirmed content',async()=>{
    transport.get.mockResolvedValue({data:{signatures:[row]}})
    transport.post.mockImplementation((url:string)=>Promise.resolve({data:url.endsWith('/preview')?{html:'<b>Sanitized signature</b>',text:'Sanitized signature'}:{...row,html:'<b>Sanitized signature</b>',text:'Sanitized signature',revision:'d'.repeat(64)}}))
    const w=mount(MailSignatureSettings);await flushPromises()
    expect(w.get('select').text()).toContain('vita@example.test')
    const area=w.get('textarea')
    const ev=new Event('paste',{bubbles:true,cancelable:true})
    Object.defineProperty(ev,'clipboardData',{value:{getData:(type:string)=>type==='text/html'?'<b>Signature</b><script>x</script>':'Signature'}})
    area.element.dispatchEvent(ev);await flushPromises()
    expect(w.findAll('button').find(b=>b.text()==='保存签名')!.attributes('disabled')).toBeDefined()
    await w.findAll('button').find(b=>b.text()==='预览签名')!.trigger('click');await flushPromises()
    expect(w.get('iframe').attributes('srcdoc')).toContain('<b>Sanitized signature</b>')
    await w.findAll('button').find(b=>b.text()==='保存签名')!.trigger('click');await flushPromises()
    expect(transport.post.mock.calls.at(-1)![1]).toEqual({html:'<b>Sanitized signature</b>',text:'Sanitized signature',revision:row.revision})
    expect(w.text()).toContain('签名已保存')
    await w.findAll('button').find(b=>b.text()==='清空签名')!.trigger('click')
    expect(w.text()).toContain('不附带签名')
    expect(w.findAll('button').find(b=>b.text()==='保存签名')!.attributes('disabled')).toBeUndefined()
    w.unmount()
 })
 it('does not offer editing when no authorized sender exists',async()=>{
    transport.get.mockResolvedValue({data:{signatures:[]}})
    const w=mount(MailSignatureSettings);await flushPromises()
    expect(w.find('select').exists()).toBe(false);expect(w.text()).toContain('尚无可配置的已授权发件身份');w.unmount()
 })
})
