import { describe, expect, it } from 'vitest'
import { onlyLinkedOrderPath, orderDetailPath } from './mailOrderDestination'

const origin = 'https://erp.example.test'
const one = { id: 32, url: origin + '/orders/32' }
describe('mail order destinations', () => {
    it('goes straight to the canonical order only when exactly one is visible', () => {
        expect(onlyLinkedOrderPath([one], origin)).toBe('/orders/32')
        expect(onlyLinkedOrderPath([], origin)).toBeNull()
        expect(onlyLinkedOrderPath([one, { id: 33, url: '/orders/33' }], origin)).toBeNull()
    })
    it('rejects unrecognized destinations even when one order is listed', () => {
        for (const url of ['https://outside.invalid/orders/32', '/orders/31', '/orders/32?x=1', '/orders/32#x', '/exmail', 'javascript:alert(1)']) {
            expect(orderDetailPath({ id: 32, url }, origin)).toBeNull()
        }
    })
})
