import {describe,expect,it} from 'vitest'
import {syncRequestReadback, trustedMailTime, validSyncReceipt} from './mailSyncPresentation'
describe('provider-proven mail chronology',()=>{
    it('uses verified arrival, never the browser timezone for a malformed Date',()=>{
        expect(trustedMailTime('26 Dec 2026 10:52:08',{sort_at:1798253528,time_source:'provider_internaldate'})).toEqual({
            ms:1798253528000,title:'腾讯邮箱服务器确认接收时间（INTERNALDATE）；原邮件日期保留于详情',
        })
        expect(trustedMailTime('26 Dec 2026 10:52:08',{sort_at:-62135596801,time_source:'unknown'}).ms).toBeNull()
    })
    it('does not invent a successful receipt from a stale idle status',()=>{
        expect(syncRequestReadback({state:'idle',requested:12,completed:13},{state:'idle',requested:12,completed:13})).toBe('uncertain')
        expect(syncRequestReadback(undefined,{state:'idle',completed:13})).toBe('uncertain')
        expect(syncRequestReadback({state:'idle',requested:12,completed:13},{state:'idle',requested:14,completed:15})).toBe('accepted')
        expect(syncRequestReadback(undefined,{state:'queued'})).toBe('accepted')
        expect(validSyncReceipt({state:'unknown'})).toBe(false)
    })
})
