export const progressTabs = [
    { path: '/logistics/awaiting-tracking', label: '已发待单号' },
    { path: '/logistics/in-transit', label: '运输中' },
    { path: '/logistics/exceptions', label: '异常订单' },
    { path: '/logistics/tingon', label: 'Tingon' },
] as const

export function logisticsSelection(path: string, billingVisible: boolean): string {
    const current = path.split(/[?#]/)[0].replace(/\/$/, '')
    if (progressTabs.some(tab => tab.path === current)) return progressTabs[0].path
    if (billingVisible && (current === '/logistics/rates' || current === '/accounting/billing-manager'
        || current.startsWith('/accounting/billing-manager/'))) return '/logistics/billing'
    return current
}
