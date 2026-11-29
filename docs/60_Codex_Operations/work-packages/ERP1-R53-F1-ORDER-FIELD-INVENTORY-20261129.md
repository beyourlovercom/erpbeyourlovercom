# ERP1 R5.3-F1 全量订单字段盘点

基线：ERP1 main 34b2fb314ba78189d329ddb8510422dedd5f65bc。US Mac mini 独立 worktree，无 .env，SQLite :memory: 完整迁移，仅读结构与源码。未读取生产订单数据。
全库 198 张表 / 2552 个物理字段；直接关联及证据候选 54 张 / 736 字段；扩展关联候选 56 张 / 790 字段。所有其余表亦列入附录。
物理字段数不是最终可选列数；含主键、关联键、时间、技术字段。SQLite 迁移结构不等同于生产 MySQL 实际 schema。此为全量原始清册与来源索引，待 F1-B 逐项语义映射及权限核验。

## Owner 冻结需求

全部订单表格使用同一字段目录。全部有权查看的业务字段由员工自己勾选、取消、排序、固定及保存，不由页面代码裁剪字段范围。当前已验收列配置仅作为迁移初始布局，不强制保留任何业务数据列，包括订单号。勾选框和操作属于结构控件。隐藏订单号后仍保留授权查看入口。现有行范围、操作权限、业务队列及拆单规则不得改变。
区分主订单、子单、补发、多商品、多物流单号、多费用、备注及历史；逐项展示或明确合计/最新/计数口径，不取第一条冒充完整数据。历史快照与当前主数据分开。空值不是零。禁止下发越权数据；密码、令牌、加密内容不直出，原始供应商 JSON 按安全业务键展开，所有隔离理由须登记。

## A. 订单直接关联及证据表（逐字段原始清册）

### orders（36 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 业务/标识/历史候选 |
| `internal_order_number` | varchar | 否 | 业务/标识/历史候选 |
| `source_type` | varchar | 否 | 业务/标识/历史候选 |
| `external_order_number` | varchar | 是 | 业务/标识/历史候选 |
| `order_date` | date | 否 | 业务/标识/历史候选 |
| `order_note` | text | 是 | 业务/标识/历史候选 |
| `owner_id` | integer | 是 | 业务/标识/历史候选 |
| `order_status` | varchar | 否 | 业务/标识/历史候选 |
| `created_at` | datetime | 是 | 业务/标识/历史候选 |
| `updated_at` | datetime | 是 | 业务/标识/历史候选 |
| `order_kind` | varchar | 是 | 业务/标识/历史候选 |
| `currency` | varchar | 否 | 业务/标识/历史候选 |
| `customer_id` | integer | 是 | 业务/标识/历史候选 |
| `erp_order_id` | varchar | 是 | 业务/标识/历史候选 |
| `fulfillment_parent_id` | integer | 是 | 业务/标识/历史候选 |
| `fulfillment_suffix` | varchar | 是 | 业务/标识/历史候选 |
| `fulfillment_role` | varchar | 是 | 业务/标识/历史候选 |
| `fulfillment_origin_id` | integer | 是 | 业务/标识/历史候选 |
| `fulfillment_reason` | varchar | 是 | 业务/标识/历史候选 |
| `fulfillment_note` | text | 是 | 业务/标识/历史候选 |
| `deleted_at` | datetime | 是 | 业务/标识/历史候选 |
| `archived_at` | datetime | 是 | 业务/标识/历史候选 |
| `archived_by` | integer | 是 | 业务/标识/历史候选 |
| `deleted_by` | integer | 是 | 业务/标识/历史候选 |
| `kol_id` | integer | 是 | 业务/标识/历史候选 |
| `workflow_status` | varchar | 是 | 业务/标识/历史候选 |
| `workflow_revision` | integer | 否 | 技术诊断：登记待核验 |
| `operational_archived_at` | datetime | 是 | 业务/标识/历史候选 |
| `operational_archived_by` | integer | 是 | 业务/标识/历史候选 |
| `domestic_reject_reason` | text | 是 | 业务/标识/历史候选 |
| `domestic_rejected_at` | datetime | 是 | 业务/标识/历史候选 |
| `domestic_rejected_by` | integer | 是 | 业务/标识/历史候选 |
| `routing_warehouse_code` | varchar | 是 | 业务/标识/历史候选 |
| `routing_revision` | integer | 否 | 技术诊断：登记待核验 |
| `collaboration_partner_id` | integer | 是 | 业务/标识/历史候选 |
| `contact_user_id` | integer | 是 | 业务/标识/历史候选 |

### order_addresses（15 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 业务/标识/历史候选 |
| `order_id` | integer | 否 | 业务/标识/历史候选 |
| `recipient_name` | varchar | 是 | 业务/标识/历史候选 |
| `phone` | varchar | 是 | 业务/标识/历史候选 |
| `country` | varchar | 是 | 业务/标识/历史候选 |
| `province_state` | varchar | 是 | 业务/标识/历史候选 |
| `city` | varchar | 是 | 业务/标识/历史候选 |
| `address_line_1` | varchar | 是 | 业务/标识/历史候选 |
| `address_line_2` | varchar | 是 | 业务/标识/历史候选 |
| `postal_code` | varchar | 是 | 业务/标识/历史候选 |
| `created_at` | datetime | 是 | 业务/标识/历史候选 |
| `updated_at` | datetime | 是 | 业务/标识/历史候选 |
| `email` | varchar | 是 | 业务/标识/历史候选 |
| `company` | varchar | 是 | 业务/标识/历史候选 |
| `recipient_customs_id` | text | 是 | 业务/标识/历史候选 |

### order_items（16 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 业务/标识/历史候选 |
| `order_id` | integer | 否 | 业务/标识/历史候选 |
| `product_summary` | varchar | 否 | 业务/标识/历史候选 |
| `sku` | varchar | 是 | 业务/标识/历史候选 |
| `quantity` | integer | 否 | 业务/标识/历史候选 |
| `unit_price` | numeric | 否 | 业务/标识/历史候选 |
| `line_revenue` | numeric | 否 | 业务/标识/历史候选 |
| `created_at` | datetime | 是 | 业务/标识/历史候选 |
| `updated_at` | datetime | 是 | 业务/标识/历史候选 |
| `product_id` | integer | 是 | 业务/标识/历史候选 |
| `source_sku` | varchar | 是 | 业务/标识/历史候选 |
| `resolved_fulfillment_sku` | varchar | 是 | 业务/标识/历史候选 |
| `woocommerce_line_item_id` | integer | 是 | 业务/标识/历史候选 |
| `source_product_id` | integer | 是 | 业务/标识/历史候选 |
| `source_product_summary` | varchar | 是 | 业务/标识/历史候选 |
| `final_sku` | varchar | 是 | 业务/标识/历史候选 |

### order_financials（31 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 业务/标识/历史候选 |
| `order_id` | integer | 否 | 业务/标识/历史候选 |
| `merchandise_list_amount` | numeric | 是 | 业务/标识/历史候选 |
| `discount_amount` | numeric | 是 | 业务/标识/历史候选 |
| `shipping_revenue` | numeric | 是 | 业务/标识/历史候选 |
| `amount_paid` | numeric | 是 | 业务/标识/历史候选 |
| `refund_amount` | numeric | 是 | 业务/标识/历史候选 |
| `currency` | varchar | 否 | 业务/标识/历史候选 |
| `created_at` | datetime | 是 | 业务/标识/历史候选 |
| `updated_at` | datetime | 是 | 业务/标识/历史候选 |
| `tax_collected` | numeric | 是 | 业务/标识/历史候选 |
| `provider_order_total` | numeric | 是 | 业务/标识/历史候选 |
| `refund_tax` | numeric | 是 | 业务/标识/历史候选 |
| `payment_method` | varchar | 是 | 业务/标识/历史候选 |
| `paid_at` | datetime | 是 | 业务/标识/历史候选 |
| `provider` | varchar | 是 | 业务/标识/历史候选 |
| `provider_reference` | varchar | 是 | 业务/标识/历史候选 |
| `provider_order_status` | varchar | 是 | 业务/标识/历史候选 |
| `provider_modified_at` | datetime | 是 | 业务/标识/历史候选 |
| `revenue_provenance` | varchar | 是 | 业务/标识/历史候选 |
| `completeness_status` | varchar | 否 | 业务/标识/历史候选 |
| `missing_facts` | text | 是 | 结构化证据：展开核验 |
| `fx_rate` | numeric | 是 | 业务/标识/历史候选 |
| `fx_rate_date` | date | 是 | 业务/标识/历史候选 |
| `fx_rate_source` | varchar | 是 | 业务/标识/历史候选 |
| `reconciliation_status` | varchar | 是 | 业务/标识/历史候选 |
| `reconciliation_exception` | text | 是 | 业务/标识/历史候选 |
| `payment_transaction_id` | varchar | 是 | 业务/标识/历史候选 |
| `actual_payment_fee` | numeric | 是 | 业务/标识/历史候选 |
| `actual_payment_fee_source` | varchar | 是 | 业务/标识/历史候选 |
| `actual_payment_fee_status` | varchar | 是 | 业务/标识/历史候选 |

### shipments（15 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 业务/标识/历史候选 |
| `order_id` | integer | 否 | 业务/标识/历史候选 |
| `shipment_status` | varchar | 否 | 业务/标识/历史候选 |
| `carrier` | varchar | 是 | 业务/标识/历史候选 |
| `tracking_number` | varchar | 是 | 业务/标识/历史候选 |
| `shipped_at` | datetime | 是 | 业务/标识/历史候选 |
| `logistics_note` | text | 是 | 业务/标识/历史候选 |
| `handled_by` | integer | 是 | 业务/标识/历史候选 |
| `created_at` | datetime | 是 | 业务/标识/历史候选 |
| `updated_at` | datetime | 是 | 业务/标识/历史候选 |
| `warehouse_id` | integer | 是 | 业务/标识/历史候选 |
| `service` | varchar | 是 | 业务/标识/历史候选 |
| `warehouse_selection_source` | varchar | 是 | 业务/标识/历史候选 |
| `carrier_selection_source` | varchar | 是 | 业务/标识/历史候选 |
| `carrier_service_id` | integer | 是 | 业务/标识/历史候选 |

### audit_records（13 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 业务/标识/历史候选 |
| `actor_id` | integer | 是 | 业务/标识/历史候选 |
| `action` | varchar | 否 | 业务/标识/历史候选 |
| `entity_type` | varchar | 否 | 业务/标识/历史候选 |
| `entity_id` | varchar | 是 | 业务/标识/历史候选 |
| `before` | text | 是 | 业务/标识/历史候选 |
| `after` | text | 是 | 业务/标识/历史候选 |
| `source` | varchar | 是 | 业务/标识/历史候选 |
| `request_id` | varchar | 是 | 业务/标识/历史候选 |
| `ip_address` | varchar | 是 | 业务/标识/历史候选 |
| `user_agent` | text | 是 | 业务/标识/历史候选 |
| `reason` | text | 是 | 业务/标识/历史候选 |
| `created_at` | datetime | 否 | 业务/标识/历史候选 |

### carrier_billing_import_rows（19 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 业务/标识/历史候选 |
| `batch_id` | integer | 否 | 业务/标识/历史候选 |
| `source_row_number` | integer | 否 | 业务/标识/历史候选 |
| `tracking_number` | varchar | 是 | 业务/标识/历史候选 |
| `shipment_id` | integer | 是 | 业务/标识/历史候选 |
| `billing_id` | integer | 是 | 业务/标识/历史候选 |
| `decision` | varchar | 否 | 业务/标识/历史候选 |
| `reason_code` | varchar | 是 | 业务/标识/历史候选 |
| `actual_cost` | numeric | 是 | 业务/标识/历史候选 |
| `currency` | varchar | 是 | 业务/标识/历史候选 |
| `chargeable_weight_kg` | numeric | 是 | 业务/标识/历史候选 |
| `billing_document_number` | varchar | 是 | 业务/标识/历史候选 |
| `provider_reference` | varchar | 是 | 业务/标识/历史候选 |
| `billed_at` | datetime | 是 | 业务/标识/历史候选 |
| `row_hash` | varchar | 否 | 技术诊断：登记待核验 |
| `raw_data` | text | 否 | 结构化证据：展开核验 |
| `normalized_data` | text | 否 | 结构化证据：展开核验 |
| `created_at` | datetime | 是 | 业务/标识/历史候选 |
| `updated_at` | datetime | 是 | 业务/标识/历史候选 |

### fulfillment_allocations（13 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 业务/标识/历史候选 |
| `order_id` | integer | 否 | 业务/标识/历史候选 |
| `status` | varchar | 否 | 业务/标识/历史候选 |
| `decision_source` | varchar | 否 | 业务/标识/历史候选 |
| `recommended_plan_key` | varchar | 是 | 业务/标识/历史候选 |
| `selected_plan_key` | varchar | 是 | 业务/标识/历史候选 |
| `plan_snapshot` | text | 是 | 结构化证据：展开核验 |
| `manual_assignments` | text | 是 | 结构化证据：展开核验 |
| `decision_note` | text | 是 | 业务/标识/历史候选 |
| `submitted_by` | integer | 是 | 业务/标识/历史候选 |
| `submitted_at` | datetime | 是 | 业务/标识/历史候选 |
| `created_at` | datetime | 是 | 业务/标识/历史候选 |
| `updated_at` | datetime | 是 | 业务/标识/历史候选 |

### inventory_reservation_items（7 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 业务/标识/历史候选 |
| `inventory_reservation_id` | integer | 否 | 业务/标识/历史候选 |
| `warehouse_inventory_id` | integer | 否 | 业务/标识/历史候选 |
| `product_id` | integer | 否 | 业务/标识/历史候选 |
| `quantity` | integer | 否 | 业务/标识/历史候选 |
| `created_at` | datetime | 是 | 业务/标识/历史候选 |
| `updated_at` | datetime | 是 | 业务/标识/历史候选 |

### inventory_reservations（14 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 业务/标识/历史候选 |
| `reservation_key` | varchar | 否 | 业务/标识/历史候选 |
| `payload_hash` | varchar | 否 | 结构化证据：展开核验 |
| `order_id` | integer | 否 | 业务/标识/历史候选 |
| `warehouse_id` | integer | 否 | 业务/标识/历史候选 |
| `status` | varchar | 否 | 业务/标识/历史候选 |
| `expires_at` | datetime | 是 | 业务/标识/历史候选 |
| `committed_at` | datetime | 是 | 业务/标识/历史候选 |
| `released_at` | datetime | 是 | 业务/标识/历史候选 |
| `expired_at` | datetime | 是 | 业务/标识/历史候选 |
| `release_reason` | varchar | 是 | 业务/标识/历史候选 |
| `created_by` | integer | 是 | 业务/标识/历史候选 |
| `created_at` | datetime | 是 | 业务/标识/历史候选 |
| `updated_at` | datetime | 是 | 业务/标识/历史候选 |

### kol_affiliate_referrals（22 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 业务/标识/历史候选 |
| `connection_key` | varchar | 否 | 业务/标识/历史候选 |
| `referral_id` | integer | 否 | 业务/标识/历史候选 |
| `affiliate_id` | integer | 否 | 业务/标识/历史候选 |
| `kol_id` | integer | 是 | 业务/标识/历史候选 |
| `order_id` | integer | 是 | 业务/标识/历史候选 |
| `order_reference` | varchar | 否 | 业务/标识/历史候选 |
| `description` | text | 是 | 业务/标识/历史候选 |
| `commission_amount` | numeric | 否 | 业务/标识/历史候选 |
| `currency` | varchar | 否 | 业务/标识/历史候选 |
| `provider_status` | varchar | 否 | 业务/标识/历史候选 |
| `context` | varchar | 否 | 结构化证据：展开核验 |
| `referral_date` | datetime | 否 | 业务/标识/历史候选 |
| `payout_id` | integer | 是 | 业务/标识/历史候选 |
| `affiliate_resolution_status` | varchar | 否 | 业务/标识/历史候选 |
| `order_resolution_status` | varchar | 否 | 业务/标识/历史候选 |
| `reconciliation_status` | varchar | 否 | 业务/标识/历史候选 |
| `sync_status` | varchar | 否 | 业务/标识/历史候选 |
| `last_synced_at` | datetime | 是 | 业务/标识/历史候选 |
| `last_successful_sync_at` | datetime | 是 | 业务/标识/历史候选 |
| `created_at` | datetime | 是 | 业务/标识/历史候选 |
| `updated_at` | datetime | 是 | 业务/标识/历史候选 |

### kol_collaborations（22 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 业务/标识/历史候选 |
| `kol_id` | integer | 否 | 业务/标识/历史候选 |
| `opportunity_id` | integer | 是 | 业务/标识/历史候选 |
| `owner_id` | integer | 是 | 业务/标识/历史候选 |
| `title` | varchar | 是 | 业务/标识/历史候选 |
| `post_url` | text | 是 | 业务/标识/历史候选 |
| `cooperation_type` | varchar | 是 | 业务/标识/历史候选 |
| `status` | varchar | 否 | 业务/标识/历史候选 |
| `agreement_amount` | numeric | 是 | 业务/标识/历史候选 |
| `currency` | varchar | 否 | 业务/标识/历史候选 |
| `agreed_at` | date | 是 | 业务/标识/历史候选 |
| `planned_publish_at` | date | 是 | 业务/标识/历史候选 |
| `deliverables` | text | 是 | 结构化证据：展开核验 |
| `fulfillment_required` | tinyint(1) | 否 | 业务/标识/历史候选 |
| `notes` | text | 是 | 业务/标识/历史候选 |
| `created_at` | datetime | 是 | 业务/标识/历史候选 |
| `updated_at` | datetime | 是 | 业务/标识/历史候选 |
| `order_id` | integer | 是 | 业务/标识/历史候选 |
| `approval_status` | varchar | 否 | 业务/标识/历史候选 |
| `approval_updated_at` | datetime | 是 | 业务/标识/历史候选 |
| `approved_by_user_id` | integer | 是 | 业务/标识/历史候选 |
| `approved_at` | datetime | 是 | 业务/标识/历史候选 |

### logistics_historical_evidences（11 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 业务/标识/历史候选 |
| `batch_id` | integer | 否 | 业务/标识/历史候选 |
| `historical_row_id` | integer | 否 | 业务/标识/历史候选 |
| `source_row_number` | integer | 否 | 业务/标识/历史候选 |
| `kol_id` | integer | 否 | 业务/标识/历史候选 |
| `source_checksum` | varchar | 否 | 技术诊断：登记待核验 |
| `normalized_tracking_candidate` | varchar | 否 | 业务/标识/历史候选 |
| `evidence_hash` | varchar | 否 | 技术诊断：登记待核验 |
| `evidence_snapshot` | text | 否 | 结构化证据：展开核验 |
| `created_at` | datetime | 是 | 业务/标识/历史候选 |
| `updated_at` | datetime | 是 | 业务/标识/历史候选 |

### logistics_historical_import_rows（18 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 业务/标识/历史候选 |
| `batch_id` | integer | 否 | 业务/标识/历史候选 |
| `source_row_number` | integer | 否 | 业务/标识/历史候选 |
| `source_order_no` | varchar | 是 | 业务/标识/历史候选 |
| `kol_id` | integer | 是 | 业务/标识/历史候选 |
| `source_status_raw` | varchar | 是 | 业务/标识/历史候选 |
| `source_carrier_raw` | varchar | 是 | 业务/标识/历史候选 |
| `source_warehouse_raw` | varchar | 是 | 业务/标识/历史候选 |
| `source_tracking_raw` | text | 是 | 业务/标识/历史候选 |
| `normalized_tracking_candidate` | varchar | 是 | 业务/标识/历史候选 |
| `source_input_time_raw` | varchar | 是 | 业务/标识/历史候选 |
| `source_sku_raw` | varchar | 是 | 业务/标识/历史候选 |
| `source_quantity_raw` | varchar | 是 | 业务/标识/历史候选 |
| `classification` | varchar | 否 | 业务/标识/历史候选 |
| `classification_reason` | varchar | 否 | 业务/标识/历史候选 |
| `evidence_hash` | varchar | 否 | 技术诊断：登记待核验 |
| `created_at` | datetime | 是 | 业务/标识/历史候选 |
| `updated_at` | datetime | 是 | 业务/标识/历史候选 |

### logistics_historical_order_date_correction_rows（13 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 业务/标识/历史候选 |
| `correction_batch_id` | integer | 否 | 业务/标识/历史候选 |
| `materialization_row_id` | integer | 否 | 业务/标识/历史候选 |
| `order_id` | integer | 否 | 业务/标识/历史候选 |
| `historical_evidence_id` | integer | 否 | 业务/标识/历史候选 |
| `source_row_number` | integer | 否 | 业务/标识/历史候选 |
| `decision` | varchar | 否 | 业务/标识/历史候选 |
| `decision_reason` | varchar | 否 | 业务/标识/历史候选 |
| `current_order_date` | date | 否 | 业务/标识/历史候选 |
| `proposed_order_date` | date | 是 | 业务/标识/历史候选 |
| `correction_manifest` | text | 否 | 结构化证据：展开核验 |
| `created_at` | datetime | 是 | 业务/标识/历史候选 |
| `updated_at` | datetime | 是 | 业务/标识/历史候选 |

### logistics_historical_order_materialization_rows（11 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 业务/标识/历史候选 |
| `materialization_batch_id` | integer | 否 | 业务/标识/历史候选 |
| `historical_evidence_id` | integer | 否 | 业务/标识/历史候选 |
| `source_row_number` | integer | 否 | 业务/标识/历史候选 |
| `source_order_no` | varchar | 是 | 业务/标识/历史候选 |
| `decision` | varchar | 否 | 业务/标识/历史候选 |
| `decision_reason` | varchar | 否 | 业务/标识/历史候选 |
| `materialization_manifest` | text | 否 | 结构化证据：展开核验 |
| `order_id` | integer | 是 | 业务/标识/历史候选 |
| `created_at` | datetime | 是 | 业务/标识/历史候选 |
| `updated_at` | datetime | 是 | 业务/标识/历史候选 |

### logistics_historical_rescue_attempt_projection_rows（13 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 业务/标识/历史候选 |
| `projection_batch_id` | integer | 否 | 业务/标识/历史候选 |
| `rescue_order_projection_row_id` | integer | 否 | 业务/标识/历史候选 |
| `historical_evidence_id` | integer | 否 | 业务/标识/历史候选 |
| `order_id` | integer | 否 | 业务/标识/历史候选 |
| `source_row_number` | integer | 否 | 业务/标识/历史候选 |
| `attempt_number` | integer | 否 | 业务/标识/历史候选 |
| `decision` | varchar | 否 | 业务/标识/历史候选 |
| `decision_reason` | varchar | 否 | 业务/标识/历史候选 |
| `shipment_attempt_id` | integer | 是 | 业务/标识/历史候选 |
| `projection_manifest` | text | 否 | 结构化证据：展开核验 |
| `created_at` | datetime | 是 | 业务/标识/历史候选 |
| `updated_at` | datetime | 是 | 业务/标识/历史候选 |

### logistics_historical_rescue_order_projection_rows（10 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 业务/标识/历史候选 |
| `projection_batch_id` | integer | 否 | 业务/标识/历史候选 |
| `source_row_number` | integer | 否 | 业务/标识/历史候选 |
| `source_order_no` | varchar | 是 | 业务/标识/历史候选 |
| `decision` | varchar | 否 | 业务/标识/历史候选 |
| `decision_reason` | varchar | 否 | 业务/标识/历史候选 |
| `order_id` | integer | 是 | 业务/标识/历史候选 |
| `projection_manifest` | text | 否 | 结构化证据：展开核验 |
| `created_at` | datetime | 是 | 业务/标识/历史候选 |
| `updated_at` | datetime | 是 | 业务/标识/历史候选 |

### logistics_historical_shipment_attempt_projection_rows（11 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 业务/标识/历史候选 |
| `projection_batch_id` | integer | 否 | 业务/标识/历史候选 |
| `materialization_row_id` | integer | 否 | 业务/标识/历史候选 |
| `historical_evidence_id` | integer | 否 | 业务/标识/历史候选 |
| `source_row_number` | integer | 否 | 业务/标识/历史候选 |
| `decision` | varchar | 否 | 业务/标识/历史候选 |
| `decision_reason` | varchar | 否 | 业务/标识/历史候选 |
| `shipment_attempt_id` | integer | 是 | 业务/标识/历史候选 |
| `projection_manifest` | text | 否 | 结构化证据：展开核验 |
| `created_at` | datetime | 是 | 业务/标识/历史候选 |
| `updated_at` | datetime | 是 | 业务/标识/历史候选 |

### logistics_review_histories（10 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 业务/标识/历史候选 |
| `logistics_review_id` | integer | 否 | 业务/标识/历史候选 |
| `order_id` | integer | 否 | 业务/标识/历史候选 |
| `event` | varchar | 否 | 业务/标识/历史候选 |
| `status` | varchar | 否 | 业务/标识/历史候选 |
| `actor_id` | integer | 是 | 业务/标识/历史候选 |
| `destination` | varchar | 是 | 业务/标识/历史候选 |
| `note` | text | 是 | 业务/标识/历史候选 |
| `snapshot` | text | 是 | 结构化证据：展开核验 |
| `created_at` | datetime | 否 | 业务/标识/历史候选 |

### logistics_reviews（13 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 业务/标识/历史候选 |
| `order_id` | integer | 否 | 业务/标识/历史候选 |
| `status` | varchar | 否 | 业务/标识/历史候选 |
| `requested_by` | integer | 是 | 业务/标识/历史候选 |
| `reviewed_by` | integer | 是 | 业务/标识/历史候选 |
| `requested_at` | datetime | 否 | 业务/标识/历史候选 |
| `reviewed_at` | datetime | 是 | 业务/标识/历史候选 |
| `reason` | varchar | 否 | 业务/标识/历史候选 |
| `trigger` | varchar | 否 | 业务/标识/历史候选 |
| `destination` | varchar | 是 | 业务/标识/历史候选 |
| `decision_note` | text | 是 | 业务/标识/历史候选 |
| `created_at` | datetime | 是 | 业务/标识/历史候选 |
| `updated_at` | datetime | 是 | 业务/标识/历史候选 |

### manual_syncs（8 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 业务/标识/历史候选 |
| `order_id` | integer | 否 | 业务/标识/历史候选 |
| `website_sync_status` | varchar | 否 | 业务/标识/历史候选 |
| `synced_at` | datetime | 是 | 业务/标识/历史候选 |
| `synced_by` | integer | 是 | 业务/标识/历史候选 |
| `sync_note` | text | 是 | 业务/标识/历史候选 |
| `created_at` | datetime | 是 | 业务/标识/历史候选 |
| `updated_at` | datetime | 是 | 业务/标识/历史候选 |

### oms_order_import_batches（6 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 业务/标识/历史候选 |
| `file_sha256` | varchar | 否 | 业务/标识/历史候选 |
| `actor_id` | integer | 否 | 业务/标识/历史候选 |
| `order_count` | integer | 否 | 业务/标识/历史候选 |
| `created_at` | datetime | 是 | 业务/标识/历史候选 |
| `updated_at` | datetime | 是 | 业务/标识/历史候选 |

### oms_order_import_claims（6 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 业务/标识/历史候选 |
| `batch_id` | integer | 否 | 业务/标识/历史候选 |
| `source_number_normalized` | varchar | 否 | 业务/标识/历史候选 |
| `order_id` | integer | 是 | 业务/标识/历史候选 |
| `created_at` | datetime | 是 | 业务/标识/历史候选 |
| `updated_at` | datetime | 是 | 业务/标识/历史候选 |

### order_cost_entries（20 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 业务/标识/历史候选 |
| `order_id` | integer | 否 | 业务/标识/历史候选 |
| `cost_type` | varchar | 否 | 业务/标识/历史候选 |
| `amount` | numeric | 否 | 业务/标识/历史候选 |
| `currency` | varchar | 否 | 业务/标识/历史候选 |
| `note` | text | 是 | 业务/标识/历史候选 |
| `created_at` | datetime | 是 | 业务/标识/历史候选 |
| `updated_at` | datetime | 是 | 业务/标识/历史候选 |
| `provenance` | varchar | 否 | 业务/标识/历史候选 |
| `status` | varchar | 否 | 业务/标识/历史候选 |
| `source_reference` | varchar | 是 | 业务/标识/历史候选 |
| `effective_at` | datetime | 是 | 业务/标识/历史候选 |
| `source_at` | datetime | 是 | 业务/标识/历史候选 |
| `created_by` | integer | 是 | 业务/标识/历史候选 |
| `confirmed_by` | integer | 是 | 业务/标识/历史候选 |
| `exchange_rate` | numeric | 是 | 业务/标识/历史候选 |
| `exchange_rate_date` | date | 是 | 业务/标识/历史候选 |
| `exchange_rate_source` | varchar | 是 | 业务/标识/历史候选 |
| `base_amount` | numeric | 是 | 业务/标识/历史候选 |
| `base_currency` | varchar | 否 | 业务/标识/历史候选 |

### order_external_references（8 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 业务/标识/历史候选 |
| `order_id` | integer | 否 | 业务/标识/历史候选 |
| `provider` | varchar | 否 | 业务/标识/历史候选 |
| `reference` | varchar | 否 | 业务/标识/历史候选 |
| `created_at` | datetime | 是 | 业务/标识/历史候选 |
| `updated_at` | datetime | 是 | 业务/标识/历史候选 |
| `connection_key` | varchar | 否 | 业务/标识/历史候选 |
| `provider_modified_at` | datetime | 是 | 业务/标识/历史候选 |

### order_manual_field_overrides（6 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 业务/标识/历史候选 |
| `order_id` | integer | 否 | 业务/标识/历史候选 |
| `field_key` | varchar | 否 | 业务/标识/历史候选 |
| `actor_id` | integer | 是 | 业务/标识/历史候选 |
| `created_at` | datetime | 是 | 业务/标识/历史候选 |
| `updated_at` | datetime | 是 | 业务/标识/历史候选 |

### order_note_entries（7 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 业务/标识/历史候选 |
| `order_id` | integer | 否 | 业务/标识/历史候选 |
| `author_user_id` | integer | 是 | 业务/标识/历史候选 |
| `author_name` | varchar | 否 | 业务/标识/历史候选 |
| `body` | text | 否 | 业务/标识/历史候选 |
| `created_at` | datetime | 是 | 业务/标识/历史候选 |
| `updated_at` | datetime | 是 | 业务/标识/历史候选 |

### order_operational_markers（7 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 业务/标识/历史候选 |
| `order_id` | integer | 否 | 业务/标识/历史候选 |
| `marker` | varchar | 否 | 业务/标识/历史候选 |
| `marked_by` | integer | 是 | 业务/标识/历史候选 |
| `marked_at` | datetime | 否 | 业务/标识/历史候选 |
| `created_at` | datetime | 是 | 业务/标识/历史候选 |
| `updated_at` | datetime | 是 | 业务/标识/历史候选 |

### order_warehouse_route_histories（7 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 业务/标识/历史候选 |
| `order_id` | integer | 否 | 业务/标识/历史候选 |
| `actor_id` | integer | 是 | 业务/标识/历史候选 |
| `from_code` | varchar | 是 | 业务/标识/历史候选 |
| `to_code` | varchar | 否 | 业务/标识/历史候选 |
| `revision` | integer | 否 | 技术诊断：登记待核验 |
| `created_at` | datetime | 否 | 业务/标识/历史候选 |

### order_workflow_status_histories（7 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 业务/标识/历史候选 |
| `order_id` | integer | 否 | 业务/标识/历史候选 |
| `actor_id` | integer | 是 | 业务/标识/历史候选 |
| `from_status` | varchar | 是 | 业务/标识/历史候选 |
| `to_status` | varchar | 否 | 业务/标识/历史候选 |
| `revision` | integer | 否 | 技术诊断：登记待核验 |
| `created_at` | datetime | 否 | 业务/标识/历史候选 |

### oversea_warehouse_reviews（11 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 业务/标识/历史候选 |
| `order_id` | integer | 否 | 业务/标识/历史候选 |
| `submitted_warehouse_id` | integer | 是 | 业务/标识/历史候选 |
| `reviewed_warehouse_id` | integer | 是 | 业务/标识/历史候选 |
| `status` | varchar | 否 | 业务/标识/历史候选 |
| `progress` | varchar | 否 | 业务/标识/历史候选 |
| `note` | text | 是 | 业务/标识/历史候选 |
| `reviewed_by` | integer | 是 | 业务/标识/历史候选 |
| `reviewed_at` | datetime | 是 | 业务/标识/历史候选 |
| `created_at` | datetime | 是 | 业务/标识/历史候选 |
| `updated_at` | datetime | 是 | 业务/标识/历史候选 |

### procurement_order_items（14 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 业务/标识/历史候选 |
| `procurement_order_id` | integer | 否 | 业务/标识/历史候选 |
| `source_order_item_id` | integer | 否 | 业务/标识/历史候选 |
| `product_id` | integer | 是 | 业务/标识/历史候选 |
| `sku` | varchar | 是 | 业务/标识/历史候选 |
| `product_summary` | varchar | 是 | 业务/标识/历史候选 |
| `source_quantity` | integer | 否 | 业务/标识/历史候选 |
| `purchase_url` | text | 是 | 业务/标识/历史候选 |
| `purchase_size` | varchar | 是 | 业务/标识/历史候选 |
| `purchase_quantity` | integer | 否 | 业务/标识/历史候选 |
| `created_at` | datetime | 是 | 业务/标识/历史候选 |
| `updated_at` | datetime | 是 | 业务/标识/历史候选 |
| `received_quantity` | integer | 否 | 业务/标识/历史候选 |
| `received_sku` | varchar | 是 | 业务/标识/历史候选 |

### procurement_orders（19 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 业务/标识/历史候选 |
| `procurement_number` | varchar | 否 | 业务/标识/历史候选 |
| `source_order_id` | integer | 否 | 业务/标识/历史候选 |
| `status` | varchar | 否 | 业务/标识/历史候选 |
| `created_by` | integer | 是 | 业务/标识/历史候选 |
| `created_at` | datetime | 是 | 业务/标识/历史候选 |
| `updated_at` | datetime | 是 | 业务/标识/历史候选 |
| `carrier` | varchar | 是 | 业务/标识/历史候选 |
| `tracking_number` | varchar | 是 | 业务/标识/历史候选 |
| `updated_by` | integer | 是 | 业务/标识/历史候选 |
| `status_updated_at` | datetime | 是 | 业务/标识/历史候选 |
| `completion_reason` | varchar | 是 | 业务/标识/历史候选 |
| `completed_at` | datetime | 是 | 业务/标识/历史候选 |
| `origin` | varchar | 否 | 业务/标识/历史候选 |
| `received_at` | datetime | 是 | 业务/标识/历史候选 |
| `received_by` | integer | 是 | 业务/标识/历史候选 |
| `receipt_note` | varchar | 是 | 业务/标识/历史候选 |
| `released_at` | datetime | 是 | 业务/标识/历史候选 |
| `released_by` | integer | 是 | 业务/标识/历史候选 |

### shipment_attempts（19 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 业务/标识/历史候选 |
| `order_id` | integer | 否 | 业务/标识/历史候选 |
| `shipment_id` | integer | 是 | 业务/标识/历史候选 |
| `attempt_number` | integer | 否 | 业务/标识/历史候选 |
| `shipment_status` | varchar | 否 | 业务/标识/历史候选 |
| `warehouse_id` | integer | 是 | 业务/标识/历史候选 |
| `warehouse_selection_source` | varchar | 是 | 业务/标识/历史候选 |
| `carrier` | varchar | 是 | 业务/标识/历史候选 |
| `service` | varchar | 是 | 业务/标识/历史候选 |
| `carrier_selection_source` | varchar | 是 | 业务/标识/历史候选 |
| `tracking_number` | varchar | 是 | 业务/标识/历史候选 |
| `shipped_at` | datetime | 是 | 业务/标识/历史候选 |
| `logistics_note` | text | 是 | 业务/标识/历史候选 |
| `handled_by` | integer | 是 | 业务/标识/历史候选 |
| `snapshotted_by` | integer | 是 | 业务/标识/历史候选 |
| `evidence_snapshot` | text | 是 | 结构化证据：展开核验 |
| `snapshotted_at` | datetime | 否 | 业务/标识/历史候选 |
| `created_at` | datetime | 是 | 业务/标识/历史候选 |
| `updated_at` | datetime | 是 | 业务/标识/历史候选 |

### shipment_carrier_billing（13 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 业务/标识/历史候选 |
| `shipment_id` | integer | 否 | 业务/标识/历史候选 |
| `chargeable_weight_kg` | numeric | 是 | 业务/标识/历史候选 |
| `actual_cost` | numeric | 是 | 业务/标识/历史候选 |
| `currency` | varchar | 是 | 业务/标识/历史候选 |
| `billing_document_number` | varchar | 是 | 业务/标识/历史候选 |
| `provider_reference` | varchar | 是 | 业务/标识/历史候选 |
| `delivery_status` | varchar | 是 | 业务/标识/历史候选 |
| `data_source` | varchar | 是 | 业务/标识/历史候选 |
| `billed_at` | datetime | 是 | 业务/标识/历史候选 |
| `raw_evidence` | text | 是 | 结构化证据：展开核验 |
| `created_at` | datetime | 是 | 业务/标识/历史候选 |
| `updated_at` | datetime | 是 | 业务/标识/历史候选 |

### shipment_item_packaging_snapshots（16 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 业务/标识/历史候选 |
| `shipment_id` | integer | 否 | 业务/标识/历史候选 |
| `order_item_id` | integer | 否 | 业务/标识/历史候选 |
| `product_id` | integer | 是 | 业务/标识/历史候选 |
| `product_packaging_profile_id` | integer | 是 | 业务/标识/历史候选 |
| `packaging_measurement_record_id` | integer | 是 | 业务/标识/历史候选 |
| `packaging_method_key` | varchar | 是 | 业务/标识/历史候选 |
| `packaging_method_label` | varchar | 是 | 业务/标识/历史候选 |
| `packaging_length_cm` | numeric | 否 | 业务/标识/历史候选 |
| `packaging_width_cm` | numeric | 否 | 业务/标识/历史候选 |
| `packaging_height_cm` | numeric | 否 | 业务/标识/历史候选 |
| `packaged_weight_kg` | numeric | 否 | 业务/标识/历史候选 |
| `measured_at` | datetime | 是 | 业务/标识/历史候选 |
| `captured_at` | datetime | 否 | 业务/标识/历史候选 |
| `created_at` | datetime | 是 | 业务/标识/历史候选 |
| `updated_at` | datetime | 是 | 业务/标识/历史候选 |

### shipment_overseas_handling_billing（11 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 业务/标识/历史候选 |
| `shipment_id` | integer | 否 | 业务/标识/历史候选 |
| `actual_cost` | numeric | 否 | 业务/标识/历史候选 |
| `currency` | varchar | 否 | 业务/标识/历史候选 |
| `billing_document_number` | varchar | 是 | 业务/标识/历史候选 |
| `provider_reference` | varchar | 是 | 业务/标识/历史候选 |
| `data_source` | varchar | 否 | 业务/标识/历史候选 |
| `billed_at` | datetime | 是 | 业务/标识/历史候选 |
| `raw_evidence` | text | 是 | 结构化证据：展开核验 |
| `created_at` | datetime | 是 | 业务/标识/历史候选 |
| `updated_at` | datetime | 是 | 业务/标识/历史候选 |

### shipout_dispatch_attempts（10 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 业务/标识/历史候选 |
| `order_id` | integer | 否 | 业务/标识/历史候选 |
| `order_no` | varchar | 否 | 业务/标识/历史候选 |
| `provider_warehouse_id` | varchar | 否 | 业务/标识/历史候选 |
| `payload_hash` | varchar | 否 | 结构化证据：展开核验 |
| `status` | varchar | 否 | 业务/标识/历史候选 |
| `provider_order_id` | varchar | 是 | 业务/标识/历史候选 |
| `result_code` | varchar | 是 | 业务/标识/历史候选 |
| `created_at` | datetime | 是 | 业务/标识/历史候选 |
| `updated_at` | datetime | 是 | 业务/标识/历史候选 |

### shipout_label_stages（11 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 业务/标识/历史候选 |
| `order_id` | integer | 否 | 业务/标识/历史候选 |
| `actor_id` | integer | 否 | 业务/标识/历史候选 |
| `token_sha256` | varchar | 否 | 安全隔离 |
| `encrypted_pdf_b64` | text | 否 | 安全隔离 |
| `tracking_number` | varchar | 否 | 业务/标识/历史候选 |
| `carrier_id` | integer | 否 | 业务/标识/历史候选 |
| `expires_at` | datetime | 否 | 业务/标识/历史候选 |
| `used_at` | datetime | 是 | 业务/标识/历史候选 |
| `created_at` | datetime | 是 | 业务/标识/历史候选 |
| `updated_at` | datetime | 是 | 业务/标识/历史候选 |

### shipout_oms_readbacks（8 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 业务/标识/历史候选 |
| `order_id` | integer | 否 | 业务/标识/历史候选 |
| `provider_order_id` | varchar | 是 | 业务/标识/历史候选 |
| `provider_status` | integer | 是 | 业务/标识/历史候选 |
| `state` | varchar | 否 | 业务/标识/历史候选 |
| `reason_code` | varchar | 是 | 业务/标识/历史候选 |
| `checked_at` | datetime | 否 | 业务/标识/历史候选 |
| `created_at` | datetime | 否 | 业务/标识/历史候选 |

### shipout_production_batch_items（9 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 业务/标识/历史候选 |
| `batch_id` | varchar | 否 | 业务/标识/历史候选 |
| `order_id` | integer | 否 | 业务/标识/历史候选 |
| `order_no` | varchar | 否 | 业务/标识/历史候选 |
| `status` | varchar | 否 | 业务/标识/历史候选 |
| `result_code` | varchar | 是 | 业务/标识/历史候选 |
| `provider_order_id` | varchar | 是 | 业务/标识/历史候选 |
| `created_at` | datetime | 是 | 业务/标识/历史候选 |
| `updated_at` | datetime | 是 | 业务/标识/历史候选 |

### sync_outbox（21 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 业务/标识/历史候选 |
| `idempotency_key` | varchar | 否 | 技术诊断：登记待核验 |
| `operation` | varchar | 否 | 业务/标识/历史候选 |
| `aggregate_type` | varchar | 是 | 业务/标识/历史候选 |
| `aggregate_id` | varchar | 是 | 业务/标识/历史候选 |
| `provider_key` | varchar | 是 | 业务/标识/历史候选 |
| `connection_key` | varchar | 是 | 业务/标识/历史候选 |
| `payload` | text | 是 | 结构化证据：展开核验 |
| `status` | varchar | 否 | 业务/标识/历史候选 |
| `attempts` | integer | 否 | 业务/标识/历史候选 |
| `max_attempts` | integer | 否 | 业务/标识/历史候选 |
| `available_at` | datetime | 否 | 业务/标识/历史候选 |
| `locked_at` | datetime | 是 | 业务/标识/历史候选 |
| `lock_token` | varchar | 是 | 安全隔离 |
| `last_attempted_at` | datetime | 是 | 业务/标识/历史候选 |
| `completed_at` | datetime | 是 | 业务/标识/历史候选 |
| `failed_at` | datetime | 是 | 业务/标识/历史候选 |
| `last_error_code` | varchar | 是 | 业务/标识/历史候选 |
| `last_error_message` | varchar | 是 | 业务/标识/历史候选 |
| `created_at` | datetime | 是 | 业务/标识/历史候选 |
| `updated_at` | datetime | 是 | 业务/标识/历史候选 |

### sync_run_items（17 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 业务/标识/历史候选 |
| `sync_run_id` | integer | 否 | 业务/标识/历史候选 |
| `sequence` | integer | 否 | 业务/标识/历史候选 |
| `operation` | varchar | 否 | 业务/标识/历史候选 |
| `order_id` | integer | 是 | 业务/标识/历史候选 |
| `shipment_id` | integer | 是 | 业务/标识/历史候选 |
| `outbox_id` | integer | 是 | 业务/标识/历史候选 |
| `provider_reference` | varchar | 是 | 业务/标识/历史候选 |
| `status` | varchar | 否 | 业务/标识/历史候选 |
| `result_code` | varchar | 是 | 业务/标识/历史候选 |
| `error_code` | varchar | 是 | 业务/标识/历史候选 |
| `error_message` | varchar | 是 | 业务/标识/历史候选 |
| `started_at` | datetime | 是 | 业务/标识/历史候选 |
| `completed_at` | datetime | 是 | 业务/标识/历史候选 |
| `created_at` | datetime | 是 | 业务/标识/历史候选 |
| `updated_at` | datetime | 是 | 业务/标识/历史候选 |
| `product_id` | integer | 是 | 业务/标识/历史候选 |

### warehouse_dispatch_events（8 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 业务/标识/历史候选 |
| `shipment_id` | integer | 否 | 业务/标识/历史候选 |
| `provider` | varchar | 否 | 业务/标识/历史候选 |
| `previous_status` | varchar | 是 | 业务/标识/历史候选 |
| `status` | varchar | 否 | 业务/标识/历史候选 |
| `provider_order_no` | varchar | 是 | 业务/标识/历史候选 |
| `event_code` | varchar | 否 | 业务/标识/历史候选 |
| `created_at` | datetime | 否 | 业务/标识/历史候选 |

### warehouse_dispatch_states（12 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 业务/标识/历史候选 |
| `shipment_id` | integer | 否 | 业务/标识/历史候选 |
| `order_id` | integer | 否 | 业务/标识/历史候选 |
| `warehouse_id` | integer | 否 | 业务/标识/历史候选 |
| `provider` | varchar | 否 | 业务/标识/历史候选 |
| `status` | varchar | 否 | 业务/标识/历史候选 |
| `provider_order_no` | varchar | 是 | 业务/标识/历史候选 |
| `provider_status_code` | varchar | 是 | 业务/标识/历史候选 |
| `failure_code` | varchar | 是 | 业务/标识/历史候选 |
| `last_checked_at` | datetime | 是 | 业务/标识/历史候选 |
| `created_at` | datetime | 是 | 业务/标识/历史候选 |
| `updated_at` | datetime | 是 | 业务/标识/历史候选 |

### warehouse_inventory_lot_consumptions（20 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 业务/标识/历史候选 |
| `shipment_id` | integer | 否 | 业务/标识/历史候选 |
| `order_id` | integer | 否 | 业务/标识/历史候选 |
| `order_item_id` | integer | 否 | 业务/标识/历史候选 |
| `warehouse_id` | integer | 否 | 业务/标识/历史候选 |
| `product_id` | integer | 否 | 业务/标识/历史候选 |
| `stock_status` | varchar | 否 | 业务/标识/历史候选 |
| `putaway_date` | date | 否 | 业务/标识/历史候选 |
| `source_sync_batch_id` | integer | 是 | 业务/标识/历史候选 |
| `quantity` | integer | 否 | 业务/标识/历史候选 |
| `aging_months_charged` | integer | 否 | 业务/标识/历史候选 |
| `unit_storage_cost_cny` | numeric | 否 | 业务/标识/历史候选 |
| `allocated_storage_cost_cny` | numeric | 否 | 业务/标识/历史候选 |
| `consumed_at` | datetime | 否 | 业务/标识/历史候选 |
| `lot_business_key` | varchar | 否 | 业务/标识/历史候选 |
| `source_reference` | varchar | 否 | 业务/标识/历史候选 |
| `captured_at` | datetime | 是 | 业务/标识/历史候选 |
| `created_at` | datetime | 是 | 业务/标识/历史候选 |
| `updated_at` | datetime | 是 | 业务/标识/历史候选 |
| `source_inventory_lot_id` | integer | 是 | 业务/标识/历史候选 |

### warehouse_storage_cost_import_rows（16 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 业务/标识/历史候选 |
| `batch_id` | integer | 否 | 业务/标识/历史候选 |
| `source_row_number` | integer | 否 | 业务/标识/历史候选 |
| `reference_number` | varchar | 是 | 业务/标识/历史候选 |
| `tracking_number` | varchar | 是 | 业务/标识/历史候选 |
| `outbound_units` | integer | 否 | 业务/标识/历史候选 |
| `shipment_id` | integer | 是 | 业务/标识/历史候选 |
| `order_id` | integer | 是 | 业务/标识/历史候选 |
| `decision` | varchar | 否 | 业务/标识/历史候选 |
| `reason_code` | varchar | 是 | 业务/标识/历史候选 |
| `allocated_source_amount` | numeric | 是 | 业务/标识/历史候选 |
| `row_hash` | varchar | 否 | 技术诊断：登记待核验 |
| `raw_data` | text | 否 | 结构化证据：展开核验 |
| `normalized_data` | text | 否 | 结构化证据：展开核验 |
| `created_at` | datetime | 是 | 业务/标识/历史候选 |
| `updated_at` | datetime | 是 | 业务/标识/历史候选 |

### wlwy_ca_batch_items（14 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 业务/标识/历史候选 |
| `batch_id` | varchar | 否 | 业务/标识/历史候选 |
| `order_id` | integer | 否 | 业务/标识/历史候选 |
| `shipment_id` | integer | 否 | 业务/标识/历史候选 |
| `order_no` | varchar | 否 | 业务/标识/历史候选 |
| `reference` | varchar | 否 | 业务/标识/历史候选 |
| `payload_hash` | varchar | 否 | 结构化证据：展开核验 |
| `status` | varchar | 否 | 业务/标识/历史候选 |
| `result_code` | varchar | 是 | 业务/标识/历史候选 |
| `provider_order_id` | varchar | 是 | 业务/标识/历史候选 |
| `dry_run` | tinyint(1) | 否 | 业务/标识/历史候选 |
| `tracking_checked_at` | datetime | 是 | 业务/标识/历史候选 |
| `created_at` | datetime | 是 | 业务/标识/历史候选 |
| `updated_at` | datetime | 是 | 业务/标识/历史候选 |

### xlwms_de_dispatch_batch_items（9 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 业务/标识/历史候选 |
| `batch_id` | varchar | 否 | 业务/标识/历史候选 |
| `order_id` | integer | 否 | 业务/标识/历史候选 |
| `order_no` | varchar | 否 | 业务/标识/历史候选 |
| `payload_hash` | varchar | 否 | 结构化证据：展开核验 |
| `status` | varchar | 否 | 业务/标识/历史候选 |
| `result_code` | varchar | 是 | 业务/标识/历史候选 |
| `created_at` | datetime | 是 | 业务/标识/历史候选 |
| `updated_at` | datetime | 是 | 业务/标识/历史候选 |

### xlwms_dispatch_attempts（17 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 业务/标识/历史候选 |
| `order_id` | integer | 否 | 业务/标识/历史候选 |
| `warehouse_id` | integer | 否 | 业务/标识/历史候选 |
| `third_order_no` | varchar | 否 | 业务/标识/历史候选 |
| `state` | varchar | 否 | 业务/标识/历史候选 |
| `request_fingerprint` | varchar | 否 | 技术诊断：登记待核验 |
| `oms_order_no` | varchar | 是 | 业务/标识/历史候选 |
| `failure_code` | varchar | 是 | 业务/标识/历史候选 |
| `requested_by` | integer | 是 | 业务/标识/历史候选 |
| `created_at` | datetime | 是 | 业务/标识/历史候选 |
| `updated_at` | datetime | 是 | 业务/标识/历史候选 |
| `last_checked_at` | datetime | 是 | 业务/标识/历史候选 |
| `duplicate_match_field` | varchar | 是 | 业务/标识/历史候选 |
| `oms_status_code` | varchar | 是 | 业务/标识/历史候选 |
| `oms_status_checked_at` | datetime | 是 | 业务/标识/历史候选 |
| `oms_tracking_no` | varchar | 是 | 业务/标识/历史候选 |
| `oms_status_failure_code` | varchar | 是 | 业务/标识/历史候选 |

### xlwms_ny_dispatch_batch_items（9 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 业务/标识/历史候选 |
| `batch_id` | varchar | 否 | 业务/标识/历史候选 |
| `order_id` | integer | 否 | 业务/标识/历史候选 |
| `order_no` | varchar | 否 | 业务/标识/历史候选 |
| `payload_hash` | varchar | 否 | 结构化证据：展开核验 |
| `status` | varchar | 否 | 业务/标识/历史候选 |
| `result_code` | varchar | 是 | 业务/标识/历史候选 |
| `created_at` | datetime | 是 | 业务/标识/历史候选 |
| `updated_at` | datetime | 是 | 业务/标识/历史候选 |

### xlwms_reshipments（25 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 业务/标识/历史候选 |
| `original_order_id` | integer | 否 | 业务/标识/历史候选 |
| `original_shipment_id` | integer | 否 | 业务/标识/历史候选 |
| `warehouse_id` | integer | 否 | 业务/标识/历史候选 |
| `request_id` | varchar | 否 | 业务/标识/历史候选 |
| `third_order_no` | varchar | 否 | 业务/标识/历史候选 |
| `original_oms_order_no` | varchar | 是 | 业务/标识/历史候选 |
| `oms_order_no` | varchar | 是 | 业务/标识/历史候选 |
| `status` | varchar | 否 | 业务/标识/历史候选 |
| `reason` | varchar | 否 | 业务/标识/历史候选 |
| `memo` | varchar | 否 | 业务/标识/历史候选 |
| `payload_fingerprint` | varchar | 否 | 结构化证据：展开核验 |
| `sku_quantity_snapshot` | text | 否 | 结构化证据：展开核验 |
| `requested_by` | integer | 否 | 业务/标识/历史候选 |
| `approved_by` | integer | 是 | 业务/标识/历史候选 |
| `oms_checked_at` | datetime | 是 | 业务/标识/历史候选 |
| `last_error_code` | varchar | 是 | 业务/标识/历史候选 |
| `cost_status` | varchar | 否 | 业务/标识/历史候选 |
| `additional_cost_cny` | numeric | 是 | 业务/标识/历史候选 |
| `cost_evidence_reference` | varchar | 是 | 业务/标识/历史候选 |
| `created_at` | datetime | 是 | 业务/标识/历史候选 |
| `updated_at` | datetime | 是 | 业务/标识/历史候选 |
| `oms_status_code` | varchar | 是 | 业务/标识/历史候选 |
| `oms_tracking_no` | varchar | 是 | 业务/标识/历史候选 |
| `oms_status_checked_at` | datetime | 是 | 业务/标识/历史候选 |

### xlwms_web_draft_attempts（12 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 业务/标识/历史候选 |
| `order_id` | integer | 否 | 业务/标识/历史候选 |
| `warehouse_id` | integer | 否 | 业务/标识/历史候选 |
| `attempt_ref` | varchar | 否 | 业务/标识/历史候选 |
| `request_fingerprint` | varchar | 否 | 技术诊断：登记待核验 |
| `state` | varchar | 否 | 业务/标识/历史候选 |
| `oms_order_no` | varchar | 是 | 业务/标识/历史候选 |
| `duplicate_match_field` | varchar | 是 | 业务/标识/历史候选 |
| `failure_code` | varchar | 是 | 业务/标识/历史候选 |
| `requested_by` | integer | 是 | 业务/标识/历史候选 |
| `created_at` | datetime | 是 | 业务/标识/历史候选 |
| `updated_at` | datetime | 是 | 业务/标识/历史候选 |

## B. 扩展关联主数据及费用、库存、包装、供应商证据

### carrier_billing_import_batches（15 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 关联候选 |
| `provider` | varchar | 否 | 关联候选 |
| `original_filename` | varchar | 否 | 关联候选 |
| `source_checksum` | varchar | 否 | 技术诊断：登记待核验 |
| `parser_version` | varchar | 否 | 关联候选 |
| `plan_checksum` | varchar | 否 | 技术诊断：登记待核验 |
| `status` | varchar | 否 | 关联候选 |
| `total_rows` | integer | 否 | 关联候选 |
| `ready_count` | integer | 否 | 关联候选 |
| `review_count` | integer | 否 | 关联候选 |
| `skip_count` | integer | 否 | 关联候选 |
| `applied_by` | integer | 是 | 关联候选 |
| `applied_at` | datetime | 是 | 关联候选 |
| `created_at` | datetime | 是 | 关联候选 |
| `updated_at` | datetime | 是 | 关联候选 |

### companies（13 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 关联候选 |
| `name` | varchar | 否 | 关联候选 |
| `legal_name` | varchar | 是 | 关联候选 |
| `website_url` | varchar | 是 | 关联候选 |
| `website_domain_normalized` | varchar | 是 | 关联候选 |
| `country_code` | varchar | 是 | 关联候选 |
| `registration_number` | varchar | 是 | 关联候选 |
| `industry` | varchar | 是 | 关联候选 |
| `owner_id` | integer | 是 | 关联候选 |
| `status` | varchar | 否 | 关联候选 |
| `archived_at` | datetime | 是 | 关联候选 |
| `created_at` | datetime | 是 | 关联候选 |
| `updated_at` | datetime | 是 | 关联候选 |

### customer_addresses（14 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 关联候选 |
| `customer_id` | integer | 否 | 关联候选 |
| `address_type` | varchar | 否 | 关联候选 |
| `name` | varchar | 是 | 关联候选 |
| `company` | varchar | 是 | 关联候选 |
| `phone` | varchar | 是 | 关联候选 |
| `country_code` | varchar | 是 | 关联候选 |
| `province_state` | varchar | 是 | 关联候选 |
| `city` | varchar | 是 | 关联候选 |
| `address_line_1` | varchar | 是 | 关联候选 |
| `address_line_2` | varchar | 是 | 关联候选 |
| `postal_code` | varchar | 是 | 关联候选 |
| `created_at` | datetime | 是 | 关联候选 |
| `updated_at` | datetime | 是 | 关联候选 |

### customer_group_memberships（6 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 关联候选 |
| `customer_group_id` | integer | 否 | 关联候选 |
| `customer_id` | integer | 否 | 关联候选 |
| `added_by` | integer | 是 | 关联候选 |
| `created_at` | datetime | 是 | 关联候选 |
| `updated_at` | datetime | 是 | 关联候选 |

### customer_groups（5 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 关联候选 |
| `name` | varchar | 否 | 关联候选 |
| `description` | text | 是 | 关联候选 |
| `created_at` | datetime | 是 | 关联候选 |
| `updated_at` | datetime | 是 | 关联候选 |

### customers（12 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 关联候选 |
| `name` | varchar | 否 | 关联候选 |
| `email` | varchar | 是 | 关联候选 |
| `phone` | varchar | 是 | 关联候选 |
| `country_code` | varchar | 是 | 关联候选 |
| `language_code` | varchar | 是 | 关联候选 |
| `source_type` | varchar | 否 | 关联候选 |
| `owner_id` | integer | 是 | 关联候选 |
| `notes` | text | 是 | 关联候选 |
| `archived_at` | datetime | 是 | 关联候选 |
| `created_at` | datetime | 是 | 关联候选 |
| `updated_at` | datetime | 是 | 关联候选 |

### finance_fx_manual_rates（6 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `currency` | varchar | 否 | 关联候选 |
| `manual_rate_to_cny` | numeric | 否 | 关联候选 |
| `updated_by` | integer | 是 | 关联候选 |
| `created_at` | datetime | 是 | 关联候选 |
| `updated_at` | datetime | 是 | 关联候选 |
| `use_auto` | tinyint(1) | 否 | 关联候选 |

### kol_affiliate_accounts（23 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 关联候选 |
| `connection_key` | varchar | 否 | 关联候选 |
| `affiliate_id` | integer | 是 | 关联候选 |
| `kol_id` | integer | 是 | 关联候选 |
| `wordpress_user_id` | integer | 是 | 关联候选 |
| `wordpress_user_email` | varchar | 是 | 关联候选 |
| `display_name` | text | 是 | 关联候选 |
| `email` | varchar | 是 | 关联候选 |
| `provider_status` | varchar | 是 | 关联候选 |
| `origin` | varchar | 否 | 关联候选 |
| `sync_status` | varchar | 否 | 关联候选 |
| `reconciliation_status` | varchar | 否 | 关联候选 |
| `provisioning_status` | varchar | 否 | 关联候选 |
| `provision_idempotency_key` | varchar | 是 | 技术诊断：登记待核验 |
| `last_synced_at` | datetime | 是 | 关联候选 |
| `last_successful_sync_at` | datetime | 是 | 关联候选 |
| `last_error_code` | varchar | 是 | 关联候选 |
| `last_error_message` | text | 是 | 关联候选 |
| `created_at` | datetime | 是 | 关联候选 |
| `updated_at` | datetime | 是 | 关联候选 |
| `wordpress_user_login` | varchar | 是 | 关联候选 |
| `affiliate_url_slug` | text | 是 | 关联候选 |
| `affiliate_referral_url` | varchar | 是 | 关联候选 |

### kol_affiliate_coupons（22 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 关联候选 |
| `connection_key` | varchar | 否 | 关联候选 |
| `coupon_id` | integer | 是 | 关联候选 |
| `code` | varchar | 否 | 关联候选 |
| `normalized_code` | varchar | 否 | 关联候选 |
| `discount_type` | varchar | 是 | 关联候选 |
| `amount` | varchar | 是 | 关联候选 |
| `provider_status` | varchar | 是 | 关联候选 |
| `date_expires` | datetime | 是 | 关联候选 |
| `affiliate_id` | integer | 是 | 关联候选 |
| `kol_id` | integer | 是 | 关联候选 |
| `origin` | varchar | 否 | 关联候选 |
| `sync_status` | varchar | 否 | 关联候选 |
| `reconciliation_status` | varchar | 否 | 关联候选 |
| `provisioning_status` | varchar | 否 | 关联候选 |
| `provision_idempotency_key` | varchar | 是 | 技术诊断：登记待核验 |
| `last_synced_at` | datetime | 是 | 关联候选 |
| `last_successful_sync_at` | datetime | 是 | 关联候选 |
| `last_error_code` | varchar | 是 | 关联候选 |
| `last_error_message` | text | 是 | 关联候选 |
| `created_at` | datetime | 是 | 关联候选 |
| `updated_at` | datetime | 是 | 关联候选 |

### kol_affiliate_payouts（17 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 关联候选 |
| `connection_key` | varchar | 否 | 关联候选 |
| `payout_id` | integer | 否 | 关联候选 |
| `affiliate_id` | integer | 否 | 关联候选 |
| `kol_id` | integer | 是 | 关联候选 |
| `referral_ids` | text | 否 | 关联候选 |
| `amount` | numeric | 否 | 关联候选 |
| `currency` | varchar | 否 | 关联候选 |
| `payout_method` | varchar | 否 | 关联候选 |
| `provider_status` | varchar | 否 | 关联候选 |
| `payout_date` | datetime | 否 | 关联候选 |
| `reconciliation_status` | varchar | 否 | 关联候选 |
| `sync_status` | varchar | 否 | 关联候选 |
| `last_synced_at` | datetime | 是 | 关联候选 |
| `last_successful_sync_at` | datetime | 是 | 关联候选 |
| `created_at` | datetime | 是 | 关联候选 |
| `updated_at` | datetime | 是 | 关联候选 |

### kol_collaboration_approval_decisions（12 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 关联候选 |
| `collaboration_id` | integer | 否 | 关联候选 |
| `outcome` | varchar | 否 | 关联候选 |
| `source` | varchar | 否 | 关联候选 |
| `actor_user_id` | integer | 是 | 关联候选 |
| `cooperation_type` | varchar | 是 | 关联候选 |
| `agreement_amount` | numeric | 是 | 关联候选 |
| `currency` | varchar | 是 | 关联候选 |
| `reason_text` | text | 是 | 关联候选 |
| `decided_at` | datetime | 否 | 关联候选 |
| `created_at` | datetime | 是 | 关联候选 |
| `updated_at` | datetime | 是 | 关联候选 |

### kol_collaboration_products（8 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 关联候选 |
| `collaboration_id` | integer | 否 | 关联候选 |
| `product_id` | integer | 是 | 关联候选 |
| `sku_snapshot` | varchar | 否 | 结构化证据：展开核验 |
| `product_name_snapshot` | varchar | 是 | 结构化证据：展开核验 |
| `quantity` | integer | 否 | 关联候选 |
| `created_at` | datetime | 是 | 关联候选 |
| `updated_at` | datetime | 是 | 关联候选 |

### kols（47 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 关联候选 |
| `display_name` | varchar | 否 | 关联候选 |
| `legal_name` | varchar | 是 | 关联候选 |
| `country_code` | varchar | 是 | 关联候选 |
| `language` | varchar | 是 | 关联候选 |
| `status` | varchar | 否 | 关联候选 |
| `owner_id` | integer | 是 | 关联候选 |
| `relationship_stage` | varchar | 否 | 关联候选 |
| `cooperation_type` | varchar | 是 | 关联候选 |
| `joined_at` | datetime | 是 | 关联候选 |
| `archived_at` | datetime | 是 | 关联候选 |
| `notes` | text | 是 | 关联候选 |
| `created_at` | datetime | 是 | 关联候选 |
| `updated_at` | datetime | 是 | 关联候选 |
| `contact_email` | varchar | 是 | 关联候选 |
| `contact_phone` | varchar | 是 | 关联候选 |
| `tax_id` | text | 是 | 关联候选 |
| `payout_method` | varchar | 是 | 关联候选 |
| `payout_account` | text | 是 | 关联候选 |
| `shipping_recipient_name` | varchar | 是 | 关联候选 |
| `shipping_country` | varchar | 是 | 关联候选 |
| `shipping_province_state` | varchar | 是 | 关联候选 |
| `shipping_city` | varchar | 是 | 关联候选 |
| `shipping_postal_code` | varchar | 是 | 关联候选 |
| `shipping_address_line_1` | varchar | 是 | 关联候选 |
| `shipping_address_line_2` | varchar | 是 | 关联候选 |
| `contact_whatsapp` | varchar | 是 | 关联候选 |
| `other_contact` | varchar | 是 | 关联候选 |
| `preferred_contact_method` | varchar | 否 | 关联候选 |
| `level` | varchar | 是 | 关联候选 |
| `categories` | text | 是 | 关联候选 |
| `products` | text | 是 | 关联候选 |
| `content_format` | varchar | 是 | 关联候选 |
| `product_quantity` | integer | 是 | 关联候选 |
| `internal_contact` | varchar | 是 | 关联候选 |
| `mcn_agency` | varchar | 是 | 关联候选 |
| `is_mcn_managed` | tinyint(1) | 否 | 关联候选 |
| `gender` | varchar | 是 | 关联候选 |
| `avatar_path` | varchar | 是 | 关联候选 |
| `avatar_source` | varchar | 是 | 关联候选 |
| `avatar_updated_at` | datetime | 是 | 关联候选 |
| `approval_status` | varchar | 否 | 关联候选 |
| `approval_updated_at` | datetime | 是 | 关联候选 |
| `approval_manager_id` | integer | 是 | 关联候选 |
| `finance_owner_id` | integer | 是 | 关联候选 |
| `kol_profile_url` | varchar | 是 | 关联候选 |
| `shipping_customs_id` | text | 是 | 关联候选 |

### logistics_carrier_services（12 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 关联候选 |
| `carrier_id` | integer | 否 | 关联候选 |
| `service_key` | varchar | 否 | 关联候选 |
| `service_value` | varchar | 否 | 关联候选 |
| `name_en` | varchar | 是 | 关联候选 |
| `name_zh` | varchar | 是 | 关联候选 |
| `is_active` | tinyint(1) | 否 | 关联候选 |
| `sort_order` | integer | 否 | 关联候选 |
| `created_by` | integer | 是 | 关联候选 |
| `updated_by` | integer | 是 | 关联候选 |
| `created_at` | datetime | 是 | 关联候选 |
| `updated_at` | datetime | 是 | 关联候选 |

### logistics_carriers（11 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 关联候选 |
| `name` | varchar | 否 | 关联候选 |
| `is_active` | tinyint(1) | 否 | 关联候选 |
| `created_by` | integer | 是 | 关联候选 |
| `created_at` | datetime | 是 | 关联候选 |
| `updated_at` | datetime | 是 | 关联候选 |
| `name_en` | varchar | 是 | 关联候选 |
| `name_zh` | varchar | 是 | 关联候选 |
| `updated_by` | integer | 是 | 关联候选 |
| `default_service_id` | integer | 是 | 关联候选 |
| `display_name` | varchar | 是 | 关联候选 |

### logistics_historical_import_batches（15 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 关联候选 |
| `original_filename` | varchar | 否 | 关联候选 |
| `source_checksum` | varchar | 否 | 技术诊断：登记待核验 |
| `source_sheet` | varchar | 否 | 关联候选 |
| `reconciliation_batch_id` | integer | 是 | 关联候选 |
| `status` | varchar | 否 | 关联候选 |
| `total_rows` | integer | 否 | 关联候选 |
| `ready_count` | integer | 否 | 关联候选 |
| `review_count` | integer | 否 | 关联候选 |
| `skip_count` | integer | 否 | 关联候选 |
| `created_by` | integer | 是 | 关联候选 |
| `committed_by` | integer | 是 | 关联候选 |
| `committed_at` | datetime | 是 | 关联候选 |
| `created_at` | datetime | 是 | 关联候选 |
| `updated_at` | datetime | 是 | 关联候选 |

### logistics_historical_order_date_correction_batches（13 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 关联候选 |
| `materialization_batch_id` | integer | 否 | 关联候选 |
| `source_checksum` | varchar | 否 | 技术诊断：登记待核验 |
| `correction_version` | varchar | 否 | 关联候选 |
| `as_of_date` | date | 否 | 关联候选 |
| `status` | varchar | 否 | 关联候选 |
| `total_rows` | integer | 否 | 关联候选 |
| `ready_count` | integer | 否 | 关联候选 |
| `review_count` | integer | 否 | 关联候选 |
| `applied_count` | integer | 否 | 关联候选 |
| `created_by` | integer | 是 | 关联候选 |
| `created_at` | datetime | 是 | 关联候选 |
| `updated_at` | datetime | 是 | 关联候选 |

### logistics_historical_order_materialization_batches（11 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 关联候选 |
| `historical_import_batch_id` | integer | 否 | 关联候选 |
| `source_checksum` | varchar | 否 | 技术诊断：登记待核验 |
| `status` | varchar | 否 | 关联候选 |
| `total_rows` | integer | 否 | 关联候选 |
| `ready_count` | integer | 否 | 关联候选 |
| `review_count` | integer | 否 | 关联候选 |
| `already_applied_count` | integer | 否 | 关联候选 |
| `created_by` | integer | 是 | 关联候选 |
| `created_at` | datetime | 是 | 关联候选 |
| `updated_at` | datetime | 是 | 关联候选 |

### logistics_historical_rescue_attempt_projection_batches（13 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 关联候选 |
| `rescue_order_projection_batch_id` | integer | 否 | 关联候选 |
| `source_checksum` | varchar | 否 | 技术诊断：登记待核验 |
| `projection_version` | varchar | 否 | 关联候选 |
| `status` | varchar | 否 | 关联候选 |
| `total_rows` | integer | 否 | 关联候选 |
| `ready_count` | integer | 否 | 关联候选 |
| `review_count` | integer | 否 | 关联候选 |
| `applied_count` | integer | 否 | 关联候选 |
| `ready_manifest_sha256` | varchar | 是 | 结构化证据：展开核验 |
| `created_by` | integer | 是 | 关联候选 |
| `created_at` | datetime | 是 | 关联候选 |
| `updated_at` | datetime | 是 | 关联候选 |

### logistics_historical_rescue_order_projection_batches（13 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 关联候选 |
| `historical_import_batch_id` | integer | 否 | 关联候选 |
| `source_checksum` | varchar | 否 | 技术诊断：登记待核验 |
| `projection_version` | varchar | 否 | 关联候选 |
| `status` | varchar | 否 | 关联候选 |
| `total_rows` | integer | 否 | 关联候选 |
| `ready_count` | integer | 否 | 关联候选 |
| `review_count` | integer | 否 | 关联候选 |
| `applied_count` | integer | 否 | 关联候选 |
| `ready_manifest_sha256` | varchar | 是 | 结构化证据：展开核验 |
| `created_by` | integer | 是 | 关联候选 |
| `created_at` | datetime | 是 | 关联候选 |
| `updated_at` | datetime | 是 | 关联候选 |

### logistics_historical_shipment_attempt_projection_batches（11 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 关联候选 |
| `materialization_batch_id` | integer | 否 | 关联候选 |
| `source_checksum` | varchar | 否 | 技术诊断：登记待核验 |
| `status` | varchar | 否 | 关联候选 |
| `total_rows` | integer | 否 | 关联候选 |
| `ready_count` | integer | 否 | 关联候选 |
| `review_count` | integer | 否 | 关联候选 |
| `applied_count` | integer | 否 | 关联候选 |
| `created_by` | integer | 是 | 关联候选 |
| `created_at` | datetime | 是 | 关联候选 |
| `updated_at` | datetime | 是 | 关联候选 |

### logistics_rate_bands（12 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 关联候选 |
| `component_id` | integer | 否 | 关联候选 |
| `sequence` | integer | 否 | 关联候选 |
| `min_weight` | numeric | 是 | 关联候选 |
| `max_weight` | numeric | 是 | 关联候选 |
| `min_inclusive` | tinyint(1) | 否 | 关联候选 |
| `max_inclusive` | tinyint(1) | 否 | 关联候选 |
| `fixed_amount` | numeric | 是 | 关联候选 |
| `per_weight_amount` | numeric | 是 | 关联候选 |
| `per_extra_item_amount` | numeric | 是 | 关联候选 |
| `source_cells` | varchar | 否 | 关联候选 |
| `raw_values` | text | 是 | 关联候选 |

### logistics_rate_books（6 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 关联候选 |
| `key` | varchar | 否 | 关联候选 |
| `supplier_name` | varchar | 否 | 关联候选 |
| `display_name` | varchar | 否 | 关联候选 |
| `created_at` | datetime | 是 | 关联候选 |
| `updated_at` | datetime | 是 | 关联候选 |

### logistics_rate_components（18 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 关联候选 |
| `version_id` | integer | 否 | 关联候选 |
| `component_key` | varchar | 否 | 关联候选 |
| `warehouse_code` | varchar | 是 | 关联候选 |
| `carrier` | varchar | 否 | 关联候选 |
| `service` | varchar | 否 | 关联候选 |
| `destination_country` | varchar | 是 | 关联候选 |
| `destination_zone` | varchar | 是 | 关联候选 |
| `component_type` | varchar | 否 | 关联候选 |
| `currency` | varchar | 否 | 关联候选 |
| `weight_unit` | varchar | 否 | 关联候选 |
| `pricing_mode` | varchar | 否 | 关联候选 |
| `rule_spec` | text | 否 | 关联候选 |
| `source_sheet` | varchar | 否 | 关联候选 |
| `source_cells` | varchar | 否 | 关联候选 |
| `review_status` | varchar | 否 | 关联候选 |
| `created_at` | datetime | 是 | 关联候选 |
| `updated_at` | datetime | 是 | 关联候选 |

### logistics_rate_source_files（9 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 关联候选 |
| `sha256` | varchar | 否 | 关联候选 |
| `original_filename` | varchar | 否 | 关联候选 |
| `private_storage_path` | varchar | 否 | 关联候选 |
| `mime_type` | varchar | 否 | 关联候选 |
| `byte_size` | integer | 否 | 关联候选 |
| `uploaded_by` | integer | 是 | 关联候选 |
| `created_at` | datetime | 是 | 关联候选 |
| `updated_at` | datetime | 是 | 关联候选 |

### logistics_rate_versions（12 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 关联候选 |
| `book_id` | integer | 否 | 关联候选 |
| `source_file_id` | integer | 否 | 关联候选 |
| `version_number` | integer | 否 | 关联候选 |
| `status` | varchar | 否 | 关联候选 |
| `effective_from` | date | 是 | 关联候选 |
| `effective_until` | date | 是 | 关联候选 |
| `notes` | text | 是 | 关联候选 |
| `approved_by` | integer | 是 | 关联候选 |
| `approved_at` | datetime | 是 | 关联候选 |
| `created_at` | datetime | 是 | 关联候选 |
| `updated_at` | datetime | 是 | 关联候选 |

### logistics_rate_zones（16 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 关联候选 |
| `version_id` | integer | 否 | 关联候选 |
| `zone_key` | varchar | 否 | 关联候选 |
| `warehouse_code` | varchar | 否 | 关联候选 |
| `carrier` | varchar | 否 | 关联候选 |
| `service` | varchar | 否 | 关联候选 |
| `destination_country` | varchar | 否 | 关联候选 |
| `postal_match_type` | varchar | 否 | 关联候选 |
| `postal_start` | varchar | 否 | 关联候选 |
| `postal_end` | varchar | 是 | 关联候选 |
| `zone_label` | varchar | 否 | 关联候选 |
| `review_status` | varchar | 否 | 关联候选 |
| `source_sheet` | varchar | 否 | 关联候选 |
| `source_cells` | varchar | 否 | 关联候选 |
| `created_at` | datetime | 是 | 关联候选 |
| `updated_at` | datetime | 是 | 关联候选 |

### order_collaboration_partners（7 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 关联候选 |
| `code` | varchar | 否 | 关联候选 |
| `name` | varchar | 否 | 关联候选 |
| `is_active` | tinyint(1) | 否 | 关联候选 |
| `created_at` | datetime | 是 | 关联候选 |
| `updated_at` | datetime | 是 | 关联候选 |
| `identity_prefix` | varchar | 是 | 关联候选 |

### packaging_measurement_media（11 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 关联候选 |
| `record_id` | integer | 否 | 关联候选 |
| `kind` | varchar | 否 | 关联候选 |
| `disk` | varchar | 否 | 关联候选 |
| `path` | varchar | 否 | 关联候选 |
| `original_name` | varchar | 是 | 关联候选 |
| `mime_type` | varchar | 否 | 关联候选 |
| `size_bytes` | integer | 否 | 关联候选 |
| `sort_order` | integer | 否 | 关联候选 |
| `created_at` | datetime | 是 | 关联候选 |
| `updated_at` | datetime | 是 | 关联候选 |

### packaging_measurement_records（24 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 关联候选 |
| `product_id` | integer | 否 | 关联候选 |
| `warehouse_id` | integer | 是 | 关联候选 |
| `status` | varchar | 否 | 关联候选 |
| `packaging_method_key` | varchar | 是 | 关联候选 |
| `packaging_length_cm` | numeric | 是 | 关联候选 |
| `packaging_width_cm` | numeric | 是 | 关联候选 |
| `packaging_height_cm` | numeric | 是 | 关联候选 |
| `packaged_weight_kg` | numeric | 是 | 关联候选 |
| `measured_at` | datetime | 是 | 关联候选 |
| `note` | text | 是 | 关联候选 |
| `created_by` | integer | 否 | 关联候选 |
| `submitted_at` | datetime | 是 | 关联候选 |
| `reviewed_by` | integer | 是 | 关联候选 |
| `reviewed_at` | datetime | 是 | 关联候选 |
| `review_note` | text | 是 | 关联候选 |
| `created_at` | datetime | 是 | 关联候选 |
| `updated_at` | datetime | 是 | 关联候选 |
| `resubmission_of_id` | integer | 是 | 关联候选 |
| `photo_requirement_reason` | varchar | 是 | 关联候选 |
| `upgrade_from_record_id` | integer | 是 | 关联候选 |
| `upgrade_plan` | text | 是 | 关联候选 |
| `standard_adopted_at` | datetime | 是 | 关联候选 |
| `upgrade_quote_snapshot` | text | 是 | 结构化证据：展开核验 |

### product_cost_sources（17 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 关联候选 |
| `product_id` | integer | 否 | 关联候选 |
| `source_key` | varchar | 否 | 关联候选 |
| `unit_cost` | numeric | 否 | 关联候选 |
| `currency` | varchar | 否 | 关联候选 |
| `provenance` | varchar | 否 | 关联候选 |
| `status` | varchar | 否 | 关联候选 |
| `source_type` | varchar | 否 | 关联候选 |
| `source_reference` | varchar | 否 | 关联候选 |
| `effective_from` | date | 否 | 关联候选 |
| `effective_to` | date | 是 | 关联候选 |
| `source_at` | datetime | 是 | 关联候选 |
| `confirmed_at` | datetime | 是 | 关联候选 |
| `metadata` | text | 是 | 结构化证据：展开核验 |
| `source_fingerprint` | varchar | 否 | 技术诊断：登记待核验 |
| `created_at` | datetime | 是 | 关联候选 |
| `updated_at` | datetime | 是 | 关联候选 |

### product_external_references（8 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 关联候选 |
| `product_id` | integer | 否 | 关联候选 |
| `provider` | varchar | 否 | 关联候选 |
| `connection_key` | varchar | 否 | 关联候选 |
| `reference` | varchar | 否 | 关联候选 |
| `reference_type` | varchar | 否 | 关联候选 |
| `created_at` | datetime | 是 | 关联候选 |
| `updated_at` | datetime | 是 | 关联候选 |

### product_material_versions（16 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 关联候选 |
| `material_code` | varchar | 否 | 关联候选 |
| `code_key` | varchar | 否 | 关联候选 |
| `material_name` | text | 否 | 关联候选 |
| `product_id` | integer | 是 | 关联候选 |
| `binding_source` | varchar | 是 | 关联候选 |
| `binding_evidence` | text | 是 | 关联候选 |
| `factory_stock_approved` | tinyint(1) | 否 | 关联候选 |
| `factory_stock_evidence` | text | 是 | 关联候选 |
| `verified_by` | integer | 是 | 关联候选 |
| `verified_at` | datetime | 是 | 关联候选 |
| `factory_physical_qty` | integer | 是 | 关联候选 |
| `warehouse_007_qty` | integer | 是 | 关联候选 |
| `last_snapshot_id` | integer | 是 | 结构化证据：展开核验 |
| `created_at` | datetime | 是 | 关联候选 |
| `updated_at` | datetime | 是 | 关联候选 |

### product_packaging_profile_media（11 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 关联候选 |
| `product_packaging_profile_id` | integer | 否 | 关联候选 |
| `kind` | varchar | 否 | 关联候选 |
| `disk` | varchar | 否 | 关联候选 |
| `path` | varchar | 否 | 关联候选 |
| `original_name` | varchar | 是 | 关联候选 |
| `mime_type` | varchar | 否 | 关联候选 |
| `size_bytes` | integer | 否 | 关联候选 |
| `sort_order` | integer | 否 | 关联候选 |
| `created_at` | datetime | 是 | 关联候选 |
| `updated_at` | datetime | 是 | 关联候选 |

### product_packaging_profiles（14 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 关联候选 |
| `product_id` | integer | 否 | 关联候选 |
| `current_measurement_record_id` | integer | 是 | 关联候选 |
| `preset_key` | varchar | 是 | 关联候选 |
| `custom_method` | varchar | 是 | 关联候选 |
| `scenario` | varchar | 是 | 关联候选 |
| `version` | varchar | 是 | 关联候选 |
| `custom_materials` | text | 是 | 关联候选 |
| `custom_steps` | text | 是 | 关联候选 |
| `custom_tips` | text | 是 | 关联候选 |
| `is_active` | tinyint(1) | 否 | 关联候选 |
| `created_at` | datetime | 是 | 关联候选 |
| `updated_at` | datetime | 是 | 关联候选 |
| `units_per_carton` | integer | 是 | 关联候选 |

### product_shipping_weight_standard_candidate_evidences（5 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `candidate_id` | integer | 否 | 关联候选 |
| `product_weight_evidence_id` | integer | 否 | 关联候选 |
| `is_eligible` | tinyint(1) | 否 | 关联候选 |
| `is_gross_outlier` | tinyint(1) | 否 | 关联候选 |
| `deviation_ratio` | numeric | 是 | 关联候选 |

### product_shipping_weight_standard_candidates（20 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 关联候选 |
| `product_id` | integer | 否 | 关联候选 |
| `suggested_weight_kg` | numeric | 否 | 关联候选 |
| `algorithm_version` | varchar | 否 | 关联候选 |
| `workflow_status` | varchar | 否 | 关联候选 |
| `confidence_status` | varchar | 否 | 关联候选 |
| `raw_sample_count` | integer | 否 | 关联候选 |
| `eligible_sample_count` | integer | 否 | 关联候选 |
| `gross_outlier_count` | integer | 否 | 关联候选 |
| `eligible_min_kg` | numeric | 是 | 关联候选 |
| `eligible_max_kg` | numeric | 是 | 关联候选 |
| `eligible_spread_ratio` | numeric | 是 | 关联候选 |
| `policy_json` | text | 否 | 关联候选 |
| `fingerprint` | varchar | 否 | 技术诊断：登记待核验 |
| `created_by_user_id` | integer | 是 | 关联候选 |
| `reviewed_by_user_id` | integer | 是 | 关联候选 |
| `reviewed_at` | datetime | 是 | 关联候选 |
| `rejection_note` | text | 是 | 关联候选 |
| `created_at` | datetime | 是 | 关联候选 |
| `updated_at` | datetime | 是 | 关联候选 |

### product_sku_aliases（18 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 关联候选 |
| `product_id` | integer | 否 | 关联候选 |
| `alias_sku` | varchar | 否 | 关联候选 |
| `match_key` | varchar | 否 | 关联候选 |
| `source_type` | varchar | 否 | 关联候选 |
| `source_reference` | varchar | 是 | 关联候选 |
| `notes` | text | 是 | 关联候选 |
| `created_by_user_id` | integer | 是 | 关联候选 |
| `created_at` | datetime | 是 | 关联候选 |
| `updated_at` | datetime | 是 | 关联候选 |
| `is_active` | tinyint(1) | 否 | 关联候选 |
| `oms_verified_at` | datetime | 是 | 关联候选 |
| `oms_verified_by_user_id` | integer | 是 | 关联候选 |
| `updated_by_user_id` | integer | 是 | 关联候选 |
| `oms_identity_evidence` | text | 是 | 关联候选 |
| `oms_dispatch_approved_at` | datetime | 是 | 关联候选 |
| `oms_dispatch_canonical_sku` | varchar | 是 | 关联候选 |
| `oms_dispatch_approved_by_user_id` | integer | 是 | 关联候选 |

### product_warehouse_skus（10 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 关联候选 |
| `product_id` | integer | 否 | 关联候选 |
| `warehouse_id` | integer | 否 | 关联候选 |
| `sku` | varchar | 否 | 关联候选 |
| `is_active` | tinyint(1) | 否 | 关联候选 |
| `verified_at` | datetime | 是 | 关联候选 |
| `verified_by` | integer | 是 | 关联候选 |
| `verification_note` | varchar | 是 | 关联候选 |
| `created_at` | datetime | 是 | 关联候选 |
| `updated_at` | datetime | 是 | 关联候选 |

### product_weight_evidences（16 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 关联候选 |
| `product_id` | integer | 否 | 关联候选 |
| `weight_kind` | varchar | 否 | 关联候选 |
| `observed_weight_kg` | numeric | 否 | 关联候选 |
| `raw_sku` | varchar | 是 | 关联候选 |
| `source_type` | varchar | 否 | 关联候选 |
| `source_reference` | varchar | 是 | 关联候选 |
| `source_note` | text | 是 | 关联候选 |
| `observed_at` | datetime | 是 | 关联候选 |
| `status` | varchar | 否 | 关联候选 |
| `created_by_user_id` | integer | 是 | 关联候选 |
| `reviewed_by_user_id` | integer | 是 | 关联候选 |
| `reviewed_at` | datetime | 是 | 关联候选 |
| `rejection_note` | text | 是 | 关联候选 |
| `created_at` | datetime | 是 | 关联候选 |
| `updated_at` | datetime | 是 | 关联候选 |

### products（38 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 关联候选 |
| `woocommerce_product_id` | integer | 是 | 关联候选 |
| `source_type` | varchar | 否 | 关联候选 |
| `product_type` | varchar | 否 | 关联候选 |
| `sku` | varchar | 是 | 关联候选 |
| `gtin` | varchar | 是 | 关联候选 |
| `name` | varchar | 否 | 关联候选 |
| `unit` | varchar | 是 | 关联候选 |
| `is_active` | tinyint(1) | 否 | 关联候选 |
| `weight_kg` | numeric | 是 | 关联候选 |
| `sale_price` | numeric | 是 | 关联候选 |
| `regular_price` | numeric | 是 | 关联候选 |
| `shipping_weight_kg` | numeric | 是 | 关联候选 |
| `length_cm` | numeric | 是 | 关联候选 |
| `width_cm` | numeric | 是 | 关联候选 |
| `height_cm` | numeric | 是 | 关联候选 |
| `country_of_origin` | varchar | 是 | 关联候选 |
| `hs_code` | varchar | 是 | 关联候选 |
| `standard_production_cost` | numeric | 是 | 关联候选 |
| `standard_packaging_cost` | numeric | 是 | 关联候选 |
| `standard_purchase_cost` | numeric | 是 | 关联候选 |
| `cost_currency` | varchar | 是 | 关联候选 |
| `cost_note` | text | 是 | 关联候选 |
| `notes` | text | 是 | 关联候选 |
| `created_at` | datetime | 是 | 关联候选 |
| `updated_at` | datetime | 是 | 关联候选 |
| `weight_evidence_id` | integer | 是 | 关联候选 |
| `shipping_weight_evidence_id` | integer | 是 | 关联候选 |
| `shipping_weight_standard_candidate_id` | integer | 是 | 关联候选 |
| `label_sku` | varchar | 是 | 关联候选 |
| `label_description` | varchar | 是 | 关联候选 |
| `barcode_69` | varchar | 是 | 关联候选 |
| `brand` | varchar | 是 | 关联候选 |
| `has_battery` | tinyint(1) | 否 | 关联候选 |
| `brand_local_override` | tinyint(1) | 否 | 关联候选 |
| `woocommerce_brand` | varchar | 是 | 关联候选 |
| `has_liquid` | tinyint(1) | 否 | 关联候选 |
| `material_full_name` | text | 是 | 关联候选 |

### shipout_production_batches（8 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | varchar | 否 | 关联候选 |
| `operator_user_id` | integer | 否 | 关联候选 |
| `status` | varchar | 否 | 关联候选 |
| `dry_run` | tinyint(1) | 否 | 关联候选 |
| `total` | integer | 否 | 关联候选 |
| `finished_at` | datetime | 是 | 关联候选 |
| `created_at` | datetime | 是 | 关联候选 |
| `updated_at` | datetime | 是 | 关联候选 |

### sync_runs（18 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 关联候选 |
| `run_type` | varchar | 否 | 关联候选 |
| `provider_key` | varchar | 是 | 关联候选 |
| `connection_key` | varchar | 是 | 关联候选 |
| `status` | varchar | 否 | 关联候选 |
| `requested_items` | integer | 否 | 关联候选 |
| `processed_items` | integer | 否 | 关联候选 |
| `succeeded_items` | integer | 否 | 关联候选 |
| `retrying_items` | integer | 否 | 关联候选 |
| `failed_items` | integer | 否 | 关联候选 |
| `conflict_items` | integer | 否 | 关联候选 |
| `skipped_items` | integer | 否 | 关联候选 |
| `initiated_by` | integer | 是 | 关联候选 |
| `context` | text | 是 | 结构化证据：展开核验 |
| `started_at` | datetime | 否 | 关联候选 |
| `completed_at` | datetime | 是 | 关联候选 |
| `created_at` | datetime | 是 | 关联候选 |
| `updated_at` | datetime | 是 | 关联候选 |

### users（14 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 关联候选 |
| `name` | varchar | 否 | 关联候选 |
| `email` | varchar | 否 | 账号关联：权限核验 |
| `email_verified_at` | datetime | 是 | 账号关联：权限核验 |
| `password` | varchar | 否 | 安全隔离 |
| `remember_token` | varchar | 是 | 安全隔离 |
| `created_at` | datetime | 是 | 关联候选 |
| `updated_at` | datetime | 是 | 关联候选 |
| `is_active` | tinyint(1) | 否 | 账号关联：权限核验 |
| `permission_mode` | varchar | 否 | 账号关联：权限核验 |
| `contact_name` | varchar | 是 | 账号关联：权限核验 |
| `mobile` | varchar | 是 | 账号关联：权限核验 |
| `phone` | varchar | 是 | 账号关联：权限核验 |
| `qq` | varchar | 是 | 账号关联：权限核验 |

### warehouse_bill_import_batches（24 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 关联候选 |
| `provider` | varchar | 否 | 关联候选 |
| `warehouse_id` | integer | 否 | 关联候选 |
| `original_filename` | varchar | 否 | 关联候选 |
| `source_checksum` | varchar | 否 | 技术诊断：登记待核验 |
| `parser_version` | varchar | 否 | 关联候选 |
| `plan_checksum` | varchar | 否 | 技术诊断：登记待核验 |
| `status` | varchar | 否 | 关联候选 |
| `invoice_number` | varchar | 是 | 关联候选 |
| `client_name` | varchar | 是 | 关联候选 |
| `invoice_date` | date | 是 | 关联候选 |
| `currency` | varchar | 否 | 关联候选 |
| `invoice_total` | numeric | 否 | 关联候选 |
| `shipping_total` | numeric | 否 | 关联候选 |
| `parcel_outbound_total` | numeric | 否 | 关联候选 |
| `storage_total` | numeric | 否 | 关联候选 |
| `total_rows` | integer | 否 | 关联候选 |
| `shipping_rows` | integer | 否 | 关联候选 |
| `parcel_outbound_rows` | integer | 否 | 关联候选 |
| `storage_rows` | integer | 否 | 关联候选 |
| `applied_by` | integer | 是 | 关联候选 |
| `applied_at` | datetime | 是 | 关联候选 |
| `created_at` | datetime | 是 | 关联候选 |
| `updated_at` | datetime | 是 | 关联候选 |

### warehouse_bill_import_rows（17 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 关联候选 |
| `batch_id` | integer | 否 | 关联候选 |
| `category` | varchar | 否 | 关联候选 |
| `source_sheet` | varchar | 否 | 关联候选 |
| `source_row_number` | integer | 否 | 关联候选 |
| `transaction_number` | varchar | 是 | 关联候选 |
| `outbound_order_number` | varchar | 是 | 关联候选 |
| `tracking_number` | varchar | 是 | 关联候选 |
| `charged_on` | date | 否 | 关联候选 |
| `quantity` | integer | 否 | 关联候选 |
| `charge_item_name` | varchar | 是 | 关联候选 |
| `charge_amount` | numeric | 否 | 关联候选 |
| `row_hash` | varchar | 否 | 技术诊断：登记待核验 |
| `raw_data` | text | 否 | 结构化证据：展开核验 |
| `normalized_data` | text | 否 | 结构化证据：展开核验 |
| `created_at` | datetime | 是 | 关联候选 |
| `updated_at` | datetime | 是 | 关联候选 |

### warehouse_gift_sku_mappings（9 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 关联候选 |
| `warehouse_id` | integer | 否 | 关联候选 |
| `source_sku` | varchar | 否 | 关联候选 |
| `fulfillment_product_id` | integer | 否 | 关联候选 |
| `priority` | integer | 否 | 关联候选 |
| `is_active` | tinyint(1) | 否 | 关联候选 |
| `note` | varchar | 是 | 关联候选 |
| `created_at` | datetime | 是 | 关联候选 |
| `updated_at` | datetime | 是 | 关联候选 |

### warehouse_inventory（17 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 关联候选 |
| `warehouse_id` | integer | 否 | 关联候选 |
| `product_id` | integer | 否 | 关联候选 |
| `quantity_on_hand` | integer | 否 | 关联候选 |
| `quantity_reserved` | integer | 否 | 关联候选 |
| `inbound_at` | datetime | 是 | 关联候选 |
| `location` | varchar | 是 | 关联候选 |
| `standard_qoh` | integer | 是 | 关联候选 |
| `expected_restock_qty` | integer | 否 | 关联候选 |
| `created_at` | datetime | 是 | 关联候选 |
| `updated_at` | datetime | 是 | 关联候选 |
| `deleted_at` | datetime | 是 | 关联候选 |
| `two_month_demand_override` | integer | 是 | 关联候选 |
| `provider_available_quantity` | integer | 是 | 关联候选 |
| `provider_stock_synced_at` | datetime | 是 | 关联候选 |
| `factory_native_status` | varchar | 是 | 关联候选 |
| `factory_native_snapshot_id` | integer | 是 | 结构化证据：展开核验 |

### warehouse_inventory_lots（9 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 关联候选 |
| `warehouse_id` | integer | 否 | 关联候选 |
| `product_id` | integer | 否 | 关联候选 |
| `stock_status` | varchar | 否 | 关联候选 |
| `putaway_date` | date | 是 | 关联候选 |
| `quantity` | integer | 否 | 关联候选 |
| `sync_batch_id` | integer | 是 | 关联候选 |
| `created_at` | datetime | 是 | 关联候选 |
| `updated_at` | datetime | 是 | 关联候选 |

### warehouse_service_regions（6 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 关联候选 |
| `warehouse_id` | integer | 否 | 关联候选 |
| `country_code` | varchar | 否 | 关联候选 |
| `priority` | integer | 否 | 关联候选 |
| `created_at` | datetime | 是 | 关联候选 |
| `updated_at` | datetime | 是 | 关联候选 |

### warehouse_storage_cost_import_batches（28 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 关联候选 |
| `provider` | varchar | 否 | 关联候选 |
| `warehouse_id` | integer | 否 | 关联候选 |
| `billing_period_start` | date | 否 | 关联候选 |
| `billing_period_end` | date | 否 | 关联候选 |
| `original_filename` | varchar | 否 | 关联候选 |
| `source_checksum` | varchar | 否 | 技术诊断：登记待核验 |
| `parser_version` | varchar | 否 | 关联候选 |
| `plan_checksum` | varchar | 否 | 技术诊断：登记待核验 |
| `status` | varchar | 否 | 关联候选 |
| `storage_pool_amount` | numeric | 否 | 关联候选 |
| `currency` | varchar | 否 | 关联候选 |
| `allocation_rate_per_unit` | numeric | 否 | 关联候选 |
| `total_rows` | integer | 否 | 关联候选 |
| `ready_count` | integer | 否 | 关联候选 |
| `excluded_count` | integer | 否 | 关联候选 |
| `review_count` | integer | 否 | 关联候选 |
| `total_outbound_units` | integer | 否 | 关联候选 |
| `ready_customer_units` | integer | 否 | 关联候选 |
| `excluded_units` | integer | 否 | 关联候选 |
| `review_units` | integer | 否 | 关联候选 |
| `ready_customer_source_amount` | numeric | 否 | 关联候选 |
| `excluded_source_amount` | numeric | 否 | 关联候选 |
| `review_source_amount` | numeric | 否 | 关联候选 |
| `applied_by` | integer | 是 | 关联候选 |
| `applied_at` | datetime | 是 | 关联候选 |
| `created_at` | datetime | 是 | 关联候选 |
| `updated_at` | datetime | 是 | 关联候选 |

### warehouses（23 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 关联候选 |
| `slug` | varchar | 否 | 关联候选 |
| `code` | varchar | 否 | 关联候选 |
| `name` | varchar | 否 | 关联候选 |
| `country_code` | varchar | 是 | 关联候选 |
| `address_line1` | varchar | 是 | 关联候选 |
| `address_line2` | varchar | 是 | 关联候选 |
| `city` | varchar | 是 | 关联候选 |
| `state_region` | varchar | 是 | 关联候选 |
| `postal_code` | varchar | 是 | 关联候选 |
| `timezone` | varchar | 是 | 关联候选 |
| `type` | varchar | 否 | 关联候选 |
| `is_active` | tinyint(1) | 否 | 关联候选 |
| `priority` | integer | 否 | 关联候选 |
| `billing_markdown` | text | 是 | 关联候选 |
| `created_at` | datetime | 是 | 关联候选 |
| `updated_at` | datetime | 是 | 关联候选 |
| `ownership_type` | varchar | 否 | 关联候选 |
| `is_domestic` | tinyint(1) | 否 | 关联候选 |
| `replenishment_lead_time_days` | integer | 是 | 关联候选 |
| `replenishment_safety_stock_days` | integer | 是 | 关联候选 |
| `replenishment_target_cover_days` | integer | 是 | 关联候选 |
| `fulfillment_available_on` | date | 是 | 关联候选 |

### wlwy_ca_batches（6 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | varchar | 否 | 关联候选 |
| `operator_user_id` | integer | 否 | 关联候选 |
| `status` | varchar | 否 | 关联候选 |
| `dry_run` | tinyint(1) | 否 | 关联候选 |
| `created_at` | datetime | 是 | 关联候选 |
| `updated_at` | datetime | 是 | 关联候选 |

### xlwms_de_dispatch_batches（8 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | varchar | 否 | 关联候选 |
| `operator_user_id` | integer | 否 | 关联候选 |
| `status` | varchar | 否 | 关联候选 |
| `dry_run` | tinyint(1) | 否 | 关联候选 |
| `total` | integer | 否 | 关联候选 |
| `finished_at` | datetime | 是 | 关联候选 |
| `created_at` | datetime | 是 | 关联候选 |
| `updated_at` | datetime | 是 | 关联候选 |

### xlwms_ny_dispatch_batches（8 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | varchar | 否 | 关联候选 |
| `operator_user_id` | integer | 否 | 关联候选 |
| `status` | varchar | 否 | 关联候选 |
| `dry_run` | tinyint(1) | 否 | 关联候选 |
| `total` | integer | 否 | 关联候选 |
| `finished_at` | datetime | 是 | 关联候选 |
| `created_at` | datetime | 是 | 关联候选 |
| `updated_at` | datetime | 是 | 关联候选 |

### xlwms_reshipment_events（8 字段）

| 字段 | 迁移后类型 | 可空 | 处理候选 |
|---|---|---|---|
| `id` | integer | 否 | 关联候选 |
| `reshipment_id` | integer | 否 | 关联候选 |
| `previous_status` | varchar | 是 | 关联候选 |
| `status` | varchar | 否 | 关联候选 |
| `event_code` | varchar | 否 | 关联候选 |
| `actor_id` | integer | 是 | 关联候选 |
| `oms_order_no` | varchar | 是 | 关联候选 |
| `created_at` | datetime | 否 | 关联候选 |

## C. 派生字段及返回契约候选源码索引

列出源码实际字面数组键和同一行 only 属性，附源文件行号。包含派生业务值、结构内部键、权限/UI 元数据及非订单操作键；这是候选索引，不等于最终可选字段。动态键、展开、外部 JSON、模型访问器需 F1-B 核验。

### app/Modules/Customers/Application/CustomerSubscriberProjection.php

`channel` (41)；`consent_source` (42)；`email` (60)；`id` (41)；`last_synced_at` (44)；`matched` (47,65)；`provider` (41)；`source_site` (42)；`status` (42)；`status_updated_at` (44)；`subscribed_at` (43)；`subscriber_email` (48,65)；`subscription_facts` (49,65)；`subscription_statuses` (50,65)；`unsubscribed_at` (43)

### app/Modules/Customers/Experience/Controllers/CustomerController.php

`Content-Disposition` (382,383,393)；`Content-Type` (382,383,391,393)；`active_customer` (75)；`address_line_1` (452)；`address_line_2` (453)；`address_type` (407)；`archived` (64,388)；`archived_at` (434)；`audit` (314)；`average_order_value` (159)；`batch` (366,371)；`billingAddress` (296,324)；`canExport` (181)；`canImport` (180)；`canOperate` (179,315)；`churn_risk` (76)；`city` (451)；`columns` (356)；`company` (447)；`country_code` (64,388,427,449,464)；`create` (366)；`created_at` (435)；`csv_import` (43)；`currency` (142,156)；`customer` (295,323)；`customer_id` (407)；`customer_ids` (236)；`customer_number` (423)；`customers` (146,229)；`description` (188,195,208,215,307)；`dormant_customer` (77)；`email` (230,425,462,504)；`error` (366)；`external_platform` (44)；`file` (364)；`filters` (167)；`first_order_date` (300)；`gridPreference` (184)；`gridPreferenceNamespace` (183)；`group` (64,66,82,388)；`has_shipment` (73)；`high_frequency` (78)；`high_value` (79)；`history` (356)；`id` (186,193,230,307,422,431)；`language_code` (428,465)；`last_order_date` (301)；`manual` (40)；`manualGroups` (185,306)；`matched` (148)；`member_count` (189,196)；`message` (362)；`metrics` (298)；`multi_product_single_order` (72)；`name` (187,194,208,215,230,307,424,431,446,461)；`new_customer` (70)；`new_this_month` (171)；`no_purchase` (69)；`no_shipment_yet` (74)；`notes` (432,468)；`order_count` (158,299)；`orders_count` (433)；`orders_this_month` (172)；`owner` (431)；`owner_id` (467)；`owners` (251,326)；`pendingSupportTickets` (312)；`pending_support_tickets` (177)；`phone` (230,426,448,463)；`postal_code` (454)；`province_state` (450)；`recentOrders` (309)；`repeat_customer` (71)；`revenue` (142,157)；`revenue_by_currency` (302)；`revenue_this_month` (173)；`rmb_estimate` (174)；`search` (64,228,388)；`selectedManualGroup` (192)；`shipment_count` (303)；`shipments` (310)；`shippingAddress` (297,325)；`source_label` (430)；`source_type` (64,388,429,466)；`sources` (168,252,327)；`stats` (169,366)；`subscriber_count_available` (175)；`subscriber_email` (148)；`subscriber_identity_links` (176)；`subscription` (313)；`subscription_facts` (148)；`subscription_statuses` (148)；`supportTickets` (311)；`systemGroupCounts` (191)；`systemSegments` (305)；`total` (366)；`total_customers` (170)；`unchanged` (366)；`update` (366)；`updated_at` (436)；`vip` (80)；`warning` (366)；`website` (41)；`woocommerce` (42)；`workspace` (182)

### app/Modules/Customers/Experience/Controllers/CustomerDashboardController.php

`canExport` (65)；`canImport` (64)；`canOperate` (62)；`canViewOrders` (63)；`currency` (49)；`metrics` (54)；`new_this_month` (56)；`orders_this_month` (57)；`pending_support_tickets` (60)；`revenue` (50)；`revenue_this_month` (58)；`subscriber_identity_links` (59)；`total_customers` (55)

### app/Modules/Finance/Application/CostMaterializationService.php

`actual_amount` (1743)；`actual_currency` (1744)；`actual_provenance` (1746)；`actual_source_reference` (1745)；`aggregation_rule` (1126,1140,1203,1599)；`allocation_row_ids` (1027)；`allocation_rule` (974)；`amount` (1511,1527,1583,1584,1585,1587,1620,1622,1624,1695,1965)；`applied` (139,158,196,215,246,265,295,311,337,344,371,387,417,433,461,477,531,554,569,592,607,630,910,925)；`base_amount` (718,831,882,983,1038,1142,1207,1246,1284,1330,1380,1605,1669,1711)；`base_currency` (1712)；`basis` (1366)；`basis_amount` (1367)；`batch_id` (1022,1529)；`billing_document_number` (1163,1194,1235,1279,1587)；`billing_id` (1161,1187,1234,1279,1587)；`billing_period_end` (1025)；`billing_period_start` (1024)；`blocked` (139,158,196,215,246,265,295,311,337,344,371,387,417,433,461,477,531,554,569,592,607,630,910,925,1622)；`blocker` (1938,1970)；`candidates` (70,99,128,177,186,236,285,323,328,361,407,451,498,521,901)；`canonical_from` (997)；`carrier` (1100,1160,1191)；`components` (1582)；`consumed_units` (970)；`consumption_ids` (971)；`cost_type` (1694,1735,1742,1938,1965,1970)；`currency` (680,752,1511,1527,1583,1584,1585,1587,1590,1696,1965)；`data_source` (1164,1195,1237,1279)；`double_count_guard` (1600)；`effective_at` (1700)；`effective_from` (682,754)；`entry` (1685,1754)；`erp_order_id` (1572)；`estimated_amount` (1736)；`estimated_currency` (1737)；`estimated_provenance` (1739)；`estimated_source_reference` (1738)；`evidence` (1511)；`exchange_rate` (1708)；`exchange_rate_date` (1709)；`exchange_rate_source` (1710)；`fee_rate` (1365)；`first_mile_cost` (1560,1584,1811)；`fulfillment_order_id` (1093,1157,1188)；`fulfillment_suffix` (1094,1157,1188)；`fx` (1165,1196,1479,1511,1530,1584,1585,1587,1620,1622,1625)；`fx_reason` (710,827,878,979,1034,1128,1180,1206,1242,1282,1323,1376,1604,1665)；`item_id` (661,670,677,742,749,1454,1473)；`items` (1106,1160,1196)；`last_mile_cost` (1563,1587,1812)；`line_breakdown` (701,766)；`lines` (1583)；`noop` (139,196,246,295,337,371,417,461,531,569,607,910)；`note` (1702)；`order_currency` (708,1321,1375)；`order_id` (67,96,124,173,182,233,282,323,328,358,404,448,495,518,898)；`origin_fulfillment_id` (1575)；`outbound_units` (1026)；`overseas_handling_cost` (1561,1585)；`p7_batch_id` (953,998)；`p7_billing_period_end` (954,999)；`p82_age_days` (804)；`p82_confidence` (848)；`p82_maturity_state` (798,805)；`p82_reconciliation_due` (799,806)；`p82_sample_count` (849)；`p82_source_detail` (850)；`p82_tier` (847)；`p9_source_reference` (952)；`plan_checksum` (1029)；`posted_amount` (1162,1193,1477)；`posted_currency` (1162,1193,1477)；`posting_fx` (717,1330)；`product_cost` (1559,1583)；`product_id` (677,749,1473)；`product_ids` (766)；`product_name` (678,750)；`provenance` (682,754,1697,1965)；`provider_order_total` (1358)；`provider_reference` (1164,1195,1236,1279,1587)；`quantity` (679,751,1474)；`reason` (1574)；`referral_ids` (1661)；`refund_policy` (1368)；`replacement_breakdown` (1424,1433,1442,1455,1469,1516,1541,1598)；`replacement_count` (176,185,1421,1430,1440,1452,1462,1468,1491,1502,1516,1540,1597)；`replacement_order_id` (1422,1431,1441,1453,1462,1468,1491,1502,1507,1508,1516,1522,1525,1540,1547,1553,1571)；`replacement_suffix` (1423)；`replacement_total` (1589)；`review` (139,158,196,215)；`row_ids` (1529)；`rule` (1105,1309,1315,1364,1396)；`scope_blocker` (69,98,126,175,184,235,284,323,328,360,406,450,497,520,900)；`scope_status` (68,97,125,174,183,234,283,323,328,359,405,449,496,519,899)；`selected_source` (822)；`shipment_breakdown` (1125,1139,1170,1203)；`shipment_count` (127,1125,1139,1170,1203)；`shipment_id` (1076,1086,1092,1156,1170,1175,1180,1187,1233,1279,1302,1432,1541,1547,1576)；`shipment_ids` (972)；`shipped_units` (1101,1160,1191,1581)；`sku` (678,750,1474)；`source_amount` (709,716,821,873,969,1021,1103,1124,1138,1161,1192,1232,1279,1322,1329,1511,1528,1584,1585,1587,1661)；`source_at` (683,755,1701,1965)；`source_checksum` (1028)；`source_currencies` (695)；`source_currency` (707,715,820,873,968,1020,1104,1124,1138,1162,1180,1192,1231,1279,1320,1328,1469,1476,1511,1528,1584,1585,1587,1661)；`source_id` (1478)；`source_ids` (701)；`source_key` (681,753)；`source_keys` (701)；`source_reference` (681,753,1478,1699,1965)；`source_subtotal` (1476)；`status` (1685,1698,1754,1938,1965,1970)；`subtotal` (680,752)；`suffix` (1573)；`tracking_number` (1099,1159,1190,1580)；`unit_cost` (679,751,1475)；`unit_rate` (1102)；`unsupported` (71)；`variance` (1747)；`variance_currency` (1748)；`warehouse_code` (1097,1158,1189,1578)；`warehouse_cost` (1562,1586)；`warehouse_id` (1023,1095,1300,1577)；`warehouse_ids` (973)；`warehouse_name` (1098,1159,1190,1579)；`warehouse_slug` (1086,1096,1158,1189,1301,1502)

### app/Modules/Finance/Application/EstimatedProfitProjectionService.php

`age_days` (156)；`amount` (111)；`canonical_estimated_cost_breakdown` (145)；`canonical_estimated_margin` (147)；`canonical_estimated_profit` (146)；`canonical_estimated_ready` (143)；`canonical_estimated_total_cost` (144)；`confidence` (180,187,204,215,225)；`confirmed` (95)；`confirmed_cost_count` (151)；`cost_completion_percent` (153)；`cost_type` (109)；`currency` (112)；`estimated` (96)；`estimated_cost_count` (148)；`fallback_estimated_cost_count` (150)；`logistics_cost` (138)；`maturity_state` (157)；`missing_required_cost_count` (152)；`other_cost` (139)；`posted_estimated_cost_count` (149)；`product_cost` (137)；`projection_confidence` (154)；`projection_cost_lines` (155)；`provisional_zero` (97)；`reconciliation_due` (158)；`source_detail` (218,228)；`source_kind` (182,189,206,217,227)；`source_reference` (181,188,205,216,226)；`state` (110)；`unresolved_estimate_count` (159)

### app/Modules/Finance/Application/LastMileHistoricalProjectionService.php

`amount` (55,113,123,196,220,233,246,258)；`billing_document_number` (128)；`blocked` (63,118,131,206,225,238,251,268)；`carrier` (202)；`confidence` (57,115,125,198,222,235,248,260)；`currency` (56,114,124,197,221,234,247,259)；`destination_country` (203)；`note` (266)；`provider_reference` (129)；`rate_per_unit` (265)；`reason` (224,237)；`sample_count` (58,116,126,199,223,236,249,261)；`selected_source` (60)；`shipment_count` (117)；`shipped_units` (264)；`source_at` (61)；`source_detail` (59,117,127,200,224,237,250,262)；`tier` (54,112,122,195,219,232,245,257)；`warehouse_slug` (201,224,237,263)；`window_days` (204)

### app/Modules/Finance/Application/OrderAnalysisService.php

`ESTIMATED` (277,285)；`RECONCILED` (276,284)；`aggregation_missing_facts` (289)；`amount` (87,199,211)；`base_currency_aggregate_eligible` (291)；`commercial_before_refund_cents` (322,382)；`commercial_revenue_before_refund` (292)；`completeness` (275)；`completeness_status` (109,145)；`confirmed_by` (91)；`confirmed_cost_count` (298)；`contribution_profit` (306)；`cost_breakdown` (308)；`cost_lines` (196)；`cost_status` (282)；`cost_type` (99,199,209)；`costs` (53,115)；`covered_count` (455)；`created_by` (101)；`currency` (49,88,140,191,199,212)；`current_stage_margin` (296)；`current_stage_profit` (295)；`effective_at` (92,199,217)；`estimated` (419)；`estimated_cost_count` (299)；`finance_status` (280)；`financials` (52,114)；`fx_status` (290)；`known_cost` (294)；`logistics_cost` (310)；`margin` (307)；`missing` (321,381,420,456)；`missing_facts` (110,146,288)；`net_revenue` (293)；`net_revenue_cents` (323,383)；`order_id` (48,139)；`other_cost` (311)；`p82_estimated_profit_base_ready` (301)；`p82_missing_required_costs` (304)；`p82_required_cost_count` (302)；`p82_required_cost_covered_count` (303)；`posted_cost_count` (297)；`product_cost` (309)；`profit_status` (283)；`provenance` (89,192,199,213)；`provider_order_status` (194)；`ready` (320,380,418,454)；`reconciliation_status` (193)；`required_cost_count` (300)；`revenue` (190)；`revenue_status` (281)；`source_at` (93,199,216)；`source_reference` (199,215)；`state` (199,210)；`status` (90,199,214)；`summary` (188)；`total_cents` (421)；`total_cost` (305)；`values` (189)

### app/Modules/Finance/Application/OrderMaturityService.php

`age_days` (28,45)；`estimate_allowed` (31,48)；`maturity_state` (29,46)；`reconciliation_due` (30,47)

### app/Modules/Finance/Application/PaymentFeeLegacyFxRepairService.php

`after` (147)；`amount` (144)；`applied` (83)；`base_amount` (134,158)；`base_amount_changed` (145)；`base_changes` (39,82)；`base_currency` (135,159)；`before` (146)；`candidates` (38,81)；`currencies` (40,85)；`currency` (143)；`entry_id` (142)；`exchange_rate` (131,155)；`exchange_rate_date` (132,156)；`exchange_rate_source` (133,157)；`mode` (36,79)；`noop` (84)；`order_id` (71,141)；`rows` (41)；`seen` (37,80)

### app/Modules/Finance/Experience/Controllers/OrderAnalysisController.php

`Content-Type` (136)；`can_edit_workflow_status` (279)；`canonical_estimated_cost_breakdown` (286)；`canonical_estimated_margin` (288)；`canonical_estimated_profit` (287)；`canonical_estimated_ready` (284)；`canonical_estimated_total_cost` (285)；`completeness_percent` (336)；`confirmed_cost_count` (292)；`confirmed_profit_orders` (334)；`country` (272)；`currency` (25,74,90,270)；`eligible_orders` (328)；`erp_order_id` (73,267)；`estimated_cost_count` (289)；`estimated_profit_orders` (330)；`estimated_profit_percent` (331)；`explanation` (70)；`external_order_number` (268)；`fallback_estimated_cost_count` (291)；`fields` (51)；`filters` (52)；`final_profit_percent_of_revenue_ready` (337)；`financeFacts` (71)；`financeFields` (81)；`fx_pending_orders` (338)；`gridPreference` (58)；`gridPreferenceNamespace` (57)；`id` (72,266)；`incomplete_orders` (335)；`kpis` (56)；`missing_required_cost_count` (293)；`name` (256)；`order_date` (23,269)；`order_number` (24)；`orders` (49)；`p82_required_cost_percent` (333)；`p82_required_cost_ready_orders` (332)；`pagination` (50)；`paid_at` (78,282)；`posted_estimated_cost_count` (290)；`product_id` (254)；`products` (274)；`projection_confidence` (294)；`provider_order_status` (76,276)；`provider_reconciliation_status` (77,281)；`recipient_name` (273)；`revenue_provenance` (75,275)；`revenue_ready_orders` (329)；`sku` (255)；`source` (26)；`source_type` (271)；`summary` (283)；`values` (79,296)；`workflow_revision` (278)；`workflow_status_options` (280)；`workflow_status_projection` (277)

### app/Modules/Inventory/Application/ProductPackagingStandardReader.php

`measured_at` (43)；`measurement_record_id` (36)；`packaged_weight_kg` (42)；`packaging_height_cm` (41)；`packaging_length_cm` (39)；`packaging_method_key` (37)；`packaging_method_label` (38)；`packaging_width_cm` (40)；`product_id` (34)；`product_packaging_profile_id` (35)

### app/Modules/Kol/Application/ProductKolProjection.php

`cooperation_type` (57)；`created_at` (61)；`id` (54)；`kol_id` (58)；`kol_name` (59)；`lifetime_shipment_count` (36)；`lifetime_units` (35)；`quantity` (60)；`shipment_count_30d` (32)；`shipment_count_90d` (34)；`status` (56)；`title` (55)；`units_30d` (31)；`units_90d` (33)

### app/Modules/Kol/Experience/Controllers/AffiliateWpSyncController.php

`account_id` (113,130)；`active` (230,293)；`affiliate_account_id` (104)；`affiliate_id` (257,303)；`affiliate_status` (105)；`affiliates` (72)；`affiliatewp_binding` (121,145)；`affiliatewp_provision` (161,167,170,173)；`affiliatewp_sync` (325)；`amount` (205,218)；`approval_status` (302)；`batch` (98)；`batches` (87)；`canManageAffiliates` (69)；`canManageApprovals` (68)；`canManageTencentImport` (70)；`canOpenBindingActivation` (71)；`canOperate` (88)；`can_provision` (309)；`checksum` (100)；`code` (203,216)；`conflict` (231)；`connectionKey` (86)；`contact_email` (301)；`couponCandidates` (75)；`coupon_provision` (222,226,231,232,233)；`coupon_sync` (189)；`coupons` (73)；`disabled_reason` (310)；`discount_type` (204,217)；`display_name` (103,132,256,300)；`distinct_source_identities` (100)；`evidence` (102)；`expiry` (219)；`expiry_date` (206)；`file` (94)；`id` (99,103)；`identity` (102)；`in_progress` (294)；`kol` (103)；`kolOptions` (76)；`kol_id` (114,154,202,215,255,299)；`kol_status` (104)；`label` (50,62)；`last_error_code` (307)；`last_error_message` (308)；`message` (105)；`original_filename` (99)；`ownerOptions` (77)；`owner_id` (131)；`provider_status` (258,305)；`provisioningCandidates` (74)；`provisioning_status` (306)；`readback_mismatch` (232)；`rows` (101)；`source_row_number` (102)；`source_type` (99)；`status` (105)；`summary` (101)；`total_rows` (100)；`value` (50,62)；`wordpress_user_id` (304)

### app/Modules/Kol/Experience/Controllers/KolAffiliateBindingActivationController.php

`activation_batch_id` (35)；`gridPreference` (28)；`gridPreferenceNamespace` (27)；`plan_checksum` (45)；`ready_count` (46)；`workspace` (26)

### app/Modules/Kol/Experience/Controllers/KolApprovalCenterController.php

`approval` (45,53,60,68,75,83)；`reason` (89)；`workspace` (39)

### app/Modules/Kol/Experience/Controllers/KolCollaborationController.php

`address_line_1` (183)；`address_line_2` (184)；`agreed_at` (139,218,284)；`agreement_amount` (136,216,229,282,303)；`already_exists` (115)；`approval_status` (60,278,303)；`approval_updated_at` (279)；`approved_at` (281)；`approved_by_user_id` (280)；`canOperate` (61)；`carrier` (317)；`city` (182)；`collaboration` (85,107,115,151)；`collaborations` (59)；`cooperation_type` (134,214,276,303)；`country` (180)；`created` (161,195,203)；`created_at` (297)；`currency` (137,176,217,283,303)；`deliverables` (220,286)；`display_name` (268)；`erp_order_id` (311)；`external_order_number` (173,312)；`filters` (60)；`fulfillment_order` (296)；`fulfillment_required` (221,287,303)；`id` (266,268,270,273,290,309)；`internal_order_number` (310)；`kol` (268)；`kol_id` (130,172,267,303)；`manual_sync_status` (322)；`name` (273,293)；`notes` (141,222,288)；`opportunity` (270)；`opportunity_id` (131,210,269,303)；`order` (161,195,202)；`order_date` (174)；`order_id` (193,272,303)；`order_kind` (171)；`order_note` (175)；`order_status` (313)；`owner` (273)；`owner_id` (132,177,211,271,303)；`phone` (179)；`planned_publish_at` (140,219,285)；`post_url` (213,275,303)；`post_url_status` (60)；`postal_code` (185)；`product_id` (119,187,242,291)；`product_name_snapshot` (244)；`product_summary` (188)；`products` (223,289)；`province_state` (181)；`quantity` (121,189,245,294)；`recipient_name` (178)；`search` (60)；`service` (318)；`shipment` (314)；`shipment_status` (315)；`shipped_at` (320)；`sku` (120,292)；`sku_snapshot` (243)；`source_type` (170)；`stage` (145)；`status` (60,135,145,215,277,303)；`title` (133,212,270,274)；`tracking_number` (319)；`unit_price` (190)；`warehouse_name` (316)

### app/Modules/Kol/Experience/Controllers/KolCommunicationController.php

`channel` (26,34,45,65)；`communication` (27,38)；`contacted_at` (34,48,68)；`creator` (71)；`direction` (34,46,66)；`id` (63,71,72)；`kol_id` (26)；`name` (71)；`next_action` (34,49,69)；`next_follow_up_at` (34,50,70)；`opportunity` (72)；`opportunity_id` (34,44,64)；`summary` (34,47,67)；`title` (72)

### app/Modules/Kol/Experience/Controllers/KolContentController.php

`Accept` (264)；`Content-Type` (204)；`User-Agent` (264)；`allow_redirects` (265)；`attachment` (404)；`attachment_id` (145,194)；`attachment_ids` (424)；`attachments` (400)；`body` (273)；`canOperate` (54)；`collaboration` (388)；`collaboration_id` (232,387,416)；`collaborations` (74)；`content` (104,132,145,194,223,404)；`content_type` (234,273,394,418)；`contents` (52)；`cooperation_type` (77,391)；`created_at` (405,407)；`disk` (187,349)；`display_name` (73,386)；`errors` (432)；`evidence` (53,139,239)；`evidence_classification` (399,423)；`evidence_type` (188,354)；`facebook` (298,311)；`filters` (53)；`id` (72,75,384,386,389,401)；`instagram` (297,308)；`kol` (386)；`kol_id` (231,385,415)；`kols` (71)；`message` (431)；`mime_type` (188,352,403)；`name` (402)；`none` (373)；`original_name` (187,351)；`path` (187,350)；`per_page` (53)；`planned_publish_at` (79,237,397,421)；`platform` (53,233,393,417)；`post_url` (119,236,396,420)；`primary_post_url` (76,390)；`publication_status` (53,119,235,395,419)；`published_at` (119,238,398,422)；`screenshot` (375)；`search` (53)；`size_bytes` (188,353)；`status` (78)；`tiktok` (297,309)；`twitter` (299,311)；`uploaded_by` (186,348)；`url` (273,374,404)；`url_and_screenshot` (376)；`wechat` (300,313)；`weibo` (300,313)；`xiaohongshu` (299,312)；`youtube` (298,310)

### app/Modules/Kol/Experience/Controllers/KolController.php

`affiliateAccount` (328,375)；`affiliateAdminUrl` (329)；`affiliateListUrl` (330)；`affiliateReady` (331)；`affiliate_account` (510,531,540,721)；`affiliate_coupon_code` (160,475)；`affiliate_coupon_expiry` (151,477,519)；`affiliate_id` (627,722)；`affiliate_name` (156,471,630)；`affiliate_referral_url` (632)；`affiliate_url_slug` (157,472,631)；`agreed_at` (847)；`agreement_amount` (845)；`approvalManagerOptions` (96,377)；`approval_manager` (703)；`approval_manager_id` (145,402,702)；`archived_at` (747)；`attachment` (884)；`attachments` (881)；`avatar` (570)；`avatar_path` (579)；`avatar_source` (580,695,735)；`avatar_updated_at` (581,586,696,736)；`avatar_url` (585,694,734)；`canCreateOrders` (334,380)；`canManageViews` (75,99,336,379)；`canOperate` (74,333)；`carrier` (862)；`categories` (178,427,712,767)；`channel` (798,810)；`code` (643)；`collaboration_id` (873)；`collaborations` (836)；`communications` (807)；`connection_key` (626)；`contact_email` (153,409,693,749)；`contact_phone` (161,410,750)；`contact_whatsapp` (162,411,762)；`contacted_at` (801,813)；`content` (884)；`content_format` (51,182,431,714,769)；`content_type` (875)；`contents` (871)；`cooperation_type` (148,405,742,785,822,843,890)；`country_code` (51,141,398,697,738)；`coupon` (641)；`coupon_id` (642)；`created_at` (869,893)；`creator` (804,816)；`currency` (789,829,846,895)；`currentUserId` (98)；`current_opportunity` (782)；`current_user_id` (54)；`date_expires` (644)；`deliverables` (849)；`direction` (51,799,811)；`display_name` (114,139,396,692,733)；`erp_order_id` (856)；`estimated_cost` (788,828,894)；`evidence_classification` (880)；`existing_url` (125)；`exists` (123)；`expected_publish_at` (790,830)；`external_order_number` (857)；`filters` (71)；`financeOwnerOptions` (97,378)；`finance_owner` (705)；`finance_owner_id` (146,403,704)；`followers` (905)；`followers_max` (51)；`followers_min` (51)；`fulfillment_order` (853)；`fulfillment_required` (850)；`gender` (177,426,711,766)；`gridPreference` (78)；`gridPreferenceNamespace` (77)；`grid_account` (51)；`grid_city` (51)；`grid_country` (51)；`grid_email` (51)；`grid_name` (51)；`grid_owner` (51)；`handle` (901)；`has_published_content` (51,720)；`historical_account` (126)；`historical_binding` (267)；`historical_opportunities` (887)；`historical_order_count` (719,774)；`id` (691,701,703,705,732,744,776,783,793,797,804,805,808,816,817,820,827,837,840,852,854,872,882,888,896,899)；`internal_contact` (184,433,716,771)；`internal_order_number` (855)；`isAllScope` (76)；`is_100k_plus` (708)；`is_active` (903)；`is_mcn_managed` (186,435,718,773)；`joined_at` (149,406,709,745)；`kol` (260,327,374)；`kolCreateFailureReason` (332)；`kol_id` (259,266)；`kol_profile_url` (150,407,476,490,518,541,746)；`kols` (70)；`label` (66,89,368,668)；`language` (142,399,739)；`last_error_code` (640,647)；`last_successful_sync_at` (639)；`latest_followers` (707)；`latest_metric` (904)；`legal_name` (140,397,737)；`level` (51,176,425,710,765)；`manual_sync_status` (867)；`mcn` (51)；`mcn_agency` (185,434,717,772)；`measured_at` (907)；`message` (124,270,506,529,536,561)；`name` (701,703,705,744,793,804,816,827,840,852,883,896)；`next_action` (792,802,814,832)；`next_follow_up_at` (791,803,815,831)；`next_url` (268)；`note` (780)；`notes` (152,408,748,834,851)；`onboardingSmartDraft` (101)；`onboardingToken` (100,335)；`onboarding_pending` (269)；`onboarding_token` (259,260)；`opportunities` (819)；`opportunity` (805,817)；`opportunity_id` (809,838)；`order_count` (777)；`order_id` (826)；`order_status` (858)；`origin` (636)；`other_contact` (163,412,763)；`owner` (701,744,793,827,840,896)；`ownerOptions` (73,95,376)；`owner_id` (51,144,401,743,825,839)；`password` (473,549)；`password.min` (479,552)；`password.regex` (480,553)；`password_confirmation` (474,550)；`payout_account` (167,416,753)；`payout_method` (166,415,752)；`per_page` (51)；`planned_publish_at` (848,878)；`platform` (51,874,900)；`post_url` (842,877)；`preferred_contact_method` (164,413,764)；`primary_platform` (706)；`product_id` (852)；`product_quantity` (183,432,715,770)；`products` (180,429,713,768,852)；`profile_url` (902)；`provider_status` (634,645)；`provisioning_status` (635,646)；`publication_evidence` (51)；`publication_status` (876)；`published_at` (879)；`quantity` (852)；`raw_followers_value` (906)；`recent_communications` (796)；`reconciliation_status` (638)；`recorded_at` (778)；`relationship_stage` (51,147,404,700,741)；`reuse_existing_account` (155)；`sales_performance_entries` (194,444)；`sales_performance_history` (775)；`savedViews` (72)；`search` (51)；`service` (863)；`shipment` (859)；`shipment_status` (860)；`shipped_at` (865)；`shipping_address_line_1` (174,423,760)；`shipping_address_line_2` (175,424,761)；`shipping_city` (172,421,698,758)；`shipping_country` (169,418,755)；`shipping_customs_id` (170,419,756)；`shipping_postal_code` (173,422,759)；`shipping_province_state` (171,420,757)；`shipping_recipient_name` (168,417,754)；`sku` (852)；`social_accounts` (187,436,898)；`sort` (51)；`source` (779)；`stage` (787,824,891)；`status` (51,143,400,699,740,794,833,844,892)；`success` (265,509,530,539)；`summary` (800,812)；`sync_status` (637,648)；`target_products` (786,823)；`tax_id` (165,414,751)；`title` (784,805,817,821,841,889)；`tracking_number` (864)；`url` (884)；`value` (66,89,368,668)；`view` (51)；`warehouse_name` (861)；`wordpress_password` (158)；`wordpress_password.min` (200)；`wordpress_password.regex` (201)；`wordpress_password_confirmation` (159)；`wordpress_user_email` (633)；`wordpress_user_id` (628,723)；`wordpress_user_login` (629,724)；`wordpress_username` (113,154,470)

### app/Modules/Kol/Experience/Controllers/KolImportActivationController.php

`gridPreference` (28)；`gridPreferenceNamespace` (27)；`plan_checksum` (45)；`preview_batch_id` (35)；`ready_count` (46)；`workspace` (26)

### app/Modules/Kol/Experience/Controllers/KolImportPreviewController.php

`batch` (29)；`batches` (18)；`canManageOwnerMapping` (19)；`canOpenImportActivation` (20)；`reconciliation_batch_id` (26)

### app/Modules/Kol/Experience/Controllers/KolOnboardingDraftController.php

`onboarding_token` (47)；`order` (34)；`order.currency` (37)；`order.items` (38)；`order.order_date` (35)；`order.order_note` (36)；`smart` (14)；`smart.address_line_1` (26)；`smart.address_line_2` (27)；`smart.city` (25)；`smart.country` (23)；`smart.coupon_code` (32)；`smart.email` (29)；`smart.phone` (30)；`smart.postal_code` (28)；`smart.product_hint` (33)；`smart.province_state` (24)；`smart.recipient_customs_id` (31)；`smart.recipient_name` (22)；`smart.social_accounts` (16)；`smart.username_hint` (15)

### app/Modules/Kol/Experience/Controllers/KolOpportunityController.php

`cooperation_type` (50,83)；`currency` (56,89)；`estimated_cost` (55,88)；`expected_publish_at` (57,90)；`id` (81,87)；`kol_id` (100)；`name` (87)；`next_action` (59,92)；`next_follow_up_at` (58,91)；`notes` (61,94)；`opportunity` (29,43)；`owner` (87)；`owner_id` (54,86,100)；`stage` (53,85,100)；`status` (60,93,100)；`target_products` (51,84)；`title` (49,82)

### app/Modules/Kol/Experience/Controllers/KolOverviewController.php

`canAccessPayouts` (44)；`canManageApprovals` (43)；`canManageViews` (42)；`canOperate` (41)；`country_code` (22)；`date_from` (22)；`date_to` (22)；`filters` (39)；`label` (33)；`level` (22)；`operations` (38)；`overview` (37)；`ownerOptions` (40)；`owner_id` (22)；`period` (22)；`platform` (22)；`relationship_stage` (22)；`value` (33)

### app/Modules/Kol/Experience/Controllers/KolOwnerMappingController.php

`cluster_key` (50)；`mapped_user_id` (30,51)；`preview_batch_id` (28,42,49,65)；`reason` (52)；`source_owner_value` (29)；`workspace` (21,32,43,54,66)

### app/Modules/Kol/Experience/Controllers/KolSmartInputController.php

`fixture_id` (17)；`raw` (18)；`text` (18)

### app/Modules/Kol/Experience/Controllers/TencentKolImportController.php

`affiliate_account_id` (62)；`batch` (53)；`batches` (24)；`checksum` (55)；`display_name` (61)；`distinct_source_identities` (56)；`email` (42)；`email_column` (33)；`file` (31)；`handle` (45)；`handle_column` (36)；`id` (54,61)；`identity` (60)；`kol` (61)；`message` (64)；`original_filename` (54)；`owner` (46)；`owner_column` (37)；`owner_confirmed` (38)；`platform` (44)；`platform_column` (35)；`profile_url` (43)；`profile_url_column` (34)；`rows` (58)；`sheet_name` (32)；`source_owner` (63)；`source_row_number` (59)；`status` (64)；`summary` (57)；`total_rows` (55)

### app/Modules/Logistics/Application/AllocationRatePreviewService.php

`CA` (114)；`US` (113)；`amount_cny` (140,149,169,226)；`approved_reference` (215)；`as_of` (22,45,162)；`basis` (109)；`carrier` (140,148,162,226)；`components` (171)；`country` (22,45,162)；`dimension_source` (97)；`dimensions_cm` (98,108,163)；`draft_reference` (216)；`eligibility` (163)；`eligible_for_ranking` (22,45)；`estimate_only` (22,45)；`extra_item_usd` (140,149,172,226)；`factory_default_reference` (185)；`fx` (171)；`handling_policy` (162)；`item_count` (109,163)；`measurement` (22,45)；`measurement_record_id` (99)；`native_totals` (140,149,170,226)；`packages` (163)；`postal_code` (162)；`product_id` (96)；`quantity` (96)；`reason` (24,30,47,50,105,140,149,151,158,168,185,226)；`rows` (22,45,185)；`service` (140,148,162,226)；`shipping_evidence` (100)；`status` (24,30,47,50,105,140,149,168,185,226)；`version_id` (148,162)；`version_number` (148)；`version_status` (148)；`warehouse_code` (140,148,162,226)；`warehouse_rows` (185)；`weight_basis` (163)；`weight_kg` (97,108,163)；`weight_source` (96)；`zone` (171)

### app/Modules/Logistics/Application/AllocationRejectionReadModel.php

`at` (71,84)；`by` (70,83)；`count` (57)；`notice_version` (58)；`reason` (69,82)；`source` (68,81)

### app/Modules/Logistics/Application/CustomerShipmentProjection.php

`carrier` (31)；`erp_order_id` (27)；`external_order_number` (28)；`id` (26)；`order_id` (30)；`order_number` (29)；`shipped_at` (33)；`status` (34)；`tracking_number` (32)

### app/Modules/Logistics/Application/Domestic/DomesticPendingBatchExporter.php

`blocked` (44)；`ready` (44)

### app/Modules/Logistics/Application/Domestic/DomesticTodayOrdersExporter.php

`A` (91)；`B` (91)；`C` (91)；`D` (91)；`E` (91)；`F` (92)；`G` (92)；`H` (92)；`I` (92)

### app/Modules/Logistics/Application/Domestic/SpeedaOutboundExporter.php

`A` (212)；`AA` (300)；`D` (213)；`E` (214)；`G` (215)；`H` (216)；`I` (217)；`K` (218)；`Q` (219)；`Y` (300)；`Z` (300)；`blocked` (115)；`bytes` (113)；`erp_order_id` (99)；`exported_count` (114)；`order_id` (98)；`reasons` (100)

### app/Modules/Logistics/Application/HistoricalImport/HistoricalRescueOrderProjectionService.php

`address_line_1` (509)；`address_line_2` (510)；`applied_count` (171,178)；`batch` (44,111,126,131,141,144)；`city` (508)；`connection_key` (164,285)；`country` (506)；`created_by` (54)；`currency` (159)；`decision` (65,167,298,359)；`decision_reason` (66,167,291)；`erp_order_id` (155,284)；`evidence` (287)；`evidence_count` (286)；`evidence_hash` (418)；`external_order_number` (156)；`historical_evidence_id` (417)；`historical_import_batch_id` (50,273)；`items` (282)；`kol_id` (277)；`leg_count` (421)；`leg_index` (420)；`manifest` (300,361)；`materialization_mode` (279)；`materialization_reason` (280)；`order_date` (157,281)；`order_id` (167)；`order_kind` (154)；`order_note` (158)；`original_reason` (278)；`parsed_date` (458)；`phone` (505)；`postal_code` (511)；`projection_manifest` (67)；`projection_version` (52)；`provider` (163)；`province_state` (507)；`ready_count` (72,84,248)；`ready_manifest_sha256` (74,86,178,250)；`reason` (299,360)；`recipient_name` (504)；`reference` (165)；`rescue_version` (272)；`review_count` (73,85,249)；`rollover_anchor` (290)；`rows` (247)；`source_checksum` (51,83,178,274)；`source_input_time_raw` (457)；`source_order_no` (64,276,297,358,456)；`source_row_number` (63,275,296,357,455)；`source_type` (153)；`status` (54,171)；`tokens` (283)；`total_rows` (71)；`tracking_candidates` (288)；`tracking_leg_count` (289)；`tracking_number` (419)；`version` (271)

### app/Modules/Logistics/Application/HistoricalImport/HistoricalRescueShipmentAttemptProjectionService.php

`applied_count` (209,216)；`attempt_number` (64,182,240,335,358,426)；`batch` (41,98,121,136,147,164,167,170,173)；`carrier` (186,344)；`carrier_selection_source` (188,346)；`created_by` (51)；`decision` (65,205,359,427)；`decision_reason` (66,205)；`evidence_snapshot` (195)；`handled_by` (192)；`historical_evidence_hash` (330)；`historical_evidence_id` (61,200,239,329,355,423)；`leg_count` (349)；`leg_index` (348)；`logistics_note` (191)；`manifest` (361,429)；`order_id` (62,180,334,356,424)；`projection_manifest` (67,196)；`projection_version` (49)；`provenance` (197)；`raw_agent` (342)；`raw_warehouse` (341)；`ready_count` (72,84,294)；`ready_manifest_sha256` (74,86,216,296)；`reason` (360,428)；`rescue_attempt_projection_batch_id` (201)；`rescue_order_projection_batch_id` (47,198,327)；`rescue_order_projection_row_id` (60,199,328,354,422)；`rescue_version` (326)；`review_count` (73,85,295)；`rows` (293)；`service` (187,345)；`shipment_attempt_id` (205)；`shipment_id` (181)；`shipment_status` (183,343)；`shipped_at` (190,347)；`snapshotted_at` (194)；`snapshotted_by` (193)；`source_checksum` (48,83,216,331)；`source_order_no` (333)；`source_row` (237)；`source_row_number` (63,332,357,425)；`spec` (238)；`status` (51,209)；`total_rows` (71)；`tracking_number` (189,336)；`version` (325)；`warehouse_code` (338)；`warehouse_id` (184,339)；`warehouse_resolution` (337)；`warehouse_selection_source` (185,340)

### app/Modules/Logistics/Application/HistoricalImport/HistoricalShipmentAttemptProjectionService.php

`applied_count` (105,106)；`attempt_number` (94,130)；`batch` (36,78,84,86)；`carrier` (96,128)；`carrier_selection_source` (97,129)；`created_by` (42)；`decision` (59,132,133,134,135,136,137,138,139)；`decision_reason` (60)；`evidence_hash` (124)；`evidence_id` (124)；`evidence_snapshot` (100)；`handled_by` (99)；`historical_evidence_hash` (122)；`historical_evidence_id` (57,100,121)；`logistics_note` (98)；`manifest` (132,133,134,135,136,137,138,139)；`materialization_batch_id` (41,100)；`materialization_row_id` (56,100)；`order_id` (94,121)；`projection_manifest` (61,100)；`provenance` (100)；`raw_agent` (127)；`raw_carrier` (127)；`raw_warehouse` (126)；`ready` (46)；`ready_count` (64)；`reason` (132,133,134,135,136,137,138,139)；`review` (46)；`review_count` (64)；`service` (97,128)；`shipment_attempt_id` (102)；`shipment_id` (94)；`shipment_status` (95,128)；`shipped_at` (98,128)；`snapshotted_at` (99)；`snapshotted_by` (99)；`source_checksum` (41,65,106,122)；`source_order_no` (123)；`source_row_number` (58,123)；`status` (42,105,128)；`total_rows` (64)；`tracking_number` (97,125)；`version` (130)；`warehouse_code` (126)；`warehouse_id` (95,126)；`warehouse_raw` (126)；`warehouse_resolution` (125)；`warehouse_selection_source` (96,129)

### app/Modules/Logistics/Application/LogisticsTrackingImmediateDispatch.php

`exception_type` (59)；`order_id` (58)；`status` (19,24,32,39,48,54,62)

### app/Modules/Logistics/Application/LogisticsTrackingListStatus.php

`checked_at` (186)；`has_tracking` (186)；`order_status` (185)；`outbox_tracking_number` (83)；`read_error` (195,196)；`reason` (71,101,207,235,246,286,289,292,296,303,306,309,314,318,322,325,330,336)；`remote_order_status` (237,248)；`remote_tracking_conflict` (72,247)；`retry_runner_exception` (75)；`status` (70,101,207,234,245,286,289,292,296,303,306,309,314,318,322,325,330,335)；`status_outbox_error` (81)；`status_outbox_status` (80)；`status_outbox_verified` (85)；`status_outbox_woo_status` (82)；`tracking_items` (185)；`tracking_verified` (78)；`verified_at` (84,238,249,292,296,303)；`verified_outbox` (79)；`verified_remote_tracking` (236)；`woocommerce_tracking_verify_failed` (74)；`woocommerce_tracking_write_failed` (73)

### app/Modules/Logistics/Application/OverseaFiles/Wms64OutboundExporter.php

`de-tianyun` (151)；`us-3sm` (150)；`us-ny` (149)

### app/Modules/Logistics/Application/ProductShipmentProjection.php

`carrier` (31)；`erp_order_id` (28)；`external_order_number` (29)；`id` (26)；`order_id` (27)；`order_number` (30)；`service` (32)；`shipped_at` (34)；`status` (35)；`tracking_number` (33)；`warehouse_name` (36)

### app/Modules/Logistics/Application/ShipOut/ShipOutProductionDispatchState.php

`PROVIDER_DUPLICATE_ORDER` (113)；`PROVIDER_EZEESHIP_SHIPPING_ERROR` (114)；`attempted` (119,140,150)；`can_retry_local_block` (182)；`detail` (170)；`failure_code` (180)；`is_oms_created` (120,140,151)；`label` (122,142,153,169)；`last_checked_at` (179)；`oms_order_no` (178)；`provider_order_id` (123,143,157)；`provider_shipped` (130,135)；`status` (121,141,152,168)；`warehouse_awaiting` (129,134)

### app/Modules/Logistics/Application/WarehouseDispatchStatus.php

`can_retry_local_block` (102)；`create_disabled` (91)；`detail` (98)；`failure_code` (101)；`label` (98)；`last_checked_at` (100)；`oms_order_no` (99)；`preflight_blocked` (92)；`status` (98)

### app/Modules/Logistics/Application/WarehouseShipmentProjection.php

`amount` (99,105)；`carrier` (88)；`completed` (34)；`count` (134)；`counts` (120)；`currency` (100,106)；`delivery_status` (101)；`destination_country` (92)；`document_number` (102,107)；`enabled` (132)；`erp_order_id` (85)；`exceptions` (33)；`filters` (130)；`from` (127)；`handling_cost` (104)；`items` (93)；`last_30d` (31)；`last_mile_cost` (98)；`last_page` (126)；`legacy` (131)；`logistics_key` (118)；`logistics_url` (119)；`mode` (115)；`name` (95)；`order_id` (84)；`order_url` (86)；`page` (123)；`pagination` (122)；`per_page` (124)；`quantity` (96)；`query` (130)；`rows` (121)；`service` (89)；`shipment_id` (83)；`shipment_status` (87)；`shipped_at` (91)；`sku` (94)；`source` (109)；`status` (130,133)；`to` (128)；`today` (32)；`total` (30,125)；`tracking_number` (90)；`warehouse_code` (117)；`warehouse_id` (116)

### app/Modules/Logistics/Application/Xlwms/ReshipmentPreview.php

`address` (92)；`address_1` (97)；`blockers` (102)；`can_create_oms` (76,104)；`channel` (88)；`city` (95)；`country` (93)；`draft_only` (88)；`erp_order_id` (83)；`existing_reissue` (101)；`existing_reshipment_count` (100)；`items` (90)；`last_error_code` (75)；`memo_contract_verified` (105)；`oms_order_no` (72)；`oms_status_code` (73)；`oms_tracking_no` (74)；`order_id` (83)；`original_oms_order_no` (84)；`original_tracking_present` (86)；`postal_code` (96)；`product` (143)；`province` (94)；`qty` (143)；`ready_for_review` (103)；`reason_default` (99)；`recipient` (91)；`request_id` (70)；`required_oms_memo` (99)；`source_scenario` (85)；`status` (71)；`stock_evidence_mode` (89)；`warehouse` (87)

### app/Modules/Logistics/Application/Xlwms/SingleOrderPreview.php

`addressOne` (172)；`addressTwo` (173)；`auto_dispatch` (187)；`blockers` (183)；`cityName` (170)；`countryRegionCode` (167)；`email` (166)；`erp_order_id` (180)；`isSubmit` (162)；`logisticsChannel` (163)；`oms_reference` (188)；`order_id` (179)；`payload` (185)；`payload_hash` (186)；`platformOrderNo` (159)；`postCode` (171)；`productList` (174)；`provinceCode` (168)；`provinceName` (169)；`quantity` (125)；`ready_for_remote_check` (184)；`receiver` (164)；`referOrderNo` (158)；`remote_bound` (182)；`salesPlatform` (156)；`sku` (125)；`subOrderType` (161)；`telephone` (165)；`thirdOrderNo` (160)；`warehouse` (181)；`whCode` (155)

### app/Modules/Logistics/Experience/Controllers/DomesticInlineTrackingController.php

`carrier` (31,38,76)；`carrier_selection_source` (40)；`logistics_note` (80)；`service` (32,39,77)；`shipped_at` (79)；`tracking_number` (50,55,64,78,101,104,108,118)；`tracking_number.regex` (51,65)；`warehouse_id` (75)

### app/Modules/Logistics/Experience/Controllers/DomesticLogisticsController.php

`Cache-Control` (315,339,377,416)；`Content-Disposition` (314,338,376,415)；`Content-Type` (313,337,375,414)；`X-BYL-Blocked-Details` (318,380,419)；`X-BYL-Blocked-Orders` (317,379,418)；`X-BYL-Exported-Lines` (341)；`X-BYL-Exported-Orders` (316,340,378,417)；`action` (206)；`all` (552)；`amount` (652)；`amount_currency` (653)；`amount_source` (654)；`applied_count` (486)；`apply_count` (188,457)；`approved` (584)；`blocked_count` (190,458,488)；`canArchive` (177)；`canEditWarehouseRoute` (181)；`canEditWorkflowStatus` (179)；`canLogisticsView` (173)；`canOperate` (172)；`canProcurementOperate` (174)；`canProcurementRelease` (175)；`canReview` (176)；`canTrackingSync` (178)；`can_edit_workflow_status` (670)；`carrier` (680,692)；`carrierOptions` (183)；`carrier_ready` (683)；`carrier_selection_source` (682)；`city` (678)；`conflict` (591)；`country` (676)；`destination` (611)；`erp_order_id` (664)；`exception_reason` (644,734,747)；`exception_type` (644,733,746)；`exceptions` (543)；`export_blockers` (707)；`export_ready` (193,194)；`failed_count` (227,489)；`file` (425,448)；`final_sku` (633)；`frozen` (525)；`globalGridPilotAvailable` (167)；`globalGridPilotEnabled` (168)；`gridFilters` (170)；`gridSearch` (169)；`has_liquid` (636,656)；`id` (689,697)；`items` (696,716)；`label` (193,194)；`line` (649)；`liquid_skus` (657)；`material_full_name` (637)；`message` (215,218,220,456,485)；`noop_count` (189,457,487)；`note` (194)；`number` (690)；`ok` (215,217,220)；`order_id` (215,217,220,655)；`order_ids` (204)；`order_kind` (669)；`order_url` (673)；`outsource` (528)；`paid_date` (650)；`paid_date_source` (651)；`pending` (540,589,741)；`phone` (675)；`postal_code` (679)；`procurement` (688)；`provider` (456)；`providerStatus` (192)；`purchase_quantity` (700)；`purchase_size` (702)；`purchase_url` (701)；`quantity` (635,699)；`reason` (207,271)；`received_at` (694)；`received_quantity` (704)；`received_sku` (703)；`recipient` (608)；`recipient_name` (674)；`released_at` (695)；`results` (225)；`return_ready` (193,194)；`return_view` (272)；`review` (538)；`review_status` (687)；`routing_warehouse` (667)；`rows` (166,187)；`service` (606,681)；`shipment_status` (685)；`shipped_at` (686)；`sku` (609,632,698)；`source_sku` (634)；`source_type` (658)；`state` (677)；`status` (691)；`stockout` (539,587)；`success_count` (226)；`sync_handoff_failed_count` (491)；`sync_pending_count` (490)；`today` (549)；`today-4px` (541)；`today-weship` (542)；`token` (186,467)；`tracking` (607)；`trackingImportPreview` (185)；`trackingImportProvider` (184)；`tracking_number` (684,693)；`tracking_sync_reason` (662)；`tracking_sync_status` (661)；`tracking_sync_verified_at` (663)；`view` (165)；`viewCounts` (171)；`warehouseRouteOptions` (182)；`weship` (194,781)；`workflowStatusOptions` (180)；`workflow_revision` (668)；`workflow_status_options` (671)；`workflow_status_projection` (666)

### app/Modules/Logistics/Experience/Controllers/LogisticsController.php

`action` (210,296)；`address` (940)；`address.address_line_1` (946)；`address.address_line_2` (947)；`address.city` (945)；`address.country` (943)；`address.phone` (942)；`address.postal_code` (948)；`address.province_state` (944)；`address.recipient_name` (941)；`address_line_1` (987,1099,1174)；`address_line_2` (988,1100,1175)；`allTotal` (178)；`allocationView` (180)；`allocation_decision` (1211)；`allocation_rejection` (1156)；`amount` (1149)；`amount_currency` (1150)；`amount_source` (1151)；`assignments` (371,398,467,476,515,532,541,544,550,580)；`automatic` (1131)；`automatic_allocation` (1220)；`availability` (359,1203)；`available` (726)；`canArchive` (186)；`canEditWarehouseRoute` (189)；`canEditWorkflowStatus` (187)；`canOperate` (185,626,650,672,756)；`canViewHistoricalImportTool` (192)；`can_edit_items` (1182)；`can_edit_workflow_status` (1145)；`can_submit` (453)；`candidate_count` (1273)；`carrier` (557,602,708,868,995,1016,1076,1128,1228)；`carrierOptions` (176)；`carrier_label` (1129)；`carrier_routes` (1178)；`carrier_selection_source` (1228)；`city` (986,1098,1173)；`colId` (729)；`confirmed` (214,330)；`confirmed_scope` (390)；`cost_confirmation` (338,475,514)；`cost_tokens` (215)；`country` (984,1014,1050,1169)；`country_code` (1271)；`country_display` (1170)；`currency` (1181)；`decision_note` (341,483,781,1216)；`decision_source` (345,464,505,1214)；`destination` (781)；`direction` (729)；`domestic_reject_reason` (1155)；`elapsed_ms` (501)；`enabled` (727)；`erp_order_id` (964,980,1011,1045,1157)；`exception_class` (1263)；`exception_message` (1264)；`expected_workflow_revision` (340,485)；`external_order_number` (1010,1047,1147)；`failed` (286)；`final_sku` (1194)；`fulfillmentChildren` (133)；`fulfillment_allocation` (1212)；`fulfillment_plan_preview` (1210)；`germany_warehouse_eligible` (1171)；`gift_mapping_id` (556)；`gift_options_by_warehouse` (1205)；`globalGridPilotAvailable` (193,627,651,673,757)；`globalGridPilotEnabled` (194,628,652,674,758)；`gridContact` (181)；`gridSearch` (195,629,653,675,759)；`gridSort` (630,654,676)；`id` (1042,1137,1188)；`internal_order_number` (1159)；`is_gift` (1204)；`issues` (453)；`item_count` (1180)；`items` (937,990,1023,1052,1187)；`items_revision` (1186)；`logistics_note` (789,797,805,813,821,851,872,896,1020,1080,1228)；`material_full_name` (1196)；`message` (234,239,268,271,274,276,279,306,318,320,322)；`mode` (369)；`note` (906,936)；`ok` (234,239,268,271,274,276,279,306,316,318,320,322)；`order_date` (1048,1148)；`order_id` (234,239,268,271,274,276,279,306,316,318,320,322,490,498,920,963,1009,1043,1262)；`order_ids` (208,294)；`order_item_id` (261,313,419,425,431,443,449,554)；`order_kind` (1160)；`order_kind_label` (1161)；`order_number` (978,1044)；`order_status` (1153)；`order_url` (1022,1051,1154)；`orders` (174,776)；`origin_fulfillment_id` (934)；`outcome` (500)；`owner_label` (1179)；`packaging_reference` (992)；`pageSize` (730)；`paused` (1025)；`pendingTotal` (177)；`phone` (983,1168)；`plan_key` (339,370)；`plan_keys` (212,298)；`plan_snapshot` (1217)；`postal_code` (989,1101,1176)；`previous_replacement_product_id` (1199)；`processedTotal` (179)；`product_id` (354,1023,1056,1104,1189)；`product_name` (1195)；`product_summary` (991,1023,1055,1200)；`product_url` (1023,1057,1190)；`products` (362)；`province_state` (985,1097,1172)；`quantity` (991,1023,1058,1105,1201)；`quote` (316)；`read_only_parent` (1141)；`reallocation_generation` (1142)；`reallocation_token` (1143)；`reason` (420,426,432,444,450,754,933)；`reason_code` (1269)；`reason_label` (1270)；`recipient_name` (982,1013,1049,1167)；`rejectionCount` (182)；`rejectionFilter` (184)；`rejectionNoticeVersion` (183)；`request_id` (454,468,491,499)；`requested_at` (754)；`required_sku_count` (1272)；`resolved_fulfillment_sku` (1193)；`results` (284,325)；`review_id` (754)；`review_pending` (1024)；`reviews` (754)；`routing_context` (1275)；`routing_warehouse` (1139)；`search` (728)；`selected_plan_key` (465,1215)；`service` (558,603,869,996,1017,1077,1130,1228)；`shipment` (1227)；`shipment_id` (1008)；`shipment_status` (1021)；`shipments` (624,648,670,1036)；`shipped_at` (707,870,998,1019,1079,1228)；`sku` (419,425,431,443,449,991,1023,1053,1106,1191)；`sort` (729)；`source_availability` (1198)；`source_code` (262,313,555)；`source_order_number` (979)；`source_product_id` (1197)；`source_sku` (1023,1054,1192)；`source_type` (1152)；`status` (332,345,463,505,919,962,1213,1268)；`statusBar` (625,649,671,755,776,1036)；`stock_exception_acknowledged` (484,518,907)；`submitted_at` (345,466,505,1218)；`succeeded` (285)；`suffix` (921,965)；`token` (330)；`tracking_number` (709,836,871,997,1018,1078,1228)；`trigger` (754)；`unit_price` (991,1202)；`us_fulfillment_zone` (1177)；`warehouse` (419,425,431,443,449,994,1274)；`warehouseRouteOptions` (190)；`warehouse_code` (211,297)；`warehouse_id` (600,867,905,922,935,1075,1228)；`warehouse_name` (601,923,1015,1229)；`warehouse_recommendation` (1209)；`warehouse_selection_source` (1228)；`warehouses` (175)；`workflowStatusOptions` (188)；`workflow_revision` (1140)；`workflow_status_options` (1146)；`workflow_status_projection` (1138)

### app/Modules/Logistics/Experience/Controllers/LogisticsRateCenterController.php

`actual` (48)；`as_of` (108)；`canImport` (69)；`carrier` (107)；`conditional_max` (48)；`confirm_contract` (91)；`confirm_restrictions` (91)；`confirm_rules` (91)；`country` (107)；`effective_from` (83)；`evidence` (90)；`file` (75,82)；`handling_policy` (108)；`max` (48)；`mode` (108)；`packages` (108)；`page` (20)；`per_page` (20)；`postal_code` (107)；`previous_version_id` (83)；`rows` (68)；`search` (20,68)；`selectedVersion` (68)；`service` (107)；`sha256` (82,90)；`version_id` (20,107)；`versions` (68)；`view` (20,68)；`warehouse_code` (107)

### app/Modules/Logistics/Experience/Controllers/LogisticsTrackingPushController.php

`manual_override` (28)；`order_ids` (26)

### app/Modules/Logistics/Experience/Controllers/OverseaBulkShipmentController.php

`auto_retry` (144)；`blocked_count` (53)；`confirmation` (70)；`eligible` (207)；`eligible_count` (52)；`expires_in_seconds` (50)；`failed_count` (142)；`fingerprint` (209)；`fingerprints` (46)；`ids` (45)；`message` (91,102,120,134,208)；`ok` (90,101,119,132)；`order_id` (100,118,131,203)；`order_ids` (30)；`order_no` (100,118,131,204)；`results` (54,143)；`status` (90,101,119,133)；`success_count` (141)；`token` (50,69)；`total` (51,140)；`tracking_number` (206)；`warehouse` (101,119,132,205)；`warning` (59)；`woo_completed` (144)

### app/Modules/Logistics/Experience/Controllers/OverseaManualShipmentController.php

`tracking_number` (16)

### app/Modules/Logistics/Experience/Controllers/OverseaNonOmsManualShipmentController.php

`tracking_number` (16)

### app/Modules/Logistics/Experience/Controllers/OverseaWarehouseController.php

`Cache-Control` (367,422)；`Content-Disposition` (366,421)；`Content-Type` (365,420)；`X-BYL-Blocked-Details` (426)；`X-BYL-Blocked-Orders` (425)；`X-BYL-Exported-Orders` (424)；`X-Content-Type-Options` (368,423)；`action` (549)；`approve` (558)；`attempt_ref` (745)；`auto_shipped` (532)；`caBatchPaused` (260)；`caBatchUi` (259)；`caLatestBatch` (261)；`canArchive` (332)；`canEditWarehouseRoute` (215)；`canOperate` (333)；`canResolveException` (330)；`canReview` (331)；`canTrackingSync` (335)；`can_edit_workflow_status` (209)；`carrier` (117,138,203,467,529,647,703)；`carrierOptions` (336)；`carrier_selection_source` (705)；`code` (645)；`colId` (202)；`contact` (203)；`country` (699)；`deTianyunBatchLiveEnabled` (237)；`deTianyunBatchSimulation` (235)；`deTianyunBatchUi` (230)；`deTianyunLatestBatch` (244)；`direction` (202)；`dispatched` (79)；`erp_order_id` (694)；`failed_count` (576)；`failure_code` (740,745)；`file` (434)；`final_sku` (750)；`globalGridEnabled` (200)；`gridFilters` (203)；`gridSearch` (201)；`gridSort` (202)；`id` (317,644)；`items` (748)；`key` (643)；`label` (318,646)；`line` (124,692)；`material_full_name` (753)；`message` (535,563,565,567,569)；`note` (466,531,598,616,708)；`nyBatchPaused` (226)；`nyBatchUi` (224)；`nyLatestBatch` (227)；`ok` (563,565,567,569)；`oms_order_no` (736,744)；`oms_status_checked_at` (738)；`oms_status_code` (737)；`oms_status_failure_code` (741)；`oms_tracking_no` (739)；`order_date` (698)；`order_id` (526,563,565,567,569,693)；`order_ids` (547)；`order_kind` (721)；`order_url` (696)；`pending_dispatch` (78)；`progress` (707)；`quantity` (752)；`reason` (550)；`recipient_name` (697)；`reject` (561)；`restock` (560)；`results` (574)；`retry_released` (717)；`review_status` (711)；`reviewed_at` (710)；`reviewer_name` (709)；`routing_warehouse` (719)；`rows` (204)；`service` (468,530,704)；`shipment_status` (527,716)；`shipoutProductionBatchDryRun` (272)；`shipoutProductionBatchPaused` (269)；`shipoutProductionBatchUi` (263)；`shipoutProductionDispatchEnabled` (293)；`shipoutProductionLatestBatch` (273)；`shipoutProductionMinOrderId` (288)；`shipoutProductionOperatorAllowed` (290)；`shipoutProductionReadEnabled` (284)；`shipoutProductionUi` (282)；`shipoutSandboxAuthorizedOrderNo` (323)；`shipoutSandboxDispatchEnabled` (305)；`shipoutSandboxOwnLabelEnabled` (308)；`shipoutSandboxReadEnabled` (302)；`shipoutSandboxSpecifiedChannel` (312)；`shipoutSandboxTrackingApplyEnabled` (320)；`shipout_production` (725)；`shipped_at` (124,733)；`sku` (749)；`source_sku` (751)；`source_type` (727)；`state` (735,744)；`stockout` (559)；`success_count` (575)；`token` (446)；`tracking` (118,124,138,203)；`trackingImportPreview` (337)；`tracking_moved` (534)；`tracking_number` (469,528,706)；`tracking_sync_reason` (731)；`tracking_sync_status` (730)；`tracking_sync_verified_at` (732)；`url` (648)；`view` (199)；`viewCounts` (329)；`warehouse` (197)；`warehouseKey` (196)；`warehouseOptions` (198)；`warehouseRouteOptions` (216)；`warehouse_code` (701)；`warehouse_dispatch` (207,722)；`warehouse_id` (465,700)；`warehouse_name` (702)；`web_draft` (743)；`website_sync` (533)；`workflowStatusOptions` (214)；`workflow_revision` (720)；`workflow_status_options` (211)；`workflow_status_projection` (718)；`xlwms` (734)；`xlwmsAuthorizedOrderId` (217)；`xlwmsBatchEnabled` (326)；`xlwmsOmsWebEnabled` (218)

### app/Modules/Logistics/Experience/Controllers/ShipOutMorePlusManualFulfillmentController.php

`SHIPOUT_R9_CONFIRMED_DUPLICATE_BLOCKED` (30)；`SHIPOUT_R9_MANUAL_PROOF_REQUIRED` (32)；`SHIPOUT_R9_TRACKING_ALREADY_USED` (31)；`confirmation` (20)；`outbound_reference` (19)；`tracking_number` (18)

### app/Modules/Logistics/Experience/Controllers/TingonFulfillmentController.php

`canEditWarehouseRoute` (87)；`canEditWorkflowStatus` (89)；`canOperate` (86)；`can_edit` (179,209)；`can_edit_warehouse_route` (186,216)；`can_edit_workflow_status` (184,214)；`carrier` (99,115,174,204)；`carrierOptions` (91)；`country` (171,201)；`id` (165,195)；`logistics_note` (102,118,177,207)；`order_id` (166,196)；`order_kind` (183,213)；`order_number` (167,197)；`order_url` (169,199)；`orders` (83)；`recipient_name` (170,200)；`routing_warehouse` (180,210)；`search` (85)；`service` (100,116,175,205)；`shipment_status` (178,208)；`shipped_at` (123)；`sku` (172,202)；`tracking_number` (101,117,134,176,206)；`view` (84)；`warehouse` (173,203)；`warehouseRouteOptions` (88)；`warehouse_id` (122)；`workflowStatusOptions` (90)；`workflow_revision` (182,212)；`workflow_status_options` (185,215)；`workflow_status_projection` (181,211)

### app/Modules/Logistics/Experience/Controllers/XlwmsSingleOrderController.php

`already_attempted` (25)；`blockers` (20)；`confirmation` (33)；`erp_order_id` (19)；`items` (24)；`oms_warehouse` (23)；`order_id` (18)；`payload_hash` (22,32)；`ready` (21)

### app/Modules/Orders/Application/CustomerOrderProjection.php

`average_order_value` (31)；`currency` (29,49)；`erp_order_id` (43)；`external_order_number` (44)；`id` (42)；`number` (45)；`order_count` (32)；`order_date` (46)；`recent_orders` (55)；`revenue` (30,48)；`revenue_by_currency` (54)；`status` (47)；`summary` (53)

### app/Modules/Orders/Application/DomesticReviewAmountResolver.php

`amount` (20,25,29,34,38)；`currency` (20,25,29,34,39)；`source` (20,25,29,34,40)

### app/Modules/Orders/Application/OrderBusinessDateResolver.php

`date` (42,48)；`source` (42,48)

### app/Modules/Orders/Application/OrderContactProjection.php

`contact_user_id` (77,146)；`contact_user_name` (77,146)

### app/Modules/Orders/Application/OrderManualFieldProtection.php

`actor_id` (86)；`created_at` (86)；`field_key` (85)；`order_id` (85)；`product_id` (103)；`product_summary` (107)；`quantity` (105)；`sku` (104)；`unit_price` (106)；`updated_at` (86)

### app/Modules/Orders/Application/OrderPackagingReferenceProjection.php

`captured_at` (39)；`measured_at` (38)；`measurement_record_id` (31)；`packaged_weight_kg` (37)；`packaging_height_cm` (36)；`packaging_length_cm` (34)；`packaging_method_key` (32)；`packaging_method_label` (33)；`packaging_width_cm` (35)；`source` (29,48)；`source_label` (30,49)

### app/Modules/Orders/Application/OrderProgressQuery.php

`allocated` (234)；`cancelled` (202)；`completed` (260)；`exception` (171)；`out_of_stock` (216)；`partially_shipped` (240)；`pending_allocation` (203)；`pending_review` (205)；`progress_conflict` (254)；`returned_follow_up` (193)；`sending` (204)；`sent` (246)；`shipping` (258)

### app/Modules/Orders/Application/OrderProgressTransitionService.php

`archived_at` (68,74,91)；`archived_by` (69,74,91)；`fulfillmentParent` (41)；`operational_archived_at` (70,75,92)；`operational_archived_by` (71,75,92)；`target_status` (93)；`workflow_revision` (93)

### app/Modules/Orders/Application/OrderWarehouseRouting.php

`CA` (132)；`DE` (131)；`US-LA` (129)；`US-NY` (128)；`US-SM` (130)；`actor_id` (261)；`allocated` (97)；`archived` (105)；`carrier` (232,247)；`carrier_selection_source` (235,250)；`carrier_service_id` (234,249)；`code` (45,48,51,77,268,269)；`completed` (104)；`created_at` (263)；`decision_source` (355)；`exceptions` (161)；`freight_product_cost_follow_up` (101)；`from_code` (262)；`frozen` (145)；`handled_by` (251)；`manual_assignments` (358)；`name` (45,48,51,78)；`order_id` (261)；`out_of_stock` (98)；`pending_review` (102)；`plan_snapshot` (357)；`progress` (373)；`review` (163)；`reviewed_at` (377)；`reviewed_by` (376)；`reviewed_warehouse_id` (375)；`revision` (80,263,268,269)；`selected_plan_key` (356)；`sending` (103)；`service` (233,248)；`shipment_status` (230)；`shipped` (162)；`source` (79)；`status` (372)；`submitted_at` (360)；`submitted_by` (359)；`submitted_warehouse_id` (374)；`to_code` (262)；`warehouse_id` (229,245,268,269)；`warehouse_selection_source` (231,246)

### app/Modules/Orders/Application/OrderWorkflowStatus.php

`allocated` (38,64)；`archived` (34,73)；`arrived` (45,67)；`cancel` (50,69)；`cancelled` (55,68,105)；`claims` (57,70)；`color` (31,32,33,34,35,36,37,38,39,40,41,42,43,44,45,46,47,48,49,50,51,52,53,54,55,56,57,58,59,60,61)；`completed` (54,72)；`completed_delivered` (107)；`creating` (46,67)；`en` (31,32,33,34,35,36,37,38,39,40,41,42,43,44,45,46,47,48,49,50,51,52,53,54,55,56,57,58,59,60,61)；`exception` (59,72)；`finished` (52,69)；`freight_product_cost_follow_up` (60,71)；`missing_info` (41,74)；`mutable` (31,32,33,34,35,36,37,38,39,40,41,42,43,44,45,46,47,48,49,50,51,52,53,54,55,56,57,58,59,60,61)；`out_of_stock` (61,71)；`paid` (49,68)；`partially_shipped` (33,65)；`paying` (48,68)；`pending_allocation` (31,64)；`pending_review` (32,64)；`progress_conflict` (35,73)；`published` (47,68)；`refunded` (51,69)；`renew` (58,72)；`resent` (40,65)；`returned` (42,66)；`returned_follow_up` (56,70)；`sending` (36,65)；`sent` (39,65)；`shared` (44,67)；`shipped` (53,66,106)；`shipping` (43,67)；`zh` (31,32,33,34,35,36,37,38,39,40,41,42,43,44,45,46,47,48,49,50,51,52,53,54,55,56,57,58,59,60,61)

### app/Modules/Orders/Application/OrderWorkflowStatusDisplayCatalog.php

`code` (86)；`feature` (91)；`mutable` (90)；`name_en` (89)；`name_zh` (88)；`pages` (93)；`sequence` (87)

### app/Modules/Orders/Application/OrderWorkflowStatusPolicy.php

`can_edit` (120)；`code` (89,102,114)；`color` (103,115)；`disabled_reason` (90,104,116)；`en` (102,114)；`exception` (94)；`fulfillmentParent` (25)；`mutable` (90,103,115)；`options` (121)；`out_of_stock` (96)；`zh` (102,114)

### app/Modules/Orders/Application/OrderWorkflowStatusProjection.php

`auxiliary` (35)；`code` (25)；`color` (29)；`en` (27)；`mutable` (32)；`sequence` (26)；`source` (30)；`zh` (28)

### app/Modules/Orders/Application/OrderWorkflowStatusService.php

`actor_id` (40,79)；`from_status` (41,79)；`order_id` (39,79)；`revision` (43,79)；`to_status` (42,79)；`workflow_revision` (37,51,78,80)；`workflow_status` (37,50,51,78,80)

### app/Modules/Orders/Application/ProductOrderProjection.php

`currency` (37,54)；`erp_order_id` (47)；`external_order_number` (48)；`id` (46)；`lifetime_order_count` (64)；`lifetime_units` (63)；`number` (49)；`order_count_30d` (60)；`order_count_90d` (62)；`order_date` (50)；`quantity` (52)；`recent_orders` (67)；`revenue` (37,53)；`revenue_by_currency` (66)；`status` (51)；`summary` (58)；`units_30d` (59)；`units_90d` (61)

### app/Modules/Orders/Experience/Controllers/KolLogisticsController.php

`carrier` (78)；`erp_order_id` (71)；`external_order_number` (73)；`filters` (86)；`id` (70)；`isManager` (87)；`order_date` (74)；`orders` (85)；`owner` (75)；`search` (26,86)；`shipment_status` (76)；`shipped_at` (80)；`status` (27,86)；`tracking_number` (79)；`warehouse` (77)

### app/Modules/Orders/Experience/Controllers/KolOrderLinkPreviewController.php

`ambiguous_collaborations` (40)；`auto_match_enabled` (34)；`erp_order_id` (43)；`existing_collaboration_only` (38)；`explicitly_linked` (37)；`id` (43)；`mode` (33)；`next_action` (46)；`preview` (51)；`requires_manual_evidence` (35)；`status` (44)；`total_kol_orders` (36)；`unlinked` (39)；`unlinked_sample` (41)

### app/Modules/Orders/Experience/Controllers/OrderAddressController.php

`recipient_customs_id` (57)

### app/Modules/Orders/Experience/Controllers/OrderCollaborationPartnerController.php

`can_manage` (28)；`code` (43,47,52,69,73,76)；`id` (52,76)；`identity_prefix` (38,47,52,62,69,73,76,81,92)；`is_active` (43,47,52,61,69,73,76)；`name` (37,47,52,60,69,73,76)；`partner` (52,76)；`partners` (26)

### app/Modules/Orders/Experience/Controllers/OrderContactController.php

`contact_user_id` (24,31,37,40,41)

### app/Modules/Orders/Experience/Controllers/OrderController.php

`Content-Type` (933)；`account` (199)；`action` (520)；`active` (771)；`actor_id` (521)；`actor_name` (522)；`address` (228,1054)；`address_confirmed` (336,339)；`address_line_1` (215,621,1054,1260,1295)；`address_line_2` (216,622,1054,1262,1296)；`affiliateAccounts` (189)；`after_sales` (1220)；`aggregate_status` (1113)；`aggregate_status_label` (1114)；`allocationUi` (457)；`amendment_reason` (1299)；`audit` (506)；`author_name` (448)；`automatic` (470)；`availability` (615)；`body` (449)；`canAppendOrderNote` (451)；`canArchiveOrder` (494)；`canConfirmOmsOrders` (160)；`canCreateProcurement` (500)；`canCreateReplacement` (499)；`canEditContact` (441)；`canEditOrder` (486)；`canEditWarehouseRoute` (175,445)；`canEditWorkflowStatus` (174,491)；`canExport` (172)；`canExportOmsOrders` (159)；`canForceTrackingSync` (502)；`canImportOmsOrders` (162)；`canManageAuxiliary` (492)；`canManageProductPackaging` (501)；`canManageTrash` (178,498)；`canMarkDomesticStockout` (478)；`canMarkOperational` (476)；`canOnboardKol` (321)；`canOperateLogistics` (503)；`canPreviewKolLinks` (177)；`canReopenFulfillment` (504)；`canResolveException` (173)；`canSyncChildAddresses` (488)；`canTrashOrder` (493)；`canViewPackagingEvidence` (505)；`canViewProfit` (474)；`can_edit_workflow_status` (1041)；`can_operate` (704)；`can_partial_reallocate` (706)；`can_reallocate` (705,1132)；`can_use_recommendation` (713)；`cancelled` (1245,1328)；`carrier` (467,1068,1144,1154)；`carrierLabels` (148)；`carrierOptions` (473)；`carrier_selection_source` (1068)；`carrier_service_id` (469)；`city` (214,620,1054,1260,1295)；`code` (165,1020)；`collaborationPartners` (171)；`collaboration_partner` (1020)；`completed` (1065,1244,1328)；`completed_delivered` (1328)；`contactOptions` (315,442)；`contact_user_id` (228,347,353,356)；`country` (212,1054,1259,1294)；`created_at` (449,523)；`currency` (1049,1257,1292)；`customerGlobalGridEnabled` (158)；`customer_email` (1053)；`damaged` (1219)；`defaultCustomerContactId` (316)；`defaultOrderKind` (310)；`direction` (154)；`directlyArchived` (495)；`display_name` (596)；`domestic_reject_reason` (1047)；`domestic_rejected_at` (1048)；`email` (210,1258)；`erp_order_id` (1014,1025,1123)；`exception` (1243)；`expected_revision` (1298)；`expected_workflow_revision` (771,834,863)；`external_order_number` (1015,1254)；`failed` (1065)；`filters` (150)；`final_sku` (1059,1139)；`fulfilled_count` (1118)；`fulfillment` (1071)；`fulfillment_parent` (1023)；`full_allocation_url` (714)；`generatedExternalOrderNumber` (312)；`grid_contact` (151)；`handled_by` (1068)；`has_exception` (1119)；`id` (448,519,596,1012,1020,1024,1050,1056,1073,1137)；`internal_order_number` (1013)；`inventoryAvailability` (456)；`isDomesticFactory` (477)；`is_split` (1112)；`items` (753,1055,1136,1263,1274,1300)；`kolOptions` (313)；`kolProfile` (475)；`kol_id` (225,228,348)；`label` (170,198)；`latest_order_note` (1046)；`line_revenue` (1056)；`logistics_note` (1068,1144,1158)；`logistics_started` (707)；`lost` (1218)；`maintenance` (1221)；`manual_sync` (1074)；`min_range` (905)；`missing_item` (1222)；`mutable` (166)；`name` (1020,1050)；`next_url` (539,568)；`omsGridAvailable` (156)；`omsGridEnabled` (157)；`oms_grid` (154)；`onboardingToken` (319)；`operational_markers` (1072)；`operationallyArchived` (496)；`operationally_archived` (1034)；`options` (905)；`order` (443,854,866)；`orderKind` (146)；`orderKindLabel` (311)；`orderNavigation` (454)；`orderNotes` (447)；`orderScope` (147)；`order_date` (1035,1255,1289)；`order_id` (1122)；`order_kind` (1021,1026,1287)；`order_kind_label` (1022)；`order_note` (736,1044,1256,1291)；`order_status` (89,152,873,1036)；`order_status_label` (1037)；`orders` (149)；`origin_erp_order_id` (1131)；`origin_fulfillment_id` (1130)；`original_logistics_started` (1120)；`original_segment_count` (1116)；`other` (1223)；`owner` (1050)；`owner_label` (1051)；`packagingReferences` (458)；`partner_id` (153)；`pending_shipment` (1328)；`per_page` (154)；`phone` (209,1054,1258,1293)；`postal_code` (217,623,1054,1262,1296)；`previous_url` (539,567)；`processing` (1065)；`procurement_number` (1073)；`procurement_order` (1073)；`product_id` (626,1056)；`product_summary` (1056,1140)；`province_state` (213,619,1054,1259,1294)；`q` (235)；`quantity` (627,1056,1141)；`reason` (524,835,1009,1128)；`reason_label` (1129)；`recipient_customs_id` (211,382,1054,1261)；`recipient_name` (208,1054,1258,1293)；`recommended_plan_key` (712)；`recommended_warehouse_ids` (710)；`replacement_count` (1117)；`requires_full_flow` (708)；`resumeOrderDraft` (320)；`retry_wait` (1065)；`review_approved` (1171,1178,1186,1193)；`review_required` (1171,1177,1185,1193)；`review_role` (1171,1180,1189,1193)；`role` (1126)；`role_label` (1127)；`routing_warehouse` (1043)；`savedViews` (169)；`search` (89,152,873)；`segment_count` (1115)；`segments` (1121)；`selectable_warehouse_ids` (709)；`selectedKolAddress` (318)；`selectedKolContactId` (317)；`selectedKolId` (314)；`selected_warehouse_ids` (711)；`service` (468,1068,1144,1155)；`shipment` (1067,1143)；`shipment_status` (1068,1144,1152)；`shipped` (1242,1328)；`shipped_at` (1068,1144,1157)；`sku` (628,1057,1138)；`socialAccounts` (188)；`sort` (154)；`sourceTypes` (170)；`source_label` (1019)；`source_order_status` (1016)；`source_order_status_modified_at` (1017)；`source_sku` (1058)；`source_type` (89,152,873,1018,1288)；`status` (703,1009,1075)；`status_label` (1146,1159)；`suffix` (1125)；`sync_note` (1078)；`synced_at` (1076)；`synced_by` (1077)；`target_url` (855,867)；`tracking_number` (1068,1144,1156)；`tracking_sync_label` (1064)；`tracking_sync_reason` (1062)；`tracking_sync_status` (1061)；`tracking_sync_verified_at` (1063)；`unit_price` (1056)；`url` (597,1027)；`value` (170,197)；`view` (89,152,873)；`warehouseRouteOptions` (176,444)；`warehouseRouting` (460)；`warehouse_id` (1068,1144,1153)；`warehouse_name` (1069,1150,1160)；`warehouse_route_code` (89,152,873)；`warehouse_selection_source` (1068)；`warehouses` (459,615)；`wooAdminEditUrl` (455)；`workflowStatusOptions` (164,485)；`workflow_revision` (1039)；`workflow_status` (89,152,830,854,866,873,1038)；`workflow_status_options` (1042)；`workflow_status_projection` (1040)

### app/Modules/Orders/Experience/Controllers/OrderMasterController.php

`archive_state` (162)；`canConfirmOmsOrders` (185)；`canImportOmsOrders` (182)；`canResolveException` (181)；`canSeeTrash` (180)；`can_edit_workflow_status` (160)；`collaboration_partner` (156)；`counts` (178)；`date` (128,172,238)；`detail_url` (175)；`direction` (39,58)；`email` (165)；`external_number` (153,230)；`filters` (179)；`fulfillmentParent` (135)；`grid_contact` (42)；`grid_date` (48)；`grid_external_number` (43)；`grid_order_number` (41)；`grid_recipient` (44)；`grid_sku` (45)；`grid_source` (49)；`grid_status` (47)；`grid_warehouse` (46)；`id` (151)；`kind` (36,55,154)；`material_full_name` (167)；`number` (152)；`order_number` (129,229)；`orders` (143)；`owner` (173)；`per_page` (40,59)；`recipient` (164,231)；`search` (34,53)；`sku` (232)；`skus` (166)；`sort` (38,57)；`source` (37,56,130,155,239)；`status` (131,157,237)；`view` (35,54)；`warehouse` (163,234)；`workflow_revision` (159)；`workflow_status_options` (161)；`workflow_status_projection` (158)

### app/Modules/Orders/Experience/Controllers/OrderNoteController.php

`action_url` (77)；`actor_name` (80)；`author_name` (48)；`author_user_id` (47)；`body` (34,37,49,57)；`category` (74)；`entity_id` (79)；`entity_type` (78)；`message` (76)；`note_entry_id` (57)；`order_id` (85)；`recipient_id` (85)；`title` (75)

### app/Modules/Orders/Experience/Controllers/OrderOmsTransferController.php

`Cache-Control` (45,157,178)；`Content-Disposition` (44,177)；`Content-Type` (43,156,176)；`commit` (31)；`confirm` (78)；`errors` (65,86)；`export` (165,169)；`file` (55,75)；`import_type` (56,77)；`message` (65,86)；`order_status` (114)；`partner_id` (57,79)；`preview` (30)；`search` (114)；`source_type` (114)；`token` (76)；`view` (114)；`workflow_status` (114)

### app/Modules/Orders/Experience/Controllers/OrderOperationalArchiveController.php

`archived_at` (111)；`archived_by` (91)；`canChangeStatus` (97)；`canRestore` (96)；`can_change_status` (88)；`direct_archive` (92)；`erp_order_id` (82)；`failed_count` (157)；`filters` (98)；`fulfillment_parent_id` (93)；`id` (81)；`message` (145,148,150)；`ok` (145,147,150)；`operational_archived_at` (90,111,113,119,171,172,176)；`operational_archived_by` (111,114,119,171,172,176)；`order_id` (145,147,150)；`order_ids` (135)；`order_kind` (84)；`order_status` (85)；`orders` (80)；`owner` (94)；`per_page` (32,98)；`results` (155)；`search` (31,98)；`success_count` (156)；`workflow_revision` (86)；`workflow_status_options` (89)；`workflow_status_projection` (87)

### app/Modules/Orders/Experience/Controllers/OrderSavedViewController.php

`filters_json` (20,57)；`filters_json.grid_carrier` (79)；`filters_json.grid_city` (77)；`filters_json.grid_contact` (76)；`filters_json.grid_country` (71)；`filters_json.grid_date` (69)；`filters_json.grid_email` (81)；`filters_json.grid_external_number` (80)；`filters_json.grid_order_number` (64)；`filters_json.grid_owner` (75)；`filters_json.grid_postal_code` (78)；`filters_json.grid_product_names` (67)；`filters_json.grid_quantity` (66)；`filters_json.grid_recipient` (70)；`filters_json.grid_sku` (65)；`filters_json.grid_source` (68)；`filters_json.grid_status` (73)；`filters_json.grid_tracking` (74)；`filters_json.grid_warehouse` (72)；`filters_json.order_status` (61)；`filters_json.partner_id` (60)；`filters_json.search` (58)；`filters_json.source_type` (59)；`filters_json.view` (62)；`filters_json.workflow_status` (63)；`grid_carrier` (111)；`grid_city` (109)；`grid_contact` (108)；`grid_country` (103)；`grid_date` (101)；`grid_email` (113)；`grid_external_number` (112)；`grid_order_number` (96)；`grid_owner` (107)；`grid_postal_code` (110)；`grid_product_names` (99)；`grid_quantity` (98)；`grid_recipient` (102)；`grid_sku` (97)；`grid_source` (100)；`grid_status` (105)；`grid_tracking` (106)；`grid_warehouse` (104)；`is_pinned` (82)；`name` (56)；`order_status` (93)；`partner_id` (92)；`search` (90)；`sort_order` (83)；`source_type` (91)；`view` (94)；`visibility` (19)；`workflow_status` (95)

### app/Modules/Orders/Experience/Controllers/OrderTrashController.php

`actor_id` (165)；`archival_mode` (59)；`archived_at` (164)；`deleted_at` (57,164)；`deleted_by` (58)；`erp_order_id` (164)；`id` (52)；`inventory_reservations` (32)；`kind` (54)；`kol_affiliate_referrals` (35)；`kol_collaborations` (36)；`logistics_review_histories` (37)；`number` (53)；`orders` (51)；`owner` (55)；`warehouse_inventory_lot_consumptions` (33)；`warehouse_storage_cost_import_rows` (34)

### app/Modules/Orders/Experience/Controllers/OrderWarehouseRouteController.php

`expected_routing_revision` (22)；`routing_warehouse` (31)；`stock_exception_acknowledged` (23)；`target_url` (32)；`warehouse_code` (21)

### app/Modules/Orders/Experience/Controllers/OrderWorkflowStatusSettingsController.php

`code` (26,83,101)；`created_at` (88)；`defaults` (25)；`expected_version` (39)；`name_en` (29,86,102)；`name_zh` (28,85,102)；`rows` (100,104)；`sequence` (27,84,101)；`statuses` (24,40,57,64,67)；`updated_at` (89)；`updated_by` (87)；`version` (31)

### app/Modules/Procurement/Experience/Controllers/ProcurementOrderController.php

`action_url` (128)；`actor_name` (131)；`canOperate` (83,166)；`carrier` (62,176,193,200)；`category` (125)；`completed_at` (203)；`completion_reason` (202)；`created_by_name` (156)；`entity_id` (130)；`entity_type` (129)；`external_order_number` (237)；`filters` (81)；`globalGridPilotAvailable` (79)；`globalGridPilotEnabled` (80)；`gridOrders` (78)；`id` (51,236,239)；`item_count` (60)；`item_summary` (59)；`items` (104,158,179,239)；`label` (133,134)；`message` (127)；`order` (93)；`order_status` (238)；`orders` (77)；`procurementOrder` (149)；`procurement_number` (52)；`product_id` (239)；`product_summary` (239)；`purchase_quantity` (61)；`quantity` (239)；`receipt_note` (178)；`related_links` (132)；`search` (81)；`sku` (239)；`source_order_erp_id` (57)；`source_order_external_number` (58)；`source_order_id` (55)；`source_order_number` (56,155)；`status` (53,81,175,192,199)；`statusOptions` (82,163)；`status_label` (54,154)；`status_updated_at` (205)；`title` (126)；`tracking_number` (63,177,194,201)；`updated_at` (64)；`updated_by` (204)；`updated_by_name` (157)；`url` (133,134)；`value` (133,134)

### app/Modules/Sync/Application/SyncOutboxService.php

`aggregate_id` (52,349)；`aggregate_type` (51,348,471)；`attempts` (57,105,137,465)；`available_at` (59,106,198,280,355,467)；`compare_available_at` (356)；`completed_at` (63,164,201)；`connection_key` (54,351)；`created_at` (67)；`error_code` (472)；`failed_at` (64,106,202,228,283)；`idempotency_key` (49,346)；`last_attempted_at` (62,140)；`last_error_code` (65,167,203,231,284)；`last_error_message` (66,168,204,232,285)；`lock_token` (61,138,166,200,230,282)；`locked` (468)；`locked_at` (60,139,165,199,229,281)；`max_attempts` (58,354,466)；`operation` (50,347,469)；`payload` (55,352)；`payload_json` (353)；`provider_key` (53,350,470)；`status` (56,105,136,163,197,227,279,464)；`updated_at` (68,106,141,169,205,233,288)

### app/Modules/Sync/Experience/Controllers/DeTianyunWarehouseSyncController.php

`applied_at` (264)；`apply_requested` (92)；`blocked` (218)；`blocked_sku_count` (147,200,269)；`catalog_only` (218)；`counts` (218,271)；`created_at` (95,210)；`erp_stock_updated` (114,143,265)；`error_code` (102,148,201,287,294)；`failed_sku_count` (141,208)；`fetched_at` (263)；`finished_at` (103,149,211,288)；`id` (193,261)；`latest_run` (221,275)；`mapped_sku_count` (145,198,267)；`matched` (218)；`missing_sku_count` (142,209)；`mode` (113,134,195)；`operator_user_id` (90)；`outcome` (102,135,202,287)；`page` (171,219,273)；`pagination` (219,273)；`per_page` (219,273)；`provider_sku_count` (144,197,266)；`resume_from_run_id` (53,94,112,137,204)；`rows` (219,272)；`run_id` (110,132)；`run_kind` (93,111,136,203)；`runs` (220,274)；`search` (170)；`snapshot` (217,260)；`snapshot_id` (196)；`status` (91,102,110,133,169,194,262,287)；`successful_sku_count` (138,205)；`total` (219,273)；`unchanged_sku_count` (140,207)；`unmatched` (218)；`unmatched_sku_count` (146,199,268)；`updated_at` (96,103,288)；`updated_sku_count` (139,206)；`warehouse_id` (89)

### app/Modules/Sync/Experience/Controllers/ManualSyncController.php

`address_line_1` (268)；`address_line_2` (268)；`archived` (213)；`canOperate` (151)；`can_import_today` (147)；`can_operate` (228)；`can_reconcile` (227)；`can_sync` (225)；`candidates` (155)；`carrier` (216,270)；`carrierLabels` (150)；`city` (268)；`completed` (199)；`conflict` (198)；`conflict_items` (166)；`country` (268)；`current_page` (233)；`direction` (41,244)；`erp_order_id` (206,264)；`external_order_number` (207,265)；`failed_items` (165)；`filters` (239)；`from` (236)；`fulfillmentParent` (76)；`fulfillment_suffix` (211)；`generated_at` (153)；`globalGridPilotAvailable` (143)；`globalGridPilotEnabled` (144)；`grid_carrier` (46,249)；`grid_date` (43,246)；`grid_order_number` (42,245)；`grid_progress` (48,67,251)；`grid_recipient` (45,248)；`grid_source` (44,247)；`grid_tracking` (47,250)；`id` (159,205)；`items` (269)；`kol` (99)；`last_page` (234)；`manual` (100)；`manual_other` (101)；`order_date` (208,267)；`order_number` (54,263)；`orders` (170)；`page` (39)；`pagination` (231)；`per_page` (38,235,242)；`phone` (268)；`postal_code` (268)；`product_summary` (269)；`progress` (224)；`progressFilterSnapshot` (152)；`province_state` (268)；`quantity` (269)；`queueSummary` (149)；`recipient` (268)；`recipient_name` (209,268)；`remote_configured` (156)；`requested_items` (162)；`retrying_items` (164)；`root_order_id` (212)；`run_type` (160)；`search` (36,240)；`shipment_status` (215)；`shipped` (196)；`shipped_at` (272)；`skipped_items` (167)；`sku` (269)；`sort` (40,243)；`source` (37,55,241)；`source_type` (210,266)；`started_at` (168)；`status` (161,217)；`succeeded_items` (163)；`syncRuns` (158)；`sync_block_reason` (226)；`sync_note` (278,286,294)；`synced_at` (218)；`to` (237)；`total` (154,232)；`tracking_number` (214,271)；`tracking_outbound_attempts` (220)；`tracking_outbound_status` (219)；`tracking_sync_reason` (222)；`tracking_sync_status` (221)；`tracking_sync_verified_at` (223)；`unit_price` (269)；`website` (98)；`wooOrderSync` (145)；`woocommerce` (97)

### app/Modules/Sync/Experience/Controllers/OrderDetailTrackingSyncController.php

`actor_id` (58)；`erp_order_id` (57)；`message` (18,22,28,35,62,68)；`tracking_number` (59)；`verified` (64)；`woo_order_id` (57)；`written` (59,63)

### app/Modules/Sync/Experience/Controllers/SyncOrchestrationController.php

`age_seconds` (54)；`completed_at` (128,142)；`conflict_items` (124)；`connection_key` (117)；`error_code` (139)；`error_message` (140)；`failed_items` (123)；`id` (114,130)；`initiator` (126)；`items` (129)；`limit` (33,43,55)；`operation` (132)；`order_id` (133)；`order_ids` (21,70)；`outbox_id` (135)；`processed_items` (120)；`provider_key` (116)；`provider_reference` (136)；`requested_items` (119)；`result_code` (138)；`retrying_items` (122)；`run` (85)；`run_type` (115)；`sequence` (131)；`shipment_id` (134)；`skipped_items` (125)；`started_at` (127,141)；`status` (118,137)；`succeeded_items` (121)

### app/Modules/Sync/Experience/Controllers/SyncWorkspaceController.php

`active_run_id` (287)；`affiliates` (68,377)；`automaticRuns` (56)；`blocked` (299)；`can_manage_connection` (121)；`can_map_sku` (263)；`can_sync` (280)；`can_sync_kol` (123)；`can_sync_payouts` (124)；`can_sync_subscribers` (122)；`checked_at` (115)；`code` (275)；`completed_at` (439)；`conflict_items` (425,443)；`connection` (108)；`connection_key` (133,143,169,507)；`connector_status` (279)；`contract_version` (167)；`count` (84)；`country_code` (277)；`coupons` (69,377)；`created_at` (510)；`data` (116)；`domain` (347,433)；`domains` (52)；`emailTemplates` (119)；`error_code` (94,101,176,184)；`exports` (329)；`failed_items` (424,442)；`failed_sku_count` (293)；`fetched_items` (367,388)；`health` (113)；`href` (321,322,326,420)；`http_status` (177)；`id` (156,274,432,505,514)；`initiator` (437)；`is_active` (278)；`items` (85)；`key` (310,311,321,322,326,417)；`key_id` (134,144,508)；`label` (310,311,321,322,326)；`last_applied_at` (283)；`last_error_code` (286)；`last_health_checked_at` (498)；`last_health_payload` (500)；`last_health_status` (499)；`last_outcome` (289)；`last_run_id` (288)；`last_status_at` (284)；`last_sync_at` (282,310,311,421)；`last_sync_status` (285)；`manualRuns` (54)；`matched` (297)；`message` (95,102,178,185)；`missing_sku_count` (294)；`name` (276)；`operation` (370,383)；`payouts` (71,377)；`permissions` (120)；`platforms` (309)；`provider` (296)；`provider_key` (435)；`provider_reference` (371,384)；`queueSummary` (53)；`read_only` (82)；`referrals` (70,377)；`request_id` (168)；`requested_items` (440)；`resource` (347)；`resource_contract_version` (83)；`result` (367)；`run_type` (434)；`runs` (118)；`secret_set` (111)；`shared_secret` (135)；`site_url` (132,142,457,460,506)；`started_at` (438)；`status` (81,93,100,114,310,311,422,436)；`subscribers` (67)；`subtitle` (419)；`succeeded_items` (423,441)；`successful_sku_count` (290)；`surface` (347)；`sync_counts` (295)；`title` (418)；`unchanged_sku_count` (292)；`unmatched` (298)；`updated_at` (146,501)；`updated_sku_count` (291)；`verify_tls` (110,136,145,509)；`warehouses` (265)

### app/Modules/Sync/Experience/Controllers/WooCommerceTrackingOutboundController.php

`actor_id` (27)；`completed` (39)；`conflict` (43)；`exception` (28)；`order_id` (26)；`processing` (40)；`retry_scheduled` (42)；`retry_wait` (41)

## D. 必须保留独立业务含义

- ERP前台单号、来源单号、内部号、DB ID；真实订单状态、统一工作状态、发货状态、仓库处理状态、官网同步状态、归档状态分别保留。
- 订单联络人、负责人、客户、网红、审核人与操作人分别保留。联络人主单继承规则保持。
- 所属分仓与实际仓、审核仓、OMS 单号、异常/重试状态分别保留。
- SKU 原始、canonical、warehouse display、resolved fulfillment、final SKU、库存表名称、产品名称、数量、价格等分别保留。历史包装快照与当前标准分开。
- 实付、折扣、运费收入、税、退款、支付方式、交易号、实际手续费、汇率、净收入、成本、利润、利润率、证据来源及完成度均纳入。成本类型：product_cost, warehouse_cost, first_mile_cost, overseas_handling_cost, last_mile_cost, payment_fee, kol_commission, refund_replacement_loss, customs_tax, other_variable_cost。财务口径复用现有服务。
- 最新备注、全部备注、备注人、时间及历史分别保留。

## E. 剩余全部 ERP 表结构索引（防漏查）

未直接认定这些表与订单相关；逐项核查软关联时使用。无实际字段值。

- `backup_artifacts`（11）：`id`、`backup_run_id`、`kind`、`path`、`size`、`encrypted`、`checksum`、`package_checksum`、`key_id`、`created_at`、`updated_at`
- `backup_runs`（12）：`id`、`run_uuid`、`backup_type`、`state`、`requested_by`、`error_code`、`error_message`、`metadata`、`started_at`、`completed_at`、`created_at`、`updated_at`
- `backup_schedule_settings`（5）：`id`、`enabled`、`cadence`、`created_at`、`updated_at`
- `business_project_sites`（9）：`id`、`business_project_id`、`site_key`、`domain_normalized`、`base_url`、`status`、`is_primary`、`created_at`、`updated_at`
- `business_projects`（7）：`id`、`project_key`、`name`、`status`、`archived_at`、`created_at`、`updated_at`
- `cache`（3）：`key`、`value`、`expiration`
- `cache_locks`（3）：`key`、`owner`、`expiration`
- `customer_import_batches`（16）：`id`、`source_type`、`original_filename`、`checksum`、`preview_total_rows`、`preview_create_rows`、`preview_update_rows`、`preview_unchanged_rows`、`preview_warning_rows`、`preview_error_rows`、`status`、`creator_user_id`、`confirmer_user_id`、`confirmed_at`、`created_at`、`updated_at`
- `customer_import_rows`（12）：`id`、`import_batch_id`、`source_row_no`、`raw_data`、`normalized_data`、`present_fields`、`target_customer_id`、`action`、`validation_status`、`validation_message`、`created_at`、`updated_at`
- `factory_material_snapshot_rows`（10）：`id`、`snapshot_id`、`material_version_id`、`source_row`、`material_code`、`material_name`、`factory_qty`、`warehouse_007_qty`、`product_id`、`stock_approved`
- `factory_material_snapshots`（11）：`id`、`stock_count_at`、`file_sha256`、`filename`、`imported_by`、`material_count`、`factory_physical_qty`、`warehouse_007_qty`、`result`、`created_at`、`updated_at`
- `failed_jobs`（7）：`id`、`uuid`、`connection`、`queue`、`payload`、`exception`、`failed_at`
- `guide_articles`（13）：`id`、`slug`、`content_type`、`title`、`summary`、`markdown_body`、`video_url`、`status`、`published_at`、`created_by`、`updated_by`、`created_at`、`updated_at`
- `inventory_adjustments`（12）：`id`、`warehouse_id`、`product_id`、`warehouse_inventory_id`、`quantity_before`、`quantity_after`、`reserved_before`、`reserved_after`、`actor_user_id`、`reason`、`created_at`、`updated_at`
- `inventory_sync_batches`（22）：`id`、`warehouse_id`、`source_type`、`sync_mode`、`original_filename`、`checksum`、`stock_count_at`、`preview_total_rows`、`preview_unique_skus`、`preview_sellable_qty`、`preview_defective_qty`、`preview_unmatched_skus`、`preview_duplicate_skus`、`preview_warning_rows`、`preview_zeroed_skus`、`preview_error_rows`、`status`、`creator_user_id`、`confirmer_user_id`、`confirmed_at`、`created_at`、`updated_at`
- `inventory_sync_rows`（22）：`id`、`sync_batch_id`、`source_row_no`、`raw_sku`、`raw_product_name`、`raw_warehouse_name`、`raw_stock_status`、`raw_stock_count_date`、`raw_putaway_date`、`raw_quantity`、`raw_dimension`、`raw_total_volume`、`sku`、`stock_status`、`stock_count_at`、`putaway_date`、`quantity`、`product_id`、`validation_status`、`validation_message`、`created_at`、`updated_at`
- `job_batches`（10）：`id`、`name`、`total_jobs`、`pending_jobs`、`failed_jobs`、`failed_job_ids`、`options`、`cancelled_at`、`created_at`、`finished_at`
- `jobs`（7）：`id`、`queue`、`payload`、`attempts`、`reserved_at`、`available_at`、`created_at`
- `kol_affiliate_binding_activation_batches`（20）：`id`、`import_activation_batch_id`、`reconciliation_batch_id`、`connection_key`、`source_checksum`、`plan_version`、`status`、`eligible_kol_count`、`ready_count`、`already_bound_count`、`no_affiliate_count`、`blocked_count`、`plan_checksum`、`generated_by`、`applied_by`、`generated_at`、`applied_at`、`failure_message`、`created_at`、`updated_at`
- `kol_affiliate_binding_activation_items`（16）：`id`、`binding_activation_batch_id`、`import_activation_item_id`、`cluster_key`、`canonical_kol_id`、`affiliate_account_id`、`readiness_status`、`block_reasons`、`exact_identity`、`affiliate_snapshot`、`referral_impact_count`、`referral_provider_checksum`、`applied_by`、`applied_at`、`created_at`、`updated_at`
- `kol_approval_decisions`（13）：`id`、`kol_id`、`policy_id`、`outcome`、`source`、`actor_user_id`、`policy_mode`、`threshold_snapshot`、`reason_code`、`reason_text`、`decided_at`、`created_at`、`updated_at`
- `kol_approval_policies`（8）：`id`、`version`、`mode`、`thresholds`、`effective_at`、`created_by`、`created_at`、`updated_at`
- `kol_communications`（12）：`id`、`kol_id`、`opportunity_id`、`created_by`、`channel`、`summary`、`contacted_at`、`next_action`、`next_follow_up_at`、`created_at`、`updated_at`、`direction`
- `kol_content_attachments`（11）：`id`、`content_id`、`uploaded_by`、`disk`、`path`、`original_name`、`mime_type`、`size_bytes`、`evidence_type`、`created_at`、`updated_at`
- `kol_contents`（11）：`id`、`kol_id`、`collaboration_id`、`platform`、`content_type`、`publication_status`、`post_url`、`planned_publish_at`、`published_at`、`created_at`、`updated_at`
- `kol_daily_order_sequences`（2）：`creation_date`、`last_number`
- `kol_import_activation_batches`（19）：`id`、`import_preview_batch_id`、`reconciliation_batch_id`、`source_checksum`、`plan_version`、`status`、`candidate_count`、`ready_count`、`blocked_count`、`existing_count`、`skipped_count`、`plan_checksum`、`generated_by`、`applied_by`、`generated_at`、`applied_at`、`failure_message`、`created_at`、`updated_at`
- `kol_import_activation_items`（20）：`id`、`activation_batch_id`、`preview_candidate_id`、`cluster_key`、`readiness_status`、`preview_status`、`block_reasons`、`effective_owner_id`、`canonical_proposal`、`social_proposal`、`exact_identity`、`existing_guard`、`source_owner_evidence`、`affiliate_evidence`、`history_summary`、`created_kol_id`、`applied_by`、`applied_at`、`created_at`、`updated_at`
- `kol_import_preview_batches`（10）：`id`、`reconciliation_batch_id`、`creator_user_id`、`status`、`total_source_rows`、`candidate_count`、`unresolved_source_rows`、`preview_summary`、`created_at`、`updated_at`
- `kol_import_preview_candidates`（19）：`id`、`import_preview_batch_id`、`cluster_key`、`source_row_ids`、`source_row_count`、`exact_identity`、`proposed_kol`、`proposed_social_accounts`、`owner_evidence`、`owner_resolution_status`、`matched_owner_id`、`history_summary`、`matched_existing_kol_id`、`existing_kol_status`、`affiliate_account_ids`、`preview_status`、`message`、`created_at`、`updated_at`
- `kol_opportunities`（16）：`id`、`kol_id`、`title`、`cooperation_type`、`target_products`、`stage`、`owner_id`、`estimated_cost`、`currency`、`expected_publish_at`、`next_follow_up_at`、`next_action`、`status`、`notes`、`created_at`、`updated_at`
- `kol_owner_candidate_decisions`（9）：`id`、`reconciliation_batch_id`、`cluster_key`、`mapped_user_id`、`source_owner_values`、`reason`、`decided_by`、`created_at`、`updated_at`
- `kol_owner_source_mappings`（8）：`id`、`source_owner_key`、`source_owner_value`、`mapped_user_id`、`created_by`、`updated_by`、`created_at`、`updated_at`
- `kol_payout_request_items`（9）：`id`、`payout_request_id`、`referral_row_id`、`connection_key`、`referral_id`、`commission_amount`、`currency`、`created_at`、`updated_at`
- `kol_payout_requests`（29）：`id`、`connection_key`、`kol_id`、`affiliate_id`、`amount`、`currency`、`payout_method`、`payout_recipient`、`status`、`payload_hash`、`execution_payload_hash`、`idempotency_key`、`provider_payout_id`、`provider_status`、`paypal_transaction_id`、`paid_at`、`requested_by_user_id`、`approved_by_user_id`、`approved_at`、`rejected_by_user_id`、`rejected_at`、`rejection_reason`、`completed_by_user_id`、`provider_last_error_code`、`provider_last_error_message`、`provider_last_attempt_at`、`last_reconciled_at`、`created_at`、`updated_at`
- `kol_reconciliation_batches`（12）：`id`、`source_type`、`original_filename`、`checksum`、`connection_key`、`creator_user_id`、`total_rows`、`distinct_source_identities`、`status`、`preview_summary`、`created_at`、`updated_at`
- `kol_reconciliation_rows`（16）：`id`、`batch_id`、`source_row_number`、`row_hash`、`raw_source`、`normalized_identity`、`source_identity_key`、`matched_kol_id`、`matched_affiliate_account_id`、`kol_status`、`affiliate_status`、`reconciliation_status`、`exact_match_evidence`、`message`、`created_at`、`updated_at`
- `kol_sales_performance`（9）：`id`、`kol_id`、`order_count`、`recorded_at`、`source`、`note`、`created_by`、`created_at`、`updated_at`
- `kol_social_accounts`（8）：`id`、`kol_id`、`platform`、`handle`、`profile_url`、`is_active`、`created_at`、`updated_at`
- `kol_social_metrics`（7）：`id`、`social_account_id`、`followers`、`raw_followers_value`、`measured_at`、`created_at`、`updated_at`
- `landing_pages`（10）：`id`、`business_project_id`、`business_project_site_id`、`page_key`、`name`、`canonical_url`、`path`、`status`、`created_at`、`updated_at`
- `marketing_subscribers`（9）：`id`、`email`、`first_name`、`last_name`、`phone`、`country_code`、`language_code`、`created_at`、`updated_at`
- `marketing_subscriptions`（16）：`id`、`subscriber_id`、`channel`、`provider`、`source_site`、`external_subscription_id`、`external_list_id`、`external_list_name`、`status`、`consent_source`、`subscribed_at`、`unsubscribed_at`、`status_updated_at`、`last_synced_at`、`created_at`、`updated_at`
- `migrations`（3）：`id`、`migration`、`batch`
- `notifications`（8）：`id`、`type`、`notifiable_type`、`notifiable_id`、`data`、`read_at`、`created_at`、`updated_at`
- `order_identity_settings`（6）：`id`、`prefix_token`、`next_customer_number`、`updated_by`、`created_at`、`updated_at`
- `order_workflow_status_display_settings`（7）：`code`、`sequence`、`name_zh`、`name_en`、`updated_by`、`created_at`、`updated_at`
- `overdue_inventory_exclusions`（7）：`id`、`product_id`、`is_excluded`、`reason`、`updated_by_user_id`、`created_at`、`updated_at`
- `password_reset_tokens`（3）：`email`、`token`、`created_at`
- `permission_role`（2）：`permission_id`、`role_id`
- `permission_user`（2）：`permission_id`、`user_id`
- `permissions`（5）：`id`、`key`、`label`、`created_at`、`updated_at`
- `product_media`（17）：`id`、`product_id`、`provider`、`connection_key`、`provider_media_key`、`remote_media_id`、`source_url`、`storage_path`、`mime_type`、`size_bytes`、`sha256`、`alt_text`、`position`、`is_primary`、`last_synced_at`、`created_at`、`updated_at`
- `product_parameter_accessories`（9）：`id`、`product_id`、`approved_submission_id`、`name`、`quantity`、`unit`、`notes`、`created_at`、`updated_at`
- `product_parameter_media`（9）：`id`、`submission_id`、`disk`、`path`、`original_name`、`mime_type`、`size_bytes`、`created_at`、`updated_at`
- `product_parameter_submissions`（14）：`id`、`product_id`、`task_id`、`created_by`、`status`、`measurements`、`accessories`、`notes`、`submitted_at`、`reviewed_by`、`reviewed_at`、`review_note`、`created_at`、`updated_at`
- `product_parameter_tasks`（9）：`id`、`product_id`、`assigned_user_id`、`enabled`、`is_required`、`required_fields`、`updated_by`、`created_at`、`updated_at`
- `product_provider_snapshots`（18）：`id`、`product_id`、`provider`、`connection_key`、`remote_product_id`、`permalink`、`provider_status`、`description_text`、`short_description_text`、`category_names`、`variation_count`、`provider_created_at`、`provider_modified_at`、`last_synced_at`、`payload_hash`、`created_at`、`updated_at`、`provider_sku`
- `product_sku_reconciliations`（18）：`id`、`match_key`、`raw_sku`、`product_name_hint`、`occurrence_count`、`source_counts`、`last_source_type`、`last_source_reference`、`status`、`resolved_product_id`、`resolved_alias_id`、`resolution_note`、`resolved_by_user_id`、`first_seen_at`、`last_seen_at`、`resolved_at`、`created_at`、`updated_at`
- `release_notes`（12）：`id`、`version`、`title`、`summary`、`markdown_body`、`status`、`released_on`、`published_at`、`created_by`、`updated_by`、`created_at`、`updated_at`
- `role_user`（2）：`role_id`、`user_id`
- `roles`（5）：`id`、`key`、`label`、`created_at`、`updated_at`
- `saved_views`（13）：`id`、`module`、`name`、`view_type`、`created_by`、`visibility`、`filters_json`、`sort_json`、`is_pinned`、`is_default`、`sort_order`、`created_at`、`updated_at`
- `sessions`（6）：`id`、`user_id`、`ip_address`、`user_agent`、`payload`、`last_activity`
- `support_tickets`（20）：`id`、`customer_id`、`subject`、`description`、`status`、`priority`、`source_type`、`source_provider`、`external_ticket_id`、`requester_name`、`requester_email`、`requester_phone`、`assigned_user_id`、`opened_at`、`status_updated_at`、`resolved_at`、`closed_at`、`last_activity_at`、`created_at`、`updated_at`
- `traffic_campaigns`（10）：`id`、`traffic_source_account_id`、`external_campaign_id`、`name`、`status`、`advertising_channel_type`、`first_seen_at`、`last_seen_at`、`created_at`、`updated_at`
- `traffic_daily_metrics`（9）：`id`、`traffic_campaign_id`、`metric_date`、`impressions`、`clicks`、`cost_micros`、`provider_conversions`、`created_at`、`updated_at`
- `traffic_inquiry_daily_metrics`（8）：`id`、`business_project_id`、`metric_date`、`source_type`、`inquiries`、`qualified_inquiries`、`created_at`、`updated_at`
- `traffic_source_accounts`（11）：`id`、`business_project_id`、`provider`、`external_account_id`、`name`、`currency_code`、`account_timezone`、`status`、`last_synced_at`、`created_at`、`updated_at`
- `user_ui_preferences`（6）：`id`、`user_id`、`namespace`、`value`、`created_at`、`updated_at`
- `warehouse_cost_entries`（12）：`id`、`warehouse_id`、`cost_month`、`category`、`amount`、`currency`、`note`、`source_type`、`source_reference`、`created_by_user_id`、`created_at`、`updated_at`
- `warehouse_inbound_batches`（18）：`id`、`warehouse_id`、`reference`、`transport_mode`、`status`、`carton_count`、`quantity_total`、`gross_weight_kg`、`volume_cbm`、`shipped_on`、`eta_date`、`eta_is_estimated`、`received_on`、`source_manifest_checksum`、`source_filename`、`note`、`created_at`、`updated_at`
- `warehouse_inbound_items`（12）：`id`、`batch_id`、`product_id`、`source_sku`、`canonical_sku`、`source_product_name`、`quantity`、`evidence_type`、`match_status`、`note`、`created_at`、`updated_at`
- `warehouse_openapi_connections`（9）：`id`、`warehouse_id`、`provider`、`app_key_encrypted`、`app_secret_encrypted`、`oms_warehouse_code`、`last_verified_at`、`created_at`、`updated_at`
- `warehouse_restock_document_jobs`（31）：`id`、`warehouse_id`、`restock_plan_id`、`reference`、`document_kind`、`status`、`schema_version`、`template_version`、`generator_version`、`dispatch_mode`、`plan_snapshot_checksum`、`payload_checksum`、`payload`、`attempt_count`、`worker_id`、`claimed_at`、`lease_expires_at`、`started_at`、`last_heartbeat_at`、`completed_at`、`failed_at`、`result_manifest`、`result_manifest_checksum`、`output_root`、`last_error_code`、`last_error_message`、`requested_by`、`requested_at`、`created_at`、`updated_at`、`next_attempt_at`
- `warehouse_restock_plan_items`（28）：`id`、`restock_plan_id`、`product_id`、`product_sku`、`label_sku`、`label_description`、`product_name`、`final_restock_qty`、`formula_restock_qty`、`manual_restock_qty`、`shipped_120d_qty`、`quantity_available`、`quantity_on_hand`、`quantity_reserved`、`units_per_carton`、`carton_count`、`packaging_profile_id`、`packaging_measurement_record_id`、`packaging_method_label`、`packaging_length_cm`、`packaging_width_cm`、`packaging_height_cm`、`packaged_weight_kg`、`logistics_weight_kg`、`weight_source`、`sort_order`、`created_at`、`updated_at`
- `warehouse_restock_plans`（12）：`id`、`warehouse_id`、`reference`、`status`、`source_checksum`、`snapshot_checksum`、`rule_snapshot`、`summary_snapshot`、`confirmed_by`、`confirmed_at`、`created_at`、`updated_at`
- `warehouse_stock_read_adjustments`（13）：`id`、`warehouse_id`、`product_id`、`provider_sku`、`event_hash`、`event_type`、`quantity`、`shipped_at_utc`、`outcome`、`applied_at`、`snapshot_at`、`created_at`、`updated_at`
- `warehouse_stock_read_events`（12）：`id`、`warehouse_id`、`product_id`、`provider_sku`、`event_type`、`status`、`raw_quantity`、`reference_quantity`、`source`、`snapshot_id`、`occurred_at`、`created_at`
- `warehouse_stock_read_references`（15）：`id`、`warehouse_id`、`product_id`、`provider_sku`、`last_read_raw_qty`、`last_read_stock_qty`、`post_read_adjustment_qty`、`last_read_stock_at`、`last_read_stock_source`、`last_read_stock_status`、`last_read_failed_at`、`last_read_error_code`、`snapshot_id`、`created_at`、`updated_at`
- `warehouse_storage_aging_accruals`（17）：`id`、`warehouse_id`、`product_id`、`stock_status`、`putaway_date`、`aging_month_index`、`cycle_started_on`、`quantity_snapshot`、`unit_rate_cny`、`amount_cny`、`source_sync_batch_id`、`source_reference`、`accrual_as_of`、`is_backfill`、`accrued_at`、`created_at`、`updated_at`
- `wordpress_connector_settings`（11）：`id`、`site_url`、`connection_key`、`key_id`、`shared_secret`、`verify_tls`、`last_health_checked_at`、`last_health_status`、`last_health_payload`、`created_at`、`updated_at`
- `xlwms_inventory_lot_reconciliations`（15）：`id`、`snapshot_id`、`warehouse_id`、`product_id`、`qoh_before`、`qoh_after`、`dated_lot_quantity_before`、`dated_lot_quantity_after`、`unknown_age_before`、`unknown_age_after`、`physical_legacy_mismatch`、`lot_adjustments`、`source_checksum`、`created_at`、`updated_at`
- `xlwms_inventory_manual_run_rows`（13）：`id`、`run_id`、`provider_sku`、`product_id`、`outcome`、`oms_quantity`、`erp_before`、`erp_after`、`delta`、`error_code`、`write_verified`、`created_at`、`updated_at`
- `xlwms_inventory_manual_runs`（23）：`id`、`warehouse_id`、`operator_user_id`、`status`、`apply_requested`、`snapshot_id`、`provider_sku_count`、`mapped_sku_count`、`unmatched_sku_count`、`blocked_sku_count`、`error_code`、`started_at`、`finished_at`、`created_at`、`updated_at`、`run_kind`、`resume_from_run_id`、`successful_sku_count`、`updated_sku_count`、`unchanged_sku_count`、`failed_sku_count`、`missing_sku_count`、`outcome`
- `xlwms_inventory_snapshot_rows`（12）：`id`、`snapshot_id`、`provider_sku`、`product_id`、`resolution_status`、`oms_total`、`oms_available`、`oms_locked`、`oms_in_transit`、`mismatch_reason`、`created_at`、`updated_at`
- `xlwms_inventory_snapshots`（16）：`id`、`warehouse_id`、`wh_code`、`checksum`、`status`、`fetched_at`、`applied_at`、`provider_sku_count`、`mapped_sku_count`、`unmatched_sku_count`、`blocked_sku_count`、`summary`、`mismatches`、`errors`、`created_at`、`updated_at`
- `xlwms_inventory_unverified_ages`（7）：`id`、`warehouse_id`、`product_id`、`unknown_age_quantity`、`last_snapshot_id`、`created_at`、`updated_at`

## F. 门禁及待完成工作

- F1-A 已生成：迁移结构清册、关联候选、源码候选索引。F1-B 每一项建立唯一 ID、中文名、来源路径、关联基数、单位、聚合规则、权限、服务端排序筛选支持及状态；核查动态 JSON、生产 MySQL 结构、现有页面字段与角色权限。未全部核验前不得宣称全量盘点闭环。
- F2：统一后端投影、权限过滤、批量预加载、按需读取；禁止逐行追加查询。
- F3：订单总表、客户、网红、待分仓、国内所有队列、海外所有仓、合作、物流跟踪/异常/完成/取消、归档、回收站、仓库发货记录、财务订单列表等接入同一目录。保持业务行范围及操作。
- F4：相同角色各订单表可选业务字段 ID 集合一致；所有授权业务列可增减，配置隔离，未授权字段不下发；空值、多商品、多包裹、全量分页、性能、007windows 实际 UAT。差集为零，技术隔离理由逐项可追溯。
- 仅 ERP1；PR #918 唯一迁移主线。本次仅归档盘点，不修改业务代码，不发布。
