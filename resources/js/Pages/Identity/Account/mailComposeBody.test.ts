import {describe,it,expect} from 'vitest'
import {serializeComposeBody,inlinePreviewHtml} from './mailComposeBody'
describe('compose body',()=>{
 const cid='byl-'+'a'.repeat(32)+'@inline.local'
 const preview='data:image/png;base64,YQ=='
 const item={file:new File(['a'],'pixel.png',{type:'image/png'}),cid,preview}
 const root=()=>document.createElement('div')
 it('keeps formatting, plain fallback and only the bound, locally supplied raster image',()=>{
  const el=root()
  el.innerHTML='<b>Bold</b><span style="color:rgb(255, 0, 0)">Red</span><img src="'+preview+'" data-cid="'+cid+'"><img src="'+preview+'" data-cid="'+cid+'"><img src="https://tracker.invalid/a"><script>bad()</script><div>Next</div>'
  const result=serializeComposeBody(el,[item])
  expect(result.rich).toContain('<b>Bold</b>')
  expect(result.rich).toContain('color:rgb(255, 0, 0)')
  expect(result.rich).toContain('src="cid:'+cid+'"')
  expect(result.rich.match(/src="cid:/g)).toHaveLength(1)
  expect(result.rich).not.toContain('tracker.invalid')
  expect(result.rich).not.toContain('script')
  expect(result.plain).toContain('[图片：pixel.png]\nNext')
  expect(result.cids.size).toBe(1)
  expect(inlinePreviewHtml(result.rich,[item])).toContain(preview)
  expect(inlinePreviewHtml(result.rich,[{...item,preview:'https://tracker.invalid/a'}])).not.toContain('tracker.invalid')
 })
 it('does not treat arbitrary injected CID or a removed image as content',()=>{
  const el=root();el.innerHTML='<img data-cid="'+cid+'" src="data:image/png;base64,Yg=="><img src="cid:'+cid+'">'
  expect(serializeComposeBody(el,[item])).toEqual({plain:'',rich:'',cids:new Set()})
 })
 it('unformatted text still uses the legacy plain-to-HTML path',()=>{
  const el=root();el.innerHTML='a&lt;b<br>next'
  expect(serializeComposeBody(el,[])).toEqual({plain:'a<b\nnext',rich:'',cids:new Set()})
 })
})
