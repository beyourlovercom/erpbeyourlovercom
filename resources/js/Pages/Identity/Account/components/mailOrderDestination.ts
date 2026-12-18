type LinkedOrder = { id: number; url?: string }

/** Use only the authorized result for the canonical ERP order-detail route. */
export function orderDetailPath(order: LinkedOrder, origin: string): string | null {
    if (!Number.isSafeInteger(order.id) || order.id < 1 || !order.url) return null
    const expected = '/orders/' + order.id
    try {
        const url = new URL(order.url, origin)
        return url.origin === origin && !url.username && !url.password && url.pathname === expected
            && !url.search && !url.hash ? expected : null
    } catch {
        return null
    }
}
export function onlyLinkedOrderPath(orders: LinkedOrder[], origin: string): string | null {
    return orders.length === 1 ? orderDetailPath(orders[0], origin) : null
}
