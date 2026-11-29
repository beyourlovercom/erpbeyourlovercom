import {describe,it,expect,vi} from 'vitest'
import {readonlyCellText,writeReadonlyCellText} from './readonlyCellClipboard'
const cell=(html:string)=>{const el=document.createElement('div');el.className='ag-cell';el.innerHTML=html;return el}
const pick=(target:Element,options:Partial<Parameters<typeof readonlyCellText>[0]>={})=>readonlyCellText({target,editable:false,columnId:'status',value:null,...options})
describe('global readonly cell double click copy',()=>{
 it('copies the complete displayed value, preserving zero and false',()=>{
  expect(pick(cell('<span>Full display value</span>').firstElementChild!)).toBe('Full display value')
  expect(pick(cell('0'))).toBe('0')
  expect(pick(cell('false'))).toBe('false')
  expect(pick(cell('—'))).toBeNull()
 })
 it('excludes editable cells, link cells and all action/control targets',()=>{
  expect(pick(cell('Edit value'),{editable:true})).toBeNull()
  for(const html of ['<input value="x">','<button>Save</button>','<a href="/orders/1">order</a>','<img src="/x">','<span contenteditable="true">x</span>','<div role="checkbox">x</div>']){
   const el=cell(html);expect(pick(el.firstElementChild!)).toBeNull();expect(pick(el)).toBeNull()
  }
  expect(pick(cell('Action'),{columnId:'actions'})).toBeNull()
  expect(pick(cell('Link'),{mode:'link'})).toBeNull()
 })
 it('writes using browser clipboard and reports actual success',async()=>{
  const original=Object.getOwnPropertyDescriptor(navigator,'clipboard')
  const write=vi.fn().mockResolvedValue(undefined)
  Object.defineProperty(navigator,'clipboard',{configurable:true,value:{writeText:write}})
  try{expect(await writeReadonlyCellText('complete text')).toBe(true);expect(write).toHaveBeenCalledWith('complete text')}
  finally{if(original)Object.defineProperty(navigator,'clipboard',original);else Reflect.deleteProperty(navigator,'clipboard')}
 })
})
