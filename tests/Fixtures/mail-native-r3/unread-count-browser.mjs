import assert from 'node:assert/strict'
const {chromium,devices}=await import(process.env.PLAYWRIGHT_MODULE||'playwright')
const base=process.env.MAIL_NATIVE_FIXTURE_URL||'http://127.0.0.1:46223/',mb='a'.repeat(32),source=mb+'~'+'c'.repeat(32)+'~inbox'
assert.equal(new URL(base).hostname,'127.0.0.1')
const b=await chromium.launch({headless:true,...(process.env.CHROME_PATH?{executablePath:process.env.CHROME_PATH}:{})})
try{
 for(const mode of ['desktop','mobile']){
  const p=await b.newPage(mode==='desktop'?{viewport:{width:1440,height:900}}:devices['iPhone 13'])
  const errors=[],external=[],results=[]
  p.on('pageerror',e=>errors.push(e.message))
  p.on('response',async r=>{if(r.url().includes('/api/emails?')&&r.status()===200){const x=await r.json().catch(()=>null);if(x?.bylUnreadCounts)results.push(x.bylUnreadCounts[mb])}})
  await p.route('**/*',r=>{const u=new URL(r.request().url());if(u.hostname!=='127.0.0.1'){external.push(u.hostname);return r.abort()}return r.continue()})
  await p.goto(base+'_fixture/erp-launch?source='+source)
  if(mode==='mobile'){const back=p.getByRole('button',{name:'返回邮件列表'});await back.waitFor({timeout:10000});await back.click();await p.getByRole('button',{name:'打开邮箱导航'}).click()}
  await p.getByTestId('byl-unread-view').click()
  if(mode==='mobile'){await p.getByRole('button',{name:'打开邮箱导航'}).waitFor({timeout:10000});await p.getByRole('button',{name:'打开邮箱导航'}).click()}
  await p.waitForFunction(()=>document.querySelector('[data-testid=byl-unread-total]')?.textContent?.trim()!=='—')
  const before=Number(await p.getByTestId('byl-unread-total').textContent())
  assert(before>0&&results.includes(before),'display exact canonical total')
  if(mode==='desktop'){
    await p.getByText('Shipping update',{exact:true}).first().click()
    await p.waitForFunction(n=>document.querySelector('[data-testid=byl-unread-total]')?.textContent?.trim()===String(n),before-1)
    assert(await p.getByText('Shipping update',{exact:true}).first().count()>0,'frozen visit preserves opened unread row')
  }
  assert.equal(errors.length,0,errors.join(';'));assert.equal(external.length,0,external.join(';'))
  console.log(JSON.stringify({mode,exactCanonical:before,afterMark:mode==='desktop'?before-1:null,errors:0,external:0}))
  await p.close()
 }
}finally{await b.close()}
