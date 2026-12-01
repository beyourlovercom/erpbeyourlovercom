<?php

// The pre-release feature may be enabled only in the expressly isolated
// loopback acceptance environment or expressly authorized Production release.
$isolatedUat = env('APP_ENV') === 'local'
    && filter_var(env('ALLOCATION_COST_REVIEW_ISOLATED_UAT', false), FILTER_VALIDATE_BOOL)
    && preg_match('~^http://127\.0\.0\.1:[0-9]+$~D', (string) env('APP_URL'))
    && env('DB_DATABASE') === 'cost_review_uat'
    && str_starts_with((string) env('DB_SOCKET'), '/tmp/erp1-cost-review-mysql.');

$productionReady = env('APP_ENV') === 'production'
    && filter_var(env('ALLOCATION_COST_REVIEW_PRODUCTION_READY', false), FILTER_VALIDATE_BOOL);

return [
    'isolated_uat' => (bool) $isolatedUat,
    'production_ready' => $productionReady,
    'integration_ready' => (bool) $isolatedUat || $productionReady,
];
