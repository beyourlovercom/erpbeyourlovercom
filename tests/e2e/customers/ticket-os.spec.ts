import { expect, test } from '@playwright/test';
import { loginThroughUi, syntheticUsers, authenticateUnauthorizedThroughFortify } from '../support/auth-helpers';
import { installBrowserGuards } from '../support/browser-guards';

test.skip(process.env.BYL_E2E_SUITE !== 'ticket-os', 'Dedicated opt-in Ticket OS workspace suite.');

test('Ticket OS creates, diagnoses, updates and reloads a real local support ticket', async ({ context, page }) => {
    const guard = await installBrowserGuards(context, page);
    await loginThroughUi(page, syntheticUsers().authorized);
    await page.goto('/ticket-os');
    await expect(page.getByRole('heading', { name: '全部工单', exact: true })).toBeVisible();
    await page.getByRole('button', { name: '新建工单', exact: true }).click();
    await page.getByLabel('主题', { exact: true }).fill('E2E synthetic complaint');
    await page.getByLabel('客户反馈与处理描述').fill('Synthetic failure');
    await page.getByRole('button', { name: '保存工单', exact: true }).click();
    await expect(page).toHaveURL(/\/ticket-os\/\d+$/u);
    await expect(page.getByRole('heading', { name: 'E2E synthetic complaint', exact: true })).toBeVisible();
    await page.getByLabel('问题分类').selectOption('function');
    await page.getByLabel('故障现象').fill('Synthetic malfunction');
    await page.getByLabel('根因').fill('Synthetic inspection finding');
    await page.getByLabel('责任方').selectOption('factory');
    await page.getByLabel('证据编号或说明').fill('TEST-EVIDENCE-01');
    await page.getByRole('button', { name: '登记归因记录' }).click();
    await expect(page.getByText('Synthetic malfunction', { exact: true })).toBeVisible();
    await page.getByPlaceholder('仅限 ERP 内部处理记录').fill('Synthetic internal note');
    await page.getByRole('button', { name: '添加备注' }).click();
    await expect(page.getByText('Synthetic internal note', { exact: true })).toBeVisible();
    await page.getByLabel('状态', { exact: true }).selectOption('resolved');
    await page.getByRole('button', { name: '保存工单', exact: true }).click();
    await expect(page.getByLabel('状态', { exact: true })).toHaveValue('resolved');
    await page.reload();
    await expect(page.getByLabel('状态', { exact: true })).toHaveValue('resolved');
    await expect(page.getByText('Synthetic malfunction', { exact: true })).toBeVisible();
    await expect(page.getByText('Synthetic internal note', { exact: true })).toBeVisible();
    await page.goto('/ticket-os/quality');
    await expect(page.locator('#main-content').getByRole('heading', {name:'产品质量分析',exact:true})).toBeVisible();
    await expect(page.getByRole('row').filter({hasText:'功能失效'}).filter({hasText:'工厂'})).toHaveCount(1);
    await guard.assertClean();
});

test('V1.2 workspace preview, filters, audience drafts, mailbox demo and settings stay isolated', async ({ context,page })=>{
    const guard=await installBrowserGuards(context,page,{allowedNavigationAbortPaths:['/ticket-os/reports/export']})
    await loginThroughUi(page,syntheticUsers().authorized)
    for(const name of ['UI8 preview A','UI8 preview B']){
      await page.goto('/ticket-os')
      await page.getByRole('button',{name:'新建工单',exact:true}).click()
      await page.getByLabel('主题',{exact:true}).fill(name)
      await page.getByRole('button',{name:'保存工单',exact:true}).click()
      await expect(page).toHaveURL(/\/ticket-os\/\d+$/u)
    }
    await page.goto('/ticket-os?q=UI8%20preview')
    const pane=page.getByTestId('ticket-detail-pane')
    await expect(pane.getByRole('heading',{name:'UI8 preview B',exact:true})).toBeVisible()
    await page.getByLabel('右侧处理工单').selectOption({label:await page.getByLabel('右侧处理工单').locator('option').filter({hasText:'UI8 preview A'}).textContent()??''})
    await expect(pane.getByRole('heading',{name:'UI8 preview A',exact:true})).toBeVisible()
    if (process.env.BYL_TICKET_CORE_ONLY === '1') {
      await expect(pane.locator('.ticket-mail-panel')).toHaveCount(0)
      for (const path of ['/ticket-os?view=mail','/ticket-os?view=settings','/ticket-os/claims','/ticket-os/reports']) {
        expect((await context.request.get(path)).status()).toBe(404)
      }
      await guard.assertClean()
      return
    }
    const mail=pane.locator('.ticket-mail-panel')
    await mail.getByLabel('邮件回复草稿').fill('Customer local draft')
    await mail.getByRole('button',{name:'工厂邮件',exact:true}).click()
    await expect(mail.getByLabel('邮件回复草稿')).toHaveValue('')
    await mail.getByLabel('邮件回复草稿').fill('Factory local draft')
    await mail.getByRole('button',{name:'客户邮件',exact:true}).click()
    await expect(mail.getByLabel('邮件回复草稿')).toHaveValue('Customer local draft')
    await expect(mail.getByRole('button',{name:'发送邮件（待接入）'})).toBeDisabled()
    await expect(mail.getByRole('button',{name:'＋ 附件'})).toBeDisabled()
    await pane.getByRole('button',{name:'编辑工单',exact:true}).click()
    await expect(pane.getByLabel('状态',{exact:true})).toBeVisible()
    await pane.getByRole('button',{name:'会话记录',exact:true}).first().click()
    await expect(mail.getByLabel('邮件回复草稿')).toHaveValue('Customer local draft')
    if(process.env.BYL_TICKET_GUIDE_CAPTURE==='1'){
      await pane.evaluate(el=>el.scrollTop=0)
      await page.evaluate(()=>{window.scrollTo(0,0);document.querySelector('#main-content')?.scrollTo(0,0)})
      await page.screenshot({path:'public/assets/guides/help-center-v1/ticket-os-workspace-split-v1.png',animations:'disabled'})
    }
    await page.getByRole('group',{name:'工单视图'}).getByRole('button',{name:/未绑定订单/}).click()
    await expect(page).toHaveURL(/unbound=1/)
    await page.getByRole('group',{name:'工单视图'}).getByRole('button',{name:'我的工单',exact:true}).click()
    await expect(page).toHaveURL(/assignee=\d+/)
    await page.goto('/ticket-os?view=mail')
    await expect(page.locator('#main-content').getByRole('heading',{name:'邮件收件箱',exact:true})).toBeVisible()
    await expect(page.getByRole('button',{name:'同步邮件（待接入）'})).toBeDisabled()
    await page.getByRole('button',{name:'查看交互演示'}).click()
    await page.getByRole('button',{name:'演示转为新工单'}).first().click()
    await page.getByRole('button',{name:'确认演示归档'}).click()
    await expect(page.getByRole('heading',{name:'已归档 (1)',exact:true})).toBeVisible()
    if(process.env.BYL_TICKET_GUIDE_CAPTURE==='1')await page.screenshot({path:'public/assets/guides/help-center-v1/ticket-os-mail-preview-v1.png',animations:'disabled'})
    await page.reload()
    await expect(page.getByRole('button',{name:'查看交互演示'})).toBeVisible()
    await page.goto('/ticket-os?view=settings')
    await expect(page.locator('#main-content').getByRole('heading',{name:'工单设置',exact:true})).toBeVisible()
    await expect(page.getByRole('button',{name:'保存处理规则（待接入）'})).toBeDisabled()
    if(process.env.BYL_TICKET_GUIDE_CAPTURE==='1')await page.screenshot({path:'public/assets/guides/help-center-v1/ticket-os-settings-preview-v1.png',animations:'disabled'})
    await guard.assertClean()
})

test('Ticket OS rejects an unauthorized active account', async ({ context, page }) => {
    const guard = await installBrowserGuards(context, page);
    await authenticateUnauthorizedThroughFortify(context, syntheticUsers().unauthorized);
    expect((await context.request.get('/ticket-os')).status()).toBe(403);
    expect((await context.request.get('/ticket-os/quality')).status()).toBe(403);
    await guard.assertClean();
});
