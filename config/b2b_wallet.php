<?php

return [
    'enabled' => filter_var(env('ERP_B2B_WALLET_ENABLED', false), FILTER_VALIDATE_BOOL),
    // A separate release gate. Never enable before every outbound path is verified.
    'dispatch_enabled' => filter_var(env('ERP_B2B_WALLET_DISPATCH_ENABLED', false), FILTER_VALIDATE_BOOL),
    'estimated_freight_cents_per_item' => 1200,
];
