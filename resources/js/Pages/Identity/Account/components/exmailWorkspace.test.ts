import { afterEach, describe, expect, it } from 'vitest'
import { createApp, h, nextTick, reactive, type App } from 'vue'
import ExmailWorkspace from './ExmailWorkspace.vue'
import { exmailGroups, safeExmailAttachment, type ExmailAction, type ExmailWorkspaceProps } from './exmailWorkspaceTypes'

const row = { id: 'fixture-1', subject: 'Synthetic ticket', person: 'Fixture', day: '12月18日', unread: null, starred: null, snippet: 'Only this fixture line' }
let app: App | undefined
let host: HTMLElement | undefined
afterEach(() => {
    app?.unmount()
    host?.remove()
    app = undefined
    host = undefined
})
function mount(overrides: Partial<ExmailWorkspaceProps> = {}) {
    host = document.createElement('div')
    document.body.append(host)
    const action: ExmailAction[] = []
    const opened: string[] = []
    const props = reactive<ExmailWorkspaceProps>({ title: 'Test mailbox', folder: 'inbox', folders: [{ id:'inbox', label:'收件箱' }], rows: [row], ...overrides })
    app = createApp({
        render: () => h(ExmailWorkspace, { ...props, onAction: value => action.push(value), onOpen: id => opened.push(id) }),
    })
    app.mount(host)
    const root = host
    const button = (label: string) => [...root.querySelectorAll('button')].find(b => b.textContent?.trim() === label)!
    return { root, button, action, opened, props }
}

describe('Exmail V1.5 shared workspace', () => {
    it('does not invent read, star, count or remote-action capability', async () => {
        const view = mount({ capabilities: { ai: true } })
        expect(view.root.querySelector('.exmail-message-row')?.classList.contains('unread')).toBe(false)
        expect(view.root.querySelector('[title="未提供读取状态"]')).not.toBeNull()
        expect(view.root.textContent).not.toContain('未读 0')
        expect(view.button('＋ 写邮件').disabled).toBe(true)
        view.button('＋ 写邮件').click()
        expect(view.action).toEqual([])
        view.root.querySelector<HTMLButtonElement>('.exmail-mailtap')!.click()
        await nextTick()
        expect(view.opened).toEqual([row.id])
        view.props.activeId = row.id
        view.props.message = { ...row, body: null }
        await nextTick()
        expect(view.root.textContent).toContain('此入口未提供正文，请到企业邮箱查看')
        expect(view.button('AI 回复').disabled).toBe(true)
        expect(view.button('连订单').disabled).toBe(true)
        expect(view.button('转工单').disabled).toBe(true)
        expect(view.button('连订单').closest('details')).toBeNull()
        expect(view.button('转工单').closest('details')).toBeNull()
    })

    it('hands off real commands by message ID but renders body/quote as inert text', async () => {
        const view = mount({ capabilities: { compose: true, reply: true, order: true, ticket: true }, activeId: row.id,
            message: { ...row, body: '<img src=bad>', quote: { text: '<script>fixture</script>' }, attachments: [
                { id: 'safe', label: 'fixture.pdf', href:'/scoped/file' },
                { id: 'unsafe', label: 'unsafe.pdf', href:'https://example.invalid/file' },
            ] } })
        view.button('＋ 写邮件').click()
        view.root.querySelector<HTMLButtonElement>('.exmail-mailtap')!.click()
        await nextTick()
        view.button('回复').click()
        view.button('连订单').click()
        view.button('转工单').click()
        expect(view.action).toEqual([{ kind: 'compose' }, { kind: 'reply', messageId: row.id }, { kind:'order',messageId:row.id }, { kind:'ticket',messageId:row.id }])
        expect(view.root.querySelector('img,script')).toBeNull()
        expect(view.root.querySelector('[href="/scoped/file"]')).not.toBeNull()
        expect(view.root.querySelector('[href^="https:"]')).toBeNull()
        view.button('···').click()
        await nextTick()
        expect(view.root.querySelector('blockquote')?.textContent).toContain('<script>fixture</script>')
        expect(view.root.querySelector('script')).toBeNull()
    })

    it('restores fullscreen scrolling on Escape and keeps selection page-scoped', async () => {
        document.body.style.overflow = 'auto'
        const view = mount({ canSelect: true, capabilities: { bulkRead: true }, pageText: '第 1 页' })
        const select = view.root.querySelector<HTMLInputElement>('[aria-label="选择本页邮件"]')!
        select.click()
        await nextTick()
        view.button('标为已读').click()
        expect(view.action[0]).toEqual({ kind:'bulkRead', ids:[row.id] })
        view.props.pageText = '第 2 页'
        await nextTick()
        expect(select.checked).toBe(false)
        view.root.querySelector<HTMLButtonElement>('[aria-label="邮件全屏"]')!.click()
        await nextTick()
        expect(view.root.querySelector('.exmail-full')).not.toBeNull()
        expect(document.body.style.overflow).toBe('hidden')
        document.dispatchEvent(new KeyboardEvent('keydown',{key:'Escape',bubbles:true}))
        await nextTick()
        expect(view.root.querySelector('.exmail-full')).toBeNull()
        expect(document.body.style.overflow).toBe('auto')
        document.body.style.overflow = ''
    })

    it('uses scoped hex-only label colors in the list and reading pane', async () => {
        const labels = [{text:'Preset gold',color:'#885610'},{text:'Reject style injection',color:'red;background:lime'}]
        const tagged = { ...row, labels }
        const view = mount({ rows: [tagged], activeId: row.id, message: { ...tagged, body:'Synthetic' } })
        view.root.querySelector<HTMLButtonElement>('.exmail-mailtap')!.click()
        await nextTick()
        for (const pane of ['.exmail-scroll', '.exmail-readscroll']) {
            const [gold, rejected] = [...view.root.querySelectorAll<HTMLElement>(pane+' .exmail-label')]
            expect(gold.style.getPropertyValue('--ex-label-color')).toBe('#885610')
            expect(rejected.hasAttribute('style')).toBe(false)
        }
    })

    it('groups exclusively provided rows and allows only path-rooted attachment links', () => {
        expect(exmailGroups([row, { ...row, id:'2' }, { ...row, id:'3', day: null }]).map(g => [g.label,g.rows.length]))
            .toEqual([['12月18日',2],['日期未知',1]])
        expect(safeExmailAttachment('/account/fixture')).toBe('/account/fixture')
        for (const bad of ['//other.invalid/file','/\\other.invalid','javascript:fixture','https://other.invalid']) {
            expect(safeExmailAttachment(bad)).toBeUndefined()
        }
    })
})
