import {describe,it,expect} from 'vitest'
import {confirmArrival,applyQuantities,reminder,deadline,type ArrivalBatch} from './arrivalEvidence'
const batch=():ArrivalBatch=>({id:'DEMO',qty:100,arrived:'',received:0,putaway:0,events:{},sku:[{name:'A',qty:60},{name:'B',qty:40}]})
const evidence={date:'2026-11-26',actor:'UAT',note:'签收凭证 DEMO',source:'模拟人工记录'}
describe('SCM arrival and putaway evidence',()=>{
 it('confirms delivery, starts SLA and rejects missing evidence',()=>{
  const b=batch();expect(confirmArrival(b,{...evidence,note:''})).not.toBe('')
  expect(confirmArrival(b,evidence)).toBe('')
  expect(deadline(b.arrived,2)).toBe('2026-11-28')
  expect(reminder(b,2,'2026-12-03')).toBe('上架超期 5 天')
 })
 it('requires confirmed arrival and per-SKU valid quantities',()=>{
  const b=batch();const rows=[{name:'A',received:60,putaway:60},{name:'B',received:40,putaway:0}]
  expect(applyQuantities(b,rows,evidence)).not.toBe('')
  confirmArrival(b,evidence)
  expect(applyQuantities(b,[{name:'A',received:100,putaway:100},{name:'B',received:0,putaway:0}],evidence)).not.toBe('')
  expect(b.received).toBe(0)
  expect(applyQuantities(b,rows,evidence)).toBe('')
  expect(b.putaway).toBe(60);expect(b.events.received).toBeDefined();expect(b.events.closed).toBeUndefined()
  expect(applyQuantities(b,[{name:'A',received:60,putaway:59},{name:'B',received:40,putaway:40}],evidence)).not.toBe('')
  expect(applyQuantities(b,[{name:'A',received:60,putaway:60},{name:'B',received:40,putaway:40}],evidence)).toBe('')
  expect(b.events.closed?.source).toBe('模拟自动结案');expect(reminder(b,2)).toBe('已结案')
 })
})
