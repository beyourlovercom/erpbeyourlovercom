import assert from 'node:assert/strict'
import { createServer } from 'vite'
import vue from '@vitejs/plugin-vue'
import { chromium } from '@playwright/test'
const server=await createServer({configFile:false,plugins:[vue()],server:{host:'127.0.0.1',port:4179,strictPort:true}})
let browser
try{
 await server.listen()
 browser=await chromium.launch({headless:true})
 for(const width of [1440,390]){
  const page=await browser.newPage({viewport:{width,height:844}})
  const calls=[]
  const ticket={id:101,number:'#101',subject:'Existing order issue',orderNumber:'43503-VA617A',url:'/ticket-os/101'}
  await page.route('**/exmail/support-triage/'+'a'.repeat(32)+'/tickets',async route=>{
   const data=route.request().postDataJSON();calls.push(data)
   let payload
   if(data.op==='list')payload={tickets:[],revision:5,manualLinksEnabled:true,manualCreateEnabled:true}
   else if(data.op==='search_orders')payload={orders:[{id:7,number:'43503-VA617A',status:'completed',openTickets:1}],revision:5}
   else if(data.op==='search')payload={tickets:[ticket],revision:5}
   else if(data.op==='create_ticket')payload={tickets:[ticket],revision:6,manualLinksEnabled:true,manualCreateEnabled:true}
   else if(data.op==='add')payload={tickets:[ticket],revision:6,manualLinksEnabled:true,manualCreateEnabled:true}
   else if(data.op==='preview')payload={...ticket,priority:'normal',assignee:'Synthetic owner',orders:[{id:7,number:'43503-VA617A'}],notes:[{text:'Synthetic note'}],conversation:{total:1,inboundTotal:1,acceptedReplyTotal:0,waiting:'reply_history_unknown'}}
   else throw Error('Unexpected fixture action '+data.op)
   await route.fulfill({json:payload})
  })
  await page.goto('http://127.0.0.1:4179/tests/e2e/fixtures/mail-ticket-flow.html')
  await page.getByRole('tab',{name:'＋ 新建工单'}).waitFor()
  assert.equal(await page.getByRole('button',{name:'确认新建并关联'}).isDisabled(),true)
  await page.getByLabel('搜索订单号',{exact:true}).fill('43503')
  await page.getByRole('button',{name:'搜索',exact:true}).click()
  await page.getByRole('button',{name:'选择订单'}).click()
  await page.getByText('该订单已有 1 个未完结工单。',{exact:false}).waitFor()
  await page.getByLabel('工单主题').fill('Synthetic human edited')
  await page.getByLabel('问题类型').selectOption('return_refund')
  await page.getByLabel('优先级').selectOption('urgent')
  await page.getByLabel('问题描述 / 内部备注').fill('Synthetic note')
  assert.equal(calls.filter(c=>c.op==='create_ticket').length,0)
  const overflow=await page.locator('#fixture').evaluate(el=>el.scrollWidth>el.clientWidth+1)
  assert.equal(overflow,false)
  const submit=page.getByRole('button',{name:'确认新建并关联'})
  await submit.scrollIntoViewIfNeeded()
  const box=await submit.boundingBox();assert.ok(box && box.x>=0 && box.x+box.width<=width+1)
  await submit.click();await page.getByText('已新建并关联工单。').waitFor()
  assert.equal(calls.filter(c=>c.op==='create_ticket').length,1)
  assert.equal(calls.find(c=>c.op==='create_ticket').order_id,7)
  await page.getByRole('button',{name:'查看工单',exact:true}).click()
  const drawer=page.getByRole('dialog',{name:'工单快看'})
  await drawer.getByText('Synthetic owner').waitFor()
  assert.equal(calls.filter(c=>c.op==='preview').length,1)
  const drawerBox=await drawer.boundingBox()
  const viewportRight=await page.evaluate(()=>document.documentElement.clientWidth)
  assert.ok(drawerBox && drawerBox.width<=Math.min(580,viewportRight) && Math.abs(drawerBox.x+drawerBox.width-viewportRight)<=2,JSON.stringify({width,viewportRight,drawerBox}))
  await page.keyboard.press('Escape')
  await drawer.waitFor({state:'detached'})
  await page.getByRole('button',{name:'查看工单',exact:true}).waitFor()
  await page.reload();await page.getByRole('tab',{name:'关联已有工单'}).click()
  await page.getByLabel('搜索订单编号').fill('435')
  await page.getByRole('button',{name:'搜索',exact:true}).click()
  await page.getByRole('button',{name:'选择工单'}).click()
  await page.getByRole('button',{name:'确认关联已有工单'}).click()
  await page.getByText('已确认关联。').waitFor()
  assert.equal(calls.filter(c=>c.op==='add').length,1)
  assert.equal(calls.filter(c=>c.op==='create_ticket').length,1)
  await page.close();console.log('MAIL_TICKET_BROWSER_PASS width='+width)
 }
}finally{await browser?.close();await server.close()}
