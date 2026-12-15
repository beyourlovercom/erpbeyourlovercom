import { expect, test } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import path from 'node:path';
import { loginThroughUi, syntheticUsers } from '../support/auth-helpers';

test.skip(process.env.BYL_E2E_SUITE !== 'logistics-cost-control', 'Dedicated disposable logistics cost fixture required');

test('Logistics cost: operator upload, finance publish, dual sources, filter, export, settings and mobile', async ({page,browser}) => {
    const users=syntheticUsers();
    const file=path.join(process.env.BYL_E2E_RUN_ROOT!, 'synthetic-logistics-cost.xlsx');
    execFileSync('php',['-r',
        'require "vendor/autoload.php"; $b=new PhpOffice\\PhpSpreadsheet\\Spreadsheet; $s=$b->getActiveSheet(); $s->setTitle("万宇运通"); $s->fromArray([["发货日期","订单号","部门","追踪单号","金额"],["2026-11-12","E2E-C-001","B站007","4PXTEST01",100],[null,null,null,null,100]]); (new PhpOffice\\PhpSpreadsheet\\Writer\\Xlsx($b))->save($argv[1]);',
        file]);
    const operatorContext=await browser.newContext({baseURL:process.env.BYL_E2E_BASE_URL});
    try {
        const operator=await operatorContext.newPage();
        await loginThroughUi(operator,users.logisticsOperator);
        await operator.goto('/logistics/cost-bill-upload?month=2026-11');
        await expect(operator.getByRole('heading',{name:'物流账单上传',exact:true,level:2})).toBeVisible();
        await expect(operator.getByRole('button',{name:'读取官网销售额'})).toHaveCount(0);
        await operator.locator('input[type=file]').setInputFiles(file);
        await operator.getByRole('button',{name:'校验并归档'}).click();
        await expect(operator.locator('.lc [role=status]')).toContainText('原件已归档');
        await expect(operator.getByText('校验异常 0 项')).toBeVisible();
        await expect(operator.getByRole('button',{name:'确认发布本月账单'})).toHaveCount(0);
        await operator.getByRole('button',{name:'校验并归档'}).click();
        await expect(operator.locator('.lc [role=status]')).toContainText('原件已归档');
    } finally { await operatorContext.close(); }
    const errors:string[]=[];
    page.on('pageerror',e=>errors.push(e.message));
    await loginThroughUi(page,users.authorized);
    await page.setViewportSize({width:1440,height:1000});
    await page.goto('/accounting/logistics-cost?month=2026-11');
    await expect(page.getByRole('heading',{name:'物流费用统计',exact:true,level:2})).toBeVisible();
    await page.getByRole('button',{name:'查看待确认版本'}).click();
    await page.getByRole('button',{name:/#\d+ · synthetic-logistics-cost.xlsx/}).click();
    page.once('dialog',d=>d.accept());
    await page.getByRole('button',{name:'确认发布本月账单'}).click();
    await expect(page.getByText(/当前发布版本 #/)).toBeVisible();
    await page.getByRole('button',{name:'物流账单 + 网站销售'}).click();
    await expect(page.getByText('E2E-C-001',{exact:true})).toBeVisible();
    await expect(page.getByText(/已知账单总额 ¥100.00/)).toBeVisible();
    await expect(page.getByText(/完整预算状态待核/)).toBeVisible();
    await page.getByPlaceholder('搜索订单号 / 费用编号').fill('NO_MATCH');
    await expect(page.getByText('E2E-C-001',{exact:true})).toHaveCount(0);
    await page.getByPlaceholder('搜索订单号 / 费用编号').fill('');
    const download=page.waitForEvent('download');
    await page.getByRole('button',{name:'导出明细'}).click();
    expect((await download).suggestedFilename()).toContain('2026-11-bill.csv');
    await page.getByRole('button',{name:'双源对账'}).click();
    await expect(page.getByText('口径待核',{exact:true})).toHaveCount(4);
    await expect(page.getByRole('heading',{name:'已匹配单票费用核对'})).toBeVisible();
    await page.getByRole('button',{name:'ERP统计',exact:true}).click();
    await page.getByRole('button',{name:'读取历史统计'}).click();
    await expect(page.getByRole('img',{name:'月度客户运费率趋势'})).toBeVisible();
    await page.getByRole('button',{name:'核算设置 / 情景测算'}).click();
    await expect(page.getByText(/不改变公司正式核算标准/)).toBeVisible();
    await page.getByRole('button',{name:'关闭测算'}).click();
    await page.getByRole('button',{name:'物流账单 + 网站销售'}).click();
    await page.screenshot({path:path.join(process.env.BYL_E2E_RUN_ROOT!,'logistics-cost-synthetic.png'),fullPage:true});
    if(process.env.BYL_E2E_LOGISTICS_GUIDE_CAPTURE==='1')await page.locator('.lc').screenshot({path:'public/assets/guides/help-center-v1/logistics-cost-control-v12.png'});
    await page.setViewportSize({width:390,height:844});
    await expect(page.getByRole('heading',{name:'物流费用统计',exact:true,level:2})).toBeVisible();
    expect(errors).toEqual([]);
});
