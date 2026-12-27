<?php

return [
    // Never activate before private network/authentication/site ACL and
    // revocation acceptance. This does not switch /ana away from its fallback.
    'enabled' => env('ANALYTICS_NATIVE_ENABLED', false),
    'private_access_verified' => env('ANALYTICS_NATIVE_PRIVATE_ACCESS_VERIFIED', false),
    'origin' => env('ANALYTICS_NATIVE_ORIGIN'),
];
