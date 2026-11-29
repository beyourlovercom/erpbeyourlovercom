import { expect, test } from '@playwright/test';
import { loginThroughUi, syntheticUsers } from '../support/auth-helpers';
import { installBrowserGuards } from '../support/browser-guards';

test('email center settings, synthetic preview and records in isolated browser', async ({ context, page }) => {
    const guard = await installBrowserGuards(context, page);
    await loginThroughUi(page, syntheticUsers().authorized);
    await page.goto('/marketing/emails?tab=affiliate');
    await expect(page.getByRole('heading', {name:'邮件中心',exact:true,level:1})).toBeVisible();
    await page.getByRole('button', {name:'管理',exact:true}).click();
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
    await page.getByRole('button', {name:'管理',exact:true}).click();
    await expect(page.locator('select').filter({has:page.locator('option[value="60"]')})).toHaveValue('30');
    await page.getByRole('button', {name:'发送记录',exact:true}).click();
    await expect(page.getByText('欢迎邮件发送记录',{exact:true})).toBeVisible();
    await guard.assertClean();
});

test('global Woo editor, appearance, preview and test-send interface with isolated transport fixture', async ({ context, page }) => {
    const guard=await installBrowserGuards(context,page);
    await loginThroughUi(page, syntheticUsers().authorized);
    const requests:string[]=[];
    await page.route('**/marketing/emails/woo', async route => {
        const body=route.request().postDataJSON();
        requests.push(body.operation);
        const responses:Record<string,unknown>={
            update:{revision:'b'.repeat(64),fields:[{key:'subject',label:'Subject',type:'text',value:'Changed fixture',editable:true,options:[]}],settings_writable:true,unsupported_fields:[]},
            appearance:{revision:'c'.repeat(64),writable:true,fields:[{key:'woocommerce_email_base_color',label:'Accent',type:'color',value:'#abcdef',editable:true,options:[]}]},
            update_appearance:{revision:'d'.repeat(64),writable:true,fields:[{key:'woocommerce_email_base_color',label:'Accent',type:'color',value:'#123456',editable:true,options:[]}]},
            preview:{subject:'Synthetic subject',html:'<p>Dummy order preview</p>',sample:true},
            test:{status:'mail_accepted',sample:true}
        };
        await route.fulfill({json:{data:responses[body.operation]}});
    });
    page.on('dialog', dialog=>dialog.accept());
    await page.goto('/marketing/emails');
    await page.getByRole('button',{name:'WooCommerce',exact:true}).click();
    await expect(page.getByText('New order (UAT)',{exact:true})).toBeVisible();
    await page.getByRole('button',{name:'管理',exact:true}).click();
    await page.getByLabel('Subject',{exact:true}).fill('Changed fixture');
    await page.getByRole('button',{name:'保存',exact:true}).click();
    await expect(page.locator('.field-panel [role=status]')).toContainText('官网已保存并回读确认');
    await page.getByRole('button',{name:'原生预览',exact:true}).click();
    await expect(page.frameLocator('iframe[title="WooCommerce 原生模拟预览"]').locator('body')).toContainText('Dummy order preview');
    await page.getByRole('button',{name:'手机',exact:true}).click();
    await page.getByPlaceholder('专用测试邮箱').fill('fixture@example.test');
    await page.getByRole('button',{name:'发送测试邮件',exact:true}).click();
    await expect(page.locator('.field-panel [role=status]')).toContainText('已提交 SMTP');
    await page.getByRole('button',{name:'邮件外观',exact:true}).click();
    await expect(page.getByLabel('Accent',{exact:true})).toHaveValue('#abcdef');
    await page.getByLabel('Accent',{exact:true}).fill('#123456');
    await page.getByRole('button',{name:'保存',exact:true}).click();
    await expect(page.locator('.field-panel [role=status]')).toContainText('官网已保存并回读确认');
    expect(requests).toEqual(['update','preview','test','appearance','update_appearance']);
    await guard.assertClean();
});
