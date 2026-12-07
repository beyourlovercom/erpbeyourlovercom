import { mount, flushPromises } from '@vue/test-utils'
import { describe, expect, it, vi, beforeEach } from 'vitest'
import Sync from './Sync.vue'

vi.mock('@inertiajs/vue3', () => ({
  Head: { props: ['title'], template: '<title>{{ title }}</title>' },
  Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
  router: { get: vi.fn() },
  usePage: () => ({ url: '/inventory/sync', props: { auth: { user: { id: 1, name: 'Test', email: 't@t.com' } }, shellNavigation: [] } }),
}))
vi.mock('../../Layouts/AuthenticatedLayout.vue', () => ({
  default: { props: ['title', 'breadcrumbs'], template: '<div><slot /></div>' },
}))

// Mock axios at module level
vi.mock('axios', () => ({
  default: { post: vi.fn(), get: vi.fn() },
}))
import axios from 'axios'
const mockAxios = axios as unknown as { post: ReturnType<typeof vi.fn>; get: ReturnType<typeof vi.fn> }

const warehouses = [
  { id: 1, slug: 'de', name: '德国仓', country_code: 'DE' },
  { id: 2, slug: 'us-la', name: '美东洛杉矶仓', country_code: 'US' },
]

const defaultProps = {
  warehouses,
  apiAvailable: false,
  apiStatusLabel: '尚未配置',
  recentBatches: [],
}

function mkBatch(overrides: Record<string, unknown> = {}) {
  return {
    id: 1,
    warehouse_id: 1,
    warehouse_name: '德国仓',
    source_type: 'paste',
    sync_mode: 'partial',
    original_filename: null,
    stock_count_at: null,
    status: 'preview',
    preview_total_rows: 2,
    preview_unique_skus: 2,
    preview_sellable_qty: 150,
    preview_defective_qty: 1,
    preview_unmatched_skus: 0,
    preview_duplicate_skus: 0,
    preview_warning_rows: 0,
    preview_zeroed_skus: 0,
    preview_error_rows: 0,
    has_blockers: false,
    confirmed_at: null,
    aggregated_rows: [],
    full_snapshot_zero_rows: [],
    rows: [
      { id: 1, source_row_no: 2, sku: 'ABC123', stock_status: 'sellable', putaway_date: '2026-07-01', quantity: 100, product_id: 10, raw_product_name: null, raw_warehouse_name: null, raw_stock_status: '正品', raw_dimension: null, raw_total_volume: null, validation_status: 'ok', validation_message: null },
      { id: 2, source_row_no: 3, sku: 'DEF456', stock_status: 'defective', putaway_date: '2026-07-01', quantity: 1, product_id: 11, raw_product_name: null, raw_warehouse_name: null, raw_stock_status: '次品', raw_dimension: null, raw_total_volume: null, validation_status: 'ok', validation_message: null },
    ],
    ...overrides,
  }
}

describe('Inventory Batch Sync workspace', () => {
  beforeEach(() => {
    vi.clearAllMocks()
  })

  it('previews all native factory changes before confirming the same mode and token', async () => {
    const wrapper=mount(Sync,{props:{...defaultProps,warehouses:[...warehouses,{id:5,slug:'factory',name:'中国工厂',country_code:'CN'}],initialWarehouseId:5},global:{stubs:{GlobalGrid:true}}})
    const fileInput=wrapper.find('input[type=file]')
    const file=new File(['native'],'factory.xlsx',{type:'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'})
    Object.defineProperty(fileInput.element,'files',{value:[file]})
    await fileInput.trigger('change')
    await wrapper.find('input[type=date]').setValue('2026-11-16')
    await wrapper.findAll('select')[1].setValue('full')
    const result={material_count:3,linked:2,unmapped:1,conflicts:1,applied_products:1,held_products:1,identity_skipped_products:1,duplicate:false,sync_mode:'full',changes:[],summary:{modified:1},preview_token:'token'}
    mockAxios.post.mockResolvedValueOnce({data:result})
    const confirm=()=>wrapper.findAll('button').find(b=>b.text()==='2. 确认导入')!
    expect(confirm().attributes('disabled')).toBeDefined()
    await wrapper.findAll('button').find(b=>b.text()==='1. 预览导入差异')!.trigger('click')
    await flushPromises()
    expect(mockAxios.post).toHaveBeenCalledWith('/inventory/sync/factory-native/preview',expect.any(FormData),expect.anything())
    expect(wrapper.text()).toContain('尚未写入库存')
    expect(wrapper.text()).toContain('匹配异常跳过 1 个商品')
    expect(wrapper.text()).toContain('异常不影响正常商品')
    expect(confirm().attributes('disabled')).toBeUndefined()
    mockAxios.post.mockResolvedValueOnce({data:result})
    await confirm().trigger('click');await flushPromises()
    expect(mockAxios.post).toHaveBeenLastCalledWith('/inventory/sync/factory-native',expect.any(FormData),expect.anything())
    const fd=mockAxios.post.mock.calls[1][1] as FormData
    expect(fd.get('stock_count_at')).toBe('2026-11-16')
    expect(fd.get('sync_mode')).toBe('full')
    expect(fd.get('preview_token')).toBe('token')
    expect(wrapper.text()).toContain('已覆盖 1 个商品')
    expect(wrapper.text()).toContain('匹配异常跳过 1 个商品')
    expect(wrapper.text()).toContain('查看待核实记录')
  })

  it('preserves originating warehouse and opens file upload', () => {
    const wrapper = mount(Sync, { props: { ...defaultProps, initialWarehouseId: 1 } })
    expect((wrapper.find('select').element as HTMLSelectElement).value).toBe('1')
    expect(wrapper.find('input[type=file]').exists()).toBe(true)
  })

  it('renders source selection tabs', () => {
    const wrapper = mount(Sync, { props: defaultProps })
    expect(wrapper.text()).toContain('复制粘贴')
    expect(wrapper.text()).toContain('XLSX / CSV')
    expect(wrapper.text()).toContain('API')
  })

  it('renders warehouse selector with all warehouses', () => {
    const wrapper = mount(Sync, { props: defaultProps })
    const options = wrapper.findAll('option')
    expect(options.some(o => o.text().includes('德国仓'))).toBe(true)
    expect(options.some(o => o.text().includes('美东洛杉矶仓'))).toBe(true)
  })

  it('shows API disabled placeholder when API tab selected', async () => {
    const wrapper = mount(Sync, { props: defaultProps })
    const apiTab = wrapper.findAll('button').find(b => b.text().includes('API'))
    await apiTab!.trigger('click')
    expect(wrapper.text()).toContain('尚未配置')
    expect(wrapper.text()).toContain('API 连接器尚未配置')
  })

  it('keeps both import steps visible and disabled until preview prerequisites are met', () => {
    const wrapper = mount(Sync, { props: defaultProps })
    const preview = wrapper.findAll('button').find(b => b.text() === '1. 预览数据')
    const confirm = wrapper.findAll('button').find(b => b.text() === '2. 确认导入库存')
    expect(preview?.attributes('disabled')).toBeDefined()
    expect(confirm).toBeDefined()
    expect(confirm?.attributes('disabled')).toBeDefined()
    expect(wrapper.text()).toContain('请先预览数据；部分同步自动跳过错误行，全量同步保持严格校验。')
  })

  it('shows preview stats after successful preview call', async () => {
    mockAxios.post.mockResolvedValueOnce({ data: mkBatch() })
    const wrapper = mount(Sync, { props: defaultProps })

    // Select warehouse
    const select = wrapper.find('select')
    await select.setValue('1')

    // Type paste text
    const textarea = wrapper.find('textarea')
    await textarea.setValue('SKU\tQty/数量\nABC123\t100\nDEF456\t1')

    // Click preview
    const previewBtn = wrapper.findAll('button').find(b => b.text() === '1. 预览数据')
    await previewBtn!.trigger('click')
    await flushPromises()

    expect(wrapper.text()).toContain('150')   // sellable qty
    expect(wrapper.text()).toContain('1')     // defective qty
    expect(wrapper.text()).toContain('ABC123')
    expect(wrapper.text()).toContain('DEF456')
  })

  it('disables confirm button when batch has blockers', async () => {
    mockAxios.post.mockResolvedValueOnce({ data: mkBatch({ has_blockers: true, preview_error_rows: 1 }) })
    const wrapper = mount(Sync, { props: defaultProps })

    const select = wrapper.find('select')
    await select.setValue('1')
    const textarea = wrapper.find('textarea')
    await textarea.setValue('SKU\tQty/数量\nBAD\t5')
    const previewBtn = wrapper.findAll('button').find(b => b.text() === '1. 预览数据')
    await previewBtn!.trigger('click')
    await flushPromises()

    expect(wrapper.text()).toContain('当前没有可导入的有效 SKU')
    const confirmBtn = wrapper.findAll('button').find(b => b.text() === '2. 确认导入库存')
    expect(confirmBtn?.attributes('disabled')).toBeDefined()
  })

  it('enables confirm button and calls confirm endpoint when no blockers', async () => {
    mockAxios.post
      .mockResolvedValueOnce({ data: mkBatch() })
      .mockResolvedValueOnce({ data: mkBatch({ status: 'confirmed', confirmed_at: '2026-08-25T10:00:00Z' }) })

    const wrapper = mount(Sync, { props: defaultProps })
    const select = wrapper.find('select')
    await select.setValue('1')
    const textarea = wrapper.find('textarea')
    await textarea.setValue('SKU\tQty/数量\nABC123\t100')
    const previewBtn = wrapper.findAll('button').find(b => b.text() === '1. 预览数据')
    await previewBtn!.trigger('click')
    await flushPromises()

    const confirmBtn = wrapper.findAll('button').find(b => b.text() === '2. 确认导入库存')
    expect(confirmBtn?.attributes('disabled')).toBeUndefined()
    await confirmBtn!.trigger('click')
    await flushPromises()

    expect(wrapper.text()).toContain('已确认')
    expect(mockAxios.post).toHaveBeenCalledTimes(2)
  })

  it('shows full sync warning when sync mode is full', async () => {
    mockAxios.post.mockResolvedValueOnce({ data: mkBatch({ sync_mode: 'full' }) })
    const wrapper = mount(Sync, { props: defaultProps })

    const select = wrapper.find('select')
    await select.setValue('1')
    // Set sync mode to full
    const selects = wrapper.findAll('select')
    await selects[1].setValue('full')
    const textarea = wrapper.find('textarea')
    await textarea.setValue('SKU\tQty/数量\nABC123\t100')
    const previewBtn = wrapper.findAll('button').find(b => b.text() === '1. 预览数据')
    await previewBtn!.trigger('click')
    await flushPromises()

    expect(wrapper.text()).toContain('全量同步模式')
  })

  it('shows recent batches history table when recentBatches provided', () => {
    const props = {
      ...defaultProps,
      recentBatches: [{
        id: 99,
        warehouse_name: '德国仓',
        source_type: 'xlsx',
        sync_mode: 'partial',
        status: 'confirmed',
        preview_unique_skus: 17,
        preview_sellable_qty: 1791,
        confirmed_at: '2026-08-24T10:00:00Z',
        created_at: '2026-08-24T09:00:00Z',
      }],
    }
    const wrapper = mount(Sync, { props })
    expect(wrapper.text()).toContain('最近同步记录')
    expect(wrapper.text()).toContain('1791')
    expect(wrapper.text()).toContain('已确认')
  })

  it('loads a history batch into the same detail workspace', async () => {
    mockAxios.get.mockResolvedValueOnce({ data: mkBatch({ id: 99, status: 'confirmed' }) })
    const props = {
      ...defaultProps,
      recentBatches: [{
        id: 99, warehouse_name: '德国仓', source_type: 'xlsx', sync_mode: 'partial',
        status: 'confirmed', preview_unique_skus: 17, preview_sellable_qty: 1791,
        confirmed_at: '2026-08-24T10:00:00Z', created_at: '2026-08-24T09:00:00Z',
      }],
    }
    const wrapper = mount(Sync, { props })
    const detailButton = wrapper.findAll('button').find(b => b.text() === '查看')
    await detailButton!.trigger('click')
    await flushPromises()

    expect(mockAxios.get).toHaveBeenCalledWith('/inventory/sync/99')
    expect(wrapper.text()).toContain('预览结果')
    expect(wrapper.text()).toContain('ABC123')
  })

})
