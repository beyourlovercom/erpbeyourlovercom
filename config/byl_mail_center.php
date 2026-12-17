<?php

return [
    // Independent deployment gate. Never inherit enablement from authentication.
    // Exmail read adapter is separate from the legacy pilot; disabled until server ACL/TLS UAT.
    // Isolated acceptance only; never set on or for the production runtime.
    'exmail_uat_andy_aliases' => env('BYL_EXMAIL_UAT_ANDY_ALIASES', false),
    'exmail_uat_andy_user_id' => env('BYL_EXMAIL_UAT_ANDY_USER_ID'),
    'exmail_read_enabled' => env('BYL_EXMAIL_READ_ENABLED', false),
    'exmail_sources' => [
        'andy' => ['mailbox' => env('BYL_EXMAIL_ANDY_MAILBOX', ''), 'actor' => env('BYL_EXMAIL_ANDY_READ_ACTOR', '')],
        'hiko' => ['mailbox' => env('BYL_EXMAIL_HIKO_MAILBOX', ''), 'actor' => env('BYL_EXMAIL_HIKO_READ_ACTOR', '')],
        'pr' => ['mailbox' => env('BYL_EXMAIL_PR_MAILBOX', ''), 'actor' => env('BYL_EXMAIL_PR_READ_ACTOR', '')],
        'support' => ['mailbox' => env('BYL_EXMAIL_SUPPORT_MAILBOX', ''), 'actor' => env('BYL_EXMAIL_SUPPORT_READ_ACTOR', '')],
        'newsletter' => ['mailbox' => env('BYL_EXMAIL_NEWSLETTER_MAILBOX', ''), 'actor' => env('BYL_EXMAIL_NEWSLETTER_READ_ACTOR', '')],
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
