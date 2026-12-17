<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import axios from 'axios'
import { computed, nextTick, onDeactivated, onMounted, ref, onBeforeUnmount } from 'vue'
import { appendMailQuote, makeMailQuote, mailSnippet } from './mailWorkspacePresentation'
import AuthenticatedLayout from '../../../Layouts/AuthenticatedLayout.vue'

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
    unread?: boolean
}
type Detail = Row & { text: string; attachments: { part: number; name: string }[]; message_id: string }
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
    workspaceBase?: string
    directoryUrl?: string
}>()
const base = props.workspaceBase || '/account/mailboxes/' + props.account.id + '/workspace'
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
const maximized = ref(false)
const rowsPane = ref<HTMLElement>()
const bodyPane = ref<HTMLElement>()
const maximizeButton = ref<HTMLButtonElement>()
const mobileReading = ref(false)
let rememberedListTop = 0
async function backToList() {
    mobileReading.value = false
    await nextTick()
    if (rowsPane.value) rowsPane.value.scrollTop = rememberedListTop
}
let originalOverflow: string | undefined
async function setMaximized(value: boolean) {
    if (maximized.value === value) return
    const listTop = rowsPane.value?.scrollTop ?? 0
    const bodyTop = bodyPane.value?.scrollTop ?? 0
    if (value) {
        originalOverflow = document.body.style.overflow
        document.body.style.overflow = 'hidden'
    } else {
        restoreOverflow()
    }
    maximized.value = value
    await nextTick()
    if (rowsPane.value) rowsPane.value.scrollTop = listTop
    if (bodyPane.value) bodyPane.value.scrollTop = bodyTop
    maximizeButton.value?.focus({ preventScroll: true })
}
function restoreOverflow() {
    if (originalOverflow !== undefined) document.body.style.overflow = originalOverflow
    originalOverflow = undefined
}
function onEscape(event: KeyboardEvent) {
    if (event.key === 'Escape' && maximized.value && !panel.value && !event.defaultPrevented) {
        event.preventDefault()
        void setMaximized(false)
    }
}
function listDate(value: string) {
    const date = new Date(value)
    return Number.isNaN(date.getTime()) ? value?.slice(0, 22) : date.toLocaleString(undefined, {
        month: 'numeric', day: 'numeric', hour: '2-digit', minute: '2-digit',
    })
}
const tags = ref<Tag[]>([]),
    total = ref(0),
    marks = ref<Record<string, string[]>>({})
const rows = ref<Row[]>([]),
    view = ref('inbox'),
    q = ref(''),
    selected = ref<Detail>(),
    next = ref<Cursor>(),
    history = ref<Cursor[]>([])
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
const groupedRows = computed(() => {
    let previous = ''
    const today = new Date()
    today.setHours(0, 0, 0, 0)
    const yesterday = new Date(today)
    yesterday.setDate(yesterday.getDate() - 1)
    return filtered.value.map((row) => {
        if (row.state) return { row, heading: '' }
        const date = new Date(row.date_header)
        let key = '日期未知'
        let label = key
        if (!Number.isNaN(date.getTime())) {
            date.setHours(0, 0, 0, 0)
            key = String(date.getTime())
            label = date.getTime() === today.getTime() ? '今天' : date.getTime() === yesterday.getTime()
                ? '昨天' : date.toLocaleDateString(undefined, { year: 'numeric', month: 'long', day: 'numeric', weekday: 'short' })
        }
        const heading = previous === key ? '' : label
        previous = key
        return { row, heading }
    })
})
const title = computed(
    () => folders[view.value] || tags.value.find((t) => t.id === view.value)?.name || '全部标签',
)
const labels = (id: string) => tags.value.filter((t) => marks.value[id]?.includes(t.id))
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
            mobileReading.value = false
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
    mobileReading.value = false
    rememberedListTop = 0
    if (rowsPane.value) rowsPane.value.scrollTop = 0
    selected.value = undefined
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
    const previousListTop = rowsPane.value?.scrollTop ?? 0
    rememberedListTop = previousListTop
    const detail = (await axios.get(base + '/messages/' + row.id)).data
    orders.value = []
    selected.value = { ...row, ...detail }
    mobileReading.value = true
    if (typeof detail.unread === 'boolean') row.unread = detail.unread
    await nextTick()
    if (bodyPane.value) bodyPane.value.scrollTop = 0
    if (rowsPane.value) rowsPane.value.scrollTop = previousListTop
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
    window.addEventListener('keydown', onEscape)
    timer = window.setInterval(() => {
        if (!busy.value && !panel.value && !document.hidden && props.account.enabled)
            poll().catch(() => (sync.value = {}))
    }, 15000)
})
onDeactivated(() => {
    maximized.value = false
    restoreOverflow()
})
onBeforeUnmount(() => {
    clearInterval(timer)
    window.removeEventListener('keydown', onEscape)
    restoreOverflow()
})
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
    uncertain = ref(false)
const replyQuote = ref('')
const includeQuote = ref(true)
function compose(mode: string, sample = false) {
    open(mode)
    files.value = []
    include.value = []
    uncertain.value = false
    const m = selected.value,
        reply = mode === '回复',
        forward = mode === '转发'
    replyQuote.value = reply && m ? makeMailQuote(m.from, m.date_header, m.text) : ''
    includeQuote.value = true
    const recipient = m ? (view.value === 'sent' ? m.to : m.from) : ''
    draft.value = {
        key: crypto.randomUUID(),
        to: reply ? recipient.match(/<([^<>]+)>/)?.[1] || recipient : '',
        cc: '',
        bcc: '',
        subject: m && (reply || forward) ? (reply ? 'Re: ' : 'Fwd: ') + m.subject : '',
        body: sample
            ? '您好，已收到您的来信，我们会尽快核实并回复。'
            : forward && m
              ? '\n\n---------- 转发邮件 ----------\n' + m.from + '\n' + m.subject + '\n' + m.text
              : '',
    }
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
async function send() {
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
        body: appendMailQuote(d.body, panel.value === '回复' && includeQuote.value ? replyQuote.value : ''),
        attachments,
    }
    if (!confirm('确认向 ' + [...message.to, ...message.cc, ...message.bcc].join('、') + ' 提交发送？')) return
    try {
        const result = await post('/outbox', {
            idempotency_key: d.key,
            message,
            reply_to: panel.value === '回复' ? selected.value?.id : undefined,
        })
        panel.value = ''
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
        <section class="page mvp-page mail-workspace-page" :class="{ maximized }">
            <div class="heading">
                <div>
                    <h1>邮件工作台</h1>
                    <small
                        >{{ account.address }} ·
                        {{ account.sync_days ? '最近' + account.sync_days + '天' : '全部' }}</small
                    >
                </div>
                <div class="actions">
                                <button ref="maximizeButton" type="button" :aria-pressed="maximized"
                                    :aria-label="maximized ? '退出全屏' : '邮件全屏'"
                                    @click="setMaximized(!maximized)">
                                    {{ maximized ? '⤢ 退出全屏' : '⛶ 全屏' }}
                                </button>
                    <a class="mvp-button" :href="directoryUrl || '/mail/settings'">{{ directoryUrl ? '邮箱总览' : '邮箱配置' }}</a
                    ><button :disabled="busy || !account.enabled" @click="run(() => poll(true))">同步邮件</button
                    ><button
                        class="primary"
                        :disabled="!account.send || !account.enabled || busy"
                        @click="compose('写邮件')"
                    >
                        ＋ 写邮件
                    </button>
                </div>
            </div>
            <p v-if="!account.enabled">邮箱未启用，无法同步或发送</p>
            <p v-if="!panel" role="status">{{ error || notice || (busy ? '正在加载…' : '') }}</p>
            <div class="work" :class="{ 'mobile-reading': mobileReading }" :inert="busy || !!panel">
                <aside class="sidebar">
                    <div class="account">
                        <small>当前邮箱</small><strong>{{ account.address }}</strong>
                    </div>
                    <nav class="nav">
                        <button
                            v-for="(label, key) in folders"
                            :key="key"
                            :class="{ active: view === key }"
                            @click="run(() => load(String(key)))"
                        >
                            <span>{{ label }}</span
                            ><span>{{ sync[key]?.message_count }}</span>
                        </button>
                    </nav>
                    <div class="tag-section">
                        <div class="tag-heading">
                            标签视图<button
                                v-if="account.manage"
                                class="icon-button"
                                aria-label="管理标签"
                                @click="open('管理标签')"
                            >
                                ＋
                            </button>
                        </div>
                        <nav class="nav">
                            <button :class="{ active: view === 'all' }" @click="run(() => load('all'))">
                                全部标签 <span>{{ total }}</span>
                            </button>
                            <button
                                v-for="t in tags"
                                :key="t.id"
                                :class="{ active: view === t.id }"
                                @click="run(() => load(t.id))"
                            >
                                <span class="tag-name"
                                    ><i class="tag-dot" :style="{ background: colors[t.color] }" />{{
                                        t.name
                                    }}</span
                                ><span>{{ t.count }}</span>
                            </button>
                        </nav>
                    </div>
                    <div class="scope">
                        同步状态
                        <div v-for="key in ['inbox', 'sent']" :key="key">
                            {{ folders[key] }} · {{ states[sync[key]?.state] || '暂无状态' }}
                            <div v-if="sync[key]?.state === 'failed'" role="status">
                                {{ syncError(sync[key]?.error) }}
                            </div>
                            <details v-if="(sync[key]?.pending_count ?? 0) > 0">
                                <summary>待处理 {{ sync[key]?.pending_count }} 封（未导入）</summary>
                                <p>原邮件保留在腾讯邮箱，正常邮件继续同步。这里只显示最近 20 条。</p>
                                <div v-for="item in sync[key]?.pending" :key="item.uid">
                                    UID {{ item.uid }} · {{ syncError(item.reason) }}
                                </div>
                            </details>
                            <div v-if="sync[key]?.completed">
                                {{ new Date(sync[key].completed * 1000).toLocaleString() }}
                            </div>
                        </div>
                    </div>
                </aside>
                <section class="list">
                    <div class="listtop">
                        <div class="listtitle">
                            <h2>{{ title }}</h2>
                            <div class="actions">
                                <small>本页 {{ filtered.length }} 封</small>
                            </div>
                        </div>
                        <div class="search">
                            <input v-model="q" placeholder="搜索当前页" type="search" /><button @click="q = ''">
                                清除
                            </button>
                        </div>
                    </div>
                    <div v-if="view !== 'outbox'" class="list-columns" aria-hidden="true">
                        <span>{{ view === 'sent' ? '收件人' : '发件人' }}</span>
                        <span>主题 · 摘要</span>
                        <span>时间</span>
                    </div>
                    <div ref="rowsPane" class="rows" tabindex="0" aria-label="邮件列表">
                        <template v-for="{ row: r, heading } in groupedRows" :key="r.id">
                            <h3 v-if="heading" class="date-group">{{ heading }}</h3>
                        <button
                            class="mailrow"
                            :class="{ selected: r.id === selected?.id, unread: r.unread === true, receipt: !!r.state }"
                            :aria-current="r.id === selected?.id ? 'true' : undefined"
                            :disabled="!!r.state"
                            @click="run(() => read(r))"
                        >
                            <template v-if="r.state">
                                <span>{{ states[r.state] || r.state }}</span><span class="snippet">{{ r.id }}</span>
                            </template>
                            <template v-else>
                                <span class="row-sender" :title="view === 'sent' ? r.to : r.from">
                                    <span v-if="r.unread === true" class="unread-dot" aria-label="未读"></span>
                                    {{ view === 'sent' ? r.to : r.from }}
                                </span>
                                <span class="row-content">
                                    <span class="row-subject" :title="r.subject">{{ r.subject || '（无主题）' }}</span>
                                    <span v-if="r.files" class="snippet" :title="'附件 ' + r.files" aria-label="有附件">⌕</span>
                                    <span v-if="r.snippet" class="snippet">· {{ mailSnippet(r.snippet) }}</span>
                                </span>
                                <time class="row-date" :title="r.date_header">{{ listDate(r.date_header) }}</time>
                            </template>
                        </button>
                        </template>
                        <div v-if="!busy && !filtered.length" class="empty">
                            {{ error ? '加载失败' : '暂无匹配记录' }}
                        </div>
                    </div>
                    <div class="listfoot">
                        <button :disabled="!history.length" @click="run(() => load(view, history.slice(0, -1)))">
                            上一页</button
                        ><button @click="run(() => load(view))">刷新</button
                        ><button :disabled="!next" @click="next && run(() => load(view, [...history, next!]))">
                            下一页
                        </button>
                    </div>
                </section>
                <article class="detail">
                    <template v-if="selected">
                        <div class="detailhead">
                            <div class="detail-actions" role="group" aria-label="邮件操作">
                                <button class="mobile-back" type="button" @click="backToList">返回列表</button>
                                <button :disabled="!account.send || !account.enabled || !selected.message_id" @click="compose('回复')">↶ 回复</button>
                                <button :disabled="!account.send || !account.enabled" @click="compose('转发')">↗ 转发</button>
                                <button :disabled="!account.manage" @click="open('标注')">标注</button>
                                <details class="more-actions" :key="selected.id">
                                    <summary>更多操作</summary>
                                    <div>
                                        <button @click="open('转为工单')">转为工单</button>
                                        <button :disabled="!canOrders" @click="open('关联订单')">关联订单</button>
                                        <button @click="open('AI回复')">AI回复</button>
                                    </div>
                                </details>
                            </div>
                            <div class="detail-title-line">
                                <h2>{{ selected.subject || '（无主题）' }}</h2>
                                <div class="detail-meta-compact">
                                    <span :title="selected.from">{{ selected.from }}</span>
                                    <time :title="selected.date_header">{{ listDate(selected.date_header) }}</time>
                                    <span v-for="t in labels(selected.id)" :key="t.id" class="tag-chip"
                                        :style="{ color: colors[t.color] }" :title="t.name">{{ t.name }}</span>
                                </div>
                            </div>
                        </div>
                        <div ref="bodyPane" class="detail-scroll" tabindex="0" aria-label="邮件正文">
                            <small v-if="selected.to" class="detail-recipient">收件人 {{ selected.to }}</small>
                            <div class="detailbody">{{ selected.text || '无可显示的文本正文' }}</div>
                            <div v-if="selected.attachments.length" class="attach">
                                <a v-for="a in selected.attachments" :key="a.part" class="file"
                                    :href="attachment(a.part)" :download="a.name">{{ a.name }}</a>
                            </div>
                            <div v-if="orders.length" class="attach business-items">
                                <strong>关联订单</strong>
                                <span v-for="o in orders" :key="o.id" class="order-chip">
                                    <a :href="o.url">{{ o.number }}</a>{{ o.status }}
                                    <button aria-label="解除关联" @click="run(() => change('remove', [o.id]))">×</button>
                                </span>
                            </div>
                        </div>
                    </template>
                    <div v-else class="empty">
                        {{
                            view === 'outbox'
                                ? '发送记录仅反映提交状态，SMTP 接受不代表收件人已收到'
                                : '选择邮件查看详情'
                        }}
                    </div>
                </article>
            </div>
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
                        <template v-else-if="panel === '关联订单'"
                            ><form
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
                        <template v-else-if="panel === '转为工单'"
                            ><p>Ticket OS 预留 · 不创建工单</p>
                            <label>标题<input :value="selected?.subject" /></label>
                            <div class="actions">
                                类型<select>
                                    <option>售后（示例）</option>
                                    <option>物流（示例）</option></select
                                >优先级<select>
                                    <option>普通</option>
                                    <option>紧急</option></select
                                >指派人<select>
                                    <option>待指派</option>
                                    <option>客服（示例）</option>
                                </select>
                            </div>
                            关联订单
                            <label v-for="o in orders" :key="o.id"><input type="checkbox" />{{ o.number }}</label
                            ><textarea placeholder="内部备注" /><label><input type="checkbox" />引用原会话</label
                            ><label><input type="checkbox" />引用附件</label></template
                        >
                        <template v-else-if="panel === 'AI回复'"
                            ><p>AI 预留 · 仅固定示例，不上传邮件</p>
                            <textarea placeholder="回复要求" /><button
                                :disabled="!account.send || !account.enabled || !selected?.message_id"
                                @click="compose('回复', true)"
                            >
                                演示回填回复框
                            </button></template
                        >
                        <form v-else @submit.prevent="run(send)">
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
                            <div v-if="panel === '回复' && replyQuote" class="reply-quote">
                                <details>
                                    <summary aria-label="显示或收起原邮件文字">…</summary>
                                    <pre>{{ replyQuote }}</pre>
                                </details>
                                <label><input v-model="includeQuote" type="checkbox" /> 附上原邮件文字</label>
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
                                ><button class="primary" :disabled="uncertain || busy">提交发送</button>
                            </div>
                        </form>
                    </div>
                </section>
            </div>
        </section></AuthenticatedLayout
    >
</template>
<style scoped>
.page {
    --canvas: #eef2f4;
    --surface: #fff;
    --accent: #277d78;
    --accent-dark: #174b50;
    --text: #20313b;
    --muted: #667881;
    --line: #dce4e7;
    --light: #eff7f6;
    --warn: #94601b;
}
* {
    box-sizing: border-box;
}
.page {
    margin: 0;
    background: var(--canvas);
    font:
        14px/1.5 -apple-system,
        BlinkMacSystemFont,
        'Segoe UI',
        'PingFang SC',
        'Microsoft YaHei',
        sans-serif;
    color: var(--text);
}
button,
input,
textarea,
select {
    font: inherit;
}
button {
    border: 1px solid var(--line);
    border-radius: 5px;
    background: #fff;
    color: var(--text);
    padding: 7px 12px;
    cursor: pointer;
    min-height: 34px;
}
button:hover {
    background: #f4f8f8;
    border-color: #94b6b2;
}
button.primary {
    background: var(--accent);
    border-color: var(--accent);
    color: white;
}
button.primary:hover {
    background: var(--accent-dark);
}
button:disabled {
    opacity: 0.5;
    cursor: default;
}
input,
textarea {
    width: 100%;
    border: 1px solid var(--line);
    border-radius: 5px;
    background: #fff;
    padding: 8px 10px;
    color: var(--text);
}
input:focus,
textarea:focus {
    outline: 2px solid #85bbb5;
    outline-offset: 1px;
}
small,
.muted {
    color: var(--muted);
    font-size: 12px;
}
.appbar {
    height: 48px;
    background: var(--accent-dark);
    display: flex;
    align-items: center;
    gap: 22px;
    padding: 0 20px;
    color: #fff;
}
.appbar b {
    font-size: 17px;
    letter-spacing: 0.02em;
}
.appbar span {
    font-size: 12px;
    opacity: 0.85;
}
.appbar .right {
    margin-left: auto;
}
.page {
    padding: 18px;
    max-width: 1800px;
    margin: auto;
}
.crumb {
    font-size: 12px;
    color: var(--muted);
    margin-bottom: 7px;
}
.heading {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    margin-bottom: 12px;
    flex-wrap: wrap;
}
h1 {
    font-size: 24px;
    line-height: 1.2;
    margin: 0 0 4px;
}
h2 {
    font-size: 17px;
    line-height: 1.35;
    margin: 0;
}
h3 {
    font-size: 14px;
    margin: 0;
}
p {
    margin: 0;
}
.actions {
    display: flex;
    gap: 8px;
    align-items: center;
    flex-wrap: wrap;
}
.notice {
    font-size: 12px;
    background: #fff9ed;
    color: #805923;
    border: 1px solid #ead8b8;
    border-radius: 5px;
    padding: 8px 12px;
    margin-bottom: 12px;
}
.work {
    display: grid;
    grid-template-columns: 212px minmax(290px, 1fr) minmax(330px, 1.35fr);
    border: 1px solid var(--line);
    border-radius: 7px;
    overflow: hidden;
    background: var(--surface);
    min-height: 610px;
    height: calc(100vh - 194px);
}
.sidebar {
    border-right: 1px solid var(--line);
    padding: 13px 10px;
    display: flex;
    flex-direction: column;
    gap: 13px;
}
.account {
    border: 1px solid var(--line);
    border-radius: 5px;
    padding: 10px;
    background: #f8fafb;
    overflow-wrap: anywhere;
}
.account strong {
    display: block;
    font-size: 12px;
}
.dot {
    display: inline-block;
    width: 7px;
    height: 7px;
    border-radius: 50%;
    background: #429a78;
    margin-right: 5px;
}
.nav {
    display: grid;
    gap: 3px;
}
.nav button {
    display: flex;
    justify-content: space-between;
    align-items: center;
    text-align: left;
    border-color: transparent;
    padding: 9px 10px;
    background: transparent;
}
.nav button.active {
    background: var(--light);
    color: var(--accent-dark);
    font-weight: 600;
    border-color: #cfe3e1;
}
.nav button span:last-child {
    font-size: 12px;
    color: var(--muted);
}
.scope {
    margin-top: auto;
    border-top: 1px solid var(--line);
    padding: 12px 4px;
    display: grid;
    gap: 5px;
}
.list {
    display: flex;
    flex-direction: column;
    min-width: 0;
    border-right: 1px solid var(--line);
}
.listtop {
    padding: 13px;
    border-bottom: 1px solid var(--line);
    display: grid;
    gap: 10px;
}
.listtitle {
    display: flex;
    align-items: center;
    justify-content: space-between;
}
.search {
    display: flex;
    gap: 6px;
}
.search input {
    min-width: 0;
    flex: 1;
}
.rows {
    overflow: auto;
    flex: 1;
    min-height: 0;
}
.mailrow {
    padding: 13px 14px;
    cursor: pointer;
    border-bottom: 1px solid var(--line);
    border-left: 3px solid transparent;
    outline: none;
}
.mailrow.selected {
    background: var(--light);
    border-left-color: var(--accent);
}
.mailrow:hover {
    background: #f5f9fa;
}
.rowtop,
.subjectline {
    display: flex;
    justify-content: space-between;
    gap: 7px;
    align-items: baseline;
}
.rowtop b,
.subjectline b {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    min-width: 0;
}
.rowtop small {
    flex-shrink: 0;
}
.subjectline {
    margin: 4px 0;
}
.snippet {
    font-size: 12px;
    color: var(--muted);
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.status {
    border: 1px solid var(--line);
    border-radius: 4px;
    padding: 1px 5px;
    color: var(--muted);
    font-size: 11px;
    white-space: nowrap;
}
.status.ok {
    background: #eef8f3;
    color: #23714e;
    border-color: #d1e9da;
}
.status.warn {
    background: #fff7e9;
    color: #94601b;
    border-color: #f0dfc5;
}
.listfoot {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 9px 13px;
    border-top: 1px solid var(--line);
    font-size: 12px;
    color: var(--muted);
}
.detail {
    display: flex;
    flex-direction: column;
    min-width: 0;
}
.detailhead {
    padding: 17px 18px;
    border-bottom: 1px solid var(--line);
    display: grid;
    gap: 12px;
}
.detailbody {
    padding: 20px;
    overflow: auto;
    flex: 1;
    white-space: pre-wrap;
    overflow-wrap: anywhere;
    line-height: 1.8;
}
.meta {
    display: grid;
    gap: 4px;
    color: var(--muted);
    font-size: 12px;
}
.meta strong {
    color: var(--text);
}
.attach {
    border-top: 1px solid var(--line);
    padding: 14px 18px;
}
.file {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 8px;
    padding: 9px 10px;
    border: 1px solid var(--line);
    border-radius: 5px;
    margin-top: 8px;
}
.empty {
    padding: 30px;
    text-align: center;
    color: var(--muted);
}
.dialog {
    display: none;
    position: fixed;
    inset: 0;
    background: #1a303e45;
    align-items: center;
    justify-content: center;
    padding: 20px;
    z-index: 10;
}
.dialog.open {
    display: flex;
}
.modal {
    width: 680px;
    max-width: 100%;
    background: white;
    border-radius: 8px;
    border: 1px solid var(--line);
    box-shadow: 0 20px 70px #16344235;
    display: grid;
    gap: 0;
    max-height: 92vh;
    overflow: auto;
}
.modalheader {
    padding: 14px 18px;
    border-bottom: 1px solid var(--line);
    display: flex;
    justify-content: space-between;
    align-items: center;
}
.modalbody {
    padding: 18px;
    display: grid;
    gap: 12px;
}
.field {
    display: grid;
    grid-template-columns: 64px 1fr;
    gap: 9px;
    align-items: center;
}
.field textarea {
    min-height: 200px;
    resize: vertical;
}
.modalfooter {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: 12px 18px;
    border-top: 1px solid var(--line);
}
.feedback {
    min-height: 20px;
    font-size: 12px;
    color: var(--accent-dark);
}
.footer {
    font-size: 12px;
    color: var(--muted);
    margin-top: 8px;
}
.badge-preview {
    color: #d8ece8;
    font-size: 12px;
    border: 1px solid #6d9697;
    padding: 3px 7px;
    border-radius: 4px;
}
@media (max-width: 1050px) {
    .work {
        grid-template-columns: 172px minmax(250px, 1fr) minmax(300px, 1.2fr);
    }
    .page {
        padding: 12px;
    }
}
@media (max-width: 800px) {
    .work {
        height: auto;
        grid-template-columns: 1fr;
        min-height: 0;
    }
    .sidebar {
        border-right: 0;
        border-bottom: 1px solid var(--line);
        padding: 10px;
    }
    .nav {
        display: flex;
        flex-wrap: wrap;
    }
    .nav button {
        gap: 8px;
    }
    .scope {
        display: none;
    }
    .list {
        border-right: 0;
        border-bottom: 1px solid var(--line);
        min-height: 280px;
    }
    .rows {
        max-height: 330px;
    }
    .detail {
        min-height: 340px;
    }
    .appbar {
        gap: 10px;
        padding: 0 12px;
    }
    .appbar .right {
        display: none;
    }
    .detailbody {
        padding: 14px;
    }
    .heading h1 {
        font-size: 21px;
    }
}

.sidebar {
    overflow: auto;
    gap: 12px;
}
.tag-section {
    border-top: 1px solid var(--line);
    padding-top: 12px;
    min-height: 0;
}
.tag-heading {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 0 6px 6px;
}
.icon-button {
    min-height: 27px;
    padding: 1px 9px;
    font-size: 17px;
    line-height: 1;
}
.tag-name {
    display: flex;
    align-items: center;
    gap: 8px;
    min-width: 0;
}
.nav button .tag-name > span {
    font-size: 14px;
    color: inherit;
}
.tag-name span {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}
.tag-dot {
    display: inline-block;
    width: 9px;
    height: 9px;
    flex-shrink: 0;
    border-radius: 3px;
    background: var(--tag, #667881);
}
.tag-chip {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    border: 1px solid var(--line);
    background: #fff;
    border-radius: 4px;
    padding: 1px 6px;
    font-size: 11px;
    color: var(--text);
    max-width: 100%;
    overflow-wrap: anywhere;
}
.rowtags {
    display: flex;
    gap: 4px;
    flex-wrap: wrap;
    margin-top: 6px;
}
.detailhead {
    gap: 9px;
}
.detail-actions {
    display: flex;
    align-items: center;
    gap: 6px;
    flex-wrap: wrap;
}
.detail-actions button {
    padding: 6px 9px;
    min-height: 34px;
    font-size: 13px;
    white-space: nowrap;
}
.detail-actions .group-divider {
    height: 20px;
    width: 1px;
    background: var(--line);
    margin: 0 2px;
}
.detail-actions .planned {
    color: var(--muted);
}
.business {
    border-top: 1px solid var(--line);
    padding-top: 9px;
    display: grid;
    grid-template-columns: 58px 1fr;
    gap: 7px 8px;
    align-items: start;
    font-size: 12px;
}
.business > strong {
    font-size: 12px;
    color: var(--muted);
    font-weight: 500;
}
.business-items {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 5px;
}
.order-chip {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    padding: 2px 6px;
    border: 1px solid #cfe3e1;
    background: var(--light);
    border-radius: 4px;
    font-size: 12px;
}
.order-chip button {
    min-height: 20px;
    padding: 0 3px;
    border: 0;
    background: transparent;
    color: var(--accent-dark);
}
.order-chip .order-open {
    text-decoration: underline;
    text-underline-offset: 2px;
}
.order-chip .remove {
    color: var(--muted);
    text-decoration: none;
}
.tagcheck {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 8px 0;
    border-bottom: 1px solid var(--line);
}
.tagcheck input[type='checkbox'] {
    width: 16px;
    height: 16px;
    accent-color: var(--accent);
    margin: 0;
}
.tagcheck .tag-name {
    flex: 1;
}
.tagcheck input[type='color'] {
    width: 33px;
    padding: 2px;
    height: 28px;
}
.tagcheck .tag-edit {
    flex: 1;
    min-width: 0;
    padding: 5px 8px;
}
.tag-editor {
    display: grid;
    grid-template-columns: minmax(0, 1fr) 44px auto;
    gap: 8px;
    align-items: center;
}
.tag-editor input[type='color'] {
    height: 34px;
    padding: 3px;
}
.tag-picker {
    max-height: 300px;
    overflow: auto;
}
.compact-modal {
    width: 500px;
}
.association-modal {
    width: 620px;
}
.order-option {
    display: grid;
    grid-template-columns: 18px 1fr auto;
    gap: 9px;
    align-items: center;
    width: 100%;
    padding: 11px 8px;
    border-bottom: 1px solid var(--line);
    cursor: pointer;
}
.order-option input {
    width: 16px;
    height: 16px;
    accent-color: var(--accent);
}
.order-option b {
    display: block;
}
.order-option small {
    display: block;
}
.order-options {
    max-height: 260px;
    overflow: auto;
}
.form-grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 10px;
}
.form-grid label,
.stack-field {
    display: grid;
    gap: 4px;
}
.form-grid select,
.stack-field select {
    border: 1px solid var(--line);
    padding: 8px;
    border-radius: 5px;
    color: var(--text);
    background: white;
    width: 100%;
}
.stack-field textarea {
    min-height: 85px;
}
.checkline {
    display: flex;
    align-items: center;
    gap: 8px;
    font-size: 13px;
}
.checkline input {
    width: 16px;
    accent-color: var(--accent);
}
.reserve-note {
    background: #f5f8f9;
    border: 1px solid var(--line);
    border-radius: 5px;
    padding: 10px 12px;
    font-size: 12px;
    color: var(--muted);
}
.toast {
    position: fixed;
    right: 20px;
    bottom: 20px;
    max-width: min(390px, calc(100vw - 40px));
    background: white;
    border: 1px solid #b8d7d2;
    border-left: 4px solid var(--accent);
    box-shadow: 0 6px 24px #16344220;
    padding: 12px 16px;
    border-radius: 5px;
    z-index: 30;
    display: none;
}
.toast.show {
    display: block;
}
.spec-link {
    border: 0;
    background: transparent;
    color: var(--muted);
    font-size: 12px;
    padding: 4px 0;
    text-decoration: underline;
    text-underline-offset: 3px;
    min-height: 22px;
}
.modalbody .notice {
    margin: 0;
}
.field textarea {
    min-height: 155px;
}
.work {
    height: calc(100vh - 207px);
}
@media (max-width: 1050px) {
    .detail-actions .group-divider {
        display: none;
    }
    .detail-actions button {
        font-size: 12px;
        padding: 5px 7px;
    }
}
@media (max-width: 800px) {
    .tag-heading {
        padding: 0 0 6px;
    }
    .tag-section {
        padding: 8px 0 0;
    }
    .sidebar {
        overflow: visible;
    }
    .work {
        height: auto;
    }
    .business {
        grid-template-columns: 52px 1fr;
    }
    .form-grid {
        grid-template-columns: 1fr;
    }
    .detailhead {
        padding: 12px;
    }
    .dialog {
        padding: 10px;
    }
    .modalbody {
        padding: 12px;
    }
    .modalfooter {
        gap: 8px;
        flex-wrap: wrap;
    }
    .tag-editor {
        grid-template-columns: minmax(0, 1fr) 40px auto;
    }
    .tagcheck .tag-edit {
        width: 100px;
    }
}

input[type='checkbox'] {
    width: auto;
    margin: 6px;
}
.page,
.work,
.work > * {
    min-width: 0;
    overflow-wrap: anywhere;
}
.sidebar,
.detail {
    overflow: auto;
}
.detailbody {
    white-space: pre-wrap;
    flex: none;
}
.modalbody {
    display: grid;
    gap: 10px;
    min-width: 0;
}
.actions,
.detail-actions {
    flex-wrap: wrap;
}
.actions input:not([type='checkbox']) {
    flex: 1;
    min-width: 100px;
}
@media (max-width: 900px) {
    .work {
        grid-template-columns: minmax(0, 1fr);
        height: auto;
    }
    .heading {
        flex-wrap: wrap;
    }
    .rows {
        max-height: 360px;
    }
    .scope {
        display: block;
    }
    .detail {
        max-height: none;
    }
}
.mailrow {
    display: block;
    width: 100%;
    text-align: left;
}
.rows {
    display: block;
}
.sidebar .nav {
    display: flex;
    flex-direction: column;
}

/* A compact Exmail reading surface; keep the page itself still. */
.page { max-width: none; height: calc(100dvh - 146px); min-height: 0; display: flex; flex-direction: column; overflow: hidden }
:global(.shell-content:has(.mail-workspace-page)) { min-height: 0; overflow: hidden }
.page.maximized { position: fixed; inset: 0; width: 100vw; height: 100dvh; z-index: 10000; padding: 10px }
.page > p, .heading { flex-shrink: 0 }
.work { min-height: 0; height: auto; flex: 1; grid-template-columns: minmax(145px, 175px) minmax(215px, 1fr) minmax(255px, 1.25fr) }
.list, .detail, .sidebar { min-height: 0 }
.sidebar { overflow: auto; overscroll-behavior: contain }
.detail { overflow: hidden }
.listtop, .list-columns, .listfoot, .detailhead { flex: 0 0 auto }
.listtop { padding: 6px 9px; gap: 6px }
.list-columns, .mailrow { display: grid; grid-template-columns: minmax(57px, .75fr) minmax(0, 2fr) minmax(46px, auto); align-items: center; gap: 6px }
.list-columns { padding: 4px 7px; color: var(--muted); background: #edf2f4; font-size: 11px }
.list-columns > :last-child { text-align: right }
.date-group { margin: 0; border-bottom: 1px solid var(--line); background: #f3f7f7; color: var(--accent-dark); padding: 5px 7px; font-size: 11px }
.mailrow { padding: 3px 6px; min-height: 33px; font-size: 12px; border-radius: 0; border: 0; border-bottom: 1px solid var(--line); border-left: 2px solid transparent }
.mailrow:focus-visible { outline: 2px solid var(--accent); outline-offset: -2px }
.mailrow.receipt { opacity: 1; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr) }
.row-content { display: flex; gap: 4px; white-space: nowrap; min-width: 0 }
.row-subject, .row-sender, .row-date, .row-content .snippet { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; min-width: 0 }
.row-subject { font-weight: 450; flex: 0 1 auto; max-width: 75% }
.mailrow.unread .row-subject, .mailrow.unread .row-sender { font-weight: 750 }
.row-date { text-align: right; font-size: 10px; color: var(--muted) }
.unread-dot { display: inline-block; vertical-align: 1px; width: 5px; height: 5px; border-radius: 50%; background: var(--accent) }
.rows, .detail-scroll { min-height: 0; flex: 1; overflow: auto; overscroll-behavior: contain; scrollbar-gutter: stable }
.detailhead { padding: 6px 9px }
.detail-actions { gap: 4px }
.detail-actions button, .more-actions summary { font-size: 11px; min-height: 26px; padding: 3px 7px }
.more-actions { position: relative }
.more-actions summary { cursor: pointer; border: 1px solid var(--line); border-radius: 4px; display: inline-flex; align-items: center }
.more-actions[open] > div { position: absolute; top: 100%; right: 0; z-index: 2; background: #fff; border: 1px solid var(--line); display: grid; min-width: max-content; gap: 3px; padding: 4px }
.detail-title-line, .detail-meta-compact { display: flex; gap: 6px; align-items: center; min-width: 0 }
.detail-title-line h2 { flex: 1 }
.detail-meta-compact { justify-content: flex-end; white-space: nowrap; max-width: 56%; font-size: 11px; color: var(--muted); overflow: auto }
.detail-meta-compact > span:first-child { overflow: hidden; text-overflow: ellipsis; flex: 1 1 auto }
.detail-meta-compact > time, .detail-meta-compact > .tag-chip { flex-shrink: 0 }
.detail-recipient { display: block; padding: 8px 14px 0 }
.detailbody { overflow: visible; padding: 10px 14px }
.reply-quote summary { background: var(--light); border-radius: 8px; display: inline-block; padding: 0 9px; cursor: pointer; font-size: 18px; line-height: 1.2 }
.reply-quote pre { border-left: 2px solid var(--line); padding-left: 10px; max-height: 190px; overflow: auto; font: inherit; white-space: pre-wrap }
.mobile-back { display: none }
.page.maximized .dialog { z-index: 10001 }
@media (max-width: 950px) {
    .page { height: calc(100dvh - 145px); padding: 8px }
    .work { grid-template-columns: minmax(0, 1fr); grid-template-rows: auto minmax(0, 1fr) }
    .sidebar { max-height: 112px; border-bottom: 1px solid var(--line) }
    .work:not(.mobile-reading) .detail, .work.mobile-reading .list { display: none }
    .rows { max-height: none }
    .detail-actions .mobile-back { display: inline-block }
}
</style>
