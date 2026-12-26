// @vitest-environment jsdom
import { describe, it, expect } from 'vitest'
import { buildOutgoingMail, safeForwardRichQuote } from './mailOutgoingHtml'
import { makeMailQuote, mailForwardAttribution } from './mailWorkspacePresentation'
const who='Author <sender@example.test>', date='2026-12-25 01:00', subject='Source <subject>'
const header=mailForwardAttribution(who,date,subject)
const make=(text:string,rich='')=>buildOutgoingMail('My note',makeMailQuote(who,date,text,header),rich,header,{html:'<b>Vita Signature</b>',text:'Vita Signature'},true)
describe('Vita rich forward formatting',()=>{
    it('renders plain originals as escaped HTML without generated quote markers',()=>{
        const result=make('Hello & <world>\r\n\r\nNext https://example.test/a?x=1&y=2')
        expect(result.html).toContain('<blockquote>')
        expect(result.html).toContain('From: Author &lt;sender@example.test&gt;')
        expect(result.html).toContain('Date: 2026-12-25 01:00')
        expect(result.html).toContain('Subject: Source &lt;subject&gt;')
        expect(result.html).toContain('Hello &amp; &lt;world&gt;<br><br>Next')
        expect(result.html).not.toContain('&gt; Hello')
        expect(result.html).toContain('href="https://example.test/a?x=1&amp;y=2"')
        expect(result.html).toContain('<b>Vita Signature</b>')
        expect(result.plain).toContain('> Hello & <world>\n>\n> Next')
    })
    it('preserves real source > characters, multiline data, and quote-only forwarding',()=>{
        const q=makeMailQuote(who,date,'> literal\nNormal',header)
        const result=buildOutgoingMail('',q,'',header,'',true)
        expect(result.html).toContain('&gt; literal<br>Normal')
        expect(result.html).not.toContain('&gt; &gt; literal')
        expect(result.plain).toContain('> > literal\n> Normal')
        expect(result.html).not.toContain('&gt; Normal')
    })
    it('preserves safe tables and links but excludes trackers, active content and hostile attributes',()=>{
        const html='<table style="border:1px solid black;background-image:url(https://track.example/x)" onclick="evil()"><tr><td><b>Real source</b><a href="https://example.test/path">Useful</a><a href="javascript:evil()">Bad</a><script>evil()</script><svg><script>evil()</script></svg><img src="https://track.example/pixel"></td></tr></table>'
        const result=make('fallback',html)
        expect(result.html).toContain('<table style="border:1px solid black">')
        expect(result.html).toContain('<b>Real source</b>')
        expect(result.html).toContain('href="https://example.test/path"')
        for(const value of ['track.example','javascript:','onclick','<script','<svg','evil()'])expect(result.html).not.toContain(value)
        expect(result.plain).toContain('> fallback')
    })
    it('falls back to the original plain body when rich projection is unusable',()=>{
        expect(make('Fallback original','<script>discard()</script>').html).toContain('Fallback original')
        expect(make('Fallback original','<script>discard()</script>').html).not.toContain('discard()')
        expect(safeForwardRichQuote('<a href="https://u:p@example.test">text</a>')).toBe('<span>text</span>')
        expect(make('Available plain','<p>'+('Rich '.repeat(60_000))+'</p>').html).toContain('Available plain')
        expect(()=>buildOutgoingMail('Note','','<script>discard()</script>',header,'',true)).toThrow('原邮件没有可用')
    })
})
