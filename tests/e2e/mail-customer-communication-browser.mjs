import assert from 'node:assert/strict'
import { mkdir } from 'node:fs/promises'
import path from 'node:path'
import { createServer } from 'vite'
import vue from '@vitejs/plugin-vue'
import { chromium } from '@playwright/test'
const server=await createServer({configFile:false,plugins:[vue()],server:{host:'127.0.0.1',port:4183,strictPort:true}})
let browser
try{
 await server.listen();browser=await chromium.launch({headless:true})
 for(const width of [1440,390]){
  const page=await browser.newPage({viewport:{width,height:844}})
  await page.goto('http://127.0.0.1:4183/tests/e2e/fixtures/mail-customer-communication-flow.html')
  const timeline=page.locator('[aria-label="客户往来邮件"]')
  await timeline.locator('.conversation-card').first().getByText('Thank you for your message. Here is the latest delivery update.',{exact:true}).waitFor()
  assert.equal(await timeline.locator('.conversation-card').count(),4)
  assert.equal(await page.getByText('ORDER-1001',{exact:false}).count()>0,true)
  if(process.env.MAIL_CUSTOMER_ARTIFACT_DIR){
   const dir=process.env.MAIL_CUSTOMER_ARTIFACT_DIR;await mkdir(dir,{recursive:true})
   await page.addStyleTag({content:'output{display:none}'})
   await page.locator('#fixture').screenshot({path:path.join(dir,'Mail-Customer-Communication-V1-'+(width===1440?'Desktop':'Mobile')+'.png')})
  }
  await page.getByLabel('客户沟通订单筛选').selectOption('11')
  assert.equal(await timeline.locator('.conversation-card').count(),2)
  assert.equal(await timeline.getByText('Order 1002 – delivery update',{exact:false}).count(),0)
  await timeline.getByRole('button',{name:'回复此封'}).click()
  assert.equal(await page.getByLabel('模拟回复选择').innerText(),'1'.repeat(32))
  await page.getByRole('button',{name:'邮件会话（回复链）'}).click()
  assert.equal(await page.locator('[aria-label="邮件会话"] .conversation-card').count(),2)
  assert.equal(await page.locator('#fixture').evaluate(el=>el.scrollWidth>el.clientWidth+1),false)
  assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth>document.documentElement.clientWidth+1),false)
  await page.close();console.log('MAIL_CUSTOMER_COMMUNICATION_BROWSER_PASS width='+width)
 }
}finally{await browser?.close();await server.close()}
