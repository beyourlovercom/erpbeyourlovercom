<?php

return [
    // Draft workspace stays dark until independent UAT and release approval.
    'enabled' => (bool) env('ERP_TICKET_OS_ENABLED', false),
    'public_ticket_numbers_enabled' => (bool) env('ERP_TICKET_OS_PUBLIC_NUMBER_ENABLED', false),
    'simple_operations_enabled' => (bool) env('ERP_TICKET_OS_SIMPLE_OPERATIONS_ENABLED', false),
    'simple_navigation' => [
        ['key' => 'ticket-os-lost-parcels', 'label' => '物流丢件', 'path' => '/ticket-os/lost-parcels', 'route' => 'ticket-os.lost-parcels.index', 'permission' => 'logistics.view', 'placeholder' => false],
        ['key' => 'ticket-os-reports', 'label' => '工单月报', 'path' => '/ticket-os/reports', 'route' => 'ticket-os.reports.index', 'permission' => 'analysis.view', 'placeholder' => false],
    ],
    'support_mail_integration_enabled' => (bool) env('ERP_TICKET_OS_SUPPORT_MAIL_INTEGRATION_ENABLED', false),
    'support_reply_receipts_enabled' => (bool) env('ERP_TICKET_OS_SUPPORT_REPLY_RECEIPTS_ENABLED', false),
    'navigation' => ['key' => 'ticket-os', 'label' => '工单', 'emoji' => '🎫', 'path' => '/ticket-os', 'route' => 'ticket-os.index', 'permission' => 'customers.view', 'permissions_all' => ['orders.view'], 'status' => 'in_progress', 'progress' => 40, 'placeholder' => false, 'children' => [
        ['key' => 'ticket-os-all', 'label' => '全部工单', 'path' => '/ticket-os', 'route' => 'ticket-os.index', 'permission' => 'customers.view', 'permissions_all' => ['orders.view'], 'status' => 'in_progress', 'progress' => 40, 'placeholder' => false],
        ['key' => 'ticket-os-quality', 'label' => '产品质量分析', 'path' => '/ticket-os/quality', 'route' => 'ticket-os.quality', 'permission' => 'customers.view', 'permissions_all' => ['orders.view'], 'status' => 'in_progress', 'progress' => 40, 'placeholder' => false],
    ]],
];
