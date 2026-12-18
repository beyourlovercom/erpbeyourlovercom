import { describe, expect, it } from 'vitest'
import { mailAssociationLabel, safeTicketUrl } from './supportMailAssociation'

describe('Support mail relationship presentation', () => {
    it('does not infer relationships missing from the server', () => {
        expect(mailAssociationLabel()).toBeNull()
        expect(mailAssociationLabel('unassigned')).toBeNull()
        expect(mailAssociationLabel('order_only')).toBe('已关联订单，待选工单')
        expect(mailAssociationLabel('ticket_linked')).toBe('已关联工单')
    })

    it('only exposes recognized same-origin ticket links', () => {
        const origin = 'https://erp.example'
        expect(safeTicketUrl('/ticket-os/19', origin)).toBe('/ticket-os/19')
        expect(safeTicketUrl(origin + '/customers/library/42/support-tickets/19', origin))
            .toBe('/customers/library/42/support-tickets/19')
        for (const url of ['https://other.example/ticket-os/19', '//erp.example/ticket-os/19',
            'javascript:alert(1)', '/orders/19', '/ticket-os/19?unknown=1', '/ticket-os/19#anchor',
            '/ticket-os/reports', '/ticket-os/19/notes', 'https://x@erp.example/ticket-os/19']) {
            expect(safeTicketUrl(url, origin)).toBeNull()
        }
    })
})
