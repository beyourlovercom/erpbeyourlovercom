<?php

return [
    'driver' => env('ERP_BLOG_WORDPRESS_DRIVER', 'andy_core'),
    'native_url' => env('ERP_BLOG_WORDPRESS_URL', ''),
    'native_username' => env('ERP_BLOG_WORDPRESS_USERNAME', ''),
    'native_application_password' => env('ERP_BLOG_WORDPRESS_APPLICATION_PASSWORD', ''),
    'native_allow_admin' => false, // Owner must explicitly approve the Andy same-account option in the vault.
    'enabled' => filter_var(env('ERP_BLOG_PUBLISHING_ENABLED', false), FILTER_VALIDATE_BOOL),
    // Reuse the previously approved Content Docs OAuth project and credential names.
    'google_client_id' => env('GOOGLE_DOCS_CLIENT_ID', ''),
    'google_client_secret' => env('GOOGLE_DOCS_CLIENT_SECRET', ''),
    'google_refresh_token' => env('GOOGLE_DOCS_REFRESH_TOKEN', ''),
    // Opt in only with a separately approved Drive read-only grant.
    'drive_export_enabled' => filter_var(env('ERP_BLOG_DRIVE_EXPORT_ENABLED', false), FILTER_VALIDATE_BOOL),
    'author_id' => (int) env('ERP_BLOG_WORDPRESS_AUTHOR_ID', 0),
];
