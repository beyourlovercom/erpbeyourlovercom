<?php

return [
    // Keep new behavior explicitly disabled until Dev AfterShip and Production Canary pass.
    // off | canary | general. Manual buttons remain hidden when off.
    'manual_mode' => env('TRACKING_SYNC_V2_MANUAL_MODE', 'off'),
    // Explicit ERP order IDs, comma separated. Mandatory in canary mode.
    'manual_canary_order_ids' => env('TRACKING_SYNC_V2_MANUAL_CANARY_ORDER_IDS', ''),
    // ERP1 overseas-only cutover; never enables domestic/global immediate dispatch.
    // Exclusive status outbox cutover: never drain pre-release legacy intents.
    'oversea_status_min_outbox_id' => env('TRACKING_SYNC_V2_OVERSEA_STATUS_MIN_OUTBOX_ID'),
    'oversea_erp_completion_enabled' => env('TRACKING_SYNC_V2_OVERSEA_ERP_COMPLETION_ENABLED', false),
    'oversea_immediate_enabled' => env('TRACKING_SYNC_V2_OVERSEA_IMMEDIATE_ENABLED', false),
    'immediate_enabled' => env('TRACKING_SYNC_V2_IMMEDIATE_ENABLED', false),
    // Independent fail-closed cutover gate. Default OFF even if the boolean flips.
    // Canary accepts only exact ERP order IDs. General requires separate Production approval.
    'immediate_mode' => env('TRACKING_SYNC_V2_IMMEDIATE_MODE', 'off'),
    'immediate_canary_order_ids' => env('TRACKING_SYNC_V2_IMMEDIATE_CANARY_ORDER_IDS', ''),
    'periodic_enabled' => env('TRACKING_SYNC_V2_PERIODIC_ENABLED', false),
    // Exclusive outbox ID snapshot at controlled Production activation.
    // Prevents a new cron from draining legacy pending Tracking records.
    'min_outbox_id' => env('TRACKING_SYNC_V2_MIN_OUTBOX_ID'),
    // New shipments only: zero or a frozen max(shipment.id) at activation.
    'min_shipment_id' => env('TRACKING_SYNC_V2_MIN_SHIPMENT_ID'),
    'max_batch' => 50,
];
