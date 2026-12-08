/** V2.1: portable prompt; the ERP import schema remains 1.0. */
export type RestockAiPiLine = {
  sku: string | null
  warehouse_sku?: string
  description?: string
  name?: string
  code: string | null
  actual_qty: number
}

export function buildRestockAiPrompt(reference: string, lines: RestockAiPiLine[]): string {
  return [
    'ERP PL V2.1 — AI 智能识别提示词',
    '你是一名专业的工厂装箱单（Packing List，简称 PL）数据处理助手。你的目标是智能预填实际装箱数据，供员工人工校对，而不是一次性保证绝对准确。',
    '请同时读取我上传的两份资料：① 本次 ERP V1 PI Excel 文件（含 SKU、产品代码、名称、颜色及计划数量）；② 工厂手写实际装箱清单的拍照返图（含实际箱号、商品、数量、整箱毛重及尺寸）。如果缺少任一资料，请先提示补传，不要生成猜测结果。',
    '本次 ERP 备货单号（JSON reference 必须原样填写）：' + reference,
    '当前 V1 PI 商品参考（仅计划数量，不是实际发货事实）：' + JSON.stringify(lines.map(l => ({sku:l.sku,warehouse_sku:l.warehouse_sku,description:l.description??l.name,code:l.code,qty:l.actual_qty}))),
    '一、识别原则',
    '1. 结合 PI 的完整 SKU、仓库 SKU、产品名称、颜色、简称、产品代码和计划数量，寻找手写记录的合理对应商品。优先输出当前 ERP 的完整 SKU（含颜色后缀）；PI 文件中的别名以当前 ERP 参考为准。若两份 PI 资料或单号冲突，注明待核实，不混用其他批次。',
    '2. 工厂手写实际记录是实际装箱数量的主要依据。允许根据 PI、手写字迹、相邻记录和上下文合理推断模糊的 SKU、数量、重量和尺寸；有合理依据就预填，不要因为不能完全确定而省略。凡推断均在 uncertain_fields 中注明箱号、字段、推断值及原因，供人工核对。',
    '3. 不得把计划数量当成实发数量，不得直接把产品重量、参考箱规格当成实际整箱测量结果。没有合理依据的数据使用 null；无法识别的 SKU 或数量保留该条记录，用 null 和 raw_text 保存原始文字，并注明待补录；即使整箱商品不明，也保留实际箱号。',
    '4. 允许拼箱、新增 SKU、多发、少发。不得为了让 PI 与 PL 一致而调整实际数据。Excel 如含多个工作表，仅使用本次对应的 PI 工作表作为计划参考，不读取历史 PL、其他仓库或其他批次数据。',
    '二、装箱规则',
    '1. 按实际物理箱号逐箱输出，1–3、9–11 等范围必须展开成每箱一条记录，同一箱允许多个 SKU。',
    '2. 毛重是整箱重量，统一 kg；尺寸统一 cm。可根据纸箱尺寸量级合理推断单位，例如 525×490×332 很可能为 mm，应换算为 52.5×49×33.2 cm，并在 uncertain_fields 标注原值、换算结果与单位推断。',
    '3. 涂改时优先识别最终修改后的数据；同组箱号共享的单箱重量及尺寸可用于组内每箱，存在疑问时注明，不把整组总重误当作每箱重量。',
    '三、自动核对',
    '输出前检查实际物理箱数、逐 SKU 实际数量与 PI 计划差异、新增/缺失 SKU、多发/少发、重复或遗漏箱号以及异常重量尺寸。发现差异只需在 uncertain_fields 中说明，不擅自修改原始实际记录。每项待核实说明尽量以“第N箱”开头，方便 ERP 定位。',
    '四、输出要求',
    '两份资料齐全后，仅输出一个合法 JSON 对象，不要输出解释、Markdown、代码围栏或其他内容。使用下列结构（schema_version 保持 1.0，raw_text 为现有可选字段）：',
    JSON.stringify({schema_version:'1.0',reference,cartons:[{carton_no:1,items:[{sku:'实际识别或合理推断的SKU',qty:1,raw_text:'手写原文（可选）'}],weight_kg:null,length_cm:null,width_cm:null,height_cm:null}],uncertain_fields:[]},null,2),
    '以上箱号、SKU 和数量仅为结构示例，不得当成实际数据。所有识别结果均为待人工审核的草稿，不代表最终确认装箱。'
  ].join('\n')
}
