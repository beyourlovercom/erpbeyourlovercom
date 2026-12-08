<?php

return [
    'canonical_import_enabled' => filter_var(env('KOL_CANONICAL_IMPORT_ENABLED', false), FILTER_VALIDATE_BOOL),
    'affiliate_binding_activation_enabled' => filter_var(env('KOL_AFFILIATE_BINDING_ACTIVATION_ENABLED', false), FILTER_VALIDATE_BOOL),
    'woo_email_management' => [
        'enabled' => env('KOL_WOO_EMAIL_MANAGEMENT_ENABLED', false),
        'test_recipient' => env('KOL_WOO_EMAIL_TEST_RECIPIENT'),
    ],
    'email_center' => [
        'enabled' => env('KOL_EMAIL_CENTER_ENABLED', false),
        'key' => env('KOL_EMAIL_CENTER_KEY'),
        'secret_store' => env('KOL_EMAIL_CENTER_SECRET_STORE', 'redis'),
    ],
    'create_auto_provision' => [
        'local_first' => env('KOL_CREATE_LOCAL_FIRST_ENABLED', false),
        'native_welcome' => env('KOL_CREATE_NATIVE_WELCOME', false),
        'coupon_discount_type' => env('KOL_CREATE_COUPON_DISCOUNT_TYPE', 'percent'),
        'coupon_amount' => env('KOL_CREATE_COUPON_AMOUNT', '20'),
        'coupon_expiry' => env('KOL_CREATE_COUPON_EXPIRY'),
    ],
];
