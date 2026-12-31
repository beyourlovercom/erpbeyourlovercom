import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import OmsGrid from './OmsGrid.vue'

type Column = { colId: string; hide?: boolean; initialHide?: boolean; pinned?: string | null; width?: number; initialWidth?:number; minWidth?:number; maxWidth?:number }
const mock = vi.hoisted(() => ({
  actorId: 71,
  state: [] as Column[],
  selected: [] as Record<string, unknown>[],
  get: vi.fn(),
  put: vi.fn(),
}))

vi.mock('axios', () => ({ default: { get: mock.get, put: mock.put } }))
vi.mock('@inertiajs/vue3', () => ({
  usePage: () => ({ props: { auth: { user: { id: mock.actorId } } } }),
}))
vi.mock('ag-grid-vue3', async () => {
  const vue = await import('vue')
  return {
    AgGridVue: vue.defineComponent({
      name: 'AgGridVue',
      props: ['columnDefs', 'maintainColumnOrder', 'rowData'],
      emits: ['grid-ready', 'column-moved', 'column-resized', 'row-selected'],
      setup(props, { emit }) {
        const api = {
          getColumnState: () => mock.state.map(column => ({ ...column })),
          applyColumnState: ({ state, applyOrder }: { state: Column[]; applyOrder?: boolean }) => {
            const previous = new Map(mock.state.map(column => [column.colId, column]))
            if (applyOrder) {
              const ids = new Set(state.map(column => column.colId))
              mock.state = [...state.map(column => ({ ...previous.get(column.colId), ...column })),
                ...mock.state.filter(column => !ids.has(column.colId))]
            } else {
              const updates = new Map(state.map(column => [column.colId, column]))
              mock.state = mock.state.map(column => ({ ...column, ...updates.get(column.colId) }))
            }
          },
          getDisplayedRowCount: () => (props.rowData as unknown[]).length,
          getSelectedRows: () => mock.selected,
          forEachNode: () => undefined,
          setGridOption: () => undefined,
          setColumnsVisible: (ids: string[], visible: boolean) => {
            mock.state=mock.state.map(c=>ids.includes(c.colId)?{...c,hide:!visible}:c)
          },
          resetColumnState: () => {mock.state=(props.columnDefs as Column[]).map(c=>({colId:c.colId,hide:c.hide??c.initialHide??false}))},
          setFilterModel: () => undefined,
          paginationGetPageSize: () => 50,
        }
        vue.onMounted(() => {
          mock.state = (props.columnDefs as Column[]).map(column => ({ colId: column.colId, hide:column.hide??column.initialHide??false, width:column.width??column.initialWidth }))
          emit('grid-ready', { api })
        })
        // Simulate the AG Grid default: new definitions can reset column order
        // unless the shared Grid explicitly requests preserving it.
        vue.watch(() => props.columnDefs, (definitions) => {
          if (!props.maintainColumnOrder) {
            mock.state = (definitions as Column[]).map(column => ({ colId: column.colId }))
            emit('column-moved')
          }
          // AG Grid reapplies stateful hide on definition updates, but initialHide
          // is used only on creation. Model that distinction in this regression.
          const updates=new Map((definitions as Column[]).map(c=>[c.colId,c]))
          mock.state=mock.state.map(c=>{
            const d=updates.get(c.colId)
            return {...c,...(d?.hide===undefined?{}:{hide:d.hide}),...(d?.width===undefined?{}:{width:d.width})}
          })
        })
        return () => vue.h('div', { class: 'fake-ag-grid' }, [
          vue.h('button', { class: 'simulate-grid-select', onClick: () => {
            mock.selected = [((props.rowData as Record<string, unknown>[])[0])]
            emit('row-selected', { node: { data: mock.selected[0], isSelected: () => true }, api })
          } }, 'Select row'),
        ])
      },
    }),
  }
})

const revision = 'a'.repeat(64)
const newRevision = 'b'.repeat(64)
const namespace = 'grid.logistics.oversea.review.global.v1'
const definitions = [
  { colId: 'order', field: 'order_number', headerName: '订单号', pinned: 'left' as const, lockPinned: true },
  { colId: 'status', field: 'status', headerName: '状态' },
  { colId: 'sku', field: 'sku', headerName: 'SKU', width: 145, minWidth: 90, maxWidth: 300 },
  { colId: 'quantity', field: 'quantity', headerName: '数量' },
  { colId: 'actions', field: 'id', headerName: '操作', pinned: 'right' as const, lockPinned: true },
]
const mountReview = async () => {
  const wrapper = mount(OmsGrid, {
    props: { namespace, columns: definitions.map(column => ({ ...column })),
      rows: [{ id: 1, sku: 'SF036C', quantity: 6 }],
      serverPagination: { current_page: 1, last_page: 1, per_page: 50, total: 1 },
      requiredColumnIds: ['order'], enableSelection: true },
  })
  await flushPromises()
  return wrapper
}
const dragBefore = async (wrapper: Awaited<ReturnType<typeof mountReview>>, source: string, target: string) => {
  const items = wrapper.findAll('.oms-column-row')
  const from = items.find(item => item.text().includes(source))
  const to = items.find(item => item.text().includes(target))
  expect(from).toBeDefined()
  expect(to).toBeDefined()
  await from!.trigger('dragstart')
  await to!.trigger('drop')
}

beforeEach(() => {
  mock.actorId = 71
  mock.state = []
  mock.selected = []
  mock.get.mockReset().mockResolvedValue({ data: { value: null, revision } })
  mock.put.mockReset().mockResolvedValue({ data: {revision:newRevision} })
  // Node 25 can expose an unusable experimental localStorage global. Use a
  // deterministic per-test browser cache on both Node and jsdom runtimes.
  const cache = new Map<string, string>()
  vi.stubGlobal('localStorage', {
    getItem: (key: string) => cache.get(key) ?? null,
    setItem: (key: string, value: string) => { cache.set(key, String(value)) },
    removeItem: (key: string) => { cache.delete(key) },
    clear: () => { cache.clear() },
  })
})
afterEach(() => { vi.useRealTimers(); vi.unstubAllGlobals() })

describe('account-level Grid column stability', () => {
  it('uses initial width and saves once after drag, never reapplying a stateful default', async () => {
    vi.useFakeTimers()
    const wrapper=await mountReview()
    const grid=wrapper.findComponent({name:'AgGridVue'})
    const initialDefs=grid.props('columnDefs') as Column[]
    expect(initialDefs.find(c=>c.colId==='sku')).toMatchObject({initialWidth:145,minWidth:10})
    expect(initialDefs.find(c=>c.colId==='sku')).not.toHaveProperty('width')
    expect(initialDefs.find(c=>c.colId==='sku')).not.toHaveProperty('maxWidth')
    const sku=()=>mock.state.find(c=>c.colId==='sku')!
    sku().width=5200
    grid.vm.$emit('column-resized',{source:'uiColumnResized',finished:false})
    await vi.advanceTimersByTimeAsync(600)
    expect(mock.put).not.toHaveBeenCalled()
    expect(sku().width).toBe(5200)
    expect(grid.props('columnDefs')).toBe(initialDefs)
    grid.vm.$emit('column-resized',{source:'uiColumnResized',finished:true})
    await vi.advanceTimersByTimeAsync(500)
    expect(mock.put).toHaveBeenCalledTimes(1)
    expect(mock.put.mock.lastCall?.[1].value.columns.find((c:Column)=>c.colId==='sku').width).toBe(5200)
    expect(sku().width).toBe(5200)
    await wrapper.setProps({columns:definitions.map(c=>({...c})),rows:[{id:2}]})
    await flushPromises()
    expect(sku().width).toBe(5200)
    expect(mock.put).toHaveBeenCalledTimes(1)
    expect(wrapper.emitted('sort-change')).toBeUndefined()
    wrapper.unmount()
  })

  it('emits a real selected row even when selectionChanged uses an unrecognized source', async () => {
    const wrapper = mount(OmsGrid, { props: {
      namespace, columns: definitions, rows: [{ id: 41, sku: 'UAT-41' }],
      serverPagination: { current_page: 1, last_page: 1, per_page: 50, total: 1 },
      requiredColumnIds: ['order'], enableSelection: true,
      selectionOrderKey: 'id', selectedOrderIds: [],
    } })
    await flushPromises()
    await wrapper.get('.simulate-grid-select').trigger('click')
    expect(wrapper.emitted('selection-change')?.at(-1)?.[0]).toEqual([{ id: 41, sku: 'UAT-41' }])
    wrapper.unmount()
  })

  it('keeps Dede SKU and quantity at the front after batch-review row reload and column definition updates', async () => {
    const wrapper = await mountReview()
    expect(wrapper.find('.oms-grid-layout-loading').exists()).toBe(false)
    await wrapper.findAll('button').find(button => button.text().includes('列设置'))!.trigger('click')
    await dragBefore(wrapper, 'SKU', '状态')
    await dragBefore(wrapper, '数量', '状态')
    expect(mock.state.map(column => column.colId)).toEqual(['order', 'sku', 'quantity', 'status', 'actions'])
    expect(wrapper.findComponent({ name: 'AgGridVue' }).props('maintainColumnOrder')).toBe(true)

    await wrapper.setProps({
      rows: [],
      columns: definitions.map(column => ({ ...column })),
    })
    await flushPromises()
    expect(mock.state.map(column => column.colId)).toEqual(['order', 'sku', 'quantity', 'status', 'actions'])
    wrapper.unmount()
    await flushPromises()
    expect(mock.put).toHaveBeenCalledWith('/ui/preferences/' + namespace,
      expect.objectContaining({ baseRevision:revision, value: expect.objectContaining({
        columns: expect.arrayContaining([expect.objectContaining({ colId: 'sku' })]),
      }) }))
    expect(mock.put.mock.lastCall?.[1].value.columns.map((column: Column) => column.colId))
      .toEqual(['order', 'sku', 'quantity', 'status', 'actions'])
  })

  it('preserves a default-hidden column after server reload and resets only on explicit restore defaults', async () => {
    const columns=[...definitions,{colId:'source_material_name',field:'source_material_name',headerName:'原表物料名称',initialHide:true}]
    const wrapper=mount(OmsGrid,{props:{namespace,columns,rows:[{id:1}],serverPagination:{current_page:1,last_page:1,per_page:50,total:1},requiredColumnIds:['order']}})
    await flushPromises()
    await wrapper.findAll('button').find(b=>b.text().includes('列设置'))!.trigger('click')
    const checkbox=()=>wrapper.get('[aria-label="显示原表物料名称"]')
    expect((checkbox().element as HTMLInputElement).checked).toBe(false)
    await checkbox().setValue(true)
    await wrapper.setProps({columns:columns.map(c=>({...c})),rows:[{id:1,source_material_name:'updated'}],serverPagination:{current_page:1,last_page:1,per_page:50,total:1}})
    await flushPromises()
    expect(mock.state.find(c=>c.colId==='source_material_name')?.hide).toBe(false)
    expect((checkbox().element as HTMLInputElement).checked).toBe(true)
    await wrapper.findAll('button').find(b=>b.text()==='恢复默认')!.trigger('click')
    expect(mock.state.find(c=>c.colId==='source_material_name')?.hide).toBe(true)
    expect((checkbox().element as HTMLInputElement).checked).toBe(false)
    wrapper.unmount()
  })

  it('flushes a pending change on navigation and keeps user accounts isolated in the same browser', async () => {
    const dede = await mountReview()
    await dede.findAll('button').find(button => button.text().includes('列设置'))!.trigger('click')
    await dragBefore(dede, 'SKU', '状态')
    const originalCache = window.localStorage.getItem('oms-grid-pref:user:71:' + namespace)
    expect(originalCache).toContain('"colId":"sku"')
    dede.unmount() // before the 450ms delayed PUT is due
    await flushPromises()
    expect(mock.put).toHaveBeenCalledTimes(1)

    mock.actorId = 72
    const vita = await mountReview()
    expect(mock.state.map(column => column.colId)).toEqual(['order', 'status', 'sku', 'quantity', 'actions'])
    expect(window.localStorage.getItem('oms-grid-pref:user:71:' + namespace)).toBe(originalCache)
    expect(window.localStorage.getItem('oms-grid-pref:user:72:' + namespace)).toBeNull()
    vita.unmount()

    mock.actorId = 71
    const reopened = await mountReview()
    expect(mock.state.map(column => column.colId)).toEqual(['order', 'sku', 'status', 'quantity', 'actions'])
    reopened.unmount()
  })

  it('serializes a late earlier response before the newest edited order', async () => {
    let releaseFirst: ((value: unknown) => void) | undefined
    mock.put.mockImplementationOnce(() => new Promise(resolve => { releaseFirst = resolve }))
      .mockResolvedValue({ data: {revision:newRevision} })
    const wrapper = await mountReview()
    await wrapper.findAll('button').find(button => button.text().includes('列设置'))!.trigger('click')
    await dragBefore(wrapper, 'SKU', '状态')
    await new Promise(resolve => setTimeout(resolve, 480))
    expect(mock.put).toHaveBeenCalledTimes(1)

    await dragBefore(wrapper, '数量', '状态')
    wrapper.unmount()
    releaseFirst?.({ data: {revision:newRevision} })
    await flushPromises()
    expect(mock.put).toHaveBeenCalledTimes(2)
    expect(mock.put.mock.calls[0][1].value.columns.map((column: Column) => column.colId))
      .toEqual(['order', 'sku', 'status', 'quantity', 'actions'])
    expect(mock.put.mock.calls[1][1].value.columns.map((column: Column) => column.colId))
      .toEqual(['order', 'sku', 'quantity', 'status', 'actions'])
  })

  it('never imports an unowned legacy browser layout into another account', async () => {
    window.localStorage.setItem('oms-grid-pref:' + namespace, JSON.stringify({
      columns: [{ colId: 'sku' }, { colId: 'order' }, { colId: 'status' },
        { colId: 'quantity' }, { colId: 'actions' }],
      pinnedLeft: 1, pinnedRight: 1, density: 'compact', pageSize: 50,
    }))
    mock.actorId = 72
    const wrapper = await mountReview()
    expect(mock.state.map(column => column.colId)).toEqual(['order', 'status', 'sku', 'quantity', 'actions'])
    wrapper.unmount()
  })
})


describe('V4 grid dialog integration', () => {
  it('applies only saved changes using the existing account preference and required pins', async () => {
    const wrapper = mount(OmsGrid,{props:{namespace,columns:definitions.map(c=>({...c})),rows:[{id:1}],columnSettingsVersion:2,fieldGroups:{'商品':['sku','quantity']},requiredColumnIds:['order'],serverPagination:{current_page:1,last_page:1,per_page:50,total:1}},global:{stubs:{Teleport:true}}})
    await flushPromises()
    const open=()=>wrapper.findAll('button').find(b=>b.text().includes('列设置'))!.trigger('click')
    const sku=()=>wrapper.findAll('label.grid-v2-field').find(b=>b.text().trim()==='SKU')!.get('input')
    await open(); await sku().setValue(false)
    expect(mock.state.find(c=>c.colId==='sku')?.hide).not.toBe(true)
    await wrapper.get('.grid-v2-dialog footer div button').trigger('click')
    expect(mock.put).not.toHaveBeenCalled()
    await open(); await sku().setValue(false); await wrapper.get('.grid-v2-primary').trigger('click')
    expect(mock.state.find(c=>c.colId==='sku')?.hide).toBe(true)
    expect(mock.state.find(c=>c.colId==='order')?.hide).toBe(false)
    expect(mock.state.find(c=>c.colId==='actions')?.pinned).toBe('right')
    wrapper.unmount();await flushPromises()
    expect(mock.put).toHaveBeenCalledTimes(1)
    expect(mock.put.mock.lastCall?.[1].value.columns).toEqual(expect.arrayContaining([expect.objectContaining({colId:'sku',hide:true})]))
  })
})

it('restores server layout instead of stale local cache and protects pins against new columns',async()=>{
 const saved={version:1,columns:definitions.map(c=>({colId:c.colId,hide:false})),pinnedLeft:1,pinnedRight:1,fixedLeftIds:['order'],fixedRightIds:['actions'],density:'compact',pageSize:50}
 window.localStorage.setItem('oms-grid-pref:user:71:'+namespace,JSON.stringify({...saved,columns:saved.columns.map(c=>({...c,hide:c.colId==='sku'}))}))
 mock.get.mockResolvedValue({data:{value:saved,revision}})
 const wrapper=mount(OmsGrid,{props:{namespace,columns:[{colId:'new_field',headerName:'新字段'},...definitions],rows:[{id:1}],requiredColumnIds:['order']}})
 await flushPromises()
 expect(mock.state.find(c=>c.colId==='sku')?.hide).toBe(false)
 expect(mock.state.find(c=>c.colId==='new_field')?.hide).toBe(true)
 expect(mock.state.find(c=>c.colId==='order')?.pinned).toBe('left')
 expect(mock.state.find(c=>c.colId==='actions')?.pinned).toBe('right')
 wrapper.unmount()
 expect(mock.put).not.toHaveBeenCalled()
})

it('sends a durable pending edit only if its original revision still matches',async()=>{
 const saved={version:1,columns:definitions.map(c=>({colId:c.colId,hide:false,sort:null})),pinnedLeft:1,pinnedRight:1,fixedLeftIds:['order'],fixedRightIds:['actions'],density:'compact',pageSize:50}
 const pending={...saved,columns:saved.columns.map(c=>({...c,hide:c.colId==='sku'}))}
 window.localStorage.setItem('oms-grid-pref:user:71:'+namespace+':pending-v2',JSON.stringify({value:pending,baseRevision:revision}))
 mock.get.mockResolvedValue({data:{value:saved,revision}})
 const wrapper=await mountReview()
 expect(mock.state.find(c=>c.colId==='sku')?.hide).toBe(true)
 expect(mock.put).toHaveBeenCalledWith('/ui/preferences/'+namespace,expect.objectContaining({baseRevision:revision,value:expect.objectContaining({columns:expect.arrayContaining([expect.objectContaining({colId:'sku',hide:true})])})}))
 expect(window.localStorage.getItem('oms-grid-pref:user:71:'+namespace+':pending-v2')).toBeNull()
 wrapper.unmount()
})
it('never replays an offline edit over another device revision',async()=>{
 const saved={version:1,columns:definitions.map(c=>({colId:c.colId,hide:false})),pinnedLeft:1,pinnedRight:1,fixedLeftIds:['order'],fixedRightIds:['actions'],density:'compact',pageSize:50}
 const pending={...saved,columns:saved.columns.map(c=>({...c,hide:c.colId==='sku'}))}
 window.localStorage.setItem('oms-grid-pref:user:71:'+namespace+':pending-v2',JSON.stringify({value:pending,baseRevision:revision}))
 mock.get.mockResolvedValue({data:{value:saved,revision:newRevision}})
 const wrapper=await mountReview()
 expect(mock.state.find(c=>c.colId==='sku')?.hide).toBe(false)
 expect(wrapper.text()).toContain('列设置存在版本冲突')
 expect(mock.put).not.toHaveBeenCalled()
 expect(window.localStorage.getItem('oms-grid-pref:user:71:'+namespace+':pending-v2')).not.toBeNull()
 wrapper.unmount()
})
it('upgrades a server V1 record additively without touching its original columns',async()=>{
 const saved={version:1,columns:definitions.map(c=>({colId:c.colId,hide:false})),pinnedLeft:1,pinnedRight:1,density:'compact',pageSize:50}
 mock.get.mockResolvedValue({data:{value:saved,revision}})
 const wrapper=await mountReview()
 expect(mock.put).toHaveBeenCalledWith('/ui/preferences/'+namespace,{baseRevision:revision,value:{...saved,fixedLeftIds:['order'],fixedRightIds:['actions']}})
 wrapper.unmount()
})

it('blocks ambiguous legacy pin migration without overwriting the original server preference',async()=>{
 const saved={version:1,columns:['order','actions','sku','quantity','status'].map(colId=>({colId,hide:false})),pinnedLeft:1,pinnedRight:1,density:'compact',pageSize:50}
 mock.get.mockResolvedValue({data:{value:saved,revision}})
 const wrapper=await mountReview()
 expect(wrapper.text()).toContain('历史固定列待核验')
 expect(mock.state.filter(c=>c.pinned==='left').map(c=>c.colId)).toEqual(['order'])
 expect(mock.state.filter(c=>c.pinned==='right').map(c=>c.colId)).toEqual(['actions'])
 expect(mock.put).not.toHaveBeenCalled()
 expect(wrapper.findAll('button').find(b=>b.text().includes('⚙ 列设置'))?.attributes('disabled')).toBeDefined()
 wrapper.unmount()
 expect(mock.put).not.toHaveBeenCalled()
})

it('keeps new optional fields unchecked on ordinary reset after the account reloads a previously saved selection',async()=>{
 const saved={version:1,columns:definitions.map(c=>({colId:c.colId,hide:false})),pinnedLeft:1,pinnedRight:1,fixedLeftIds:['order'],fixedRightIds:['actions'],defaultHiddenIds:['quantity'],density:'compact',pageSize:50}
 mock.get.mockResolvedValue({data:{value:saved,revision}})
 const wrapper=await mountReview()
 expect(mock.state.find(c=>c.colId==='quantity')?.hide).toBe(false)
 await wrapper.findAll('button').find(b=>b.text().includes('列设置'))!.trigger('click')
 await wrapper.findAll('button').find(b=>b.text()==='恢复默认')!.trigger('click')
 expect(mock.state.find(c=>c.colId==='quantity')?.hide).toBe(true)
 expect(mock.state.find(c=>c.colId==='order')?.pinned).toBe('left')
 expect(mock.state.find(c=>c.colId==='actions')?.pinned).toBe('right')
 wrapper.unmount();await flushPromises()
 expect(mock.put.mock.lastCall?.[1].value.defaultHiddenIds).toEqual(['quantity'])
})
