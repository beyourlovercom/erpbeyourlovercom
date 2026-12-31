<?php

return [
    // Deployment alone never enables notifications. Each activation additionally
    // requires a verified authorized alias, duplicate-channel review and owner setting.
    'enabled' => env('BYL_SHIPPING_EMAIL_ENABLED', false),
    'sender_identity_verified' => env('BYL_SHIPPING_EMAIL_SENDER_VERIFIED', false),
    // Exact independently verified automation profiles; manual mailbox access alone never grants this.
    'verified_senders' => array_values(array_filter(array_map('trim', explode(',', (string) env('BYL_SHIPPING_EMAIL_VERIFIED_SENDERS', ''))))),
    'duplicate_channels_reviewed' => env('BYL_SHIPPING_EMAIL_DUPLICATES_REVIEWED', false),
];
