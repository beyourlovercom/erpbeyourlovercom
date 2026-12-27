<?php

return [
    'enabled' => env('ANDY_APP_ACCESS_ENABLED', false),
    'private_transport_verified' => env('ANDY_APP_ACCESS_PRIVATE_TRANSPORT_VERIFIED', false),
    'nonce_store' => env('ANDY_APP_ACCESS_NONCE_STORE', 'redis'),
    'apps' => [
        'analytics' => [
            'enabled' => env('ANDY_APP_ACCESS_ANALYTICS_ENABLED', false),
            'hmac_key' => env('ANDY_APP_ACCESS_ANALYTICS_HMAC_KEY'),
            'allowed_erp_ids' => array_values(array_filter(array_map('trim', explode(',', (string) env('ANDY_APP_ACCESS_ANALYTICS_ERP_IDS', ''))))),
            'source_ips' => array_values(array_filter(array_map('trim', explode(',', (string) env('ANDY_APP_ACCESS_ANALYTICS_SOURCE_IPS', ''))))),
        ],
        'seo' => [
            'enabled' => env('ANDY_APP_ACCESS_SEO_ENABLED', false),
            'hmac_key' => env('ANDY_APP_ACCESS_SEO_HMAC_KEY'),
            'allowed_erp_ids' => array_values(array_filter(array_map('trim', explode(',', (string) env('ANDY_APP_ACCESS_SEO_ERP_IDS', ''))))),
            'source_ips' => array_values(array_filter(array_map('trim', explode(',', (string) env('ANDY_APP_ACCESS_SEO_SOURCE_IPS', ''))))),
        ],
    ],
];
