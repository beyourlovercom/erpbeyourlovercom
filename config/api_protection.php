<?php

return [
    // Host-local pin, never a role alone. No owner or password is assumed.
    'owner_id' => (int) env('ERP_API_OWNER_ID', 0),
    'owner_email_sha256' => env('ERP_API_OWNER_EMAIL_SHA256', ''),
    'unlock_hash' => env('ERP_API_UNLOCK_PASSWORD_HASH', ''),
    'vault_path' => env('ERP_API_VAULT_PATH', ''),
    'vault_status' => 'not_configured',
    'test_enforce' => false,
];
