<?php

return [
    'vita_scoped_enabled' => env('ANDY_MAIL_NATIVE_VITA_SCOPED_ENABLED', false),
    'vita_local_sent_enabled' => env('ANDY_MAIL_NATIVE_VITA_LOCAL_SENT_ENABLED', false),
    'vita_source_quote_images_enabled' => env('ANDY_MAIL_NATIVE_VITA_SOURCE_QUOTE_IMAGES_ENABLED', false),
    'send_enabled' => env('ANDY_MAIL_NATIVE_SEND_ENABLED', false),
    'greta_alias_send_enabled' => env('ANDY_MAIL_NATIVE_GRETA_ALIAS_SEND_ENABLED', false),
    'generic_send_enabled' => env('ANDY_MAIL_NATIVE_GENERIC_SEND_ENABLED', false),
    'business_enabled' => env('ANDY_MAIL_NATIVE_BUSINESS_ENABLED', false),
    'enabled' => env('ANDY_MAIL_NATIVE_ENABLED', false),
    'transport_verified' => env('ANDY_MAIL_NATIVE_TRANSPORT_VERIFIED', false),
    'public_origin' => env('ANDY_MAIL_NATIVE_ORIGIN', 'https://mail.beyourlover.com'),
    'cache_store' => env('ANDY_MAIL_NATIVE_CACHE_STORE', 'redis'),
    // Destination-local bindings: login => ['erp_user_id' => immutable ID, 'password_hash' => independent hash].
    'bindings' => json_decode((string) env('ANDY_MAIL_NATIVE_BINDINGS', '{}'), true) ?: [],
];
