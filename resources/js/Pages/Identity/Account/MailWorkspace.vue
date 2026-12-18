<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3'
import axios from 'axios'
import { computed, onMounted, ref, onBeforeUnmount } from 'vue'
import AuthenticatedLayout from '../../../Layouts/AuthenticatedLayout.vue'
import ExmailWorkspace from './components/ExmailWorkspace.vue'
import { onlyLinkedOrderPath, orderDetailPath } from './components/mailOrderDestination'
import type { ExmailAction, ExmailMessage, ExmailRow } from './components/exmailWorkspaceTypes'
import { appendMailQuote, mailSnippet, makeMailQuote } from './mailWorkspacePresentation'

type Tag = { id: string; name: string; color: string; count: number }
type Row = {
    id: string
    subject: string
    from: string
    to: string
    date_header: string
    snippet: string
    files: number
    state?: string
    unread?: boolean | null
    starred?: boolean | null
}
type Detail = Row & { text: string; attachments: { part: number; name: string }[]; message_id: string;
    orderTicketSuggestions?: { orderNumber:string; basis:string; automatic:boolean; requiresChoice:boolean; truncated:boolean; revision:number; canConfirm:boolean; candidates:{id:number; ticketNumber:string; status:string; url:string}[] } | null
    ticketSuggestion?: { ticketNumber:string; subject:string; status:string; url:string; basis:string; automatic:boolean } | null }
type Order = { id: number; number: string; customer: string; date: string; status: string; url: string }
type Cursor = { epoch: number; before: number } | number
type Sync = {
    state: string
    message_count: number
    completed: number
    error?: string | null
    pending_count?: number
    pending?: { uid: number; reason: string }[]
}
const props = defineProps<{
    account: { id: string; address: string; send: boolean; manage: boolean; sync_days: number; enabled: boolean }
    canOrders: boolean
    canSwitch?: boolean
    canShareWithGreta?: boolean
}>()
const base = '/account/mailboxes/' + props.account.id + '/workspace'
const folders: Record<string, string> = { inbox: '收件箱', sent: '已发送', outbox: '发送记录' }
const states: Record<string, string> = {
    not_started: '未开始',
    queued: '排队中',
    running: '同步中',
    idle: '本轮完成',
    failed: '失败',
    interrupted: '已中断',
    uncertain: '发送结果不确定，请先核实',
    sending: '发送中',
    accepted: 'SMTP 已接受，待确认收件',
    submitted: '已提交',
}
const syncErrors: Record<string, string> = {
    imap_body_incomplete: '邮件未完整返回，未保存',
    imap_body_uid: '邮件 UID 校验失败，未保存',
    imap_message_too_large: '邮件超过 10 MiB 上限，未保存',
    imap_body_size: '邮件大小校验失败，未保存',
    imap_login: '邮箱认证失败',
    imap_search: '无法读取邮箱中的邮件列表',
}
function syncError(error?: string | null) {
    return (error && syncErrors[error]) || '同步未完成，未通过的邮件未保存'
}
const tags = ref<Tag[]>([]),
    total = ref(0),
    marks = ref<Record<string, string[]>>({})
const rows = ref<Row[]>([]),
    view = ref('inbox'),
    q = ref(''),
    selected = ref<Detail>(),
    next = ref<Cursor>(),
    history = ref<Cursor[]>([]),
    openedOutbox = ref<Row>(),
    selectedSort = ref<'asc'|'desc'>('desc')
const busy = ref(false),
    error = ref(''),
    notice = ref(''),
    panel = ref(''),
    sync = ref<Record<string, Sync>>({})
const chosen = ref<string[]>([]),
    name = ref(''),
    color = ref('teal'),
    edit = ref('')
const orders = ref<Order[]>([]),
    results = ref<Order[]>([]),
    term = ref(''),
    picked = ref<number[]>([])
const colors: Record<string, string> = {
    teal: '#277d78',
    blue: '#447bcc',
    orange: '#c68122',
    purple: '#8568b1',
    red: '#bd5050',
    gray: '#677a84',
}
const filtered = computed(() =>
    rows.value.filter((r) =>
        [r.subject, r.from, r.to, r.id, r.snippet, r.state]
            .join(' ')
            .toLowerCase()
            .includes(q.value.toLowerCase()),
    ),
)
const labels = (id: string) => tags.value.filter((t) => marks.value[id]?.includes(t.id))
const methods = computed(() => ({
    sync: props.account.enabled,
    compose: props.account.send && props.account.enabled,
    reply: props.account.send && props.account.enabled && !!selected.value?.message_id,
    forward: props.account.send && props.account.enabled && !!selected.value,
    tag: props.account.manage && !!selected.value, order: props.canOrders && !!selected.value,
    download: !!selected.value?.attachments?.length,
}))
const dates = new Intl.DateTimeFormat('zh-CN', { timeZone: 'Asia/Shanghai', year: 'numeric', month: '2-digit', day: '2-digit' })
const times = new Intl.DateTimeFormat('zh-CN', { timeZone: 'Asia/Shanghai', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' })
function mailTime(raw: string) {
    const t = Date.parse(raw || '')
    return Number.isFinite(t) ? { datetime: new Date(t).toISOString(), time: times.format(t), day: dates.format(t) } : { time: raw || undefined }
}
function viewLabels(id: string) {
    return labels(id).map(t => ({text: t.name, color: colors[t.color]}))
}
const viewRows = computed<ExmailRow[]>(() => {
    const arr = filtered.value.slice()
    if (selectedSort.value === 'asc') arr.reverse()
    return arr.map(r => ({
        id: r.id, subject: r.state ? (states[r.state] || r.state) : (r.subject || '（无主题）'),
        person: view.value === 'sent' ? r.to : r.from, snippet: r.state ? r.id : mailSnippet(r.snippet),
        ...mailTime(r.date_header), unread: typeof r.unread === 'boolean' ? r.unread : null,
        starred: typeof r.starred === 'boolean' ? r.starred : null,
        hasAttachments: typeof r.files === 'number' ? r.files > 0 : null,
        labels: viewLabels(r.id), status: r.state ? (states[r.state] || r.state) : undefined,
    }))
})
const viewMessage = computed<ExmailMessage | undefined>(() => {
    if (view.value === 'outbox' && openedOutbox.value) {
        const o = openedOutbox.value
        return { id: o.id, subject: o.subject || '发送记录', status: states[o.state || ''] || o.state,
            ...mailTime(o.date_header), direction: 'outbox', body: '发送记录反映提交状态；SMTP 接受不代表对方已收到。' }
    }
    const m = selected.value
    if (!m) return undefined
    return { id: m.id, subject: m.subject || '（无主题）', person: view.value === 'sent' ? m.to : m.from,
        ...mailTime(m.date_header), labels: viewLabels(m.id), body: m.text || null,
        direction: view.value === 'sent' ? 'sent' : 'inbox',
        attachments: (m.attachments || []).map(a => ({id: a.part, label: a.name, href: attachment(a.part)})) }
})
const ticketSuggestion = computed(() => {
    const item = selected.value?.ticketSuggestion
    return item?.basis === 'existing_reply_chain' && item.automatic === false
        && /^\/ticket-os\/[1-9]\d*$/.test(item.url) ? item : null
})
const orderTicketSuggestions = computed(() => {
    const item = selected.value?.orderTicketSuggestions
    if (item?.basis !== 'exact_order_number' || item.automatic !== false || !Array.isArray(item.candidates)) return null
    const candidates = item.candidates.filter(ticket => /^\/ticket-os\/[1-9]\d*$/.test(ticket.url))
    return candidates.length ? { ...item, candidates } : null
})
const ticketConfirmBusy = ref(false)
const ticketConfirmNotice = ref<{ mail: string; text: string }>()
async function confirmOrderTicket(id: number) {
    const mail = selected.value?.id
    const suggestion = orderTicketSuggestions.value
    if (!mail || !suggestion?.canConfirm || ticketConfirmBusy.value
        || !suggestion.candidates.some(ticket => ticket.id === id)
        || !window.confirm('确认把此邮件关联到所选工单？')) return
    ticketConfirmBusy.value = true
    try {
        await axios.post('/exmail/support-triage/' + encodeURIComponent(mail) + '/tickets', {
            op: 'confirm_candidate', ids: [id], query: suggestion.orderNumber, revision: suggestion.revision,
        })
        if (selected.value?.id === mail) {
            selected.value.orderTicketSuggestions = null
            selected.value.ticketSuggestion = null
        }
        ticketConfirmNotice.value = { mail, text: '已关联所选工单。' }
    } catch {
        ticketConfirmNotice.value = { mail, text: '未能关联，可能已变化；请重新打开邮件后核对。' }
    } finally {
        ticketConfirmBusy.value = false
    }
}
const gretaShareBusy = ref(false)
const gretaShareStatus = ref('')
async function shareWithGreta(mid: string, share: boolean, attachments = false) {
    if (!props.canShareWithGreta || gretaShareBusy.value || !mid
        || !window.confirm(share ? (attachments ? '共享该邮件正文和附件给 Greta？' : '仅共享该邮件正文给 Greta？') : '撤销 Greta 对该邮件的手动共享？')) return
    gretaShareBusy.value = true
    gretaShareStatus.value = ''
    try {
        await axios.post('/exmail/greta/share/' + props.account.id + '/' + mid, { share, attachments })
        gretaShareStatus.value = share ? '已共享给 Greta' : '已撤销手动共享'
    } catch {
        gretaShareStatus.value = '未能确认结果，请重试'
    } finally {
        gretaShareBusy.value = false
    }
}
function toolbarAction(action: ExmailAction) {
    if (busy.value || panel.value) return
    if (action.kind === 'sync' && methods.value.sync) return run(() => poll(true))
    if (action.kind === 'compose' && methods.value.compose) return compose('写邮件')
    if (!selected.value || action.messageId !== selected.value.id) return
    if (action.kind === 'reply' && methods.value.reply) compose('回复')
    if (action.kind === 'forward' && methods.value.forward) compose('转发')
    if (action.kind === 'tag' && methods.value.tag) open('标注')
    if (action.kind === 'order' && methods.value.order) return run(async () => {
        const messageId = selected.value?.id
        const data = await link('list')
        if (!Array.isArray(data.orders) || selected.value?.id !== messageId) return
        orders.value = data.orders
        const destination = onlyLinkedOrderPath(orders.value, window.location.origin)
        if (destination) router.visit(destination)
        else open('关联订单')
    })
}
function page(dir: 'previous'|'next') {
    if (dir === 'previous' && history.value.length) return run(() => load(view.value, history.value.slice(0,-1)))
    if (dir === 'next' && next.value) return run(() => load(view.value, [...history.value,next.value!]))
}
function openRow(id: string) {
    const row = rows.value.find(item => item.id === id)
    if (!row) return
    gretaShareStatus.value = ''
    if (view.value === 'outbox') { openedOutbox.value = row; return }
    return run(() => read(row))
}
const post = async (path: string, data: object) => (await axios.post(base + path, data)).data
const mark = (data: object) => post('/tags', data)
const link = (op: string, data: object = {}) =>
    post('/messages/' + selected.value!.id + '/orders', { op, ...data })
async function run(fn: () => Promise<void>) {
    if (busy.value) return
    busy.value = true
    error.value = ''
    notice.value = ''
    try {
        await fn()
    } catch (e) {
        const status = axios.isAxiosError(e) ? e.response?.status : 0
        if (status === 403) {
            selected.value = undefined
            openedOutbox.value = undefined
            rows.value = []
            orders.value = []
            tags.value = []
            sync.value = {}
            total.value = 0
            results.value = []
            panel.value = ''
        }
        error.value =
            e instanceof Error && !axios.isAxiosError(e)
                ? e.message
                : status === 403
                  ? '没有访问权限'
                  : status === 400
                    ? '请检查输入、标签重名或分页游标'
                    : status === 409
                      ? '邮箱工作台未启用或状态不允许'
                      : status === 422
                        ? '请检查填写内容'
                        : '操作未完成，请刷新后核实结果'
    } finally {
        busy.value = false
    }
}
async function refreshTags() {
    const data = (await axios.get(base + '/tags')).data
    tags.value = data.tags
    total.value = data.total
    if (rows.value.length && view.value !== 'outbox')
        marks.value = (await mark({ op: 'marks', ids: rows.value.map((r) => r.id) })).marks
}
async function load(key: string, cursors: Cursor[] = []) {
    view.value = key
    selected.value = undefined
    openedOutbox.value = undefined
    orders.value = []
    q.value = ''
    rows.value = []
    next.value = undefined
    history.value = cursors
    const cursor = cursors.at(-1)
    const data = folders[key]
        ? (await axios.get(base + (key === 'outbox' ? '/outbox' : '/folders/' + key), { params: cursor })).data
        : await mark({ op: 'view', tag: key, page: cursor ?? 0 })
    rows.value = data.items
    next.value = data.next
    await refreshTags()
}
async function read(row: Row) {
    if (row.state) return
    selected.value = undefined
    orders.value = []
    selected.value = { ...row, ...(await axios.get(base + '/messages/' + row.id)).data }
    if (props.canOrders) orders.value = (await link('list')).orders
}
async function poll(start = false) {
    for (const key of ['inbox', 'sent']) {
        const old = sync.value[key]
        const result = start ? await post('/sync/' + key, {}) : (await axios.get(base + '/sync/' + key)).data
        sync.value[key] = result
        if (
            !start &&
            old &&
            result.completed !== old.completed &&
            view.value === key &&
            !selected.value &&
            !history.value.length &&
            !q.value
        )
            await load(key)
    }
}
let timer: number
onMounted(() => {
    run(async () => {
        await load('inbox')
        if (props.account.enabled) await poll()
    })
    timer = window.setInterval(() => {
        if (!busy.value && !panel.value && !document.hidden && props.account.enabled)
            poll().catch(() => (sync.value = {}))
    }, 15000)
})
onBeforeUnmount(() => clearInterval(timer))
function linkedOrderPath(order: Order) { return orderDetailPath(order, window.location.origin) }
function open(p: string) {
    panel.value = p
    error.value = ''
    notice.value = ''
    edit.value = ''
    name.value = ''
    color.value = 'teal'
    chosen.value = [...(marks.value[selected.value?.id || ''] || [])]
    picked.value = []
    term.value = ''
    results.value = []
}
function editTag(t: Tag) {
    edit.value = t.id
    name.value = t.name
    color.value = t.color
}
async function saveTag() {
    const data = await mark({ op: 'save', name: name.value, color: color.value, id: edit.value || undefined })
    if (!edit.value && panel.value === '标注')
        chosen.value.push(data.tags.find((t: Tag) => !tags.value.some((x) => x.id === t.id)).id)
    tags.value = data.tags
    edit.value = ''
    name.value = ''
}
async function remove(t: Tag) {
    if (!confirm('移除「' + t.name + '」将解除 ' + t.count + ' 封邮件的标注，保留邮件和附件。')) return
    await mark({ op: 'delete', id: t.id })
    panel.value = ''
    await load(view.value === t.id ? 'all' : view.value)
}
async function assign() {
    await mark({ op: 'assign', mid: selected.value!.id, ids: chosen.value })
    panel.value = ''
    if (folders[view.value]) await refreshTags()
    else await load(view.value)
}
async function change(op: string, ids: number[]) {
    orders.value = (await link(op, { ids })).orders
    panel.value = ''
}
const draft = ref({ to: '', cc: '', bcc: '', subject: '', body: '', key: '' }),
    files = ref<File[]>([]),
    include = ref<number[]>([]),
    uncertain = ref(false),
    confirmation = ref(false),
    quote = ref('')
function compose(mode: string) {
    open(mode)
    files.value = []
    include.value = []
    uncertain.value = false
    confirmation.value = false
    quote.value = ''
    const m = selected.value,
        reply = mode === '回复',
        forward = mode === '转发'
    const recipient = m ? (view.value === 'sent' ? m.to : m.from) : ''
    draft.value = {
        key: crypto.randomUUID(),
        to: reply ? recipient.match(/<([^<>]+)>/)?.[1] || recipient : '',
        cc: '',
        bcc: '',
        subject: m && (reply || forward) ? (reply ? 'Re: ' : 'Fwd: ') + m.subject : '',
        body: forward && m ? '\n\n---------- 转发邮件 ----------\n' + m.from + '\n' + m.subject + '\n' + m.text : '',
    }
    if (reply && m) quote.value = makeMailQuote(m.from, m.date_header, m.text)
}
const attachment = (part: number) => base + '/messages/' + selected.value!.id + '/attachments/' + part
async function encoded(file: Blob) {
    return new Promise<string>((resolve, reject) => {
        const reader = new FileReader()
        reader.onload = () => resolve(String(reader.result).split(',')[1])
        reader.onerror = () => reject(new Error('附件读取失败'))
        reader.readAsDataURL(file)
    })
}
function confirmCompose() {
    if (!props.account.send || !props.account.enabled || uncertain.value || busy.value) return
    error.value = ''
    confirmation.value = true
}
async function send() {
    if (!confirmation.value || !props.account.send || !props.account.enabled || uncertain.value) return
    const d = draft.value
    const addresses = (s: string) => s.split(/[,;，；\s]+/).filter(Boolean)
    const items = [...files.value]
    const check = () => {
        if (items.length > 8 || items.reduce((n, f) => n + f.size, 0) > 5242880)
            throw new Error('附件最多 8 件，合计 5 MB')
    }
    check()
    for (const part of include.value) {
        const blob = (await axios.get(attachment(part), { responseType: 'blob' })).data
        items.push(new File([blob], selected.value!.attachments.find((a) => a.part === part)!.name))
        check()
    }
    const attachments = await Promise.all(items.map(async (f) => ({ name: f.name, data: await encoded(f) })))
    const message = {
        to: addresses(d.to),
        cc: addresses(d.cc),
        bcc: addresses(d.bcc),
        subject: d.subject,
        body: appendMailQuote(d.body, quote.value),
        attachments,
    }
    try {
        const result = await post('/outbox', {
            idempotency_key: d.key,
            message,
            reply_to: panel.value === '回复' ? selected.value?.id : undefined,
        })
        panel.value = ''
        confirmation.value = false
        notice.value = '发送记录 ' + result.id + ' · ' + (states[result.status] || result.status)
    } catch (e) {
        if (!axios.isAxiosError(e) || !e.response || e.response.status >= 500) {
            uncertain.value = true
            throw new Error('提交结果不确定，请先核对发送记录，切勿重复发送。')
        }
        throw e
    }
}
</script>
<template>
  <Head title="邮件工作台 · BYL ERP" />
  <AuthenticatedLayout title="邮件工作台" :breadcrumbs="['BYL ERP', '邮件', '邮件工作台']">
    <ExmailWorkspace title="邮件工作台" :address="account.address"
      :subtitle="account.sync_days ? '最近 ' + account.sync_days + ' 天' : '全部'"
      :folders="Object.entries(folders).map(([id,label]) => ({ id,label, count:sync[id]?.message_count }))"
      :folder="view" :rows="viewRows" :active-id="viewMessage?.id" :message="viewMessage"
      :search="q" search-placeholder="搜索当前页" :sort-direction="selectedSort"
      :capabilities="methods" :busy="busy" :loading="busy && !rows.length" :error="panel ? '' : error"
      :notice="notice" can-select :can-previous="!!history.length" :can-next="!!next"
      :status-text="sync.inbox?.completed ? '最近同步 ' + new Date(sync.inbox.completed * 1000).toLocaleString('zh-CN') : undefined"
      @folder="run(() => load($event))" @search="q = $event" @sort="selectedSort = $event"
      @open="openRow" @page="page" @action="toolbarAction"
    >
      <template #header-actions>
        <Link v-if="canSwitch" class="exmail-button" href="/mail?view=mailboxes">切换邮箱</Link>
        <Link class="exmail-button" href="/mail/settings">邮箱配置</Link>
      </template>
      <template #alerts>
        <p v-if="!account.enabled" class="mail-notice">邮箱未启用，无法同步或发送。</p>
        <template v-for="key in ['inbox','sent']" :key="key">
          <p v-if="sync[key]?.state === 'failed'" class="mail-notice" role="status">{{ folders[key] }}：{{ syncError(sync[key]?.error) }}</p>
          <details v-if="(sync[key]?.pending_count ?? 0) > 0" class="mail-notice">
            <summary>{{ folders[key] }} · 待处理 {{ sync[key]?.pending_count }} 封（未导入）</summary>
            <p>原邮件保留在腾讯邮箱，正常邮件继续同步。只显示最近 20 条。</p>
            <p v-for="item in sync[key]?.pending" :key="item.uid">UID {{ item.uid }} · {{ syncError(item.reason) }}</p>
          </details>
        </template>
      </template>
      <template #list-tools>
        <label class="tag-filter">标签
          <select :value="view" :disabled="busy" @change="run(() => load(($event.target as HTMLSelectElement).value))">
            <option :value="view">{{ folders[view] || tags.find(t=>t.id===view)?.name || '全部标签' }}</option>
            <option v-if="view !== 'all'" value="all">全部标签</option>
            <option v-for="t in tags.filter(t=>t.id!==view)" :key="t.id" :value="t.id">{{ t.name }} · {{ t.count }}</option>
          </select>
        </label>
        <button class="exmail-button" type="button" :disabled="!account.manage || busy" @click="open('管理标签')">管理标签</button>
        <button class="exmail-button" type="button" :disabled="busy" @click="run(() => load(view))">刷新</button>
      </template>
      <template #reader-extra>
        <div v-if="selected" class="reader-extra">
          <details v-if="canShareWithGreta && view === 'inbox' && selected.message_id" :key="'greta-'+selected.id" class="more-actions">
            <summary>共享给 Greta</summary><div>
              <button :disabled="gretaShareBusy" @click="shareWithGreta(selected.message_id, true)">仅共享正文</button>
              <button :disabled="gretaShareBusy" @click="shareWithGreta(selected.message_id, true, true)">共享正文及附件</button>
              <button :disabled="gretaShareBusy" @click="shareWithGreta(selected.message_id, false)">撤销共享</button>
            </div>
          </details>
          <small v-if="gretaShareStatus" role="status">{{ gretaShareStatus }}</small>
          <p v-if="ticketSuggestion" class="order-chip">
            建议工单（尚未关联）：
            <Link :href="ticketSuggestion.url">{{ ticketSuggestion.ticketNumber }}</Link>
            <span>{{ ticketSuggestion.subject }}</span>
          </p>
          <small v-if="ticketConfirmNotice?.mail === selected.id" role="status">{{ ticketConfirmNotice.text }}</small>
          <div v-if="orderTicketSuggestions" class="order-chip">
            <span>订单号 {{ orderTicketSuggestions.orderNumber }}：
              {{ orderTicketSuggestions.requiresChoice ? '多个候选工单，请人工核对' : '候选工单（尚未关联）' }}</span>
            <span v-for="candidate in orderTicketSuggestions.candidates" :key="candidate.url">
              <Link :href="candidate.url">{{ candidate.ticketNumber }}</Link>
              <button v-if="orderTicketSuggestions.canConfirm" type="button" :disabled="ticketConfirmBusy" @click="confirmOrderTicket(candidate.id)">确认关联</button>
            </span>
            <span v-if="orderTicketSuggestions.truncated">仅显示前 20 条，请在工单中按完整订单号查询。</span>
          </div>
          <span v-for="o in orders" :key="o.id" class="order-chip">
            <a :href="o.url">{{ o.number }}</a> {{ o.status }}
            <button type="button" aria-label="解除关联" :disabled="busy" @click="run(() => change('remove', [o.id]))">×</button>
          </span>
        </div>
      </template>
      <template #panels>
            <div
                v-if="panel"
                class="dialog open"
                role="dialog"
                aria-modal="true"
                :aria-label="panel"
                @keydown.esc="!busy && (panel = '')"
            >
                <section class="modal">
                    <header class="modalheader">
                        <h2>{{ panel }}</h2>
                        <button :disabled="busy" @click="panel = ''">关闭</button>
                    </header>
                    <div class="modalbody" :inert="busy">
                        <p role="alert">{{ error }}</p>
                        <template v-if="['标注', '管理标签'].includes(panel)">
                            <div v-for="t in tags" :key="t.id" class="actions">
                                <label :style="{ color: colors[t.color] }"
                                    ><input
                                        v-if="panel === '标注'"
                                        v-model="chosen"
                                        type="checkbox"
                                        :value="t.id"
                                    />{{ t.name }} · {{ t.count }}</label
                                >
                                <template v-if="panel === '管理标签'"
                                    ><button
                                        @click="editTag(t)"
                                    >
                                        编辑</button
                                    ><button @click="run(() => remove(t))">移除</button></template
                                >
                            </div>
                            <form class="actions" @submit.prevent="run(saveTag)">
                                <input v-model.trim="name" required maxlength="24" placeholder="标签名称" /><select
                                    v-model="color"
                                    aria-label="颜色"
                                    :style="{ color: colors[color] }"
                                >
                                    <option v-for="(hex, c) in colors" :key="c" :value="c" :style="{ color: hex }">
                                        ● {{ c }}
                                    </option></select
                                ><button>{{ edit ? '更新' : '新建' }}</button>
                            </form>
                            <div class="modalfooter">
                                <button @click="panel = ''">取消</button
                                ><button v-if="panel === '标注'" class="primary" @click="run(assign)">保存</button>
                            </div></template
                        >
                        <template v-else-if="panel === '关联订单'">
                            <div v-if="orders.length" aria-label="已关联订单">
                                <strong>已关联订单</strong>
                                <div v-for="o in orders" :key="'linked-' + o.id" class="field">
                                    <Link v-if="linkedOrderPath(o)" :href="linkedOrderPath(o)!" :aria-label="'查看订单 ' + o.number">{{ o.number }}</Link>
                                    <span v-else>{{ o.number }}</span>
                                </div>
                            </div>
                            <form
                                class="search"
                                @submit.prevent="
                                    run(async () => {
                                        results = (await link('search', { query: term })).orders
                                    })
                                "
                            >
                                <input v-model.trim="term" required placeholder="前台订单号或客户名称" /><button>
                                    搜索
                                </button>
                            </form>
                            <label v-for="o in results" :key="o.id" class="field"
                                ><input type="checkbox" v-model="picked" :value="o.id" />{{ o.number }} ·
                                {{ o.customer }} · {{ o.status }} · {{ o.date }}</label
                            ><small v-if="!results.length">暂无候选</small>
                            <div class="modalfooter">
                                <button :disabled="!picked.length" @click="run(() => change('add', picked))">
                                    保存关联 ({{ picked.length }})
                                </button>
                            </div></template
                        >
                        <div v-else-if="confirmation" class="send-confirm">
                            <h3>确认发送</h3>
                            <dl><dt>发件人</dt><dd>{{ account.address }}</dd><dt>收件人</dt><dd>{{ draft.to }}</dd>
                                <template v-if="draft.cc"><dt>抄送</dt><dd>{{ draft.cc }}</dd></template>
                                <template v-if="draft.bcc"><dt>密送</dt><dd>{{ draft.bcc }}</dd></template>
                                <dt>主题</dt><dd>{{ draft.subject }}</dd><dt>附件</dt><dd>{{ files.length + include.length }} 个</dd></dl>
                            <p>提交结果不确定时，请先查发送记录，不要重复提交。</p>
                            <div class="modalfooter"><button type="button" @click="confirmation = false">返回编辑</button>
                                <button class="primary" type="button" :disabled="uncertain || busy || !account.send" @click="run(send)">确认发送</button></div>
                        </div>
                        <form v-else @submit.prevent="confirmCompose">
                            <small>发件人 {{ account.address }}</small>
                            <label class="field"
                                >收件人<input
                                    v-model="draft.to"
                                    required
                                    placeholder="多个地址以逗号分隔" /></label
                            ><label class="field">抄送<input v-model="draft.cc" /></label
                            ><label class="field">密送<input v-model="draft.bcc" /></label>
                            <label class="field"
                                >主题<input v-model="draft.subject" required maxlength="250" /></label
                            ><label class="field">正文<textarea v-model="draft.body" /></label>
                            <div v-if="quote" class="reply-quote">
                                <details><summary aria-label="展开或收起原邮件纯文本引用">…</summary><pre>{{ quote }}</pre></details>
                                <button type="button" @click="quote = ''">移除引用</button>
                            </div>
                            <template v-if="panel === '转发'"
                                ><label v-for="a in selected?.attachments" :key="a.part"
                                    ><input v-model="include" type="checkbox" :value="a.part" />附带
                                    {{ a.name }}</label
                                ></template
                            >
                            <label class="field"
                                >附件<input
                                    type="file"
                                    multiple
                                    @change="
                                        files = Array.from(($event.target as HTMLInputElement).files || [])
                                    " /></label
                            ><small>最多 8 件，合计 5 MB</small>
                            <div class="modalfooter">
                                <button type="button" @click="panel = ''">取消</button
                                ><button class="primary" :disabled="uncertain || busy">下一步：确认发送</button>
                            </div>
                        </form>
                    </div>
                </section>
            </div>
      </template>
    </ExmailWorkspace>
  </AuthenticatedLayout>
</template>
<style scoped>
.exmail-button{border:1px solid #e1e9e4;border-radius:7px;background:white;color:#182723;padding:4px 8px;font-size:12px;text-decoration:none;white-space:nowrap}
.exmail-button:disabled,.dialog button:disabled{opacity:.55;color:#59615c;cursor:not-allowed}
.tag-filter{font-size:11px;color:#52645d;display:inline-flex;align-items:center;gap:4px}.tag-filter select{border:1px solid #e1e9e4;border-radius:6px;background:white;max-width:120px;font:inherit;padding:3px 5px}
.mail-notice{padding:7px 10px;margin:4px 0;background:#fff4de;border:1px solid #efddbb;border-radius:8px;color:#885610;font-size:12px}
.reader-extra,.actions{display:flex;gap:6px;align-items:center;flex-wrap:wrap}.reader-extra{margin-top:5px;font-size:12px}.order-chip{display:inline-flex;align-items:center;gap:4px;background:#e7f4ed;color:#164438;border-radius:8px;padding:2px 6px}.order-chip a{color:inherit;text-decoration:underline}
.more-actions{font-size:12px}.more-actions button{background:white;border:1px solid #e1e9e4;padding:3px 6px;border-radius:5px;margin:2px}
.dialog{position:fixed;inset:0;z-index:10020;display:grid;place-items:center;background:#142b2675;padding:12px}
.modal{width:min(565px,100%);max-height:92dvh;overflow:auto;background:white;border:1px solid #e1e9e4;border-radius:16px;color:#182723;box-shadow:0 20px 55px #10291d48}
.modalheader,.modalfooter{display:flex;justify-content:space-between;align-items:center;gap:8px;padding:11px 15px}.modalheader{border-bottom:1px solid #e1e9e4}.modalheader h2{font-size:19px;margin:0}
.modalbody{padding:12px 15px}.modalbody p[role=alert]:empty{display:none}.modalbody p[role=alert]{color:#903422}.modalbody label.field{display:grid;gap:3px;margin:7px 0;font-size:13px}
.modalbody input:not([type=checkbox]),.modalbody textarea,.modalbody select{border:1px solid #e1e9e4;border-radius:7px;padding:6px 8px;width:100%;min-width:0;background:#fff;color:#182723}.modalbody textarea{min-height:112px}
.modalbody .actions input:not([type=checkbox]),.modalbody .actions select{width:auto}.modalbody form.search{display:flex;gap:6px;margin-bottom:8px}.modalbody button,.modalheader button{border:1px solid #e1e9e4;border-radius:7px;background:white;padding:5px 9px;white-space:nowrap}.modalbody button.primary{color:white;background:#116354}.modalfooter{padding:8px 0 0;justify-content:flex-end}
.reply-quote{display:flex;justify-content:space-between;gap:6px;align-items:start;margin:6px 0}.reply-quote summary{cursor:pointer}.reply-quote pre{max-height:150px;overflow:auto;white-space:pre-wrap;overflow-wrap:anywhere;font:inherit;color:#52645d;padding:6px;border-left:2px solid #e1e9e4}
.send-confirm dl{display:grid;grid-template-columns:48px minmax(0,1fr);gap:3px 8px}.send-confirm dd{overflow-wrap:anywhere}.send-confirm h3{margin-top:0}
</style>
