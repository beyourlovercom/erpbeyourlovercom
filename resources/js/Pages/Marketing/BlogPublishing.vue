<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3'
import { reactive, ref } from 'vue'
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue'
import { pilotPageLayout } from '../../lib/workspaceKeepAlivePilot'
const PageLayout = pilotPageLayout(AuthenticatedLayout)
const inPilotHost = PageLayout !== AuthenticatedLayout
type Match = { post_id: number; title: string; slug: string; url: string; status: string; title_match: boolean; slug_match: boolean; revision: string }
type Job = { id: number; source_url: string; target_host: string; provider: string; title: string|null; slug: string|null; status: string; review_hash: string|null; matches: Match[]|null; decision: string|null; scheduled_at_utc: string|null; wordpress_url: string|null; error_code: string|null }
const props = defineProps<{ configured:boolean; canOperate:boolean; jobs:{data:Job[]; current_page:number; last_page:number; prev_page_url:string|null; next_page_url:string|null; total:number} }>()
const form = useForm<{source_url:string;cover:File|null}>({source_url:'',cover:null})
const input = ref<HTMLInputElement|null>(null)
const busy = ref<number|null>(null)
const choices = reactive<Record<number,{action:'new'|'overwrite'|'abandon'; slug:string; target:number|null}>>({})
function choice(job:Job) { return choices[job.id] ?? (choices[job.id]={action:'new',slug:job.slug??'',target:null}) }
function submit() {
  form.post('/marketing/blog-publishing', {forceFormData:true, preserveScroll:true, onSuccess:()=>{form.reset();if(input.value)input.value.value=''}})
}
function decide(job:Job, action?:'refresh'|'abandon'|'cancel') {
  const c=choice(job); const selected=action??c.action
  if (selected==='overwrite'&&!c.target) return
  if (selected==='new'&&!c.slug.trim()) return
  if (selected==='cancel'&&!window.confirm('确认撤销这篇尚未发布的 WordPress 定时文章？撤销后保留为草稿。')) return
  busy.value=job.id
  router.post('/marketing/blog-publishing/'+job.id+'/decision',{action:selected,review_hash:job.review_hash,slug:selected==='new'?c.slug:null,target_post_id:selected==='overwrite'?c.target:null},{preserveScroll:true,onFinish:()=>{busy.value=null;delete choices[job.id]}})
}
const statuses:Record<string,string>={importing:'导入中',import_failed:'导入失败',needs_review:'待人工处理',review_required:'需重新检查',ready:'等待提交定时发布',queued_overwrite:'等待定时覆盖',submitting:'提交中',scheduled:'WordPress 已排期',published:'已发布（已回读）',abandoned:'已放弃',canceling:'撤销核验中',cancelled:'已撤销（草稿）',cancel_unknown:'撤销结果待核验',unknown:'结果待核验'}
const errors:Record<string,string>={BLOG_CANCEL_REVIEW:'当前文章状态或身份已变化，请在 WordPress 核对后处理。',BLOG_CANCEL_TOO_LATE:'已接近发布时间，请直接在 WordPress 核对并撤销。',BLOG_CANCEL_UNKNOWN:'撤销结果未确认，请立即在 WordPress 核对文章状态，勿重复提交。',BLOG_NATIVE_OVERWRITE_REVIEW:'原生发布方式暂不支持安全自动覆盖，请选择新建或放弃。',BLOG_IMPORT_FAILED:'文档或图片读取失败，请检查文档格式、访问权限和文件大小。',BLOG_SEO_UNAVAILABLE:'目标站 Rank Math 尚不可用。',BLOG_REVIEW_STALE:'检测结果已变化，请重新确认。',BLOG_SLUG_CONFLICT:'新文章必须使用未占用的 URL。',BLOG_SCHEDULE_CHANGED:'错过可安排的时间窗口，请重新确认。',BLOG_PROVIDER_UNKNOWN:'未获得可信的发布回执，请勿重复提交。',BLOG_TAG_UNKNOWN:'文档中的标签不存在，请先核对 WordPress 标签。',BLOG_CATEGORY_UNKNOWN:'文档中的分类不存在，请先核对 WordPress 分类。',BLOG_CONNECTOR_UNCONFIGURED:'Google Docs 或 WordPress 连接尚未配置。'}
function date(value:string|null,zone:string) {
  if(!value) return '—'
  return new Intl.DateTimeFormat('zh-CN',{timeZone:zone,year:'numeric',month:'2-digit',day:'2-digit',hour:'2-digit',minute:'2-digit',hourCycle:'h23'}).format(new Date(value))
}
</script>
<template>
  <Head v-if="!inPilotHost" title="博客发布 · BYL ERP"/>
  <PageLayout title="博客发布" :breadcrumbs="['BYL ERP','营销','博客发布']">
    <div class="erp-form-page"><div class="erp-form-content">
      <header class="erp-form-header-row"><div><p class="mvp-kicker">BLOG PUBLISHING</p><h1 class="erp-form-title">博客发布</h1><p class="erp-form-subtitle">提交 Google Docs 文档与封面，自动解析文章并安排美国加州时间最近一个下午 6 点发布。</p></div><Link href="/marketing" class="erp-btn erp-btn-secondary">返回营销</Link></header>
      <section v-if="canOperate" class="erp-form-card blog-submit">
        <h2 class="erp-form-card-title">提交文章</h2>
        <p v-if="!configured" class="warning">发布连接未配置或尚未启用；当前不可提交，不会向网站写入数据。</p>
        <form @submit.prevent="submit">
          <label>Google Docs 链接<input v-model="form.source_url" type="url" required placeholder="https://docs.google.com/document/d/..." :disabled="!configured"/></label>
          <p v-if="form.errors.source_url" class="warning">{{form.errors.source_url}}</p>
          <label>封面图片（JPEG / PNG / WebP，最大 3 MB）<input ref="input" type="file" accept="image/jpeg,image/png,image/webp" required :disabled="!configured" @change="form.cover=($event.target as HTMLInputElement).files?.[0]??null"/></label>
          <p v-if="form.errors.cover" class="warning">{{form.errors.cover}}</p>
          <button type="submit" class="erp-btn erp-btn-primary" :disabled="!configured||form.processing||!form.cover">检查并安排发布</button>
        </form>
      </section>
      <section class="erp-form-card"><div class="job-header"><h2 class="erp-form-card-title">发布记录（{{jobs.total}}）</h2><button class="erp-btn erp-btn-secondary" @click="router.reload({only:['jobs']})">刷新状态</button></div>
        <p v-if="!jobs.data.length" class="mvp-empty">暂无发布记录。</p>
        <article v-for="job in jobs.data" :key="job.id" class="blog-job">
          <div class="job-header"><div><strong>#{{job.id}} · {{job.title||'Google Docs 文档'}}</strong><div class="muted">{{job.target_host}} / {{job.slug||'—'}}</div></div><span class="job-status" :class="{warning:['unknown','needs_review','review_required','import_failed','cancel_unknown','canceling'].includes(job.status)}">{{statuses[job.status]||job.status}}</span></div>
          <p><a :href="job.source_url" target="_blank" rel="noopener noreferrer">查看新文章原文</a><template v-if="job.wordpress_url">　<a :href="job.wordpress_url" target="_blank" rel="noopener noreferrer">查看 WordPress 文章</a></template></p>
          <p v-if="job.scheduled_at_utc" class="muted">加州：{{date(job.scheduled_at_utc,'America/Los_Angeles')}}　北京时间：{{date(job.scheduled_at_utc,'Asia/Shanghai')}}</p>
          <p v-if="job.error_code" class="warning">{{errors[job.error_code]||job.error_code}}</p>
          <div v-if="['needs_review','review_required'].includes(job.status)" class="review">
            <h3>重复文章检查</h3>
            <p v-if="!job.matches?.length">当前没有已确认的重复候选，重新检查后可安排发布。</p>
            <div v-for="m in job.matches||[]" :key="m.post_id" class="candidate">
              <strong>{{m.title}}</strong><span class="muted"> #{{m.post_id}} · {{m.status}} · {{m.title_match?'标题相同 ':''}}{{m.slug_match?'URL 相同':''}}</span><br>
              <a :href="m.url" target="_blank" rel="noopener noreferrer">查看现有文章</a>
            </div>
            <template v-if="canOperate">
              <fieldset><legend>请选择处理方式</legend>
                <label><input v-model="choice(job).action" type="radio" value="new"/>发布新文章（必须使用不同的 URL）</label>
                <label><input v-model="choice(job).action" type="radio" value="overwrite" :disabled="job.provider==='native'"/>覆盖现有文章（保留文章 ID 和 URL）<span v-if="job.provider==='native'" class="muted">（原生接口暂未开放）</span></label>
                <label><input v-model="choice(job).action" type="radio" value="abandon"/>放弃本次发布</label>
              </fieldset>
              <label v-if="choice(job).action==='new'">新文章 Slug<input v-model="choice(job).slug" type="text"/></label>
              <label v-if="choice(job).action==='overwrite'">确认覆盖对象<select v-model="choice(job).target"><option :value="null">请选择现有文章</option><option v-for="m in job.matches||[]" :key="m.post_id" :value="m.post_id" :disabled="m.status==='private'">#{{m.post_id}} {{m.title}}</option></select></label>
              <div class="mvp-actions"><button class="erp-btn erp-btn-primary" :disabled="busy===job.id||(!configured&&choice(job).action!=='abandon')||(choice(job).action==='overwrite'&&!choice(job).target)" @click="decide(job)">确认处理方式</button><button class="erp-btn erp-btn-secondary" :disabled="busy===job.id||!configured" @click="decide(job,'refresh')">重新检查</button></div>
            </template>
          </div>
          <button v-else-if="canOperate&&job.provider==='native'&&job.status==='scheduled'" class="erp-btn erp-btn-secondary" :disabled="busy===job.id" @click="decide(job,'cancel')">撤销定时发布</button>
          <button v-else-if="canOperate&&['ready','queued_overwrite','import_failed'].includes(job.status)" class="erp-btn erp-btn-secondary" :disabled="busy===job.id" @click="decide(job,'abandon')">放弃本次发布</button>
        </article>
        <nav class="mvp-actions" v-if="jobs.last_page>1"><Link v-if="jobs.prev_page_url" :href="jobs.prev_page_url" class="erp-btn erp-btn-secondary">上一页</Link><span>{{jobs.current_page}} / {{jobs.last_page}}</span><Link v-if="jobs.next_page_url" :href="jobs.next_page_url" class="erp-btn erp-btn-secondary">下一页</Link></nav>
      </section>
    </div></div>
  </PageLayout>
</template>
<style scoped>
.blog-submit{margin-bottom:20px}.blog-submit form,.review{display:grid;gap:12px}.blog-submit label,.review>label{display:grid;gap:6px}.blog-submit input,.review input[type=text],.review select{min-height:38px;border:1px solid #d8e0e3;border-radius:6px;padding:8px;max-width:100%}.blog-submit button{justify-self:start}.job-header{display:flex;justify-content:space-between;align-items:flex-start;gap:12px;flex-wrap:wrap}.blog-job{padding:16px 0;border-top:1px solid #e6ecee;overflow-wrap:anywhere}.blog-job p{margin:8px 0}.muted{color:#66777e;font-size:13px}.job-status{font-size:13px;font-weight:600}.warning{color:#a14d16}.review{background:#f8fafb;border:1px solid #e1e7ea;border-radius:8px;padding:16px;margin-top:12px}.review h3{margin:0}.candidate{padding:10px;background:white;border:1px solid #e1e7ea;border-radius:6px}.review fieldset{display:grid;gap:8px;border:0;padding:0}.review fieldset label{display:flex;gap:8px;align-items:center}.review legend{font-weight:600;margin-bottom:8px}.blog-job a{text-decoration:underline;color:#2563a6}
</style>
