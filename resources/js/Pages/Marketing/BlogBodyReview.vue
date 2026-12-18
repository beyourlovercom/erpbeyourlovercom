<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import type { BlogBodyBlock, BlogBodyEdits } from './blogEditorialTypes'

const props = defineProps<{ blocks:BlogBodyBlock[]; jobId:number; title:string; modelValue:BlogBodyEdits }>()
const emit = defineEmits<{ 'update:modelValue':[BlogBodyEdits] }>()
const filter = ref<'all'|'image'|'excluded'>('all')
const section = ref('')
const hidden = computed(() => new Set(props.modelValue.excluded))
const visible = computed(() => props.blocks.filter(b => filter.value==='all'||(filter.value==='image'&&b.kind==='image')||(filter.value==='excluded'&&hidden.value.has(b.id))))
const kept = computed(() => props.blocks.filter(b => !hidden.value.has(b.id)))
const kind: Record<string,string> = {text:'正文',h2:'H2 标题',heading:'小标题',list:'列表',image:'图片'}
const thumbnail = (b:BlogBodyBlock) => '/marketing/blog-publishing/'+props.jobId+'/review/cover?image='+encodeURIComponent(b.image||'')
function value(b:BlogBodyBlock, k:'alt'|'link') {return (b.image ? props.modelValue.images[b.image]?.[k] : undefined) ?? b[k]}
function field(b:BlogBodyBlock, k:'alt'|'link', v:string) {
    if (!b.image) return
    emit('update:modelValue',{...props.modelValue,images:{...props.modelValue.images,[b.image]:{...props.modelValue.images[b.image],[k]:v}}})
}
function toggle(id:number) {
    const next=new Set(hidden.value)
    if(next.has(id)) next.delete(id)
    else next.add(id)
    emit('update:modelValue',{...props.modelValue,excluded:[...next]})
}
function good(v:string) {
    if(!v.trim() || v.length>2048 || /\\|\s/.test(v.trim())) return ''
    try{const u=new URL(v.trim());return ['http:','https:'].includes(u.protocol)&&!u.username&&!u.password?u.href:''}catch{return ''}
}
function jumpPreview(){document.getElementById('blog-body-preflight')?.scrollIntoView({block:'start'})}
function reset(){emit('update:modelValue',{excluded:[],images:{}});filter.value='all'}
watch(section,async (v)=>{if(!v)return;filter.value='all';await nextTick();document.getElementById('blog-block-'+v)?.scrollIntoView({block:'center'});section.value=''})
</script>

<template>
<div class="body-review">
  <section class="body-panel">
    <header><h2>正文审核</h2><p>只调整本次发布。排除后可恢复，不会改原稿。</p>
      <div class="body-filters" aria-label="筛选正文">
        <button v-for="opt in [{id:'all',label:'全部正文'},{id:'image',label:'只看图片'},{id:'excluded',label:'已排除'}] as const" :key="opt.id" type="button" :aria-pressed="filter===opt.id" @click="filter=opt.id">{{opt.label}}</button>
        <button type="button" class="jump-preview" @click="jumpPreview">跳到发布预览</button>
      </div>
      <label class="section-jump">跳到章节 <select v-model="section"><option value="">选择 H2</option><option v-for="b in blocks.filter(x=>x.kind==='h2')" :key="b.id" :value="String(b.id)">{{b.text}}</option></select></label>
    </header>
    <div class="body-list">
      <p v-if="!visible.length">没有符合筛选条件的内容。</p>
      <article v-for="b in visible" :id="'blog-block-'+b.id" :key="b.id" class="body-card" :class="{excluded:hidden.has(b.id)}">
        <div class="block-top"><strong>{{kind[b.kind]}} · {{b.id}}</strong><button type="button" @click="toggle(b.id)">{{hidden.has(b.id)?'恢复发布':'不发布'}}</button></div>
        <template v-if="b.kind==='image'">
          <div class="body-image">
            <img :src="thumbnail(b)" :alt="value(b,'alt')" loading="lazy">
            <div>
              <label>图片超链接<input :value="value(b,'link')" placeholder="留空表示不加链接" maxlength="2048" @input="field(b,'link',($event.target as HTMLInputElement).value)"></label>
              <small v-if="value(b,'link').trim()&&!good(value(b,'link'))" class="body-warn">仅支持 HTTP / HTTPS；无效链接会留空。</small>
              <label>图片 Alt<input :value="value(b,'alt')" placeholder="留空也能发布" maxlength="180" @input="field(b,'alt',($event.target as HTMLInputElement).value)"></label>
              <button v-if="b.section" type="button" @click="field(b,'alt',b.section)">使用本节 H2</button>
            </div>
          </div>
        </template>
        <p v-else :class="{heading:b.kind==='h2'||b.kind==='heading'}">{{b.text}}</p>
      </article>
    </div>
  </section>
  <aside id="blog-body-preflight" class="body-panel body-preview">
    <header><h2>发布预览</h2><p>只显示本次会发布的正文。图片 Alt 和链接随编辑更新。</p></header>
    <div class="article-preview">
      <h3>{{title || '未填写标题'}}</h3>
      <p v-if="!kept.length">没有保留的正文。</p>
      <template v-for="b in kept" :key="b.id">
        <figure v-if="b.kind==='image'">
          <a v-if="good(value(b,'link'))" :href="good(value(b,'link'))" target="_blank" rel="noopener noreferrer"><img :src="thumbnail(b)" :alt="value(b,'alt')" loading="lazy"></a>
          <img v-else :src="thumbnail(b)" :alt="value(b,'alt')" loading="lazy">
        </figure>
        <div v-else class="preview-block" v-html="b.preview_html"></div>
      </template>
    </div>
    <footer><span role="status">保留 {{kept.length}} 项 · 排除 {{hidden.size}} 项</span><button type="button" @click="reset">恢复原始预览</button></footer>
  </aside>
</div>
</template>

<style scoped>
.body-review{display:grid;grid-template-columns:minmax(0,1.24fr) minmax(0,1fr);gap:16px;align-items:start;margin:18px 0;color:#172a23}.body-panel{min-width:0;background:#fff;border:1px solid #dce7e0;border-radius:12px;overflow:hidden}.body-panel header{border-bottom:1px solid #dce7e0;padding:15px 16px 11px}.body-panel h2{font-size:17px;margin:0}.body-panel header p{margin:3px 0 0;font-size:13px;color:#536961}.body-filters{display:flex;gap:6px;flex-wrap:wrap;margin:10px 0}.body-filters button,.body-card button,.body-preview button{background:#fff;color:#20483c;border:1px solid #ccdfd6;border-radius:7px;padding:4px 8px;font-size:12px}.body-filters button[aria-pressed=true]{background:#eaf5ef;border-color:#9cc9b7;font-weight:700}.jump-preview{margin-left:auto}.section-jump{font-size:12px;display:flex;gap:7px;align-items:center}.section-jump select{max-width:70%;padding:3px;border:1px solid #dce7e0;border-radius:6px}.body-list{padding:12px;background:#f9fbfa}.body-card{border:1px solid #dce7e0;border-radius:9px;padding:10px 12px;margin-bottom:7px;background:#fff;scroll-margin-top:20px}.body-card.excluded{background:#fff7ed;border-color:#ebd8bf}.body-card.excluded>p{text-decoration:line-through}.body-card p{margin:7px 0 0;font-size:13px;overflow-wrap:anywhere}.body-card .heading{font-weight:700}.block-top{display:flex;justify-content:space-between;align-items:center;color:#536961;font-size:12px;gap:8px}.body-image{display:grid;grid-template-columns:100px minmax(0,1fr);gap:10px;margin-top:8px}.body-image img{width:100%;height:91px;object-fit:contain;border-radius:6px;background:#eff5f1}.body-image label{display:grid;font-weight:700;margin-bottom:5px;font-size:12px;gap:3px}.body-image input{width:100%;min-width:0;border:1px solid #bdd4ca;border-radius:6px;padding:4px 7px;font-size:13px;font-weight:400}.body-warn{color:#875217;font-size:11px}.body-preview{position:sticky;top:10px}.body-preview footer{display:flex;align-items:center;justify-content:space-between;gap:8px;padding:9px 12px;border-top:1px solid #dce7e0;color:#145d4c;font-size:12px}.article-preview{padding:16px 20px;max-height:calc(100vh - 230px);overflow:auto;overflow-wrap:anywhere}.article-preview h3{font-size:22px;margin:0 0 12px}.article-preview :deep(h2){margin-top:18px;color:#234e42}.article-preview :deep(p),.article-preview :deep(li){font-size:14px}.article-preview :deep(ul),.article-preview :deep(ol){padding-inline-start:20px}.article-preview figure{margin:12px 0}.article-preview img{max-width:100%;max-height:390px;height:auto;border-radius:7px}.article-preview a{display:inline-block}.preview-block{margin:0 0 7px}
@media(max-width:820px){.body-review{grid-template-columns:minmax(0,1fr);gap:10px}.body-preview{position:static}.article-preview{max-height:none}.body-image{grid-template-columns:78px minmax(0,1fr)}.body-image img{height:72px}}
</style>
