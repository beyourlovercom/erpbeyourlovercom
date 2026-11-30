import { inject, onActivated, onDeactivated, onBeforeUnmount, ref } from 'vue'
import { usePage } from '@inertiajs/vue3'
import { pilotContentKey, pilotVisitStarted, pilotVisitFinished, pilotWriteStarted, pilotWriteFinished, clearPilotPages } from './workspaceKeepAlivePilot'
import { workspaceKey } from './workspaceTabs'
import { workspaceHotCache } from './workspaceHotCache'

// Only installed by audited page components. Ordinary navigation stays unchanged.
// Hold the navigation lock through response body consumption and immediate
// continuations, so an old page cannot reload the next page after its write.
export function useWorkspaceActivity(){
  const retained=inject(pilotContentKey,false)
  const active=ref(true)
  onActivated(()=>{active.value=true})
  onDeactivated(()=>{active.value=false})
  onBeforeUnmount(()=>{active.value=false})
  const request:typeof fetch=async(input,init)=>{
    if(!retained)return globalThis.fetch(input,init)
    if(!active.value)throw new DOMException('Inactive workspace','AbortError')
    const key=workspaceKey(usePage().url)
    const token={}
    const method=(init?.method??(input instanceof Request?input.method:'GET')).toUpperCase()
    const write=!['GET','HEAD','OPTIONS'].includes(method)
    pilotVisitStarted(token)
    if(write)pilotWriteStarted(token)
    try{
      const response=await globalThis.fetch(input,init)
      // These admitted call sites consume small JSON API responses; keep
      // the request locked while the network body arrives, not merely headers.
      await response.clone().arrayBuffer()
      if([401,403,419].includes(response.status)||(response.redirected&&new URL(response.url).pathname==='/login')){
        clearPilotPages();workspaceHotCache.clear()
      }
      return response
    }finally{
      setTimeout(()=>{
        if(write){pilotWriteFinished(token,key);workspaceHotCache.clear()}
        pilotVisitFinished(token)
      },0)
    }
  }
  return {active,request,retained}
}
