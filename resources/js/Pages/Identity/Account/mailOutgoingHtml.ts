import { appendMailQuote } from './mailWorkspacePresentation'

const escape = (s:string) => s.replaceAll('&','&amp;').replaceAll('<','&lt;').replaceAll('>','&gt;').replaceAll('"','&quot;').replaceAll("'",'&#x27;')
export function textHtmlInline(text:string):string {
    // Only deliberate literal http(s) URLs in typed text become links.
    const out=text.replace(/\r\n?/g,'\n').split(/(https?:\/\/[^\s<>"']+)/gi).map((part,i)=>{
        if(i%2===0)return escape(part).replaceAll('\n','<br>')
        try {
            const url=new URL(part)
            if(part.length<=2048 && ['http:','https:'].includes(url.protocol) && !url.username && !url.password && !part.includes('\\')) {
                return '<a href="'+escape(part)+'">'+escape(part)+'</a>'
            }
        }catch{/* display as text */}
        return escape(part)
    }).join('')
    return out
}
export function textHtmlBlock(text:string):string {
    return '<div style="white-space:pre-wrap;overflow-wrap:anywhere">'+textHtmlInline(text)+'</div>'
}
export function buildOutgoingMail(body:string,quote:string,richQuote:string,attribution:string,signature: string | {html:string;text:string} = '', allowQuoteOnly = false, bodyRich = '') {
    const configured=typeof signature==='object'&&signature.html&&signature.text ? signature : null
    const withSignature=configured?body+'\n\n'+configured.text:body
    const includeQuote=Boolean((body.trim() || allowQuoteOnly) && (quote || richQuote))
    const plainQuote=quote || (richQuote ? attribution+"\n> [原格式引用，请查看 HTML 版本]" : "")
    const basePlain=includeQuote && !withSignature.trim() ? plainQuote : appendMailQuote(withSignature,includeQuote ? plainQuote : '')
    let plain=basePlain
    let html=bodyRich || textHtmlBlock(body)
    // The outbound validator grants fixed brand images and flex only within this single, top-level signature.
    if(configured)html+='<hr><div data-byl-signature="v1">'+configured.html+'</div>'
    if(includeQuote){
        // The reader gives an already inert, bounded projection. Exclude every
        // image from actual outgoing quotes; never attach original MIME parts.
        const quoteBody=richQuote?richQuote.replace(/<img\b[^>]*>/gi,'<span>[原邮件图片未附带]</span>'):textHtmlBlock(quote.startsWith(attribution+'\n')?quote.slice(attribution.length+1):quote)
        html+='<blockquote>'+textHtmlBlock(attribution)+quoteBody+'</blockquote>'
    }
    if(typeof signature==='string'&&signature){
        plain+='\n\n'+signature
        html+='<hr>'+textHtmlBlock(signature)
    }
    const bytes=new TextEncoder()
    if(bytes.encode(plain).length>250_000||bytes.encode(html).length>250_000)throw Error('邮件正文或 HTML 引用超过 250 KB；请缩短内容或移除引用。')
    return {plain,html,basePlain}
}
