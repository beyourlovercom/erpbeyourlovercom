import {describe,it,expect} from 'vitest'
import {orderRegistryColumns,orderRegistryGroups,registryText,encodeRegistrySelection,registryAliases} from './orderFieldRegistry'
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

it('encodes hundreds of choices without large URL payloads',()=>{
 const catalog=Array.from({length:440},(_,i)=>({id:'of__test__'+i,label:'字段'+i,group:'测试'}))
 const projection={catalog,catalogRevision:'a'.repeat(64),selected:[],values:{}}
 const selection=encodeRegistrySelection(projection,catalog.map(f=>f.id))
 expect(selection).toBe('b1.'+'a'.repeat(64)+'.'+'f'.repeat(110))
 expect(encodeRegistrySelection(projection,[catalog[0].id,catalog[3].id,catalog[4].id])).toMatch(/^b1\.[a-f0-9]{64}\.91[0]+$/)
})

it('deduplicates only explicit same-semantic fields and preserves raw SKU',()=>{
 const p={catalog:[
  {id:'of__derived__sku_display',label:'显示SKU',group:'商品'},
  {id:'of__order_items__sku',label:'原始SKU',group:'商品'},
  {id:'of__orders__external_order_number',label:'来源单号',group:'订单'},
 ],selected:[],values:{}}
 const base=[{colId:'sku',headerName:'SKU'},{colId:'external_number',headerName:'来源单号'}]
 const aliases=registryAliases('grid.orders.master.v1',base,p)
 expect(orderRegistryColumns(base,p,aliases).map(c=>c.colId)).toEqual(['sku','external_number','of__order_items__sku'])
 expect(orderRegistryGroups({},p,aliases)).toEqual({商品:['of__order_items__sku']})
 expect(registryAliases('another-grid',base,p)).toEqual({})
})


it('keeps the external purchase combined SKU quantity and raw business fields distinct while migrating exact identity aliases',()=>{
 const p={catalog:[
  {id:'of__orders__erp_order_id',label:'ERP',group:'order'},
  {id:'of__orders__internal_order_number',label:'internal',group:'order'},
  {id:'of__derived__sku_display',label:'SKU',group:'items'},
 ],selected:[],values:{}}
 const base=[{field:'erp_order_id'},{field:'external_items'},{colId:'actions'}]
 const aliases=registryAliases('grid.logistics.domestic.outsource.global.v1',base,p)
 expect(aliases).toEqual({of__orders__erp_order_id:'erp_order_id'})
 expect(orderRegistryColumns(base,p,aliases).map(c=>c.colId??c.field)).toEqual(['erp_order_id','external_items','actions','of__orders__internal_order_number','of__derived__sku_display'])
})

it('reuses canonical order identity aliases in cost review but keeps independent financial evidence fields',()=>{
 const projection={catalog:[
  {id:'of__orders__erp_order_id',label:'订单号',group:'订单'},
  {id:'of__orders__external_order_number',label:'来源单号',group:'订单'},
  {id:'of__order_addresses__phone',label:'电话',group:'收件'},
  {id:'of__order_financials__shipping_revenue',label:'运费收入',group:'财务'},
 ],selected:[],values:{}}
 const base=[{field:'order_number'},{field:'original_number'},{field:'estimated_usd'},{field:'actions'}]
 const aliases=registryAliases('grid.logistics.allocation-cost-review.v1',base,projection)
 expect(aliases).toEqual({of__orders__erp_order_id:'order_number',of__orders__external_order_number:'original_number'})
 expect(orderRegistryColumns(base,projection,aliases).map(c=>c.colId??c.field)).toEqual(['order_number','original_number','estimated_usd','actions','of__order_addresses__phone','of__order_financials__shipping_revenue'])
})

it('even the old sync all-visible option must not expose newly introduced registry fields to new accounts',()=>{
 const projection={catalog:[
  {id:'of__shipments__service',label:'服务类型',group:'物流'},
  {id:'of__new_future_field__test',label:'未来字段',group:'物流'},
 ],selected:[],values:{}}
 const cols=orderRegistryColumns([],projection,{},true)
 expect(cols.find(c=>c.colId==='of__shipments__service')?.initialHide).toBe(false)
 expect(cols.find(c=>c.colId==='of__new_future_field__test')?.initialHide).toBe(true)
})
