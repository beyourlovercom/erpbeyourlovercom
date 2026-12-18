<script setup lang="ts">
import { Link, useForm } from '@inertiajs/vue3'
import { computed } from 'vue'
import type { BlogBodyEdits, BlogEditorialDraft, BlogReviewCategory } from './blogEditorialTypes'
import BlogBodyReview from './BlogBodyReview.vue'

const props=defineProps<{draft:BlogEditorialDraft; categories:BlogReviewCategory[]; categoryError:string; configured:boolean}>()
const emit=defineEmits<{reloadCategories:[]}>()
const validTitle=(value:string)=>value.length<=200 && !/[\u0000-\u001f\u007f]/.test(value) ? value.trim() : ''
const recognizedTitle=validTitle(props.draft.title)
const titleSuggestion=validTitle(props.draft.candidate_title)
const form=useForm({
    revision:props.draft.revision, title:recognizedTitle,
    seo_title:props.draft.seo_title, slug:props.draft.slug, tags:props.draft.tags.join(', '),
    category_ids:[...props.draft.category_ids], category_hint:props.draft.category_hint,
    body_review: {excluded:[], images:{}} as BlogBodyEdits,
})
const categoryMissing=computed(()=>form.category_ids.some(id=>!props.categories.some(c=>c.id===id)))
const tags=computed(()=>[...new Map(form.tags.split(/[,，]/).map(x=>x.trim()).filter(Boolean).map(x=>[x.toLowerCase(),x])).values()])
const categoryLabels=computed(()=>props.draft.provider==='native'
    ? props.categories.filter(c=>form.category_ids.includes(c.id)).map(c=>c.label || c.name).join(' · ')
    : form.category_hint)
const native=computed(()=>props.draft.provider==='native')
const errs:Record<string,string>={
    BLOG_REVIEW_STALE:'资料已变化或已确认，请返回发布记录重新打开。',
    BLOG_CONNECTOR_UNCONFIGURED:'Google Docs 或 WordPress 连接暂不可用。',
    BLOG_CATEGORY_UNKNOWN:'所选 WordPress 分类已变更，请重读分类后确认。',
    BLOG_CATEGORY_SELECTION_REQUIRED:'请选择至少一个 WordPress 分类。',
    BLOG_CONTENT_EMPTY:'没有可发布的正文和标题。请恢复至少一项正文，或填写标题。',
}
const errors = computed(()=>Object.entries(form.errors).map(([k,v])=>k==='editorial'?(errs[v as string]||'提交未确认，请查发布记录后再试。'):v))
function confirm(){
    form.transform(data=>({...data,title:data.title.trim(),seo_title:data.seo_title.trim(),slug:data.slug.trim(),tags:tags.value}))
        .post('/marketing/blog-publishing/'+props.draft.id+'/review',{preserveScroll:false})
}
</script>

<template>
<section class="editorial-review" aria-labelledby="editorial-title">
  <div class="review-heading"><div class="kicker">BLOG PUBLISHING</div><h1 id="editorial-title">博客发布审核</h1><p>上传资料后先审核，确认前不会创建发布排期。</p></div>
  <ol class="review-steps"><li><span>1</span>上传资料</li><li aria-current="step"><span>2</span>人工审核</li><li><span>3</span>提交结果</li></ol>
  <form id="blog-editorial-confirm" @submit.prevent="confirm" novalidate>
    <div class="review-layout">
      <div class="review-card"><div class="review-top"><div><h2>核对读取结果</h2><p>这里的修改只用于本次发布，不回写 Google Docs。</p></div><span class="badge">任务 #{{draft.id}}</span></div>
        <div v-if="recognizedTitle" class="tip" role="status">已识别文章标题。确认前可修改所有下方字段。</div>
        <div v-else class="tip warn" role="status">
          未识别有效标题，已留空。可以补填，也可以留空继续。
          <template v-if="titleSuggestion"><p>标题建议：{{ titleSuggestion }}</p><button type="button" class="erp-btn erp-btn-secondary" @click="form.title=titleSuggestion">使用建议标题</button></template>
        </div>
        <div class="review-fields">
          <label>文章标题 <small>前台正文显示</small><input v-model="form.title" maxlength="200" placeholder="在这里输入文章标题"/></label>
          <label>SEO Title <small>搜索结果标题</small><input v-model="form.seo_title" maxlength="200"/></label>
          <label>Slug <small>文章网址</small><input v-model="form.slug" maxlength="180"/><small>小写英文字母、数字和连字符。</small></label>
          <label>Tags <small>用逗号分隔</small><textarea v-model="form.tags" rows="2" maxlength="5100"/></label>
          <div v-if="tags.length" class="tag-chips" aria-label="标签预览"><span v-for="tag in tags" :key="tag">{{tag}}</span></div>
          <fieldset v-if="native"><legend>Category <small>可多选</small></legend>
            <p v-if="draft.category_hint" class="quiet-text">原稿写的是：{{draft.category_hint}}</p>
            <p v-if="categoryError" role="alert">{{categoryError}} <button type="button" class="erp-btn erp-btn-secondary" @click="emit('reloadCategories')">重试</button></p>
            <div class="category-chips"><label v-for="cat in categories" :key="cat.id"><input v-model="form.category_ids" type="checkbox" :value="cat.id"/>{{cat.label || cat.name}}</label></div>
            <p v-if="categoryMissing" class="warning">有已失效的分类会被略过，不影响发布。</p>
          </fieldset>
          <label v-else>Category<input v-model="form.category_hint" maxlength="300"/></label>
          <ul v-if="errors.length" class="warning" role="alert"><li v-for="(error,i) in errors" :key="i">{{error}}</li></ul>
        </div>
      </div>
      <aside class="review-card" aria-label="文章预览">
        <div class="review-top"><h2>文章预览</h2><span class="badge">随编辑更新</span></div>
        <div class="review-cover"><img v-if="draft.has_cover" :src="'/marketing/blog-publishing/'+draft.id+'/review/cover'" alt="上传的文章封面"/><span v-else>未附封面</span></div>
        <h3>{{form.title || '待填写文章标题'}}</h3>
        <dl class="preview-meta"><div><dt>SEO Title</dt><dd>{{form.seo_title || '未填写'}}</dd></div><div><dt>目标站 / Slug</dt><dd>{{draft.target_host}} / {{form.slug || '…'}}</dd></div><div><dt>分类</dt><dd>{{categoryLabels || '未选择'}}</dd></div><div><dt>标签</dt><dd>{{tags.join(' · ') || '未填写'}}</dd></div></dl>
        <a v-if="draft.source_url.startsWith('https://docs.google.com/document/d/')" :href="draft.source_url" target="_blank" rel="noopener noreferrer">打开 Google Docs 原稿 ↗</a>
      </aside>
    </div>
    <BlogBodyReview v-if="native && (draft.body_blocks?.length || 0)>0" v-model="form.body_review" :blocks="draft.body_blocks || []" :job-id="draft.id" :title="form.title"/>
    <div class="review-bar"><p>确认后按现有规则排期。即使标题或网址重复，也会新建，不覆盖原文；缺失或无效的可选资料会略过。</p><div><Link href="/marketing/blog-publishing" class="erp-btn erp-btn-secondary">返回上传资料</Link><button class="erp-btn erp-btn-primary" type="submit" :disabled="form.processing || !configured">{{form.processing?'确认中…':'确认发布'}}</button></div></div>
  </form>
</section>
</template>

<style scoped>
.editorial-review{max-width:1160px;margin:0 auto;padding-bottom:12px;color:#172a26}.review-heading h1{margin:4px 0 2px;font-size:clamp(23px,4vw,30px);line-height:1.3}.review-heading p,.quiet-text,.review-top p,.review-bar p{color:#536d64;margin:0;font-size:13px}.kicker{font-size:11px;letter-spacing:.18em;font-weight:800;color:#156454}.review-steps{display:grid;grid-template-columns:repeat(3,1fr);gap:8px;padding:0;margin:18px 0;list-style:none}.review-steps li{display:flex;align-items:center;gap:8px;background:#edf3f0;border-radius:8px;padding:9px;font-size:13px}.review-steps span{display:grid;place-items:center;background:#dfebe5;min-width:24px;height:24px;border-radius:50%}.review-steps li[aria-current]{background:#e3f3e9;color:#184b3c;font-weight:750}.review-steps li[aria-current] span{background:#156454;color:white}.review-layout{display:grid;grid-template-columns:minmax(0,1.8fr) minmax(0,1fr);align-items:start;gap:15px}.review-card{border:1px solid #dbe7e1;background:white;border-radius:14px;padding:18px}.review-top{display:flex;align-items:flex-start;justify-content:space-between;gap:8px}.review-top h2{margin:0 0 3px;font-size:18px}.badge{background:#edf7f2;border-radius:99px;padding:3px 8px;color:#24664e;font-size:11px;white-space:nowrap}.tip{background:#edf7f2;color:#204c3e;padding:8px 11px;margin:12px 0;border-radius:8px;font-size:13px}.tip.warn{background:#fff3de;color:#744720}.review-fields{display:grid;gap:12px}.review-fields>label{font-size:13px;font-weight:720}.review-fields>label>input,.review-fields textarea{display:block;width:100%;margin-top:4px;border:1px solid #bfcec7;border-radius:8px;padding:8px;background:#fff;font-weight:400}.review-fields small{color:#546b62;font-weight:400}.review-fields fieldset{border:0;margin:0;padding:0;min-width:0}.review-fields legend{font-weight:750}.tag-chips,.category-chips{display:flex;flex-wrap:wrap;gap:5px}.tag-chips span,.category-chips label{background:#eef5f1;padding:4px 8px;border-radius:7px;color:#315548;font-size:12px;overflow-wrap:anywhere}.category-chips label{display:inline-flex;gap:5px;align-items:center;background:white;border:1px solid #dce7e0}.category-chips label:has(:checked){background:#e7f4ec}.category-chips input{accent-color:#156454}.review-cover{aspect-ratio:16/9;background:#e4efe8;border-radius:9px;display:grid;place-items:center;overflow:hidden;margin:12px 0}.review-cover img{width:100%;height:100%;object-fit:cover}.review-card h3{font-size:18px;overflow-wrap:anywhere}.preview-meta{border-top:1px solid #dbe7e1;margin:10px 0;padding-top:10px;display:grid;gap:7px}.preview-meta div{display:grid;grid-template-columns:80px minmax(0,1fr);gap:5px}.preview-meta dt{color:#536d64;font-size:12px}.preview-meta dd{margin:0;font-size:13px;overflow-wrap:anywhere}.review-bar{position:sticky;bottom:0;background:#fff;border:1px solid #dbe7e1;border-radius:10px;margin-top:13px;display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:7px;padding:9px 12px;z-index:2}.review-bar div{display:flex;gap:7px}.warning{color:#9a3829}.review-card a{color:#156454}
@media(max-width:700px){.review-layout{grid-template-columns:minmax(0,1fr)}.review-card{padding:12px}.review-steps{gap:5px}.review-steps li{gap:4px;padding:6px;font-size:12px}.review-steps span{min-width:19px;height:19px}.review-bar{padding:7px}.review-bar p{font-size:11px}}
</style>
