<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3'
import { computed, reactive, ref, nextTick, watch } from 'vue'
import type { ColDef } from 'ag-grid-community'
import GlobalGrid from '../../Components/DataGrid/GlobalGrid.vue'
import GlobalGridCell from '../../Components/DataGrid/GlobalGridCell.vue'
import type { GlobalGridAction } from '../../Components/DataGrid/GlobalGridCell.vue'
import { gridColumn, type GridListRow } from '../../Components/DataGrid/useGlobalGridListAdapter'
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue'
import { pilotPageLayout } from '../../lib/workspaceKeepAlivePilot'
const PageLayout = pilotPageLayout(AuthenticatedLayout)
const inPilotHost = PageLayout !== AuthenticatedLayout
type Match = { post_id: number; title: string; slug: string; url: string; status: string; title_match: boolean; slug_match: boolean; revision: string }
type Job = { id: number; source_url: string; target_host: string; provider: string; title: string|null; slug: string|null; status: string; review_hash: string|null; matches: Match[]|null; decision: string|null; scheduled_at_utc: string|null; wordpress_url: string|null; error_code: string|null; wordpress_post_id:number|null; created_at:string; submitted_by:number; submitter?:{id:number;name:string}|null }
const props = defineProps<{ configured:boolean; canOperate:boolean; jobs:{data:Job[]; current_page:number; last_page:number; prev_page_url:string|null; next_page_url:string|null; total:number; per_page:number}; filters:{search:string;status:string}; counts:Record<string,number> }>()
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
const errors:Record<string,string>={BLOG_PRODUCT_UNKNOWN:'产品 ID 无法确认有效或商品未发布，请核对原文；没有创建文章或媒体。',BLOG_CONTENT_INVALID:'文档内容结构或产品短代码不兼容，请校对原文后重新检查。',BLOG_CANCEL_REVIEW:'当前文章状态或身份已变化，请在 WordPress 核对后处理。',BLOG_CANCEL_TOO_LATE:'已接近发布时间，请直接在 WordPress 核对并撤销。',BLOG_CANCEL_UNKNOWN:'撤销结果未确认，请立即在 WordPress 核对文章状态，勿重复提交。',BLOG_NATIVE_OVERWRITE_REVIEW:'原生发布方式暂不支持安全自动覆盖，请选择新建或放弃。',BLOG_IMPORT_FAILED:'文档或图片读取失败，请检查文档格式、访问权限和文件大小。',BLOG_SEO_UNAVAILABLE:'目标站 Rank Math 尚不可用。',BLOG_REVIEW_STALE:'检测结果已变化，请重新确认。',BLOG_SLUG_CONFLICT:'新文章必须使用未占用的 URL。',BLOG_SCHEDULE_CHANGED:'错过可安排的时间窗口，请重新确认。',BLOG_PROVIDER_UNKNOWN:'未获得可信的发布回执，请勿重复提交。',BLOG_TAG_UNKNOWN:'标签格式、匹配结果或创建能力无法确认，请核对后重新检查。',BLOG_CATEGORY_UNKNOWN:'文档中的分类不存在，请先核对 WordPress 分类。',BLOG_CONNECTOR_UNCONFIGURED:'Google Docs 或 WordPress 连接尚未配置。'}
function date(value:string|null,zone:string) {
  if(!value) return '—'
  return new Intl.DateTimeFormat('zh-CN',{timeZone:zone,year:'numeric',month:'2-digit',day:'2-digit',hour:'2-digit',minute:'2-digit',hourCycle:'h23'}).format(new Date(value))
}
const reviewDialog=ref<HTMLDialogElement|null>(null)
const reviewId=ref<number|null>(null)
const reviewJob=computed(()=>props.jobs.data.find(j=>j.id===reviewId.value)??null)
function openReview(job:Job) { reviewId.value=job.id; nextTick(()=>reviewDialog.value?.showModal()) }
function closeReview(){reviewDialog.value?.close();reviewId.value=null}
watch(reviewJob,(job,previous)=>{if(reviewId.value!==null&&(!job||(previous&&job.status!==previous.status&&!['needs_review','review_required'].includes(job.status))))closeReview()})
function navigate(overrides:Record<string,string|number>={}) {
  router.get('/marketing/blog-publishing',{search:props.filters.search,status:props.filters.status,per_page:props.jobs.per_page,page:1,...overrides},{preserveState:true,preserveScroll:true,replace:true})
}
const rows=computed<GridListRow[]>(()=>props.jobs.data.map(job=>({...job, title:job.title||'Google Docs 文档', submitter_name:job.submitter?.name||'#'+job.submitted_by, display_status:statuses[job.status]||job.status, beijing:date(job.scheduled_at_utc,'Asia/Shanghai'), california:date(job.scheduled_at_utc,'America/Los_Angeles'), created:date(job.created_at,'Asia/Shanghai'), display_error:job.error_code?(errors[job.error_code]||job.error_code):''})))
function actions(row:GridListRow):GlobalGridAction[]{
  const job=props.jobs.data.find(j=>j.id===row.id)
  return job?[{label:'操作',onClick:()=>openReview(job)}]:[]
}
function safeExternal(raw:string|null,host:string):string|undefined {
  try { const url=new URL(raw??'');return url.protocol==='https:'&&url.hostname===host&&!url.username&&!url.password&&!url.port?url.href:undefined }
  catch{return undefined}
}
function dialogActions(job:Job):GlobalGridAction[]{
  const list:GlobalGridAction[]=[]
  const source=safeExternal(job.source_url,'docs.google.com');if(source)list.push({label:'查看新文章原文',href:source})
  const article=safeExternal(job.wordpress_url,job.target_host);if(article)list.push({label:'查看 WordPress 文章',href:article})
  if(job.wordpress_post_id && /^[a-z0-9.-]+$/i.test(job.target_host)){
    const base='https://'+job.target_host
    list.push({label:'WordPress 编辑',href:base+'/wp-admin/post.php?post='+job.wordpress_post_id+'&action=edit'})
    if(job.status==='scheduled'||job.status==='cancelled')list.push({label:'预览',href:base+'/?p='+job.wordpress_post_id+'&preview=true'})
  }
  if(props.canOperate&&job.provider==='native'&&job.status==='scheduled')list.push({label:'撤销定时发布',danger:true,disabled:busy.value===job.id,onClick:()=>decide(job,'cancel')})
  if(props.canOperate&&['ready','queued_overwrite','import_failed'].includes(job.status))list.push({label:'放弃本次发布',disabled:busy.value===job.id,onClick:()=>decide(job,'abandon')})
  return list
}
const columns:ColDef<GridListRow>[]=[
  gridColumn({field:'id',headerName:'ID',width:80}),
  gridColumn({field:'title',headerName:'文章标题',width:350}),
  gridColumn({field:'display_status',headerName:'状态',width:155,cellRenderer:GlobalGridCell,cellRendererParams:{mode:'badge'}}),
  gridColumn({field:'beijing',headerName:'发布时间（北京）',width:175}),
  gridColumn({field:'submitter_name',headerName:'提交人员',width:125}),
  gridColumn({field:'wordpress_post_id',headerName:'WordPress ID',width:130,hide:true}),
  gridColumn({field:'slug',headerName:'Slug',width:240,hide:true}),
  gridColumn({field:'created',headerName:'提交时间（北京）',width:175,hide:true}),
  gridColumn({field:'california',headerName:'发布时间（加州）',width:175,hide:true}),
  gridColumn({field:'display_error',headerName:'异常原因',width:300,hide:true}),
  gridColumn({colId:'actions',headerName:'操作',width:115,cellRenderer:GlobalGridCell,cellRendererParams:{mode:'actions',actionsFor:actions,compactActions:false}}),
]
const totalCount=computed(()=>Object.values(props.counts).reduce((a,b)=>a+Number(b),0))
const pendingCount=computed(()=>['ready','queued_overwrite','submitting','scheduled','importing','canceling'].reduce((a,s)=>a+Number(props.counts[s]??0),0))
const exceptionCount=computed(()=>['needs_review','review_required','unknown','import_failed','cancel_unknown'].reduce((a,s)=>a+Number(props.counts[s]??0),0))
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
      <section class="erp-form-card blog-records">
        <div class="job-header"><h2 class="erp-form-card-title">发布记录（{{totalCount}}）</h2><button class="erp-btn erp-btn-secondary" @click="router.reload({only:['jobs','counts','configured']})">刷新状态</button></div>
        <div class="blog-counts"><span>全部 <strong>{{totalCount}}</strong></span><span>待发布 <strong>{{pendingCount}}</strong></span><span>已发布 <strong>{{counts.published??0}}</strong></span><span>异常 <strong>{{exceptionCount}}</strong></span></div>
        <GlobalGrid namespace="marketing.blog-publications.v1" title="发布记录" :rows="rows" :columns="columns" :required-column-ids="['id','title','actions']" :page="jobs" :search="filters.search" :default-pinned-left="1" :default-pinned-right="1" search-placeholder="搜索文章标题、Slug、WordPress ID..." @search-change="navigate({search:$event})" @page-change="navigate({page:$event})" @page-size-change="typeof $event==='number'&&navigate({per_page:$event})">
          <template #actions><select aria-label="发布状态筛选" :value="filters.status" @change="navigate({status:($event.target as HTMLSelectElement).value})"><option value="">全部状态</option><option v-for="(label,key) in statuses" :key="key" :value="key">{{label}}</option></select></template>
        </GlobalGrid>
        <dialog ref="reviewDialog" class="blog-review-dialog" @close="reviewId=null">
          <header class="job-header"><strong>{{reviewJob?.title||'发布任务处理'}}</strong><button class="erp-btn erp-btn-secondary" @click="closeReview">关闭</button></header>
          <div v-if="reviewJob" class="blog-dialog-actions">
            <template v-for="action in dialogActions(reviewJob)" :key="action.label">
              <a v-if="action.href" :href="action.href" target="_blank" rel="noopener noreferrer" class="erp-btn erp-btn-secondary">{{action.label}}</a>
              <button v-else-if="action.onClick" type="button" class="erp-btn erp-btn-secondary" :disabled="action.disabled" @click="action.onClick()">{{action.label}}</button>
            </template>
            <p v-if="reviewJob.error_code" class="warning">{{errors[reviewJob.error_code]||reviewJob.error_code}}</p>
          </div>
          <div v-if="reviewJob&&['needs_review','review_required'].includes(reviewJob.status)" class="review">
            <h3>重复文章检查</h3>
            <p v-if="!reviewJob.matches?.length">当前没有已确认的重复候选，重新检查后可安排发布。</p>
            <div v-for="m in reviewJob.matches||[]" :key="m.post_id" class="candidate">
              <strong>{{m.title}}</strong><span class="muted"> #{{m.post_id}} · {{m.status}} · {{m.title_match?'标题相同 ':''}}{{m.slug_match?'URL 相同':''}}</span><br>
              <a :href="m.url" target="_blank" rel="noopener noreferrer">查看现有文章</a>
            </div>
            <template v-if="canOperate">
              <fieldset><legend>请选择处理方式</legend>
                <label><input v-model="choice(reviewJob).action" type="radio" value="new"/>发布新文章（必须使用不同的 URL）</label>
                <label><input v-model="choice(reviewJob).action" type="radio" value="overwrite" :disabled="reviewJob.provider==='native'"/>覆盖现有文章（保留文章 ID 和 URL）<span v-if="reviewJob.provider==='native'" class="muted">（原生接口暂未开放）</span></label>
                <label><input v-model="choice(reviewJob).action" type="radio" value="abandon"/>放弃本次发布</label>
              </fieldset>
              <label v-if="choice(reviewJob).action==='new'">新文章 Slug<input v-model="choice(reviewJob).slug" type="text"/></label>
              <label v-if="choice(reviewJob).action==='overwrite'">确认覆盖对象<select v-model="choice(reviewJob).target"><option :value="null">请选择现有文章</option><option v-for="m in reviewJob.matches||[]" :key="m.post_id" :value="m.post_id" :disabled="m.status==='private'">#{{m.post_id}} {{m.title}}</option></select></label>
              <div class="mvp-actions"><button class="erp-btn erp-btn-primary" :disabled="busy===reviewJob.id||(!configured&&choice(reviewJob).action!=='abandon')||(choice(reviewJob).action==='overwrite'&&!choice(reviewJob).target)" @click="decide(reviewJob)">确认处理方式</button><button class="erp-btn erp-btn-secondary" :disabled="busy===reviewJob.id||!configured" @click="decide(reviewJob,'refresh')">重新检查</button></div>
            </template>
          </div>

        </dialog>
      </section>
    </div></div>
  </PageLayout>
</template>
<style scoped>
.erp-form-content{max-width:none}.blog-counts{display:flex;flex-wrap:wrap;gap:12px;margin:12px 0}.blog-counts span{border:1px solid #e1e7ea;border-radius:6px;padding:8px 14px}.blog-counts strong{margin-left:8px}.blog-review-dialog{width:min(720px,92vw);max-height:85vh;overflow:auto;border:1px solid #d8e0e3;border-radius:10px;padding:20px}.blog-dialog-actions{display:flex;flex-wrap:wrap;gap:8px;margin:12px 0}.blog-review-dialog::backdrop{background:#0f172a66}.blog-submit{margin-bottom:20px}.blog-submit form,.review{display:grid;gap:12px}.blog-submit label,.review>label{display:grid;gap:6px}.blog-submit input,.review input[type=text],.review select{min-height:38px;border:1px solid #d8e0e3;border-radius:6px;padding:8px;max-width:100%}.blog-submit button{justify-self:start}.job-header{display:flex;justify-content:space-between;align-items:flex-start;gap:12px;flex-wrap:wrap}.blog-job{padding:16px 0;border-top:1px solid #e6ecee;overflow-wrap:anywhere}.blog-job p{margin:8px 0}.muted{color:#66777e;font-size:13px}.job-status{font-size:13px;font-weight:600}.warning{color:#a14d16}.review{background:#f8fafb;border:1px solid #e1e7ea;border-radius:8px;padding:16px;margin-top:12px}.review h3{margin:0}.candidate{padding:10px;background:white;border:1px solid #e1e7ea;border-radius:6px}.review fieldset{display:grid;gap:8px;border:0;padding:0}.review fieldset label{display:flex;gap:8px;align-items:center}.review legend{font-weight:600;margin-bottom:8px}.blog-job a{text-decoration:underline;color:#2563a6}
</style>
