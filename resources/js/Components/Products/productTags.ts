export type ProductTag = { id: number; name: string; color: string; sequence: number; is_active: boolean }
export type TaggedProduct = { id: number; sku: string | null; name: string; lifecycle_status: string | null; supply_type: string | null; tag_ids: number[]; tags: ProductTag[]; stock_labels: string[]; woo_sale_state: string; woo_sync_status?: string | null; woo_checked_at?: string | null }
export type ProductTagsOptions = { lifecycles: Record<string,string>; supplyTypes: Record<string,string>; tags: ProductTag[] }
export type ProductTagsDetail = ProductTagsOptions & { product: TaggedProduct }
export const protectedLifecycle = (status: string | null) => ['paused','discontinued','obsolete'].includes(status ?? '')
