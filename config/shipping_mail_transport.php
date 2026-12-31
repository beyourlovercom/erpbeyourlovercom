<?php

return [
    // Independent private provider. Never inherit the manual Mail Center sender.
    'enabled' => env('BYL_MAIL_SHIPPING_TRANSPORT_ENABLED', false),
    'endpoint' => env('BYL_MAIL_SHIPPING_ENDPOINT', ''),
    'private_peer' => env('BYL_MAIL_SHIPPING_PEER', ''),
    'private_ca' => env('BYL_MAIL_SHIPPING_CA', ''),
    'signing_key_file' => env('BYL_MAIL_SHIPPING_KEY_FILE', ''),
];
