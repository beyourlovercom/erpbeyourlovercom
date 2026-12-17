import { expect, test } from '@playwright/test';
import { loginThroughUi, syntheticUsers } from '../support/auth-helpers';

test.skip(process.env.BYL_E2E_SUITE !== 'blog-publishing', 'Dedicated disposable blog review fixture required');

// This test deliberately uses the repository's isolated, default-off runtime.
// The duplicate is synthetic; it does not prove a live Google or WordPress call.
test('Blog publishing: actual UI, duplicate review, abandon, disabled write gate', async ({page}) => {
    await page.setViewportSize({width:1440,height:900});
    await loginThroughUi(page, syntheticUsers().authorized);
    await page.goto('/marketing/blog-publishing');
    await expect(page.locator('#main-content').getByRole('heading', {name:'博客发布', exact:true})).toBeVisible();
    await expect(page.getByPlaceholder('https://docs.google.com/document/d/...')).toBeDisabled();
    await expect(page.getByRole('button',{name:'检查并安排发布'})).toBeDisabled();
    const grid=page.getByTestId('erp-global-grid-v1');
    await expect(grid).toBeVisible();
    await page.getByPlaceholder('搜索文章标题、Slug、WordPress ID...').fill('Synthetic Blog Review');
    await expect(page).toHaveURL(/search=Synthetic(?:%20|\+)Blog(?:%20|\+)Review/);
    await expect(grid.getByText('Synthetic Blog Review',{exact:true})).toBeVisible();
    await expect(grid.locator('.global-cell-badge').filter({hasText:'待人工处理'})).toBeVisible();
    await grid.getByRole('button',{name:'操作',exact:true}).click();
    await expect(page.getByRole('link',{name:'查看新文章原文'})).toHaveAttribute('href',/docs.google.com/);
    const dialog=page.getByRole('dialog');
    await expect(dialog).toContainText('标题相同');
    await expect(dialog).toContainText('URL 相同');
    await expect(dialog.getByRole('link',{name:'查看现有文章'})).toHaveAttribute('href','https://wp.test/blog/synthetic-blog-review/');
    await dialog.getByRole('radio',{name:'覆盖现有文章（保留文章 ID 和 URL）'}).check();
    await expect(dialog.getByRole('combobox')).toBeVisible();
    await expect(dialog.getByRole('button',{name:'确认处理方式'})).toBeDisabled();
    await dialog.getByRole('radio',{name:'发布新文章（必须使用不同的 URL）'}).check();
    await expect(dialog.getByRole('textbox',{name:'新文章 Slug'})).toBeVisible();
    await expect(dialog.getByRole('button',{name:'确认处理方式'})).toBeDisabled();
    await dialog.getByRole('radio',{name:'放弃本次发布'}).check();
    await dialog.getByRole('button',{name:'确认处理方式'}).click();
    await expect(dialog).toBeHidden();
    await expect(grid.locator('.global-cell-badge').filter({hasText:'已放弃'})).toBeVisible();
    await page.reload();
    await expect(grid.locator('.global-cell-badge').filter({hasText:'已放弃'})).toBeVisible();
    await page.setViewportSize({width:390,height:844});
    await expect(page.locator('#main-content').getByRole('heading',{name:'博客发布',exact:true})).toBeVisible();
});


test('API details open in the viewport for every asset and close without leaving the list', async ({page}) => {
    await loginThroughUi(page, syntheticUsers().authorized);
    await page.goto('/setting/api');
    const buttons=page.getByRole('button',{name:/ 详情$/});
    const names=await buttons.evaluateAll(nodes=>nodes.map(node=>node.getAttribute('aria-label')||''));
    expect(names.length).toBeGreaterThan(3);
    const dialog=page.getByRole('dialog');
    for (const name of names) {
        const button=page.getByRole('button',{name,exact:true});
        await button.click();
        await expect(dialog).toBeVisible();
        await expect(dialog.getByRole('heading',{name:name.replace(/ 详情$/,''),exact:true})).toBeVisible();
        await expect(dialog.getByRole('button',{name:'关闭 API 详情'})).toBeFocused();
        await page.keyboard.press('Escape');
        await expect(dialog).toBeHidden();
        await expect(button).toBeFocused();
    }
    const wp=page.getByRole('button',{name:'WordPress REST API 详情',exact:true});
    await page.setViewportSize({width:390,height:844});
    await wp.click();
    await expect(dialog).toBeVisible();
    const box=await dialog.boundingBox();
    expect(box).not.toBeNull();
    expect(box!.width).toBeLessThanOrEqual(390);
    expect(box!.x).toBeGreaterThanOrEqual(0);
    await dialog.getByRole('button',{name:'关闭',exact:true}).click();
    await expect(dialog).toBeHidden();
    await expect(wp).toBeFocused();
    await page.setViewportSize({width:1440,height:900});
    await wp.click();
    await expect(dialog).toBeVisible();
    await page.mouse.click(10,100);
    await expect(dialog).toBeHidden();
    await expect(wp).toBeFocused();
});


test('Scheduled native cancellation requires explicit confirmation and fails closed without credentials', async ({page}) => {
    await loginThroughUi(page, syntheticUsers().authorized);
    await page.route('**/marketing/blog-publishing/categories', route=>route.fulfill({json:{categories:[{id:8,name:'Tips &amp; Advice',label:'Tips & Advice',slug:'%e6%96%87',parent:0},{id:12,name:'WordPress fixture with a reasonably long category name to verify wrapping',label:'WordPress fixture with a reasonably long category name to verify wrapping',slug:'long-fixture',parent:0}]}}));
    await page.route('**/marketing/blog-publishing/*/categories', route=>route.fulfill({json:{category_ids:[8]}}));
    await page.goto('/marketing/blog-publishing');
    await expect(page.getByRole('button',{name:'检查并安排发布'})).toBeDisabled();
    const grid=page.getByTestId('erp-global-grid-v1');
    await page.getByPlaceholder('搜索文章标题、Slug、WordPress ID...').fill('Synthetic Scheduled Native Blog');
    await expect(page).toHaveURL(/search=Synthetic(?:%20|\+)Scheduled(?:%20|\+)Native(?:%20|\+)Blog/);
    await expect(grid.getByText('Synthetic Scheduled Native Blog',{exact:true})).toBeVisible();
    await grid.getByRole('button',{name:'⚙ 列设置'}).click();
    await page.getByRole('checkbox',{name:'显示后台编辑'}).check();
    await page.getByRole('checkbox',{name:'显示前台查看 / 预览'}).check();
    await page.getByRole('button',{name:'完成',exact:true}).click();
    await expect(grid.getByRole('link',{name:'编辑',exact:true})).toHaveAttribute('href','https://wp.test/wp-admin/post.php?post=91&action=edit');
    await expect(grid.getByRole('link',{name:'预览',exact:true})).toHaveAttribute('href','https://wp.test/?p=91&preview=true');
    await grid.getByRole('button',{name:'操作',exact:true}).click();
    const dialog=page.getByRole('dialog');
    const checkbox=dialog.getByRole('checkbox',{name:'Tips & Advice',exact:true});
    await expect(checkbox).toBeChecked();
    await expect(dialog.getByText('%e6%96%87',{exact:false})).toHaveCount(0);
    await expect(dialog.getByText('&amp;',{exact:false})).toHaveCount(0);
    for(const width of [1440,390]){
        await page.setViewportSize({width,height:900});
        const size=await checkbox.boundingBox();
        expect(size?.width).toBe(16);
        expect(size?.height).toBe(16);
        expect(await dialog.locator('.blog-category-options').evaluate(e=>e.scrollWidth<=e.clientWidth)).toBe(true);
    }
    await page.setViewportSize({width:1440,height:900});
    await expect(dialog.getByRole('button',{name:'保存分类'})).toBeEnabled();
    await expect(dialog.getByRole('link',{name:'WordPress 编辑'})).toHaveAttribute('href','https://wp.test/wp-admin/post.php?post=91&action=edit');
    await expect(dialog.getByRole('link',{name:'查看 WordPress 文章 / 预览'})).toHaveAttribute('href','https://wp.test/?p=91&preview=true');
    await expect(dialog.getByRole('button',{name:'回读核验文章链接'})).toBeVisible();
    const button=page.getByRole('button',{name:'撤销定时发布',exact:true});
    await expect(button).toBeVisible();
    let posted=0;
    page.on('request', request=>{if(request.method()==='POST'&&request.url().includes('/marketing/blog-publishing/')&&request.url().endsWith('/decision'))posted++;});
    page.once('dialog', async dialog=>{expect(dialog.message()).toContain('保留为草稿');await dialog.dismiss();});
    await button.click();
    expect(posted).toBe(0);
    page.once('dialog', async dialog=>{await dialog.accept();});
    const response=page.waitForResponse(r=>r.request().method()==='POST'&&r.url().endsWith('/decision'));
    await button.click();
    const result=await response;
    expect(result.request().postDataJSON().action).toBe('cancel');
    expect(posted).toBe(1);
    await expect(grid.locator('.global-cell-badge').filter({hasText:'WordPress 已排期'})).toBeVisible();
});
