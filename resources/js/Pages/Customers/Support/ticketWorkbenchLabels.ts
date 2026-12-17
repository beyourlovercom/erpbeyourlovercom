const labels: Record<string, string> = {
  open:'待处理',waiting_customer:'等待客户',waiting_internal:'内部处理中',resolved:'已解决',closed:'已关闭',
  low:'低',normal:'普通',high:'高',urgent:'紧急',unconfirmed:'待判定',factory:'工厂',warehouse:'仓库',carrier:'承运商',operations:'运营',customer:'客户',
  charging:'充电故障',function:'功能失效',structure:'结构问题',appearance:'外观问题',packaging:'包装问题',wrong_item:'错发',missing_item:'漏发',lost:'物流丢件',transport_damage:'运输损坏',usage:'使用问题',other:'其他',
  replacement:'补发',original:'原履约',superseded_original:'历史原履约'
}
export const label = (value:string|null|undefined) => value ? labels[value] ?? value : '—'
export const statuses=['open','waiting_customer','waiting_internal','resolved','closed']
export const priorities=['low','normal','high','urgent']
