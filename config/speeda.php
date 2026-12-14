<?php

return [
    'tracking_endpoint' => env('SPEEDA_TRACKING_ENDPOINT', 'http://1.116.252.239:8082/selectTrack.htm'),
    'tracking_enabled' => env('SPEEDA_TRACKING_ENABLED', false),
    // The carrier has not supplied a working HTTPS endpoint. Explicit approval required.
    'allow_cleartext_tracking' => env('SPEEDA_ALLOW_CLEARTEXT_TRACKING', false),
    'apply_enabled' => env('SPEEDA_TRACKING_APPLY_ENABLED', false),
    'schedule_enabled' => env('SPEEDA_TRACKING_SCHEDULE_ENABLED', false),
];
