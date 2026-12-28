<script setup lang="ts">
import MailHtmlBody from "./MailHtmlBody.vue"
import { computed, nextTick, onBeforeUnmount, onMounted, onUpdated, ref, watch } from 'vue'
import { exmailGroups, exmailLabelStyle, exmailTime, safeExmailAttachment, type ExmailAction, type ExmailActionKind, type ExmailRow, type ExmailWorkspaceProps } from './exmailWorkspaceTypes'

const props = withDefaults(defineProps<ExmailWorkspaceProps>(), {
    search: '',
    searchPlaceholder: '搜索主题、发件人…',
    filter: '',
    loading: false,
    busy: false,
    showCompose: true,
    showReaderToolbar: true,
    emptyText: '没有符合条件的邮件。',
    bodyUnavailableText: '此入口未提供正文，请到企业邮箱查看。',
})
const emit = defineEmits<{
    folder: [id: string]
    search: [term: string]
    submitSearch: []
    filter: [id: string]
    open: [id: string]
    close: []
    page: [direction: 'previous' | 'next']
    sort: [direction: 'asc' | 'desc']
    action: [action: ExmailAction]
}>()

const mode = ref<'list' | 'split'>('list')
const full = ref(false)
const mobileDetail = ref(false)
const chosen = ref<string[]>([])
const quoteOpen = ref(false)
const listScroll = ref<HTMLElement | null>(null)
const readerScroll = ref<HTMLElement | null>(null)
const searchInput = ref<HTMLInputElement | null>(null)
const fullscreenButton = ref<HTMLButtonElement | null>(null)
const menus = ref<HTMLDetailsElement | null>(null)
const workspace = ref<HTMLElement | null>(null)
const box = ref<HTMLElement | null>(null)
watch(()=>props.inlinePanel,async enabled=>{
    if(!enabled)return
    await nextTick()
    readerScroll.value?.querySelector('.gmail-compose-inline,.greta-inline')?.scrollIntoView?.({block:'nearest'})
})
const groups = computed(() => exmailGroups(props.rows))
const readable = computed(() => Boolean(props.activeId || props.message || props.loadingMessage))
const selectionEnabled = computed(() => props.canSelect ?? Boolean(props.capabilities?.bulkRead || props.capabilities?.bulkUnread))
const visibleIds = computed(() => props.rows.map(row => row.id))
const allChosen = computed(() => visibleIds.value.length > 0 && visibleIds.value.every(id => chosen.value.includes(id)))
const partlyChosen = computed(() => chosen.value.length > 0 && !allChosen.value)
const inbox = computed(() => props.folder === 'inbox')
const folderLabel = computed(() => props.folder === 'unread' ? '未读' : (props.folders.find(f => f.id === props.folder)?.label ?? ''))
const active = computed(() => props.activeId ?? props.message?.id)
const reader = computed(() => props.message && (!active.value || props.message.id === active.value) ? props.message : null)
const outbox = computed(() => reader.value?.direction === 'outbox' || props.folder === 'outbox')
const knownRead = computed(() => typeof reader.value?.unread === 'boolean')
const available = (kind: ExmailActionKind) => kind !== 'ai' && Boolean(props.capabilities?.[kind])
const actionTitle = (kind: ExmailActionKind) => kind === 'ai' ? 'AI 回复尚未启用'
    : !available(kind) ? props.unavailable?.[kind] ?? '此邮箱暂不支持此操作' : undefined
const perform = (kind: ExmailActionKind, fields: Omit<ExmailAction,'kind'> = {}) => {
    if (available(kind) && !props.busy) emit('action', { kind, ...fields })
}
function messageAction(kind: ExmailActionKind) {
    if (reader.value) perform(kind, { messageId: reader.value.id })
    if (menus.value) menus.value.open = false
}
function pick(id: string, next: boolean) {
    chosen.value = next ? [...new Set([...chosen.value, id])] : chosen.value.filter(value => value !== id)
}
function toggleAll(next: boolean) { chosen.value = next ? [...visibleIds.value] : [] }
function openRow(row: ExmailRow) {
    if(props.inlinePanel)return
    mode.value = 'split'
    mobileDetail.value = true
    emit('open', row.id)
}
function back() {
    if(props.inlinePanel)return
    mobileDetail.value = false
    mode.value = 'list'
    emit('close')
    void nextTick(() => listScroll.value?.focus({ preventScroll: true }))
}
function switchLayout() {
    if (mode.value === 'split') back()
    else mode.value = 'split'
}
function fitToViewport() {
    if (!box.value || full.value) return
    const top = Math.max(0, box.value.getBoundingClientRect().top)
    const availableHeight = Math.max(260, Math.floor(window.innerHeight - top - 12))
    box.value.style.setProperty('--ex-box-height', availableHeight + 'px')
}
function toggleFull() {
    full.value = !full.value
    void nextTick(() => { fullscreenButton.value?.focus({ preventScroll: true }); fitToViewport() })
}

let originalBodyOverflow = ''
let ownsBodyOverflow = false
function unlockBody() {
    if (ownsBodyOverflow && document.body.style.overflow === 'hidden') document.body.style.overflow = originalBodyOverflow
    ownsBodyOverflow = false
}
watch(full, value => {
    if (value) {
        originalBodyOverflow = document.body.style.overflow
        document.body.style.overflow = 'hidden'
        ownsBodyOverflow = true
    } else unlockBody()
})
watch([() => props.folder, () => props.address], () => {
    chosen.value = []
    mobileDetail.value = false
    mode.value = 'list'
    if (listScroll.value) listScroll.value.scrollTop = 0
})
watch([() => props.search, () => props.filter, () => props.pageText, () => props.sortDirection], () => {
    chosen.value = []
    if (listScroll.value) listScroll.value.scrollTop = 0
})
watch(visibleIds, ids => { chosen.value = chosen.value.filter(id => ids.includes(id)) })
watch(active, value => {
    // Explicit external navigation opens the same reader as a list-row click.
    if (value) { mode.value = 'split'; mobileDetail.value = true }
    quoteOpen.value = false
    if (readerScroll.value) readerScroll.value.scrollTop = 0
    if (menus.value) menus.value.open = false
})
function handleKey(event: KeyboardEvent) {
    if (event.key === 'Escape' && full.value && !document.querySelector('dialog[open], [aria-modal="true"]')) {
        event.preventDefault()
        toggleFull()
    }
    if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 'k' && workspace.value?.contains(document.activeElement)) {
        event.preventDefault()
        searchInput.value?.focus()
    }
}
onMounted(() => {
    document.addEventListener('keydown', handleKey)
    window.addEventListener('resize', fitToViewport)
    fitToViewport()
})
onUpdated(fitToViewport)
onBeforeUnmount(() => {
    document.removeEventListener('keydown', handleKey)
    window.removeEventListener('resize', fitToViewport)
    unlockBody()
})
</script>

<template>
    <div ref="workspace" class="exmail-workspace">
        <header class="exmail-hero">
            <div class="exmail-heading">
                <small>EXMAIL / WORKSPACE</small>
                <h1>{{ title }}</h1>
                <p v-if="address || subtitle">{{ [address, subtitle].filter(Boolean).join(' · ') }}</p>
            </div>
            <div class="exmail-actions">
                <slot name="header-actions" />
                <button v-if="showCompose" type="button" class="exmail-button" :disabled="busy || !available('sync')" :title="actionTitle('sync')" @click="perform('sync')">↻ 同步邮件</button>
                <button v-if="showCompose" type="button" class="exmail-button primary" :disabled="busy || !available('compose')" :title="actionTitle('compose')" @click="perform('compose')">＋ 写邮件</button>
            </div>
        </header>
        <slot name="alerts" />
        <section ref="box" class="exmail-box" :class="{ 'exmail-full': full, 'exmail-evidence-icons': statusIcons }" aria-label="邮件工作台">
            <div class="exmail-bar">
                <div class="exmail-tabs" role="group" aria-label="文件夹">
                    <button v-for="option in folders" :key="option.id" type="button" class="exmail-tab" :aria-pressed="!folderLinkSelected && folder === option.id"
                        :disabled="option.disabled" @click="emit('folder', option.id)">{{ option.label }} <small v-if="option.count != null">{{ option.count }}</small></button>
                    <slot name="folder-links" />
                </div>
                <div class="exmail-filters">
                    <input ref="searchInput" type="search" aria-label="搜索邮件" :placeholder="searchPlaceholder" :value="search" :disabled="submitSearch && busy" maxlength="200"
                        @input="emit('search', ($event.target as HTMLInputElement).value)" @keydown.enter.prevent="submitSearch && emit('submitSearch')">
                    <button v-if="submitSearch" type="button" class="exmail-button" :disabled="busy" @click="emit('submitSearch')">搜索</button>
                    <button v-if="search" type="button" class="exmail-button" :disabled="submitSearch && busy" @click="emit('search', ''); if (submitSearch) emit('submitSearch'); searchInput?.focus()">清除</button>
                    <select v-if="filters?.length" :value="filter" aria-label="筛选邮件" @change="emit('filter', ($event.target as HTMLSelectElement).value)">
                        <option v-if="!filters.some(option => option.id === '')" value="">全部</option>
                        <option v-for="option in filters" :key="option.id" :value="option.id" :disabled="option.disabled">{{ option.label }}</option>
                    </select>
                </div>
            </div>
            <div class="exmail-tools">
                <div class="exmail-actions">
                    <template v-if="chosen.length">
                        <strong aria-live="polite">已选 {{ chosen.length }} 封</strong>
                        <button type="button" class="exmail-button" :disabled="busy || !available('bulkRead')" :title="actionTitle('bulkRead')" @click="perform('bulkRead', { ids: chosen })">标为已读</button>
                        <button type="button" class="exmail-button" :disabled="busy || !available('bulkUnread')" :title="actionTitle('bulkUnread')" @click="perform('bulkUnread', { ids: chosen })">标为未读</button>
                        <button type="button" class="exmail-button" @click="toggleAll(false)">取消选择</button>
                    </template>
                    <template v-else>
                        <span>{{ folderLabel }} · {{ totalCount == null ? '本页 ' + rows.length : '共 ' + totalCount }} 封<template v-if="inbox && unreadCount != null"> · 未读 {{ unreadCount }} 封</template></span>
                        <button v-if="inbox" type="button" class="exmail-button" :disabled="busy || !rows.length || !available('pageRead')" :title="actionTitle('pageRead')"
                            @click="perform('pageRead', { ids: visibleIds })">本页标为已读</button>
                    </template>
                    <slot name="list-tools" :chosen="chosen" />
                </div>
                <div class="exmail-actions">
                    <span v-if="statusText" class="exmail-status" aria-live="polite">{{ statusText }}</span>
                    <button ref="fullscreenButton" type="button" class="exmail-button" :aria-pressed="full" :aria-label="full ? '退出全屏' : '邮件全屏'" @click="toggleFull">
                        {{ full ? '⤢ 退出全屏' : '⛶ 全屏' }}
                    </button>
                    <button type="button" class="exmail-button" :aria-pressed="mode === 'split'" @click="switchLayout">{{ mode === 'split' ? '列表视图' : '分栏视图' }}</button>
                </div>
            </div>
            <div v-if="statusIcons" class="exmail-evidence-legend" aria-label="状态图例">
              <span>✉ 未读</span><span>▱ 已读</span><span>📎 附件</span><span class="exmail-replied">↩ 已回复</span><span class="exmail-forwarded">↪ 已转发</span><span class="exmail-pending">◷ 待确认</span><span class="exmail-failed">! 失败</span><span>★ 星标</span><span class="exmail-ticket">▣ 工单</span><span class="exmail-unknown">? 回执未知</span>
            </div>
            <p v-if="error || notice" class="exmail-feedback" :class="{ warning: error }" :role="error ? 'alert' : 'status'">{{ error || notice }}</p>

            <div class="exmail-panes" :class="{ split: mode === 'split', 'mobile-detail': mobileDetail && readable }">
                <section class="exmail-list" aria-label="邮件列表">
                    <div class="exmail-row exmail-columns">
                        <input type="checkbox" aria-label="选择本页邮件" :checked="allChosen" :indeterminate="partlyChosen" :disabled="!selectionEnabled || !rows.length"
                            @change="toggleAll(($event.target as HTMLInputElement).checked)">
                        <span aria-hidden="true">状态</span>
                        <span>{{ folder === 'all_mail' ? '发件人 / 收件人' : (inbox || folder === 'unread') ? '发件人' : '收件人' }}</span>
                        <span>主题 · 正文第一行</span>
                        <button v-if="sortDirection" type="button" class="exmail-sort" :aria-label="sortDirection === 'desc' ? '按时间升序' : '按时间降序'"
                            @click="emit('sort', sortDirection === 'desc' ? 'asc' : 'desc')">时间 {{ sortDirection === 'desc' ? '↓' : '↑' }}</button>
                        <span v-else class="exmail-time">时间</span>
                    </div>
                    <div ref="listScroll" class="exmail-scroll" tabindex="0" aria-label="可滚动的邮件列表" :aria-busy="loading">
                        <p v-if="loading" class="exmail-empty" role="status">{{ loadingText || '正在读取邮件…' }}</p>
                        <p v-else-if="!rows.length" class="exmail-empty">{{ emptyText }}</p>
                        <template v-else>
                            <section v-for="(group, index) in groups" :key="group.label + ':' + index" :aria-label="group.label">
                                <div class="exmail-day">{{ group.label }} <span>（{{ group.rows.length }} 封）</span></div>
                                <div v-for="row in group.rows" :key="row.id" class="exmail-row exmail-message-row"
                                    :class="{ unread: row.unread === true, read: row.unread === false, selected: row.id === active }">
                                    <input type="checkbox" :aria-label="'选择 ' + row.subject" :checked="chosen.includes(row.id)" :disabled="!selectionEnabled"
                                        @change="pick(row.id, ($event.target as HTMLInputElement).checked)">
                                    <span class="exmail-icons">
                                        <span :title="row.unread === true ? '未读' : row.unread === false ? '已读' : '未提供读取状态'"
                                            :aria-label="row.unread === true ? '未读' : row.unread === false ? '已读' : '读取状态未知'" role="img">
                                            {{ row.unread === true ? '✉' : row.unread === false ? '▱' : '·' }}
                                        </span>
                                        <button v-if="available('star')" type="button" class="exmail-star" :disabled="busy || row.starred == null"
                                            :aria-label="row.starred ? '取消星标' : '加星标'" :aria-pressed="row.starred ?? undefined"
                                            @click="perform('star', { messageId: row.id, value: !row.starred })">{{ row.starred ? '★' : row.starred === false ? '☆' : '·' }}</button>
                                        <span v-else-if="row.starred === true" aria-label="星标" title="星标">★</span>
                                        <span v-if="row.hasAttachments === true" aria-label="有附件" title="有附件">📎</span>
                                        <span v-if="row.replyAcceptedAt" class="exmail-replied" role="img" aria-label="已回复" title="已回复 · SMTP 已接受">↩</span>
                                        <span v-if="row.forwardAcceptedAt" class="exmail-forwarded" role="img" aria-label="已转发" title="已转发 · SMTP 已接受">↪</span>
                                        <span v-if="row.sendPending" class="exmail-pending" role="img" aria-label="发送待确认" title="发送待确认">◷</span>
                                        <span v-if="row.sendFailed" class="exmail-failed" role="img" aria-label="发送失败" title="发送失败">!</span>
                                        <span v-if="row.ticketLinked" class="exmail-ticket" role="img" aria-label="已关联工单" title="已关联工单">▣</span>
                                        <span v-if="row.replyUnknown" class="exmail-unknown" role="img" aria-label="回复状态未知" title="无可信原邮件发送回执；不能推断已回复">?</span>
                                    </span>
                                    <span class="exmail-person" :title="row.person || row.address || undefined">{{ row.person || row.address || '—' }}</span>
                                    <button type="button" class="exmail-mailtap" :aria-current="row.id === active ? 'true' : undefined" @click="openRow(row)">
                                        <span class="exmail-subject" :title="row.subject">{{ row.subject || '（无主题）' }}</span>
                                        <span v-if="row.snippet || row.status" class="exmail-snippet">· {{ row.snippet || row.status }}</span>
                                        <span v-for="(label, index) in row.labels" :key="index" class="exmail-label exmail-row-label" :class="label.tone"
                                            :style="exmailLabelStyle(label)" :title="label.text">{{ label.text }}</span>
                                    </button>
                                    <time class="exmail-time" :datetime="row.datetime || undefined" :title="row.timeTitle || row.datetime || undefined">{{ exmailTime(row) }}</time>
                                </div>
                            </section>
                        </template>
                    </div>
                    <div v-if="canPrevious || canNext || pageText" class="exmail-pages">
                        <button type="button" class="exmail-button" :disabled="loading || !canPrevious" @click="emit('page', 'previous')">上一页</button>
                        <span v-if="pageText">{{ pageText }}</span>
                        <button type="button" class="exmail-button" :disabled="loading || !canNext" @click="emit('page', 'next')">下一页</button>
                    </div>
                </section>
                <aside v-if="mode === 'split'" class="exmail-reader" aria-label="邮件阅读区">
                    <div class="exmail-reader-bar">
                        <strong>邮件正文</strong>
                        <div class="exmail-actions">
                            <template v-if="reader && !outbox && showReaderToolbar">
                                <button type="button" class="exmail-button" :disabled="busy || !available('ticket')" :title="actionTitle('ticket')" @click="messageAction('ticket')">{{ticketActionLabel || '转工单'}}</button>
                                <button type="button" class="exmail-button" :disabled="busy || !available('order')" :title="actionTitle('order')" @click="messageAction('order')">{{orderActionLabel || '连订单'}}</button>
                                <button type="button" class="exmail-button" :disabled="busy || !available('reply')" :title="actionTitle('reply')" @click="messageAction('reply')">回复</button>
                                <button type="button" class="exmail-button" :disabled="busy || !available('forward')" :title="actionTitle('forward')" @click="messageAction('forward')">转发</button>
                                <button type="button" class="exmail-button" :disabled="busy || !available('tag')" :title="actionTitle('tag')" @click="messageAction('tag')">标注</button>
                                <details ref="menus" class="exmail-more">
                                    <summary class="exmail-button">更多</summary>
                                    <div class="exmail-menu" aria-label="邮件更多操作">
                                        <button v-if="reader.direction === 'inbox'" type="button" class="exmail-button" :disabled="busy || !knownRead || !available(reader.unread ? 'read' : 'unread')"
                                            :title="knownRead ? actionTitle(reader.unread ? 'read' : 'unread') : '读取状态未知'"
                                            @click="messageAction(reader.unread ? 'read' : 'unread')">{{ !knownRead ? '已读状态' : reader.unread ? '标为已读' : '标为未读' }}</button>
                                        <button type="button" class="exmail-button" disabled title="AI 回复尚未启用">AI 回复</button>
                                    </div>
                                </details>
                            </template>
                            <button type="button" class="exmail-button" @click="back">返回列表</button>
                        </div>
                    </div>
                    <div ref="readerScroll" class="exmail-readscroll" tabindex="0" aria-label="可滚动的邮件正文" :aria-busy="loadingMessage">
                        <p v-if="!reader && loadingMessage" class="exmail-empty" role="status">正在读取邮件…</p>
                        <p v-else-if="!reader" class="exmail-empty">请选择一封邮件。</p>
                        <article v-else>
                            <header class="exmail-readtitle">
                                <h2>{{ reader.subject || '（无主题）' }}</h2>
                                <div class="exmail-meta" aria-label="邮件联系人、时间和标签">
                                    <span v-if="reader.person || reader.address" class="exmail-readperson" :title="[reader.person, reader.address].filter(Boolean).join(' · ')">
                                        {{ reader.direction === 'sent' ? '收件人：' : '' }}{{ reader.person || reader.address }}
                                    </span>
                                    <time v-if="reader.time || reader.datetime" :datetime="reader.datetime || undefined" :title="reader.timeTitle || reader.datetime || undefined">{{ exmailTime(reader) }}</time>
                                    <span v-for="(label, index) in reader.labels" :key="index" class="exmail-label" :class="label.tone" :style="exmailLabelStyle(label)">{{ label.text }}</span>
                                    <span v-if="reader.replyAcceptedAt" class="exmail-label exmail-replied" :title="new Date(reader.replyAcceptedAt*1000).toLocaleString('zh-CN',{timeZone:'Asia/Shanghai'})">↩ 已回复 · SMTP 接受</span>
                                    <span v-if="reader.forwardAcceptedAt" class="exmail-label exmail-forwarded">↪ 已转发 · SMTP 接受</span>
                                    <span v-if="reader.sendPending" class="exmail-label exmail-pending">◷ 待确认</span>
                                    <span v-if="reader.sendFailed" class="exmail-label exmail-failed">! 发送失败</span>
                                    <span v-if="reader.ticketLinked" class="exmail-label exmail-ticket">▣ 已关联工单</span>
                                    <span v-if="reader.replyUnknown" class="exmail-label exmail-unknown">? 回执未知</span>
                                    <span v-if="reader.status" class="exmail-label">{{ reader.status }}</span>
                                </div>
                            </header>
                            <slot name="reader-context-tabs" :message="reader" />
                            <p v-if="loadingMessage" class="exmail-muted" role="status">{{ reader.body == null && !reader.bodyHtml ? '正在读取邮件…' : '正在确认最新内容…' }}</p>
                            <p v-if="outbox" class="exmail-muted">SMTP 接受不代表对方收到；结果待核实时，请先核对发送记录，不要自动重发。</p>
                            <slot v-if="conversationMode" name="reader-conversation" :message="reader" />
                            <template v-else>
                            <template v-if="loadingMessage && reader.body == null && !reader.bodyHtml"></template>
                            <template v-else-if="outbox && !showOutboxBody"></template>
                            <MailHtmlBody v-else-if="reader.bodyHtml" :key="reader.id" :html="reader.bodyHtml" :plain="reader.body" />
                            <p v-else-if="reader.body != null" class="exmail-body">{{ reader.body }}</p>
                            <p v-else class="exmail-muted">{{ bodyUnavailableText }}</p>
                            <div v-if="reader.quote?.text" class="exmail-quote">
                                <button type="button" class="exmail-button" :aria-expanded="quoteOpen" aria-label="显示或收起原邮件文字" @click="quoteOpen = !quoteOpen">···</button>
                                <blockquote v-if="quoteOpen">
                                    <strong v-if="reader.quote.header">{{ reader.quote.header }}</strong>
                                    <p>{{ reader.quote.text }}</p>
                                </blockquote>
                            </div>
                            <div v-if="reader.attachments?.length" class="exmail-attachments">
                                <strong>附件</strong>
                                <div class="exmail-actions">
                                    <template v-for="file in reader.attachments" :key="file.id">
                                        <a v-if="safeExmailAttachment(file.href)" class="exmail-button" :href="safeExmailAttachment(file.href)" download>↓ {{ file.label }}</a>
                                        <button v-else type="button" class="exmail-button" :disabled="busy || !available('download')" :title="actionTitle('download')"
                                            @click="perform('download', { messageId: reader.id, attachmentId: file.id })">↓ {{ file.label }}</button>
                                    </template>
                                </div>
                            </div>
                            </template>
                            <slot name="reader-extra" :message="reader" />
                            <slot name="reader-bottom" :message="reader" />
                            <slot v-if="inlinePanel" name="panels" :full="full" />
                        </article>
                    </div>
                </aside>
            </div>
        </section>
        <div v-if="!inlinePanel" class="exmail-panel-host" :class="{ 'exmail-panel-host-full': full }">
            <slot name="panels" :full="full" />
        </div>
    </div>
</template>

<style scoped src="./exmailWorkspace.css"></style>
