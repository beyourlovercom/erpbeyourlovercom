<?php

// The pre-release feature may be enabled only in the expressly isolated
// loopback acceptance environment. Production readiness stays false until release.
$isolatedUat = env('APP_ENV') === 'local'
    && filter_var(env('ALLOCATION_COST_REVIEW_ISOLATED_UAT', false), FILTER_VALIDATE_BOOL)
    && preg_match('~^http://127\.0\.0\.1:[0-9]+$~D', (string) env('APP_URL'))
    && env('DB_DATABASE') === 'cost_review_uat'
    && str_starts_with((string) env('DB_SOCKET'), '/tmp/erp1-cost-review-mysql.');

return [
    'isolated_uat' => (bool) $isolatedUat,
    'integration_ready' => (bool) $isolatedUat,
];
