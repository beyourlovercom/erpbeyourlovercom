// Shared rule for every Unified Grid V2 cell. Never copy from an editor,
 // row action, link, image or selection control.
const interactive = 'input,textarea,select,button,a[href],[contenteditable]:not([contenteditable="false"]),[role="button"],[role="link"],[role="checkbox"],[role="switch"],[role="combobox"],[data-grid-no-copy],.ag-cell-inline-editing,.ag-cell-popup-editing,.ag-selection-checkbox,img'
export function readonlyCellText(options:{target:EventTarget|null;editable:boolean;columnId:string;mode?:string;value:unknown;formatted?:unknown}):string|null {
 const {target,editable,columnId,mode,value,formatted}=options
 if(editable||['link','image','actions'].includes(mode??'')||/^(?:actions?|selection|ag-Grid-SelectionColumn)(?:$|[-_])/i.test(columnId))return null
 if(!(target instanceof Element))return null
 const cell=target.closest('.ag-cell')
 if(!cell||target.closest(interactive)||cell.matches(interactive)||cell.querySelector(interactive))return null
 const rendered=typeof (cell as HTMLElement).innerText==='string'?(cell as HTMLElement).innerText:cell.textContent
 const text=(rendered??'').trim()
 if(text&&text!=='—')return text
 const fallback=formatted??value
 if(typeof fallback==='string'||typeof fallback==='number'||typeof fallback==='boolean')return String(fallback).trim()||null
 return null
}
export async function writeReadonlyCellText(text:string,container:HTMLElement=document.body):Promise<boolean>{
 if(navigator.clipboard?.writeText){
  try{await navigator.clipboard.writeText(text);return true}catch{/* non-secure local LAN or denied permission */}
 }
 const active=document.activeElement as HTMLElement|null
 const selection=window.getSelection()
 const ranges=selection?Array.from({length:selection.rangeCount},(_,i)=>selection.getRangeAt(i).cloneRange()):[]
 const node=document.createElement('textarea')
 node.value=text;node.readOnly=true;node.style.cssText='position:fixed;left:-9999px;top:0;opacity:0;pointer-events:none'
 container.appendChild(node)
 try{node.focus({preventScroll:true});node.select();return typeof document.execCommand==='function'&&document.execCommand('copy')}
 catch{return false}
 finally{
  node.remove();active?.focus?.({preventScroll:true})
  if(selection){selection.removeAllRanges();for(const range of ranges){try{selection.addRange(range)}catch{/* DOM changed */}}}
 }
}
