import { expect, test } from '@playwright/test'
import { loginThroughUi, syntheticUsers } from '../support/auth-helpers'

test.skip(process.env.BYL_E2E_SUITE !== 'mailbox-offline', 'Disposable ERP mailbox safety suite only')

test('mailbox page remains accessible but configuration is fail-closed when service is disabled', async ({page}) => {
    await loginThroughUi(page, syntheticUsers().authorized)
    await page.goto('/account/mailboxes')
    await expect(page.getByRole('heading', {name:'邮箱配置',exact:true}).last()).toBeVisible()
    await expect(page.getByText('Mail Center 尚未启用或暂时离线。',{exact:false})).toBeVisible()
    await expect(page.getByRole('button',{name:'＋ 配置邮箱'})).toBeDisabled()
    await expect(page.getByRole('button',{name:'共享邮箱管理（管理员）'})).toHaveCount(0)
    await expect(page.getByRole('button',{name:'进入邮件中心（M4）'})).toBeDisabled()
    await page.setViewportSize({width:390,height:844})
    await expect(page.getByRole('heading',{name:'邮箱配置',exact:true}).last()).toBeVisible()
    await expect(page.getByRole('button',{name:'＋ 配置邮箱'})).toBeDisabled()
    await expect(page.locator('input[type=password]')).toHaveCount(0)
    await page.goto('/account/profile')
    await expect(page.getByRole('link',{name:'我的邮箱'})).toBeVisible()
})
