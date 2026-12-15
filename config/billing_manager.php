<?php
return [
    // Enable only after Core UAT, old writers and permission rollout are explicitly accepted.
    'enabled'=>env('ERP_BILLING_MANAGER_ENABLED',false),
    'finance_enabled'=>env('ERP_BILLING_MANAGER_FINANCE_ENABLED',false),
    'codes'=>['FACTORY','US-LA','US-NY','US-SM','DE','CA'],
];
