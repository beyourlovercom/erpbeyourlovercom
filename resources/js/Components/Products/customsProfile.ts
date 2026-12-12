export const customsFields = [
  { key: 'customs_us_title', region: 'us', label: '英文申报品名', money: false },
  { key: 'customs_us_chinese_title', region: 'us', label: '中文申报品名', money: false },
  { key: 'customs_us_unit_usd', region: 'us', label: '单件申报参考金额（USD）', money: true },
  { key: 'customs_us_evidence', region: 'us', label: '估价依据 / 资料编号', money: false },
  { key: 'customs_other_title', region: 'other', label: '英文申报品名', money: false },
  { key: 'customs_other_chinese_title', region: 'other', label: '中文申报品名', money: false },
  { key: 'customs_other_unit_usd', region: 'other', label: '单件申报参考金额（USD）', money: true },
  { key: 'customs_other_evidence', region: 'other', label: '估价依据 / 资料编号', money: false },
] as const
export const customsRegions = [{ key: 'us', label: '美国' }, { key: 'other', label: '其他国家' }] as const
export type CustomsField = typeof customsFields[number]['key']
export type CustomsValues = Record<CustomsField, string>
export function customsInitial(product: Partial<Record<CustomsField, unknown>> = {}): CustomsValues {
  return Object.fromEntries(customsFields.map(field => [field.key, String(product[field.key] ?? '')])) as CustomsValues
}
