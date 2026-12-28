import {textHtmlInline} from './mailOutgoingHtml'
export type ComposeAttachment={file:File;cid?:string;preview?:string}
const escape=(s:string)=>s.replaceAll('&','&amp;').replaceAll('<','&lt;').replaceAll('>','&gt;').replaceAll('"','&quot;').replaceAll("'",'&#x27;')
const meaningful=new Set(['b','strong','i','em','u','s','ul','ol','li'])
const blocks=new Set(['div','p','ul','ol','li'])
export function serializeComposeBody(root:HTMLElement,items:ComposeAttachment[]){
    let formatted=false
    const cids=new Set<string>()
    function walk(node:Node):{html:string;plain:string}{
        if(node.nodeType===Node.TEXT_NODE){const plain=node.textContent||'';return {plain,html:textHtmlInline(plain)}}
        if(node.nodeType!==Node.ELEMENT_NODE)return {plain:'',html:''}
        const e=node as HTMLElement, tag=e.tagName.toLowerCase()
        if(tag==='br')return {plain:'\n',html:'<br>'}
        if(tag==='img'){
            const cid=e.dataset.cid, item=items.find(f=>f.cid===cid)
            if(!cid||!item?.preview||e.getAttribute('src')!==item.preview||cids.has(cid))return {plain:'',html:''}
            cids.add(cid);formatted=true
            return {html:'<img src="cid:'+escape(cid)+'" alt="'+escape(item.file.name.slice(0,200))+'" style="max-width:100%;height:auto">',plain:'[图片：'+item.file.name+']'}
        }
        if(['script','style','iframe','svg','object','embed','form','input','button','template'].includes(tag))return {plain:'',html:''}
        let plain='',html=''
        for(const child of Array.from(e.childNodes)){
            const result=walk(child)
            if(child.nodeType===Node.ELEMENT_NODE&&blocks.has((child as HTMLElement).tagName.toLowerCase())&&plain&&!plain.endsWith('\n'))plain+='\n'
            html+=result.html;plain+=result.plain
        }
        const color=(e.style.color||e.getAttribute('color')||'').trim()
        const validColor=/^(#[0-9a-f]{3,8}|rgba?\([0-9., %]+\))$/i.test(color)
        const tags:string[]=[]
        if(meaningful.has(tag)){tags.push(tag);formatted=true}
        else if(blocks.has(tag))tags.push(tag)
        if(validColor){html='<span style="color:'+escape(color)+'">'+html+'</span>';formatted=true}
        if(e.style.fontWeight==='bold'||e.style.fontWeight==='700'){html='<b>'+html+'</b>';formatted=true}
        if(e.style.fontStyle==='italic'){html='<i>'+html+'</i>';formatted=true}
        if(e.style.textDecoration==='underline'||e.style.textDecorationLine==='underline'){html='<u>'+html+'</u>';formatted=true}
        for(const wrap of tags)html='<'+wrap+'>'+html+'</'+wrap+'>'
        if(tag==='li')plain+='\n'
        return {html,plain}
    }
    const result=walk(root)
    // The root is a div; keep one wrapper, whitespace and non-HTML fallback.
    return {plain:result.plain,rich:formatted?'<div style="white-space:pre-wrap;overflow-wrap:anywhere">'+result.html+'</div>':'',cids}
}
export function inlinePreviewHtml(html:string,items:ComposeAttachment[]){
    return html.replace(/src="cid:(byl-[a-f0-9]{32}@inline\.local)"/g,(whole,cid)=>{
        const item=items.find(f=>f.cid===cid)
        return item?.preview&&/^data:image\/(?:png|jpeg|gif);base64,[A-Za-z0-9+/=]+$/.test(item.preview)?'src="'+item.preview+'"':whole
    })
}

export async function encodeComposeAttachments(items:ComposeAttachment[]){
    if(items.length>8||items.reduce((n,f)=>n+f.file.size,0)>5242880)throw Error('附件与正文图片合计最多 8 件、5 MB')
    return Promise.all(items.map(async item=>{
        const data=await new Promise<string>((resolve,reject)=>{
            const reader=new FileReader()
            reader.onload=()=>resolve(String(reader.result).split(',')[1]||'')
            reader.onerror=()=>reject(Error('附件读取失败'))
            reader.readAsDataURL(item.file)
        })
        return {name:item.file.name,data,...(item.cid?{cid:item.cid,mime:item.file.type}:{})}
    }))
}

export type SentAttachmentPart={part:number;name:string;size:number;inline:boolean}
export function sentAttachmentLinks(items:SentAttachmentPart[]|undefined,prefix:string){
    if(!Array.isArray(items)||items.length>8)return []
    return items.filter(x=>x&&Number.isInteger(x.part)&&x.part>=1&&x.part<=8&&typeof x.name==='string')
        .map(x=>({id:x.part,label:x.name,href:prefix+'/'+x.part}))
}
