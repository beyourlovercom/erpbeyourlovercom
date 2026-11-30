import axios from 'axios'
import { durableWorkspaceValue, pinnedFirst, restoreWorkspaceTabs, type WorkspaceTab } from './workspaceTabs'
const endpoint='/ui/preferences/workspace.tabs.v3'
type Value=ReturnType<typeof durableWorkspaceValue>
type State={loaded:boolean;tabs:WorkspaceTab[];load?:Promise<WorkspaceTab[]|null>;pending?:Value;writing:boolean;persisted?:string}
const states=new Map<number,State>()
// Inertia can log out and sign in without a document reload. Do not keep
// an account workspace or queued saves alive across that boundary.
export function clearAccountWorkspaces(){
  for(const s of states.values()){s.pending=undefined;s.loaded=false}
  states.clear()
}
const fingerprint=(value:Value)=>JSON.stringify({active:value.active,tabs:value.tabs.map(t=>[t.href,t.pinned,t.pinOrder??null])})

function state(id:number):State{
  let s=states.get(id)
  if(!s){s={loaded:false,tabs:[],writing:false};states.set(id,s)}
  return s
}
export async function loadAccountWorkspace(id:number):Promise<WorkspaceTab[]|null>{
  const s=state(id)
  if(s.loaded)return s.tabs
  if(!s.load)s.load=(async()=>{
    try{
      const response=await axios.get(endpoint)
      if(response.data?.userId!==id||states.get(id)!==s)return null
      const value=response.data?.value
      s.loaded=true
      if(value?.version===3){
        s.tabs=pinnedFirst(restoreWorkspaceTabs(JSON.stringify(value.tabs)))
        return s.tabs
      }
      return null // first use: import only this account's existing session bookmarks
    }catch{return null}finally{s.load=undefined}
  })()
  return s.load
}
export function queueAccountWorkspace(id:number,tabs:WorkspaceTab[],active:string|null,onError?:()=>void){
  const s=state(id)
  // If read failed, do not overwrite an unknown server workspace.
  if(!s.loaded){onError?.();return}
  s.tabs=pinnedFirst(tabs)
  const value=durableWorkspaceValue(tabs,active,id)
  const signature=fingerprint(value)
  if(signature===s.persisted&&!s.pending&&!s.writing)return
  s.pending=value
  if(s.writing)return
  s.writing=true
  void (async()=>{
    try{
      while(s.pending&&states.get(id)===s){
        const next=s.pending;s.pending=undefined
        await axios.put(endpoint,{value:next})
        s.persisted=fingerprint(next)
      }
    }catch{s.pending=undefined;s.persisted=undefined;onError?.()}
    finally{s.writing=false}
  })()
}
