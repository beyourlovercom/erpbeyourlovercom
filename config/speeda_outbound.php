<?php

return [
    // The carrier must supply a verified TLS endpoint before sending credentials or PII.
    'base_url' => env('SPEEDA_SECURE_API_URL', ''),
    'print_url' => env('SPEEDA_SECURE_PRINT_URL', ''),
    // Carrier-issued identifiers, configured locally; never commit live values.
    'customer_id' => env('SPEEDA_CUSTOMER_ID', ''),
    'customer_userid' => env('SPEEDA_CUSTOMER_USERID', ''),
    'username' => env('SPEEDA_API_USERNAME', ''),
    'password' => env('SPEEDA_API_PASSWORD', ''),
    'create_enabled' => env('SPEEDA_CREATE_ENABLED', false),
    'pending_enabled' => env('SPEEDA_PENDING_ENABLED', false),
    'auto_enabled' => env('SPEEDA_AUTO_ENABLED', false),
    'auto_min_shipment_id' => env('SPEEDA_AUTO_MIN_SHIPMENT_ID'),
    // Empty until the approved declaration and parcel rules are supplied.
    'declarations' => [],
    'parcel_policies' => [],
    'label_enabled' => env('SPEEDA_LABEL_ENABLED', false),
];
