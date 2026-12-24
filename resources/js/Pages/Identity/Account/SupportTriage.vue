<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import AuthenticatedLayout from '../../../Layouts/AuthenticatedLayout.vue'
import ExmailWorkspace from './components/ExmailWorkspace.vue'
import OrderQuickView from '../../../Components/Orders/OrderQuickView.vue'
import SupportTicketSuggestion from './components/SupportTicketSuggestion.vue'
import { orderDetailPath } from './components/mailOrderDestination'
import type { ExmailAction, ExmailLabel } from './components/exmailWorkspaceTypes'
import { label as ticketStatusLabel } from '../../Customers/Support/ticketWorkbenchLabels'
import { mailAssociationLabel, safeTicketUrl } from './components/supportMailAssociation'
import type { AssociationStage } from './components/supportMailAssociation'

type Mail = { id: string; subject: string | null; receivedAt: number; direction: string; unread?: boolean; associationStage?: AssociationStage }
type Result = { id: number; number: string; customer?: string; subject?: string; status?: string; url?: string; mailCount?: number; orderNumber?: string }
type Kind = 'orders' | 'tickets'
const props = defineProps<{
    messages: { data: Mail[]; total: number; prev_page_url: string | null; next_page_url: string | null }
    all: boolean; unread?: boolean; unreadUrl?: string; canSwitch: boolean; canLink: boolean; ticketLinksEnabled: boolean; suggestionsEnabled?: boolean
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
const replacingRevision = ref<number | null>(null)
const panel = ref(false)
const searchInput = ref<HTMLInputElement>()
const quickOrder = ref<{ path: string; number: string }>()
function viewOrder(row: Result) {
    const path = orderPath(row)
    if (path) quickOrder.value = { path, number: row.number }
}
function cancelOrder(row: Result) {
    if (!busy.value && window.confirm('取消此邮件与订单 ' + row.number + ' 的关联？不会删除邮件或订单。'))
        return request('remove', row.id)
}
const sortDirection = ref<'asc' | 'desc'>('desc')
let revision = 0
let needsRefresh = false
let scope = 0
const rows = computed(() => props.messages.data.filter(m =>
    !filter.value.trim() || (m.subject ?? '').toLowerCase().includes(filter.value.trim().toLowerCase()))
    .slice().sort((a,b) => (sortDirection.value === 'asc' ? 1 : -1) * (a.receivedAt - b.receivedAt)))
const active = computed(() => rows.value.find(row => row.id === selected.value))
const day = new Intl.DateTimeFormat('zh-CN', { timeZone: 'Asia/Shanghai', year: 'numeric', month: '2-digit', day: '2-digit' })
const time = new Intl.DateTimeFormat('zh-CN', { timeZone: 'Asia/Shanghai', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' })
function labelsFor(row: Mail): ExmailLabel[] {
    const text = props.ticketLinksEnabled && mailAssociationLabel(row.associationStage)
    return text ? [{ text, tone: row.associationStage === 'ticket_linked' ? 'green' : 'warning' }] : []
}
const projected = computed(() => rows.value.map(row => ({
    id: row.id, subject: row.subject || '（无主题）', day: day.format(row.receivedAt * 1000),
    time: time.format(row.receivedAt * 1000), datetime: new Date(row.receivedAt * 1000).toISOString(), unread: row.unread, labels: labelsFor(row),
})))
const message = computed(() => {
    const row = active.value
    if (!row) return undefined
    return { ...projected.value.find(m => m.id === row.id)!, body: null,
        direction: row.direction === 'sent' ? 'sent' as const : 'inbox' as const }
})
const folders = [
    { id: 'inbox', label: '收件箱' },
    { id: 'sent', label: '已发送', disabled: true },
    { id: 'outbox', label: '发送记录', disabled: true },
]
async function markupAction(action: ExmailAction) {
    if ((action.kind !== 'order' && action.kind !== 'ticket') || !props.canLink || !active.value
        || action.messageId !== active.value.id || (action.kind === 'ticket' && !props.ticketLinksEnabled)) return
    kind.value = action.kind === 'ticket' ? 'tickets' : 'orders'
    if (action.kind === 'order') await request('list')
    if (active.value?.id !== action.messageId) return
    panel.value = true
    await nextTick()
    searchInput.value?.focus()
    if (kind.value === 'tickets') void request('list')
}
function closePanel() {
    panel.value = false
    if (needsRefresh) {
        needsRefresh = false
        router.reload({ only: ['messages'] })
    }
}
function page(direction: 'previous' | 'next') {
    const url = direction === 'previous' ? props.messages.prev_page_url : props.messages.next_page_url
    if (url) router.visit(url)
}
function reset() {
    quickOrder.value = undefined
    scope++; revision = 0; results.value = []; feedback.value = ''; mode.value = 'list'
    query.value = ''; busy.value = false; replacingRevision.value = null
}
watch([selected, kind], reset, { flush: 'sync' })
watch(() => props.messages, () => { selected.value = ''; filter.value = ''; panel.value = false; reset() })
async function startReplace() {
    if (busy.value || mode.value === 'search' || !results.value.length) return
    replacingRevision.value = revision
    query.value = ''; results.value = []; feedback.value = ''
    await nextTick()
    searchInput.value?.focus()
}
async function request(op: 'list' | 'search' | 'add' | 'remove' | 'replace', id?: number) {
    const item = active.value
    if (!item || !props.canLink || busy.value) return
    const ticket = kind.value
    if (op === 'list') replacingRevision.value = null
    if (op === 'replace' && (ticket !== 'tickets' || replacingRevision.value !== revision)) return
    const ticketWrite = ticket === 'tickets' && (op === 'add' || op === 'replace')
    const term = op === 'search' ? query.value.trim() : results.value.find(row => row.id === id)?.orderNumber
    if (op === 'search' && !term) { feedback.value = '请输入订单号，可输入部分号码。'; return }
    if (ticketWrite && !term) { feedback.value = '未能确认候选订单，请重新搜索。'; return }
    const stamp = scope
    busy.value = true
    feedback.value = ''
    try {
        const response = await fetch(base + '/' + encodeURIComponent(item.id) + '/' + ticket, {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json',
                'X-CSRF-TOKEN': document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '' },
            body: JSON.stringify({ op, revision, ...(id === undefined ? {} : { ids: [id] }),
                ...((op === 'search' || ((op === 'add' || op === 'replace') && ticket === 'tickets')) ? { query: term } : {}) }),
        })
        if (!response.ok) throw new Error(response.status === 409 ? '这封邮件的关联已变更，请点「已关联」刷新。'
            : response.status === 403 ? '当前账号没有此操作权限。'
                : response.status === 503 && ticket === 'tickets' ? '工单关联暂未启用。' : '操作未完成，请刷新后再试。')
        const data = await response.json()
        if (stamp !== scope || active.value?.id !== item.id) return
        if (!Array.isArray(data[ticket]) || !Number.isInteger(data.revision)) throw new Error('未能读取关联状态，请刷新后再试。')
        if (op === 'search' && replacingRevision.value !== null && replacingRevision.value !== data.revision) {
            replacingRevision.value = null; results.value = []; mode.value = 'list'
            feedback.value = '这封邮件的关联已变更，请点「已关联」刷新。'
            return
        }
        if (op === 'replace') replacingRevision.value = null
        if (props.ticketLinksEnabled && ['add', 'remove', 'replace'].includes(op)) needsRefresh = true
        revision = data.revision
        results.value = data[ticket]
        mode.value = op
        feedback.value = op === 'replace' ? '已改派。' : op === 'add' ? '已关联。' : op === 'remove' ? '已撤回。'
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
function orderPath(row: Result) { return orderDetailPath(row, window.location.origin) }
</script>

<template>
  <Head title="Support 邮件待归类 · BYL ERP" />
  <AuthenticatedLayout title="Support 邮件待归类" :breadcrumbs="['BYL ERP', '邮件', 'Support 待归类']">
    <OrderQuickView v-if="quickOrder" v-bind="quickOrder" @close="quickOrder = undefined" />
    <ExmailWorkspace
      title="Support" address="support@beyourlover.com" subtitle="客服邮件 · 邮件索引"
      :folders="folders" folder="inbox" :folder-link-selected="all" :rows="projected" :active-id="active?.id" :message="message"
      :search="filter" :sort-direction="sortDirection" :busy="busy" can-select
      :capabilities="{ order: canLink, ticket: canLink && ticketLinksEnabled }"
      :unavailable="{ sync:'Support 自动收件，暂不提供手动同步', compose:'当前入口仅提供已收邮件索引',
        reply:'请在腾讯企业邮箱回复', forward:'请在腾讯企业邮箱转发', tag:'此入口未接入邮件标签', download:'附件仍在腾讯企业邮箱' }"
      :status-text="'共 ' + messages.total + ' 封 · 北京时间'"
      :can-previous="!!messages.prev_page_url" :can-next="!!messages.next_page_url"
      search-placeholder="筛选本页主题"
      body-unavailable-text="当前只同步邮件索引。请在腾讯企业邮箱查看原正文和附件。"
      @folder="all && $event === 'inbox' && router.visit(base)" @search="filter = $event" @sort="sortDirection = $event" @open="selected = $event"
      @close="closePanel" @page="page" @action="markupAction"
    >
      <template #header-actions><Link v-if="canSwitch" href="/mail?view=mailboxes" class="exmail-button">切换邮箱</Link></template>
      <template #folder-links>
        <Link :href="base + '?view=all'" class="exmail-tab support-folder-link" :aria-current="all && !unread ? 'page' : undefined">全部邮件</Link>
        <Link :href="unreadUrl || base + '?view=unread'" class="exmail-tab support-folder-link" :aria-current="unread ? 'page' : undefined">未读</Link>
      </template>
      <template #list-tools>
        <nav class="support-modes" aria-label="索引范围">
          <Link :href="base" :aria-current="!all ? 'page' : undefined">待归类</Link>
        </nav>
      </template>
      <template #reader-extra>
        <SupportTicketSuggestion v-if="suggestionsEnabled && canLink && active" :message-id="active.id" @changed="router.reload({only:['messages']})"/>
      </template>
      <template #panels>
        <div v-if="panel && active" class="support-dialog" role="dialog" aria-modal="true" aria-labelledby="support-link-title"
             @keydown.esc.stop="!busy && closePanel()" @click.self="!busy && closePanel()">
          <section>
            <header><h2 id="support-link-title">{{ kind === 'tickets' ? (replacingRevision === null ? '关联工单' : '改派工单') : '关联订单' }}</h2>
              <button type="button" :disabled="busy" @click="closePanel">关闭</button></header>
            <form @submit.prevent="request('search')">
              <label>{{ kind === 'orders' ? '邮箱 / 订单号 / 物流单号' : '订单号' }}<input ref="searchInput" v-model="query" type="search" maxlength="100" :placeholder="kind === 'orders' ? '邮箱、部分订单号、物流单号、客户名称' : '可输入部分订单号，如 435'" /></label>
              <button type="submit" class="primary" :disabled="busy">搜索</button>
              <button type="button" :disabled="busy" @click="request('list')">已关联</button>
            </form>
            <p v-if="replacingRevision !== null">查找并确认目标工单后，会一次性替换本邮件已有的工单关联。</p>
            <button v-if="kind === 'tickets' && replacingRevision === null && mode !== 'search' && results.length" type="button" :disabled="busy" @click="startReplace">改派工单</button>
            <p v-if="feedback" role="status">{{ feedback }}</p>
            <ul v-if="results.length"><li v-for="row in results" :key="row.id">
              <div class="support-result">
                <strong>{{ row.number }}{{ row.customer ? ' · ' + row.customer : '' }}</strong>
                <small v-if="kind === 'tickets' && row.orderNumber">订单 {{ row.orderNumber }}</small>
                <span v-if="kind === 'tickets' && row.subject">{{ row.subject }}</span>
                <small v-if="kind === 'tickets' && (row.status || typeof row.mailCount === 'number')">
                  <span v-if="row.status">{{ ticketStatusLabel(row.status) }}</span>
                  <span v-if="typeof row.mailCount === 'number'">已关联 {{ row.mailCount }} 封邮件</span>
                </small>
              </div>
              <a v-if="kind === 'tickets' && safeTicketUrl(row.url)" :href="safeTicketUrl(row.url) || undefined">查看工单</a>
              <button v-if="kind === 'orders' && mode !== 'search' && orderPath(row)" type="button" @click="viewOrder(row)">看订单</button>
              <button v-if="kind === 'orders' && mode !== 'search'" type="button" :disabled="busy" @click="cancelOrder(row)">取消关联</button>
              <button v-else type="button" :disabled="busy" @click="request(mode === 'search' ? (replacingRevision === null ? 'add' : 'replace') : 'remove', row.id)">{{ mode === 'search' ? (replacingRevision === null ? '确认关联' : '确认改派') : '撤回' }}</button>
            </li></ul>
          </section>
        </div>
      </template>
    </ExmailWorkspace>
  </AuthenticatedLayout>
</template>

<style scoped>
.support-folder-link{display:inline-flex;align-items:center;text-decoration:none;white-space:nowrap}.support-folder-link[aria-current=page]{background:#e7f4ed;color:#164438;border-color:#a7c8b4}
.support-modes{display:flex;align-items:center;gap:4px}.support-modes a{padding:3px 7px;border:1px solid #e1e9e4;border-radius:6px;color:#52645d;text-decoration:none;font-size:11px;white-space:nowrap}.support-modes a[aria-current=page]{background:#e7f4ed;color:#164438}
.support-dialog{display:grid;place-items:center;position:fixed;inset:0;z-index:10020;background:#142b2675;padding:12px}
.support-dialog section{background:#fff;color:#182723;border:1px solid #e1e9e4;border-radius:16px;width:min(565px,100%);max-height:92dvh;overflow:auto;padding:20px}
.support-dialog header,.support-dialog form,.support-dialog li{display:flex;align-items:center;gap:7px;justify-content:space-between}.support-dialog header{margin-bottom:10px}.support-dialog h2{margin:0;font-size:20px}.support-dialog label{flex:1;min-width:95px}.support-dialog input{display:block;width:100%;border:1px solid #e1e9e4;border-radius:8px;padding:6px 8px}
.support-dialog form button{align-self:end}.support-dialog button{border:1px solid #e1e9e4;border-radius:8px;padding:7px 10px;background:#fff;white-space:nowrap}.support-dialog .primary{background:#116354;color:#fff}.support-dialog li{border-top:1px solid #e1e9e4;padding:8px 0}.support-dialog button:disabled{opacity:.55}
.support-dialog li{flex-wrap:wrap}.support-result{display:grid;gap:3px;flex:1;min-width:min(170px,100%);overflow-wrap:anywhere}.support-result small{display:flex;flex-wrap:wrap;gap:8px;color:#52645d}.support-dialog li a{color:#116354;white-space:nowrap}
</style>
