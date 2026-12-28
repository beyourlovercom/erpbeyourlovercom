export interface ExmailLabel {
    text: string
    tone?: 'neutral' | 'green' | 'warning'
    color?: string
}

export interface ExmailAttachment {
    id: string | number
    label: string
    href?: string
}

export interface ExmailRow {
    id: string
    subject: string
    person?: string | null
    address?: string | null
    snippet?: string | null
    datetime?: string | null
    time?: string | null
    day?: string | null
    timeTitle?: string | null
    unread?: boolean | null
    starred?: boolean | null
    hasAttachments?: boolean | null
    labels?: ExmailLabel[]
    status?: string | null
    replyAcceptedAt?: number | null
    forwardAcceptedAt?: number | null
    sendPending?: boolean
    sendFailed?: boolean
    ticketLinked?: boolean
    replyUnknown?: boolean
}

export interface ExmailMessage extends ExmailRow {
    body?: string | null
    bodyHtml?: string | null
    quote?: { header?: string | null; text: string } | null
    attachments?: ExmailAttachment[]
    direction?: 'inbox' | 'sent' | 'outbox'
}

export type ExmailActionKind = 'sync' | 'compose' | 'reply' | 'forward' | 'tag' | 'star' | 'read'
    | 'unread' | 'bulkRead' | 'bulkUnread' | 'pageRead' | 'ticket' | 'order' | 'download' | 'ai'

export interface ExmailAction {
    kind: ExmailActionKind
    ids?: string[]
    messageId?: string
    attachmentId?: string | number
    value?: boolean
}

export type ExmailCapabilities = Partial<Record<ExmailActionKind, boolean>>
export interface ExmailOption { id: string; label: string; disabled?: boolean; count?: number | null }

export interface MailTicketLink {id:number;number:string;subject?:string;status?:string;orderNumber?:string;url?:string}
export interface MailTicketAssociation {boundOrders?:{id:number;number:string;status:string;openTickets:number}[];tickets:MailTicketLink[];revision:number;manualLinksEnabled?:boolean;manualCreateEnabled?:boolean;suggestionsEnabled?:boolean;canManageTickets?:boolean;suggestion?:unknown;restricted?:boolean}
export interface ExmailWorkspaceProps {
    inlinePanel?: boolean
    conversationMode?: boolean
    title: string
    address?: string | null
    subtitle?: string | null
    folders: ExmailOption[]
    folderLinkSelected?: boolean
    folder: string
    rows: ExmailRow[]
    activeId?: string | null
    message?: ExmailMessage | null
    search?: string
    searchPlaceholder?: string
    submitSearch?: boolean
    totalCount?: number | null
    unreadCount?: number | null
    filter?: string
    filters?: ExmailOption[]
    capabilities?: ExmailCapabilities
    ticketActionLabel?: string
    orderActionLabel?: string
    loading?: boolean
    loadingMessage?: boolean
    busy?: boolean
    error?: string | null
    notice?: string | null
    statusText?: string | null
    canPrevious?: boolean
    canNext?: boolean
    pageText?: string | null
    sortDirection?: 'asc' | 'desc' | null
    loadingText?: string | null
    emptyText?: string | null
    bodyUnavailableText?: string | null
    canSelect?: boolean
    unavailable?: Partial<Record<ExmailActionKind, string>>
    showCompose?: boolean
    showReaderToolbar?: boolean
    showOutboxBody?: boolean
    statusIcons?: boolean
}

const dayFormat = new Intl.DateTimeFormat('zh-CN', { year: 'numeric', month: 'short', day: 'numeric' })
const timeFormat = new Intl.DateTimeFormat('zh-CN', { hour: '2-digit', minute: '2-digit' })
const isoDate = /^\d{4}-\d{2}-\d{2}(?:T\d{2}:\d{2}.*)?$/

function validDate(raw?: string | null) {
    if (!raw || !isoDate.test(raw)) return null
    const result = new Date(raw.length === 10 ? raw + 'T12:00:00' : raw)
    return Number.isNaN(result.valueOf()) ? null : result
}

export function exmailDay(row: ExmailRow) {
    if (row.day?.trim()) return row.day
    const value = validDate(row.datetime)
    return value ? dayFormat.format(value) : '日期未知'
}

export function exmailTime(row: ExmailRow) {
    if (row.time?.trim()) return row.time
    const value = validDate(row.datetime)
    return value && row.datetime!.length > 10 ? timeFormat.format(value) : '—'
}

export function exmailGroups(rows: ExmailRow[]) {
    const groups: { label: string; rows: ExmailRow[] }[] = []
    for (const row of rows) {
        const label = exmailDay(row)
        if (groups.at(-1)?.label === label) groups.at(-1)!.rows.push(row)
        else groups.push({ label, rows: [row] })
    }
    return groups
}

export function safeExmailAttachment(href?: string) {
    return href && /^\/(?![\/\\])[^\\\x00-\x1f\x7f]*$/.test(href) ? href : undefined
}

export function exmailLabelStyle(label: ExmailLabel) {
    return label.color && /^#[0-9A-Fa-f]{6}$/.test(label.color) ? { '--ex-label-color': label.color } : undefined
}
