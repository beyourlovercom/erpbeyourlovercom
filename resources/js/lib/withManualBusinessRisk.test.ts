import {describe,expect,it,vi} from 'vitest'
import {withManualBusinessRisk} from './withManualBusinessRisk'

const challenge={isAxiosError:true,response:{status:409,data:{error_code:'MANUAL_BUSINESS_RISK_CONFIRMATION_REQUIRED',confirmation:'token',warnings:['历史记录风险']}}}

describe('manual business risk confirmation',()=>{
  it('does not submit again when employee cancels',async()=>{
    const submit=vi.fn().mockRejectedValueOnce(challenge)
    expect(await withManualBusinessRisk('订单 1',{tracking_number:'A'},submit,()=>false)).toBeNull()
    expect(submit).toHaveBeenCalledTimes(1)
  })
  it('sends the same action and payload once with the issued confirmation',async()=>{
    const submit=vi.fn().mockRejectedValueOnce(challenge).mockResolvedValueOnce('actual-result')
    expect(await withManualBusinessRisk('订单 1',{tracking_number:'A'},submit,()=>true)).toBe('actual-result')
    expect(submit.mock.calls).toEqual([[{tracking_number:'A'}],[{tracking_number:'A',risk_confirmation:'token'}]])
  })
  it('never auto-confirms a changed challenge or treats a normal conflict as a warning',async()=>{
    const submit=vi.fn().mockRejectedValue(challenge)
    await expect(withManualBusinessRisk('订单 1',{},submit,()=>true)).rejects.toBe(challenge)
    expect(submit).toHaveBeenCalledTimes(2)
    const normal={isAxiosError:true,response:{status:409,data:{message:'费用审核未通过'}}}
    const rejected=vi.fn().mockRejectedValue(normal)
    const confirm=vi.fn(()=>true)
    await expect(withManualBusinessRisk('订单 1',{},rejected,confirm)).rejects.toBe(normal)
    expect(confirm).not.toHaveBeenCalled()
    expect(rejected).toHaveBeenCalledTimes(1)
  })
})
