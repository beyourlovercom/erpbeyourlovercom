import { beforeEach,describe,expect,it,vi } from 'vitest'
import axios from 'axios'
import { clearAccountWorkspaces,loadAccountWorkspace,queueAccountWorkspace } from './workspaceAccountPreferences'
import { visitWorkspaceTab,toggleWorkspacePin } from './workspaceTabs'
vi.mock('axios',()=>({default:{get:vi.fn(),put:vi.fn()}}))
beforeEach(()=>{clearAccountWorkspaces();vi.resetAllMocks()})
const tabs=visitWorkspaceTab([], '/orders','订单',100).tabs
describe('account workspace persistence',()=>{
  it('never adopts a response belonging to another account or overwrites on read failure',async()=>{
    vi.mocked(axios.get).mockResolvedValue({data:{userId:9,value:{version:3,tabs}}})
    expect(await loadAccountWorkspace(7)).toBeNull()
    const error=vi.fn()
    queueAccountWorkspace(7,tabs,'/orders',error)
    expect(axios.put).not.toHaveBeenCalled()
    expect(error).toHaveBeenCalled()
  })
  it('serializes rapid pin changes and avoids duplicate writes for unchanged active entry',async()=>{
    vi.mocked(axios.get).mockResolvedValue({data:{userId:7,value:null}})
    await loadAccountWorkspace(7)
    let finish!:()=>void
    vi.mocked(axios.put).mockImplementationOnce(()=>new Promise(resolve=>{finish=()=>resolve({data:{}})})).mockResolvedValue({data:{}})
    queueAccountWorkspace(7,tabs,'/orders')
    const pinned=toggleWorkspacePin(tabs,'/orders').tabs
    queueAccountWorkspace(7,pinned,'/orders')
    expect(axios.put).toHaveBeenCalledTimes(1)
    finish()
    await vi.waitFor(()=>expect(axios.put).toHaveBeenCalledTimes(2))
    await Promise.resolve()
    queueAccountWorkspace(7,[{...pinned[0],lastUsed:999}],'/orders')
    expect(axios.put).toHaveBeenCalledTimes(2)
    expect(vi.mocked(axios.put).mock.calls[1][1]).toMatchObject({value:{userId:7,tabs:[{href:'/orders',pinned:true}]}})
  })
  it('discards queued old-session writes and reloads after logout',async()=>{
    vi.mocked(axios.get).mockResolvedValue({data:{userId:7,value:null}})
    await loadAccountWorkspace(7)
    let finish!:()=>void
    vi.mocked(axios.put).mockImplementationOnce(()=>new Promise(resolve=>{finish=()=>resolve({data:{}})}))
    queueAccountWorkspace(7,tabs,'/orders')
    queueAccountWorkspace(7,toggleWorkspacePin(tabs,'/orders').tabs,'/orders')
    clearAccountWorkspaces()
    finish()
    await Promise.resolve()
    expect(axios.put).toHaveBeenCalledTimes(1)
    await loadAccountWorkspace(7)
    expect(axios.get).toHaveBeenCalledTimes(2)
  })
})
