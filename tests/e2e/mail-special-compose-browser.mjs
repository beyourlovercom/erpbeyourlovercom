import assert from 'node:assert/strict'
import {createServer} from 'vite'
import vue from '@vitejs/plugin-vue'
import {chromium} from '@playwright/test'
const mid='a'.repeat(32),job='b'.repeat(32)
const row={id:mid,subject:'Synthetic customer',from:'customer@example.test',to:'support@example.test',date_header:'2026-12-26T00:00:00Z',snippet:'Synthetic mail',files:0,unread:false}
const stubLayouts={name:'special-compose-layout',enforce:'pre',resolveId(id,importer){if(id==='@inertiajs/vue3')return '\0mail-special-inertia';if(/(?:MailWorkspace|GretaAliasWorkspace)\.vue$/.test(importer||'')&&/\/(AuthenticatedLayout|OrderQuickView|TicketQuickView)\.vue$/.test(id))return '\0mail-special-layout'},load(id){if(id==='\0mail-special-layout')return "import {h} from 'vue';export default {render(){return h('main',this.$slots.default?.())}}";if(id==='\0mail-special-inertia')return "import {h} from 'vue';export const Head={render:()=>null};export const Link={props:['href'],render(){return h('a',{href:this.href},this.$slots.default?.())}};export const usePage=()=>({props:{auth:{user:{id:123}}}});export const router={};"}}
const server=await createServer({configFile:false,plugins:[stubLayouts,vue()],server:{host:'127.0.0.1',port:4191,strictPort:true}})
let browser
try{
 await server.listen();browser=await chromium.launch({headless:true})
 for(const mode of ['vita','greta'])for(const width of [1440,390]){
  const page=await browser.newPage({viewport:{width,height:844}}), errors=[],payloads=[]
  page.on('pageerror',e=>errors.push(e.message))
  const sender=mode+'@beyourlover.com'
  await page.route('**/*',async route=>{
   const u=new URL(route.request().url()), p=u.pathname,method=route.request().method()
   if(u.hostname!=='127.0.0.1'||u.port!=='4191')return route.abort()
   if(p.startsWith('/account/mailboxes/fixture/workspace')||p.startsWith('/exmail/greta/')||p.startsWith('/mail/signatures/current/')){
    let data={},status=200
    if(p.endsWith('/search')||p.endsWith('/inbox'))data={items:[row],total:1}
    else if(p.endsWith('/tags'))data={tags:[],marks:{},total:1}
    else if(p.endsWith('/'+mid))data={...row,text:'Original synthetic message',message_id:'synthetic',reply_target:'customer@example.test',attachments:[],linked_orders:[]}
    else if(p.startsWith('/mail/signatures/current/'))data={sender,html:'<b>Synthetic signature</b>',text:'Synthetic signature'}
    else if(method==='POST'&&(p.endsWith('/send')||p.endsWith('/outbox'))){payloads.push(route.request().postDataJSON());if(mode==='greta'&&payloads.length===1){status=503;data={error:'fixture'} }else{status=202;data={id:job,status:'queued'}}}
    else if(p.endsWith('/outbox')||p.endsWith('/sent'))data={items:[]}
    return route.fulfill({json:data,status})
   }
   if(/\/(mail|account|exmail)\//.test(p)&&!p.startsWith('/resources/')&&!p.startsWith('/tests/'))return route.abort()
   return route.continue()
  })
  await page.goto('http://127.0.0.1:4191/tests/e2e/fixtures/mail-special-compose-flow.html?mode='+mode)
  await page.locator('.exmail-mailtap').filter({hasText:'Synthetic customer'}).click()
  await page.locator('.exmail-reader-bar').getByRole('button',{name:'回复',exact:true}).click()
  const body=page.locator('[contenteditable]');await body.waitFor();await body.fill('Synthetic rich reply')
  await body.evaluate(el=>{const r=document.createRange();r.selectNodeContents(el);const s=window.getSelection();s.removeAllRanges();s.addRange(r);el.dispatchEvent(new MouseEvent('mouseup',{bubbles:true}))})
  await page.getByRole('button',{name:'加粗',exact:true}).click()
  await body.evaluate(el=>{const r=document.createRange();r.selectNodeContents(el);r.collapse(false);const s=window.getSelection();s.removeAllRanges();s.addRange(r);el.dispatchEvent(new MouseEvent('mouseup',{bubbles:true}))})
  await body.evaluate(el=>{const dt=new DataTransfer();const png=Uint8Array.from(atob('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+iV1sAAAAASUVORK5CYII='),c=>c.charCodeAt(0));dt.items.add(new File([png],'pixel.png',{type:'image/png'}));el.dispatchEvent(new ClipboardEvent('paste',{clipboardData:dt,bubbles:true,cancelable:true}))})
  await body.locator('img').waitFor()
  await body.evaluate(el=>{const dt=new DataTransfer();dt.items.add(new File(['document'],'fixture.txt',{type:'text/plain'}));el.dispatchEvent(new DragEvent('drop',{dataTransfer:dt,bubbles:true,cancelable:true}))})
  assert.ok((await page.locator('.compose-files').innerText()).includes('fixture.txt'))
  assert.equal(await page.locator('input[type=file]').isVisible(),false)
  if(mode==='vita')assert.equal(await page.locator('.compose-copy-fields').count(),0)
  await page.getByRole('button',{name:'下一步：确认发送'}).click()
  const preview=page.locator(mode==='vita'?'.send-confirm iframe':'.greta-form iframe')
  await preview.waitFor()
  const doc=await preview.getAttribute('srcdoc')
  assert.ok(doc.includes('data:image/png;base64,')&&doc.includes('<b>Synthetic rich reply</b>')&&doc.includes('Synthetic signature'))
  await page.getByRole('button',{name:'返回编辑'}).click()
  await body.locator('img').waitFor()
  assert.ok((await page.locator('.compose-files').innerText()).includes('fixture.txt'))
  const surface=page.locator(mode==='vita'?'.modal':'.greta-form')
  assert.equal(await surface.evaluate(el=>el.scrollWidth>el.clientWidth+1),false)
  await page.getByRole('button',{name:'下一步：确认发送'}).click()
  await Promise.all([page.waitForResponse(r=>r.request().method()==='POST'&&(/\/send$|\/outbox$/.test(r.url()))),page.getByRole('button',{name:'确认发送',exact:true}).click()])
  assert.equal(payloads.length,1)
  if(mode==='greta'){
   await page.getByRole('button',{name:'核对同一发送请求'}).waitFor()
   await Promise.all([page.waitForResponse(r=>r.request().method()==='POST'&&r.url().endsWith('/send')),page.getByRole('button',{name:'核对同一发送请求'}).click()])
   assert.deepEqual(payloads[0],payloads[1])
  }
  const payload=mode==='vita'?payloads[0].message:payloads[0]
  const image=payload.attachments.find(x=>x.cid)
  assert.equal(payload.attachments.length,2);assert.ok(image.cid&&payload.body_html.includes('src="cid:'+image.cid+'"')&&!payload.body_html.includes('data:image'))
  assert.ok(payload.body.includes('[图片：pixel.png]'))
  assert.equal(payloads[0].reply_to,mid)
  if(mode==='vita'){assert.deepEqual(payload.cc,[]);assert.deepEqual(payload.bcc,[]);assert.equal(await page.evaluate(()=>Object.values(sessionStorage).some(x=>x.includes('pixel.png')||x.includes('Synthetic rich reply'))),false)}
  else assert.equal(payloads[0].erp_signature,true)
  assert.deepEqual(errors,[])
  await page.close();console.log('MAIL_SPECIAL_COMPOSE_BROWSER_PASS mode='+mode+' width='+width)
 }
}finally{await browser?.close();await server.close()}
