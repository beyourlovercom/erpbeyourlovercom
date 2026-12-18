import {describe,it,expect} from 'vitest'
import {trackingLink,safeTrackingUrl,trackingParts,trackingColumn} from './trackingLinks'
describe('tracking links',()=>{
 it('uses the carrier and exact number',()=>{expect(trackingLink('USPS','9434650899561017298457')?.url).toBe('https://tools.usps.com/go/TrackConfirmAction?tLabels=9434650899561017298457')})
 it('does not guess or create unsafe destinations',()=>{expect(trackingLink('unknown','9434650899561017298457')?.fallback).toBe(true);expect(trackingLink('USPS','—')).toBeNull();expect(safeTrackingUrl('javascript:{tracking_number}','1234')).toBeNull();expect(safeTrackingUrl('https://{tracking_number}.example.com','1234')).toBeNull();expect(safeTrackingUrl('https://a.com@b.com/{tracking_number}','1234')).toBeNull()})
 it('keeps aggregated tracking conservative',()=>{expect(trackingParts('1234 / 5678',{carrier:'USPS'})).toEqual([{number:'1234',carrier:undefined},{number:'5678',carrier:undefined}]);expect(trackingParts('1234',{carrier:'USPS'})).toEqual([{number:'1234',carrier:'USPS'}])})
 it('pairs each registry package by exact record identity',()=>{expect(trackingParts('1234 / 5678',{__orderRegistryValues:{of__shipments__tracking_number:[{record_id:1,value:'1234'},{record_id:2,value:'5678'}],of__shipments__carrier:[{record_id:2,value:'DHL'},{record_id:1,value:'USPS'}]}},true)).toEqual([{number:'1234',carrier:'USPS'},{number:'5678',carrier:'DHL'}])})
 it('uses 17TRACK for known 4PX and master aliases without changing the displayed number',()=>{
  const rules=[{name:'4PX',aliases:['旧 4PX 名称'],template:'https://track.4px.com/#/result/0/{tracking_number}'}]
  const tracking='WY3006 0179\t0594'
  const expected='https://t.17track.net/en#nums=WY300601790594'
  for(const carrier of ['4PX','递四方','速达','4PX / 速达','旧 4PX 名称']){
   expect(trackingLink(carrier,tracking,rules)).toEqual({url:expected,fallback:true})
   expect(trackingParts(tracking,{carrier},false,rules)).toEqual([{number:tracking,carrier}])
  }
  expect(trackingLink('4PX','WY300601790594')?.url).toBe(expected)
  expect(trackingLink('4PX','WY3006\u00850179\u00a00594')?.url).toBe(expected)
  expect(trackingLink('4PX','  \t')).toBeNull()
  expect(trackingLink('4PX','WY3006?01790594')).toBeNull()
 })
 it('uses the exact recorded 4PX identity per package and leaves ambiguous values untouched',()=>{
  const row={__orderRegistryValues:{of__shipments__tracking_number:[{record_id:1,value:'WY30 0601790594'},{record_id:2,value:'1234'}],of__shipments__carrier:[{record_id:2,value:'USPS'},{record_id:1,value:'4PX'}]}}
  expect(trackingParts('WY30 0601790594 / 1234',row,true)).toEqual([{number:'WY30 0601790594',carrier:'4PX'},{number:'1234',carrier:'USPS'}])
  expect(trackingParts('WY30 0601790594 / 1234',{carrier:'4PX'})).toEqual([])
  expect(trackingLink('unknown','WY30 0601790594')).toBeNull()
  expect(trackingLink('USPS','WY30 0601790594')).toBeNull()
 })
 it('honors other administrator overrides and leaves unknown carrier generic',()=>{
  expect(trackingLink('USPS','1234',[{name:'USPS',aliases:[],template:'https://tools.usps.com/custom/{tracking_number}'}])?.url).toBe('https://tools.usps.com/custom/1234')
  expect(trackingLink('DHL','1234')?.url).toBe('https://www.dhl.de/en/privatkunden/dhl-sendungsverfolgung.html?piececode=1234')
  expect(trackingLink('unknown','1234')).toEqual({url:'https://t.17track.net/en#nums=1234',fallback:true})
 })
 it('preserves ERP-approved punctuation and encodes it in links',()=>{expect(trackingLink('USPS','ABC/123+X')?.url).toContain('ABC%2F123%2BX')})
 it('matches only intended columns',()=>{expect(trackingColumn('tracking','tracking_number')).toBe(true);expect(trackingColumn('tracking_sync_status')).toBe(false)})
})
