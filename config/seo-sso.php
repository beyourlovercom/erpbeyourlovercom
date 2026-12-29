<?php

return [
    'enabled' => env('ANDY_SEO_SSO_ENABLED', false),
    'transport_verified' => env('ANDY_SEO_SSO_TRANSPORT_VERIFIED', false),
    'public_origin' => env('ANDY_SEO_SSO_PUBLIC_ORIGIN', 'https://seo.beyourlover.com'),
    'upstream_origin' => env('ANDY_SEO_SSO_UPSTREAM_ORIGIN'),
    'hmac_key' => env('ANDY_SEO_SSO_HMAC_KEY'),
    'static_mirror_directory' => env('ANDY_SEO_SSO_STATIC_MIRROR_DIRECTORY'),
    'static_mirror_manifest_sha256' => env('ANDY_SEO_SSO_STATIC_MIRROR_MANIFEST_SHA256'),
    'cache_store' => env('ANDY_SEO_SSO_CACHE_STORE', 'redis'),
];
