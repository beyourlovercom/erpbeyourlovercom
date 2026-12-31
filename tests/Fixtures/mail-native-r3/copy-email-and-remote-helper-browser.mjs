import assert from 'node:assert/strict'
const {chromium,devices}=await import(process.env.PLAYWRIGHT_MODULE||'playwright')
const base=process.env.MAIL_NATIVE_FIXTURE_URL||'http://127.0.0.1:46223/'
assert.equal(new URL(base).hostname,'127.0.0.1')
const mb='a'.repeat(32),A=mb+'~'+'b'.repeat(32)+'~inbox'
const browser=await chromium.launch({headless:true,...(process.env.CHROME_PATH?{executablePath:process.env.CHROME_PATH}:{})})
const png='data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZ8AAAAASUVORK5CYII='
try{
 for(const mode of ['desktop','mobile']){
  const c=await browser.newContext({...mode==='desktop'?{viewport:{width:1440,height:900}}:devices['iPhone 13'],permissions:['clipboard-read','clipboard-write']})
  const page=await c.newPage(),writes=[],external=[],errors=[];let helperRequests=0,customerRequests=0
  page.on('pageerror',e=>errors.push(e.message))
  await page.route('**/*',async route=>{
   const u=new URL(route.request().url()),m=route.request().method()
   if(u.origin==='https://mail-images.beyourlover.com'){
    helperRequests++
    assert.equal(u.searchParams.get('origin'),'https://img.synthetic.example');assert.equal(u.pathname,'/loader')
    return route.fulfill({status:200,contentType:'text/html',body:'<script>addEventListener("message",e=>{if(e.data?.op==="load"){parent.postMessage({op:"result",nonce:e.data.nonce,ok:true,data:'+JSON.stringify(png)+'},"*")}});parent.postMessage({op:"ready"},"*")</script>'})
   }
   if(u.hostname!=='127.0.0.1'){external.push(u.origin);return route.abort()}
   if(u.pathname==='/'&&route.request().resourceType()==='document'){
    const raw=await route.fetch(),headers=raw.headers()
    headers['content-security-policy']=(headers['content-security-policy']||"default-src 'self'")+"; frame-src https://mail-images.beyourlover.com"
    return route.fulfill({response:raw,headers})
   }
   if(m!=='GET'&&u.pathname.startsWith('/api/')){writes.push([m,u.pathname]);return route.abort()}
   if(u.pathname==='/api/emails/'+A+'/byl-customer'){
    customerRequests++
    return route.fulfill({json:{choices:u.searchParams.get('address')?['buyer@example.invalid','alternate@example.invalid']:['buyer@example.invalid'],items:[],outgoing:[],next:null,complete:true}})
   }
   if(u.pathname==='/api/emails/'+A){
    const raw=await route.fetch(),data=await raw.json()
    data.email.fromAddress='buyer@example.invalid';data.email.isRead=true;data.email.isNew=false;data.email.bylCustomerAvailable=true
    data.email.bodyHtml='<p>Synthetic isolated image</p><span data-byl-remote-image="https://img.synthetic.example/path?synthetic=1">External image</span><span data-byl-remote-image="https://127.0.0.1/x">Invalid image</span>';data.email.bodyText='Synthetic isolated image'
    return route.fulfill({response:raw,json:data})
   }
   return route.continue()
  })
  await page.goto(base+'_fixture/erp-launch?source='+A)
  await page.goto(base+'?view=history&accountId='+mb+'&emailId='+A)
  const copy=page.getByRole('button',{name:'复制邮箱 buyer@example.invalid',exact:true}).first()
  await copy.waitFor({state:'visible',timeout:15000})
  await copy.click();assert.equal(await page.evaluate(()=>navigator.clipboard.readText()),'buyer@example.invalid')
  assert.equal(await page.getByRole('status').filter({hasText:'已复制'}).count(),1)
  await page.evaluate(()=>navigator.clipboard.writeText('before'))
  await copy.focus();await copy.press('Enter');assert.equal(await page.evaluate(()=>navigator.clipboard.readText()),'buyer@example.invalid')
  const timeline=page.getByTestId('byl-customer-timeline')
  await timeline.getByRole('button',{name:'复制邮箱 buyer@example.invalid',exact:true}).waitFor({state:'visible'})
  const beforeCustomer=customerRequests
  await timeline.getByRole('button',{name:'复制邮箱 buyer@example.invalid',exact:true}).click()
  assert.equal(await page.evaluate(()=>navigator.clipboard.readText()),'buyer@example.invalid')
  assert.equal(customerRequests,beforeCustomer,'copy must not change customer selection')
  await timeline.getByRole('combobox',{name:'选择客户邮箱'}).selectOption('alternate@example.invalid')
  await timeline.getByRole('button',{name:'复制邮箱 alternate@example.invalid',exact:true}).click()
  assert.equal(await page.evaluate(()=>navigator.clipboard.readText()),'alternate@example.invalid')
  assert.equal(helperRequests,0)
  const image=page.getByRole('button',{name:'显示外部图片 (img.synthetic.example)',exact:true})
  await image.click()
  await page.waitForFunction(()=>[...document.querySelectorAll('.email-body')].some(e=>e.shadowRoot?.querySelector('img[alt="外部图片"]')?.getAttribute('src')?.startsWith('data:image/png;base64,')))
  assert.equal(helperRequests,1);assert.equal(await page.locator('iframe').count(),0)
  assert(!external.length);assert(!writes.length);assert(!errors.length,errors.join(';'))
  console.log(JSON.stringify({mode,clipboardExact:true,keyboardCopy:true,customerCopyAndSelectSeparate:true,copyNoWrite:true,helperOnlyAfterClick:true,invalidPrivateBlocked:true,helperRemoved:true,external:0,writes:0,errors:0}))
  await c.close()
 }
}finally{await browser.close()}
