<?php

return [
    // Enable only after the generic 007 MIME worker has the matching CID contract.
    'inline_images_enabled' => env('BYL_MAIL_INLINE_IMAGES_ENABLED', false),
    'conversation_enabled' => env('BYL_MAIL_CONVERSATION_ENABLED', false),
    'customer_communication_enabled' => env('BYL_MAIL_CUSTOMER_COMMUNICATION_ENABLED', false),
    'read_sync' => [
        'enabled' => env('BYL_MAIL_READ_SYNC_ENABLED', false),
        'historical_enabled' => env('BYL_MAIL_READ_SYNC_HISTORY_ENABLED', false),
        'key' => env('BYL_MAIL_READ_SYNC_KEY', ''),
    ],
    'hot_cache' => [
        'enabled' => env('BYL_MAIL_CENTER_HOT_CACHE_ENABLED', false),
        'warm_enabled' => env('BYL_MAIL_CENTER_HOT_CACHE_WARM_ENABLED', false),
        'store' => env('BYL_MAIL_CENTER_HOT_CACHE_STORE', 'mail_hot'),
    ],
    'greta_compose_enabled' => env('BYL_MAIL_CENTER_GRETA_COMPOSE_ENABLED', false),
    'greta_manual_share_enabled' => env('BYL_MAIL_CENTER_GRETA_MANUAL_SHARE_ENABLED', false),
    'greta_alias_enabled' => env('BYL_MAIL_CENTER_GRETA_ALIAS_ENABLED', false),
    'greta_alias_user_id' => env('BYL_MAIL_CENTER_GRETA_ALIAS_USER_ID', ''),
    // Independent deployment gate. Never inherit enablement from authentication.
    'support_workspace' => env('BYL_MAIL_CENTER_SUPPORT_WORKSPACE', false),
    'support_read' => [
        'admin_actor' => env('BYL_MAIL_CENTER_SUPPORT_READ_ADMIN_ACTOR', ''),
        'endpoint' => env('BYL_MAIL_CENTER_SUPPORT_READ_ENDPOINT', ''),
        'private_peer' => env('BYL_MAIL_CENTER_SUPPORT_READ_PEER', ''),
        'private_ca' => env('BYL_MAIL_CENTER_SUPPORT_READ_CA', ''),
        'signing_key_file' => env('BYL_MAIL_CENTER_SUPPORT_READ_KEY_FILE', ''),
    ],
    'support_sender' => [
        'enabled' => env('BYL_MAIL_CENTER_SUPPORT_SENDER_ENABLED', false),
        'endpoint' => env('BYL_MAIL_CENTER_SUPPORT_SENDER_ENDPOINT', ''),
        'private_peer' => env('BYL_MAIL_CENTER_SUPPORT_SENDER_PEER', ''),
        'private_ca' => env('BYL_MAIL_CENTER_SUPPORT_SENDER_CA', ''),
        'signing_key_file' => env('BYL_MAIL_CENTER_SUPPORT_SENDER_KEY_FILE', ''),
    ],
    'workspace_mailbox' => env('BYL_MAIL_CENTER_WORKSPACE_MAILBOX', ''),
    'pilot' => env('BYL_MAIL_CENTER_PILOT', false),
    'workspace_pilot' => env('BYL_MAIL_CENTER_WORKSPACE_PILOT', false),
    'production_settings' => env('BYL_MAIL_CENTER_PRODUCTION_SETTINGS', false),
    'production_actor' => env('BYL_MAIL_CENTER_PRODUCTION_ACTOR', ''),
    'production_address' => env('BYL_MAIL_CENTER_PRODUCTION_ADDRESS', ''),
    'endpoint' => env('BYL_MAIL_CENTER_ENDPOINT', ''),
    'signing_key' => env('BYL_MAIL_CENTER_SIGNING_KEY', ''),
    'signing_key_file' => env('BYL_MAIL_CENTER_SIGNING_KEY_FILE', ''),
    'transport' => env('BYL_MAIL_CENTER_TRANSPORT', 'loopback'),
    'private_peer' => env('BYL_MAIL_CENTER_PRIVATE_PEER', ''),
    'private_ca' => env('BYL_MAIL_CENTER_PRIVATE_CA', ''),
];
