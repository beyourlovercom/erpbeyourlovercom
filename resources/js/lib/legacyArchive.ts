export type LegacyRow = {
  id:number; source_row_number:number; source_order_no:string|null; source_tracking_raw:string|null
  source_status_raw:string|null; source_warehouse_raw:string|null; source_carrier_raw:string|null
  source_input_time_raw:string|null; source_sku_raw:string|null; source_quantity_raw:string|null
  filename:string; match_kind:string; duplicate_evidence:boolean; batch_state:string
  order_number:string|null; order_url:string|null
  kol_name?:string|null; kol_url?:string|null; kol_match_kind?:string|null
}
