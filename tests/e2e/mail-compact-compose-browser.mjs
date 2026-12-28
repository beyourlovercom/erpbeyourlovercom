import assert from 'node:assert/strict'
import { mkdir } from 'node:fs/promises'
import path from 'node:path'
import {createServer} from 'vite'
import vue from '@vitejs/plugin-vue'
import {chromium} from '@playwright/test'
const row={id:'fixture-a',subject:'Synthetic reply',from:'customer@example.test',to:'sender@example.test',date_header:'2026-12-26T00:00:00Z',snippet:'Synthetic mail',files:0,unread:false}
const stubLayouts={name:'compact-compose-fixture-layout',enforce:'pre',resolveId(id,importer){if(id==='@inertiajs/vue3')return '\0mail-fixture-inertia';if(importer?.endsWith('MailWorkspace.vue')&&/\/(AuthenticatedLayout|OrderQuickView|TicketQuickView)\.vue$/.test(id))return '\0mail-fixture-layout'},load(id){if(id==='\0mail-fixture-layout')return "import {h} from 'vue';export default {render(){return h('main',this.$slots.default?.())}}";if(id==='\0mail-fixture-inertia')return "import {h} from 'vue';export const Head={render:()=>null};export const Link={props:['href'],render(){return h('a',{href:this.href},this.$slots.default?.())}};export const usePage=()=>({props:{auth:{user:{id:123}}}});export const router={};"}}
const server=await createServer({configFile:false,plugins:[stubLayouts,vue()],server:{host:'127.0.0.1',port:4186,strictPort:true}})
let browser
try {
 await server.listen();browser=await chromium.launch({headless:true})
 for(const width of [1440,390]){
  const page=await browser.newPage({viewport:{width,height:844}})
  let sendCalls=0;const errors=[]
  page.on('pageerror',e=>errors.push(e.message))
  await page.route('**/*',async route=>{
   const u=new URL(route.request().url()), p=u.pathname
   if(u.hostname!=='127.0.0.1'||u.port!=='4186')return route.abort()
   if(p.startsWith('/account/mailboxes/fixture/workspace')||p.startsWith('/mail/signatures/current/fixture')){
    let data={}
    if(p.endsWith('/search'))data={items:[row],total:1}
    else if(p.endsWith('/tags'))data={tags:[],marks:{},total:1}
    else if(p.endsWith('/fixture-a'))data={...row,text:'Original synthetic message',message_id:'synthetic',attachments:[],linked_orders:[]}
    else if(p.endsWith('/signatures/current/fixture'))data={sender:'sender@example.test',html:'<b>Synthetic signature</b>',text:'Synthetic signature'}
    else if(p.endsWith('/outbox')&&route.request().method()==='POST'){sendCalls++;data={id:'synthetic-job',status:'queued'}}
    else if(p.endsWith('/outbox'))data={items:[]}
    return route.fulfill({json:data})
   }
   if(/\/(mail|account)\//.test(p)&&!p.startsWith('/resources/')&&!p.startsWith('/tests/'))return route.abort()
   return route.continue()
  })
  await page.goto('http://127.0.0.1:4186/tests/e2e/fixtures/mail-compact-compose-flow.html')
  await page.locator('.exmail-mailtap').filter({hasText:'Synthetic reply'}).click()
  await page.locator('.exmail-reader-bar').getByRole('button',{name:'回复',exact:true}).click()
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
  await page.locator('.modal [contenteditable]').fill('Synthetic message')
  await page.getByRole('button',{name:'下一步：确认发送'}).click()
  const confirmation=page.locator('.send-confirm')
  assert.ok((await confirmation.innerText()).includes('cc@example.test'))
  assert.ok((await confirmation.innerText()).includes('bcc@example.test'))
  assert.ok((await confirmation.locator('iframe').getAttribute('srcdoc')).includes('Synthetic signature'))
  await confirmation.getByRole('button',{name:'返回编辑'}).click()
  assert.equal(await cc.evaluate(x=>x.open),false)
  assert.equal(await cc.locator('input').nth(0).inputValue(),'cc@example.test')
  assert.equal(await cc.locator('input').nth(1).inputValue(),'bcc@example.test')
  assert.equal(await page.locator('.modal').evaluate(el=>el.scrollWidth>el.clientWidth+1),false)
  assert.equal(sendCalls,0);assert.deepEqual(errors,[])
  await page.close();console.log('MAIL_COMPACT_COMPOSE_BROWSER_PASS width='+width)
 }
}finally{await browser?.close();await server.close()}
