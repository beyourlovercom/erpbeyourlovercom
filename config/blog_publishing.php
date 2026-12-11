<?php

return [
    'enabled' => filter_var(env('ERP_BLOG_PUBLISHING_ENABLED', false), FILTER_VALIDATE_BOOL),
    'google_service_account_file' => env('ERP_BLOG_GOOGLE_SERVICE_ACCOUNT_FILE', ''),
    'author_id' => (int) env('ERP_BLOG_WORDPRESS_AUTHOR_ID', 0),
];
