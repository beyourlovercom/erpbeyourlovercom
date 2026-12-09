<?php

namespace App\Modules\Customers\Experience\Controllers;

use App\Modules\Customers\Application\CustomerSubscriberProjection;
use App\Modules\Customers\Application\CustomerMonthlyMetrics;
use App\Modules\Support\Application\CustomerSupportProjection;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class CustomerDashboardController
{
    public function __construct(private readonly CustomerSubscriberProjection $subscriberProjection, private readonly CustomerSupportProjection $supportProjection, private readonly CustomerMonthlyMetrics $monthlyMetrics) {}

    public function __invoke(Request $request): Response
    {
        $monthlyMetrics = $this->monthlyMetrics->snapshot();

        return Inertia::render('Customers/Dashboard', [
            'metrics' => [
                ...$monthlyMetrics,
                'subscriber_identity_links' => $this->subscriberProjection->identityLinkCount(),
                'pending_support_tickets' => $this->supportProjection->pendingCount(),
            ],
            'canOperate' => (bool) $request->user()?->hasPermission('customers.operate'),
            'canViewOrders' => (bool) $request->user()?->hasPermission('orders.view'),
            'canImport' => (bool) ($request->user()?->hasPermission('customers.import') && $request->user()?->hasPermission('system.permissions.manage')),
            'canExport' => (bool) ($request->user()?->hasPermission('customers.export') && $request->user()?->hasPermission('system.permissions.manage')),
        ]);
    }
}
