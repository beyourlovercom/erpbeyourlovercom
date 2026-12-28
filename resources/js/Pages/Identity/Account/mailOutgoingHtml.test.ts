import {describe,it,expect} from 'vitest'
import {buildOutgoingMail,safeForwardRichQuote} from './mailOutgoingHtml'
import {makeMailQuote,mailForwardAttribution} from './mailWorkspacePresentation'
import {signatureIconData,signatureIconCid,permittedRemoteImage} from './mailSignatureImages'
describe('complete safe outgoing quote',()=>{
    const attr=mailForwardAttribution('Sender <from@example.test>','2026-12-26','Subject','to@example.test')
    it('preserves source To/From/date and clean HTML quote from ordinary plain source',()=>{
        const q=makeMailQuote('','','First\n> literal source\nhttps://cdn.example.com/private?a=1',attr)
        const result=buildOutgoingMail('',q,'',attr,'',true)
        expect(result.plain).toContain('> First\n> > literal source')
        expect(result.html).toContain('From: Sender')
        expect(result.html).toContain('To: to@example.test')
        expect(result.html).toContain('First<br>&gt; literal source')
        expect(result.html).not.toContain('&gt; First')
        expect(result.html).not.toContain('<a href=')
    })
    it('retains actual rich table and exact static brand, blocks arbitrary image/links',()=>{
        const src='<table><tr><td style="color:red">Original</td></tr></table><img src="'+signatureIconData('email-icon01.png')+'"><img src="https://cdn.example.com/track.png"><span data-byl-remote-image="https://cdn.example.com/private?p=secret">External</span><a href="https://cdn.example.com/secret">Text</a>'
        const r=buildOutgoingMail('Reply',makeMailQuote('','','Original',attr),src,attr)
        expect(r.html).toContain('<table>')
        expect(r.html).toContain('style="color:red"')
        expect(r.html).toContain(signatureIconCid('email-icon01.png'))
        expect(r.html).not.toContain('cdn.example.com')
        expect(r.html).toContain('Text')
        expect(safeForwardRichQuote('<script>alert(1)</script><p>ok</p>')).toBe('<p>ok</p>')
    })
    it('validates no private address, insecure scheme, credentials or arbitrary port',()=>{
        for(const u of ['http://example.com/x','https://127.0.0.1/a','https://host.local/a','https://name:pass@example.com/x','https://example.com:8443/x'])expect(permittedRemoteImage(u)).toBeUndefined()
        expect(permittedRemoteImage('https://cdn.example.com/picture.png')).toBeTruthy()
    })
})
