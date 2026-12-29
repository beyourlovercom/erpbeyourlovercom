import assert from 'node:assert/strict'
const {chromium,devices}=await import(process.env.PLAYWRIGHT_MODULE||'playwright')
const base=process.env.MAIL_NATIVE_FIXTURE_URL||'http://127.0.0.1:46782/'
assert.equal(new URL(base).hostname,'127.0.0.1')
const id=c=>'a'.repeat(32)+'~'+c.repeat(32)+'~inbox'
const b=await chromium.launch({headless:true,...(process.env.CHROME_PATH?{executablePath:process.env.CHROME_PATH}:{})})
try {
 for (const mode of ['desktop','mobile']) {
   const p=await b.newPage(mode==='desktop'?{viewport:{width:1440,height:900}}:devices['iPhone 13'])
   const errors=[],external=[],calls=[]
   p.on('pageerror',e=>errors.push(e.message))
   await p.route('**/*',r=>{const u=new URL(r.request().url());if(u.hostname!=='127.0.0.1'||u.pathname==='/api/private-leak'){external.push(u.hostname+u.pathname);return r.abort()}calls.push([r.request().method(),u.pathname]);return r.continue()})
   await p.goto(base+'_fixture/erp-launch?source='+id('b'))
   await p.getByRole('button',{name:'转发原邮件',exact:true}).waitFor({timeout:15000})
   await p.getByRole('button',{name:'回复',exact:true}).click()
   await p.getByPlaceholder(/输入回复内容/).waitFor()
   assert((await p.locator('body').innerText()).includes('buyer@example.invalid'))
   // No typing or sending. Change source via authorized fixture launch.
   await p.goto(base+'_fixture/erp-launch?source='+id('a'))
   await p.getByText('原件回复地址无法核实或为本方邮箱，不能自动回复。',{exact:true}).waitFor({timeout:15000})
   assert.equal(await p.getByRole('button',{name:'回复',exact:true}).isEnabled(),true)
   await p.getByRole('button',{name:'回复',exact:true}).click()
   await p.waitForURL('**/compose?**')
   await p.getByRole('status').filter({hasText:'当前为独立新邮件'}).waitFor()
   assert.equal(await p.getByPlaceholder('输入邮箱，回车添加').inputValue(),'')
   assert(!(await p.locator('body').innerText()).includes('原邮件引用（保留 HTML，图片及附件未附带）'))
   assert.equal(await p.getByRole('button',{name:'发送邮件',exact:true}).isDisabled(),true)
   await p.screenshot({path:'manual-reply-'+mode+'.png'})
   await p.goto(base+'_fixture/erp-launch?source='+id('a'))
   await p.getByRole('button',{name:'转发原邮件',exact:true}).click()
   await p.waitForURL('**/compose?**')
   await p.getByText('原邮件引用（保留 HTML，图片及附件未附带）',{exact:true}).waitFor()
   assert.equal(await p.getByPlaceholder('输入邮箱，回车添加').inputValue(),'')
   assert(await p.locator('table').count()>0)
   assert((await p.getByPlaceholder('输入邮件主题...').inputValue()).startsWith('Fwd:'))
   assert.equal(await p.getByRole('button',{name:'发送邮件',exact:true}).isDisabled(),true)
   await p.screenshot({path:'forward-'+mode+'.png'})
   assert.equal(await p.evaluate(()=>document.documentElement.scrollWidth-innerWidth),0)
   assert.equal(errors.length,0,errors.join(';'));assert.equal(external.length,0,external.join(';'))
   assert(!calls.some(([method,path])=>method==='POST'&&path.endsWith('/send')))
   console.log(JSON.stringify({mode,normalCanonicalReply:true,manualBlankRecipient:true,forwardOriginalHtml:true,external:0,send:0,errors:0,horizontalOverflow:0}))
   await p.close()
 }
} finally {await b.close()}
