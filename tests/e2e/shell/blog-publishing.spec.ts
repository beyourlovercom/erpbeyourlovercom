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
    const job=page.locator('.blog-job').filter({hasText:'Synthetic Blog Review'});
    await expect(job).toContainText('待人工处理');
    await expect(job).toContainText('标题相同');
    await expect(job).toContainText('URL 相同');
    await expect(job.getByRole('link',{name:'查看现有文章'})).toHaveAttribute('href','https://wp.test/blog/synthetic-blog-review/');
    await expect(job.getByRole('link',{name:'查看新文章原文'})).toHaveAttribute('href',/docs.google.com/);
    await job.getByRole('radio',{name:'覆盖现有文章（保留文章 ID 和 URL）'}).check();
    await expect(job.getByRole('combobox')).toBeVisible();
    await expect(job.getByRole('button',{name:'确认处理方式'})).toBeDisabled();
    await job.getByRole('radio',{name:'发布新文章（必须使用不同的 URL）'}).check();
    await expect(job.getByRole('textbox',{name:'新文章 Slug'})).toBeVisible();
    await expect(job.getByRole('button',{name:'确认处理方式'})).toBeDisabled();
    await job.getByRole('radio',{name:'放弃本次发布'}).check();
    await job.getByRole('button',{name:'确认处理方式'}).click();
    await expect(job).toContainText('已放弃');
    await page.reload();
    await expect(job).toContainText('已放弃');
    await page.setViewportSize({width:390,height:844});
    await expect(page.locator('#main-content').getByRole('heading',{name:'博客发布',exact:true})).toBeVisible();
    await expect(job.getByRole('link',{name:'查看新文章原文'})).toBeVisible();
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
    await page.goto('/marketing/blog-publishing');
    await expect(page.getByRole('button',{name:'检查并安排发布'})).toBeDisabled();
    const job=page.locator('.blog-job').filter({hasText:'Synthetic Scheduled Native Blog'});
    const button=job.getByRole('button',{name:'撤销定时发布',exact:true});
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
    await expect(job).toContainText('WordPress 已排期');
    await expect(button).toBeVisible();
});
