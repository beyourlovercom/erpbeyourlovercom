import assert from 'node:assert/strict'
const {chromium,devices}=await import(process.env.PLAYWRIGHT_MODULE||'playwright')
const base=process.env.MAIL_NATIVE_FIXTURE_URL||'http://127.0.0.1:46788/'
assert.equal(new URL(base).hostname,'127.0.0.1')
const browser=await chromium.launch({headless:true,...(process.env.CHROME_PATH?{executablePath:process.env.CHROME_PATH}:{})})
const id='a'.repeat(32),duplicate='b'.repeat(32)
const row=(job,subject)=>({id:job,message_id:'<'+job+'@beyourlover.com>',original_source:'vita_local_sent',folder:'local_sent',subject,from:'vita@beyourlover.com',to:'buyer@example.invalid',snippet:'Synthetic text',accepted_at:1766400000})
try{
 for(const mode of ['desktop','mobile']){
  const p=await browser.newPage(mode==='desktop'?{viewport:{width:1440,height:900}}:devices['iPhone 13'])
  const errors=[],external=[],requests=[];let denied=false
  p.on('pageerror',e=>errors.push(e.message))
  await p.addInitScript(()=>Object.defineProperty(document,'visibilityState',{configurable:true,get:()=>window.__localHidden?'hidden':'visible'}))
  await p.route('**/*',async r=>{
    const u=new URL(r.request().url()),method=r.request().method()
    if(u.hostname!=='127.0.0.1'){external.push(u.pathname);return r.abort()}
    requests.push([method,u.pathname])
    if(method==='POST'&&u.pathname.endsWith('/send'))return r.abort()
    if(u.pathname.startsWith('/vita/api/vita-local-sent')){
      if(denied)return r.fulfill({status:403,json:{error:{message:'Synthetic revoke'}}})
      if(u.pathname.endsWith('/'+id))return r.fulfill({json:{...row(id,'Synthetic local original'),fixture_only:true,text:'Genuine synthetic original body',body_html:'<p>Genuine synthetic original body</p>'}})
      const q=u.searchParams.get('q')||'',rows=[{...row(id,'Synthetic local original'),fixture_only:true},row(duplicate,'Remote duplicate')].filter(x=>!q||x.subject.toLowerCase().includes(q.toLowerCase()))
      return r.fulfill({json:{source:'vita_local_sent',items:rows,total:rows.length,next:null}})
    }
    if(u.pathname.startsWith('/vita/api/')||u.pathname.startsWith('/vita/assets/')){
      const url=base+u.pathname.slice('/vita/'.length)+u.search
      const response=await r.fetch({url})
      if(u.pathname==='/vita/api/emails'&&response.ok()){
        const payload=await response.json()
        if(payload.emails?.length)payload.emails[0].messageId='<'+duplicate+'@beyourlover.com>'
        return r.fulfill({response,json:payload})
      }
      return r.fulfill({response})
    }
    return r.continue()
  })
  await p.goto(base+'_fixture/erp-launch')
  await p.goto(base+'vita/?view=sent')
  const section=p.getByRole('region',{name:'Vita 本地已发送'})
  await section.waitFor({timeout:15000})
  await section.getByRole('button',{name:/Vita 本地已发送/}).click()
  await section.getByText('Synthetic local original',{exact:true}).waitFor()
  await section.getByText('限时历史验收原件（不归档、不补发）',{exact:true}).waitFor()
  assert.equal(await section.getByText('Remote duplicate',{exact:true}).count(),0)
  await section.getByRole('button',{name:/Synthetic local original/}).click()
  await section.getByText(/SMTP 已受理 · 本地真实原件/).waitFor()
  assert(await section.getByText('Genuine synthetic original body',{exact:true}).count()>=1)
  await p.evaluate(()=>{window.__localHidden=true;document.dispatchEvent(new Event('visibilitychange'))})
  assert.equal(await section.getByText('Genuine synthetic original body',{exact:true}).count(),0)
  assert.equal(await section.getByText('Synthetic local original',{exact:true}).count(),0)
  await p.evaluate(()=>{window.__localHidden=false;document.dispatchEvent(new Event('visibilitychange'))})
  await section.getByText('Synthetic local original',{exact:true}).waitFor()
  const search=p.getByPlaceholder('搜索邮件...')
  await search.fill('No such local')
  await section.getByRole('button',{name:/独立原件.*0/}).waitFor()
  assert.equal(await section.getByRole('button',{name:/独立原件/}).getAttribute('aria-expanded'),'false')
  assert.equal(await section.getByText('Synthetic local original',{exact:true}).count(),0)
  await search.fill('Synthetic local')
  await section.getByText('Synthetic local original',{exact:true}).waitFor()
  assert.equal(await section.getByRole('button',{name:/独立原件/}).getAttribute('aria-expanded'),'true')
  denied=true;await search.fill('Synthetic')
  await section.waitFor({state:'detached'})
  assert(!requests.some(([m,path])=>m==='POST'&&path.endsWith('/send')))
  assert.equal(errors.length,0,errors.join(';'));assert.equal(external.length,0,external.join(';'))
  console.log(JSON.stringify({mode,localFixtureLabel:true,actualDetail:true,dedupVisibleRemote:true,query:true,revokedHidden:true,sends:0,errors:0,external:0}))
  await p.unrouteAll({behavior:'wait'});await p.close()
 }
}finally{await browser.close()}
