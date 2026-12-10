<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import catalog from '../../../content/manuals/help-center-catalog.json'
import { Head, Link } from '@inertiajs/vue3'
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue'
import { pilotPageLayout } from '../../lib/workspaceKeepAlivePilot'
const PageLayout = pilotPageLayout(AuthenticatedLayout)
const inPilotHost = PageLayout !== AuthenticatedLayout

type Guide = { id:number; slug:string; content_type:string; title:string; summary:string|null; markdown_body?:string; status:string; published_at:string|null; updated_at:string|null }
const props = defineProps<{ title:string; contentType:string|null; guides:Guide[]; canManage:boolean }>()
const query = ref('')
const selected = ref('')
const typeLabel = (type:string) => ({ tutorial:'教程', video:'视频', manual:'手册' }[type] ?? type)
// An explicit slug registry; unclassified existing records remain visible.
const categories: Record<string,string> = Object.fromEntries([...catalog.map(item => [item.slug, item.category]), ['independent-restock-v1-v2', '库存与备货']])
const categoryOrder = [...new Set(catalog.map(item => item.category)), '其他教程']
const category = (guide:Guide) => categories[guide.slug] ?? '其他教程'
const groups = computed(() => {
  const keyword = query.value.trim().toLocaleLowerCase()
  const matching = props.guides.filter(guide => !keyword || [guide.title,guide.summary,guide.slug,guide.markdown_body,category(guide)].some(value => value?.toLocaleLowerCase().includes(keyword)))
  const map = new Map<string,Guide[]>()
  for (const guide of matching) {
    const key = category(guide)
    map.set(key,[...(map.get(key) ?? []),guide])
  }
  return [...map.entries()].map(([name,articles])=>({name,articles})).sort((a,b)=>categoryOrder.indexOf(a.name)-categoryOrder.indexOf(b.name))
})
const visibleGroups = computed(() => selected.value ? groups.value.filter(group=>group.name===selected.value) : groups.value)
watch([query,()=>props.contentType],()=>{selected.value=''})
</script>

<template>
  <Head v-if="!inPilotHost" :title="`${title} · BYL ERP`" />
  <PageLayout :title="title" :breadcrumbs="['BYL ERP', '指南', title]">
    <section class="mvp-page guide-page">
      <div class="mvp-page-heading">
        <div><p class="mvp-kicker">ERP HELP CENTER</p><h2>{{ title }}</h2><p>员工实用操作手册 · 查找步骤、图文说明与常见问题</p></div>
        <Link v-if="canManage" class="mvp-button mvp-button-primary" href="/guides/create">新建教程</Link>
      </div>
      <nav class="guide-tabs" aria-label="指南分类">
        <Link href="/guides">全部教程</Link><Link href="/guides/videos">视频教程</Link><Link href="/guides/manuals">操作手册</Link><Link href="/settings/changelog">版本更新</Link>
      </nav>
      <div class="guide-shell">
        <aside class="mvp-card guide-directory" aria-label="教程目录">
          <label for="guide-search">搜索教程</label>
          <input id="guide-search" v-model="query" type="search" placeholder="搜索标题、功能、操作步骤" />
          <button type="button" class="guide-category" :aria-pressed="!selected" @click="selected=''">全部分类</button>
          <div v-for="group in groups" :key="group.name" class="guide-category-group">
            <button type="button" class="guide-category" :aria-pressed="selected===group.name" @click="selected=group.name">{{ group.name }} · {{ group.articles.length }}</button>
            <Link v-for="guide in group.articles" :key="guide.id" class="guide-directory-link" :href="`/guides/${guide.slug}`">{{ guide.title }}</Link>
          </div>
        </aside>
        <div class="guide-results">
          <section v-for="group in visibleGroups" :key="group.name" class="mvp-card guide-group">
            <h3>{{ group.name }}</h3>
            <article v-for="guide in group.articles" :key="guide.id" class="guide-card">
              <div class="guide-card-meta"><span class="mvp-status">{{ typeLabel(guide.content_type) }}</span><span v-if="canManage" class="mvp-status">{{ guide.status === 'published' ? '已发布' : '草稿' }}</span></div>
              <h4><Link :href="`/guides/${guide.slug}`">{{ guide.title }}</Link></h4>
              <p>{{ guide.summary || '暂无摘要' }}</p>
              <div class="guide-card-actions"><Link :href="`/guides/${guide.slug}`">阅读教程</Link><Link v-if="canManage" :href="`/guides/${guide.slug}/edit`">编辑</Link></div>
            </article>
          </section>
          <div v-if="!visibleGroups.length" class="mvp-empty">{{ query ? '没有找到匹配教程。' : '当前分类暂无可阅读内容。' }}</div>
        </div>
      </div>
    </section>
  </PageLayout>
</template>

<style scoped>
.guide-tabs{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:18px}.guide-tabs a{padding:8px 12px;border:1px solid var(--border,#dbe2e8);border-radius:8px;text-decoration:none}.guide-shell{display:grid;grid-template-columns:250px minmax(0,1fr);gap:18px;align-items:start}.guide-directory{position:sticky;top:84px;display:flex;flex-direction:column;gap:10px;max-height:calc(100vh - 110px);overflow:auto}.guide-directory input{width:100%;min-width:0;padding:9px;border:1px solid var(--border,#dbe2e8);border-radius:6px;background:transparent;color:inherit}.guide-category-group{display:flex;flex-direction:column;gap:5px}.guide-category{border:0;background:transparent;text-align:left;padding:8px;border-radius:6px;color:inherit;font-weight:600;cursor:pointer}.guide-category[aria-pressed=true]{background:var(--surface-2,#e9e3f5);color:var(--text,#29233c)}.guide-directory-link{padding:4px 8px 4px 16px;font-size:13px;text-decoration:none}.guide-results{display:grid;gap:14px;min-width:0}.guide-group h3{margin:0 0 10px}.guide-card{padding:14px 0;border-top:1px solid var(--border,#dbe2e8)}.guide-card h4{margin:8px 0 6px}.guide-card p{margin:0;color:var(--text-muted,#64748b)}.guide-card-meta,.guide-card-actions{display:flex;gap:8px;align-items:center}.guide-card-actions{margin-top:10px}@media(max-width:800px){.guide-shell{grid-template-columns:1fr}.guide-directory{position:static;max-height:320px}}
</style>
