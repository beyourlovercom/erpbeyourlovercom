<?php

return ['company_id' => (int) env('ERP_CHUNYI_COMPANY_ID', 1), 'enabled' => filter_var(env('ERP_CHUNYI_WORKSPACE_ENABLED', false), FILTER_VALIDATE_BOOL)];
