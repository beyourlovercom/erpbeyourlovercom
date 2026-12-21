import {flushPromises,mount} from '@vue/test-utils'
import {afterEach,beforeEach,describe,expect,it,vi} from 'vitest'
import OrderQuickView from './OrderQuickView.vue'
vi.mock('@inertiajs/vue3',()=>({usePage:()=>({props:{trackingRules:[]}})}))
const fixture={number:'ORDER-43',date:'2026-12-18',status:'completed',status_label:'已完结',source:'woocommerce',country:'US',region:'CA',
 warehouse:'Fixture warehouse',carrier:'4PX',service:'普通',tracking:'WY 123456',shipped_at:'2026-12-18T04:30:00Z',currency:'USD',payment:'paid',
 items:[{sku:'SKU-01',summary:'<b>fixture</b>',quantity:2,subtotal:'69.00'},{sku:'gift',summary:'Random Gift',quantity:1,subtotal:'0.00'}],
 amounts:{subtotal:'69.00',discount:'10.00',shipping:'5.00',tax:'0.00',paid:'64.00'},
 contact:{name:'Synthetic recipient',email:'fixture@example.invalid',address:['Fixture address','US'],phone:'555-0100'},
 tickets:[{id:101,number:'101',status:'open'}]}
describe('Shared ERP order quick view V2.0',()=>{
 const close=vi.fn()
 const show=vi.fn()
 const clipboard=vi.fn().mockResolvedValue(undefined)
 let priorClipboard:PropertyDescriptor|undefined
 beforeEach(()=>{
  Object.defineProperty(HTMLDialogElement.prototype,'showModal',{configurable:true,value(){show();this.setAttribute('open','')}})
  Object.defineProperty(HTMLDialogElement.prototype,'close',{configurable:true,value(){close();this.removeAttribute('open')}})
  priorClipboard=Object.getOwnPropertyDescriptor(navigator,'clipboard')
  Object.defineProperty(navigator,'clipboard',{configurable:true,value:{writeText:clipboard}})
  clipboard.mockClear()
 })
 afterEach(()=>{
  vi.unstubAllGlobals()
  if(priorClipboard)Object.defineProperty(navigator,'clipboard',priorClipboard)
  else Reflect.deleteProperty(navigator,'clipboard')
 })
 it('renders real supplied fields, original clipboard, carrier-specific link and closable read-only drawer',async()=>{
  const request=vi.fn().mockResolvedValue({ok:true,json:async()=>fixture})
  vi.stubGlobal('fetch',request)
  const view=mount(OrderQuickView,{props:{path:'/orders/43',number:'ORDER-43'}})
  await flushPromises()
  expect(request).toHaveBeenCalledWith('/orders/43?preview=1',expect.objectContaining({redirect:'error',cache:'no-store'}))
  expect(view.text()).toContain('已完结')
  expect(view.text()).toContain('Fixture warehouse')
  expect(view.text()).toContain('69.00')
  expect(view.text()).toContain('−$10.00')
  expect(view.text()).toContain('$64.00 USD')
  expect(view.text()).toContain('赠品')
  expect(view.text()).toContain('<b>fixture</b>')
  expect(view.find('b').exists()).toBe(false)
  expect(view.get('a[aria-label="查询物流单号"]').attributes('href')).toBe('https://t.17track.net/en#nums=WY123456')
  expect(view.get('a[aria-label="在新标签打开完整订单 ↗"]').attributes('href')).toBe('/orders/43')
  expect(view.get('a[href="/ticket-os/101"]').attributes('target')).toBe('_blank')
  expect(view.get('details').attributes('open')).toBeUndefined()
  await view.get('button[aria-label="复制订单号"]').trigger('click')
  await view.get('button[aria-label="复制物流单号"]').trigger('click')
  await flushPromises()
  expect(clipboard).toHaveBeenNthCalledWith(1,'ORDER-43')
  expect(clipboard).toHaveBeenNthCalledWith(2,'WY 123456')
  await view.get('button.close').trigger('click')
  expect(view.emitted('close')).toHaveLength(1)
  view.unmount()
 })
 it('does not invent amounts or contacts when response is limited',async()=>{
  vi.stubGlobal('fetch',vi.fn().mockResolvedValue({ok:true,json:async()=>({date:'2026-12-18',status:'pending_shipment',items:[]})}))
  const view=mount(OrderQuickView,{props:{path:'/orders/43',number:'ORDER-43'}})
  await flushPromises()
  expect(view.text()).toContain('待发货')
  expect(view.text()).toContain('尚未生成')
  expect(view.text()).not.toContain('已付款')
  expect(view.text()).not.toContain('订单实付')
  expect(view.find('details').exists()).toBe(false)
  expect(view.find('a[aria-label="查询物流单号"]').exists()).toBe(false)
  view.unmount()
 })
 it('rejects unrecognized path and unauthorized preview; no full-order link',async()=>{
  const request=vi.fn().mockResolvedValue({ok:false,status:403})
  vi.stubGlobal('fetch',request)
  const unsafe=mount(OrderQuickView,{props:{path:'//external.invalid/orders/43',number:'ORDER-43'}})
  await flushPromises()
  expect(request).not.toHaveBeenCalled()
  expect(unsafe.find('[role=alert]').exists()).toBe(true)
  expect(unsafe.find('a').exists()).toBe(false)
  unsafe.unmount()
  const denied=mount(OrderQuickView,{props:{path:'/orders/43',number:'ORDER-43'}})
  await flushPromises()
  expect(denied.text()).toContain('无法加载订单快看')
  expect(denied.find('a').exists()).toBe(false)
  await denied.get('dialog').trigger('cancel')
  expect(denied.emitted('close')).toHaveLength(1)
  denied.unmount()
 })
})
