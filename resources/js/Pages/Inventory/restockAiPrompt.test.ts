import { describe, expect, it } from 'vitest'
import { buildRestockAiPrompt } from './restockAiPrompt'

describe('PL V2.1 AI prompt', () => {
  it('requires both inputs and includes current PI and exact order reference', () => {
    const prompt = buildRestockAiPrompt('UAT-CANADA-AI-204',[{sku:'VA617A-GREEN',warehouse_sku:'VA617A-GREEN',description:'617 绿色',code:'1VA617A04C040',actual_qty:12}])
    for (const value of ['V2.1','V1 PI Excel','工厂手写实际装箱清单','UAT-CANADA-AI-204','VA617A-GREEN','1VA617A04C040','617 绿色','"qty":12','缺少任一资料','不读取历史 PL']) expect(prompt).toContain(value)
    const schema = JSON.parse(prompt.slice(prompt.indexOf('{\n  "schema_version"'),prompt.lastIndexOf('}\n以上')+1))
    expect(schema.schema_version).toBe('1.0')
    expect(schema.reference).toBe('UAT-CANADA-AI-204')
    expect(schema.cartons[0].weight_kg).toBeNull()
  })
  it('allows evidence-based prefill without forcing PI quantities', () => {
    const prompt=buildRestockAiPrompt('CA',[])
    for (const value of ['合理推断','凡推断均在 uncertain_fields','不得把计划数量当成实发数量','保留实际箱号','raw_text','52.5×49×33.2 cm','不得为了让 PI 与 PL 一致','待人工审核']) expect(prompt).toContain(value)
  })
})
