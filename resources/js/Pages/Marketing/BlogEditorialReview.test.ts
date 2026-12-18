import { mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import BlogEditorialReview from './BlogEditorialReview.vue'
import type { BlogEditorialDraft } from './blogEditorialTypes'

const { captured } = vi.hoisted(() => ({ captured: vi.fn() }))
vi.mock('@inertiajs/vue3', async () => {
    const { reactive } = await import('vue')
    return {
        Link: { template: '<a><slot /></a>' },
        useForm: (data: Record<string, unknown>) => {
            const form = reactive({ ...data, processing: false, errors: {} })
            return Object.assign(form, {
                transform(map: (input: typeof form) => unknown) {
                    return { post: (url: string) => captured(url, map(form)) }
                },
            })
        },
    }
})

const draft: BlogEditorialDraft = {
    id: 1, revision: 'a'.repeat(64), source_url: 'https://docs.google.com/document/d/synthetic-test',
    target_host: 'wp.test', provider: 'native', title: '', candidate_title: 'Synthetic first paragraph',
    seo_title: '', slug: '', tags: [], category_ids: [], category_hint: '', has_cover: false,
}
const review = (changes: Partial<BlogEditorialDraft> = {}) => mount(BlogEditorialReview, {
    props: { draft: { ...draft, ...changes }, categories: [], categoryError: 'synthetic optional error', configured: true },
})

describe('human editorial confirmation', () => {
    beforeEach(() => captured.mockClear())

    it.each(['', "bad\tfield"])('leaves an unrecognized or malformed title blank: %j', async (title) => {
        const wrapper = review({ title })
        expect((wrapper.get('input[placeholder]').element as HTMLInputElement).value).toBe('')
        expect(wrapper.text()).toContain('标题建议：Synthetic first paragraph')
        expect(wrapper.get('button[type=submit]').attributes('disabled')).toBeUndefined()
        await wrapper.get('form').trigger('submit')
        expect(captured).toHaveBeenCalledWith('/marketing/blog-publishing/1/review', expect.objectContaining({ title: '', seo_title: '', tags: [], category_ids: [] }))
    })

    it('uses the first-line suggestion only when explicitly selected', async () => {
        const wrapper = review()
        const button = wrapper.findAll('button').find(item => item.text() === '使用建议标题')
        expect(button?.attributes('type')).toBe('button')
        await button?.trigger('click')
        expect(captured).not.toHaveBeenCalled()
        await wrapper.get('form').trigger('submit')
        expect(captured).toHaveBeenCalledWith('/marketing/blog-publishing/1/review', expect.objectContaining({ title: 'Synthetic first paragraph' }))
    })
})
