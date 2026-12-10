<?php

return [
    // Explicit R8 rollout gate; no production API jobs or writes by default.
    'moreplus_sync_enabled' => filter_var(env('ERP_MOREPLUS_BILLING_SYNC_ENABLED', false), FILTER_VALIDATE_BOOL),
    'schedule_enabled' => filter_var(env('ERP_MOREPLUS_BILLING_SCHEDULE_ENABLED', false), FILTER_VALIDATE_BOOL),
    // Based on existing USD MorePlus invoices, not a currency field in OMS.
    'moreplus_currency' => 'USD',
];
