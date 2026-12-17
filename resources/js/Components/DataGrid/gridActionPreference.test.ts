import {describe, expect, it} from 'vitest'
import {orderGridActions, resolveGridActionChoices} from './gridActionPreference'

const definitions = [{id:'edit',label:'填写物流',legacyVisible:true},{id:'ship',label:'确认发货',legacyVisible:true},{id:'new',label:'新操作',legacyVisible:false}]
describe('grid action preference foundation', () => {
  it('keeps legacy actions and hides new optional actions on migration', () => {
    expect(resolveGridActionChoices(definitions)).toEqual([{id:'edit',visible:true},{id:'ship',visible:true},{id:'new',visible:false}])
    expect(resolveGridActionChoices(definitions,[{id:'ship',visible:true},{id:'edit',visible:false}])).toEqual([{id:'ship',visible:true},{id:'edit',visible:false},{id:'new',visible:false}])
  })
  it('orders only supplied row actions, retaining unregistered actions', () => {
    const choices=resolveGridActionChoices(definitions,[{id:'ship',visible:true},{id:'edit',visible:false}])
    expect(orderGridActions([{id:'edit'},{id:'ship'},{id:'other'}],definitions,choices)).toEqual([{id:'ship'},{id:'other'}])
    expect(orderGridActions([{id:'edit'}],definitions,choices)).toEqual([])
  })
  it('retains unavailable reservations and removes malformed duplicates', () => {
    expect(resolveGridActionChoices(definitions,[{id:'temporarily_unavailable',visible:true},{id:'temporarily_unavailable',visible:false}])).toEqual([{id:'temporarily_unavailable',visible:true},{id:'edit',visible:true},{id:'ship',visible:true},{id:'new',visible:false}])
  })
})
