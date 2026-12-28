import assert from 'node:assert/strict'
import {createServer} from 'vite'
import vue from '@vitejs/plugin-vue'
import {chromium} from '@playwright/test'
const server=await createServer({configFile:false,plugins:[vue()],server:{host:'127.0.0.1',port:4186,strictPort:true}})
let browser
const png=Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+iV1sAAAAASUVORK5CYII=','base64')
try{
 await server.listen();browser=await chromium.launch({headless:true})
 for(const width of [1440,390]){
  const page=await browser.newPage({viewport:{width,height:844}})
  let requests=0,brand=0
  await page.route('https://cdn.example.com/**',async route=>{requests++;assert.equal(route.request().headers()['referer'],undefined);await route.fulfill({status:200,headers:{'access-control-allow-origin':'*','content-type':'image/png'},body:png})})
  await page.route('https://www.beyourlover.com/**',async route=>{brand++;await route.abort()})
  await page.goto('http://127.0.0.1:4186/tests/e2e/fixtures/mail-signature-html-flow.html')
  const reader=page.locator('.mail-html-body').first()
  const frame=reader.frameLocator('iframe')
  await frame.locator('img').waitFor()
  assert.equal(await frame.locator('img').evaluate(e=>e.naturalWidth),46)
  assert.equal(requests,0);assert.equal(brand,0)
  assert.equal(await frame.getByText('External raster').count(),1)
  await reader.getByRole('button',{name:'加载外部图片（1）'}).click()
  await frame.locator('img').nth(1).waitFor()
  assert.equal(requests,1);assert.equal(brand,0)
  const quote=page.locator('.reply-quote');await quote.locator('summary').click()
  assert.equal(await quote.getByRole('button',{name:/加载外部图片/}).count(),0)
  await page.getByRole('button',{name:'Next message'}).click()
  await frame.getByText('Next synthetic').waitFor()
  assert.equal(await frame.locator('img').count(),0)
  assert.equal(requests,1);assert.equal(brand,0)
  assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth>document.documentElement.clientWidth+1),false)
  await page.close();console.log('MAIL_SIGNATURE_HTML_BROWSER_PASS width='+width)
 }
}finally{await browser?.close();await server.close()}
