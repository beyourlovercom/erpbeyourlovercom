import { mount } from '@vue/test-utils'
import { defineComponent,h,KeepAlive,nextTick,provide,ref } from 'vue'
import { describe,it,expect,vi,afterEach } from 'vitest'
import { useWorkspaceActivity } from './workspaceActivity'
import { pilotBusy,pilotContentKey } from './workspaceKeepAlivePilot'
vi.mock('@inertiajs/vue3',()=>({usePage:()=>({url:'/logistics/china?view=pending'})}))
afterEach(()=>vi.unstubAllGlobals())
describe('workspace native request lifecycle',()=>{
  it('locks through a delayed response and refuses requests from a hidden instance',async()=>{
    let complete!:(value:Response)=>void
    const mock=vi.fn(()=>new Promise<Response>(resolve=>{complete=resolve}))
    vi.stubGlobal('fetch',mock)
    const visible=ref(true)
    let activity!:ReturnType<typeof useWorkspaceActivity>
    const Work=defineComponent({name:'Work',setup(){activity=useWorkspaceActivity();return()=>h('div','work')}})
    const Other=defineComponent({name:'Other',setup(){return()=>h('div','other')}})
    const Host=defineComponent({setup(){provide(pilotContentKey,true);return()=>h(KeepAlive,null,()=>h(visible.value?Work:Other))}})
    const wrapper=mount(Host)
    const pending=activity.request('/synthetic-read')
    expect(pilotBusy()).toBe(true)
    complete(new Response(JSON.stringify({ok:true}),{status:200,headers:{'Content-Type':'application/json'}}))
    await expect((await pending).json()).resolves.toEqual({ok:true})
    await new Promise(resolve=>setTimeout(resolve,15))
    expect(pilotBusy()).toBe(false)
    visible.value=false;await nextTick()
    expect(activity.active.value).toBe(false)
    await expect(activity.request('/synthetic-read')).rejects.toHaveProperty('name','AbortError')
    expect(mock).toHaveBeenCalledTimes(1)
    visible.value=true;await nextTick()
    expect(activity.active.value).toBe(true)
    wrapper.unmount()
  })
})
