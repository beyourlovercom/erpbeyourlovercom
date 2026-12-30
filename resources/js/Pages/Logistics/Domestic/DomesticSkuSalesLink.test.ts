import {mount,flushPromises} from '@vue/test-utils'
import {describe,it,expect,vi} from 'vitest'
import Cell from './DomesticGridPendingSkuCell.vue'
import {globalFeedback} from '../../../lib/globalFeedback'
import * as clipboard from '../../../Components/DataGrid/readonlyCellClipboard'
describe('domestic SKU storefront copy',()=>{
  it('copies each exact link without bubbling row actions, and leaves unmapped SKU unavailable',async()=>{
    const write=vi.spyOn(clipboard,'writeReadonlyCellText').mockResolvedValue(true)
    const params={data:{id:1,sku:'A / B / C',sku_items:[{sku:'A',sales_url:'https://www.beyourlover.com/a/'},{sku:'B',sales_url:'https://www.beyourlover.com/b/'},{sku:'C',sales_url:null}]},
      showBarcodeControls:false,showBarcode:vi.fn(),preview:()=>null,error:()=>'',loading:()=>false}
    const parent=document.createElement('div');document.body.appendChild(parent)
    const rowClick=vi.fn();parent.addEventListener('click',rowClick)
    const wrapper=mount(Cell,{props:{params},attachTo:parent})
    const buttons=wrapper.findAll('[data-testid="copy-product-sales-link"]')
    expect(buttons).toHaveLength(2)
    await buttons[1].trigger('click');await flushPromises()
    expect(write).toHaveBeenCalledExactlyOnceWith('https://www.beyourlover.com/b/')
    expect(globalFeedback.value.state).toBe('SUCCESS')
    expect(rowClick).not.toHaveBeenCalled()
    expect(wrapper.get('.domestic-sales-link-unavailable').attributes('title')).toContain('暂无')
    expect(params.showBarcode).not.toHaveBeenCalled()
    await wrapper.get('.domestic-sales-sku-pair span').trigger('dblclick');await flushPromises()
    expect(write).toHaveBeenLastCalledWith('A / B / C')
    write.mockResolvedValue(false)
    await buttons[0].trigger('click');await flushPromises()
    expect(globalFeedback.value.state).toBe('ERROR')
    wrapper.unmount();parent.remove();write.mockRestore()
  })
})
