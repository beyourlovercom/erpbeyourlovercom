import { onBeforeUnmount } from 'vue'
import { usePage } from '@inertiajs/vue3'
import { isPilotTarget, pilotBusy, pilotCatalogue } from './workspaceKeepAlivePilot'
import { safeWorkspaceHref, workspaceKey } from './workspaceTabs'

const chunks=import.meta.glob('../Pages/**/*.vue')
const warmed=new Set<string>()
export const WORKSPACE_NAVIGATION_EVENT='erp:workspace-sidebar-open'

// This event is only accepted by the existing authorized workspace owner.
// Fallback remains a normal Inertia request; no business data is prefetched.
export function requestWorkspaceNavigation(href:string):boolean {
  const safe=safeWorkspaceHref(href)
  if(!safe||typeof window==='undefined')return false
  return !window.dispatchEvent(new CustomEvent(WORKSPACE_NAVIGATION_EVENT,{cancelable:true,detail:{href:safe}}))
}

export function useWorkspaceNavigation(){
  const page=usePage()
  let timer:ReturnType<typeof setTimeout>|undefined
  const cancelWarm=()=>{if(timer!==undefined){clearTimeout(timer);timer=undefined}}
  onBeforeUnmount(cancelWarm)
  const warm=(href:string)=>{
    cancelWarm()
    if(page.props.workspaceKeepAlivePilot!==true||!isPilotTarget(href,page.props.workspaceKeepAliveExpanded===true)||pilotBusy())return
    const key=workspaceKey(href)
    const component=key?pilotCatalogue[key]?.component:undefined
    if(!component||warmed.has(component))return
    const load=chunks['../Pages/'+component+'.vue']
    if(!load)return
    timer=setTimeout(()=>{timer=undefined;warmed.add(component);void load().catch(()=>warmed.delete(component))},120)
  }
  const cachedClick=(event:MouseEvent,href:string)=>{
    if(event.defaultPrevented||event.button!==0||event.ctrlKey||event.metaKey||event.shiftKey||event.altKey||page.props.workspaceKeepAlivePilot!==true)return
    if(requestWorkspaceNavigation(href)){event.preventDefault();event.stopImmediatePropagation()}
  }
  return {warm,cancelWarm,cachedClick}
}
