import type {ConversationBody} from './mailConversationTypes'

// Only fold an identifiable trailing quotation. Keep every original byte of
// plain text available; HTML is the existing inert authorized projection.
export function splitConversationQuote(body:ConversationBody){
    const text=body.text ?? '', html=body.body_html ?? ''
    const lines=text.split('\n')
    let end=lines.length
    while(end>0&&!lines[end-1].trim())end--
    let start=end
    while(start>0&&/^\s*>/.test(lines[start-1]))start--
    const hasPlain=start>0&&start<end&&lines.slice(0,start).some(x=>x.trim())
    const plain=hasPlain?lines.slice(0,start).join('\n'):text
    const quotePlain=hasPlain?lines.slice(start).join('\n'):''
    if(!html)return {plain,html:'',quotePlain,quoteHtml:''}
    try{
        const doc=new DOMParser().parseFromString(html,'text/html')
        const tail=doc.body.lastElementChild
        if(!tail||tail.tagName!=='BLOCKQUOTE'||!tail.textContent?.trim())return {plain:text,html,quotePlain:'',quoteHtml:''}
        // A later non-whitespace text node is not a trailing quote.
        for(let n=tail.nextSibling;n;n=n.nextSibling)if(n.textContent?.trim())return {plain:text,html,quotePlain:'',quoteHtml:''}
        const quoteHtml=tail.outerHTML
        tail.remove()
        if(!doc.body.textContent?.trim()&&!doc.body.querySelector('img'))return {plain:text,html,quotePlain:'',quoteHtml:''}
        return {plain:hasPlain?plain:text,html:doc.body.innerHTML,quotePlain,quoteHtml}
    }catch{return {plain:text,html,quotePlain:'',quoteHtml:''}}
}
