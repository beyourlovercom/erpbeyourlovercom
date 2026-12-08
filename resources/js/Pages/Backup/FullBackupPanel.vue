<script setup lang="ts">
import { onMounted, onUnmounted, ref, computed } from 'vue'

type Run = { id: number; state: string; createdAt: string | null; filename: string | null; size: number | null; downloadable: boolean; error: string | null }
const runs = ref<Run[]>([])
const busy = ref(false)
const loaded = ref(false)
const error = ref('')
const states: Record<string, string> = {queued:'等待后台处理',dumping:'备份数据库及附件',packaging:'打包',checksumming:'计算校验值',encrypting:'加密',ready:'已完成',verified:'已验证',failed:'失败',publishing:'处理中'}
const active = computed(() => runs.value.some(run => ['queued','dumping','packaging','checksumming','encrypting'].includes(run.state)))
let timer: ReturnType<typeof setTimeout> | undefined
let closed = false
let refreshing = false
const endpoint = '/settings/backup/full'

async function refresh() {
  if (closed || refreshing || busy.value) return
  refreshing = true
  try {
    const res = await fetch(endpoint, {credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json'}})
    if (!res.ok) throw Error()
    const result = await res.json()
    if (!Array.isArray(result.runs)) throw Error()
    if (!closed) { runs.value = result.runs; loaded.value = true; error.value = '' }
  } catch { if (!closed) error.value = '暂时无法读取任务状态，请刷新页面。' }
  finally { refreshing = false }
}
async function poll() {
  await refresh()
  if (!closed) timer = setTimeout(poll, 3000)
}
onMounted(poll)
onUnmounted(() => { closed = true; clearTimeout(timer) })

async function create() {
  if (!loaded.value || busy.value || active.value || refreshing) return
  busy.value = true; error.value = ''
  try {
    const res = await fetch(endpoint, {method:'POST',credentials:'same-origin',cache:'no-store',
      headers:{Accept:'application/json','X-CSRF-TOKEN':document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? ''}})
    if (res.status !== 202) throw Error()
    const result = await res.json()
    if (!Number.isInteger(result.run?.id)) throw Error()
    if (!closed) runs.value = [result.run, ...runs.value.filter(run => run.id !== result.run.id)]
  } catch {
    if (!closed) { loaded.value = false; error.value = '未确认任务创建，请刷新列表后再操作。' }
  } finally { busy.value = false }
}
function dateLabel(value: string | null) {
  return value ? new Date(value).toLocaleString('zh-CN',{timeZone:'Asia/Shanghai',hour12:false}) : '—'
}
</script>

<template>
  <section class="mvp-panel full-backup-panel">
    <h3>完整备份（加密）</h3>
    <p>数据库、持久业务附件、版本信息。后台执行，关闭页面不影响任务。</p>
    <button class="erp-btn erp-btn-primary" type="button" :disabled="!loaded || busy || active" @click="create">创建完整备份</button>
    <p v-if="error" role="alert" class="erp-field-error">{{ error }}</p>
    <p v-else-if="!loaded" role="status">正在读取任务列表…</p>
    <p v-else-if="active" role="status">后台备份中，任务状态自动更新。</p>
    <div v-if="runs.length" class="full-backup-runs">
      <div v-for="run in runs" :key="run.id" class="full-backup-row">
        <span>{{ dateLabel(run.createdAt) }} · {{ states[run.state] ?? run.state }}</span>
        <span v-if="run.filename">{{ run.filename }} · {{ ((run.size ?? 0)/1000000).toFixed(2) }} MB</span>
        <span v-if="run.error" class="erp-field-error">{{ run.error }}</span>
        <a v-if="run.downloadable" class="erp-btn" :href="endpoint+'/'+run.id+'/download'" :download="run.filename ?? undefined">下载</a>
      </div>
    </div>
    <p v-else-if="loaded">暂无完整备份。</p>
    <p class="full-backup-note">原生 .tar.zst.enc 格式 · 本地生成，不发布到外部平台。</p>
  </section>
</template>

<style scoped>
.full-backup-panel{display:grid;justify-items:start;gap:var(--byl-space-12);padding:var(--byl-space-20);border:1px solid var(--byl-border-subtle);border-radius:var(--byl-radius-lg);background:var(--byl-surface)}
.full-backup-panel p,.full-backup-panel h3{margin:0}.full-backup-runs{width:100%}.full-backup-row{display:flex;align-items:center;gap:12px;flex-wrap:wrap;padding:8px 0;border-bottom:1px solid var(--byl-border-subtle)}.full-backup-row a{margin-left:auto}.full-backup-note{color:var(--byl-text-muted)}
</style>

