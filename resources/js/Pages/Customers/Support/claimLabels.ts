export const claimState=(v:string)=>({draft:'待核定',ready:'待提交',submitted:'已提交',acknowledged:'已受理',disputed:'异议 / 审核中',confirmed:'已确认赔付',partial:'部分赔付',settled:'已结清',rejected:'拒赔'} as Record<string,string>)[v]??v
export const claimKind=(v:string)=>v==='factory'?'工厂追偿':'物流丢件追偿'
export const costLabel=(v:string)=>({customer_refund:'已对账实际退款（不含税）',product_cost:'产品实际成本',last_mile_cost:'尾程运费',overseas_handling_cost:'海外操作费',first_mile_cost:'头程费用'} as Record<string,string>)[v]??v
export const money=(n:number|string|null|undefined,c:string|null)=>c?c+' '+(Number(n??0)/100).toFixed(2):'待核定'
export const eventLabel=(v:string)=>({prepare:'核定费用',submit:'登记已提交',acknowledge:'登记受理',dispute:'登记异议 / 审核中',confirm:'确认赔付金额',receive:'登记实际赔付',reject:'登记拒赔',reverse_receipt:'登记赔付冲正'} as Record<string,string>)[v]??v
