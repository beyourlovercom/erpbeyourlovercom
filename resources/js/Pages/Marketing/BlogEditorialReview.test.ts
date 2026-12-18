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

it('submits only body actions and updates the isolated preview immediately', async () => {
    captured.mockClear()
    const wrapper = review({ title:'Edited title', body_blocks:[
        {id:1,kind:'h2',text:'Section title',preview_html:'<h2>Section title</h2>',section:'Section title',image:null,alt:'',link:''},
        {id:2,kind:'text',text:'Writer note',preview_html:'<p>Writer note</p>',section:'Section title',image:null,alt:'',link:''},
        {id:3,kind:'image',text:'',preview_html:'',section:'Section title',image:'image-1',alt:'Source ALT',link:''},
    ]})
    const click=async (label:string,scope=wrapper)=>{const btn=scope.findAll('button').find(b=>b.text()===label); expect(btn).toBeTruthy(); await btn!.trigger('click')}
    await click('不发布',wrapper.get('#blog-block-2') as never)
    expect(wrapper.get('#blog-body-preflight').text()).not.toContain('Writer note')
    await click('已排除')
    await click('恢复发布',wrapper.get('#blog-block-2') as never)
    expect(wrapper.get('#blog-body-preflight').text()).toContain('Writer note')
    await click('只看图片')
    expect(wrapper.findAll('.body-card')).toHaveLength(1)
    await click('使用本节 H2')
    const img=wrapper.get('#blog-block-3')
    await img.get('input[placeholder="留空表示不加链接"]').setValue('ftp://example.com/file')
    expect(wrapper.get('#blog-body-preflight img').attributes('alt')).toBe('Section title')
    expect(wrapper.get('#blog-body-preflight').find('a').exists()).toBe(false)
    await img.get('input[placeholder="留空表示不加链接"]').setValue('https://example.com/item')
    expect(wrapper.get('#blog-body-preflight a').attributes('href')).toBe('https://example.com/item')
    expect(captured.mock.calls.filter(call=>call[0]==='/marketing/blog-publishing/1/review')).toHaveLength(0)
    await wrapper.get('form').trigger('submit')
    expect(captured).toHaveBeenCalledWith('/marketing/blog-publishing/1/review',expect.objectContaining({body_review:{excluded:[],images:{'image-1':{alt:'Section title',link:'https://example.com/item'}}}}))
})
