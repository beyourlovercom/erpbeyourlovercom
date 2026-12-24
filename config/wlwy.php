<?php

return [
    'ca_inventory_apply_enabled' => env('WLWY_CA_INVENTORY_APPLY_ENABLED', false),
    'ca_inventory_daily_enabled' => env('WLWY_CA_INVENTORY_DAILY_ENABLED', false),
    'ca_batch_read_enabled' => env('WLWY_CA_BATCH_READ_ENABLED', false),
    'ca_dispatch_enabled' => env('WLWY_CA_DISPATCH_ENABLED', false),
    'ca_dispatch_owner_approved' => env('WLWY_CA_DISPATCH_OWNER_APPROVED', false),
    'ca_duplicate_contract_verified' => env('WLWY_CA_DUPLICATE_CONTRACT_VERIFIED', false),
    'ca_batch_contract_verified' => env('WLWY_CA_BATCH_CONTRACT_VERIFIED', false),
    'ca_canary_order_id' => (int) env('WLWY_CA_CANARY_ORDER_ID', 0),
    'ca_operator_batch_enabled' => env('WLWY_CA_OPERATOR_BATCH_ENABLED', false),
    // Legacy rollout cutoff: retained for configuration rollback only; V1.1 uses live operator authorization and per-order facts.
    'ca_min_order_id' => (int) env('WLWY_CA_MIN_ORDER_ID', 0),
    'ca_tracking_enabled' => env('WLWY_CA_TRACKING_ENABLED', false),
    // Independent inbound operations are deliberately separate from outbound shipment switches.
    'ca_sku_registration_enabled' => env('WLWY_CA_SKU_REGISTRATION_ENABLED', false),
    'ca_sku_registration_canary_order_id' => (int) env('WLWY_CA_SKU_REGISTRATION_CANARY_ORDER_ID', 0),
    'ca_inbound_create_enabled' => env('WLWY_CA_INBOUND_CREATE_ENABLED', false),
    'ca_inbound_canary_order_id' => (int) env('WLWY_CA_INBOUND_CANARY_ORDER_ID', 0),
    'ca_inbound_fallback_approved' => env('WLWY_CA_INBOUND_FALLBACK_APPROVED', false),
    'ca_sku_label_approved' => env('WLWY_CA_SKU_LABEL_APPROVED', false),
    'ca_inbound_pdf_python' => env('WLWY_CA_INBOUND_PDF_PYTHON', ''),
    // Exact HTTPS host returned by the verified CA02 official label API. Preserve configured hosts.
    'ca_inbound_pdf_hosts' => array_values(array_unique(array_filter(array_merge(['static.wlwytech.com'], explode(',', (string) env('WLWY_CA_INBOUND_PDF_HOSTS', '')))))),
    // Verified historical document-only reference. Fenced to the immutable final snapshot.
    'ca_document_legacy_references' => [
        '007-BH-20261208-BF9049D4EB' => [
            'snapshot_sha256'=>'a9b360fa011fc7b6df44a768c14520ca7b9cf836424eab3eb90efeddbb52b344',
            'ref_no'=>'CA202612','consignment_no'=>'IC996322612080001',
        ],
    ],
    'ca_customer_code' => env('WLWY_CA_CUSTOMER_CODE'),
];
