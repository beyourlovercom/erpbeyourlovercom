import assert from 'node:assert/strict'
import { mkdir } from 'node:fs/promises'
import path from 'node:path'
import { createServer } from 'vite'
import vue from '@vitejs/plugin-vue'
import { chromium } from '@playwright/test'
const server=await createServer({configFile:false,plugins:[vue()],server:{host:'127.0.0.1',port:4182,strictPort:true}})
let browser
try{
 await server.listen();browser=await chromium.launch({headless:true})
 for(const width of [1440,390]){
  const page=await browser.newPage({viewport:{width,height:844}})
  await page.goto('http://127.0.0.1:4182/tests/e2e/fixtures/mail-conversation-flow.html'+(process.env.MAIL_CONVERSATION_ARTIFACT_DIR?'?preview=1':''))
  const cards=page.locator('.conversation-card')
  await cards.first().getByText('Confirmed sent body',{exact:true}).waitFor()
  assert.equal(await cards.count(),3)
  assert.equal(await page.getByText('Latest body',{exact:true}).count(),0)
  if(process.env.MAIL_CONVERSATION_ARTIFACT_DIR){
   const out=process.env.MAIL_CONVERSATION_ARTIFACT_DIR;await mkdir(out,{recursive:true})
   await page.addStyleTag({content:'output{display:none}'})
   await page.locator('#fixture').screenshot({path:path.join(out,'Mail-Conversation-V1-'+(width===1440?'Desktop':'Mobile')+'.png')})
  }

  await cards.nth(1).locator('.conversation-toggle').click()
  await cards.nth(1).getByText('Latest body',{exact:true}).waitFor()
  assert.equal(await cards.nth(1).locator('a[download]').getAttribute('href'),'/account/mailboxes/synthetic/workspace/messages/'+'2'.repeat(32)+'/attachments/3')
  assert.equal(await cards.nth(2).getByText('First body',{exact:true}).count(),0)
  await cards.nth(1).getByRole('button',{name:'回复此封'}).click()
  assert.equal(await page.getByLabel('模拟回复选择').innerText(),'2'.repeat(32))
  assert.equal(await page.locator('#fixture').evaluate(el=>el.scrollWidth>el.clientWidth+1),false)
  assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth>document.documentElement.clientWidth+1),false)
  await page.close();console.log('MAIL_CONVERSATION_BROWSER_PASS width='+width)
 }
}finally{await browser?.close();await server.close()}
