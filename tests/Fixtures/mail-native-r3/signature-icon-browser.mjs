import assert from 'node:assert/strict'
import fs from 'node:fs'
const {chromium,devices}=await import(process.env.PLAYWRIGHT_MODULE||'playwright')
const base=process.env.MAIL_NATIVE_FIXTURE_URL||'http://127.0.0.1:46223/',mb='a'.repeat(32),source=mb+'~'+'b'.repeat(32)+'~inbox'
assert.equal(new URL(base).hostname,'127.0.0.1')
const icon=JSON.parse(fs.readFileSync(new URL('../../../apps/byl-mail-center/signature_icons.json',import.meta.url),'utf8'))['email-icon01.png']
assert(icon.startsWith('data:image/png;base64,'))
const b=await chromium.launch({headless:true,...(process.env.CHROME_PATH?{executablePath:process.env.CHROME_PATH}:{})})
try{
 for(const mode of ['desktop','mobile']){
  const p=await b.newPage(mode==='desktop'?{viewport:{width:1440,height:900}}:devices['iPhone 13'])
  const external=[],errors=[]
  p.on('pageerror',e=>errors.push(e.message))
  await p.route('**/*',async r=>{const u=new URL(r.request().url());if(u.protocol==='data:')return r.continue();if(u.hostname!=='127.0.0.1'||u.pathname==='/api/private-leak'){external.push(u.hostname+u.pathname);return r.abort()}
   if(u.pathname==='/api/emails/'+source){const response=await r.fetch();const json=await response.json();if(response.ok()&&json.email)json.email.bodyHtml='<p>Fixed signature fixture</p><img data-byl-signature-icon="email-icon01.png" alt="Known icon"><img src="https://external.example.invalid/pixel" data-byl-signature-icon="unknown.png" alt="Unknown icon"><span data-byl-remote-image="https://external.example.invalid/remote">External blocked</span>';return r.fulfill({response,json})}
   return r.continue()
  })
  await p.goto(base+'_fixture/erp-launch?source='+source)
  const known=p.locator('img[alt="Known icon"]').first(),unknown=p.locator('img[alt="Unknown icon"]').first()
  await known.waitFor({timeout:15000})
  assert.equal(await known.getAttribute('src'),icon)
  assert.equal(await unknown.getAttribute('src'),null)
  assert.equal(await p.locator('img[src^="https:"]').count(),0)
  assert.equal(external.length,0,external.join(';'));assert.equal(errors.length,0,errors.join(';'))
  assert.equal(await p.evaluate(()=>document.documentElement.scrollWidth-innerWidth),0)
  console.log(JSON.stringify({mode,exactExistingCompanyPng:true,unknownBlocked:true,external:0,errors:0}))
  await p.close()
 }
}finally{await b.close()}
