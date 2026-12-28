import assert from 'node:assert/strict'
import { mkdir } from 'node:fs/promises'
import path from 'node:path'
import {createServer} from 'vite'
import vue from '@vitejs/plugin-vue'
import {chromium} from '@playwright/test'
const row={id:'fixture-a',subject:'Synthetic reply',from:'customer@example.test',to:'sender@example.test',date_header:'2026-12-26T00:00:00Z',snippet:'Synthetic mail',files:0,unread:false}
const stubLayouts={name:'compact-compose-fixture-layout',enforce:'pre',resolveId(id,importer){if(id==='@inertiajs/vue3')return '\0mail-fixture-inertia';if(importer?.endsWith('MailWorkspace.vue')&&/\/(AuthenticatedLayout|OrderQuickView|TicketQuickView)\.vue$/.test(id))return '\0mail-fixture-layout'},load(id){if(id==='\0mail-fixture-layout')return "import {h} from 'vue';export default {render(){return h('main',this.$slots.default?.())}}";if(id==='\0mail-fixture-inertia')return "import {h} from 'vue';export const Head={render:()=>null};export const Link={props:['href'],render(){return h('a',{href:this.href},this.$slots.default?.())}};export const usePage=()=>({props:{auth:{user:{id:123}}}});export const router={};"}}
const server=await createServer({configFile:false,plugins:[stubLayouts,vue()],server:{host:'127.0.0.1',port:4187,strictPort:true}})
let browser
try {
 await server.listen();browser=await chromium.launch({headless:true})
 for(const width of [1440,390]){
  const page=await browser.newPage({viewport:{width,height:844}})
  let sendCalls=0;let linkCalls=0;let payload;const errors=[]
  page.on('pageerror',e=>errors.push(e.message))
  await page.route('**/*',async route=>{
   const u=new URL(route.request().url()), p=u.pathname
   if(u.hostname!=='127.0.0.1'||u.port!=='4187')return route.abort()
   if(p.startsWith('/account/mailboxes/fixture/workspace')||p.startsWith('/mail/signatures/current/fixture')){
    let data={}
    if(p.endsWith('/search'))data={items:[row],total:1}
    else if(p.endsWith('/tags'))data={tags:[],marks:{},total:1}
    else if(p.endsWith('/fixture-a'))data={...row,text:'Original synthetic message',message_id:'synthetic',attachments:[],linked_orders:[],reply_target:'customer@example.test',reply_all_addresses:['sender@example.test','customer@example.test','peer@example.test']}
    else if(p.endsWith('/orders')){const op=route.request().postDataJSON().op; if(op==='recommend')data={orders:[{id:7,number:'WEB-43503',customer:'Fixture',status:'completed',date:'2026-12-24',url:'/orders/7',match:'exact_order_and_sender'}]};else if(op==='add'){linkCalls++;data={orders:[]}}else data={orders:[]}}
    else if(p.endsWith('/signatures/current/fixture'))data={sender:'sender@example.test',html:'<b>Synthetic signature</b>',text:'Synthetic signature'}
    else if(p.endsWith('/outbox')&&route.request().method()==='POST'){sendCalls++;payload=route.request().postDataJSON();data={id:'synthetic-job',status:'queued'}}
    else if(p.endsWith('/outbox'))data={items:[]}
    return route.fulfill({json:data})
   }
   if(/\/(mail|account)\//.test(p)&&!p.startsWith('/resources/')&&!p.startsWith('/tests/'))return route.abort()
   return route.continue()
  })
  await page.goto('http://127.0.0.1:4187/tests/e2e/fixtures/mail-compact-compose-flow.html')
  await page.locator('.exmail-mailtap').filter({hasText:'Synthetic reply'}).click()
  await page.locator('.exmail-reader-bar').getByRole('button',{name:'连订单',exact:true}).click()
  await page.getByLabel('推荐订单').getByText('WEB-43503',{exact:false}).waitFor()
  assert.equal(await page.locator('.gmail-manual-search').evaluate(e=>e.open),true)
  assert.equal(linkCalls,0)
  await page.getByLabel('推荐订单').locator('input[type=checkbox]').check()
  assert.equal(linkCalls,0)
  await page.getByRole('button',{name:'关闭',exact:true}).click()
  await page.getByRole('button',{name:'↩ 回复全部',exact:true}).click()
  assert.equal(await page.locator('.compose-copy-fields input').first().inputValue(),'peer@example.test')
  await page.getByRole('button',{name:'关闭',exact:true}).click()
  await page.locator('.exmail-reader-bar').getByRole('button',{name:'回复',exact:true}).click()
  assert.equal(await page.locator('.gmail-compose-inline').count(),1)
  assert.equal(await page.locator('.exmail-panel-host .modal').count(),0)
  assert.equal(await page.locator('.gmail-recipient-line').isVisible(),true)
  assert.equal(await page.locator('.modal input[placeholder="多个地址以逗号分隔"]').isVisible(),false)
  const cc=page.locator('.compose-copy-fields'),sign=page.locator('.draft-signature')
  await sign.getByText('（已附加）').waitFor()
  assert.equal(await cc.evaluate(x=>x.open),false)
  assert.equal(await sign.locator('details').evaluate(x=>x.open),false)
  assert.equal(await sign.locator('iframe').count(),0)
  assert.equal(await cc.locator('input').first().isVisible(),false)
  if(process.env.MAIL_COMPACT_ARTIFACT_DIR){
   await mkdir(process.env.MAIL_COMPACT_ARTIFACT_DIR,{recursive:true})
   await page.locator('.modal').screenshot({path:path.join(process.env.MAIL_COMPACT_ARTIFACT_DIR,'Mail-Compact-Compose-'+(width===1440?'Desktop':'Mobile')+'.png')})
  }
  await page.locator('.gmail-recipient-line').click()
  await cc.locator('summary').click()
  await cc.locator('input').nth(0).fill('cc@example.test')
  await cc.locator('input').nth(1).fill('bcc@example.test')
  await cc.locator('summary').click()
  assert.equal(await cc.locator('input').first().isVisible(),false)
  assert.ok((await cc.locator('summary').innerText()).includes('均已填写'))
  await sign.locator('summary').click();await sign.locator('iframe').waitFor()
  assert.ok((await sign.locator('iframe').getAttribute('srcdoc')).includes('Synthetic signature'))
  await sign.locator('summary').click()
  const body=page.locator('.modal [contenteditable]')
  await body.fill('Synthetic message')
  await page.getByRole('button',{name:'收起草稿'}).click();assert.equal(await body.isVisible(),false)
  await page.getByRole('button',{name:'展开草稿'}).click();assert.equal(await body.innerText(),'Synthetic message')
  await page.getByRole('button',{name:'放大回复窗口'}).click();assert.equal(await body.innerText(),'Synthetic message')
  await page.getByRole('button',{name:'还原回复窗口'}).click();assert.equal(await body.innerText(),'Synthetic message')
  await body.evaluate(el=>{const range=document.createRange();range.selectNodeContents(el);const selection=window.getSelection();selection.removeAllRanges();selection.addRange(range);el.dispatchEvent(new MouseEvent('mouseup',{bubbles:true}))})
  await page.getByRole('button',{name:'加粗',exact:true}).click()
  assert.ok(await body.locator('b,strong').count())
  await body.evaluate(el=>{const range=document.createRange();range.selectNodeContents(el);const selection=window.getSelection();selection.removeAllRanges();selection.addRange(range);el.dispatchEvent(new MouseEvent('mouseup',{bubbles:true}))})
  await page.getByLabel('字体颜色').fill('#b91c1c')
  assert.ok(await body.locator('font[color],span[style]').count())

  await body.evaluate(el=>{const range=document.createRange();range.selectNodeContents(el);range.collapse(false);const selection=window.getSelection();selection.removeAllRanges();selection.addRange(range);el.dispatchEvent(new MouseEvent('mouseup',{bubbles:true}))})
  await body.evaluate(el=>{
   const dt=new DataTransfer();const bytes=Uint8Array.from(atob('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+iV1sAAAAASUVORK5CYII='),c=>c.charCodeAt(0))
   dt.items.add(new File([bytes],'pixel.png',{type:'image/png'}))
   el.dispatchEvent(new ClipboardEvent('paste',{clipboardData:dt,bubbles:true,cancelable:true}))
  })
  await body.locator('img').waitFor()
  await body.evaluate(el=>{const dt=new DataTransfer();dt.items.add(new File(['document'],'fixture.txt',{type:'text/plain'}));el.dispatchEvent(new DragEvent('drop',{dataTransfer:dt,bubbles:true,cancelable:true}))})
  assert.ok((await page.locator('.compose-files').innerText()).includes('fixture.txt'))
  assert.ok((await page.locator('.compose-files').innerText()).includes('pixel.png'))
  assert.equal(await body.locator('img').evaluate(el=>el.src.startsWith('data:image/png;base64,')),true)
  assert.equal(await page.locator('input[type=file]').isVisible(),false)
  await page.locator('input[type=file]').setInputFiles({name:'extra.txt',mimeType:'text/plain',buffer:Buffer.from('fixture')})
  assert.ok((await page.locator('.compose-files').innerText()).includes('extra.txt'))
  await page.getByRole('button',{name:'移除 extra.txt',exact:true}).click()
  assert.ok(!(await page.locator('.compose-files').innerText()).includes('extra.txt'))
  await page.locator('input[type=file]').setInputFiles({name:'oversize.dat',mimeType:'application/octet-stream',buffer:Buffer.alloc(5*1024*1024)})
  assert.ok((await page.locator('.compose-error').innerText()).includes('5 MB'))

  await page.getByRole('button',{name:'下一步：确认发送'}).click()
  const confirmation=page.locator('.send-confirm')
  assert.ok((await confirmation.innerText()).includes('cc@example.test'))
  assert.ok((await confirmation.innerText()).includes('bcc@example.test'))
  const preview=await confirmation.locator('iframe').getAttribute('srcdoc');assert.ok(preview.includes('Synthetic signature'));assert.ok(preview.includes('data:image/png;base64,'));assert.ok(preview.includes('<b>'));assert.ok(preview.includes('color:'));assert.ok(preview.includes('Synthetic message'));
  await confirmation.getByRole('button',{name:'返回编辑'}).click()
  assert.equal(await cc.evaluate(x=>x.open),false)
  assert.equal(await cc.locator('input').nth(0).inputValue(),'cc@example.test')
  assert.equal(await cc.locator('input').nth(1).inputValue(),'bcc@example.test')
  assert.equal(await page.locator('.modal').evaluate(el=>el.scrollWidth>el.clientWidth+1),false)
  await body.locator('img').waitFor()
  assert.equal(await body.locator('b,strong').count()>0,true)
  assert.ok((await page.locator('.compose-files').innerText()).includes('fixture.txt'))
  await page.getByRole('button',{name:'下一步：确认发送'}).click()
  await Promise.all([page.waitForResponse(r=>r.url().endsWith('/outbox')&&r.request().method()==='POST'),confirmation.getByRole('button',{name:'确认发送',exact:true}).click()])
  assert.equal(sendCalls,1);assert.deepEqual(errors,[])
  assert.equal(payload.message.attachments.length,2)
  const image=payload.message.attachments.find(x=>x.cid)
  assert.ok(image.cid);assert.equal(image.mime,'image/png')
  assert.ok(payload.message.body_html.includes('src="cid:'+image.cid+'"'))
  assert.ok(!payload.message.body_html.includes('data:image'))
  assert.ok(payload.message.body.includes('[图片：pixel.png]'))
  assert.ok(payload.message.body_html.includes('Synthetic signature'))
  assert.ok(payload.message.body_html.includes('Original synthetic message'))

  await page.close();console.log('MAIL_RICH_COMPOSE_BROWSER_PASS width='+width)
 }
}finally{await browser?.close();await server.close()}
