import assert from 'node:assert/strict'
import test from 'node:test'
import { observedNewSyncCycle, successfulSyncPoll, failedSyncPoll, requestFolderSync, summarizeSyncAttempts, syncStatusDetail, syncStatusLabel } from '../apps/web/src/lib/sync-receipts.ts'

const snap=(state='queued',requested=100,completed=90)=>({state,requested,completed,pendingCount:1,messageCount:12})
const rejectPost=()=>{throw new Error('connection lost')}
const run=async (before,after,submit=rejectPost,previous)=>{
  let reads=0,posts=0
  const result=await requestFolderSync({
    read:async()=>{const r=[before,after][reads++];if(r instanceof Error)throw r;return r},
    submit:async()=>{posts++;return submit()},
  },previous)
  assert.equal(posts,1,'one POST only')
  return {result,reads,posts}
}
test('unchanged queued or running after response loss is uncertain',async()=>{
  for(const state of ['queued','running']){
    const {result,reads}=await run(snap(state),snap(state))
    assert.equal(result.outcome,'uncertain')
    assert.equal(reads,2)
    assert.equal(result.stale,false)
  }
})
test('a newer completion alone may be the old request or another page',async()=>{
  assert.equal((await run(snap('running',100,90),snap('queued',100,101))).result.outcome,'uncertain')
  assert.equal((await run(snap('running',100,90),snap('idle',100,102))).result.outcome,'uncertain')
})
test('fresh monotonic requested receipt is observed, never asserted as exact POST acknowledgment',async()=>{
  const {result}=await run(snap('idle',100,110),snap('queued',120,110))
  assert.equal(result.outcome,'observed')
  assert.equal(result.receipt.requested,120)
  assert.match(summarizeSyncAttempts([result]),/新同步周期（无法确认触发者）/)
  assert.equal(observedNewSyncCycle(snap('idle',100,110),snap('queued',120,100)),false)
  assert.equal(observedNewSyncCycle(snap('idle',100,110),snap('queued',99,120)),false)
  assert.equal(observedNewSyncCycle(snap('idle',100,110),snap('queued',Number.NaN,110)),false)
  assert.equal(observedNewSyncCycle(snap('not_started',null,null),snap('queued',120,null)),true)
})
test('missing baseline never infers fresh acceptance from timestamps or queued state',async()=>{
  const {result}=await run(new Error('baseline lost'),snap('running',999,990))
  assert.equal(result.outcome,'uncertain')
  assert.equal(result.stale,false)
})
test('poll failure retains last verified metadata while marking stale',()=>{
  const before={receipt:snap('idle',100,110),stale:false,outcome:'accepted'}
  const failed=failedSyncPoll(before)
  assert.deepEqual(failed,{receipt:before.receipt,stale:true,outcome:'accepted'})
  assert.equal(syncStatusLabel(failed),'状态待核实')
  assert.match(syncStatusDetail('inbox',failed),/上次已核实状态 空闲/)
  assert.match(syncStatusDetail('inbox',failed),/请求 .* · 最近处理/)
  assert.equal(failedSyncPoll(undefined).receipt,null)
  assert.deepEqual(successfulSyncPoll(failed,snap('running',120,110)),{receipt:snap('running',120,110),stale:false,outcome:'accepted'})
})
test('lost before and readback preserve older receipt, never treated as a baseline',async()=>{
  const before={receipt:snap('idle',100,110),stale:false,outcome:'accepted'}
  const {result}=await run(new Error('baseline lost'),new Error('readback lost'),rejectPost,before)
  assert.deepEqual(result,{receipt:before.receipt,stale:true,outcome:'uncertain'})
})
test('202 acknowledgment is accepted, not completion; per folder rejection is separate',async()=>{
  const accepted=(await run(snap(),new Error('must not read back'),async()=>snap('queued',100,90))).result
  assert.equal(accepted.outcome,'accepted')
  assert.equal(accepted.receipt.state,'queued')
  const rejected=(await run(snap('idle'),new Error('must not read back'),()=>{throw {statusCode:403}})).result
  assert.equal(rejected.outcome,'rejected')
  const uncertain=(await run(snap(),snap())).result
  assert.equal(summarizeSyncAttempts([accepted,rejected,uncertain]),'同步任务：已受理 1，待核实 1，拒绝 1。受理不等于同步完成。')
  assert.match(syncStatusDetail('sent',rejected),/已发送.*本次请求被拒绝/)
  assert.match(syncStatusDetail('inbox',accepted),/待导入 1/)
})
