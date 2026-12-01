import {mount} from '@vue/test-utils'
import {describe,expect,it,vi} from 'vitest'
import Cell from './DomesticGridActionCell.vue'

const base={
  data:{id:42,review_status:'已通过',shipment_status:'shipped',tracking_sync_code:'failed'},
  view:'today', canReview:false,canOperate:false,busy:false,canTrackingSync:true,
  syncEligible:vi.fn(()=>true),syncBusy:vi.fn(()=>false),syncTracking:vi.fn(),
  native:vi.fn(),approve:vi.fn(),stockout:vi.fn(),restock:vi.fn(),returnAllocation:vi.fn(),reopen:vi.fn(),reject:vi.fn(),
}
describe('R4-4 today fixed-right original operations parity',()=>{
  it('shows and calls existing retry for authorized sync-eligible shipment only',async()=>{
    const p={...base,syncTracking:vi.fn()}
    const wrapper=mount(Cell,{props:{params:p}})
    const b=wrapper.get('button')
    expect(b.text()).toBe('重新同步')
    await b.trigger('click')
    expect(p.syncTracking).toHaveBeenCalledOnce()
    expect(p.syncTracking).toHaveBeenCalledWith(42)
    expect(p.native).not.toHaveBeenCalled()
  })
  it('does not expose shipping or sync operations to a viewer',()=>{
    const wrapper=mount(Cell,{props:{params:{...base,canTrackingSync:false,canOperate:false}}})
    expect(wrapper.find('button').exists()).toBe(false)
    expect(wrapper.text()).toContain('—')
  })
  it('retains the reviewer recheck plus authorized sync in a single pinned cell',async()=>{
    const p={...base,canReview:true,
      data:{...base.data,shipment_status:'pending',tracking_sync_code:'pending'},
      reopen:vi.fn(),syncTracking:vi.fn()}
    const wrapper=mount(Cell,{props:{params:p}})
    expect(wrapper.findAll('button').map(x=>x.text())).toEqual(['重新审核','同步官网物流'])
    await wrapper.findAll('button')[0].trigger('click')
    await wrapper.findAll('button')[1].trigger('click')
    expect(p.reopen).toHaveBeenCalledOnce()
    expect(p.syncTracking).toHaveBeenCalledWith(42)
  })
  it('blocks an in-flight retry and excludes invalid tracking rows',async()=>{
    const busy=mount(Cell,{props:{params:{...base,syncBusy:()=>true}}})
    expect(busy.get('button').attributes('disabled')).toBeDefined()
    const ineligible=mount(Cell,{props:{params:{...base,syncEligible:()=>false}}})
    expect(ineligible.find('button').exists()).toBe(false)
  })
  it('does not change native operation fallback for the remaining views',async()=>{
    const p={...base,view:'4px',canOperate:true,native:vi.fn()}
    const wrapper=mount(Cell,{props:{params:p}})
    expect(wrapper.get('button').text()).toBe('原操作')
    await wrapper.get('button').trigger('click')
    expect(p.native).toHaveBeenCalledOnce()
  })
})

describe('R4-5A Speeda and R4-5B Weship shared daily action renderer',()=>{
  for(const view of ['today-4px','today-weship']){
    it(view+' reuses the role-gated tracking retry rather than a native-operation detour',async()=>{
      const p={...base,view,syncTracking:vi.fn()}
      const wrapper=mount(Cell,{props:{params:p}})
      expect(wrapper.get('button').text()).toBe('重新同步')
      await wrapper.get('button').trigger('click')
      expect(p.syncTracking).toHaveBeenCalledWith(42)
      expect(p.native).not.toHaveBeenCalled()
    })
    it(view+' denies tracking to viewer and retains review-only recheck',async()=>{
      const viewer=mount(Cell,{props:{params:{...base,view,canTrackingSync:false,canOperate:false}}})
      expect(viewer.findAll('button')).toHaveLength(0)
      const pending=mount(Cell,{props:{params:{...base,view,canTrackingSync:false,canReview:true,data:{
        ...base.data,shipment_status:'pending',tracking_sync_code:'pending',
      },reopen:vi.fn()}}})
      expect(pending.findAll('button').map(x=>x.text())).toEqual(['重新审核'])
      await pending.get('button').trigger('click')
    })
  }
})

describe('R4-6 exceptions do not inherit dispatch/review mutations',()=>{
  it('never executes legacy native action in the exception column renderer',()=>{
    // The R4-6 Grid action is a safe GlobalGridCell link; no new mutation
    // handlers are introduced to DomesticGridActionCell for exceptions.
    const markup=mount(Cell,{props:{params:{...base,view:'exceptions',canOperate:false,canTrackingSync:false}}})
    expect(markup.find('button').exists()).toBe(false)
  })
})

describe('Domestic Shipping Hold V1 frozen queue',()=>{
  it('only renders explicit resume for authorized frozen rows',async()=>{
    const p={...base,view:'frozen',canReview:true,canOperate:true,canResumeHold:()=>true,resumeHold:vi.fn()}
    const wrapper=mount(Cell,{props:{params:p}})
    expect(wrapper.findAll('button').map(b=>b.text())).toEqual(['恢复待发货'])
    await wrapper.get('button').trigger('click')
    expect(p.resumeHold).toHaveBeenCalledWith(42)
    expect(p.syncTracking).not.toHaveBeenCalled()
    expect(p.reopen).not.toHaveBeenCalled()
    expect(p.native).not.toHaveBeenCalled()
    wrapper.unmount()
  })
  it('hides resume from viewers and prevents duplicate requests during submit',()=>{
    const viewer=mount(Cell,{props:{params:{...base,view:'frozen',canResumeHold:()=>false}}})
    expect(viewer.find('button').exists()).toBe(false)
    const busy=mount(Cell,{props:{params:{...base,view:'frozen',canResumeHold:()=>true,holdBusy:()=>true}}})
    expect(busy.get('button').attributes('disabled')).toBeDefined()
    viewer.unmount();busy.unmount()
  })
})

it('offers a dedicated resolve-exception action to the authorized operator only',async()=>{
  const resolveException=vi.fn()
  const p={...base,view:'exceptions',canResolveException:true,canOperate:true,resolveException}
  const wrapper=mount(Cell,{props:{params:p}})
  expect(wrapper.findAll('button').map(b=>b.text())).toEqual(['解除异常','原操作'])
  await wrapper.findAll('button')[0].trigger('click')
  expect(resolveException).toHaveBeenCalledWith(base.data)
  expect(p.native).not.toHaveBeenCalled()
  wrapper.unmount()
  const denied=mount(Cell,{props:{params:{...p,canResolveException:false,canOperate:false}}})
  expect(denied.find('button').exists()).toBe(false)
  denied.unmount()
})

it('offers explicit cancelled MorePlus retry preparation, never auto-dispatches',async()=>{
  const prepareCancelledRetry=vi.fn()
  const resolveException=vi.fn()
  const params={...base,view:'exceptions',canOperate:true,canResolveException:true,resolveException,
    canPrepareCancelledRetry:()=>true,prepareCancelledRetry,cancelledRetryBusy:()=>false}
  const wrapper=mount(Cell,{props:{params}})
  expect(wrapper.findAll('button').map(b=>b.text())).toEqual(['人工接管','原操作'])
  await wrapper.findAll('button')[0].trigger('click')
  expect(prepareCancelledRetry).toHaveBeenCalledWith(42)
  expect(resolveException).not.toHaveBeenCalled()
  const busy=mount(Cell,{props:{params:{...params,cancelledRetryBusy:()=>true}}})
  expect(busy.findAll('button')[0].attributes('disabled')).toBeDefined()
  const other=mount(Cell,{props:{params:{...params,canPrepareCancelledRetry:()=>false}}})
  expect(other.findAll('button').map(b=>b.text())).toEqual(['解除异常','原操作'])
})

it('R2 exposes only explicitly enabled manual API retry and keeps shipment confirmation distinct',async()=>{
  const retryShipOut=vi.fn(),confirmTakeoverShip=vi.fn()
  const params={...base,view:'exceptions',canOperate:true,canResolveException:true,
    canConfirmTakeoverShip:()=>true,confirmTakeoverShip,canRetryShipOut:()=>true,retryShipOut,exceptionBusy:()=>false}
  const wrapper=mount(Cell,{props:{params}})
  expect(wrapper.findAll('button').map(b=>b.text())).toEqual(['确认发货','API 重推','原操作'])
  await wrapper.findAll('button')[1].trigger('click')
  expect(retryShipOut).toHaveBeenCalledWith(42)
  expect(confirmTakeoverShip).not.toHaveBeenCalled()
  const disabled=mount(Cell,{props:{params:{...params,canRetryShipOut:()=>false}}})
  expect(disabled.findAll('button').map(b=>b.text())).toEqual(['确认发货','原操作'])
  const busy=mount(Cell,{props:{params:{...params,exceptionBusy:()=>true}}})
  expect(busy.findAll('button')[1].attributes('disabled')).toBeDefined()
})
