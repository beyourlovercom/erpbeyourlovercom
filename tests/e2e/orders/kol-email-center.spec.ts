import { expect, test } from '@playwright/test';
import { loginThroughUi, syntheticUsers } from '../support/auth-helpers';
import { installBrowserGuards } from '../support/browser-guards';

test('email center settings, synthetic preview and records in isolated browser', async ({ context, page }) => {
    const guard = await installBrowserGuards(context, page);
    await loginThroughUi(page, syntheticUsers().authorized);
    await page.goto('/kol');
    await expect(page.getByRole('link', {name:'邮件管理',exact:true})).toBeVisible();
    await page.getByRole('link', {name:'邮件管理',exact:true}).click();
    await expect(page.getByRole('heading', {name:'邮件管理',exact:true})).toBeVisible();
    await expect(page.locator('select').filter({has:page.locator('option[value="60"]')})).toHaveValue('60');
    await page.getByRole('button', {name:'模拟预览',exact:true}).click();
    const preview = page.frameLocator('iframe[title="欢迎邮件模拟预览"]');
    await expect(preview.locator('body')).toContainText('DemoPassword123');
    await expect(preview.locator('body')).toContainText('DEMO20');
    await expect(preview.locator('body')).toContainText('20%');
    await expect(preview.locator('body')).not.toContainText('{initial_password}');
    await expect(preview.locator('body')).not.toContainText('{coupon_code}');
    await page.locator('select').filter({has:page.locator('option[value="60"]')}).selectOption('30');
    await page.getByRole('button', {name:'保存设置',exact:true}).click();
    await expect(page.getByRole('button', {name:'保存设置',exact:true})).toBeEnabled();
    await page.reload();
    await expect(page.locator('select').filter({has:page.locator('option[value="60"]')})).toHaveValue('30');
    await page.getByRole('button', {name:/发送记录/}).click();
    await expect(page.getByText('欢迎邮件发送记录',{exact:true})).toBeVisible();
    await guard.assertClean();
});
