export type AssociationStage = 'unassigned' | 'order_only' | 'ticket_linked'

export function mailAssociationLabel(stage?: AssociationStage): string | null {
    if (stage === 'order_only') return '已关联订单，待选工单'
    if (stage === 'ticket_linked') return '已关联工单'
    return null
}

export function safeTicketUrl(value?: string, origin = typeof window === 'undefined' ? 'https://invalid.invalid' : window.location.origin): string | null {
    if (!value || !/^(\/[^/\\]|https?:\/\/)/i.test(value)) return null
    try {
        const url = new URL(value, origin)
        if (url.origin !== origin || url.username || url.password || url.search || url.hash) return null
        return /^\/(?:ticket-os\/\d+|customers\/library\/\d+\/support-tickets\/\d+)\/?$/.test(url.pathname) ? url.pathname : null
    } catch {
        return null
    }
}
