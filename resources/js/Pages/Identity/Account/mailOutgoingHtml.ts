import { appendMailQuote, forwardPlainBody } from './mailWorkspacePresentation'

const escape = (s:string) => s.replaceAll('&','&amp;').replaceAll('<','&lt;').replaceAll('>','&gt;').replaceAll('"','&quot;').replaceAll("'",'&#x27;')
export function textHtmlBlock(text:string):string {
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
    return '<div style="white-space:pre-wrap;overflow-wrap:anywhere">'+out+'</div>'
}
// Same inert structural subset and CSS vocabulary as the 007 outbound validator.
const quoteTags = new Set('div p br span table thead tbody tfoot tr td th caption colgroup col h1 h2 h3 h4 h5 h6 ul ol li b strong em i u s small big sup sub blockquote pre code hr center font a'.split(' '))
const dropTags = new Set('head script style iframe object embed svg math audio video template form button select textarea input link meta base'.split(' '))
const voidTags = new Set(['br','hr','col'])
const styleProps = new Set(('color background-color border border-color border-style border-width border-top border-bottom border-left border-right border-collapse border-spacing border-radius '+
    'font font-size font-family font-weight font-style line-height text-align text-decoration vertical-align padding padding-top padding-bottom padding-left padding-right margin margin-top margin-bottom margin-left margin-right '+
    'width min-width max-width height max-height white-space word-break overflow-wrap list-style-type').split(' '))
const styleValue = /^[a-zA-Z0-9 #.,%()'\-/+]*$/
function quoteStyle(value:string) {
    return value.slice(0,16384).split(';').flatMap(part=>{
        const i=part.indexOf(':'); if(i<0)return []
        const k=part.slice(0,i).trim().toLowerCase(), v=part.slice(i+1).trim()
        return styleProps.has(k)&&v.length<=300&&styleValue.test(v)&&!/url|expression|image|javascript|@|\\/i.test(v)?[k+':'+v]:[]
    }).join(';')
}

export function safeForwardRichQuote(source:string):string {
    // Template content is inert and disconnected. Serialize only an explicit allowlist;
    // never insert the incoming tree or attributes into the active document.
    const template=document.createElement('template')
    template.innerHTML=source
    const serialize=(node:Node,depth=0):string=>{
        if(depth>100)throw new Error('原邮件引用嵌套过深')
        if(node.nodeType===Node.TEXT_NODE)return escape(node.textContent??'')
        if(node.nodeType!==Node.ELEMENT_NODE)return ''
        const el=node as Element, tag=el.localName.toLowerCase()
        if(dropTags.has(tag))return ''
        if(tag==='img')return '<span>[原邮件图片未附带]</span>'
        const children=()=>Array.from(el.childNodes).map(child=>serialize(child,depth+1)).join('')
        if(!quoteTags.has(tag))return children()
        const attrs:string[]=[]
        if(tag==='a'){
            const href=el.getAttribute('href')??''
            try{const u=new URL(href);if(href.length>2048||!['https:','http:'].includes(u.protocol)||u.username||u.password||/[\u0000-\u0020\u007f\\]/.test(href))return '<span>'+children()+'</span>'}
            catch{return '<span>'+children()+'</span>'}
            attrs.push('href="'+escape(href)+'"')
        }
        for(const a of Array.from(el.attributes)){
            const k=a.name, v=a.value
            if(['title','alt'].includes(k)&&v.length<=512)attrs.push(k+'="'+escape(v)+'"')
            else if(['width','height','border','colspan','rowspan','cellspacing','cellpadding'].includes(k)&&/^[0-9]{1,4}%?$/.test(v))attrs.push(k+'="'+escape(v)+'"')
            else if(['bgcolor','color','face','size'].includes(k)&&v.length<=128&&styleValue.test(v))attrs.push(k+'="'+escape(v)+'"')
            else if(['align','valign'].includes(k)&&/^(left|right|center|justify|top|middle|bottom|baseline)$/i.test(v))attrs.push(k+'="'+escape(v)+'"')
            else if(k==='style'){const style=quoteStyle(v);if(style)attrs.push('style="'+escape(style)+'"')}
        }
        const open='<'+tag+(attrs.length?' '+attrs.join(' '):'')+'>'
        return voidTags.has(tag)?open:open+children()+'</'+tag+'>'
    }
    return Array.from(template.content.childNodes).map(node=>serialize(node)).join('')
}

export function buildOutgoingMail(body:string,quote:string,richQuote:string,attribution:string,signature: string | {html:string;text:string} = '', allowQuoteOnly = false) {
    const configured=typeof signature==='object'&&signature.html&&signature.text ? signature : null
    const withSignature=configured?body+'\n\n'+configured.text:body
    const includeQuote=Boolean((body.trim() || allowQuoteOnly) && (quote || richQuote))
    const plainQuote=quote || (richQuote ? attribution+"\n> [原格式引用，请查看 HTML 版本]" : "")
    const basePlain=includeQuote && !withSignature.trim() ? plainQuote : appendMailQuote(withSignature,includeQuote ? plainQuote : '')
    let plain=basePlain
    let html=textHtmlBlock(body)
    // The outbound validator grants fixed brand images and flex only within this single, top-level signature.
    if(configured)html+='<hr><div data-byl-signature="v1">'+configured.html+'</div>'
    if(includeQuote){
        // The reader gives an already inert, bounded projection. Exclude every
        // image from actual outgoing quotes; never attach original MIME parts.
        let safeRich = ''
        if(richQuote){
            if(!allowQuoteOnly)safeRich=richQuote.replace(/<img\b[^>]*>/gi,'<span>[原邮件图片未附带]</span>')
            else {
                try { safeRich=safeForwardRichQuote(richQuote) }
                catch(e){ if(!quote)throw e }
            }
        }
        const plainBody=allowQuoteOnly ? forwardPlainBody(quote,attribution) : quote.startsWith(attribution+'\n')?quote.slice(attribution.length+1):quote
        const prefix='<blockquote>'+textHtmlBlock(attribution), suffix='</blockquote>'
        if(allowQuoteOnly&&safeRich&&new TextEncoder().encode(html+prefix+safeRich+suffix).length>250_000&&quote){
            safeRich=''
        }
        if(allowQuoteOnly&&richQuote&&!safeRich&&!quote)throw Error('原邮件没有可用的安全格式或纯文本，请移除引用后再发送。')
        const quoteBody=safeRich || textHtmlBlock(plainBody)
        html+=prefix+quoteBody+suffix
    }
    if(typeof signature==='string'&&signature){
        plain+='\n\n'+signature
        html+='<hr>'+textHtmlBlock(signature)
    }
    const bytes=new TextEncoder()
    if(bytes.encode(plain).length>250_000||bytes.encode(html).length>250_000)throw Error('邮件正文或 HTML 引用超过 250 KB；请缩短内容或移除引用。')
    return {plain,html,basePlain}
}
