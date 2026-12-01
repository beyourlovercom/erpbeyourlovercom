import { expect, test } from '@playwright/test';
import { loginThroughUi, syntheticUsers } from '../support/auth-helpers';
import { installBrowserGuards } from '../support/browser-guards';

test('module matrix grants and revokes writer order access with persisted state', async ({ context, page }) => {
    const guard = await installBrowserGuards(context, page);
    await loginThroughUi(page, syntheticUsers().authorized);
    await page.goto('/settings/roles-permissions');
    const grant = page.getByRole('checkbox', { name: '订单 · 写手完整授权', exact: true });
    await expect(grant).toBeVisible();
    await expect(grant).not.toBeChecked();
    await grant.click();
    await expect(grant).toBeChecked();
    await page.reload();
    await expect(grant).toBeChecked();
    await grant.click();
    await expect(grant).not.toBeChecked();
    await page.reload();
    await expect(grant).not.toBeChecked();
    await page.getByRole('button', { name: '单项权限', exact: true }).click();
    await expect(page.getByRole('button', { name: '保存权限', exact: true })).toBeVisible();
    await guard.assertClean();
});

test('migrated operations account can use business pages without system administration', async ({ context, page }) => {
    const guard = await installBrowserGuards(context, page);
    const authorized = syntheticUsers().authorized;
    await loginThroughUi(page, {email: authorized.email.replace(/^authorized-/, 'operations-'), password: authorized.password});
    await page.goto('/orders');
    await expect(page.getByRole('button', { name: '导入', exact: true })).toBeVisible();
    await page.getByRole('button', { name: '导入', exact: true }).click();
    await expect(page.getByRole('dialog', { name: '导入订单' })).toBeVisible();
    await expect(page.getByRole('link', { name: '下载导入模板 XLSX' })).toBeVisible();
    for (const url of ['/products/create', '/inventory', '/logistics/rates', '/marketing']) {
        const response = await page.goto(url);
        expect(response?.status(), url).toBe(200);
        await expect(page.getByRole('navigation', { name: 'ERP主导航' })).toBeVisible();
    }
    await page.goto('/logistics/rates');
    await expect(page.getByRole('button', {name: /导入报价/})).toBeVisible();
    expect((await context.request.get('/settings/roles-permissions')).status()).toBe(403);
    expect((await context.request.get('/orders/trash')).status()).toBe(403);
    await guard.assertClean();
});
