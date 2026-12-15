import axios from 'axios'
export type CostGroup = {warehouse_code:string;warehouse_name:string;carrier:string|null;service:string|null;status:string;reason:string|null;amount_cny:number|null;native_totals:Record<string,number>|null;measurement:{weight_kg:number;dimensions_cm:number[]|null;basis:string}|null;rate?:{service?:string;version_number?:number;version_status?:string;extra_item_usd?:number|null}|null}
export type AllocationCost = {confirmation_token?:string;confirmation_status?:string;confirmed_by?:number;confirmed_at?:string;requires_confirmation:boolean;known_subtotal_cny:number|null;total_cny:number|null;known_group_count:number;unknown_group_count:number;partial_group_count:number;groups:CostGroup[];factory_default_reference?:{amount_cny:number|null;native_totals:Record<string,number>|null;service:string|null}|null}
export async function fetchAllocationCost(orderId:number,payload:Record<string,unknown>,signal?:AbortSignal):Promise<AllocationCost>{
  const {data}=await axios.post<AllocationCost>('/logistics/orders/'+orderId+'/fulfillment-allocation/cost-preview',payload,{signal,headers:{Accept:'application/json'}})
  if(!Array.isArray(data?.groups)||typeof data.confirmation_token!=='string')throw new Error('费用预估返回无效')
  return data
}
export function costMoney(amount:number|null|undefined){return amount==null?'—':'¥'+Number(amount).toFixed(2)}
export function costNative(t:Record<string,number>|null|undefined){return Object.entries(t??{}).map(([c,v])=>c+' '+Number(v).toFixed(2)).join(' + ')}


// Explain the submitted service's evidence, not the cheapest warehouse card.
export const allocationCostReasonLabels:Record<string,string>={
 selected_service_rate_missing:'所选仓库及实际渠道缺少对应费率',
 public_usps_weight_only_reference:'USPS 官方公开费率 · 仅实重参考，未计体积重及尺寸附加费，非仓库协议价',
 public_zone_base_reference_only:'USPS 官方公开基础运费参考，非仓库协议价',
 public_zone_reference_only:'当前 USPS 公开费率仅供分区参考，缺少可用于该实际渠道的有效运费',
 rate_version_ambiguous:'对应报价版本不唯一，需核实',
 eligibility_unconfirmed:'渠道适用性尚未确认',
 missing_packaging_standard:'缺少商品重量',missing_destination:'缺少有效目的国',
 unresolved_product:'实际发货商品未确认',dimensions_unavailable:'缺少包装尺寸，未核算体积重',
 unapproved_transport_reference:'未审核基础运输费，其他费用可能未包含',
 incomplete_rate:'报价或费用项目不完整',fx_unavailable:'汇率不可用',
 rate_scope_missing:'缺少对应报价',supplier_catalog_restriction:'原报价明确限制货物类型，渠道不适用',
 rule_unsupported:'计费规则待核实',postal_zone_missing_or_ambiguous:'邮编分区待核实',
 postal_rate_excluded:'邮编不适用',weight_band_missing_or_ambiguous:'未匹配重量档',
}
export const allocationCostStatusLabels:Record<string,string>={
 estimated:'完整预估',partial_reference:'部分估算 / 未审核报价参考',
 native_only:'仅原币参考',unavailable:'无法估算实际选定渠道',
}
export function allocationCostReason(reason:string|null|undefined):string {
 return reason?(allocationCostReasonLabels[reason]??('费用依据待核实（'+reason+'）')):''
}
