import { describe, expect, it } from 'vitest'
import { clampPinnedCounts, pinnedStateForVisibleColumns, restoreColumnWidths, resolveFixedColumnIds, verifyLegacyFixedIds, resizeFixedSide, retainOmsGridPreference, mergeUnavailableGridColumns, restoreSavedGridColumns, sanitizeOmsGridPreference, sanitizeLegacyNativeGridPreference, serializeOmsGridPreference } from './omsGridState'

describe('OMS Grid preference normalization', () => {
  it('retains action choices and fixed identities across compact serialization and restore', () => {
    const columns=Array.from({length:400},(_,i)=>({colId:`field${i}`,hide:false}))
    const value={version:1 as const,columns,pinnedLeft:1,pinnedRight:1,fixedLeftIds:['field0'],fixedRightIds:['field399'],density:'compact' as const,pageSize:50,actionChoices:[{id:'hidden_permission',visible:true},{id:'reject',visible:false}]}
    const restored=retainOmsGridPreference(serializeOmsGridPreference(value),columns.map(c=>c.colId))!
    expect(restored.actionChoices).toEqual(value.actionChoices)
    expect(restored.fixedLeftIds).toEqual(value.fixedLeftIds)
    expect(restored.fixedRightIds).toEqual(value.fixedRightIds)
  })
  it('reserves a scrollable middle column and clamps invalid pin counts', () => {
    expect(clampPinnedCounts(6, 2, 1)).toEqual({ left: 2, right: 1 })
    expect(clampPinnedCounts(3, 9, 9)).toEqual({ left: 2, right: 0 })
    expect(clampPinnedCounts(1, 1, 1)).toEqual({ left: 0, right: 0 })
    expect(clampPinnedCounts(6, -2, Number.NaN)).toEqual({ left: 0, right: 0 })
  })
  it('pins only visible columns, leaving hidden columns unpinned', () => {
    const state = [
      { colId: 'orderNumber', hide: false },
      { colId: 'hidden', hide: true },
      { colId: 'sku', hide: false },
      { colId: 'warehouse', hide: false },
      { colId: 'actions', hide: false },
    ]
    expect(pinnedStateForVisibleColumns(state, 2, 1)).toEqual([
      { colId: 'orderNumber', pinned: 'left' },
      { colId: 'hidden', pinned: null },
      { colId: 'sku', pinned: 'left' },
      { colId: 'warehouse', pinned: null },
      { colId: 'actions', pinned: 'right' },
    ])
  })
  it('always keeps an explicitly locked right operation column pinned despite a saved middle order', () => {
    const state=[
      {colId:'order',hide:false},
      {colId:'actions',hide:false},
      {colId:'quantity',hide:false},
      {colId:'sku',hide:false},
    ]
    expect(pinnedStateForVisibleColumns(state,1,1,{right:['actions']})).toEqual([
      {colId:'order',pinned:'left'},
      {colId:'actions',pinned:'right'},
      {colId:'quantity',pinned:null},
      {colId:'sku',pinned:null},
    ])
  })
  it('allows zero pinned right columns and a hidden action without forcing it to right',()=>{
    const state=[
      {colId:'order',hide:false},
      {colId:'sku',hide:false},
      {colId:'actions',hide:false},
    ]
    expect(pinnedStateForVisibleColumns(state,1,0)).toEqual([
      {colId:'order',pinned:'left'}, {colId:'sku',pinned:null}, {colId:'actions',pinned:null},
    ])
    expect(pinnedStateForVisibleColumns([{colId:'order',hide:false},
      {colId:'actions',hide:true}],1,0)).toEqual([
      {colId:'order',pinned:null}, {colId:'actions',pinned:null},
    ])
  })
  it('preserves valid historical widths and clamps only below the shared 10px minimum',()=>{
    const state=[{colId:'order',width:200,hide:false},
      {colId:'actions',width:360,hide:false},
      {colId:'amount',width:320,hide:false},{colId:'large',width:15000},{colId:'small',width:1}]
    const original=JSON.stringify(state)
    const migrated=restoreColumnWidths(state)
    expect(migrated.map(col=>col.width)).toEqual([200,360,320,15000,10])
    expect(JSON.stringify(state)).toBe(original)
    expect(restoreColumnWidths(migrated))
      .toEqual(migrated)
  })
  it('rejects unknown and nonrepresentable widths but retains valid wide and narrow preferences', () => {
    const value = sanitizeOmsGridPreference({
      columns: [
        { colId: 'orderNumber', width: 99999, sort: 'bad', hide: false },
        { colId: 'admin', hide: false },
        { colId: 'orderNumber', hide: true },
        { colId: 'actions', width: 12, sort: 'asc' },
        { colId: 'invalid', width: Infinity },
        { colId: 'overflow', width: Number.MAX_SAFE_INTEGER+1 },
        { colId: 'tiny', width: 0 },
      ],
      pinnedLeft: 1, pinnedRight: 1, density: 'standard', pageSize: 250,
    }, ['orderNumber', 'actions', 'invalid', 'overflow', 'tiny'])
    expect(value?.columns).toHaveLength(5)
    expect(value?.columns[0]).toMatchObject({ colId: 'orderNumber', width: 99999, sort: null })
    expect(value?.columns[1]).toMatchObject({ colId: 'actions', width: 12, sort: 'asc' })
    expect(value?.columns[2].width).toBeUndefined()
    expect(value?.columns[3].width).toBeUndefined()
    expect(value?.columns[4].width).toBe(10)
    expect(value?.pageSize).toBe(50)
    expect(value?.density).toBe('standard')
    expect(sanitizeOmsGridPreference({ columns: [] }, ['orderNumber'])).toBeNull()
  })
  it('round-trips the all-rows pagination preference without treating it as NaN', () => {
    const saved = sanitizeOmsGridPreference({
      columns: [{ colId: 'orderNumber', hide: false }],
      pinnedLeft: 0, pinnedRight: 0, density: 'compact', pageSize: 'all',
    }, ['orderNumber'])
    expect(saved?.pageSize).toBe('all')
    expect(sanitizeOmsGridPreference(saved, ['orderNumber'])?.pageSize).toBe('all')
  })
})

it('imports only permitted native preference keys in stored order',()=>{
  const value=sanitizeLegacyNativeGridPreference({columns:[{key:'b',visible:false},{key:'secret',visible:true},{key:'b',visible:true},{key:'a',visible:true}]},['a','b'],1,0)
  expect(value?.columns).toEqual([{colId:'b',hide:true},{colId:'a',hide:false}])
  expect(sanitizeLegacyNativeGridPreference({columns:[{key:'secret',visible:true}]},['a'],1,0)).toBeNull()
})

it('preserves 743 large registry columns under preference size cap',()=>{
 const columns=Array.from({length:743},(_,i)=>({colId:'of__warehouse_dispatch_history__field_'+i,hide:i%3!==0,width:i===0?10:i===1?15000:180,sort:null}))
 const state={version:1 as const,columns,pinnedLeft:0,pinnedRight:1,density:'compact' as const,pageSize:50}
 const payload=serializeOmsGridPreference(state)
 expect(JSON.stringify(payload).length).toBeLessThan(65535)
 expect(sanitizeOmsGridPreference(payload,columns.map(c=>c.colId))).toEqual(state)
})

it('merges previous visible canonical field into surviving legacy display column',()=>{
 const value={columns:[{colId:'sku',hide:true,width:240},{colId:'of__derived__sku_display',hide:false,width:180},{colId:'of__order_items__sku',hide:false}]}
 const restored=sanitizeOmsGridPreference(value,['sku','of__order_items__sku'],{of__derived__sku_display:'sku'})
 expect(restored?.columns.map(c=>[c.colId,c.hide,c.width])).toEqual([['sku',false,240],['of__order_items__sku',false,undefined]])
})

it('migrates V1 pins from the saved order and hides every new optional field',()=>{
 const old={version:1 as const,columns:[{colId:'sku',hide:false},{colId:'barcode_69',hide:false},{colId:'actions',hide:false}],pinnedLeft:1,pinnedRight:1,density:'compact' as const,pageSize:50}
 const fixed=resolveFixedColumnIds(old)
 const upgraded=[{colId:'new_front',hide:false},{colId:'actions',hide:false},{colId:'new_end',hide:false},{colId:'barcode_69'},{colId:'sku'}]
 const restored=restoreSavedGridColumns(old.columns,upgraded,fixed,new Set())
 expect(restored.map(c=>[c.colId,c.hide,c.pinned])).toEqual([['sku',false,'left'],['barcode_69',false,null],['new_front',true,null],['new_end',true,null],['actions',false,'right']])
})
it('retains the identity, direction and order of multiple pins regardless of new definitions',()=>{
 const saved={version:1 as const,columns:['a','b','middle','d','e'].map(colId=>({colId,hide:false})),pinnedLeft:2,pinnedRight:2,fixedLeftIds:['b','a'],fixedRightIds:['e','d'],density:'compact' as const,pageSize:50}
 const fixed=resolveFixedColumnIds(saved)
 const result=restoreSavedGridColumns(saved.columns,[...saved.columns,{colId:'new',hide:false}],fixed,new Set())
 expect(result.map(c=>c.colId)).toEqual(['b','a','middle','new','e','d'])
 expect(result.find(c=>c.colId==='new')?.hide).toBe(true)
 expect(sanitizeOmsGridPreference(serializeOmsGridPreference(saved),saved.columns.map(c=>c.colId))?.fixedRightIds).toEqual(['e','d'])
})

it('changing left count cannot shrink or reorder right pins and vice versa',()=>{
 const fixed={left:['a','b'],right:['e','d']}
 const columns=['a','b','c','d','e'].map(colId=>({colId,hide:false}))
 expect(resizeFixedSide(fixed,'left',99,columns)).toEqual(fixed)
 expect(resizeFixedSide(fixed,'right',99,columns)).toEqual(fixed)
 expect(resizeFixedSide(fixed,'left',1,columns)).toEqual({left:['a'],right:['e','d']})
 expect(resizeFixedSide(fixed,'right',1,columns)).toEqual({left:['a','b'],right:['e']})
})
it('keeps unavailable fixed IDs reserved across schema changes',()=>{
 const raw={version:1,columns:[{colId:'a',hide:false},{colId:'b',hide:false},{colId:'c',hide:false}],fixedLeftIds:['a'],fixedRightIds:['c'],pinnedLeft:1,pinnedRight:1}
 const restricted=sanitizeOmsGridPreference(raw,['a','b'])!
 expect(restricted.fixedRightIds).toEqual(['c'])
 expect(restoreSavedGridColumns(restricted.columns,[{colId:'a'},{colId:'b'},{colId:'new'}],resolveFixedColumnIds(restricted),new Set()).find(c=>c.colId==='new')?.pinned).toBeNull()
})

it('refuses to infer old pin identities when current locks would change the saved sides',()=>{
 const raw={version:1,columns:['a','actions','middle','z'].map(colId=>({colId,hide:false})),pinnedLeft:1,pinnedRight:1}
 const value=sanitizeOmsGridPreference(raw,raw.columns.map(c=>c.colId))!
 expect(verifyLegacyFixedIds(raw,value,raw.columns,new Set(),{right:['actions']})).toBeNull()
 expect(verifyLegacyFixedIds(raw,value,raw.columns,new Set())).toEqual({left:['a'],right:['z']})
})
it('refuses to migrate missing visible legacy columns or an added default-visible field that displaces a pin',()=>{
 const raw={version:1,columns:['a','b','c'].map(colId=>({colId,hide:false})),pinnedLeft:1,pinnedRight:1}
 const value=sanitizeOmsGridPreference(raw,['a','b','c'])!
 expect(verifyLegacyFixedIds(raw,value,[{colId:'a'},{colId:'b'}],new Set())).toBeNull()
 expect(verifyLegacyFixedIds(raw,value,[...raw.columns,{colId:'new',hide:false}],new Set())).toBeNull()
 expect(verifyLegacyFixedIds(raw,value,[...raw.columns,{colId:'new',hide:true}],new Set())).toEqual({left:['a'],right:['c']})
})

it('retains the default-hidden identity across reloads even after a user explicitly displays the new field',()=>{
 const raw={version:1,columns:['a','new','c'].map(colId=>({colId,hide:false})),pinnedLeft:1,pinnedRight:1,fixedLeftIds:['a'],fixedRightIds:['c'],defaultHiddenIds:['new']}
 const value=sanitizeOmsGridPreference(raw,['a','new','c'])!
 expect(value.defaultHiddenIds).toEqual(['new'])
 expect(sanitizeOmsGridPreference(serializeOmsGridPreference(value),['a','new','c'])?.defaultHiddenIds).toEqual(['new'])
})

it('preserves metadata for temporarily unauthorized fields without rendering them',()=>{
 const raw={version:1,columns:[{colId:'a',hide:false,width:160},{colId:'restricted',hide:false,width:203},{colId:'c',hide:false,width:180}],fixedLeftIds:['restricted','a'],fixedRightIds:['c'],pinnedLeft:2,pinnedRight:1}
 const kept=retainOmsGridPreference(raw,['a','c'])!
 const fixed=resolveFixedColumnIds(kept)
 const visible=restoreSavedGridColumns(kept.columns,[{colId:'a'},{colId:'c'}],fixed,new Set())
 expect(visible.map(c=>c.colId)).toEqual(['a','c'])
 const edited=mergeUnavailableGridColumns([{colId:'a',hide:false,width:200},{colId:'c',hide:false,width:181}],kept.columns,new Set(['a','c']))
 expect(edited.map(c=>c.colId)).toEqual(['a','restricted','c'])
 expect(edited[1]).toMatchObject({colId:'restricted',width:203,hide:false})
 const restored=restoreSavedGridColumns(edited,[{colId:'a'},{colId:'restricted'},{colId:'c'}],fixed,new Set())
 expect(restored.map(c=>[c.colId,c.pinned])).toEqual([['restricted','left'],['a','left'],['c','right']])
 expect(restored[0].width).toBe(203)
})


it('hides an optional pinned action column without moving its saved right identity',()=>{
  const columns = [{colId:'order',hide:true,width:160},{colId:'status',hide:false,width:110},{colId:'actions',hide:true,width:170}]
  const fixed = {left:['order'],right:['actions']}
  const result=restoreSavedGridColumns(columns,columns,fixed,new Set(),new Set(['actions']))
  expect(result.map(c=>[c.colId,c.hide,c.pinned,c.width])).toEqual([
    ['order',false,'left',160],['status',false,null,110],['actions',true,'right',170],
  ])
  expect(restoreSavedGridColumns(columns,columns,fixed,new Set(['actions']),new Set(['actions'])).at(-1)?.hide).toBe(false)
})
