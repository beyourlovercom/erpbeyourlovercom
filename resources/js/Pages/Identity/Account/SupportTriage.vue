<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import { Head, Link } from '@inertiajs/vue3'
import AuthenticatedLayout from '../../../Layouts/AuthenticatedLayout.vue'

type Mail = { id: string; subject: string | null; receivedAt: number; direction: string }
type Result = { id: number; number: string; customer?: string }
type Kind = 'orders' | 'tickets'
const props = defineProps<{
    messages: { data: Mail[]; total: number; prev_page_url: string | null; next_page_url: string | null }
    all: boolean; canSwitch: boolean; canLink: boolean; ticketLinksEnabled: boolean
}>()
const base = '/exmail/support-triage'
const selected = ref('')
const filter = ref('')
const kind = ref<Kind>('orders')
const query = ref('')
const feedback = ref('')
const results = ref<Result[]>([])
const mode = ref('list')
const busy = ref(false)
const full = ref(false)
const splitView = ref(true)
const fullButton = ref<HTMLButtonElement>()
async function toggleFull(next: boolean) {
    full.value = next
    await nextTick()
    fullButton.value?.focus({ preventScroll: true })
}
const detail = ref<HTMLElement>()
let revision = 0
let matchedQuery = ''
let scope = 0
const rows = computed(() => props.messages.data.filter(m =>
    !filter.value.trim() || (m.subject ?? '').toLowerCase().includes(filter.value.trim().toLowerCase())))
const active = computed(() => rows.value.find(row => row.id === selected.value))
const date = new Intl.DateTimeFormat('zh-CN', { timeZone: 'Asia/Shanghai', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' })
const when = (t: number) => date.format(new Date(t * 1000))
function reset() {
    scope++; revision = 0; results.value = []; feedback.value = ''; mode.value = 'list'
    query.value = ''; matchedQuery = ''; busy.value = false
}
watch([selected, kind], reset, { flush: 'sync' })
watch(() => props.messages, () => { selected.value = ''; filter.value = ''; reset() })
async function select(id: string) { splitView.value = true; selected.value = id; await nextTick(); detail.value?.focus() }
async function request(op: 'list' | 'search' | 'add' | 'remove', id?: number) {
    const item = active.value
    if (!item || !props.canLink || busy.value) return
    const ticket = kind.value
    const term = op === 'search' ? query.value.trim() : matchedQuery
    if (op === 'search' && !term) { feedback.value = '请输入完整订单号。'; return }
    const stamp = scope
    busy.value = true
    feedback.value = ''
    try {
        const response = await fetch(base + '/' + encodeURIComponent(item.id) + '/' + ticket, {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json',
                'X-CSRF-TOKEN': document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '' },
            body: JSON.stringify({ op, revision, ...(id === undefined ? {} : { ids: [id] }),
                ...((op === 'search' || (op === 'add' && ticket === 'tickets')) ? { query: term } : {}) }),
        })
        if (!response.ok) throw new Error(response.status === 409 ? '这封邮件的关联已变更，请点「已关联」刷新。'
            : response.status === 403 ? '当前账号没有此操作权限。'
                : response.status === 503 && ticket === 'tickets' ? '工单关联暂未启用。' : '操作未完成，请刷新后再试。')
        const data = await response.json()
        if (stamp !== scope || active.value?.id !== item.id) return
        if (!Array.isArray(data[ticket]) || !Number.isInteger(data.revision)) throw new Error('未能读取关联状态，请刷新后再试。')
        revision = data.revision
        results.value = data[ticket]
        mode.value = op
        matchedQuery = op === 'search' ? term : ''
        feedback.value = op === 'add' ? '已关联。' : op === 'remove' ? '已撤回。'
            : results.value.length ? '' : op === 'search' ? '没有匹配的记录。' : '暂无已关联记录。'
    } catch (e) {
        if (stamp === scope && active.value?.id === item.id) {
            results.value = []
            feedback.value = e instanceof Error ? e.message : '操作未完成，请刷新后再试。'
        }
    } finally {
        if (stamp === scope) busy.value = false
    }
}
</script>

<template>
  <Head title="Support 邮件待归类 · BYL ERP" />
  <AuthenticatedLayout title="Support 邮件待归类" :breadcrumbs="['BYL ERP', '邮件', 'Support 待归类']">
    <section class="support-mail" :class="{ full }" tabindex="-1" @keydown.esc="toggleFull(false)">
      <header class="heading">
        <div><h1>Support 邮件待归类</h1><p>这里是邮件索引。正文、附件和回复请在腾讯企业邮箱处理。</p></div>
        <div class="actions">
          <Link v-if="canSwitch" href="/mail?view=mailboxes" class="control">切换邮箱</Link>
        </div>
      </header>
      <div class="toolbar">
        <nav class="actions" aria-label="邮件列表">
          <Link :href="base" class="control" :class="{ picked: !all }" :aria-current="!all ? 'page' : undefined">待归类</Link>
          <Link :href="base + '?view=all'" class="control" :class="{ picked: all }" :aria-current="all ? 'page' : undefined">全部索引</Link>
        </nav>
        <div class="actions view-tools">
          <input v-model="filter" type="search" aria-label="筛选本页邮件主题" placeholder="筛选本页主题" />
          <button type="button" class="control" @click="splitView = !splitView">{{ splitView ? '列表视图' : '分栏视图' }}</button>
          <button ref="fullButton" class="control" type="button" :aria-pressed="full" @click="toggleFull(!full)">{{ full ? '退出全屏' : '全屏' }}</button>
        </div>
      </div>
      <div class="split" :class="{ 'has-selection': active && splitView, 'list-only': !splitView }">
        <div class="listing">
          <div class="list-label">共 {{ messages.total }} 封 · 北京时间</div>
          <button v-for="row in rows" :key="row.id" type="button" class="message" :class="{ selected: row.id === selected }" :aria-pressed="row.id === selected" @click="select(row.id)">
            <strong>{{ row.subject || '（无主题）' }}</strong><span>{{ when(row.receivedAt) }}</span>
          </button>
          <p v-if="!rows.length" class="empty">{{ filter ? '本页没有匹配邮件。' : '暂无邮件索引。' }}</p>
          <div v-if="messages.prev_page_url || messages.next_page_url" class="list-label actions">
            <Link v-if="messages.prev_page_url" :href="messages.prev_page_url" class="control">上一页</Link>
            <Link v-if="messages.next_page_url" :href="messages.next_page_url" class="control">下一页</Link>
          </div>
        </div>
        <article v-show="splitView" ref="detail" class="reading" tabindex="-1">
          <template v-if="active">
            <button type="button" class="control mobile-back" @click="selected = ''">‹ 返回列表</button>
            <div class="reading-bar"><strong>邮件索引</strong><button v-if="canLink" type="button" class="control" @click="detail?.querySelector<HTMLInputElement>('.relation input')?.focus()">关联订单</button></div>
            <div class="titleline">
              <h2>{{ active.subject || '（无主题）' }}</h2>
              <div class="metadata"><time :datetime="new Date(active.receivedAt * 1000).toISOString()">{{ when(active.receivedAt) }}</time><span class="chip">{{ active.direction === 'inbox' ? '收到' : '已发送' }}</span></div>
            </div>
            <section class="relation">
              <h3>业务关联</h3>
              <template v-if="canLink">
                <form class="actions" @submit.prevent="request('search')">
                  <select v-model="kind" aria-label="关联类型" :disabled="busy"><option value="orders">客户订单</option><option v-if="ticketLinksEnabled" value="tickets">客服工单</option></select>
                  <input v-model="query" type="search" maxlength="100" aria-label="完整订单号" placeholder="输入完整订单号" :disabled="busy" />
                  <button type="submit" class="control picked" :disabled="busy">搜索</button>
                  <button type="button" class="control" :disabled="busy" @click="request('list')">已关联</button>
                </form>
                <p v-if="feedback" role="status">{{ feedback }}</p>
                <ul v-if="results.length" class="results">
                  <li v-for="row in results" :key="row.id"><span>{{ row.number }}{{ row.customer ? ' · ' + row.customer : '' }}</span><button type="button" class="control" :disabled="busy" @click="request(mode === 'search' ? 'add' : 'remove', row.id)">{{ mode === 'search' ? '确认关联' : '撤回' }}</button></li>
                </ul>
              </template>
              <p v-else>管理员在此只查看邮件索引，订单关联仍由 Vita 处理。</p>
            </section>
          </template>
          <p v-else class="empty">从左侧选一封邮件，查看主题和业务关联。</p>
        </article>
      </div>
    </section>
  </AuthenticatedLayout>
</template>

<style scoped>
.support-mail{--line:#e1e9e4;--green:#116354;--muted:#5d6d67;--bg:#f3f6f4;color:#182723;padding:20px;max-width:1600px;margin:auto}
.heading,.toolbar,.metadata,.results li{display:flex;align-items:center;justify-content:space-between;gap:12px}
.heading h1{font-size:27px;line-height:1.2;margin:0 0 5px}.heading p,.metadata,.empty,.list-label{color:var(--muted);font-size:.85rem}
.actions{display:flex;align-items:center;gap:6px;flex-wrap:wrap}.toolbar{margin-top:16px;padding:10px 12px;background:#fff;border:1px solid var(--line);border-radius:14px 14px 0 0}
.control,input,select{min-height:36px;border:1px solid var(--line);border-radius:8px;background:#fff;padding:6px 10px;color:inherit}
.control{text-decoration:none;white-space:nowrap;font-weight:650}.control:disabled{opacity:.55}.control:hover:not(:disabled),.picked{background:#e7f4ed;color:var(--green)}
.split{display:grid;grid-template-columns:minmax(220px,1fr) minmax(0,1.8fr);background:#fff;border:1px solid var(--line);border-top:0;border-radius:0 0 14px 14px;min-height:450px}
.listing,.reading{min-width:0;max-height:70vh;overflow:auto}.listing{border-right:1px solid var(--line)}.list-label{padding:10px 12px;border-bottom:1px solid var(--line)}
.message{display:grid;width:100%;gap:4px;padding:10px 12px;border:0;border-bottom:1px solid var(--line);text-align:left;background:#fff}.message strong{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.message span{font-size:.75rem;color:var(--muted)}.message:hover,.message.selected{background:#eef7f1}.message.selected{box-shadow:inset 3px 0 var(--green)}
.reading{padding:18px}.reading h2{font-size:22px;margin:10px 0 16px;overflow-wrap:anywhere}.reading h3{font-size:15px;margin-bottom:8px}.metadata{justify-content:flex-end}.chip{background:#e7f4ed;color:var(--green);padding:3px 9px;border-radius:99px}
.relation{border-top:1px solid var(--line);padding:12px 0}.relation input{flex:1;min-width:140px}.relation p{margin-top:10px}.results{margin-top:10px}.results li{padding:6px 0;border-top:1px solid var(--line)}.empty{text-align:center;padding:24px}
.mobile-back{display:none}.full{position:fixed;z-index:200;inset:0;max-width:none;overflow:auto;background:var(--bg)}.full .split{min-height:calc(100dvh - 145px)}.full .listing,.full .reading{max-height:calc(100dvh - 145px)}
.list-only{grid-template-columns:minmax(0,1fr)}.list-only .listing{border-right:0}
.view-tools{justify-content:flex-end}.view-tools .control,.reading-bar .control{min-height:29px;padding:3px 8px;font-size:.78rem}
.reading-bar,.titleline{display:flex;align-items:center;justify-content:space-between;gap:8px}.reading-bar{min-height:32px;color:var(--muted);font-size:.8rem}
.titleline{align-items:baseline;border-bottom:1px solid var(--line);padding:5px 0 10px}.titleline h2{flex:1;min-width:0;margin:0}.titleline .metadata{gap:5px;white-space:nowrap}
.titleline time{font-variant-numeric:tabular-nums}.titleline+.relation{border-top:0}
@media(max-width:760px){.titleline time{display:none}.view-tools{justify-content:flex-start}}
@media(max-width:680px){.support-mail{padding:10px}.heading{align-items:flex-start}.heading h1{font-size:20px}.toolbar{flex-wrap:wrap}.toolbar input{flex:1;min-width:0}.split{display:block;min-height:360px}.listing{border-right:0}.split:not(.has-selection) .reading,.has-selection .listing{display:none}.mobile-back{display:inline-block}.reading{padding:12px}.reading h2{font-size:19px}.metadata{margin-top:8px}}
</style>

