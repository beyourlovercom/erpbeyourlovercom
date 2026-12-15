<?php

return [
    // Owner-approved legacy carrier transport, restricted to exact endpoints.
    'base_url' => env('SPEEDA_API_URL', env('SPEEDA_SECURE_API_URL', '')),
    'print_url' => env('SPEEDA_PRINT_URL', env('SPEEDA_SECURE_PRINT_URL', '')),
    'allow_legacy_http' => env('SPEEDA_ALLOW_LEGACY_HTTP', false),
    // Carrier-issued identifiers, configured locally; never commit live values.
    'customer_id' => env('SPEEDA_CUSTOMER_ID', ''),
    'customer_userid' => env('SPEEDA_CUSTOMER_USERID', ''),
    'username' => env('SPEEDA_API_USERNAME', ''),
    'password' => env('SPEEDA_API_PASSWORD', ''),
    'create_enabled' => env('SPEEDA_CREATE_ENABLED', false),
    'pending_enabled' => env('SPEEDA_PENDING_ENABLED', false),
    'auto_enabled' => env('SPEEDA_AUTO_ENABLED', false),
    'auto_min_shipment_id' => env('SPEEDA_AUTO_MIN_SHIPMENT_ID'),
    // Customs facts come from the canonical product profile; parcel policy is separate.
    'parcel_policies' => [],
    'readback_apply_enabled' => env('SPEEDA_READBACK_APPLY_ENABLED', false),
    // One-shot R3.1 canary; no broad unattended writes from public lookups.
    'readback_auto_enabled' => env('SPEEDA_READBACK_AUTO_ENABLED', false),
    'readback_auto_canary_order_id' => env('SPEEDA_READBACK_AUTO_CANARY_ORDER_ID', 0),
    'readback_auto_canary_provider_id' => env('SPEEDA_READBACK_AUTO_CANARY_PROVIDER_ID', ''),
    'readback_auto_canary_identity' => env('SPEEDA_READBACK_AUTO_CANARY_IDENTITY', ''),
    // Owner policy: verified Speeda readback is administrative confirmation, not carrier scan proof.
    'tracking_confirmation_enabled' => env('SPEEDA_TRACKING_CONFIRMATION_ENABLED', false),
    'full_fulfillment_enabled' => env('SPEEDA_FULL_FULFILLMENT_ENABLED', false),
    'full_fulfillment_canary_identity' => env('SPEEDA_FULL_FULFILLMENT_CANARY_IDENTITY', ''),
    'handoff_timezone' => env('SPEEDA_HANDOFF_TIMEZONE', ''),
    'handoff_checkpoint_messages' => json_decode((string) env('SPEEDA_HANDOFF_CHECKPOINT_MESSAGES', '[]'), true) ?: [],
    'readback_poll_enabled' => env('SPEEDA_READBACK_POLL_ENABLED', false),
    'readback_label_enabled' => env('SPEEDA_READBACK_LABEL_ENABLED', false),
    'label_enabled' => env('SPEEDA_LABEL_ENABLED', false),
];
