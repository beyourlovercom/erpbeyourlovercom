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
