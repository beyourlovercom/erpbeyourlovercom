<?php

return [
    'enabled' => filter_var(env('ERP_BLOG_PUBLISHING_ENABLED', false), FILTER_VALIDATE_BOOL),
    // Reuse the previously approved Content Docs OAuth project and credential names.
    'google_client_id' => env('GOOGLE_DOCS_CLIENT_ID', ''),
    'google_client_secret' => env('GOOGLE_DOCS_CLIENT_SECRET', ''),
    'google_refresh_token' => env('GOOGLE_DOCS_REFRESH_TOKEN', ''),
    // Opt in only with a separately approved Drive read-only grant.
    'drive_export_enabled' => filter_var(env('ERP_BLOG_DRIVE_EXPORT_ENABLED', false), FILTER_VALIDATE_BOOL),
    'author_id' => (int) env('ERP_BLOG_WORDPRESS_AUTHOR_ID', 0),
];
