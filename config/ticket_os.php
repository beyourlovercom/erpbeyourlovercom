<?php

return [
    // Draft workspace stays dark until independent UAT and release approval.
    'mail_integration' => (bool) env('ERP_TICKET_OS_MAIL_INTEGRATION', false),
    'enabled' => (bool) env('ERP_TICKET_OS_ENABLED', false),
    'navigation' => ['key' => 'ticket-os', 'label' => '工单中心', 'emoji' => '🎫', 'path' => '/ticket-os', 'route' => 'ticket-os.index', 'permission' => 'customers.view', 'permissions_all' => ['orders.view'], 'status' => 'in_progress', 'progress' => 40, 'placeholder' => false, 'children' => [
        ['key' => 'ticket-os-all', 'label' => '全部工单', 'path' => '/ticket-os', 'route' => 'ticket-os.index', 'permission' => 'customers.view', 'permissions_all' => ['orders.view'], 'status' => 'in_progress', 'progress' => 40, 'placeholder' => false],
        ['key' => 'ticket-os-mail', 'label' => '邮件收件箱', 'path' => '/ticket-os?view=mail', 'route' => 'ticket-os.index', 'permission' => 'customers.view', 'permissions_all' => ['orders.view'], 'status' => 'in_progress', 'progress' => 40, 'placeholder' => false],
        ['key' => 'ticket-os-quality', 'label' => '产品质量分析', 'path' => '/ticket-os/quality', 'route' => 'ticket-os.quality', 'permission' => 'customers.view', 'permissions_all' => ['orders.view'], 'status' => 'in_progress', 'progress' => 40, 'placeholder' => false],
        ['key' => 'ticket-os-factory-claims', 'label' => '责任与工厂追偿', 'path' => '/ticket-os/claims?kind=factory', 'route' => 'ticket-os.claims.index', 'permission' => 'analysis.view', 'permissions_all' => ['customers.view','orders.view'], 'status' => 'in_progress', 'progress' => 60, 'placeholder' => false],
        ['key' => 'ticket-os-logistics-claims', 'label' => '物流丢件追偿', 'path' => '/ticket-os/claims?kind=logistics', 'route' => 'ticket-os.claims.index', 'permission' => 'analysis.view', 'permissions_all' => ['customers.view','orders.view'], 'status' => 'in_progress', 'progress' => 60, 'placeholder' => false],
        ['key' => 'ticket-os-reports', 'label' => '工单统计与月度对账', 'path' => '/ticket-os/reports', 'route' => 'ticket-os.reports.index', 'permission' => 'customers.view', 'permissions_all' => ['orders.view'], 'status' => 'in_progress', 'progress' => 80, 'placeholder' => false],
        ['key' => 'ticket-os-settings', 'label' => '工单设置', 'path' => '/ticket-os?view=settings', 'route' => 'ticket-os.index', 'permission' => 'customers.view', 'permissions_all' => ['orders.view'], 'status' => 'in_progress', 'progress' => 40, 'placeholder' => false],
    ]],
];
