import {readFile} from 'node:fs/promises';
import { expect,test,type BrowserContext } from '@playwright/test';
import { loginThroughUi,syntheticUsers } from '../support/auth-helpers';

test.skip(process.env.BYL_E2E_SUITE!=='billing-manager-core','Dedicated disposable billing fixture');
test('six warehouse matrix, role scope, original archive, current review and correction',async({browser,page})=>{
    const users=syntheticUsers(),run=(process.env.BYL_E2E_RUN_ID??'').replace(/[^a-z0-9]/gi,'');
    const base='/accounting/billing-manager';
    const contexts:BrowserContext[]=[];
    const errors:string[]=[];
    const make=async(email:string,password:string)=>{
        const ctx=await browser.newContext({baseURL:process.env.BYL_E2E_BASE_URL});contexts.push(ctx);
        const p=await ctx.newPage();p.on('pageerror',e=>errors.push(e.message));await loginThroughUi(p,{email,password});return p;
    };
    try{
        const operator=await make(users.logisticsOperator.email,users.logisticsOperator.password);
        const reviewer=await make('billing-reviewer-'+run+'@byl-e2e.invalid',users.authorized.password);
        const overseas=await make('billing-overseas-'+run+'@byl-e2e.invalid',users.authorized.password);
        await operator.goto(base+'?month=2026-11');
        await expect(operator.locator('.matrix .cell')).toHaveCount(12);
        await operator.locator('.matrix .cell').nth(10).click();
        await expect(operator.getByRole('heading',{name:'上传账单'})).toBeVisible();
        const originalPath=new URL(operator.url()).pathname;
        await operator.locator('input[type=file]').setInputFiles({name:'original.csv',mimeType:'text/csv',buffer:Buffer.from('fee,amount\nshipping,10')});
        await operator.getByRole('button',{name:'确认上传',exact:true}).click();
        await expect(operator.getByText('V1',{exact:true})).toBeVisible();
        await expect(operator.getByRole('button',{name:'审核通过',exact:true})).toHaveCount(0);
        await reviewer.goto(base+'?month=2026-11');
        await expect(reviewer.locator('.matrix .cell')).toHaveCount(72);
        await expect(reviewer.locator('.matrix .pending')).toHaveCount(1);
        await reviewer.getByRole('link',{name:'审核通过',exact:true}).click();
        reviewer.once('dialog',d=>d.accept());await reviewer.getByRole('button',{name:'审核通过',exact:true}).click();
        await expect(reviewer.getByText('审核记录',{exact:true})).toBeVisible();
        await expect(reviewer.getByRole('button',{name:'审核通过',exact:true})).toHaveCount(0);
        const download=reviewer.waitForEvent('download');await reviewer.getByRole('link',{name:'下载原始账单',exact:true}).click();
        const downloaded=await download;expect(downloaded.suggestedFilename()).toBe('original.csv');expect((await readFile((await downloaded.path())!)).toString()).toBe('fee,amount\nshipping,10');
        await reviewer.goto(base+'?month=2026-11');await expect(reviewer.locator('.matrix .approved')).toHaveCount(1);
        await operator.goto(originalPath);
        await operator.locator('input[type=file]').setInputFiles({name:'corrected.csv',mimeType:'text/csv',buffer:Buffer.from('fee,amount\nshipping,20')});
        await operator.getByRole('button',{name:'确认重新上传',exact:true}).click();
        await expect(operator.getByText('V2',{exact:true})).toBeVisible();
        await expect(operator.getByRole('link',{name:'下载',exact:true})).toHaveCount(2);
        await reviewer.goto(base+'?month=2026-11');
        await expect(reviewer.locator('.matrix .pending')).toHaveCount(1);
        await expect(reviewer.locator('.matrix .approved')).toHaveCount(0);
        await reviewer.setViewportSize({width:1440,height:1000});
        await reviewer.locator('.bm').screenshot({path:process.env.BYL_E2E_RUN_ROOT+'/billing-manager-core.png'});
        if(process.env.BYL_E2E_BILLING_GUIDE_CAPTURE==='1')await reviewer.locator('.bm').screenshot({path:'public/assets/guides/help-center-v1/billing-manager-core-v13.png'});
        await reviewer.setViewportSize({width:390,height:844});await expect(reviewer.locator('.matrix .cell')).toHaveCount(72);
        await overseas.goto(base+'?month=2026-11');await expect(overseas.locator('.matrix .cell')).toHaveCount(60);
        const denial=await overseas.goto(originalPath);expect(denial?.status()).toBe(404);
        expect(errors).toEqual([]);
    }finally{for(const context of contexts)await context.close()}
});
