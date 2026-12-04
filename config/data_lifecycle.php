<?php

return [
    // Explicit deployment authorization is required before any deletion.
    'apply_enabled' => (bool) env('ERP_DATA_LIFECYCLE_APPLY_ENABLED', false),
    'schedule_enabled' => (bool) env('ERP_DATA_LIFECYCLE_SCHEDULE_ENABLED', true),
    'directory' => env('ERP_DATA_LIFECYCLE_DIRECTORY', storage_path('app/private/data-lifecycle')),
    'mirror_directory' => env('ERP_DATA_LIFECYCLE_MIRROR_DIRECTORY'),
    'batch_limit' => 500,
    'retention' => [
        'audit_records' => 30,
        'sync_run_items' => 30,
        'warehouse_stock_read_events' => 7,
        'shipout_oms_readbacks' => 30,
    ],
];
