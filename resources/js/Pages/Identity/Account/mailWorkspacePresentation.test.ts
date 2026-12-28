import { describe, expect, it } from 'vitest'
import { appendMailQuote, makeMailQuote, mailSenderPresentation, mailSnippet } from './mailWorkspacePresentation'

describe('MailWorkspace plaintext presentation', () => {
    it('uses the first nonblank line without HTML or entity interpretation', () => {
        expect(mailSnippet('\n About &lt;code&gt; \r\n Second line')).toBe('About &lt;code&gt;')
    })
    it('makes an inert text quote and preserves intentional syntax', () => {
        const quote = makeMailQuote('Staff <fixture@example.test>', 'UTC 01:02', 'Text &nbsp;\r\n\r\nLiteral <code>')
        expect(quote).toBe('UTC 01:02，Staff <fixture@example.test> 写道：\n> Text &nbsp;\n>\n> Literal <code>')
        expect(appendMailQuote('My response', quote)).toBe('My response\n\n' + quote)
        expect(appendMailQuote('   ', quote)).toBe('   ')
        expect(appendMailQuote('My response', '')).toBe('My response')
    })
    it('preserves full Unicode source and rejects an over-limit draft', () => {
        const quote = makeMailQuote('', '', '😀'.repeat(40_000))
        expect(quote).toContain('😀'.repeat(40_000))
        expect(quote).not.toContain('\uFFFD')
        expect(new TextEncoder().encode(quote).length).toBeGreaterThan(160_000)
        expect(()=>appendMailQuote('x',makeMailQuote('','','😀'.repeat(70_000)))).toThrow('超过 250 KB')
        expect(() => appendMailQuote('中'.repeat(85_000), '')).toThrow('超过 250 KB')
    })
})

describe('mail sender identity presentation', () => {
    const support = { address: 'support@beyourlover.com', enabled: true, send: true, support_readonly: true }
    it('shows compose and receipt history only for an enabled attested Vita identity', () => {
        expect(mailSenderPresentation(support)).toMatchObject({ write: false, forward: false, showOutbox: false })
        expect(mailSenderPresentation({ ...support, send_address: 'andy@beyourlover.com' })).toMatchObject({ write: false, showOutbox: false })
        const vita = { ...support, send_address: 'vita@beyourlover.com' }
        expect(mailSenderPresentation(vita)).toMatchObject({ write: true, showOutbox: true, forward: true, address: 'vita@beyourlover.com' })
        expect(mailSenderPresentation({ ...vita, send: false })).toMatchObject({ write: false, showOutbox: false })
    })
    it('keeps the existing personal mailbox behavior', () => {
        expect(mailSenderPresentation({ address: 'andy@beyourlover.com', enabled: true, send: true }))
            .toMatchObject({ write: true, forward: true, showOutbox: true, address: 'andy@beyourlover.com' })
    })
})
