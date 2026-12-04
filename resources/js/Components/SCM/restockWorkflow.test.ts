import {describe,expect,it} from 'vitest'
import {defaultWorkflow,nodeStates,workflowError} from './restockWorkflow'
const evidence={date:'2026-12-03',actor:'UAT',note:'test',source:'fixture'}
describe('SCM P1 configurable workflow',()=>{
 it('has twelve sea milestones and different express template',()=>{
  expect(defaultWorkflow('海运').nodes).toHaveLength(12)
  expect(defaultWorkflow('快递').nodes).toHaveLength(11)
 })
 it('infers earlier milestones without creating dates or modifying evidence',()=>{
  const events={customs:evidence}
  const states=nodeStates(defaultWorkflow('海运'),events)
  expect(states.find(n=>n.id==='depart')).toMatchObject({state:'inferred',event:undefined})
  expect(states.find(n=>n.id==='customs')).toMatchObject({state:'verified',event:evidence})
  expect(states.find(n=>n.id==='delivered')?.state).toBe('current')
  expect(Object.keys(events)).toEqual(['customs'])
 })
 it('supports custom nodes while preserving prior snapshots',()=>{
  const old=defaultWorkflow('海运')
  const newer=defaultWorkflow('海运')
  newer.nodes.splice(7,0,{id:'custom-hold',label:'查验'})
  newer.version++
  expect(workflowError(newer)).toBe('')
  expect(old.nodes).toHaveLength(12)
  expect(newer.nodes).toHaveLength(13)
 })
 it('rejects removal or misordering of protected closure milestones',()=>{
  const w=defaultWorkflow('海运')
  w.nodes=w.nodes.filter(n=>n.id!=='putaway')
  expect(workflowError(w)).not.toBe('')
 })
})
