<?php

return [
    // Explicit isolated pilot only. Production remains disabled until M9.
    'pilot' => env('BYL_MAIL_CENTER_PILOT', false),
    'endpoint' => env('BYL_MAIL_CENTER_ENDPOINT', ''),
    'signing_key' => env('BYL_MAIL_CENTER_SIGNING_KEY', ''),
    'signing_key_file' => env('BYL_MAIL_CENTER_SIGNING_KEY_FILE', ''),
    'transport' => env('BYL_MAIL_CENTER_TRANSPORT', 'loopback'),
    'private_peer' => env('BYL_MAIL_CENTER_PRIVATE_PEER', ''),
    'private_ca' => env('BYL_MAIL_CENTER_PRIVATE_CA', ''),
];
