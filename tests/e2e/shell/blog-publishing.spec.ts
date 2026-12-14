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
