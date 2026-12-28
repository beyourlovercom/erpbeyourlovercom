import { mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import LegacyArchive from './LegacyArchive.vue'
import type { LegacyRow } from '../../lib/legacyArchive'

const {get,post}=vi.hoisted(()=>({get:vi.fn(),post:vi.fn()}))
vi.mock('@inertiajs/vue3',()=>({
  Head:{props:['title'],template:'<title>{{title}}</title>'},
  Link:{props:['href'],template:'<a :href="href"><slot/></a>'},
  router:{get,post},
}))
vi.mock('../../Layouts/AuthenticatedLayout.vue',()=>({default:{template:'<div><slot/></div>'}}))
const row:LegacyRow={id:1,source_row_number:2,source_order_no:'LEGACY-A',source_tracking_raw:'TRACK12345',source_status_raw:'2.8 Cancel',source_warehouse_raw:'US',source_carrier_raw:'UP',source_input_time_raw:'11月20日',source_sku_raw:'SKU-A',source_quantity_raw:'1',filename:'synthetic.xlsx',match_kind:'tracking_only_review',duplicate_evidence:false,batch_state:'committed',order_number:null,order_url:null}
const props={rows:{data:[row],total:120,current_page:1,last_page:3,per_page:50},filters:{q:'',batch:null,per_page:50},batch:null,batches:[],canManage:false,previewEnabled:false,commitEnabled:false}
describe('Historical archive read-only records',()=>{
 beforeEach(()=>{get.mockClear();post.mockClear()})
 it('shows every historical identifier, source status and original month/day without a fake order link',()=>{
  const w=mount(LegacyArchive,{props})
  expect(w.text()).toContain('LEGACY-A');expect(w.text()).toContain('TRACK12345');expect(w.text()).toContain('2.8 Cancel')
  expect(w.text()).toContain('11月20日');expect(w.text()).toContain('仅运单匹配');expect(w.find('a[href^="/orders/"]').exists()).toBe(false)
  expect(w.find('input[type=file]').exists()).toBe(false)
 })
 it('displays verified KOL links without fabricating a canonical order',()=>{
  const w=mount(LegacyArchive,{props:{...props,rows:{...props.rows,data:[{...row,kol_name:'Historical creator',kol_url:'/kol/library/42',kol_match_kind:'exact_history_kol'}]}}})
  expect(w.find('a[href="/kol/library/42"]').text()).toContain('Historical creator')
  expect(w.find('a[href^="/orders/"]').exists()).toBe(false)
 })
 it('searches and paginates server results',async()=>{
  const w=mount(LegacyArchive,{props})
  await w.find('input[aria-label="历史物流搜索"]').setValue('TRACK12345')
  await w.find('form[role=search]').trigger('submit')
  expect(get).toHaveBeenCalledWith('/logistics/historical-archive',expect.objectContaining({q:'TRACK12345',page:1}),expect.any(Object))
  await w.findAll('button').find(b=>b.text()==='下一页')!.trigger('click')
  expect(get).toHaveBeenCalledWith('/logistics/historical-archive',expect.objectContaining({page:2}),expect.any(Object))
 })
 it('requires exact confirmation and disabled production gate prevents commit',async()=>{
  const batch={id:7,filename:'synthetic.xlsx',state:'preview',row_count:1,source_sha256:'b'.repeat(64),manifest_sha256:'a'.repeat(64),groups:{tracking_only_review:1}}
  const w=mount(LegacyArchive,{props:{...props,batch,canManage:true,previewEnabled:true,commitEnabled:false}})
  const button=()=>w.findAll('button').find(b=>b.text()==='正式归档（无发货动作）')!
  expect(button().attributes('disabled')).toBeDefined()
  await w.setProps({commitEnabled:true})
  expect(button().attributes('disabled')).toBeDefined()
  const input=w.findAll('input').find(i=>i.element.type==='text'&&i.element.parentElement?.textContent?.includes('精确审批码'))!
  await input.setValue('ARCHIVE-'+'a'.repeat(12))
  expect(button().attributes('disabled')).toBeUndefined()
  await button().trigger('click')
  expect(post).toHaveBeenCalledWith('/logistics/historical-archive/7/commit',{manifest_sha256:'a'.repeat(64),confirmation:'ARCHIVE-'+'a'.repeat(12)},expect.any(Object))
 })
})
