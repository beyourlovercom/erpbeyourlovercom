<?php

return [
    // Explicit release gate; not enabled by merely deploying the schema.
    'enabled' => (bool) env('ERP_RESTOCK_GAP_ENABLED', false),
    'forecast_days' => 50,
];
