import {readFile} from 'node:fs/promises';
import {expect,test,type BrowserContext} from '@playwright/test';
import {loginThroughUi,syntheticUsers} from '../support/auth-helpers';
test.skip(process.env.BYL_E2E_SUITE!=='billing-manager-finance','Disposable finance fixture');
test('reviewed original, verified fees, trend, CSV and replacement invalidate old amount',async({browser})=>{
 const users=syntheticUsers(),run=(process.env.BYL_E2E_RUN_ID??'').replace(/[^a-z0-9]/gi,'');
 const contexts:BrowserContext[]=[];const errors:string[]=[];
 const make=async(email:string,password:string)=>{const c=await browser.newContext({baseURL:process.env.BYL_E2E_BASE_URL});contexts.push(c);const p=await c.newPage();p.on('pageerror',e=>errors.push(e.message));await loginThroughUi(p,{email,password});return p};
 const base='/accounting/billing-manager';
 try{
  const op=await make(users.logisticsOperator.email,users.logisticsOperator.password);
  const reviewer=await make('billing-reviewer-'+run+'@byl-e2e.invalid',users.authorized.password);
  await op.goto(base+'?month=2026-11');await op.locator('.matrix .cell').nth(10).click();
  await expect(op.getByRole('heading',{name:'上传账单'})).toBeVisible();
  const original=new URL(op.url()).pathname;const warehouse=original.split('/').at(-2);
  const trend=base+'/warehouse-trends?warehouse='+warehouse+'&year=2026&mode=actual';
  expect((await op.goto(trend))?.status()).toBe(403);
  await op.goto(original);
  await op.locator('.review select').first().selectOption('CNY');
  await op.locator('input[type=file]').setInputFiles({name:'original.csv',mimeType:'text/csv',buffer:Buffer.from('fee,amount\nshipping,21900')});
  await op.getByRole('button',{name:'确认上传',exact:true}).click();
  await expect(op.getByText('V1',{exact:true})).toBeVisible();
  await reviewer.goto(original);
  reviewer.once('dialog',d=>d.accept());await reviewer.getByRole('button',{name:'审核通过',exact:true}).click();
  await expect(reviewer.getByRole('button',{name:'审核通过',exact:true})).toHaveCount(0);
  await reviewer.getByRole('button',{name:'读取当前原件费用'}).click();
  for(const [label,value] of Object.entries({'核实原件合计':'21900','客户实际履约':'19800','网红实际履约':'2100','仓储':'0','入库':'0','实际海运':'0','空运':'0','其他独立费用':'0'})){
   await reviewer.getByLabel(label,{exact:true}).fill(value);
  }
  await reviewer.locator('.review textarea').fill('Synthetic fixture: verified allocation and original total.');
  await reviewer.getByLabel('已核实当前原件、结算月、币种、完整金额和客户/网红归属；非履约费用已单列。').check();
  await reviewer.getByRole('button',{name:'确认费用核实'}).click();
  await expect(reviewer.getByText(/费用核实已保存 V1/)).toBeVisible();
  await reviewer.goto(trend);
  const row=reviewer.locator('.trend tbody tr').filter({hasText:'2026-11'});
  await expect(row).toContainText('21,900.00');await expect(row).toContainText('8.76%');
  await expect(reviewer.locator('.trend tbody tr')).toHaveCount(12);
  await expect(reviewer.getByRole('columnheader',{name:'原币账单总额'})).toBeVisible();
  await expect(reviewer.getByRole('columnheader',{name:'最近同步覆盖（原币）'})).toBeVisible();
  await expect(reviewer.locator('.trend tbody tr').filter({hasText:'2026-10'})).toContainText('未上传账单');
  await reviewer.setViewportSize({width:1440,height:1000});
  await reviewer.locator('.trend').screenshot({path:process.env.BYL_E2E_RUN_ROOT+'/billing-manager-finance.png'});
  const d=reviewer.waitForEvent('download');await reviewer.getByRole('link',{name:'导出 CSV'}).click();
  const downloaded=await d;const csv=(await readFile((await downloaded.path())!)).toString();expect(csv).toContain('21900');expect(csv).toContain('8.76');
  await reviewer.locator('.trend select').nth(1).selectOption('assessment');
  await expect(reviewer).toHaveURL(/mode=assessment/);
  await expect(row).toContainText('待核实');
  await op.goto(original);await op.locator('.review select').first().selectOption('CNY');await op.locator('input[type=file]').setInputFiles({name:'corrected.csv',mimeType:'text/csv',buffer:Buffer.from('fee,amount\nshipping,20900')});
  await op.getByRole('button',{name:'确认重新上传',exact:true}).click();await expect(op.getByText('V2',{exact:true})).toBeVisible();
  await reviewer.goto(trend);await expect(row).toContainText('待审核');await expect(row).not.toContainText('21,900.00');await expect(row).not.toContainText('8.76%');
  expect(errors).toEqual([]);
 }finally{for(const c of contexts)await c.close()}
});

test('NY history reuses the trend UI but leaves formal finance unverified',async({browser})=>{
 const users=syntheticUsers(),run=(process.env.BYL_E2E_RUN_ID??'').replace(/[^a-z0-9]/gi,'');
 const {execFileSync}=await import('node:child_process');
 const id=execFileSync('php',['tests/e2e/support/provision-ny-historical-observation.php'],{encoding:'utf8'}).trim();
 expect(id).toMatch(/^\d+$/);
 const c=await browser.newContext({baseURL:process.env.BYL_E2E_BASE_URL});const p=await c.newPage();
 try{
  await loginThroughUi(p,{email:'billing-reviewer-'+run+'@byl-e2e.invalid',password:users.authorized.password});
  await p.goto('/accounting/billing-manager/warehouse-trends?warehouse='+id+'&year=2026&mode=actual');
  const region=p.getByTestId('historical-billing-observation');
  await expect(region.getByRole('heading',{name:/美东纽约仓.*历史账单归类/})).toBeVisible();
  await expect(region.locator('tbody tr')).toHaveCount(9);
  await expect(region.locator('tbody tr').first()).toContainText('2026-01 至 2026-02');
  await expect(region.locator('tbody tr').first()).toContainText('待审核');
  await expect(region.locator('svg circle')).toHaveCount(18);
  await expect(p.locator('.tiles')).toContainText('0 / 12 月');
  await p.setViewportSize({width:390,height:844});
  await expect(region).toBeVisible();
  expect(await region.locator('.scroll').evaluate(el=>el.clientWidth<=390)).toBe(true);
 }finally{await c.close()}
});
