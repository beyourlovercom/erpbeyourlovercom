import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, describe, expect, it, vi } from 'vitest'
import MailWorkspace from './MailWorkspace.vue'
import { appendMailQuote, makeMailQuote } from './mailWorkspacePresentation'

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
const view = (send = false, canLinkTickets = false, fixtureRows = rows, signatureEnabled = false, supportSync = false, supportReadOnly = true, statusIconsEnabled=false, readOnlySupport=false, conversationEnabled=false,customerCommunicationEnabled=false) => { transport.post.mockResolvedValueOnce({ data: { items: fixtureRows, total: fixtureRows.length } }); return mount(MailWorkspace, { props: {
    account: { id: 'fixture', address: 'support@example.test', send, manage: false, sync_days: 30, enabled: true, support_readonly: supportReadOnly, support_sync: supportSync,
        send_address: send ? 'vita@beyourlover.com' : undefined },
    canOrders: true, canLinkTickets, signatureEnabled,statusIconsEnabled,readOnlySupport,conversationEnabled,customerCommunicationEnabled,
}, global: { stubs: {
    AuthenticatedLayout: { template: '<main><slot /></main>' },
    OrderQuickView: true,
} } }) }
const rowButton = (w: ReturnType<typeof view>, name: string) => w.findAll('.exmail-mailtap').find(btn => btn.text().includes(name))!
let current: ReturnType<typeof view> | undefined
afterEach(() => {
    current?.unmount()
    current = undefined
    sessionStorage.clear()
    transport.get.mockReset()
    transport.post.mockReset()
    vi.unstubAllGlobals()
    vi.restoreAllMocks()
})

describe('Mail Workspace performance and access scope', () => {
    it('opens a linked mail outside the current list through the exact authorized endpoint', async()=>{
        const mid='a'.repeat(32)
        transport.post.mockResolvedValueOnce({data:{items:rows,total:rows.length}})
        transport.get.mockResolvedValue({data:{...rows[0],id:mid,text:'Linked body',message_id:'opaque',attachments:[],linked_orders:[],unread:false}})
        const w=current=mount(MailWorkspace,{props:{account:{id:'fixture',address:'support@example.test',send:false,manage:false,sync_days:2,enabled:true,support_readonly:true},canOrders:true,initialMessage:mid},global:{stubs:{AuthenticatedLayout:{template:'<main><slot /></main>'},OrderQuickView:true}}})
        await flushPromises()
        expect(transport.get).toHaveBeenCalledWith(base+'/messages/'+mid,expect.anything())
        expect(w.text()).toContain('Linked body')
    })

    it('submits shared order search terms and does not retain hidden selections across searches', async () => {
        transport.get.mockResolvedValue({data:{text:'Fixture',message_id:'opaque',attachments:[],linked_orders:[],unread:false}})
        const w=current=view()
        await flushPromises()
        await rowButton(w,'Synthetic A').trigger('click')
        await flushPromises()
        await w.findAll('.exmail-reader-bar button').find(b=>b.text()==='连订单')!.trigger('click')
        await flushPromises()
        const input=w.get('input[aria-label="搜索关联订单"]')
        expect(input.attributes('placeholder')).toContain('邮箱')
        expect(input.attributes('placeholder')).toContain('物流单号')
        const order={id:10,number:'STORE-10',customer:'Fixture',status:'completed',date:'2026-12-24',url:'/orders/10'}
        transport.post.mockResolvedValueOnce({data:{orders:[order]}})
        await input.setValue('buyer@example.test')
        await w.get('.modalbody form.search').trigger('submit')
        await flushPromises()
        expect(transport.post).toHaveBeenCalledWith(base+'/messages/fixture-a/orders',{op:'search',query:'buyer@example.test'})
        await w.get('.modalbody input[type="checkbox"]').setValue(true)
        expect(w.get('.modalbody .modalfooter button').text()).toContain('1')
        transport.post.mockResolvedValueOnce({data:{orders:[{...order,id:11,number:'STORE-11'}]}})
        await input.setValue('ORE-11')
        await w.get('.modalbody form.search').trigger('submit')
        await flushPromises()
        expect(transport.post).toHaveBeenCalledWith(base+'/messages/fixture-a/orders',{op:'search',query:'ORE-11'})
        expect(w.get('.modalbody .modalfooter button').attributes('disabled')).toBeDefined()
        expect(transport.post.mock.calls.filter(([url,request])=>String(url).endsWith('/orders')&&request.op==='add')).toHaveLength(0)
    })

    it('marks only an opened received message and fetches unread before pagination', async () => {
        const unreadRows = rows.map((r,i) => ({...r,id:String(i+1).repeat(32), unread:true, folder:'inbox' as const}))
        transport.get.mockResolvedValue({data:{text:'Fixture',message_id:'opaque',attachments:[],linked_orders:[],unread:true}})
        const w=current=view(false,false,unreadRows)
        await flushPromises()
        expect(transport.post.mock.calls.some(([url])=>url.endsWith('/read-state'))).toBe(false)
        transport.post.mockResolvedValueOnce({data:{id:unreadRows[0].id,unread:false}})
        await rowButton(w,'Synthetic A').trigger('click')
        await flushPromises()
        expect(transport.post).toHaveBeenCalledWith(base+'/messages/'+unreadRows[0].id+'/read-state',{read:true})
        expect(w.findAll('.exmail-message-row.read')).toHaveLength(1)
        expect(w.findAll('.exmail-message-row.unread')).toHaveLength(1)
        transport.post.mockResolvedValueOnce({data:{items:[unreadRows[1]],total:1,next:null,unread_session_ids:[unreadRows[1].id]}})
        await w.findAll('button.exmail-tab').find(b=>b.text()==='未读')!.trigger('click')
        await flushPromises()
        expect(transport.post).toHaveBeenCalledWith(base+'/folders/all_mail/search',{query:'',page:0,limit:20,sort:'desc',unread_only:true,capture_unread_session:true})
        expect(w.findAll('.exmail-message-row')).toHaveLength(1)
    })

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
        expect(transport.post.mock.calls.every(([url]) => url.endsWith('/folders/inbox/search'))).toBe(true)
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

async function openReply(text: string, html: string, replyTarget: string|null='customer@example.test', replyError: string|null=null) {
    transport.get.mockImplementation((url: string) => {
        if (url === base + '/folders/inbox') return Promise.resolve({ data: { items: rows } })
        if (url.endsWith('fixture-b')) return Promise.resolve({ data: {
            text, body_html: html, message_id: 'opaque', reply_target:replyTarget, reply_target_error:replyError, attachments: [{ part: 1, name: 'fixture.pdf' }], linked_orders: [],
        } })
        throw Error('unexpected synthetic route')
    })
    const w = current = view(true)
    await flushPromises()
    await rowButton(w, 'Synthetic B').trigger('click')
    await flushPromises()
    await w.findAll('.exmail-reader-bar button').find(btn => btn.text() === '回复')!.trigger('click')
    await flushPromises()
    return w
}
async function expandQuote(w: ReturnType<typeof view>) {
    const details = w.get('.modal .reply-quote details')
    ;(details.element as HTMLDetailsElement).open = true
    await details.trigger('toggle')
}
const originalHtml = '<table><tr><td>Original synthetic table</td></tr></table>'

describe('Mail Workspace reply quote preview and exact outgoing transport', () => {
    it('displays the exact outgoing HTML in confirmation and retains plain fallback', async () => {
        const w = await openReply('Original plain body', originalHtml)
        expect(w.find('.modal .reply-quote iframe').exists()).toBe(false)
        await expandQuote(w)
        expect(w.get('.modal .reply-quote iframe').attributes('srcdoc')).toContain('Original synthetic table')
        expect(w.get('.modal .reply-quote iframe').attributes('sandbox')).toBe('')
        expect(w.get('.modal .reply-attribution').text()).toContain('B@example.test')
        await editCompose(w,'Typed reply')
        await w.get('.modal form').trigger('submit')
        await flushPromises()
        expect(w.get('.send-confirm').text()).toContain('本次实际发送正文（HTML')
        const preview=w.get('.send-confirm iframe').attributes('srcdoc')!
        expect(preview).toContain('Typed reply')
        expect(preview).toContain('Original synthetic table')
        transport.post.mockResolvedValue({ data: { id: 'synthetic-job', status: 'queued' } })
        await w.findAll('.send-confirm button').find(btn => btn.text() === '确认发送')!.trigger('click')
        await flushPromises()
        expect(transport.post.mock.calls.filter(([url]) => url.endsWith('/outbox'))).toHaveLength(1)
        const [url, data] = transport.post.mock.calls.at(-1)!
        expect(url).toBe(base + '/outbox')
        expect(data.reply_to).toBe('fixture-b')
        expect(data.message.to).toEqual(['customer@example.test'])
        expect(data.message.body).toBe(appendMailQuote('Typed reply', makeMailQuote(rows[1].from, rows[1].date_header, 'Original plain body')))
        expect(preview).toContain(data.message.body_html)
        expect(data.message.body_html).toContain('Original synthetic table')
        expect(data.message.attachments).toEqual([])
    })

    it('preserves rich Vita reply through preview/back and does not grant attachments',async()=>{
        const w=await openReply('Original plain body',originalHtml)
        expect(w.get('.modal button[aria-label="添加附件"]').attributes('disabled')).toBeDefined()
        expect(w.find('.modal input[type=file]').exists()).toBe(false)
        const body=w.get('.modal [contenteditable]')
        body.element.innerHTML='<b>Rich fixture</b><span style="color:#ff0000"> red</span>'
        await body.trigger('input')
        await w.get('.modal form').trigger('submit');await flushPromises()
        expect(w.get('.send-confirm iframe').attributes('srcdoc')).toContain('<b>Rich fixture</b>')
        await w.findAll('.send-confirm button').find(btn=>btn.text()==='返回编辑')!.trigger('click')
        expect(w.get('.modal [contenteditable] b').text()).toBe('Rich fixture')
        await w.get('.modal form').trigger('submit');await flushPromises()
        transport.post.mockResolvedValue({data:{id:'synthetic-job',status:'queued'}})
        await w.findAll('.send-confirm button').find(btn=>btn.text()==='确认发送')!.trigger('click')
        await flushPromises()
        const data=transport.post.mock.calls.at(-1)![1]
        expect(data.message.body_html).toContain('<b>Rich fixture</b>')
        expect(data.message.body_html).toContain('color:rgb(255, 0, 0)')
        expect(data.message.body).toContain('Rich fixture red')
        expect(data.message.attachments).toEqual([])
    })

    it('does not silently use From when Reply-To is ambiguous', async()=>{
        const w=await openReply('Original',originalHtml,null,'reply_target_ambiguous')
        expect(w.get('.modal input[readonly]').element).toHaveProperty('value','')
        await editCompose(w,'Typed reply')
        await w.get('.modal form').trigger('submit');await flushPromises()
        expect(w.find('.send-confirm').exists()).toBe(false)
        expect(w.text()).toContain('原邮件包含多个或不明确的回复地址')
        expect(transport.post.mock.calls.filter(([url])=>url.endsWith('/outbox'))).toHaveLength(0)
    })

    it('removes both preview and plain quote before synthetic sending', async () => {
        const w = await openReply('Original plain body', originalHtml)
        await expandQuote(w)
        await w.findAll('.modal .reply-quote button').find(btn => btn.text() === '移除引用')!.trigger('click')
        expect(w.find('.modal .reply-quote').exists()).toBe(false)
        await editCompose(w,'Reply without quote')
        await w.get('.modal form').trigger('submit')
        await flushPromises()
        expect(w.find('.send-confirm .reply-quote').exists()).toBe(false)
        transport.post.mockResolvedValue({ data: { id: 'synthetic-job', status: 'queued' } })
        await w.findAll('.send-confirm button').find(btn => btn.text() === '确认发送')!.trigger('click')
        await flushPromises()
        expect(transport.post.mock.calls.at(-1)![1].message.body).toBe('Reply without quote')
        expect(transport.post.mock.calls.at(-1)![1].message.body_html).not.toContain('Original synthetic table')
        expect(transport.post.mock.calls.at(-1)![1].reply_to).toBe('fixture-b')
    })

    it('keeps an HTML-only original in actual confirmation and adds fallback notice', async () => {
        const w = await openReply('', originalHtml)
        await expandQuote(w)
        expect(w.get('.modal .reply-quote iframe').attributes('srcdoc')).toContain('Original synthetic table')
        expect(w.get('.modal .reply-quote').text()).toContain('发送时保留原格式引用')
        await editCompose(w,'Body only')
        await w.get('.modal form').trigger('submit')
        await flushPromises()
        expect(w.get('.send-confirm iframe').attributes('srcdoc')).toContain('Original synthetic table')
        await w.get('.send-confirm .mail-html-toolbar button').trigger('click')
        expect(w.get('.send-confirm .mail-html-plain').text()).toContain('原格式引用，请查看 HTML 版本')
        expect(transport.post.mock.calls.every(([url]) => url.endsWith('/folders/inbox/search'))).toBe(true)
    })
})

describe('actual sender signature snapshot',()=>{
    it.each([false,true])('automatically inserts or removes the Vita signature (%s)',async removed=>{
        transport.get.mockImplementation((url:string)=>{
            if(url.endsWith('/folders/inbox'))return Promise.resolve({data:{items:rows}})
            if(url.endsWith('/mail/signatures/current/fixture'))return Promise.resolve({data:{sender:'vita@beyourlover.com',html:'<b>Vita approved signature</b>',text:'Vita approved signature'}})
            return Promise.resolve({data:{...body('Original quote').data,reply_target:'B@example.test',reply_target_error:null}})
        })
        const w=current=view(true,false,rows,true)
        await flushPromises()
        await rowButton(w,'Synthetic B').trigger('click');await flushPromises()
        await w.findAll('.exmail-reader-bar button').find(btn=>btn.text()==='回复')!.trigger('click');await flushPromises()
        const signatureDetails=w.get('.draft-signature details')
        expect((signatureDetails.element as HTMLDetailsElement).open).toBe(false)
        expect(w.find('.draft-signature iframe').exists()).toBe(false)
        expect(signatureDetails.text()).toContain('已附加')
        ;(signatureDetails.element as HTMLDetailsElement).open=true
        await signatureDetails.trigger('toggle')
        expect(w.get('.draft-signature iframe').attributes('srcdoc')).toContain('Vita approved signature')
        ;(signatureDetails.element as HTMLDetailsElement).open=false
        await signatureDetails.trigger('toggle')
        expect(w.find('.draft-signature iframe').exists()).toBe(false)
        expect(w.find('.compose-copy-fields').exists()).toBe(false)
        if(removed)await w.get('.draft-signature .signature-head button').trigger('click')
        await editCompose(w,'Typed response')
        await w.get('.modal form').trigger('submit');await flushPromises()
        const preview=w.get('.send-confirm iframe').attributes('srcdoc')!
        expect(preview.includes('Vita approved signature')).toBe(!removed)
        if(!removed)expect(preview.indexOf('Vita approved signature')).toBeLessThan(preview.indexOf('Original quote'))
        transport.post.mockResolvedValue({data:{id:'synthetic-job',status:'queued'}})
        await w.findAll('.send-confirm button').find(btn=>btn.text()==='确认发送')!.trigger('click');await flushPromises()
        const payload=transport.post.mock.calls.at(-1)![1].message
        expect(preview).toContain(payload.body_html)
        expect(payload.body.includes('Vita approved signature')).toBe(!removed)
        expect(payload.body_html.split('Vita approved signature')).toHaveLength(removed?1:2)
    })
})

describe('compact compose recipients', () => {
    it('defaults to collapsed and preserves CC/BCC in confirmation, return-to-edit and mock send', async () => {
        transport.get.mockImplementation((url:string)=>Promise.resolve({data:url.endsWith('/tags')?{tags:[],marks:{}}:url.endsWith('/outbox')?{items:[]}:{...body('Fixture').data,unread:false}}))
        transport.post.mockResolvedValueOnce({data:{items:rows,total:rows.length}})
        const w=current=mount(MailWorkspace,{props:{
            account:{id:'fixture',address:'generic@example.test',send:true,manage:false,sync_days:2,enabled:true,support_readonly:false},
            canOrders:true,
        },global:{stubs:{AuthenticatedLayout:{template:'<main><slot /></main>'},OrderQuickView:true}}})
        await flushPromises()
        await rowButton(w,'Synthetic B').trigger('click');await flushPromises()
        await w.findAll('.exmail-reader-bar button').find(btn=>btn.text()==='回复')!.trigger('click')
        await flushPromises()
        let details=w.get('.compose-copy-fields')
        expect((details.element as HTMLDetailsElement).open).toBe(false)
        ;(details.element as HTMLDetailsElement).open=true
        await details.findAll('input')[0].setValue('cc@example.test')
        await details.findAll('input')[1].setValue('bcc@example.test')
        ;(details.element as HTMLDetailsElement).open=false
        expect(details.get('summary').text()).toContain('均已填写')
        await editCompose(w,'Synthetic reply')
        await w.get('.modal form').trigger('submit');await flushPromises()
        expect(w.get('.send-confirm').text()).toContain('cc@example.test')
        expect(w.get('.send-confirm').text()).toContain('bcc@example.test')
        await w.findAll('.send-confirm button').find(b=>b.text()==='返回编辑')!.trigger('click')
        details=w.get('.compose-copy-fields')
        expect((details.element as HTMLDetailsElement).open).toBe(false)
        expect((details.findAll('input')[0].element as HTMLInputElement).value).toBe('cc@example.test')
        expect((details.findAll('input')[1].element as HTMLInputElement).value).toBe('bcc@example.test')
        await w.get('.modal form').trigger('submit');await flushPromises()
        transport.post.mockResolvedValue({data:{id:'synthetic-job',status:'queued'}})
        await w.findAll('.send-confirm button').find(b=>b.text()==='确认发送')!.trigger('click');await flushPromises()
        const send=transport.post.mock.calls.find(([url])=>String(url).endsWith('/outbox'))
        expect(send?.[1].message).toMatchObject({cc:['cc@example.test'],bcc:['bcc@example.test']})
    })
})

describe('full synchronized folder search', () => {
    it('sends the query to server, renders off-page result and resets page size', async () => {
        transport.get.mockImplementation(() => Promise.resolve(body('detail')))
        const w = current = view()
        await flushPromises()
        const target = { ...rows[0], id: 'older', subject: 'Order 43503 from older page' }
        transport.post.mockImplementation((url: string, data: {query:string; page:number; limit:number}) => {
            expect(url).toBe(base+'/folders/all_mail/search')
            expect(data.query).toBe('43503')
            expect(data.page).toBe(0)
            return Promise.resolve({ data: {items:[target],total:1} })
        })
        await w.get('input[aria-label="搜索邮件"]').setValue('43503')
        expect(w.text()).not.toContain('Order 43503')
        await w.get('input[aria-label="搜索邮件"]').trigger('keydown.enter')
        await flushPromises()
        expect(w.text()).toContain('Order 43503')
        expect(w.text()).toContain('共 1 封')
        await w.get('select[aria-label="每页邮件数"]').setValue('200')
        await flushPromises()
        expect(transport.post.mock.calls.at(-1)?.[1]).toMatchObject({query:'43503',page:0,limit:200})
    })
})

describe('manual existing-ticket action in the new mail reader', () => {
    const message = { ...rows[0], id: 'a'.repeat(32), subject: 'Synthetic order 43503', folder: 'inbox' as const }
    const ticket = {id:101,number:'101',subject:'Existing work order',orderNumber:'43503-VA617A',url:'/ticket-os/101'}
    const response = (tickets:unknown[],revision:number,allowed=true) => Promise.resolve({
        ok:true, json:async()=>({tickets,revision,manualLinksEnabled:allowed,suggestionsEnabled:false,canManageTickets:false}),
    })
    async function reader(allowed:boolean) {
        transport.get.mockResolvedValue(body('Synthetic body'))
        const w = current = view(false,allowed,[message])
        await flushPromises()
        await rowButton(w,'Synthetic order').trigger('click')
        await flushPromises()
        return w
    }
    const button = (w:ReturnType<typeof view>) => w.findAll('.exmail-reader-bar button').find(b=>['转工单','工单','看工单'].includes(b.text()))!
    it('uses existing list/search/add/remove operations only and shows real confirmation',async()=>{
        const calls: {op:string;revision:number;ids?:number[];query?:string}[]=[]
        const f=vi.fn((_url:string,init:RequestInit)=>{
            const data=JSON.parse(String(init.body));calls.push(data)
            if(data.op==='list')return response([],4)
            if(data.op==='search')return response([ticket],4)
            if(data.op==='add')return response([ticket],5)
            if(data.op==='remove')return response([],6)
            throw new Error('Unexpected ticket operation')
        })
        vi.stubGlobal('fetch',f);vi.spyOn(window,'confirm').mockReturnValue(true)
        const w=await reader(true)
        expect(button(w).attributes('disabled')).toBeUndefined()
        await button(w).trigger('click');await flushPromises()
        expect(w.get('[role="dialog"]').text()).toContain('只关联现有工单')
        await w.get('[role="dialog"] input[aria-label="搜索订单编号"]').setValue('43503')
        await w.get('[role="dialog"] form.ticket-search').trigger('submit');await flushPromises()
        await w.findAll('[role="dialog"] button').find(b=>b.text()==='选择工单')!.trigger('click')
        await w.findAll('[role="dialog"] button').find(b=>b.text()==='确认关联已有工单')!.trigger('click');await flushPromises()
        expect(w.get('[role="dialog"]').text()).toContain('已确认关联')
        await w.findAll('[role="dialog"] button').find(b=>b.text()==='撤回关联')!.trigger('click');await flushPromises()
        expect(w.get('[role="dialog"]').text()).toContain('已解除关联')
        expect(calls).toEqual([{op:'list',revision:0},{op:'search',revision:4,query:'43503'},
            {op:'add',revision:4,ids:[101],query:'43503-VA617A'},{op:'remove',revision:5,ids:[101]}])
        expect(f.mock.calls.every(([url])=>url==='/exmail/support-triage/'+message.id+'/tickets')).toBe(true)
    })
    it('replaces only the selected existing link by exact canonical order number',async()=>{
        const calls:any[]=[]
        const nextTicket={...ticket,id:102,number:'102',subject:'Other existing work order'}
        const f=vi.fn((_url:string,init:RequestInit)=>{
            const data=JSON.parse(String(init.body));calls.push(data)
            if(data.op==='list')return response([ticket],5)
            if(data.op==='search')return response([nextTicket],5)
            if(data.op==='replace')return response([nextTicket],6)
            throw new Error('Unexpected ticket operation')
        })
        vi.stubGlobal('fetch',f);vi.spyOn(window,'confirm').mockReturnValue(true)
        const w=await reader(true)
        await button(w).trigger('click');await flushPromises()
        await w.findAll('[role="dialog"] button').find(b=>b.text()==='改绑工单')!.trigger('click')
        await w.get('[role="dialog"] input[aria-label="搜索订单编号"]').setValue('435')
        await w.get('[role="dialog"] form.ticket-search').trigger('submit');await flushPromises()
        await w.findAll('[role="dialog"] button').find(b=>b.text()==='选择工单')!.trigger('click')
        await w.findAll('[role="dialog"] button').find(b=>b.text()==='确认改绑')!.trigger('click');await flushPromises()
        expect(w.get('[role="dialog"]').text()).toContain('已改绑')
        expect(calls.at(-1)).toEqual({op:'replace',revision:5,ids:[102],query:'43503-VA617A'})
    })
    it('new ticket requires manual order selection, issue, and explicit confirmation even with existing-ticket warning',async()=>{
        const calls:any[]=[]
        const f=vi.fn((_url:string,init:RequestInit)=>{
            const data=JSON.parse(String(init.body));calls.push(data)
            if(data.op==='list')return Promise.resolve({ok:true,json:async()=>({tickets:[],revision:4,manualLinksEnabled:true,manualCreateEnabled:true})})
            if(data.op==='search_orders')return Promise.resolve({ok:true,json:async()=>({orders:[{id:7,number:'43503-VA617A',status:'completed',openTickets:1}],revision:4})})
            if(data.op==='create_ticket')return Promise.resolve({ok:true,json:async()=>({tickets:[ticket],revision:5,manualLinksEnabled:true,manualCreateEnabled:true})})
            throw new Error('Unexpected ticket operation')
        })
        vi.stubGlobal('fetch',f)
        const w=await reader(true)
        await button(w).trigger('click');await flushPromises()
        const confirm=()=>w.findAll('[role="dialog"] button').find(b=>b.text()==='确认新建并关联')!
        expect(confirm().attributes('disabled')).toBeDefined()
        await w.get('#ticket-order-query').setValue('435')
        await w.get('[role="dialog"] form.ticket-search').trigger('submit');await flushPromises()
        await w.findAll('[role="dialog"] button').find(b=>b.text()==='选择订单')!.trigger('click')
        expect(w.get('[role="dialog"]').text()).toContain('已有 1 个未完结工单')
        expect(confirm().attributes('disabled')).toBeDefined()
        await w.get('#manual-ticket-subject').setValue('Human issue subject')
        await w.get('#manual-ticket-issue').setValue('return_refund')
        await w.get('#manual-ticket-priority').setValue('urgent')
        await w.get('#manual-ticket-note').setValue('Human note')
        expect(calls.map(c=>c.op)).toEqual(['list','search_orders'])
        await confirm().trigger('click');await flushPromises()
        expect(calls.at(-1)).toEqual({op:'create_ticket',revision:4,order_id:7,order_number:'43503-VA617A',subject:'Human issue subject',issue:'return_refund',priority:'urgent',note:'Human note',allow_existing:true})
        expect(w.get('[role="dialog"]').text()).toContain('已新建并关联工单')
        expect(confirm()).toBeUndefined()
    })
    it('keeps the toolbar disabled for an unauthorized mailbox/actor',async()=>{
        const f=vi.fn();vi.stubGlobal('fetch',f)
        const w=await reader(false)
        expect(button(w).attributes('disabled')).toBeDefined()
        await button(w).trigger('click');await flushPromises()
        expect(w.find('[role="dialog"]').exists()).toBe(false)
        expect(f).not.toHaveBeenCalled()
    })
    it('explains an older message missing from the existing association index without making a ticket',async()=>{
        const f=vi.fn(()=>Promise.resolve({ok:false,status:404}));vi.stubGlobal('fetch',f)
        const w=await reader(true)
        await button(w).trigger('click');await flushPromises()
        expect(w.get('[role="dialog"]').text()).toContain('尚未进入 Support 工单关联记录')
        expect(w.get('[role="dialog"]').text()).toContain('不会自动创建工单')
        expect(w.find('[role="dialog"] form.ticket-search').exists()).toBe(false)
        expect(f).toHaveBeenCalledTimes(1)
    })
    it('does not allow writes when the endpoint says manual links are unavailable',async()=>{
        const f=vi.fn(()=>response([],0,false));vi.stubGlobal('fetch',f)
        const w=await reader(true)
        await button(w).trigger('click');await flushPromises()
        expect(w.get('[role="dialog"]').text()).toContain('未启用工单关联')
        expect(w.find('[role="dialog"] form.ticket-search').exists()).toBe(false)
        expect(f).toHaveBeenCalledTimes(1)
    })
})

describe('linked action labels and read-only ticket drawer',()=>{
 const mid='a'.repeat(32),row={...rows[0],id:mid,subject:'Linked synthetic mail',folder:'inbox' as const}
 const ticket={id:101,number:'#101',subject:'Existing linked ticket',status:'open',url:'/ticket-os/101'}
 const order={id:7,number:'ORDER-7',customer:'Fixture',date:'2026-12-21',status:'completed',url:'/orders/7'}
 const snapshot={tickets:[ticket],revision:4,manualLinksEnabled:true,manualCreateEnabled:true,suggestionsEnabled:true,canManageTickets:true}
 function dialogStub(){
  Object.defineProperty(HTMLDialogElement.prototype,'showModal',{configurable:true,value(){this.setAttribute('open','')}})
  Object.defineProperty(HTMLDialogElement.prototype,'close',{configurable:true,value(){this.removeAttribute('open')}})
 }
 it('uses fresh actual associations for toolbar labels, opens linked ticket preview and preserves popup, then clears label after undo',async()=>{
  dialogStub()
  transport.get.mockResolvedValue({data:{...body('Synthetic body').data,linked_orders:[order],ticket_association:snapshot}})
  const calls:any[]=[]
  const f=vi.fn((_url:string,init:RequestInit)=>{
   const data=JSON.parse(String(init.body));calls.push(data)
   if(data.op==='preview')return Promise.resolve({ok:true,json:async()=>({...ticket,priority:'normal',assignee:'Fixture owner',orders:[{id:7,number:'ORDER-7'}],notes:[{text:'Fixture note'}],conversation:{total:1,inboundTotal:1,acceptedReplyTotal:0,waiting:'reply_history_unknown'}})})
   if(data.op==='remove')return Promise.resolve({ok:true,json:async()=>({...snapshot,tickets:[],revision:5})})
   throw Error('Duplicate or unexpected request')
  })
  vi.stubGlobal('fetch',f);vi.spyOn(window,'confirm').mockReturnValue(true)
  const w=current=view(false,true,[row])
  await flushPromises();await rowButton(w,'Linked synthetic').trigger('click');await flushPromises()
  await w.setProps({canSuggestTickets:true});await flushPromises()
  expect(f).not.toHaveBeenCalled()
  const toolbar=(label:string)=>w.findAll('.exmail-reader-bar button').find(b=>b.text()===label)!
  expect(toolbar('看工单')).toBeDefined();expect(toolbar('看订单')).toBeDefined()
  await toolbar('看工单').trigger('click');await flushPromises()
  expect(f).not.toHaveBeenCalled()
  await w.get('.ticket-view-primary button').trigger('click');await flushPromises()
  expect(w.get('dialog.ticket-quick-view').text()).toContain('Fixture note')
  expect(w.get('dialog.ticket-quick-view').text()).toContain('Fixture owner')
  expect(calls).toEqual([{op:'preview',ticket_id:101}])
  await w.get('dialog.ticket-quick-view').trigger('cancel');await flushPromises()
  expect(w.find('dialog.ticket-quick-view').exists()).toBe(false)
  expect(w.find('.ticket-dialog-shell').exists()).toBe(true)
  await w.findAll('.ticket-flow button').find(b=>b.text()==='撤回关联')!.trigger('click');await flushPromises()
  expect(toolbar('转工单')).toBeDefined()
  expect(calls.at(-1)).toEqual({op:'remove',revision:4,ids:[101]})
  await w.get('.modalheader button').trigger('click')
  await toolbar('看订单').trigger('click');await flushPromises()
  expect(transport.post.mock.calls.filter(([url,body])=>String(url).endsWith('/orders')&&body.op!=='recommend')).toHaveLength(0)
  transport.post.mockResolvedValue({data:{orders:[]}})
  await w.findAll('.modalbody button').find(b=>b.text()==='取消关联')!.trigger('click');await flushPromises()
  expect(toolbar('连订单')).toBeDefined()
 })
 it('denied linked-ticket preview exposes no order or note and leaves original popup open',async()=>{
  dialogStub()
  transport.get.mockResolvedValue({data:{...body('Synthetic body').data,linked_orders:[],ticket_association:snapshot}})
  vi.stubGlobal('fetch',vi.fn().mockResolvedValue({ok:false,status:403}))
  const w=current=view(false,true,[row]);await flushPromises();await rowButton(w,'Linked synthetic').trigger('click');await flushPromises()
  await w.findAll('.exmail-reader-bar button').find(b=>b.text()==='看工单')!.trigger('click');await flushPromises()
  await w.get('.ticket-view-primary button').trigger('click');await flushPromises()
  const drawer=w.get('dialog.ticket-quick-view')
  expect(drawer.text()).toContain('没有权限')
  expect(drawer.find('a').exists()).toBe(false)
  expect(drawer.find('.section').exists()).toBe(false)
  await drawer.trigger('cancel');await flushPromises()
  expect(w.find('.ticket-dialog-shell').exists()).toBe(true)
 })
})

describe('canonical Support incremental sync', () => {
    const syncButton = (w: ReturnType<typeof view>) => w.findAll('button').find(b => b.text().includes('同步邮件'))!
    it('only polls status automatically and starts one canonical INBOX task manually', async () => {
        transport.get.mockImplementation((url: string) => Promise.resolve({data: url.endsWith('/sync/inbox')
            ? {state:'idle',completed:1797840000} : {}}))
        const w = current = view(false,false,rows,false,true)
        await flushPromises()
        expect(syncButton(w).attributes('disabled')).toBeUndefined()
        expect(transport.get.mock.calls.some(([url]) => url===base+'/sync/inbox')).toBe(true)
        expect(transport.post.mock.calls.filter(([url])=>url.includes('/sync/'))).toHaveLength(0)
        transport.post.mockResolvedValueOnce({data:{state:'queued',completed:1797840000}})
        await syncButton(w).trigger('click'); await flushPromises()
        expect(transport.post.mock.calls.filter(([url])=>url.includes('/sync/'))).toEqual([[base+'/sync/inbox',{}]])
        expect(syncButton(w).attributes('disabled')).toBeDefined()
        expect(transport.get.mock.calls.some(([url])=>url===base+'/sync/sent')).toBe(false)
    })
    it('keeps the read-only toolbar disabled without a signed task capability', async () => {
        transport.get.mockResolvedValue({data:{}})
        const w = current = view()
        await flushPromises()
        expect(syncButton(w).attributes('disabled')).toBeDefined()
        expect(transport.get.mock.calls.some(([url])=>url.includes('/sync/'))).toBe(false)
        expect(transport.post.mock.calls.some(([url])=>url.includes('/sync/'))).toBe(false)
    })
    it('preserves both folder status reads for ordinary authorized mailboxes', async () => {
        transport.get.mockImplementation((url:string) => Promise.resolve({data:url.endsWith('/tags') ? {tags:[],marks:{}} : {state:'idle',completed:0}}))
        const w = current = view(false,false,[],false,false,false)
        await flushPromises()
        expect(syncButton(w).attributes('disabled')).toBeUndefined()
        expect(transport.get.mock.calls.some(([url])=>url===base+'/sync/inbox')).toBe(true)
        expect(transport.get.mock.calls.some(([url])=>url===base+'/sync/sent')).toBe(true)
    })
    it('shows actual task failure and permits authorized retry without claiming success', async () => {
        transport.get.mockResolvedValue({data:{state:'failed',completed:0,error:'support_incremental_task_failed'}})
        const w = current = view(false,false,rows,false,true)
        await flushPromises()
        expect(w.text()).toContain('本轮 Support 自动同步失败')
        expect(syncButton(w).attributes('disabled')).toBeUndefined()
        expect(w.text()).not.toContain('最近同步')
    })
})

describe('Vita body-only forwarding', () => {
    it('keeps the explicitly authorized Vita sender, empty recipient, original body, and no attachment or reply link', async () => {
        transport.get.mockImplementation((url: string) => {
            if (url.endsWith('fixture-b')) return Promise.resolve({ data: {
                text: 'Original plain body', body_html: '<table><tr><td>Original synthetic table</td></tr></table><img src="https://example.test/track.png">',
                message_id: 'opaque', attachments: [{part:1,name:'fixture.pdf'}], linked_orders: [],
            } })
            throw Error('unexpected synthetic route')
        })
        const w = current = view(true)
        await flushPromises()
        await rowButton(w, 'Synthetic B').trigger('click')
        await flushPromises()
        const forward = w.findAll('.exmail-reader-bar button').find(btn => btn.text() === '转发')!
        expect(forward.attributes('disabled')).toBeUndefined()
        await forward.trigger('click')
        await flushPromises()
        expect(w.get('.modal form').text()).toContain('vita@beyourlover.com')
        const fields = w.findAll('.modal form input')
        expect((fields[0].element as HTMLInputElement).value).toBe('')
        expect((fields[1].element as HTMLInputElement).value).toBe('Fwd: Synthetic B')
        expect(w.find('.modal input[type=file]').exists()).toBe(false)
        expect(w.text()).not.toContain('附带 fixture.pdf')
        expect(transport.post.mock.calls.some(([url])=>url.endsWith('/outbox'))).toBe(false)
        await fields[0].setValue('recipient@example.test')
        await w.get('.modal form').trigger('submit')
        await flushPromises()
        const preview=w.get('.send-confirm iframe').attributes('srcdoc')!
        expect(preview).toContain('Original synthetic table')
        expect(preview).not.toContain('track.png')
        transport.post.mockResolvedValue({ data: {id:'synthetic-job',status:'queued'} })
        await w.findAll('.send-confirm button').find(btn=>btn.text()==='确认发送')!.trigger('click')
        await flushPromises()
        const [url,payload]=transport.post.mock.calls.at(-1)!
        expect(url).toBe(base+'/outbox')
        expect(payload.reply_to).toBeUndefined()
        expect(payload.forward_source).toBe('fixture-b')
        expect(payload.message.to).toEqual(['recipient@example.test'])
        expect(payload.message.body).toContain('Original plain body')
        expect(payload.message.body_html).toContain('Original synthetic table')
        expect(payload.message.body_html).not.toContain('track.png')
        expect(payload.message.attachments).toEqual([])
        expect(payload.message.cc).toEqual([])
        expect(payload.message.bcc).toEqual([])
    })
})

describe('Vita forward with a saved contact', () => {
    it('fills the real forwarding recipient without submitting mail', async () => {
        transport.get.mockImplementation((url: string) => {
            if (url === '/mail/contacts') return Promise.resolve({data:{contacts:[{name:'Factory',email:'factory@example.test'}],revision:'r1'}})
            if (url.endsWith('fixture-b')) return Promise.resolve(body('Original plain body'))
            throw Error('unexpected synthetic route')
        })
        const w=current=view(true)
        await flushPromises()
        await rowButton(w,'Synthetic B').trigger('click')
        await flushPromises()
        await w.findAll('.exmail-reader-bar button').find(b=>b.text()==='转发')!.trigger('click')
        await w.findAll('.modal button').find(b=>b.text()==='常用联系人')!.trigger('click')
        await flushPromises()
        await w.get('.modal .contact-select').trigger('click')
        expect((w.get('.modal form input').element as HTMLInputElement).value).toBe('factory@example.test')
        expect(transport.post.mock.calls.some(([url])=>url.endsWith('/outbox'))).toBe(false)
        await w.get('.modal form').trigger('submit')
        await flushPromises()
        expect(w.get('.send-confirm').text()).toContain('factory@example.test')
        expect(transport.post.mock.calls.some(([url])=>url.endsWith('/outbox'))).toBe(false)
        transport.post.mockResolvedValue({data:{id:'synthetic-job',status:'queued'}})
        await w.findAll('.send-confirm button').find(b=>b.text()==='确认发送')!.trigger('click')
        await flushPromises()
        expect(transport.post.mock.calls.at(-1)![1].message.to).toEqual(['factory@example.test'])
    })
})


describe('Vita sent entry from authorized SMTP receipts', () => {
    const sentRows = [
        { ...rows[0], id:'job-a', state:'accepted', subject:'Sent to A', from:'vita@beyourlover.com', to:'A@example.test', date_header:'2026-12-22T00:00:00Z', text:'Accepted A' },
        { ...rows[1], id:'job-b', state:'failed', subject:'Failed to B', from:'vita@beyourlover.com', to:'B@example.test' },
        { ...rows[1], id:'job-c', state:'uncertain', subject:'Uncertain C', from:'vita@beyourlover.com', to:'C@example.test' },
        { ...rows[1], id:'job-d', state:'accepted', subject:'Sent to D', from:'vita@beyourlover.com', to:'D@example.test', text:'Accepted D' },
    ]
    const tab = (w:ReturnType<typeof view>, label:string) => w.findAll('button.exmail-tab').find(b=>b.text()===label)!
    it('opens accepted receipts by subject and recipient, keeps failed/uncertain in records and archived sent separately', async () => {
        transport.get.mockImplementation((url:string) => Promise.resolve({data:url.endsWith('/outbox') ? {items:sentRows,next:null} : url.endsWith('/outbox/job-a') ? sentRows[0] : {}}))
        const w=current=view(true)
        await flushPromises()
        expect(tab(w,'Support 历史已发送')).toBeTruthy()
        await tab(w,'已发送').trigger('click'); await flushPromises()
        expect(w.findAll('.exmail-mailtap')).toHaveLength(2)
        expect(w.findAll('.exmail-message-row').find(r=>r.text().includes('Sent to A'))!.text()).toContain('A@example.test')
        expect(rowButton(w,'Failed to B')).toBeUndefined()
        expect(rowButton(w,'Uncertain C')).toBeUndefined()
        await rowButton(w,'Sent to A').trigger('click'); await flushPromises()
        expect(transport.get).toHaveBeenCalledWith(base+'/outbox/job-a')
        expect(w.get('.exmail-readtitle h2').text()).toBe('Sent to A')
        expect(w.get('.exmail-body').text()).toBe('Accepted A')
        expect(w.findAll('.exmail-reader-bar button').some(b=>b.text()==='回复')).toBe(false)
        await w.get('input[placeholder="搜索已发送邮件"]').setValue('D@example.test')
        expect(w.findAll('.exmail-mailtap')).toHaveLength(1)
        expect(rowButton(w,'Sent to D')).toBeTruthy()
        await tab(w,'发送记录').trigger('click'); await flushPromises()
        expect(w.findAll('.exmail-mailtap')).toHaveLength(4)
        expect(rowButton(w,'Failed to B')).toBeTruthy()
        expect(rowButton(w,'Uncertain C')).toBeTruthy()
        transport.post.mockResolvedValueOnce({data:{items:rows,total:2,next:null}})
        await tab(w,'Support 历史已发送').trigger('click'); await flushPromises()
        expect(transport.post).toHaveBeenCalledWith(base+'/folders/sent/search',{query:'',page:0,limit:20,sort:'desc'})
        expect(rowButton(w,'Synthetic A')).toBeTruthy()
        expect(transport.post.mock.calls.every(([url])=>url.includes('/folders/'))).toBe(true)
    })
    it('does not expose a non-accepted detail as sent or fetch it through inbox APIs',async()=>{
        transport.get.mockImplementation((url:string)=>Promise.resolve({data:url.endsWith('/outbox')?{items:sentRows,next:null}:{...sentRows[0],state:'failed',text:null}}))
        const w=current=view(true); await flushPromises()
        await tab(w,'已发送').trigger('click');await flushPromises()
        await rowButton(w,'Sent to A').trigger('click');await flushPromises()
        expect(rowButton(w,'Sent to A')).toBeUndefined()
        expect(w.text()).toContain('发送状态已更新')
        expect(w.find('.exmail-body').exists()).toBe(false)
        expect(transport.get.mock.calls.some(([url])=>url.includes('/messages/job-'))).toBe(false)
    })
    it('opens accepted HTML in the existing sandboxed reader and clears it after access denial', async()=>{
        let detailCalls=0
        transport.get.mockImplementation((url:string)=>{
            if (url.endsWith('/outbox')) return Promise.resolve({data:{items:sentRows,next:null}})
            if (url.endsWith('/outbox/job-a')) return ++detailCalls === 1 ? Promise.resolve({data:{...sentRows[0],format:'html',body_html:'<p>Accepted synthetic HTML</p>'}}) : Promise.reject({response:{status:403}})
            return Promise.resolve({data:{}})
        })
        const w=current=view(true);await flushPromises()
        await tab(w,'已发送').trigger('click');await flushPromises()
        await rowButton(w,'Sent to A').trigger('click');await flushPromises()
        expect(w.get('iframe').attributes('srcdoc')).toContain('Accepted synthetic HTML')
        expect(w.get('iframe').attributes('sandbox')).toBe('')
        await rowButton(w,'Sent to A').trigger('click');await flushPromises()
        expect(w.find('iframe').exists()).toBe(false)
        expect(w.findAll('.exmail-mailtap')).toHaveLength(0)
        expect(w.text()).toContain('邮箱访问权限已变更')
    })
    it('retains ordinary Support archive entry and does not expose Vita receipts to read-only users',async()=>{
        transport.get.mockResolvedValue({data:{}})
        const w=current=view(false);await flushPromises()
        expect(tab(w,'已发送')).toBeTruthy()
        expect(tab(w,'Support 历史已发送')).toBeUndefined()
        expect(tab(w,'发送记录')).toBeUndefined()
        transport.post.mockResolvedValueOnce({data:{items:rows,total:2}})
        await tab(w,'已发送').trigger('click');await flushPromises()
        expect(transport.post).toHaveBeenCalledWith(base+'/folders/sent/search',{query:'',page:0,limit:20,sort:'desc'})
        expect(transport.get.mock.calls.some(([url])=>url.includes('/outbox'))).toBe(false)
    })
})

describe('Mail status icons V1.3',()=>{
    it('renders independently verified reply and attachment, pending/failed, unknown, ticket and star; filters server-side',async()=>{
        const evidenceRows=[{...rows[0],files:1,unread:true,starred:false,reply_unknown:true},
            {...rows[1],unread:false,starred:true,reply_accepted_at:1797591900,forward_accepted_at:1797592000,ticket_linked:true,send_pending:true,send_failed:true}]
        transport.post.mockImplementation((url:string,payload:any)=>{
            if(url.endsWith('/statuses'))return Promise.resolve({data:{items:{},receipt_available:true}})
            if(url.endsWith('/star'))return Promise.resolve({data:{id:'fixture-a',starred:true}})
            if(url.endsWith('/bulk-read-state'))return Promise.resolve({data:{items:{'fixture-a':false},skipped:0}})
            if(url.endsWith('/folders/inbox/search'))return Promise.resolve({data:{items:payload.status_filter==='replied'?[evidenceRows[1]]:evidenceRows,total:payload.status_filter==='replied'?1:2,next:null}})
            return Promise.resolve({data:{}})
        })
        const w=current=view(true,false,evidenceRows,false,false,true,true);await flushPromises()
        const row=(name:string)=>w.findAll('.exmail-message-row').find(r=>r.text().includes(name))!
        expect(row('Synthetic A').get('[aria-label="有附件"]').text()).toBe('📎')
        expect(row('Synthetic A').find('[aria-label="已回复"]').exists()).toBe(false)
        expect(row('Synthetic B').get('[aria-label="已回复"]').text()).toBe('↩')
        expect(row('Synthetic B').get('[aria-label="已转发"]').text()).toBe('↪')
        expect(row('Synthetic B').find('[aria-label="发送待确认"]').exists()).toBe(true)
        expect(row('Synthetic B').find('[aria-label="发送失败"]').exists()).toBe(true)
        expect(row('Synthetic B').find('[aria-label="已关联工单"]').exists()).toBe(true)
        await row('Synthetic A').get('button[aria-label="加星标"]').trigger('click');await flushPromises()
        expect(transport.post).toHaveBeenCalledWith(base+'/messages/fixture-a/star',{starred:true})
        expect(row('Synthetic A').get('button[aria-pressed="true"]').text()).toBe('★')
        await w.findAll('button').find(b=>b.text()==='本页标为已读')!.trigger('click');await flushPromises()
        expect(transport.post).toHaveBeenCalledWith(base+'/bulk-read-state',{ids:['fixture-a','fixture-b'],read:true})
        expect(row('Synthetic A').classes()).toContain('read')
        await w.findAll('.mail-status-filters button').find(b=>b.text()==='↩ 已回复')!.trigger('click');await flushPromises()
        expect(transport.post).toHaveBeenCalledWith(base+'/folders/inbox/search',{query:'',page:0,limit:20,sort:'desc',status_filter:'replied'})
        expect(w.findAll('.exmail-message-row')).toHaveLength(1)
    })
})

describe('Fast Mode V1.0 background quiet refresh', () => {
    it('checks at 180 seconds, never overlaps, and retains visible rows until new results arrive', async () => {
        const intervals=vi.spyOn(window,'setInterval')
        let syncReads=0
        transport.get.mockImplementation((url:string) => Promise.resolve(url.endsWith('/sync/inbox')
            ? {data:{state:'idle',completed:++syncReads}} : body('Fixture')))
        const w=current=view(false,false,rows,false,true)
        await flushPromises()
        const tick=intervals.mock.calls.find(c=>c[1]===180_000)?.[0] as (()=>void)|undefined
        expect(tick).toBeTypeOf('function')
        expect(intervals.mock.calls.some(c=>c[1]===15_000)).toBe(false)
        expect(syncReads).toBe(1)
        const pending=deferred<{data:{items:typeof rows,total:number}}>()
        transport.post.mockImplementation((url:string) => {
            expect(url).toBe(base+'/folders/inbox/search')
            return pending.promise
        })
        tick!(); await flushPromises()
        expect(rowButton(w,'Synthetic A')).toBeTruthy()
        expect(syncReads).toBe(2)
        tick!(); await flushPromises()
        expect(syncReads).toBe(2)
        expect(transport.post.mock.calls.filter(([url])=>url===base+'/folders/inbox/search')).toHaveLength(2)
        pending.resolve({data:{items:[rows[1]],total:1}}); await flushPromises()
        expect(rowButton(w,'Synthetic B')).toBeTruthy()
        expect(rowButton(w,'Synthetic A')).toBeUndefined()
        expect(transport.post.mock.calls.filter(([url])=>url.includes('/sync/'))).toHaveLength(0)
    })
    it('cancels in-flight silent refresh when opening a mail and skips automatic checks while reading', async()=>{
        const intervals=vi.spyOn(window,'setInterval')
        let syncReads=0, backgroundSignal:AbortSignal|undefined
        transport.get.mockImplementation((url:string)=>Promise.resolve(url.endsWith('/sync/inbox')
            ?{data:{state:'idle',completed:++syncReads}}:body('Visible reader')))
        const w=current=view(false,false,rows,false,true)
        await flushPromises()
        const tick=intervals.mock.calls.find(c=>c[1]===180_000)?.[0] as ()=>void
        const pending=deferred<{data:{items:typeof rows,total:number}}>()
        transport.post.mockImplementation((url:string,_data:unknown,options?:{signal?:AbortSignal})=>{
            expect(url).toBe(base+'/folders/inbox/search');backgroundSignal=options?.signal;return pending.promise
        })
        tick(); await flushPromises()
        expect(backgroundSignal?.aborted).toBe(false)
        await rowButton(w,'Synthetic A').trigger('click');await flushPromises()
        expect(backgroundSignal?.aborted).toBe(true)
        pending.resolve({data:{items:[rows[1]],total:1}}); await flushPromises()
        expect(rowButton(w,'Synthetic A')).toBeTruthy()
        tick(); await flushPromises()
        expect(syncReads).toBe(2)
        expect(transport.get.mock.calls.some(([url])=>url.endsWith('/messages/fixture-a'))).toBe(true)
    })
    it('retries a failed fresh list on the next check without another sync change and recovers connectivity', async()=>{
        const intervals=vi.spyOn(window,'setInterval')
        let completed=1
        transport.get.mockImplementation(()=>Promise.resolve({data:{state:'idle',completed}}))
        const w=current=view(false,false,rows,false,true)
        await flushPromises()
        const tick=intervals.mock.calls.find(c=>c[1]===180_000)?.[0] as ()=>void
        completed=2
        transport.post.mockRejectedValueOnce(new Error('fixture network interruption'))
        tick();await flushPromises()
        expect(rowButton(w,'Synthetic A')).toBeTruthy()
        expect(w.text()).not.toContain('暂时无法获取 Support 同步状态')
        transport.post.mockResolvedValueOnce({data:{items:[rows[1]],total:1}})
        tick();await flushPromises()
        expect(rowButton(w,'Synthetic A')).toBeUndefined()
        transport.post.mockResolvedValueOnce({data:{items:rows,total:2}})
        window.dispatchEvent(new Event('online'));await flushPromises()
        expect(rowButton(w,'Synthetic A')).toBeTruthy()
        expect(transport.post.mock.calls.filter(([url,p])=>url.endsWith('/folders/inbox/search')&&p.refresh===true)).toHaveLength(3)
    })
    it('read-only Support administrator does not mark shared mail upon opening',async()=>{
        transport.get.mockResolvedValue({data:{text:'Fixture',message_id:'opaque',attachments:[],linked_orders:[],unread:true}})
        const w=current=view(false,false,rows.map(r=>({...r,unread:true})),false,false,true,false,true)
        await flushPromises();await rowButton(w,'Synthetic A').trigger('click');await flushPromises()
        expect(transport.post.mock.calls.some(([url])=>url.endsWith('/read-state'))).toBe(false)
    })
})

describe('Vita operation-scoped uncertainty recovery',()=>{
    const scopedRows=rows.map((r,i)=>({...r,id:String(i+1).repeat(32)}))
    function setup(recoverState='unknown'){
        const sentPayloads:unknown[]=[]
        const recoverStates={state:recoverState,id:'f'.repeat(32),accepted_at:1798267028}
        let sendFails=true
        transport.get.mockImplementation((url:string)=>{
            if(url.includes('/messages/'))return Promise.resolve({data:{text:'Original fixture',message_id:'opaque',attachments:[],linked_orders:[],reply_target:'customer@example.test'}})
            return Promise.resolve({data:{}})
        })
        transport.post.mockImplementation((url:string,request:unknown)=>{
            if(url.endsWith('/outbox/recover'))return Promise.resolve({data:recoverStates})
            if(url.endsWith('/outbox')){
                sentPayloads.push(request)
                return sendFails?Promise.reject(new Error('lost response')):Promise.resolve({data:{id:'f'.repeat(32),status:'queued'}})
            }
            if(url.endsWith('/statuses'))return Promise.resolve({data:{items:{}}})
            return Promise.resolve({data:{items:scopedRows,total:2}})
        })
        return {sentPayloads,recoverStates,enableSend:()=>{sendFails=false}}
    }
    async function beginReply(w:ReturnType<typeof view>,subject='Synthetic A'){
        await rowButton(w,subject).trigger('click');await flushPromises()
        await w.findAll('.exmail-reader-bar button').find(b=>b.text()==='回复')!.trigger('click');await flushPromises()
        await editCompose(w,'Typed private fixture')
        await w.get('.modal form').trigger('submit');await flushPromises()
        await w.findAll('.send-confirm button').find(b=>b.text()==='确认发送')!.trigger('click');await flushPromises()
    }
    it('lost response preserves draft and isolates only original operation, never automatically repeats POST',async()=>{
        const {sentPayloads}=setup()
        const w=current=view(true,false,scopedRows,false,false,true,true)
        await flushPromises()
        await beginReply(w)
        expect(w.text()).toContain('原草稿已保留')
        expect(w.get('.modal .reply-send-preview').text()).toContain('保留的原草稿')
        expect(w.findAll('.modal button').some(b=>b.text()==='原编号重试')).toBe(false)
        expect(sentPayloads).toHaveLength(1)
        await w.findAll('.modalheader button').find(b=>b.text()==='关闭')!.trigger('click')
        await rowButton(w,'Synthetic B').trigger('click');await flushPromises()
        const other=w.findAll('.exmail-reader-bar button').find(b=>b.text()==='回复')!
        expect(other.attributes('disabled')).toBeUndefined()
        await other.trigger('click');await flushPromises()
        expect(w.find('.modal [contenteditable]').exists()).toBe(true)
        await w.findAll('.modalheader button').find(b=>b.text()==='关闭')!.trigger('click')
        await rowButton(w,'Synthetic A').trigger('click');await flushPromises()
        await w.findAll('.exmail-reader-bar button').find(b=>b.text()==='回复')!.trigger('click');await flushPromises()
        expect(w.text()).toContain('结果未核实')
        expect(sentPayloads).toHaveLength(1)
    })
    it('not_claimed permits explicit same frozen payload retry, no automatic resend',async()=>{
        const t=setup('not_claimed')
        const w=current=view(true,false,scopedRows,false,false,true,true);await flushPromises()
        await beginReply(w)
        expect(t.sentPayloads).toHaveLength(1)
        t.enableSend()
        await w.findAll('.modal button').find(b=>b.text()==='原编号重试')!.trigger('click');await flushPromises()
        expect(t.sentPayloads).toHaveLength(2)
        expect(t.sentPayloads[1]).toEqual(t.sentPayloads[0])
    })
    it('exact accepted result clears recovery, does not post twice',async()=>{
        const t=setup('accepted')
        const w=current=view(true,false,scopedRows,false,false,true,true);await flushPromises()
        await beginReply(w)
        expect(t.sentPayloads).toHaveLength(1)
        expect(w.text()).toContain('SMTP 已接受')
        expect(w.find('.modal').exists()).toBe(false)
        expect(w.text()).not.toContain('待核实或失败的发送操作')
    })
    it('refresh persists only opaque metadata and permits fenced cancellation when body unavailable',async()=>{
        const t=setup('not_claimed')
        const w=current=view(true,false,scopedRows,false,false,true,true);await flushPromises();await beginReply(w)
        const stored=sessionStorage.getItem('byl-mail-send-identities-v1:123:fixture')||''
        expect(stored).toContain('reply')
        expect(stored).not.toContain('Typed private fixture')
        expect(stored).not.toContain('customer@example.test')
        w.unmount();current=undefined
        const next=current=view(true,false,scopedRows,false,false,true,true);await flushPromises()
        await next.findAll('button').find(b=>b.text()==='查看原操作')!.trigger('click');await flushPromises()
        expect(next.text()).toContain('不在浏览器存储邮件正文')
        expect(next.findAll('.modal button').some(b=>b.text()==='原编号重试')).toBe(false)
        t.recoverStates.state='cancelled'
        await next.findAll('.modal button').find(b=>b.text()==='取消未登记请求，重新编辑')!.trigger('click');await flushPromises()
        expect(t.sentPayloads).toHaveLength(1)
        expect(next.text()).not.toContain('待核实或失败的发送操作')
    })
    it('confirmed SMTP failure restores a draft for a separately confirmed new attempt',async()=>{
        const t=setup('failed')
        const w=current=view(true,false,scopedRows,false,false,true,true);await flushPromises();await beginReply(w)
        expect(t.sentPayloads).toHaveLength(1)
        expect(w.text()).toContain('发送已明确失败')
        await w.findAll('.modal button').find(b=>b.text()==='恢复编辑失败草稿')!.trigger('click');await flushPromises()
        expect(w.get('.modal [contenteditable]').element).toHaveProperty('textContent','Typed private fixture')
        expect(t.sentPayloads).toHaveLength(1)
        await w.get('.modal form').trigger('submit');await flushPromises()
        t.enableSend()
        await w.findAll('.send-confirm button').find(b=>b.text()==='确认发送')!.trigger('click');await flushPromises()
        expect(t.sentPayloads).toHaveLength(2)
        expect((t.sentPayloads[1] as {idempotency_key:string}).idempotency_key).not.toBe((t.sentPayloads[0] as {idempotency_key:string}).idempotency_key)
    })
    it('local 422 keeps original editable draft without global send lock',async()=>{
        const t=setup()
        const basePost=transport.post.getMockImplementation()!
        transport.post.mockImplementation((url:string,request:unknown)=>url.endsWith('/outbox')?Promise.reject({response:{status:422}}):basePost(url,request))
        const w=current=view(true,false,scopedRows,false,false,true,true);await flushPromises();await beginReply(w)
        expect(w.get('.modal [contenteditable]').element).toHaveProperty('textContent','Typed private fixture')
        expect(w.text()).toContain('请检查填写内容')
        expect(w.text()).not.toContain('待核实或失败的发送操作')
        expect(t.sentPayloads).toHaveLength(0)
    })
})

describe('Unread handling session identity freeze',()=>{
    type FixtureRow=typeof rows[number]&{folder:'inbox';unread:boolean}
    const make=(i:number):FixtureRow=>({id:i.toString(16).padStart(32,'0'),subject:'Unread '+i,from:'fixture@example.test',to:'support@example.test',date_header:'2026-12-26T00:00:00Z',snippet:'fixture',files:0,folder:'inbox',unread:true})
    const tab=(w:ReturnType<typeof view>,name:string)=>w.findAll('button.exmail-tab').find(b=>b.text()===name)!
    const refresh=(w:ReturnType<typeof view>)=>w.findAll('button').find(b=>b.text()==='刷新')!
    function fixture(count=2){
        let archive=Array.from({length:count},(_,i)=>make(i+1));let denied=false
        const listCalls:Record<string,unknown>[]=[]
        transport.get.mockImplementation((url:string)=>{
            if(url.includes('/messages/')){
                const id=url.split('/').at(-1), row=archive.find(r=>r.id===id)
                if(!row)return Promise.reject({response:{status:404}})
                return Promise.resolve({data:{...row,text:'Body '+row.subject,message_id:'opaque',attachments:[],linked_orders:[],reply_target:'fixture@example.test'}})
            }
            return Promise.resolve({data:{state:'idle',completed:0}})
        })
        transport.post.mockImplementation((url:string,data:any)=>{
            if(url.endsWith('/read-state')){
                const id=url.split('/').at(-2)!;archive=archive.map(r=>r.id===id?{...r,unread:!data.read}:r)
                return Promise.resolve({data:{id,unread:!data.read}})
            }
            if(url.endsWith('/bulk-read-state')){
                archive=archive.map(r=>data.ids.includes(r.id)?{...r,unread:!data.read}:r)
                return Promise.resolve({data:{items:Object.fromEntries(data.ids.map((id:string)=>[id,!data.read])),skipped:0}})
            }
            if(url.endsWith('/statuses'))return Promise.resolve({data:{items:Object.fromEntries(archive.map(r=>[r.id,{unread:r.unread}]))}})
            if(url.includes('/folders/')){
                listCalls.push(data)
                if(denied)return Promise.reject({response:{status:403}})
                let matched=archive.filter(r=>data.capture_unread_session?r.unread:data.unread_session_ids?data.unread_session_ids.includes(r.id):true)
                if(data.query)matched=matched.filter(r=>r.subject.toLowerCase().includes(data.query.toLowerCase()))
                if(data.sort==='asc')matched=[...matched].reverse()
                const items=matched.slice(data.page*data.limit,(data.page+1)*data.limit)
                return Promise.resolve({data:{items,total:matched.length,next:(data.page+1)*data.limit<matched.length?data.page+1:null,
                    ...(data.capture_unread_session?{unread_session_ids:matched.map(r=>r.id)}:{})}})
            }
            return Promise.resolve({data:{}})
        })
        return {rows:archive,listCalls,add:(i:number)=>{archive=[make(i),...archive]},remove:(i:number)=>{archive=archive.filter(r=>r.id!==make(i).id)},deny:()=>{denied=true}}
    }
    it('auto-read and manual refresh retain entry rows and active reader; re-entry admits new mail',async()=>{
        const f=fixture();const w=current=view(true,false,f.rows,false,false,true,true);await flushPromises()
        await tab(w,'未读').trigger('click');await flushPromises()
        expect(w.text()).toContain('本次未读处理清单（2 封）已固定')
        await rowButton(w,'Unread 1').trigger('click');await flushPromises()
        expect(w.findAll('.exmail-message-row')).toHaveLength(2)
        expect(w.findAll('.exmail-message-row.read')).toHaveLength(1)
        expect(w.text()).toContain('Body Unread 1')
        expect(f.listCalls.filter(x=>x.capture_unread_session)).toHaveLength(1)
        f.add(3)
        await refresh(w).trigger('click');await flushPromises()
        expect(w.findAll('.exmail-message-row')).toHaveLength(2)
        expect(w.text()).not.toContain('Unread 3')
        expect(w.text()).toContain('Body Unread 1')
        expect(f.listCalls.at(-1)).toMatchObject({unread_session_ids:f.rows.map(x=>x.id),refresh:true,page:0})
        await tab(w,'收件箱').trigger('click');await flushPromises()
        await tab(w,'未读').trigger('click');await flushPromises()
        expect(w.findAll('.exmail-message-row')).toHaveLength(2)
        expect(rowButton(w,'Unread 3')).toBeDefined()
        expect(rowButton(w,'Unread 1')).toBeUndefined()
        expect(f.listCalls.filter(x=>x.capture_unread_session)).toHaveLength(2)
    })
    it('bulk mark read and sort retain the same two IDs and update true badges',async()=>{
        const f=fixture();const w=current=view(true,false,f.rows,false,false,true,true);await flushPromises()
        await tab(w,'未读').trigger('click');await flushPromises()
        await w.get('input[aria-label="选择本页邮件"]').setValue(true)
        await w.findAll('button').find(b=>b.text()==='标为已读')!.trigger('click');await flushPromises()
        expect(transport.post).toHaveBeenCalledWith(base+'/bulk-read-state',{ids:f.rows.map(r=>r.id),read:true})
        expect(w.findAll('.exmail-message-row.read')).toHaveLength(2)
        await w.get('button[aria-label="按时间升序"]').trigger('click');await flushPromises()
        expect(f.listCalls.at(-1)).toMatchObject({sort:'asc',unread_session_ids:f.rows.map(r=>r.id)})
        expect(w.findAll('.exmail-message-row.read')).toHaveLength(2)
    })
    it('pagination and search stay on snapshot even after page-one messages were marked read',async()=>{
        const f=fixture(23);const w=current=view(true,false,f.rows,false,false,true,true);await flushPromises()
        await tab(w,'未读').trigger('click');await flushPromises()
        await rowButton(w,'Unread 1').trigger('click');await flushPromises()
        expect(w.findAll('.exmail-message-row')).toHaveLength(20)
        f.add(24)
        await w.findAll('button').find(b=>b.text()==='下一页')!.trigger('click');await flushPromises()
        expect(f.listCalls.at(-1)).toMatchObject({page:1,unread_session_ids:f.rows.map(r=>r.id)})
        expect(w.findAll('.exmail-message-row')).toHaveLength(3)
        expect(rowButton(w,'Unread 21')).toBeDefined()
        expect(rowButton(w,'Unread 24')).toBeUndefined()
        await w.findAll('button').find(b=>b.text()==='上一页')!.trigger('click');await flushPromises()
        expect(w.findAll('.exmail-message-row')).toHaveLength(20)
        expect(rowButton(w,'Unread 1')).toBeDefined()
        const input=w.get('input[aria-label="搜索邮件"]')
        await input.setValue('Unread 24')
        await w.findAll('button').find(b=>b.text()==='搜索')!.trigger('click');await flushPromises()
        expect(f.listCalls.at(-1)).toMatchObject({query:'Unread 24',unread_session_ids:f.rows.map(r=>r.id)})
        expect(w.findAll('.exmail-message-row')).toHaveLength(0)
    })
    it('silent refresh keeps membership and does not disturb an open reply draft',async()=>{
        const f=fixture();const w=current=view(true,false,f.rows,false,false,true,true);await flushPromises()
        await tab(w,'未读').trigger('click');await flushPromises()
        f.add(3)
        window.dispatchEvent(new Event('online'));await flushPromises()
        expect(f.listCalls.at(-1)).toMatchObject({refresh:true,unread_session_ids:f.rows.map(r=>r.id)})
        expect(w.findAll('.exmail-message-row')).toHaveLength(2)
        await rowButton(w,'Unread 1').trigger('click');await flushPromises()
        await w.findAll('.exmail-reader-bar button').find(b=>b.text()==='回复')!.trigger('click');await flushPromises()
        await editCompose(w,'Draft survives')
        const before=f.listCalls.length
        window.dispatchEvent(new Event('online'));await flushPromises()
        expect(f.listCalls).toHaveLength(before)
        expect(w.get('.modal [contenteditable]').element).toHaveProperty('textContent','Draft survives')
    })
    it('authoritative deletion and revocation remove ghost data rather than pinning content',async()=>{
        const f=fixture();const w=current=view(true,false,f.rows,false,false,true,true);await flushPromises()
        await tab(w,'未读').trigger('click');await flushPromises()
        await rowButton(w,'Unread 1').trigger('click');await flushPromises()
        f.remove(1)
        await refresh(w).trigger('click');await flushPromises()
        expect(w.findAll('.exmail-message-row')).toHaveLength(1)
        expect(w.text()).not.toContain('Body Unread 1')
        f.deny();await refresh(w).trigger('click');await flushPromises()
        expect(w.findAll('.exmail-message-row')).toHaveLength(0)
        expect(w.text()).not.toContain('本次未读处理清单')
    })
})

describe('Mail conversation exact membership reader',()=>{
    const a='1'.repeat(32), b='2'.repeat(32), c='3'.repeat(32), job='4'.repeat(32)
    const sample=[
        {...rows[0],id:a,subject:'First message',folder:'inbox' as const,unread:true,date_header:'2026-12-23T00:00:00Z',sort_at:1797984000},
        {...rows[1],id:b,subject:'Latest incoming',folder:'inbox' as const,unread:true,date_header:'2026-12-25T00:00:00Z',sort_at:1798156800,files:1},
        {...rows[0],id:c,subject:'Same order unrelated',folder:'inbox' as const,unread:true,date_header:'2026-12-24T00:00:00Z',sort_at:1798070400},
    ]
    function fixture(outgoing=false,related=false){
        const calls:string[]=[];let denied=false
        const receipt={id:'reply:'+job,job_id:job,source_id:b,folder:'sent',state:'accepted',accepted_at:1798160000,sort_at:1798160000,subject:'已发回复'}
        transport.post.mockImplementation((url:string,data:any)=>{
            if(url.endsWith('/conversation')){
                calls.push(url)
                if(denied)return Promise.reject({response:{status:403}})
                const id=url.split('/').at(-2)
                const matches=id===c?[sample[2]]:[sample[1],sample[0]]
                return Promise.resolve({data:{items:matches,member_ids:matches.map(r=>r.id),total:matches.length,next:null,outgoing:outgoing&&id!==c?[receipt]:[],related:related&&id!==c?[{...sample[2],relation:['order']}]:[],complete:true}})
            }
            if(url.endsWith('/read-state'))return Promise.resolve({data:{id:url.split('/').at(-2),unread:!data.read}})
            if(url.endsWith('/statuses'))return Promise.resolve({data:{items:{}}})
            if(url.includes('/folders/'))return Promise.resolve({data:{items:sample,total:3,next:null}})
            return Promise.resolve({data:{}})
        })
        transport.get.mockImplementation((url:string)=>{
            if(url.endsWith('/outbox/'+job))return Promise.resolve({data:{id:job,state:'accepted',accepted_at:1798160000,subject:'Sent confirmation',text:'Confirmed sent body',to:'fixture@example.test'}})
            if(url.includes('/messages/')){
                const id=url.split('/').at(-1),row=sample.find(r=>r.id===id)
                if(!row)return Promise.reject({response:{status:404}})
                return Promise.resolve({data:{...row,text:'BODY '+row.subject,reply_target:'fixture@example.test',message_id:'<fixture@example.test>',attachments:id===b?[{part:3,name:'receipt.pdf'}]:[],linked_orders:[]}})
            }
            return Promise.resolve({data:{state:'idle',completed:0}})
        })
        return {calls,deny:()=>{denied=true},accept:()=>{outgoing=true}}
    }
    it('expands latest card by default, keeps old card collapsed, and does not mark the other card read',async()=>{
        fixture();const w=current=view(true,false,sample,false,false,true,true,false,true);await flushPromises()
        await rowButton(w,'First message').trigger('click');await flushPromises()
        expect(w.findAll('.conversation-card')).toHaveLength(2)
        expect(w.findAll('.conversation-card').at(-1)!.text()).toContain('Latest incoming')
        expect(w.findAll('.conversation-card').at(-1)!.text()).toContain('BODY Latest incoming')
        expect(w.findAll('.conversation-card')[0].text()).not.toContain('BODY First message')
        expect(w.get('.conversation-card a[download]').attributes('href')).toBe(base+'/messages/'+b+'/attachments/3')
        expect(transport.post.mock.calls.filter(([url])=>String(url).endsWith('/read-state')).map(([url])=>url)).toEqual([base+'/messages/'+a+'/read-state'])
        await w.findAll('.conversation-toggle')[0].trigger('click');await flushPromises()
        expect(w.findAll('.conversation-card')[0].text()).toContain('BODY First message')
        expect(transport.post.mock.calls.filter(([url])=>String(url).endsWith('/read-state'))).toHaveLength(1)
        expect(transport.post.mock.calls.some(([url])=>String(url).endsWith('/outbox'))).toBe(false)
    })
    it('top reply selects the latest verified incoming message; drafting does not submit',async()=>{
        fixture();const w=current=view(true,false,sample,false,false,true,true,false,true);await flushPromises()
        await rowButton(w,'First message').trigger('click');await flushPromises()
        await w.findAll('.exmail-reader-bar button').find(x=>x.text()==='回复')!.trigger('click');await flushPromises()
        expect(w.get('.modal').text()).toContain('回复')
        expect(w.findAll('.modal input').some(x=>(x.element as HTMLInputElement).value==='Re: Latest incoming')).toBe(true)
        expect(transport.post.mock.calls.some(([url])=>String(url).endsWith('/outbox'))).toBe(false)
    })
    it('accepted receipt appears as its own newest card, with no fake send or read mark',async()=>{
        fixture(true);const w=current=view(true,false,sample,false,false,true,true,false,true);await flushPromises()
        await rowButton(w,'First message').trigger('click');await flushPromises()
        expect(w.findAll('.conversation-card')).toHaveLength(3)
        expect(w.findAll('.conversation-card').at(-1)!.text()).toContain('Confirmed sent body')
        expect(w.findAll('.conversation-card').at(-1)!.text()).toContain('SMTP 已接受')
        expect(transport.get).toHaveBeenCalledWith(base+'/outbox/'+job,expect.anything())
        expect(transport.post.mock.calls.filter(([url])=>String(url).endsWith('/read-state'))).toHaveLength(1)
    })
    it('separates unrelated search results from verified conversation and preserves ACL denial',async()=>{
        const f=fixture();const w=current=view(true,false,sample,false,false,true,true,false,true);await flushPromises()
        await w.get('input[aria-label="搜索邮件"]').setValue('41946')
        await w.findAll('button').find(x=>x.text()==='搜索')!.trigger('click');await flushPromises()
        await rowButton(w,'First message').trigger('click');await flushPromises()
        expect(w.findAll('[aria-label="邮件会话"] .conversation-card')).toHaveLength(2)
        expect(w.findAll('[aria-label="相关邮件卡片"] .conversation-card')).toHaveLength(1)
        expect(w.text()).toContain('当前搜索的其他邮件（1 封，未确认为同一会话）')
        expect(w.findAll('[aria-label="邮件会话"] .conversation-card').some(r=>r.text().includes('Same order unrelated'))).toBe(false)
        await w.get('[aria-label="相关邮件卡片"] .conversation-toggle').trigger('click');await flushPromises()
        expect(w.get('[aria-label="相关邮件卡片"]').text()).toContain('BODY Same order unrelated')
        expect(transport.post.mock.calls.filter(([url])=>String(url).endsWith('/read-state'))).toHaveLength(1)
        f.deny()
        await rowButton(w,'Same order unrelated').trigger('click');await flushPromises()
        expect(w.findAll('.conversation-card')).toHaveLength(0)
        expect(w.text()).not.toContain('BODY First message')
    })
    it('renders an exact order-linked related item in its own auxiliary section',async()=>{
        fixture(false,true);const w=current=view(true,false,sample,false,false,true,true,false,true);await flushPromises()
        await w.get('input[aria-label="搜索邮件"]').setValue('41946')
        await w.findAll('button').find(x=>x.text()==='搜索')!.trigger('click');await flushPromises()
        await rowButton(w,'First message').trigger('click');await flushPromises()
        expect(w.findAll('[aria-label="邮件会话"] .conversation-card')).toHaveLength(2)
        expect(w.findAll('[aria-label="相关邮件卡片"] .conversation-card')).toHaveLength(1)
        expect(w.text()).toContain('已关联订单或工单的其他邮件（1 封，不属于本会话）')
        expect(w.text()).not.toContain('当前搜索的其他邮件（1 封')
        expect(w.findAll('[aria-label="邮件会话"] .conversation-card').some(r=>r.text().includes('Same order unrelated'))).toBe(false)
    })
    it('new accepted reply appears on explicit conversation refresh, without changing the original read operation',async()=>{
        const f=fixture();const w=current=view(true,false,sample,false,false,true,true,false,true);await flushPromises()
        await rowButton(w,'First message').trigger('click');await flushPromises()
        expect(w.findAll('.conversation-card')).toHaveLength(2)
        f.accept()
        await w.findAll('button').find(x=>x.text()==='刷新会话')!.trigger('click');await flushPromises()
        expect(w.findAll('.conversation-card')).toHaveLength(3)
        expect(w.findAll('.conversation-card').at(-1)!.text()).toContain('Confirmed sent body')
        expect(transport.post.mock.calls.filter(([url])=>String(url).endsWith('/read-state'))).toHaveLength(1)
        expect(transport.post.mock.calls.some(([url])=>String(url).endsWith('/outbox'))).toBe(false)
    })
})

describe('Exact customer mailbox communication view',()=>{
    const a='1'.repeat(32), b='2'.repeat(32), c='3'.repeat(32), sent='4'.repeat(32), job='5'.repeat(32)
    const buyer='Buyer@example.test',second='Second@example.test'
    const sample=[
        {...rows[0],id:a,subject:'Order one original',from:buyer,folder:'inbox' as const,unread:true,date_header:'2026-12-23T00:00:00Z',sort_at:1797984000},
        {...rows[1],id:b,subject:'Order two newer',from:buyer,folder:'inbox' as const,unread:true,date_header:'2026-12-25T00:00:00Z',sort_at:1798156800},
        {...rows[0],id:c,subject:'Other customer',from:second,folder:'inbox' as const,unread:true},
        {...rows[0],id:sent,subject:'Archived outgoing',to:buyer,from:'support@example.test',folder:'sent' as const,unread:false,sort_at:1798070400}
    ]
    const outboxRow={id:job,subject:'Actual accepted sent',from:'vita@beyourlover.com',to:buyer+', '+second,recipient_addresses:[buyer,second],
        date_header:'2026-12-25T01:00:00Z',snippet:'',files:0,state:'accepted',accepted_at:1798160000,text:'Confirmed outgoing body'}
    const order1={id:11,number:'WEB-ONE'},order2={id:22,number:'WEB-TWO'}
    function fixture(){
        let denied=false;const calls:any[]=[]
        transport.post.mockImplementation((url:string,data:any)=>{
            if(url.endsWith('/customer-communication')){
                calls.push(data)
                if(denied)return Promise.reject({response:{status:403}})
                if(!data.address)return Promise.resolve({data:{choices:data.kind==='receipt'?[buyer,second]:[buyer],items:[],member_ids:[],all_member_ids:[],outgoing:[],order_options:[],complete:true}})
                const matches=data.address===second?[sample[2]]:data.order_id===11?[{...sample[0],orders:[order1]}]:
                    [{...sample[1],orders:[order2]},{...sample[3],orders:[]},{...sample[0],orders:[order1]}]
                const outgoing={id:'reply:'+job,job_id:job,folder:'sent',state:'accepted',accepted_at:1798160000,sort_at:1798160000,subject:'Actual accepted sent',to:outboxRow.to,orders:[order1]}
                return Promise.resolve({data:{choices:data.kind==='receipt'?[buyer,second]:[buyer],address:data.address,items:matches,
                    member_ids:matches.map(r=>r.id),all_member_ids:data.address===second?[c]:[a,b,sent],outgoing:[outgoing],total:matches.length,next:null,order_options:[order1,order2],complete:true,sender_recent_only:true}})
            }
            if(url.endsWith('/conversation')){
                const id=url.split('/').at(-2),row=sample.find(r=>r.id===id)!
                return Promise.resolve({data:{items:[row],member_ids:[id],outgoing:[],related:[],complete:true,next:null}})
            }
            if(url.endsWith('/read-state'))return Promise.resolve({data:{id:url.split('/').at(-2),unread:!data.read}})
            if(url.endsWith('/statuses'))return Promise.resolve({data:{items:{}}})
            if(url.includes('/folders/'))return Promise.resolve({data:{items:sample,total:sample.length,next:null}})
            return Promise.resolve({data:{}})
        })
        transport.get.mockImplementation((url:string)=>{
            if(url.endsWith('/outbox'))return Promise.resolve({data:{items:[outboxRow],next:null}})
            if(url.endsWith('/outbox/'+job))return Promise.resolve({data:outboxRow})
            if(url.includes('/messages/')){
                const id=url.split('/').at(-1),row=sample.find(r=>r.id===id)
                if(!row)return Promise.reject({response:{status:404}})
                return Promise.resolve({data:{...row,text:'BODY '+row.subject,message_id:'<fixture@example.test>',reply_target:buyer,attachments:[],linked_orders:[]}})
            }
            return Promise.resolve({data:{state:'idle',completed:0}})
        })
        return {calls,deny:()=>{denied=true}}
    }
    const customerTab=(w:ReturnType<typeof view>)=>w.findAll('button').find(x=>x.text()==='客户沟通（按邮箱）')!
    it('opens customer history directly from any incoming without search, two orders and actual sent receipt, exact selected reply',async()=>{
        const f=fixture();const w=current=view(true,false,sample,false,false,true,true,false,true,true);await flushPromises()
        await rowButton(w,'Order one original').trigger('click');await flushPromises()
        await customerTab(w).trigger('click');await flushPromises()
        expect(f.calls).toEqual([{kind:'archive',page:0},{kind:'archive',page:0,address:buyer}])
        const timeline=w.get('[aria-label="客户往来邮件"]')
        expect(timeline.findAll('.conversation-card')).toHaveLength(4)
        expect(timeline.text()).toContain('WEB-ONE');expect(timeline.text()).toContain('WEB-TWO')
        expect(timeline.text()).toContain('Confirmed outgoing body')
        expect(timeline.text()).not.toContain('Other customer')
        expect(transport.post.mock.calls.filter(([url])=>String(url).endsWith('/read-state'))).toHaveLength(1)
        // Default reply in customer mode keeps the original selected mail,
        // not the newer mail from another order.
        await w.findAll('.exmail-reader-bar button').find(x=>x.text()==='回复')!.trigger('click');await flushPromises()
        expect(w.findAll('.modal input').some(x=>(x.element as HTMLInputElement).value==='Re: Order one original')).toBe(true)
        expect(transport.post.mock.calls.some(([url])=>String(url).endsWith('/outbox'))).toBe(false)
    })
    it('filters only explicit linked order, and switches back to original RFC reading',async()=>{
        const f=fixture();const w=current=view(true,false,sample,false,false,true,true,false,true,true);await flushPromises()
        await rowButton(w,'Order one original').trigger('click');await flushPromises()
        await customerTab(w).trigger('click');await flushPromises()
        await w.get('select[aria-label="客户沟通订单筛选"]').setValue('11');await flushPromises()
        expect(f.calls.at(-1)).toEqual({kind:'archive',page:0,address:buyer,order_id:11})
        expect(w.get('[aria-label="客户往来邮件"]').findAll('.conversation-card')).toHaveLength(2)
        expect(w.get('[aria-label="客户往来邮件"]').text()).not.toContain('Order two newer')
        await w.findAll('button').find(x=>x.text()==='邮件会话（回复链）')!.trigger('click');await flushPromises()
        expect(w.find('[aria-label="客户往来邮件"]').exists()).toBe(false)
        expect(w.text()).toContain('BODY Order one original')
    })
    it('accepted sent anchor requires explicit choice for multiple To recipients',async()=>{
        const f=fixture();const w=current=view(true,false,sample,false,false,true,true,false,true,true);await flushPromises()
        await w.findAll('button.exmail-tab').find(x=>x.text()==='已发送')!.trigger('click');await flushPromises()
        await rowButton(w,'Actual accepted sent').trigger('click');await flushPromises()
        await customerTab(w).trigger('click');await flushPromises()
        expect(f.calls).toEqual([{kind:'receipt',page:0}])
        expect(w.find('[aria-label="客户往来邮件"]').exists()).toBe(false)
        await w.get('[aria-label="选择明确客户邮箱"]').findAll('button').find(x=>x.text()===second)!.trigger('click');await flushPromises()
        expect(f.calls.at(-1)).toEqual({kind:'receipt',page:0,address:second})
        expect(w.get('[aria-label="客户往来邮件"]').text()).toContain('Other customer')
        expect(transport.post.mock.calls.filter(([url])=>String(url).endsWith('/read-state'))).toHaveLength(0)
    })
    it('denied customer scope removes active data without a real read-state mutation of any other mail',async()=>{
        const f=fixture();const w=current=view(true,false,sample,false,false,true,true,false,true,true);await flushPromises()
        await rowButton(w,'Order one original').trigger('click');await flushPromises()
        f.deny();await customerTab(w).trigger('click');await flushPromises()
        expect(w.find('[aria-label="客户往来邮件"]').exists()).toBe(false)
        expect(w.text()).not.toContain('BODY Order one original')
        expect(w.findAll('.exmail-message-row')).toHaveLength(0)
    })
    it('search context keeps other customer identities separately expandable alongside exact customer history',async()=>{
        fixture();const w=current=view(true,false,sample,false,false,true,true,false,true,true);await flushPromises()
        await w.get('input[aria-label="搜索邮件"]').setValue('41946')
        await w.findAll('button').find(x=>x.text()==='搜索')!.trigger('click');await flushPromises()
        await rowButton(w,'Order one original').trigger('click');await flushPromises()
        await customerTab(w).trigger('click');await flushPromises()
        expect(w.get('[aria-label="客户往来邮件"]').text()).not.toContain('Other customer')
        const related=w.get('[aria-label="相关邮件卡片"]')
        expect(related.findAll('.conversation-card')).toHaveLength(1)
        expect(related.text()).toContain('Other customer')
        await related.get('.conversation-toggle').trigger('click');await flushPromises()
        expect(related.text()).toContain('BODY Other customer')
        expect(transport.post.mock.calls.filter(([url])=>String(url).endsWith('/read-state'))).toHaveLength(1)
        await w.get('select[aria-label="客户沟通订单筛选"]').setValue('11');await flushPromises()
        expect(w.get('[aria-label="相关邮件卡片"]').findAll('.conversation-card')).toHaveLength(1)
        expect(w.get('[aria-label="相关邮件卡片"]').text()).not.toContain('Order two newer')
    })
})

async function editCompose(w:any,text:string){const el=w.get('.modal [contenteditable]');el.element.textContent=text;await el.trigger('input')}

describe('independent inbox and sent sync receipts',()=>{
    const syncButton=(w:ReturnType<typeof view>)=>w.findAll('button').find(b=>b.text().includes('同步邮件'))!
    it('keeps accepted inbox and verifies interrupted sent without resubmitting either',async()=>{
        let readback=false
        transport.get.mockImplementation((url:string)=>Promise.resolve({data:url.includes('/sync/')?
            {state:'idle',requested:readback?21:11,completed:readback?22:12}:{tags:[],marks:{}}}))
        const w=current=view(false,false,[],false,false,false)
        await flushPromises()
        transport.post.mockClear()
        transport.post.mockImplementation((url:string)=>{
            if(url.endsWith('/sync/inbox'))return Promise.resolve({status:202,data:{state:'queued',requested:20,completed:12}})
            if(url.endsWith('/sync/sent')){readback=true;return Promise.reject(Error('client disconnected'))}
            return Promise.resolve({data:{items:[],total:0,tags:[],marks:{}}})
        })
        await syncButton(w).trigger('click');await flushPromises()
        expect(transport.post.mock.calls.filter(([url])=>url.includes('/sync/'))).toEqual([[base+'/sync/inbox',{}],[base+'/sync/sent',{}]])
        expect(transport.get.mock.calls.filter(([url])=>url===base+'/sync/sent').length).toBeGreaterThan(1)
        expect(w.text()).not.toContain('操作未完成，请刷新后核实结果')
        expect(w.text()).not.toContain('请求回执未确认')
    })
    it('does not label an old idle status as accepted after a lost response',async()=>{
        transport.get.mockImplementation((url:string)=>Promise.resolve({data:url.includes('/sync/')?{state:'idle',requested:11,completed:12}:{tags:[],marks:{}}}))
        const w=current=view(false,false,[],false,false,false)
        await flushPromises()
        transport.post.mockClear()
        transport.post.mockImplementation((url:string)=>{
            if(url.endsWith('/sync/inbox'))return Promise.reject(Error('client disconnected'))
            if(url.endsWith('/sync/sent'))return Promise.resolve({status:202,data:{state:'queued',requested:20,completed:12}})
            return Promise.resolve({data:{items:[],total:0,tags:[],marks:{}}})
        })
        await syncButton(w).trigger('click'); await flushPromises()
        expect(transport.post.mock.calls.filter(([url])=>url.includes('/sync/'))).toEqual([[base+'/sync/inbox',{}],[base+'/sync/sent',{}]])
        expect(w.text()).toContain('收件箱：请求回执未确认')
        expect(w.text()).not.toContain('操作未完成，请刷新后核实结果')
    })
})
