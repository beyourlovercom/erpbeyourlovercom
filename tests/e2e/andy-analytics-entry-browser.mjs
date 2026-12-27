import assert from 'node:assert/strict'
import { readFile, mkdir } from 'node:fs/promises'
import { createHash } from 'node:crypto'
import path from 'node:path'
import { chromium } from '@playwright/test'

const html=await readFile('resources/content/analytics/andy-analytics-workspace.html','utf8')
const script=html.match(/<script>([\s\S]*?)<\/script>/)[1]
const hash=createHash('sha256').update(script).digest('base64')
const headers={'content-type':'text/html; charset=UTF-8','content-security-policy':"default-src 'none'; script-src 'sha256-"+hash+"'; style-src 'unsafe-inline'; img-src data:; connect-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'none'"}
const entry='http://127.0.0.1:4198/ana'
const browser=await chromium.launch({headless:true})
try{
 for(const width of [1440,390]){
  const page=await browser.newPage({viewport:{width,height:844}})
  const errors=[],external=[]
  page.on('pageerror',e=>errors.push(e.message))
  page.on('console',m=>{if(m.type()==='error'&&m.text().includes('Content Security Policy'))errors.push(m.text())})
  await page.route('**/*',async route=>{
   const u=new URL(route.request().url())
   if(u.origin==='http://127.0.0.1:4198'&&u.pathname==='/ana')return route.fulfill({status:200,headers,body:html})
   if(u.origin==='http://127.0.0.1:4198'&&u.pathname==='/marketing')return route.fulfill({status:200,contentType:'text/html',body:'<h1>ERP marketing return fixture</h1>'})
   if(u.origin==='http://127.0.0.1:4198'&&['/dashboard','/mail'].includes(u.pathname))return route.fulfill({status:200,contentType:'text/html',body:'<h1>App switch target fixture</h1>'})
   external.push(route.request().url());return route.abort()
  })
  await page.goto(entry)
  await page.locator('.metric').first().waitFor()
  assert.equal(await page.locator('#mode-badge').innerText(),'数据待接入')
  assert.equal(await page.locator('#mode').isVisible(),false)
  assert.equal(await page.locator('#mobile-mode').isVisible(),false)
  const ids=await page.locator('[data-page]').evaluateAll(els=>els.map(e=>e.dataset.page))
  assert.equal(ids.length,31)
  assert.equal(await page.locator('.group-title').count(),8)
  for(const label of await page.locator('.nav-item span,.group-title').allTextContents()){
   assert.match(label,/[\u4e00-\u9fa5]/)
   assert.doesNotMatch(label,/[A-Za-z]/)
  }
  for(const id of ids){
   if(width===390)await page.locator('#mobile-toggle').click()
   await page.locator('[data-page="'+id+'"]').click()
   assert.equal(await page.locator('[data-page="'+id+'"]').getAttribute('aria-current'),'page')
   assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'overflow '+width+' '+id)
   for(const metric of await page.locator('.metric strong').allTextContents())assert.equal(metric,'—')
  }
  if(width===390)await page.locator('#mobile-toggle').click()
  await page.locator('#nav-search').fill('广告')
  assert.equal(await page.locator('[data-page="ads"]').count(),1)
  await page.locator('#nav-search').fill('Ad Performance')
  assert.equal(await page.locator('[data-page="ads"]').count(),1)
  await page.locator('#andy-jump').click()
  assert.equal(await page.locator('[data-page]').count(),31)
  assert.equal(await page.locator('#nav-search').inputValue(),'')
  await page.locator('#back').click()
  assert.ok(page.url().endsWith('#overview'))
  if(process.env.ANDY_ANALYTICS_ARTIFACT_DIR){
   await mkdir(process.env.ANDY_ANALYTICS_ARTIFACT_DIR,{recursive:true})
   await page.waitForTimeout(250);await page.screenshot({path:path.join(process.env.ANDY_ANALYTICS_ARTIFACT_DIR,'Analytics-Entry-'+width+'.png')})
  }
  if(width===390)await page.locator('#mobile-toggle').click()
  await page.getByRole('link',{name:'返回 ERP',exact:true}).click()
  await page.getByRole('heading',{name:'ERP marketing return fixture'}).waitFor()
  assert.equal(new URL(page.url()).pathname,'/marketing')
  for (const [id,target] of [['erp','/dashboard'],['mail','/mail']]) {
   await page.goto(entry)
   if(width===390)await page.locator('#mobile-toggle').click()
   const switcher=page.locator('#andy-app-switcher')
   assert.deepEqual(await switcher.locator('option').allTextContents(),['Andy Analytics OS','Andy ERP','Andy Mail'])
   assert.equal(await switcher.inputValue(),'analytics')
   assert.equal(await page.locator('a[href="/ana/native"]').count(),0)
   await switcher.selectOption(id)
   await page.getByRole('heading',{name:'App switch target fixture'}).waitFor()
   assert.equal(new URL(page.url()).pathname,target)
  }
  assert.deepEqual(errors,[]);assert.deepEqual(external,[])
  await page.close()
  console.log('ANDY_ANALYTICS_ENTRY_BROWSER_PASS width='+width)
 }
}finally{await browser.close()}
