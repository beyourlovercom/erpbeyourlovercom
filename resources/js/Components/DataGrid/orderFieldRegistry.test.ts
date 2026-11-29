import {describe,it,expect} from 'vitest'
import {orderRegistryColumns,orderRegistryGroups,registryText} from './orderFieldRegistry'
import {existingFieldCatalog,changeDraftVisibility} from './gridFieldCatalog'
describe('shared order registry pilot',()=>{
 it('makes every authorized extra field selectable and existing business fields removable',()=>{
  const p={catalog:[{id:'of__order_addresses__phone',label:'电话',group:'收件'}],selected:[],values:{}}
  const columns=orderRegistryColumns([{colId:'order',field:'order',headerName:'订单号',lockVisible:true},{colId:'actions',headerName:'操作',lockVisible:true}],p)
  const catalog=existingFieldCatalog(columns,orderRegistryGroups({},p),[])
  expect(catalog.find(x=>x.id==='order')?.required).toBe(false)
  expect(catalog.find(x=>x.id==='actions')?.required).toBe(true)
  expect(catalog.find(x=>x.id==='of__order_addresses__phone')?.defaultVisible).toBe(false)
  expect(changeDraftVisibility([{colId:'order',hide:false}],'order',false,[])).toEqual([{colId:'order',hide:true}])
  expect(registryText([{record_id:7,value:0},{record_id:8,value:null},{record_id:9,value:3}])).toBe('0 / — / 3')
  expect(registryText(false)).toBe('否')
 })
})
