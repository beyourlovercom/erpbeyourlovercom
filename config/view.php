<?php

// An immutable release can opt into a private, precompiled view directory.
// The normal shared-storage location remains the default for all other hosts.
$releaseViews = base_path('bootstrap/cache/views');

return [
    'paths' => [
        resource_path('views'),
    ],
    'compiled' => env(
        'VIEW_COMPILED_PATH',
        is_dir($releaseViews) ? $releaseViews : realpath(storage_path('framework/views'))
    ),
];
