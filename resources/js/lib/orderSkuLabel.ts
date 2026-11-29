/** Presentation only. Do not use the returned label for SKU matching or exports. */
export function orderSkuLabel(item: {sku?: string|null; sku_display?: string|null; product_summary?: string|null} | null | undefined): string {
  return item?.sku_display?.trim() || item?.sku?.trim() || item?.product_summary?.trim() || '无SKU'
}
