<?php

return [
    // The carrier must supply a verified TLS endpoint before sending credentials or PII.
    'base_url' => env('SPEEDA_SECURE_API_URL', ''),
    'print_url' => env('SPEEDA_SECURE_PRINT_URL', ''),
    'username' => env('SPEEDA_API_USERNAME', ''),
    'password' => env('SPEEDA_API_PASSWORD', ''),
    'create_enabled' => env('SPEEDA_CREATE_ENABLED', false),
    'label_enabled' => env('SPEEDA_LABEL_ENABLED', false),
];
