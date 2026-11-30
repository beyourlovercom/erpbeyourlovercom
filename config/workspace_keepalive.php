<?php

return [
    'production_enabled' => (bool) env('ERP_WORKSPACE_KEEPALIVE_PRODUCTION_ENABLED', false),
    'pilot' => (bool) env('ERP_WORKSPACE_KEEPALIVE_PILOT', false),
    'expanded' => (bool) env('ERP_WORKSPACE_KEEPALIVE_EXPANDED', false),
];
