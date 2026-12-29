<?php

return [
    'direct' => [
        'control_enabled' => env('ANDY_SEO_DIRECT_CONTROL_ENABLED', false),
        'enabled' => env('ANDY_SEO_DIRECT_ENABLED', false),
        'verified' => env('ANDY_SEO_DIRECT_VERIFIED', false),
        'ticket_key_file' => env('ANDY_SEO_DIRECT_TICKET_KEY_FILE'),
        'control_key_file' => env('ANDY_SEO_DIRECT_CONTROL_KEY_FILE'),
        'control_bearer_file' => env('ANDY_SEO_DIRECT_CONTROL_BEARER_FILE'),
    ],
    'enabled' => env('ANDY_SEO_SSO_ENABLED', false),
    'transport_verified' => env('ANDY_SEO_SSO_TRANSPORT_VERIFIED', false),
    'public_origin' => env('ANDY_SEO_SSO_PUBLIC_ORIGIN', 'https://seo.beyourlover.com'),
    'upstream_origin' => env('ANDY_SEO_SSO_UPSTREAM_ORIGIN'),
    'hmac_key' => env('ANDY_SEO_SSO_HMAC_KEY'),
    'cache_store' => env('ANDY_SEO_SSO_CACHE_STORE', 'redis'),
];
