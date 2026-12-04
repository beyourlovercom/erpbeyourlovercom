import {mount,flushPromises} from '@vue/test-utils'
import {describe,it,expect,vi} from 'vitest'
import axios from 'axios'
import Restock from './Restock.vue'
vi.mock('@inertiajs/vue3',()=>({Head:{template:'<div />'}}))
vi.mock('../../Layouts/AuthenticatedLayout.vue',()=>({default:{template:'<main><slot /></main>'}}))
vi.mock('axios',()=>({default:{post:vi.fn(),isAxiosError:vi.fn(()=>false)}}))
const candidate={id:20,sku:'TESTA',name:'Product A',active:true,reason:'候选'}
const match={key:'a'.repeat(64),status:'review',sku:null,productId:null,productName:null,method:'SKU 与品名/物料证据存在歧义',candidates:[candidate]}
const record={id:'12345678-0000-4000-8000-000000000000',row:2,ship:'2026-11-20',country:'美国',warehouse:'MOREPLUS',site:'B站',department:'007',boxes:1,qty:10,channelRaw:'海运',tracking:'TRACK-TEST-001',arrived:'2026-11-25',remark:'原表备注',items:[{row:2,name:'原始品名',qty:10,boxes:1,skuMatch:match}]}
const button=(w:ReturnType<typeof mount>,name:string)=>{const b=w.findAll('button').find(b=>b.text().trim()===name);if(!b)throw Error('missing '+name);return b}
describe('SCM SKU review',()=>{
 it('filters unmatched batches and saves a reviewed SKU with confirmation',async()=>{
 const w=mount(Restock,{props:{importedBatches:[record],canImport:true,skuOptions:[candidate]}})
 expect(w.text()).toContain('待核验')
 await w.findAll('.tabs button').find(b=>b.text().startsWith('待核验 / 差异'))!.trigger('click')
 await button(w,'SCM-12345678').trigger('click')
 expect(w.text()).toContain('候选：TESTA')
 await button(w,'确认 SKU').trigger('click')
 expect(w.get('.dialog').text()).toContain('原始品名')
 expect(button(w,'保存 SKU 关联').attributes('disabled')).toBeDefined()
 await w.get('.dialog input[placeholder="必填：核对依据"]').setValue('已核对实物')
 await w.get('.dialog input[type=checkbox]').setValue(true)
 vi.mocked(axios.post).mockResolvedValueOnce({data:{records:[{...record,items:[{...record.items[0],skuMatch:{...match,status:'manual',sku:'TESTA',productId:20,method:'人工确认（仅 SCM）'}}]}]}})
 await button(w,'保存 SKU 关联').trigger('click');await flushPromises()
 expect(axios.post).toHaveBeenCalledWith('/logistics/restock/sku/confirm',expect.objectContaining({key:match.key,product_id:20,acknowledged:true}),expect.anything())
 expect(w.text()).toContain('人工确认（仅 SCM）')
 await button(w,'‹ 返回备货列表').trigger('click')
 expect(w.text()).toContain('SCM-12345678')
 w.unmount()
 })
})
