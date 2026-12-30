import { mount, flushPromises, enableAutoUnmount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'
import Show from './Show.vue'
import { router } from '@inertiajs/vue3'
import axios from 'axios'


vi.mock('../../lib/allocationCostConfirmation', async importOriginal => ({
  ...await importOriginal<typeof import('../../lib/allocationCostConfirmation')>(),
  fetchAllocationCost: vi.fn().mockResolvedValue({
    confirmation_token:'a'.repeat(64), requires_confirmation:true,
    known_subtotal_cny:31, total_cny:null, known_group_count:1,
    unknown_group_count:1, partial_group_count:0, groups:[],
  }),
}))

const orderFormSpies = vi.hoisted(() => ({ patch: vi.fn(), transform: vi.fn().mockReturnThis() }))

vi.mock('@inertiajs/vue3', () => ({
  Head: { props: ['title'], template: '<title>{{ title }}</title>' },
  router: { post: vi.fn(), delete: vi.fn(), visit: vi.fn(), reload: vi.fn() },
  useForm: (initial: Record<string, unknown>) => {
    const data = { ...initial }
    return {
      ...data,
      processing: false,
      errors: {},
      patch: orderFormSpies.patch,
      transform: orderFormSpies.transform,
      reset: vi.fn(),
      clearErrors: vi.fn(),
    }
  },
  usePage: () => ({ url: '/customers/orders/1', props: { auth: { user: { id: 1, name: 'Test', email: 't@t.com' } }, shellNavigation: [] } }),
}))

vi.mock('../../Layouts/AuthenticatedLayout.vue', () => ({
  default: { props: ['title', 'breadcrumbs'], template: '<div><slot /></div>' },
}))

vi.mock('../../Components/Products/SkuCombobox.vue', () => ({
  default: { props: ['modelValue', 'productId'], template: '<input class="sku-combobox-stub" />' },
}))

enableAutoUnmount(afterEach)

const baseOrder = {
  id: 1,
  erp_order_id: '007-0908-c1',
  internal_order_number: 'INT-001',
  external_order_number: 'BIZ-001',
  source_type: 'manual',
  source_label: '手动创建',
  order_kind: 'customer',
  order_kind_label: '客户订单',
  order_date: '2026-08-25',
  order_status: 'pending_shipment',
  order_status_label: '待发货',
  order_note: '测试备注',
  currency: 'USD',
  owner: { id: 1, name: 'Test Owner' },
  owner_label: 'Owner(Test Owner)',
  address: {
    recipient_name: 'Test Recipient',
    phone: '+1 555 0100',
    country: 'US',
    province_state: 'CA',
    city: 'Los Angeles',
    address_line_1: '100 Main St',
    address_line_2: '',
    postal_code: '90001',
  },
  items: [
    { id: 10, product_id: 5, product_summary: 'Test Product', sku: 'SKU-001', quantity: 2, unit_price: '19.99' },
  ],
  shipment: { shipment_status: 'pending', carrier: null, tracking_number: null, shipped_at: null },
  manual_sync: null,
  operational_markers: [],
  procurement_order: null,
}

const kolOrder = { ...baseOrder, order_kind: 'kol_fulfillment', order_kind_label: '网红履约订单' }

const splitOrder = {
  ...baseOrder,
  shipment: null,
  fulfillment: {
    is_split: true,
    aggregate_status: 'partially_shipped',
    aggregate_status_label: '部分发货',
    segment_count: 2,
    original_segment_count: 2,
    replacement_count: 0,
    fulfilled_count: 1,
    has_exception: false,
    original_logistics_started: true,
    segments: [
      {
        order_id: 11,
        erp_order_id: '007-0908-c1A',
        suffix: 'A',
        role: 'original' as const,
        role_label: '原始履约',
        reason: null,
        reason_label: null,
        origin_fulfillment_id: null,
        origin_erp_order_id: null,
        can_reallocate: false,
        items: [{ id: 101, sku: 'GIFT-RED', product_summary: 'Gift Red', quantity: 1 }],
        shipment: { shipment_status: 'shipped', status_label: '运输中', warehouse_id: 1, warehouse_name: '美西 MorePlus 仓', carrier: 'USPS', service: 'Ground', tracking_number: 'TRACK-A', shipped_at: '2026-09-18T01:00:00Z' },
      },
      {
        order_id: 12,
        erp_order_id: '007-0908-c1B',
        suffix: 'B',
        role: 'original' as const,
        role_label: '原始履约',
        reason: null,
        reason_label: null,
        origin_fulfillment_id: null,
        origin_erp_order_id: null,
        can_reallocate: true,
        items: [{ id: 102, sku: 'SKU-B', product_summary: 'Product B', quantity: 2 }],
        shipment: { shipment_status: 'pending', status_label: '待发货', warehouse_id: 2, warehouse_name: '国内工厂', carrier: '4PX', service: '普通', tracking_number: null, shipped_at: null },
      },
    ],
  },
}

const audit = [
  { action: 'created', actor_id: 1, created_at: '2026-08-25T10:00:00Z' },
]

const mountShipmentReview = (assigned: boolean, approved: boolean) => {
  const persisted = assigned ? 3 : null
  const shipment = {
    ...splitOrder.fulfillment.segments[1].shipment,
    warehouse_id: persisted, warehouse_name: assigned ? '美国世迈仓' : null,
    carrier: 'USPS', service: 'Priority Mail',
    review_required: assigned, review_approved: approved, review_role: 'Dede',
  }
  const order = {
    ...baseOrder, shipment: assigned ? shipment : null,
    fulfillment: {
      ...splitOrder.fulfillment, is_split: false,
      segments: [{ ...splitOrder.fulfillment.segments[1], order_id: 1, shipment }],
    },
  }
  return mount(Show, { props: {
    order, audit, canOperateLogistics: true,
    warehouses: [{ id: 3, slug: 'us-sm', name: '美国世迈仓', code: 'US-SM', country_code: 'US' }],
    carrierOptions: [{ value: 'USPS', label: 'USPS / 美国邮政', default_service_id: 101,
      default_service_value: 'Priority Mail', services: [{ id: 101, key: 'priority_mail',
        value: 'Priority Mail', label: 'Priority Mail', name_en: 'Priority Mail', name_zh: '优先件' }] }],
  } })
}

const openShipmentReview = async (wrapper: ReturnType<typeof mountShipmentReview>) => {
  const action = wrapper.get('[data-testid="fulfillment-actions"]').findAll('button')
    .find(button => button.text().includes('履约发货'))
  expect(action).toBeTruthy()
  await action!.trigger('click')
  return wrapper.get('[role="dialog"][aria-label="填写物流并发货"]')
}

describe('Orders/Show V2', () => {
  it('refreshes the exact ERP website order from the address card and displays category conflicts', async () => {
    const post=vi.spyOn(axios,'post').mockResolvedValueOnce({data:{
      updated:['address'],conflicts:{items:'商品已分仓，保留原商品。'},warnings:['请核对原仓库及运费'],
      source_refund_amount:'5.00',source_currency:'EUR',
    }})
    const wrapper=mount(Show,{props:{order:baseOrder,audit,canRefreshWebsite:true}})
    try {
      const card=wrapper.get('#order-section-address .ord-section-header')
      expect(card.get('[data-testid="refresh-website"]').text()).toBe('更新网站信息')
      expect(card.get('[data-testid="copy-recipient-address"]').text()).toBe('一键复制')
      await card.get('[data-testid="refresh-website"]').trigger('click')
      await flushPromises()
      expect(post).toHaveBeenCalledWith('/customers/orders/1/refresh-website',{},expect.anything())
      expect(wrapper.get('[data-testid="website-refresh-result"]').text()).toContain('已更新：收件地址')
      expect(wrapper.get('[data-testid="website-refresh-result"]').text()).toContain('商品已分仓')
      expect(wrapper.get('[data-testid="website-refresh-result"]').text()).toContain('EUR 5.00')
      expect(router.reload).toHaveBeenCalled()
    } finally { post.mockRestore() }
  })
  it('copies persisted address to clipboard without website access and hides refresh for unauthorized order',async()=>{
    const previous=Object.getOwnPropertyDescriptor(navigator,'clipboard')
    const write=vi.fn().mockResolvedValue(undefined)
    Object.defineProperty(navigator,'clipboard',{configurable:true,value:{writeText:write}})
    const post=vi.spyOn(axios,'post')
    try{
      const wrapper=mount(Show,{props:{order:baseOrder,audit,canRefreshWebsite:false}})
      expect(wrapper.find('[data-testid="refresh-website"]').exists()).toBe(false)
      await wrapper.get('[data-testid="copy-recipient-address"]').trigger('click')
      expect(write).toHaveBeenCalledWith('Test Recipient\n+1 555 0100\n100 Main St\nLos Angeles, CA\nUS 90001')
      expect(post).not.toHaveBeenCalled()
    }finally{
      post.mockRestore()
      if(previous)Object.defineProperty(navigator,'clipboard',previous)
      else Reflect.deleteProperty(navigator,'clipboard')
    }
  })
  it('shows controlled website refresh error rather than claiming success',async()=>{
    const post=vi.spyOn(axios,'post').mockRejectedValueOnce({response:{data:{message:'官网暂不可用'}}})
    try{
      const wrapper=mount(Show,{props:{order:baseOrder,audit,canRefreshWebsite:true}})
      await wrapper.get('[data-testid="refresh-website"]').trigger('click')
      await flushPromises()
      expect(wrapper.get('[data-testid="website-refresh-error"]').text()).toBe('官网暂不可用')
      expect(wrapper.find('[data-testid="website-refresh-result"]').exists()).toBe(false)
      expect(wrapper.get('[data-testid="refresh-website"]').attributes('disabled')).toBeUndefined()
    }finally{post.mockRestore()}
  })
  it('records collaboration shipment notification independently from fulfillment', async () => {
    const patch=vi.spyOn(axios,'patch').mockResolvedValue({data:{message:'已标记 1 笔订单为已通知。'}})
    const order={...baseOrder, shipment_notification_status:'未通知',shipment:{...baseOrder.shipment,tracking_number:'TRACK-1'}}
    const wrapper=mount(Show,{props:{order,audit,isCollaborationOrder:true,canManageShipmentNotifications:true}})
    const button=wrapper.findAll('button').find(b=>b.text()==='标记已通知')
    expect(button).toBeDefined()
    await button!.trigger('click')
    await flushPromises()
    expect(patch).toHaveBeenCalledWith('/orders/collaboration/shipment-notifications',{order_ids:[1],notified:true},expect.any(Object))
    expect(router.reload).toHaveBeenCalledWith(expect.objectContaining({only:['order','audit']}))
    wrapper.unmount()
    patch.mockRestore()
  })

  it('shows an explicit address sync action on parent only and posts to the parent endpoint', async () => {
    vi.stubGlobal('confirm', vi.fn().mockReturnValue(true))
    const wrapper = mount(Show, { props: { order: splitOrder, audit, canSyncChildAddresses: true, canEditOrder: true } })
    const sync = wrapper.get('[data-testid="sync-child-address"]')
    expect(sync.text()).toContain('同步收件信息到 A/B/C 子订单')
    await sync.trigger('click')
    expect(router.post).toHaveBeenCalledWith('/orders/1/address/sync-children', {}, expect.any(Object))
    wrapper.unmount()
    vi.unstubAllGlobals()
  })

  it('allows child edit of address while keeping item and financial inputs read-only', async () => {
    const child = { ...baseOrder, id: 11, order_kind: 'fulfillment_derived',
      order_kind_label: '履约衍生订单',
      fulfillment_parent: { id: 1, erp_order_id: '007-0908-c1', order_kind: 'customer', url: '/customers/orders/1' } }
    const wrapper = mount(Show, { props: { order: child, audit, canEditOrder: true, canTrashOrder: false } })
    await wrapper.get('[data-testid="order-edit"]').trigger('click')
    expect(wrapper.get('#order-section-address').find('input').exists()).toBe(true)
    expect(wrapper.get('#order-section-items').find('.ord-summary-table').exists()).toBe(true)
    expect(wrapper.find('[data-testid="move-to-trash"]').exists()).toBe(false)
    expect(wrapper.get('#order-section-order-info').find('select').exists()).toBe(false)
    wrapper.unmount()
  })

  it('allows only eligible replacement items to use the order patch with zero prices and revision', async () => {
    const child = { ...baseOrder, id: 11, order_kind: 'fulfillment_derived',
      items: [{ ...baseOrder.items[0], unit_price: '0.00' }],
      fulfillment_parent: { id: 1, erp_order_id: '007-0908-c1', order_kind: 'customer', url: '/customers/orders/1' } }
    orderFormSpies.patch.mockClear()
    orderFormSpies.transform.mockClear()
    const wrapper = mount(Show, { props: { order: child, audit, canEditOrder: true,
      canEditReplacementItems: true, replacementItemRevision: 'revision-test' } })
    await wrapper.get('[data-testid="order-edit"]').trigger('click')
    const row = wrapper.get('#order-section-items .ord-item-row')
    expect(row.find('.sku-combobox-stub').exists()).toBe(true)
    expect(row.get('input[step="0.01"]').attributes('disabled')).toBeDefined()
    await row.get('input[type="number"][min="1"]').setValue('3')
    await wrapper.findAll('button').find(b => b.text() === '保存订单')!.trigger('click')
    expect(orderFormSpies.patch).toHaveBeenLastCalledWith('/customers/orders/11', expect.any(Object))
    const transform = orderFormSpies.transform.mock.lastCall![0]
    const payload = transform({ items: [{ id: 10, sku: 'NEW-SKU', product_id: 6, quantity: 3, unit_price: '99.00' }], amendment_reason: 'exchange', order_total: '29.99' })
    expect(payload).toMatchObject({ expected_revision: 'revision-test', items: [{ sku: 'NEW-SKU', quantity: 3, unit_price: '0.00' }] })
    expect(payload).not.toHaveProperty('order_total')
    wrapper.unmount()
    orderFormSpies.patch.mockClear()
    const blocked = mount(Show, { props: { order: child, audit, canEditOrder: true, canEditReplacementItems: false } })
    await blocked.get('[data-testid="order-edit"]').trigger('click')
    expect(blocked.find('#order-section-items .sku-combobox-stub').exists()).toBe(false)
    await blocked.findAll('button').find(b => b.text() === '保存订单')!.trigger('click')
    expect(orderFormSpies.patch).toHaveBeenLastCalledWith('/orders/11/address', expect.any(Object))
  })

  it('shows saved recipient customs ID on KOL and customer orders, hiding empty IDs', () => {
    const kol = mount(Show, { props: {
      order: { ...baseOrder, order_kind: 'kol_fulfillment',
        address: { ...baseOrder.address, country: 'MX', recipient_customs_id: 'SYNTHETIC-MX-ID' } },
      audit,
    } })
    expect(kol.get('[data-testid="kol-order-customs-id"]').text()).toContain('SYNTHETIC-MX-ID')
    kol.unmount()
    const customer = mount(Show, { props: {
      order: { ...baseOrder, address: { ...baseOrder.address, country: 'MX', recipient_customs_id: 'SYNTHETIC-CUSTOMER-ID' } },
      audit,
    } })
    expect(customer.get('[data-testid="kol-order-customs-id"]').text()).toContain('SYNTHETIC-CUSTOMER-ID')
    customer.unmount()
    for (const address of [null, baseOrder.address, { ...baseOrder.address, recipient_customs_id: '' }, { ...baseOrder.address, recipient_customs_id: '  ' }]) {
      const empty = mount(Show, { props: { order: { ...baseOrder, address }, audit } })
      expect(empty.find('[data-testid="kol-order-customs-id"]').exists()).toBe(false)
      empty.unmount()
    }
  })

  beforeEach(() => {
    Element.prototype.scrollIntoView = vi.fn()
    const memory = new Map<string,string>()
    Object.defineProperty(window,'localStorage', {
      configurable:true,
      value: {
        getItem:(key:string) => memory.get(key) ?? null,
        setItem:(key:string,value:string) => { memory.set(key,String(value)) },
        removeItem:(key:string) => { memory.delete(key) },
        clear:() => { memory.clear() },
      },
    })
  })

  it('reveals trash only inside editable details and requires confirmation', async () => {
    const wrapper = mount(Show, { props: { order: baseOrder, audit, canEditOrder: true, canTrashOrder: true } })
    expect(wrapper.find('[data-testid="move-to-trash"]').exists()).toBe(false)
    const edit = wrapper.findAll('.page-header-actions button').find(btn => btn.text().includes('✍️编辑'))
    expect(edit).toBeDefined()
    await edit!.trigger('click')
    expect(wrapper.get('[data-testid="move-to-trash"]').text()).toContain('移至回收站')
    await wrapper.get('[data-testid="move-to-trash"]').trigger('click')
    expect(wrapper.get('[role="dialog"]').text()).toContain('007-0908-c1')
    const confirm = wrapper.findAll('[role="dialog"] button').find(btn => btn.text().includes('确认移至回收站'))
    await confirm!.trigger('click')
    expect(router.delete).toHaveBeenCalledWith('/orders/1/trash', expect.any(Object))
  })

  it('never reveals trash to a read-only order viewer', async () => {
    const wrapper = mount(Show, { props: { order: baseOrder, audit, canEditOrder: false, canTrashOrder: false } })
    expect(wrapper.findAll('.page-header-actions button').some(btn => btn.text().includes('✍️编辑'))).toBe(false)
    expect(wrapper.findAll('.page-header-actions button').some(btn => btn.text().includes('保存订单'))).toBe(false)
    expect(wrapper.find('[data-testid="move-to-trash"]').exists()).toBe(false)
  })
  it('renders identity strip with order number', () => {
    const wrapper = mount(Show, { props: { order: baseOrder, audit, canEditOrder: true } })
    const strip = wrapper.find('.ord-identity-strip')
    expect(strip.exists()).toBe(true)
    expect(strip.text()).toContain('007-0908-c1')
    expect(wrapper.text()).toContain('源订单号：BIZ-001')
    expect(wrapper.text()).not.toContain('INT-001')
  })

  it('shows order kind label in identity strip', () => {
    const wrapper = mount(Show, { props: { order: baseOrder, audit, canEditOrder: true } })
    expect(wrapper.find('.ord-identity-strip').text()).toContain('客户订单')
  })

  it('shows source label in identity strip', () => {
    const wrapper = mount(Show, { props: { order: baseOrder, audit, canEditOrder: true } })
    expect(wrapper.find('.ord-identity-strip').text()).toContain('手动创建')
  })

  it('shows order status label in identity strip', () => {
    const wrapper = mount(Show, { props: { order: baseOrder, audit, canEditOrder: true } })
    expect(wrapper.find('.ord-identity-strip').text()).toContain('待发货')
  })

  it('shows owner in identity strip', () => {
    const wrapper = mount(Show, { props: { order: baseOrder, audit, canEditOrder: true } })
    expect(wrapper.find('.ord-identity-strip').text()).toContain('Test Owner')
  })

  it('does not expose source or technical order numbers in view mode', () => {
    const wrapper = mount(Show, { props: { order: baseOrder, audit, canEditOrder: true } })
    expect(wrapper.find('.ord-details-disclosure').exists()).toBe(false)
    expect(wrapper.text()).toContain('007-0908-c1')
    expect(wrapper.text()).toContain('源订单号：BIZ-001')
    expect(wrapper.text()).not.toContain('INT-001')
  })

  it('renders five business cards: fulfillment, order info, address, items, note', () => {
    const wrapper = mount(Show, { props: { order: baseOrder, audit, canEditOrder: true } })
    expect(wrapper.text()).toContain('履约状态')
    expect(wrapper.text()).toContain('订单信息')
    expect(wrapper.text()).toContain('收件与地址')
    expect(wrapper.text()).toContain('订单商品')
    expect(wrapper.text()).toContain('内部备注')
  })

  it('centralizes every shipping CTA in the fulfillment status action area', () => {
    const shippedOrder = {
      ...baseOrder,
      shipment: { shipment_status: 'shipped', warehouse_id: 1, warehouse_name: '中国工厂', carrier: '4PX', service: 'SD标准挂号-带电', tracking_number: '4PX3003', shipped_at: '2026-09-01T08:00:00Z' },
    }
    const wrapper = mount(Show, { props: { order: shippedOrder, audit, canOperateLogistics: true, canCreateReplacement: true } })
    const actions = wrapper.get('[data-testid="fulfillment-actions"]')
    expect(actions.text()).toContain('重新发货')
    expect(actions.text()).toContain('新增补发')
    expect(wrapper.get('.page-header-actions').text()).not.toContain('履约发货')
    expect(wrapper.find('.ord-fulfillment-action').exists()).toBe(false)
  })

  it('keeps split fulfillment shipping and reopen CTAs out of row actions', () => {
    const wrapper = mount(Show, { props: { order: splitOrder, audit, canOperateLogistics: true, canCreateReplacement: true } })
    const actions = wrapper.get('[data-testid="fulfillment-actions"]')
    expect(actions.text()).toContain('B · 履约发货')
    expect(actions.text()).toContain('A · 重新发货')
    expect(actions.text()).toContain('新增补发')
    const rowActions = wrapper.findAll('.ord-fulfillment-row-actions').map(row => row.text()).join(' ')
    expect(rowActions).not.toContain('履约发货')
    expect(rowActions).not.toContain('重新发货')
  })

  it('allows authorized manager to reopen a shipped derived order without shipment execution access', () => {
    const derived = {
      ...baseOrder,
      fulfillment_parent: { id: 10, erp_order_id: '007-0908-c1', url: '/customers/orders/10', order_kind: 'customer' },
      fulfillment: null,
      shipment: { shipment_status: 'shipped', warehouse_id: 2, warehouse_name: '中国工厂', carrier: '4PX', service: '普通', tracking_number: 'TRACK-OLD', shipped_at: '2026-11-03T08:00:00Z' },
    }
    const wrapper = mount(Show, { props: { order: derived, audit, canOperateLogistics: false, canReopenFulfillment: true } })
    expect(wrapper.get('[data-testid="fulfillment-actions"]').text()).toContain('重新发货')
    expect(wrapper.get('[data-testid="fulfillment-actions"]').text()).not.toContain('确认发货')
  })

  it('allows a logistics operator to edit a reopened derived fulfillment from its own detail', async () => {
    const derived = {
      ...baseOrder,
      fulfillment_parent: { id: 10, erp_order_id: '007-0908-c1', url: '/customers/orders/10', order_kind: 'customer' },
      fulfillment: null,
      shipment: { shipment_status: 'pending', warehouse_id: 2, warehouse_name: '中国工厂', carrier: '4PX', service: '普通', tracking_number: null, shipped_at: null },
    }
    const wrapper = mount(Show, { props: { order: derived, audit, canOperateLogistics: true, canReopenFulfillment: true } })
    const action = wrapper.get('[data-testid="fulfillment-actions"]').findAll('button').find(btn => btn.text().includes('履约发货'))
    expect(action).toBeTruthy()
    await action!.trigger('click')
    expect(wrapper.find('.ord-shipment-form').exists()).toBe(true)
  })

  it('auto-fills USPS Priority when the selected fulfillment warehouse is in the US', async () => {
    const order = { ...baseOrder, shipment: { ...baseOrder.shipment, warehouse_id: 1, warehouse_name: '美西 MorePlus 仓' } }
    const wrapper = mount(Show, { props: {
      order,
      audit,
      canOperateLogistics: true,
      warehouses: [{ id: 1, slug: 'us-la', name: '美西 MorePlus 仓', code: 'US-LA', country_code: 'US' }],
      warehouseRouting: { 1: { carrier: 'USPS', service: 'USPS Priority Mail', carrier_service_id: 101, automatic: true } },
      carrierOptions: [{ value: 'USPS', label: 'USPS / 美国邮政', default_service_id: 101, default_service_value: 'USPS Priority Mail', services: [{ id: 101, key: 'priority_mail', value: 'USPS Priority Mail', label: 'Priority Mail / 优先件', name_en: 'Priority Mail', name_zh: '优先件' }] }],
    } })
    await wrapper.find('[data-testid="fulfillment-actions"]').findAll('button').find(btn => btn.text().includes('履约发货'))!.trigger('click')
    const selects = wrapper.find('.ord-shipment-form').findAll('select')
    expect((selects[0].element as HTMLSelectElement).value).toBe('1')
    expect((selects[1].element as HTMLSelectElement).value).toBe('USPS')
    expect((selects[2].element as HTMLSelectElement).value).toBe('USPS Priority Mail')
  })

  it('creates a carrier inline, selects it, and sets its stored default service', async () => {
    const post = vi.spyOn(axios, 'post').mockResolvedValueOnce({ data: {
      carrier: {
        value: '德邦物流', label: '德邦物流', default_service_id: 501, default_service_value: '默认',
        services: [{ id: 501, key: 'default', value: '默认', label: '默认', name_en: 'Default', name_zh: '默认' }],
      },
    } })
    try {
      const wrapper = mountShipmentReview(true, true)
      await openShipmentReview(wrapper)
      const carrier = wrapper.get('[data-testid="shipment-carrier-select"]')
      expect(carrier.find('option[value="__add_carrier__"]').exists()).toBe(true)
      await carrier.setValue('__add_carrier__')

      const create = wrapper.get('[role="dialog"][aria-label="添加物流商"]')
      await create.findAll('input')[0].setValue('德邦物流')
      await create.findAll('input')[1].setValue('Deppon Logistics')
      await create.get('form').trigger('submit')
      await flushPromises()

      expect(post).toHaveBeenCalledWith('/logistics/carriers', {
        name: '德邦物流', name_en: 'Deppon Logistics',
      }, { headers: { Accept: 'application/json' } })
      expect(wrapper.find('[role="dialog"][aria-label="添加物流商"]').exists()).toBe(false)
      expect((wrapper.get('[data-testid="shipment-carrier-select"]').element as HTMLSelectElement).value).toBe('德邦物流')
      expect((wrapper.get('[data-testid="shipment-service-select"]').element as HTMLSelectElement).value).toBe('默认')
    } finally {
      post.mockRestore()
    }
  })

  it('keeps the inline carrier form open when creation fails and hides the action from read-only users', async () => {
    const post = vi.spyOn(axios, 'post').mockRejectedValueOnce(new Error('网络暂不可用'))
    try {
      const wrapper = mountShipmentReview(true, true)
      await openShipmentReview(wrapper)
      await wrapper.get('[data-testid="shipment-carrier-select"]').setValue('__add_carrier__')
      const create = wrapper.get('[role="dialog"][aria-label="添加物流商"]')
      await create.find('input').setValue('新物流商')
      await create.get('form').trigger('submit')
      await flushPromises()
      expect(wrapper.get('[role="dialog"][aria-label="添加物流商"]').text()).toContain('网络暂不可用')
      expect((wrapper.get('[data-testid="shipment-carrier-select"]').element as HTMLSelectElement).value).toBe('USPS')
    } finally {
      post.mockRestore()
    }

    const readonly = mount(Show, { props: { order: baseOrder, audit, canOperateLogistics: false } })
    const action = readonly.find('[data-testid="fulfillment-actions"]').findAll('button')
      .find(button => button.text().includes('查看履约'))
    expect(action).toBeTruthy()
    await action!.trigger('click')
    expect(readonly.find('[data-testid="shipment-carrier-select"] option[value="__add_carrier__"]').exists()).toBe(false)
  })

  it('offers direct fulfillment execution on a pending single order', async () => {
    const wrapper = mount(Show, { props: {
      order: baseOrder,
      audit,
      canOperateLogistics: true,
      warehouses: [{ id: 1, slug: 'us-la', name: '美西 MorePlus 仓', code: 'US-LA', country_code: 'US' }],
      carrierOptions: [{ value: 'USPS', label: 'USPS / 美国邮政', default_service_id: 101, default_service_value: 'USPS Priority Mail', services: [{ id: 101, key: 'priority_mail', value: 'USPS Priority Mail', label: 'Priority Mail / 优先件', name_en: 'Priority Mail', name_zh: '优先件' }] }],
    } })
    const button = wrapper.find('[data-testid="fulfillment-actions"]').findAll('button').find(btn => btn.text().includes('履约发货'))
    expect(button).toBeTruthy()
    await button!.trigger('click')
    expect(wrapper.text()).toContain('填写物流并发货')
    expect(wrapper.find('.ord-shipment-form').exists()).toBe(true)
    expect(wrapper.text()).toContain('异常和缺货为真实核心状态')
  })

  it('offers fulfillment execution per pending split segment without changing shipped siblings', async () => {
    const wrapper = mount(Show, { props: {
      order: splitOrder,
      audit,
      canOperateLogistics: true,
      warehouses: [
        { id: 1, slug: 'us-la', name: '美西 MorePlus 仓', code: 'US-LA', country_code: 'US' },
        { id: 2, slug: 'factory', name: '国内工厂', code: 'FACTORY', country_code: 'CN' },
      ],
      carrierOptions: [{ value: '4PX', label: '4PX / 速达', default_service_id: 201, default_service_value: 'SD经济挂号-带电', services: [{ id: 201, key: 'sd_economy_registered_battery', value: 'SD经济挂号-带电', label: 'Economy Registered - Battery / SD经济挂号-带电', name_en: 'Economy Registered - Battery', name_zh: 'SD经济挂号-带电' }] }, { value: 'USPS', label: 'USPS / 美国邮政', default_service_id: 101, default_service_value: 'USPS Priority Mail', services: [{ id: 101, key: 'priority_mail', value: 'USPS Priority Mail', label: 'Priority Mail / 优先件', name_en: 'Priority Mail', name_zh: '优先件' }] }],
    } })
    const shipButtons = wrapper.find('[data-testid="fulfillment-actions"]').findAll('button').filter(btn => btn.text().includes('履约发货'))
    expect(shipButtons).toHaveLength(1)
    expect(wrapper.findAll('button').some(btn => btn.text().includes('重新发货'))).toBe(true)
    await shipButtons[0].trigger('click')
    expect(wrapper.text()).toContain('B · 007-0908-c1B')
    const carrier = wrapper.find('.ord-shipment-form select:nth-of-type(2)')
    expect(wrapper.find('.ord-shipment-form').exists()).toBe(true)
    expect(wrapper.html()).toContain('4PX')
  })

  it('blocks confirmation for order 7865 style: no persisted shipment, even after selecting US-SM', async () => {
    const post = vi.spyOn(axios, 'post')
    try {
      const wrapper = mountShipmentReview(false, false)
      const dialog = await openShipmentReview(wrapper)
      expect(dialog.text()).toContain('待分仓')
      await dialog.get('.ord-shipment-form select').setValue('3')
      expect(dialog.text()).toContain('待分仓')
      const confirm = dialog.findAll('button').find(button => button.text().includes('确认发货'))!
      expect(confirm.attributes('disabled')).toBeDefined()
      await confirm.trigger('click')
      expect(post).not.toHaveBeenCalled()
      wrapper.unmount()
    } finally { post.mockRestore() }
  })

  it('shows waiting Dede review for a persisted US-SM allocation and blocks confirmation', async () => {
    const post = vi.spyOn(axios, 'post')
    try {
      const wrapper = mountShipmentReview(true, false)
      const dialog = await openShipmentReview(wrapper)
      expect(dialog.text()).toContain('等待 Dede 审核')
      expect(dialog.findAll('button').find(button => button.text().includes('确认发货'))!.attributes('disabled')).toBeDefined()
      expect(post).not.toHaveBeenCalled()
      wrapper.unmount()
    } finally { post.mockRestore() }
  })

  it('preserves the shipping dialog and shows the exact 409 reason in Chinese', async () => {
    const rejection = Object.assign(new Error('Conflict'), {
      isAxiosError: true, response: { status: 409, data: { message: '当前海外仓订单尚未通过 Dede 审核，禁止确认发货' } },
    })
    const post = vi.spyOn(axios, 'post').mockRejectedValueOnce(rejection)
    try {
      const wrapper = mountShipmentReview(true, true)
      const dialog = await openShipmentReview(wrapper)
      const confirm = dialog.findAll('button').find(button => button.text().includes('确认发货'))!
      expect(confirm.attributes('disabled')).toBeUndefined()
      await confirm.trigger('click')
      await flushPromises()
      expect(post).toHaveBeenCalledWith('/logistics/orders/1/ship', expect.any(Object),
        { headers: { Accept: 'application/json' } })
      expect(dialog.get('.ord-shipment-error[role="alert"]').text()).toContain('当前海外仓订单尚未通过 Dede 审核')
      expect(wrapper.find('[role="dialog"][aria-label="填写物流并发货"]').exists()).toBe(true)
      wrapper.unmount()
    } finally { post.mockRestore() }
  })

  it('allows approved US-SM confirmation and reloads the order after success', async () => {
    const post = vi.spyOn(axios, 'post').mockResolvedValueOnce({ status: 200, data: {} })
    try {
      const wrapper = mountShipmentReview(true, true)
      const dialog = await openShipmentReview(wrapper)
      await dialog.findAll('button').find(button => button.text().includes('确认发货'))!.trigger('click')
      await flushPromises()
      expect(post).toHaveBeenCalledTimes(1)
      expect(router.reload).toHaveBeenCalledWith()
      expect(wrapper.find('[role="dialog"][aria-label="填写物流并发货"]').exists()).toBe(false)
      wrapper.unmount()
    } finally { post.mockRestore() }
  })

  it('allows only the pending sibling to adjust warehouse after another segment has shipped', async () => {
    const allocationUi = {
      status: 'submitted' as const,
      can_operate: false,
      can_reallocate: false,
      can_partial_reallocate: true,
      logistics_started: true,
      requires_full_flow: false,
      selectable_warehouse_ids: [1, 2, 3],
      recommended_warehouse_ids: {},
      selected_warehouse_ids: {},
      recommended_plan_key: null,
      can_use_recommendation: false,
      full_allocation_url: '/logistics/wait-stock',
    }
    const wrapper = mount(Show, { props: {
      order: splitOrder,
      audit,
      allocationUi,
      warehouses: [
        { id: 1, slug: 'us-la', name: '美西 MorePlus 仓', code: 'US-LA', country_code: 'US' },
        { id: 2, slug: 'factory', name: '国内工厂', code: 'FACTORY', country_code: 'CN' },
        { id: 3, slug: 'us-ny', name: '美东纽约仓', code: 'US-NY', country_code: 'US' },
      ],
    } })
    const adjustButtons = wrapper.findAll('button').filter(btn => btn.text().includes('调整分仓'))
    expect(adjustButtons).toHaveLength(1)
    await adjustButtons[0].trigger('click')
    expect(wrapper.text()).toContain('调整 B 分仓')
    expect(wrapper.text()).toContain('已经发货的 A/B/C 不会被改动')
    expect(wrapper.text()).toContain('美东纽约仓')
    expect(wrapper.find('[role="dialog"][aria-label="调整未发货履约分仓"]').exists()).toBe(true)
  })

  it('asks before changing an unshipped fulfillment segment to an inventory-unknown warehouse', async () => {
    const allocationUi = {
      status: 'submitted' as const, can_operate: false, can_reallocate: false,
      can_partial_reallocate: true, logistics_started: true, requires_full_flow: false,
      selectable_warehouse_ids: [1, 2, 3],
      recommended_warehouse_ids: {}, selected_warehouse_ids: {},
      recommended_plan_key: null, can_use_recommendation: false, full_allocation_url: '/logistics/wait-stock',
    }
    const wrapper = mount(Show, { props: {
      order: splitOrder, audit, allocationUi,
      warehouses: [
        { id: 1, slug: 'us-la', name: '美西 MorePlus 仓', code: 'US-LA', country_code: 'US' },
        { id: 2, slug: 'factory', name: '国内工厂', code: 'FACTORY', country_code: 'CN' },
        { id: 3, slug: 'us-ny', name: '美东纽约仓', code: 'US-NY', country_code: 'US' },
      ],
    }, attachTo: document.body })
    const adjust = wrapper.findAll('button').find(button => button.text() === '调整分仓')
    await adjust!.trigger('click')
    await wrapper.get('[aria-label="调整未发货履约分仓"] select').setValue(3)
    const callsBefore = vi.mocked(router.post).mock.calls.length
    await wrapper.findAll('button').find(button => button.text() === '确认调整分仓')!.trigger('click')
    expect(document.body.textContent).toContain('所选仓库库存不足或未知')
    expect(vi.mocked(router.post).mock.calls.length).toBe(callsBefore)
    ;(document.body.querySelector('.stock-exception-confirm') as HTMLButtonElement).click()
    await nextTick()
    expect(router.post).toHaveBeenCalledWith('/logistics/orders/12/reallocate-pending-fulfillment', {
      warehouse_id: 3, note: null, stock_exception_acknowledged: true,
    }, expect.any(Object))
    wrapper.unmount()
  })

  it('renders split fulfillment aggregation from child shipments instead of the empty parent shipment', () => {
    const wrapper = mount(Show, { props: { order: splitOrder, audit } })
    expect(wrapper.text()).toContain('已拆分 · 2 个履约单')
    expect(wrapper.text()).toContain('部分发货')
    expect(wrapper.text()).toContain('1/2 已进入物流')
    expect(wrapper.text()).toContain('007-0908-c1A')
    expect(wrapper.text()).toContain('美西 MorePlus 仓')
    expect(wrapper.text()).toContain('USPS')
    expect(wrapper.text()).toContain('TRACK-A')
    expect(wrapper.text()).toContain('007-0908-c1B')
    expect(wrapper.text()).toContain('国内工厂')
    expect(wrapper.text()).toContain('待发货')
    expect(wrapper.find('.ord-fulfillment-table').exists()).toBe(true)
    expect(wrapper.find('.ord-inventory-card').exists()).toBe(false)
    expect(wrapper.text()).not.toContain('库存分布')
  })

  it('does not introduce a delete action', () => {
    const wrapper = mount(Show, { props: { order: baseOrder, audit, canEditOrder: true } })
    expect(wrapper.text()).not.toContain('删除订单')
    expect(wrapper.text()).not.toContain('Danger Zone')
  })

  it('shows 返回列表 link for customers', () => {
    const wrapper = mount(Show, { props: { order: baseOrder, audit, canEditOrder: true } })
    expect(wrapper.find('a[href="/customers/orders"]').exists()).toBe(true)
  })

  it('shows 返回列表 link for kol', () => {
    const wrapper = mount(Show, { props: { order: kolOrder, audit } })
    expect(wrapper.find('a[href="/kol/orders"]').exists()).toBe(true)
  })

  it('shows 履约发货 only inside the fulfillment action area for an authorized pending order', () => {
    const wrapper = mount(Show, { props: { order: baseOrder, audit, canOperateLogistics: true } })
    const actions = wrapper.get('[data-testid="fulfillment-actions"]')
    expect(actions.text()).toContain('履约发货')
    expect(wrapper.find('a[href="/logistics/pending?order_id=1"]').exists()).toBe(false)
    expect(wrapper.get('.page-header-actions').text()).not.toContain('履约发货')
  })

  it('shows centralized read-only fulfillment access without logistics execution authority', () => {
    const wrapper = mount(Show, { props: { order: baseOrder, audit, canOperateLogistics: false } })
    const actions = wrapper.get('[data-testid="fulfillment-actions"]')
    expect(actions.text()).toContain('查看履约')
    expect(actions.text()).not.toContain('履约发货')
    expect(wrapper.find('a[href="/logistics/pending?order_id=1"]').exists()).toBe(false)
  })

  it('shows procurement creation only for a stockout order without a linked procurement order', () => {
    const wrapper = mount(Show, { props: { order: { ...baseOrder, operational_markers: ['stockout'] }, audit, canCreateProcurement: true } })
    expect(wrapper.find('a[href="/purchase/orders/from-order/1/create"]').text()).toBe('创建采购订单')
    expect(wrapper.find('.page-header-actions').text()).not.toContain('查看采购订单')
  })

  it('replaces procurement creation with the linked procurement action', () => {
    const wrapper = mount(Show, { props: { order: { ...baseOrder, operational_markers: ['stockout'], procurement_order: { id: 4, procurement_number: 'PO-20260904-0001' } }, audit, canCreateProcurement: true } })
    expect(wrapper.find('a[href="/purchase/orders/from-order/1/create"]').exists()).toBe(false)
    expect(wrapper.find('a[href="/purchase/orders/4"]').text()).toContain('PO-20260904-0001')
  })

  it('does not show procurement creation for a non-stockout order', () => {
    const wrapper = mount(Show, { props: { order: baseOrder, audit, canCreateProcurement: false } })
    expect(wrapper.find('a[href="/purchase/orders/from-order/1/create"]').exists()).toBe(false)
  })

  // View Mode tests
  it('shows ISO currency beside every item unit price', () => {
    const eurOrder = { ...baseOrder, currency: 'EUR', items: [{ ...baseOrder.items[0], unit_price: '29.00' }] }
    const wrapper = mount(Show, { props: { order: eurOrder, audit, canEditOrder: true } })
    expect(wrapper.get('[aria-label="订单信息摘要"]').text()).toContain('币种EUR')
    expect(wrapper.text()).toContain('EUR 29.00')
  })

  it('Edit Mode exposes the canonical order currency selector', async () => {
    const eurOrder = { ...baseOrder, currency: 'EUR' }
    const wrapper = mount(Show, { props: { order: eurOrder, audit, canEditOrder: true } })
    const editBtn = wrapper.findAll('button[type="button"]').find(b => b.text() === '✍️编辑')
    await editBtn!.trigger('click')
    const selects = wrapper.findAll('select')
    expect(selects.some(select => (select.element as HTMLSelectElement).value === 'EUR')).toBe(true)
    expect(wrapper.text()).toContain('单价（EUR）')
  })

  it('allows Woo unit prices and an independent order total to be edited', async () => {
    const order = { ...baseOrder, source_type: 'woocommerce', order_total: '45.00' }
    const wrapper = mount(Show, { props: { order, audit, canEditOrder: true } })
    expect(wrapper.text()).toContain('USD 45.00')
    await wrapper.findAll('button[type="button"]').find(b => b.text() === '✍️编辑')!.trigger('click')
    const price = wrapper.get('#order-section-items input[step="0.01"]:not(#order-total)')
    const total = wrapper.get('#order-total')
    expect(price.attributes('readonly')).toBeUndefined()
    expect(total.attributes('readonly')).toBeUndefined()
    expect((total.element as HTMLInputElement).value).toBe('45.00')
    await total.setValue('30.00')
    expect(Number((total.element as HTMLInputElement).value)).toBe(30)
    expect(wrapper.text()).not.toContain('商品金额合计不变')
  })

  it('defaults to View Mode: no active submit button', () => {
    const wrapper = mount(Show, { props: { order: baseOrder, audit, canEditOrder: true } })
    expect(wrapper.find('button[type="submit"]').exists()).toBe(false)
  })

  it('defaults to View Mode: ✍️编辑 button is visible', () => {
    const wrapper = mount(Show, { props: { order: baseOrder, audit, canEditOrder: true } })
    const editBtn = wrapper.findAll('button[type="button"]').find(b => b.text() === '✍️编辑')
    expect(editBtn).toBeTruthy()
  })

  it('defaults to View Mode: no active date input', () => {
    const wrapper = mount(Show, { props: { order: baseOrder, audit, canEditOrder: true } })
    expect(wrapper.find('input[type="date"]').exists()).toBe(false)
  })

  it('defaults to View Mode: no active textarea for note', () => {
    const wrapper = mount(Show, { props: { order: baseOrder, audit, canEditOrder: true } })
    expect(wrapper.find('textarea').exists()).toBe(false)
  })

  it('defaults to View Mode: no SKU combobox visible', () => {
    const wrapper = mount(Show, { props: { order: baseOrder, audit, canEditOrder: true } })
    expect(wrapper.find('.sku-combobox-stub').exists()).toBe(false)
  })

  it('defaults to View Mode: 保存订单 action not shown', () => {
    const wrapper = mount(Show, { props: { order: baseOrder, audit, canEditOrder: true } })
    expect(wrapper.text()).not.toContain('保存订单')
  })

  // Edit Mode tests
  it('clicking ✍️编辑 enters Edit Mode: shows 保存订单 and 取消编辑', async () => {
    const wrapper = mount(Show, { props: { order: baseOrder, audit, canEditOrder: true } })
    const editBtn = wrapper.findAll('button[type="button"]').find(b => b.text() === '✍️编辑')
    await editBtn!.trigger('click')
    expect(wrapper.text()).toContain('保存订单')
    expect(wrapper.text()).toContain('取消编辑')
  })

  it('Edit Mode shows date input', async () => {
    const wrapper = mount(Show, { props: { order: baseOrder, audit, canEditOrder: true } })
    const editBtn = wrapper.findAll('button[type="button"]').find(b => b.text() === '✍️编辑')
    await editBtn!.trigger('click')
    expect(wrapper.find('input[type="date"]').exists()).toBe(true)
  })

  it('keeps legacy note read-only while providing independent append for permitted viewers', async () => {
    const wrapper = mount(Show, { props: { order: baseOrder, audit, canEditOrder: true, canAppendOrderNote: true } })
    expect(wrapper.find('#order-note-draft').exists()).toBe(true)
    const editBtn = wrapper.findAll('button[type="button"]').find(b => b.text() === '✍️编辑')
    await editBtn!.trigger('click')
    expect(wrapper.find('#order-note-draft').exists()).toBe(true)
    expect(wrapper.find('textarea[placeholder="可选"]').exists()).toBe(false)
  })

  it('Edit Mode shows SKU combobox for items', async () => {
    const wrapper = mount(Show, { props: { order: baseOrder, audit, canEditOrder: true } })
    const editBtn = wrapper.findAll('button[type="button"]').find(b => b.text() === '✍️编辑')
    await editBtn!.trigger('click')
    expect(wrapper.find('.sku-combobox-stub').exists()).toBe(true)
  })

  it('clicking 取消编辑 returns to View Mode', async () => {
    const wrapper = mount(Show, { props: { order: baseOrder, audit, canEditOrder: true } })
    const editBtn = wrapper.findAll('button[type="button"]').find(b => b.text() === '✍️编辑')
    await editBtn!.trigger('click')
    const cancelBtn = wrapper.findAll('button[type="button"]').find(b => b.text() === '取消编辑')
    await cancelBtn!.trigger('click')
    expect(wrapper.find('input[type="date"]').exists()).toBe(false)
    expect(wrapper.text()).not.toContain('保存订单')
    const editBtnAgain = wrapper.findAll('button[type="button"]').find(b => b.text() === '✍️编辑')
    expect(editBtnAgain).toBeTruthy()
  })

  it('renders explicit operational markers without replacing order status', async () => {
    const marked = { ...baseOrder, operational_markers: ['exception'],
      workflow_status_projection: { code: 'exception', en: 'Exception', zh: '异常', color: 'red', source: 'canonical_projection' } }
    const wrapper = mount(Show, { props: { order: marked, audit, canMarkOperational: true } })
    expect(wrapper.text()).toContain('辅助标记')
    expect(wrapper.text()).toContain('✓ 异常')
    expect(wrapper.text()).toContain('待发货')
  })

  it('routes factory stockout shortcut through the same audited core-status HTTP action', async () => {
    vi.mocked(router.post).mockClear()
    const patch = vi.spyOn(axios, 'patch').mockResolvedValueOnce({ data: { workflow_status: { code:'out_of_stock' } } })
    const derived={...baseOrder, order_kind:'fulfillment_derived', operational_markers:[]}
    const wrapper=mount(Show,{props:{order:derived,audit,canMarkOperational:false,
      isDomesticFactory:true,canMarkDomesticStockout:true}})
    const stock=wrapper.findAll('.ord-marker-row button').find(b=>b.text()==='缺货')!
    expect(stock).toBeTruthy()
    expect(stock.attributes('disabled')).toBeUndefined()
    expect(wrapper.findAll('.ord-marker-row button').find(b=>b.text()==='异常')?.attributes('disabled')).toBeDefined()
    await stock.trigger('click')
    await flushPromises()
    expect(patch).toHaveBeenCalledWith('/orders/1/workflow-status', {
      workflow_status: 'out_of_stock', expected_workflow_revision: 0,
    })
    expect(router.post).not.toHaveBeenCalled()

    const blocked=mount(Show,{props:{order:derived,audit,canMarkOperational:false,
      isDomesticFactory:true,canMarkDomesticStockout:false}})
    expect(blocked.findAll('.ord-marker-row button').find(b=>b.text()==='缺货')?.attributes('disabled')).toBeDefined()
    patch.mockRestore()
  })

  it('shows canonical domestic stockout as active and requires restock from stockout workbench', async () => {
    vi.mocked(router.post).mockClear()
    const stockout={...baseOrder, operational_markers:['domestic_stockout']}
    const wrapper=mount(Show,{props:{order:stockout,audit,
      isDomesticFactory:true,canMarkDomesticStockout:true}})
    const btn=wrapper.findAll('.ord-marker-row button').find(b=>b.text().includes('缺货'))!
    expect(btn.text()).toBe('✓ 缺货')
    expect(btn.attributes('disabled')).toBeDefined()
    await btn.trigger('click')
    expect(router.post).not.toHaveBeenCalled()

    const patch = vi.spyOn(axios, 'patch').mockResolvedValueOnce({ data: { workflow_status: { code:'out_of_stock' } } })
    const overseas=mount(Show,{props:{order:baseOrder,audit,canMarkOperational:true,isDomesticFactory:false}})
    const stock=overseas.findAll('.ord-marker-row button').find(b=>b.text()==='缺货')!
    await stock.trigger('click')
    await flushPromises()
    expect(patch).toHaveBeenCalledWith('/orders/1/workflow-status', {
      workflow_status: 'out_of_stock', expected_workflow_revision: 0,
    })
    patch.mockRestore()
  })

  // Immutable identity always read-only
  it('immutable identity fields are displayed as text, without disabled inputs in View Mode', () => {
    const wrapper = mount(Show, { props: { order: baseOrder, audit, canEditOrder: true } })
    const summary = wrapper.get('[aria-label="订单信息摘要"]')
    expect(summary.findAll('input[disabled]')).toHaveLength(0)
    expect(summary.text()).toContain('007-0908-c1')
    expect(summary.text()).toContain('客户订单')
    expect(summary.text()).toContain('手动创建')
    expect(summary.text()).toContain('Test Owner')
  })

  it('identity fields remain immutable in Edit Mode (disabled inputs)', async () => {
    const wrapper = mount(Show, { props: { order: baseOrder, audit, canEditOrder: true } })
    const editBtn = wrapper.findAll('button[type="button"]').find(b => b.text() === '✍️编辑')
    await editBtn!.trigger('click')
    const disabledInputs = wrapper.findAll('input[disabled]')
    const values = disabledInputs.map(i => (i.element as HTMLInputElement).value)
    expect(values).toContain('007-0908-c1')
    expect(values).toContain('客户订单')
    expect(values).toContain('手动创建')
    expect(values).toContain('Test Owner')
  })

  // ERP V2 VI contract
  it('uses erp-form-page outer container', () => {
    const wrapper = mount(Show, { props: { order: baseOrder, audit, canEditOrder: true } })
    expect(wrapper.find('.erp-form-page').exists()).toBe(true)
  })

  it('uses erp-form-card for section cards', () => {
    const wrapper = mount(Show, { props: { order: baseOrder, audit, canEditOrder: true } })
    const cards = wrapper.findAll('.erp-form-card')
    expect(cards.length).toBeGreaterThanOrEqual(5)
  })

  it('uses canonical erp-form-label only when entering the editable form', async () => {
    const wrapper = mount(Show, { props: { order: baseOrder, audit, canEditOrder: true } })
    await wrapper.findAll('.page-header-actions button').find(b => b.text() === '✍️编辑')!.trigger('click')
    expect(wrapper.find('.erp-form-label').exists()).toBe(true)
    expect(wrapper.find('.mvp-label').exists()).toBe(false)
  })

  it('uses erp-btn — no mvp-button class', () => {
    const wrapper = mount(Show, { props: { order: baseOrder, audit, canEditOrder: true } })
    expect(wrapper.find('.erp-btn').exists()).toBe(true)
    expect(wrapper.find('.mvp-button').exists()).toBe(false)
  })

  it('View Mode uses plain text summaries, no faux input boxes or form controls', () => {
    const wrapper = mount(Show, { props: { order: baseOrder, audit, canEditOrder: true } })
    expect(wrapper.get('.erp-form-page').classes()).toContain('ord-view-mode')
    expect(wrapper.findAll('.erp-readonly-input')).toHaveLength(0)
    for (const id of ['order-info', 'address', 'items', 'notes']) {
      const card = wrapper.get('#order-section-' + id)
      expect(card.findAll('input, textarea, select')).toHaveLength(0)
    }
    expect(wrapper.get('[aria-label="订单信息摘要"]').text()).toContain('USD')
    expect(wrapper.get('[aria-label="收件地址摘要"]').text()).toContain('100 Main St')
    expect(wrapper.get('[aria-label="订单商品摘要"]').text()).toContain('SKU-001')
  })

  it('Edit Mode shows erp-input controls — no mvp-input class', async () => {
    const wrapper = mount(Show, { props: { order: baseOrder, audit, canEditOrder: true } })
    const editBtn = wrapper.findAll('button[type="button"]').find(b => b.text() === '✍️编辑')
    await editBtn!.trigger('click')
    expect(wrapper.find('.mvp-input').exists()).toBe(false)
    expect(wrapper.findAll('.erp-input').length).toBeGreaterThan(0)
  })

  it('switches between condensed summary and editable order fields with cancel restoring original values', async () => {
    const wrapper = mount(Show, { props: { order: baseOrder, audit, canEditOrder: true } })
    const edit = wrapper.findAll('.page-header-actions button').find(b => b.text() === '✍️编辑')
    expect(wrapper.find('.ord-summary-table').exists()).toBe(true)
    await edit!.trigger('click')
    expect(wrapper.get('.erp-form-page').classes()).toContain('ord-edit-mode')
    expect(wrapper.find('.ord-summary-table').exists()).toBe(false)
    expect(wrapper.find('.ord-item-row').exists()).toBe(true)
    const recipient = wrapper.get('#order-section-address input')
    await recipient.setValue('Edited, not saved')
    await wrapper.findAll('.page-header-actions button').find(b => b.text() === '取消编辑')!.trigger('click')
    expect(wrapper.find('.ord-summary-table').exists()).toBe(true)
    expect(wrapper.get('[aria-label="收件地址摘要"]').text()).toContain('Test Recipient')
    expect(wrapper.get('[aria-label="收件地址摘要"]').text()).not.toContain('Edited, not saved')
    await wrapper.findAll('.page-header-actions button').find(b => b.text() === '✍️编辑')!.trigger('click')
    expect((wrapper.get('#order-section-address input').element as HTMLInputElement).value).toBe('Test Recipient')
    wrapper.unmount()
  })

  it('shows the canonical customer email beside the address, placeholders and existing controls', () => {
    const order = {...baseOrder, customer_email:'buyer@example.invalid'}
    const wrapper = mount(Show,{props:{order,audit,canRefreshWebsite:true}})
    const email = wrapper.get('[data-testid="customer-detail-email"]')
    expect(email.get('dt').text()).toBe('邮箱')
    expect(email.get('dd').text()).toBe('buyer@example.invalid')
    expect(email.element.previousElementSibling?.textContent).toContain('详细地址')
    expect(email.element.previousElementSibling?.classList.contains('ord-summary-field-address')).toBe(true)
    expect(wrapper.get('[data-testid="refresh-website"]').text()).toBe('更新网站信息')
    expect(wrapper.get('[data-testid="copy-recipient-address"]').text()).toBe('一键复制')
    const missing = mount(Show,{props:{order:baseOrder,audit}})
    expect(missing.get('[data-testid="customer-detail-email"] dd').text()).toBe('—')
    const blank = mount(Show,{props:{order:{...baseOrder,customer_email:'  '},audit}})
    expect(blank.get('[data-testid="customer-detail-email"] dd').text()).toBe('—')
    const kol = mount(Show,{props:{order:{...kolOrder,customer_email:'not-for-kol@example.invalid'},audit}})
    expect(kol.find('[data-testid="customer-detail-email"]').exists()).toBe(false)
  })

  it('shows every order address attribute and item in View Mode without faking a payment total', () => {
    const order = { ...baseOrder, address: { ...baseOrder.address, address_line_2: 'Unit 5' },
      items: [baseOrder.items[0], { ...baseOrder.items[0], id: 11, sku: 'SKU-002', quantity: 1 }] }
    const wrapper = mount(Show, { props: { order, audit } })
    expect(wrapper.get('[aria-label="收件地址摘要"]').text()).toContain('100 Main St, Unit 5')
    expect(wrapper.get('[aria-label="收件地址摘要"]').text()).toContain('90001')
    expect(wrapper.get('[aria-label="订单商品摘要"]').findAll('tbody tr')).toHaveLength(2)
    expect(wrapper.get('[aria-label="订单商品摘要"]').text()).not.toContain('已付款金额')
  })

  // Fulfillment and audit
  it('shows fulfillment status in fulfillment card', () => {
    const wrapper = mount(Show, { props: { order: baseOrder, audit, canEditOrder: true } })
    expect(wrapper.text()).toContain('待发货')
  })

  it('shows reopen button when tracking number is present and logistics execution is allowed', () => {
    const orderWithTracking = {
      ...baseOrder,
      shipment: { shipment_status: 'shipped', carrier: 'DHL', tracking_number: 'TRACK123', shipped_at: null },
    }
    const wrapper = mount(Show, { props: { order: orderWithTracking, audit, canOperateLogistics: true } })
    const reopenBtn = wrapper.find('[data-testid="fulfillment-actions"]').findAll('button').find(b => b.text().includes('重新发货'))
    expect(reopenBtn).toBeTruthy()
  })

  it('does not show reopen button without tracking number', () => {
    const wrapper = mount(Show, { props: { order: baseOrder, audit, canEditOrder: true } })
    const reopenBtn = wrapper.find('[data-testid="fulfillment-actions"]').findAll('button').find(b => b.text().includes('重新发货'))
    expect(reopenBtn).toBeFalsy()
  })

  it('shows audit log section', () => {
    const wrapper = mount(Show, { props: { order: baseOrder, audit, canEditOrder: true } })
    expect(wrapper.text()).toContain('操作记录')
    expect(wrapper.get('.ord-audit-list').text()).toContain('创建订单')
    expect(wrapper.get('.ord-audit-list').text()).toContain('2026-08-25 18:00:00')
    expect(wrapper.get('.ord-audit-list').text()).toContain('未知账号（ID：1）')
  })

  it('shows address fields labels', () => {
    const wrapper = mount(Show, { props: { order: baseOrder, audit, canEditOrder: true } })
    expect(wrapper.text()).toContain('收件人')
    expect(wrapper.text()).toContain('联系电话')
  })

  it('existing item product_id preserved for existing order items', () => {
    const wrapper = mount(Show, { props: { order: baseOrder, audit, canEditOrder: true } })
    // item.product_id = 5 from baseOrder — shown in SKU field (view mode shows SKU text)
    expect(wrapper.text()).toContain('SKU-001')
  })

  it('uses the inventory matrix itself as the pending warehouse selector', async () => {
    const inventoryAvailability = {
      5: [
        { warehouse_id: 1, warehouse_slug: 'us-la', warehouse_name: '美西 MorePlus 仓', inventory_state: 'confirmed', can_auto_allocate: true, quantity_on_hand: 8, quantity_reserved: 1, quantity_available: 7 },
        { warehouse_id: 2, warehouse_slug: 'us-ny', warehouse_name: '美东纽约仓', inventory_state: 'confirmed', can_auto_allocate: true, quantity_on_hand: 4, quantity_reserved: 0, quantity_available: 4 },
      ],
    }
    const allocationUi = {
      status: 'pending' as const, can_operate: true, requires_full_flow: false,
      selectable_warehouse_ids: [1, 2], recommended_warehouse_ids: { 10: 1 }, selected_warehouse_ids: { 10: null },
      recommended_plan_key: 'plan-us-la', can_use_recommendation: true, full_allocation_url: '/logistics/wait-stock',
    }
    const wrapper = mount(Show, { props: { order: baseOrder, audit, inventoryAvailability, allocationUi } })
    const choices = wrapper.findAll('input[type="radio"][name="allocation-10"]')
    expect(choices).toHaveLength(2)
    expect((choices[0].element as HTMLInputElement).checked).toBe(true)
    expect(wrapper.text()).toContain('推荐')
    await vi.waitFor(()=>expect(wrapper.text()).toContain('确认费用并分仓'))

    await choices[1].trigger('change')
    await vi.waitFor(()=>expect(wrapper.text()).toContain('确认费用并分仓'))
    const confirm = wrapper.findAll('button[type="button"]').find(button => button.text() === '确认费用并分仓')
    await confirm!.trigger('click')
    expect(router.post).toHaveBeenCalledWith('/logistics/orders/1/fulfillment-allocation/quick', {
      assignments: [{ order_item_id: 10, warehouse_id: 2 }],
      stock_exception_acknowledged: false,
      cost_confirmation:'a'.repeat(64),
    }, expect.any(Object))
    const submitOptions = vi.mocked(router.post).mock.lastCall?.[2] as { onError: (errors: Record<string, string>) => void }
    submitOptions.onError({ assignments: '发货仓 US-LA 尚未启用' })
    await nextTick()
    expect(wrapper.get('[role="alert"]').text()).toContain('发货仓 US-LA 尚未启用')
    await choices[0].trigger('change')
    expect(wrapper.find('[role="alert"]').exists()).toBe(false)
  })

  it('requires explicit confirmation before allocating an out-of-stock warehouse', async () => {
    const availability = { 5: [{
      warehouse_id: 2, warehouse_slug: 'us-ny', warehouse_name: '美东纽约仓',
      inventory_state: 'confirmed', can_auto_allocate: true,
      quantity_on_hand: 0, quantity_reserved: 0, quantity_available: 0,
    }] }
    const allocationUi = {
      status: 'pending' as const, can_operate: true, requires_full_flow: false,
      selectable_warehouse_ids: [2], recommended_warehouse_ids: { 10: null }, selected_warehouse_ids: { 10: null },
      recommended_plan_key: null, can_use_recommendation: false, full_allocation_url: '/logistics/wait-stock',
    }
    const wrapper = mount(Show, { props: { order: baseOrder, audit, inventoryAvailability: availability, allocationUi, warehouses: [{ id: 2, slug: 'us-ny', name: '美东纽约仓', code: 'US-NY', country_code: 'US' }] }, attachTo: document.body })
    await wrapper.get('input[type="radio"][name="allocation-10"]').trigger('change')
    await vi.waitFor(()=>expect(wrapper.text()).toContain('确认费用并分仓'))
    const submit = wrapper.findAll('button').find(button => button.text() === '确认费用并分仓')
    const callsBefore = vi.mocked(router.post).mock.calls.length
    await submit!.trigger('click')
    expect(document.body.textContent).toContain('所选仓库库存不足或未知')
    expect(router.post).toHaveBeenCalledTimes(callsBefore)
    ;(document.body.querySelector('.stock-exception-confirm') as HTMLButtonElement).click()
    await nextTick()
    expect(router.post).toHaveBeenCalledWith('/logistics/orders/1/fulfillment-allocation/quick', {
      assignments: [{ order_item_id: 10, warehouse_id: 2 }],
      stock_exception_acknowledged: true,
      cost_confirmation:'a'.repeat(64),
    }, expect.any(Object))
    expect(document.body.textContent).toContain('提交中…')
    const options = vi.mocked(router.post).mock.lastCall?.[2] as { onSuccess: () => void }
    options.onSuccess()
    await nextTick()
    expect(document.body.textContent).not.toContain('确认仍要分仓')
    wrapper.unmount()
  })

  it('shows the original source order number and latest synchronized website status in the identity strip', () => {
    const wrapper = mount(Show, { props: { order: { ...baseOrder, source_type: 'woocommerce', external_order_number: '40414', source_order_status: 'processing', source_order_status_modified_at: '2026-11-09T08:30:00+00:00' }, audit } })
    expect(wrapper.get('[data-testid="source-order-number"]').text()).toContain('40414')
    expect(wrapper.get('[data-testid="source-order-status"]').text()).toContain('processing')
    expect(wrapper.get('[data-testid="source-order-status"]').attributes('title')).toContain('2026-11-09')
    wrapper.unmount()
  })

  it('keeps stock acknowledgement open and explains an allocation eligibility preflight block', async () => {
    const availability = { 5: [{
      warehouse_id: 2, warehouse_slug: 'us-ny', warehouse_name: '美东纽约仓',
      inventory_state: 'confirmed', can_auto_allocate: true,
      quantity_on_hand: 0, quantity_reserved: 0, quantity_available: 0,
    }] }
    const allocationUi = {
      status: 'pending' as const, can_operate: false, requires_full_flow: false,
      selectable_warehouse_ids: [2], recommended_warehouse_ids: { 10: null }, selected_warehouse_ids: { 10: 2 },
      recommended_plan_key: null, can_use_recommendation: false, full_allocation_url: '/logistics/wait-stock',
    }
    const wrapper = mount(Show, { props: { order: baseOrder, audit, inventoryAvailability: availability, allocationUi, warehouses: [{ id: 2, slug: 'us-ny', name: '美东纽约仓', code: 'US-NY', country_code: 'US' }] }, attachTo: document.body })
    const before = vi.mocked(router.post).mock.calls.length
    await wrapper.findAll('button').find(button => button.text() === '确认分仓')!.trigger('click')
    expect(document.body.textContent).toContain('所选仓库库存不足或未知')
    ;(document.body.querySelector('.stock-exception-confirm') as HTMLButtonElement).click()
    await nextTick()
    expect(vi.mocked(router.post)).toHaveBeenCalledTimes(before)
    expect(document.body.textContent).toContain('当前账号或订单状态不满足分仓准入条件')
    expect(document.body.querySelector('.stock-exception-server')?.textContent).toContain('付款状态或操作权限')
    expect(document.body.textContent).toContain('确认仍要分仓')
    wrapper.unmount()
  })

  it('closes inventory allocation UI once warehouse allocation is committed', () => {
    const inventoryAvailability = {
      5: [{ warehouse_id: 2, warehouse_slug: 'us-ny', warehouse_name: '美东纽约仓', inventory_state: 'confirmed', can_auto_allocate: true, quantity_on_hand: 4, quantity_reserved: 0, quantity_available: 4 }],
    }
    const allocationUi = {
      status: 'submitted' as const, can_operate: false, requires_full_flow: false,
      selectable_warehouse_ids: [2], recommended_warehouse_ids: { 10: null }, selected_warehouse_ids: { 10: 2 },
      recommended_plan_key: null, can_use_recommendation: false, full_allocation_url: '/logistics/wait-stock',
    }
    const wrapper = mount(Show, { props: { order: baseOrder, audit, inventoryAvailability, allocationUi } })
    expect(wrapper.find('.ord-inventory-card').exists()).toBe(false)
    expect(wrapper.text()).not.toContain('库存分布')
    expect(wrapper.find('input[type="radio"]').exists()).toBe(false)
    expect(wrapper.text()).not.toContain('确认分仓')
  })

  it('shows ten ordered navigation links and only one inventory link for multiple SKUs', async () => {
    const items = [baseOrder.items[0], { ...baseOrder.items[0], id: 11, sku: 'SKU-002' }]
    const wrapper = mount(Show, { props: { order: { ...baseOrder, items }, audit, canEditOrder: true } })
    await flushPromises()
    await nextTick()
    const buttons = wrapper.findAll('.ord-detail-nav-item')
    expect(buttons.map(button => button.text())).toEqual([
      '概览', '履约状态', '辅助标记', '库存分布',
      '订单信息', '收件与地址', '订单商品', '包装与重量', '内部备注', '操作记录',
    ])
    expect(buttons.filter(button => button.text() === '库存分布')).toHaveLength(1)
    expect(wrapper.findAll('.ord-inventory-card')).toHaveLength(2)
    expect(wrapper.findAll('#order-section-inventory')).toHaveLength(1)
    expect(wrapper.findAll('[aria-current="location"]')).toHaveLength(1)
  })

  it('hides navigation entries when the corresponding card does not exist', async () => {
    const wrapper = mount(Show, { props: { order: splitOrder, audit } })
    await flushPromises()
    await nextTick()
    expect(wrapper.find('#order-section-inventory').exists()).toBe(false)
    expect(wrapper.findAll('.ord-detail-nav-item').map(button => button.text())).not.toContain('库存分布')
  })

  it('highlights the final audit section when scrolled to page bottom', async () => {
    const wrapper = mount(Show, { props: { order: baseOrder, audit } })
    await flushPromises()
    const height = vi.spyOn(document.documentElement, 'scrollHeight', 'get').mockReturnValue(2400)
    const scroll = vi.spyOn(window, 'scrollY', 'get').mockReturnValue(1600)
    try {
      window.dispatchEvent(new Event('scroll'))
      await nextTick()
      expect(wrapper.get('.ord-detail-nav-item[aria-current="location"]').text()).toBe('操作记录')
    } finally {
      height.mockRestore()
      scroll.mockRestore()
      wrapper.unmount()
    }
  })

  it('preserves an unsaved order note while opening and closing a shipment editor', async () => {
    const wrapper = mount(Show, { props: { order: baseOrder, audit, canEditOrder: true, canAppendOrderNote: true, canOperateLogistics: true } })
    await flushPromises()
    await wrapper.findAll('.page-header-actions button').find(button => button.text() === '✍️编辑')!.trigger('click')
    await wrapper.get('#order-note-draft').setValue('本地未保存草稿 - U4 发货弹窗')
    const before = vi.mocked(router.post).mock.calls.length
    const open = wrapper.findAll('[data-testid="fulfillment-actions"] button').find(button => button.text().includes('履约发货'))
    expect(open).toBeDefined()
    await open!.trigger('click')
    expect(wrapper.find('[role="dialog"][aria-label="填写物流并发货"]').exists()).toBe(true)
    expect((wrapper.get('#order-note-draft').element as HTMLTextAreaElement).value).toBe('本地未保存草稿 - U4 发货弹窗')
    await wrapper.get('[role="dialog"][aria-label="填写物流并发货"] .ord-replacement-close').trigger('click')
    expect(wrapper.find('[role="dialog"][aria-label="填写物流并发货"]').exists()).toBe(false)
    expect((wrapper.get('#order-note-draft').element as HTMLTextAreaElement).value).toBe('本地未保存草稿 - U4 发货弹窗')
    expect(router.post).toHaveBeenCalledTimes(before)
    wrapper.unmount()
  })

  it('preserves an unsaved order note while opening and canceling a partial warehouse reallocation', async () => {
    const wrapper = mount(Show, { props: {
      order: splitOrder, audit, canEditOrder: true, canAppendOrderNote: true, canOperateLogistics: true,
      allocationUi: {
        status: 'submitted', can_partial_reallocate: true, can_operate: false, can_reallocate: false,
        requires_full_flow: false, selectable_warehouse_ids: [1, 2],
        recommended_warehouse_ids: {}, selected_warehouse_ids: {},
        recommended_plan_key: null, can_use_recommendation: false,
        full_allocation_url: '/logistics/wait-stock',
      },
      warehouses: [
        { id: 1, slug: 'us-la', name: '美西 MorePlus 仓', code: 'US-LA', country_code: 'US' },
        { id: 2, slug: 'cn-factory', name: '国内工厂', code: 'CN', country_code: 'CN' },
      ],
    } })
    await flushPromises()
    await wrapper.findAll('.page-header-actions button').find(button => button.text() === '✍️编辑')!.trigger('click')
    await wrapper.get('#order-note-draft').setValue('本地未保存草稿 - U4 调整分仓')
    const before = vi.mocked(router.post).mock.calls.length
    const open = wrapper.findAll('.ord-fulfillment-row-actions button').find(button => button.text() === '调整分仓')
    expect(open).toBeDefined()
    await open!.trigger('click')
    expect(wrapper.get('[role="dialog"][aria-label="调整未发货履约分仓"]').text()).toContain('调整 B 分仓')
    await wrapper.get('[role="dialog"][aria-label="调整未发货履约分仓"] .ord-replacement-close').trigger('click')
    expect(wrapper.find('[role="dialog"][aria-label="调整未发货履约分仓"]').exists()).toBe(false)
    expect((wrapper.get('#order-note-draft').element as HTMLTextAreaElement).value).toBe('本地未保存草稿 - U4 调整分仓')
    expect(router.post).toHaveBeenCalledTimes(before)
    wrapper.unmount()
  })

  it('provides drag handles and collapsible top-right controls for each business panel', async () => {
    const wrapper = mount(Show, { props: { order: baseOrder, audit, canEditOrder: true } })
    await flushPromises()
    const panels = wrapper.findAll('.ord-sortable-panel')
    expect(panels).toHaveLength(9)
    for (const panel of panels) {
      expect(panel.find('.ord-section-header .ord-section-drag').attributes('draggable')).toBe('true')
      expect(panel.find('.ord-section-header .ord-section-toggle').exists()).toBe(true)
    }
    const packaging = wrapper.get('#order-section-packaging')
    expect(packaging.classes()).toContain('ord-section-collapsed')
    expect(packaging.get('.ord-section-toggle').attributes('aria-expanded')).toBe('false')
    await packaging.get('.ord-section-toggle').trigger('click')
    expect(packaging.classes()).not.toContain('ord-section-collapsed')
    expect(packaging.get('.ord-section-toggle').attributes('aria-expanded')).toBe('true')
    wrapper.unmount()
  })

  it('sorts packaging just before internal notes by default and moves all multi-SKU inventory together', async () => {
    const items = [baseOrder.items[0], { ...baseOrder.items[0], id: 11, sku: 'SKU-002' }]
    const wrapper = mount(Show, { props: { order: { ...baseOrder, items }, audit } })
    await flushPromises()
    expect(wrapper.findAll('.ord-inventory-card')).toHaveLength(2)
    expect(wrapper.findAll('#order-section-inventory')).toHaveLength(1)
    const nav = () => wrapper.findAll('.ord-detail-nav-item').map(item => item.text())
    expect(nav().indexOf('包装与重量')).toBe(nav().indexOf('内部备注') - 1)
    const inventory = wrapper.get('#order-section-inventory')
    const initialOrder = Number(inventory.attributes('style')?.match(/order:\s*(\d+)/)?.[1])
    expect(initialOrder).toBeGreaterThan(0)
    await inventory.get('.ord-section-drag').trigger('keydown', { altKey: true, key: 'ArrowDown' })
    await nextTick()
    expect(Number(inventory.attributes('style')?.match(/order:\s*(\d+)/)?.[1])).toBe(initialOrder + 10)
    expect(nav().indexOf('库存分布')).toBe(nav().indexOf('订单信息') + 1)
    expect(wrapper.findAll('.ord-inventory-card')).toHaveLength(2)
    wrapper.unmount()
  })

  it('drag-dropping a panel reorders navigation and stores per-employee preferences', async () => {
    const wrapper = mount(Show, { props: { order: baseOrder, audit, canEditOrder: true } })
    await flushPromises()
    const note = wrapper.get('#order-section-notes')
    const address = wrapper.get('#order-section-address')
    await note.get('.ord-section-drag').trigger('dragstart')
    await address.trigger('drop')
    const nav = wrapper.findAll('.ord-detail-nav-item').map(item => item.text())
    expect(nav.indexOf('内部备注')).toBe(nav.indexOf('收件与地址') - 1)
    const state = JSON.parse(window.localStorage.getItem('byl:erp:order-detail:v1.1:panels:1')!)
    expect(state.order.indexOf('order-section-notes')).toBe(state.order.indexOf('order-section-address') - 1)
    wrapper.unmount()
    const restored = mount(Show, { props: { order: baseOrder, audit, canEditOrder: true } })
    await flushPromises()
    expect(restored.findAll('.ord-detail-nav-item').map(item => item.text()).indexOf('内部备注'))
      .toBe(restored.findAll('.ord-detail-nav-item').map(item => item.text()).indexOf('收件与地址') - 1)
    restored.unmount()
  })

  it('keeps unsaved edit fields mounted when a business section is collapsed and reordered', async () => {
    const wrapper = mount(Show, { props: { order: baseOrder, audit, canEditOrder: true, canAppendOrderNote: true } })
    await flushPromises()
    await wrapper.findAll('.page-header-actions button').find(button => button.text() === '✍️编辑')!.trigger('click')
    const textarea = wrapper.get('#order-note-draft')
    await textarea.setValue('UAT 还没有保存的内部备注')
    const postCalls = vi.mocked(router.post).mock.calls.length
    await wrapper.get('#order-section-notes .ord-section-toggle').trigger('click')
    await wrapper.get('#order-section-notes .ord-section-drag').trigger('keydown', { altKey:true, key:'ArrowUp' })
    expect(wrapper.get('#order-section-notes').classes()).toContain('ord-section-collapsed')
    expect((wrapper.get('#order-note-draft').element as HTMLTextAreaElement).value).toBe('UAT 还没有保存的内部备注')
    const jump = wrapper.findAll('.ord-detail-nav-item').find(item => item.text() === '内部备注')
    await jump!.trigger('click')
    expect(wrapper.get('#order-section-notes').classes()).not.toContain('ord-section-collapsed')
    expect((wrapper.get('#order-note-draft').element as HTMLTextAreaElement).value).toBe('UAT 还没有保存的内部备注')
    expect(router.post).toHaveBeenCalledTimes(postCalls)
    wrapper.unmount()
  })

  it('ignores corrupted layout preferences and never allows dragging the fixed overview header', async () => {
    window.localStorage.setItem('byl:erp:order-detail:v1.1:panels:1','{bad-json')
    const wrapper = mount(Show, { props: { order: baseOrder, audit } })
    await flushPromises()
    expect(wrapper.findAll('.ord-detail-nav-item')).toHaveLength(10)
    expect(wrapper.find('#order-section-overview .ord-section-drag').exists()).toBe(false)
    expect(wrapper.get('#order-section-packaging').classes()).toContain('ord-section-collapsed')
    wrapper.unmount()
  })

  it('scrolls within the document without route navigation or discarding an unsaved draft', async () => {
    const originalScroll = Element.prototype.scrollIntoView
    const scroll = vi.fn()
    Element.prototype.scrollIntoView = scroll
    try {
      const wrapper = mount(Show, { props: { order: baseOrder, audit, canEditOrder: true, canAppendOrderNote: true } })
      await flushPromises()
      await nextTick()
      const edit = wrapper.findAll('.page-header-actions button').find(button => button.text() === '✍️编辑')
      await edit!.trigger('click')
      await wrapper.get('#order-note-draft').setValue('未保存草稿须保留')
      const postCalls = vi.mocked(router.post).mock.calls.length
      const button = wrapper.findAll('.ord-detail-nav-item').find(item => item.text() === '订单商品')
      await button!.trigger('click')
      expect(scroll).toHaveBeenCalledWith({ behavior: 'smooth', block: 'start' })
      expect((wrapper.get('#order-note-draft').element as HTMLTextAreaElement).value).toBe('未保存草稿须保留')
      expect(router.post).toHaveBeenCalledTimes(postCalls)
      await wrapper.get('.ord-detail-nav-top').trigger('click')
      expect(scroll).toHaveBeenCalledTimes(2)
      wrapper.unmount()
    } finally {
      if (originalScroll) Element.prototype.scrollIntoView = originalScroll
      else delete (Element.prototype as unknown as Record<string, unknown>).scrollIntoView
    }
  })

})

describe('WooCommerce admin order link', () => {
  const url = 'https://www.beyourlover.com/wp-admin/admin.php?page=wc-orders&action=edit&id=28518'

  it('opens the server-resolved Woo order in a separate safe tab', () => {
    const wrapper = mount(Show, { props: { order: { ...baseOrder, source_type: 'woocommerce' }, audit, wooAdminEditUrl: url } })
    const link = wrapper.get('[data-testid="woo-admin-order-link"]')
    expect(link.attributes('href')).toBe(url)
    expect(link.attributes('target')).toBe('_blank')
    expect(link.attributes('rel')).toContain('noopener')
    expect(link.attributes('rel')).toContain('noreferrer')
  })

  it('removes copy address from the compact toolbar', () => {
    const wrapper = mount(Show, { props: { order: baseOrder, audit, wooAdminEditUrl: url } })
    expect(wrapper.find('[data-testid="woo-admin-order-copy"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="woo-admin-order-link"]').text()).toContain('网站')
  })

  it('does not display a link without a validated URL or for KOL orders', () => {
    const withoutLink = mount(Show, { props: { order: baseOrder, audit, wooAdminEditUrl: null } })
    expect(withoutLink.find('[data-testid="woo-admin-order-link"]').exists()).toBe(false)
    const kol = mount(Show, { props: { order: kolOrder, audit, wooAdminEditUrl: url } })
    expect(kol.find('[data-testid="woo-admin-order-link"]').exists()).toBe(false)
  })
})

describe('KOL profile detail navigation', () => {
  it('shows only an explicit server-provided KOL profile on KOL orders', () => {
    const wrapper = mount(Show, { props: {
      order: { ...kolOrder, order_kind: 'kol_fulfillment' }, audit,
      kolProfile: { id: 12, display_name: 'KOL 12', url: '/kol/library/12' },
    } })
    expect(wrapper.get('[data-testid="kol-profile-link"]').attributes('href')).toBe('/kol/library/12')
    wrapper.unmount()
    const unlinked = mount(Show, { props: { order: { ...kolOrder, order_kind: 'kol_fulfillment' }, audit, kolProfile: null } })
    expect(unlinked.find('[data-testid="kol-profile-link"]').exists()).toBe(false)
    unlinked.unmount()
  })
})

describe('Order adjacent navigation V1', () => {
  beforeEach(() => { vi.mocked(router.visit).mockClear() })

  it('navigates by the server-provided customer URLs without assuming numeric IDs', async () => {
    const wrapper = mount(Show, { props: {
      order: baseOrder, audit,
      orderNavigation: { previous_url: '/customers/orders/901', next_url: '/customers/orders/712' },
    } })
    await wrapper.get('[data-testid="order-next"]').trigger('click')
    expect(router.visit).toHaveBeenCalledWith('/customers/orders/712', expect.objectContaining({
      preserveState: false, preserveScroll: false,
    }))
  })

  it('disables unavailable boundaries and protects unsaved edits', async () => {
    const wrapper = mount(Show, { props: {
      order: baseOrder, audit, canEditOrder: true,
      orderNavigation: { previous_url: null, next_url: '/customers/orders/712' },
    } })
    expect((wrapper.get('[data-testid="order-previous"]').element as HTMLButtonElement).disabled).toBe(true)
    expect((wrapper.get('[data-testid="order-next"]').element as HTMLButtonElement).disabled).toBe(false)
    await wrapper.findAll('.page-header-actions button').find(btn => btn.text().includes('✍️编辑'))!.trigger('click')
    expect((wrapper.get('[data-testid="order-next"]').element as HTMLButtonElement).disabled).toBe(true)
    expect(router.visit).not.toHaveBeenCalled()
  })

  it('uses KOL URLs as supplied by the authorized backend scope', async () => {
    const wrapper = mount(Show, { props: {
      order: kolOrder, audit,
      orderNavigation: { previous_url: '/kol/orders/703', next_url: '/kol/orders/701' },
    } })
    await wrapper.get('[data-testid="order-previous"]').trigger('click')
    expect(router.visit).toHaveBeenCalledWith('/kol/orders/703', expect.any(Object))
  })
})

describe('Compact order toolbar V2', () => {
  it('shows vertical arrows and the exact customer finance formula page', () => {
    const wrapper = mount(Show, { props: {
      order: { ...baseOrder, id: 7847 }, audit, canEditOrder: true, canViewProfit: true,
      orderNavigation: { previous_url: '/customers/orders/7848', next_url: '/customers/orders/7846' },
      wooAdminEditUrl: 'https://www.beyourlover.com/wp-admin/admin.php?page=wc-orders&action=edit&id=12',
    } })
    expect(wrapper.get('[data-testid="order-previous"]').text()).toBe('↑')
    expect(wrapper.get('[data-testid="order-next"]').text()).toBe('↓')
    expect(wrapper.get('[data-testid="order-previous"]').attributes('aria-label')).toBe('上一单')
    expect(wrapper.get('[data-testid="order-next"]').attributes('aria-label')).toBe('下一单')
    expect(wrapper.get('[data-testid="order-list-link"]').text()).toBe('列表')
    expect(wrapper.get('[data-testid="order-profit-link"]').text()).toBe('财务')
    expect(wrapper.get('[data-testid="order-profit-link"]').attributes('href')).toBe('/accounting/order-costs/7847')
    expect(wrapper.get('[data-testid="woo-admin-order-link"]').text()).toContain('网站')
    expect(wrapper.find('[data-testid="woo-admin-order-copy"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="order-edit"]').text()).toBe('✍️编辑')
  })

  it('keeps KOL navigation and editing without customer-only finance or website actions', () => {
    const wrapper = mount(Show, { props: {
      order: kolOrder, audit, canViewProfit: true, canEditOrder: true,
      wooAdminEditUrl: 'https://www.beyourlover.com/wp-admin/',
      orderNavigation: { previous_url: null, next_url: '/kol/orders/5' },
    } })
    expect(wrapper.get('[data-testid="order-previous"]').attributes('disabled')).toBeDefined()
    expect(wrapper.get('[data-testid="order-next"]').text()).toBe('↓')
    expect(wrapper.get('[data-testid="order-list-link"]').attributes('href')).toBe('/kol/orders')
    expect(wrapper.find('[data-testid="order-profit-link"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="woo-admin-order-link"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="order-edit"]').text()).toBe('✍️编辑')
  })
})


describe('Append-only internal order notes', () => {
  it('allows a user without full order edit permissions to append after another author', async () => {
    vi.mocked(router.post).mockClear()
    const wrapper = mount(Show, { props: {
      order: baseOrder, audit, canEditOrder: false, canAppendOrderNote: true,
      orderNotes: [{ id: 1, author_name: 'Liang', body: '原先物流记录', created_at: '2026-11-13T10:00:00Z' }],
    } })
    expect(wrapper.find('[data-testid="order-edit"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="order-note-entry"]').text()).toContain('Liang')
    expect(wrapper.get('[data-testid="order-note-entry"]').text()).toContain('原先物流记录')
    expect(wrapper.text()).toContain('测试备注')
    await wrapper.get('#order-note-draft').setValue('Vita 在后面补充')
    await wrapper.get('[data-testid="order-note-compose"] button').trigger('click')
    expect(router.post).toHaveBeenCalledWith('/customers/orders/1/notes', { body: 'Vita 在后面补充' }, expect.any(Object))
  })

  it('keeps the legacy note read-only and hides append for non-authorized views', () => {
    const wrapper = mount(Show, { props: { order: baseOrder, audit, canEditOrder: true, canAppendOrderNote: false } })
    expect(wrapper.find('#order-note-draft').exists()).toBe(false)
    expect(wrapper.find('textarea[placeholder="可选"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="order-note-thread"]').text()).toContain('暂无追加记录')
  })
})

describe('withdraw allocation from order detail', () => {
  it('uses the canonical reset endpoint after explicit confirmation and reloads', async () => {
    const token = 'a'.repeat(64)
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(true)
    const post = vi.spyOn(axios, 'post').mockResolvedValueOnce({data:{status:'reset',archived_count:2}})
    const wrapper = mount(Show, {props:{order:baseOrder,audit,allocationUi:{
      status:'submitted',can_operate:false,can_reallocate:false,reallocation_token:token,requires_full_flow:false,
      selectable_warehouse_ids:[],recommended_warehouse_ids:{},selected_warehouse_ids:{},recommended_plan_key:null,
      can_use_recommendation:false,full_allocation_url:'/logistics/wait-stock',
    }}})
    await wrapper.get('[data-testid="revoke-allocation"]').trigger('click')
    await flushPromises()
    expect(confirm).toHaveBeenCalledOnce()
    expect(post).toHaveBeenCalledWith('/logistics/orders/1/fulfillment-allocation/reset',{confirmed:true,token},{headers:{Accept:'application/json'}})
    expect(router.reload).toHaveBeenCalled()
    confirm.mockRestore(); post.mockRestore()
  })
  it('does not show the action when the server provides no reset token', () => {
    const wrapper = mount(Show, {props:{order:baseOrder,audit}})
    expect(wrapper.find('[data-testid="revoke-allocation"]').exists()).toBe(false)
  })
})


describe('ERP1 unified order audit', () => {
  it('shows actual actors, failures, child identity, and history beyond the first 30 rows', async () => {
    const history = Array.from({ length: 31 }, (_, i) => ({
      id: i + 1, action: 'shipment.fulfillment_draft_saved', actor_id: 17,
      actor_name: 'Liang', created_at: '2026-12-02T07:07:01Z',
      order_number: 'K26112808-007-A',
    }))
    const events = [{ id: 'sync-item-1', action: 'sync.order_result', actor_id: 17,
      actor_name: 'Liang', created_at: '2026-12-02T07:07:01Z', outcome: 'failed' }, ...history]
    const wrapper = mount(Show, { props: { order: baseOrder, audit: events } })
    const section = wrapper.get('#order-section-audit')
    expect(section.text()).toContain('订单同步结果 · 失败')
    expect(section.text()).toContain('Liang')
    expect(section.text()).toContain('2026-12-02 15:07:01')
    expect(section.findAll('.ord-audit-item')).toHaveLength(30)
    await section.findAll('button').find(b => b.text().includes('查看更多操作记录'))!.trigger('click')
    expect(section.findAll('.ord-audit-item')).toHaveLength(32)
    expect(section.text()).toContain('K26112808-007-A')
    wrapper.unmount()
  })
})
