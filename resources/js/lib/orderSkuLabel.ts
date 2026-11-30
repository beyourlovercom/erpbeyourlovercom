/** Presentation only. Do not use the returned label for SKU matching or exports. */
export function orderSkuLabel(item: {sku?: string|null; sku_display?: string|null; product_summary?: string|null} | null | undefined): string {
  return item?.sku?.trim() || '无SKU'
}

/** Each item gets its own 20-character budget (including the ellipsis). */
export function compactMaterialName(name?: string|null): string {
  const chars = Array.from(name?.trim() || '')
  return chars.length > 20 ? chars.slice(0, 19).join('') + '…' : chars.join('')
}

export function orderMaterialNames(items: ReadonlyArray<{material_full_name?: string|null}>): string {
  return items.map(item => compactMaterialName(item.material_full_name)).filter(Boolean).join('；') || '—'
}
