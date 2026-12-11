import { expect, test } from '@playwright/test';
import { loginThroughUi, syntheticUsers } from '../support/auth-helpers';

test('Product Tags V1 desktop entries, detail labels, bulk stop and mobile layout', async ({page}) => {
    await page.setViewportSize({width:1440,height:900});
    await loginThroughUi(page, syntheticUsers().authorized);
    await page.goto('/products');
    const shortcuts=page.locator('.product-home-shortcuts a');
    await expect(shortcuts).toHaveCount(5);
    await expect(shortcuts.nth(3)).toContainText('69 条码');
    await expect(shortcuts.nth(4)).toContainText('产品标签');
    await expect(page.locator('a[href="/products/tags"]')).toHaveCount(2);
    await shortcuts.nth(4).click();
    await expect(page).toHaveURL(/\/products\/tags/);
    const row=page.locator('tbody tr').filter({hasText:'E2E-SKU-0001'});
    await expect(row).toBeVisible();
    await row.getByRole('link').click();
    const editor=page.locator('.product-tag-editor');
    await expect(editor).toBeVisible();
    await editor.getByRole('button',{name:'正常销售',exact:true}).click();
    await editor.getByRole('button',{name:'爆款',exact:true}).click();
    await editor.getByRole('button',{name:'利润款',exact:true}).click();
    await editor.getByRole('button',{name:'外采款',exact:true}).click();
    await editor.getByRole('button',{name:'保存产品标签'}).click();
    await expect(editor.getByRole('button',{name:'保存产品标签'})).toBeDisabled();
    await page.reload();
    await expect(editor.getByRole('button',{name:'爆款',exact:true})).toHaveAttribute('aria-pressed','true');
    await expect(editor.getByRole('button',{name:'利润款',exact:true})).toHaveAttribute('aria-pressed','true');
    await expect(editor.getByRole('button',{name:'外采款',exact:true})).toHaveAttribute('aria-pressed','true');
    const detailUrl=page.url();
    await page.goto('/products/tags');
    const selected=page.locator('tbody tr').filter({hasText:'E2E-SKU-0001'});
    await selected.getByRole('checkbox').check();
    await page.getByRole('button',{name:'选择批量停产'}).click();
    page.once('dialog',dialog=>dialog.accept());
    await page.getByRole('button',{name:'批量应用'}).click();
    await expect(selected).toContainText('已停产');
    await expect(selected).toContainText('等待官网同步');
    await page.setViewportSize({width:390,height:844});
    await page.goto(detailUrl);
    await expect(editor.getByRole('button',{name:'已停产',exact:true})).toHaveAttribute('aria-pressed','true');
    for (const section of ['生命周期 · 单选','经营标签 · 多选','供应来源 · 单选','库存状态 · 现有数据自动识别']) {
        await expect(editor.getByRole('heading',{name:section})).toBeVisible();
    }
    await expect(editor.getByRole('button',{name:'保存产品标签'})).toBeVisible();
});
