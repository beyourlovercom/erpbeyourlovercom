import { describe, expect, it } from 'vitest'
import { appendMailQuote, makeMailQuote, mailSnippet } from './mailWorkspacePresentation'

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
    it('bounds Unicode bytes without dropping the draft', () => {
        const quote = makeMailQuote('', '', '😀'.repeat(40_000))
        expect(quote).toContain('其余引用已省略')
        expect(quote).not.toContain('\uFFFD')
        expect(new TextEncoder().encode(quote).length).toBeLessThan(30_100)
        expect(() => appendMailQuote('中'.repeat(85_000), '')).toThrow('超过 250 KB')
    })
})
