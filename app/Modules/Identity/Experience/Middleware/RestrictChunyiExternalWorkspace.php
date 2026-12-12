<?php

namespace App\Modules\Identity\Experience\Middleware;

use App\Modules\Identity\Application\DealerAccountAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RestrictChunyiExternalWorkspace
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! DealerAccountAccess::external($request->user())) {
            return $next($request);
        }
        $name = $request->route()?->getName();
        if (in_array($name, ['root', 'dashboard'], true) && $request->isMethod('GET')) {
            return redirect()->to(DealerAccountAccess::landing($request->user()));
        }
        if (in_array($name, ['logout', 'dealer.workspace.pending'], true)) {
            return $next($request);
        }
        abort_unless(DealerAccountAccess::cy($request->user()), 403);
        if (in_array($name, ['orders.collaboration.cy', 'orders.collaboration.cy.order', 'orders.collaboration.cy.import', 'orders.collaboration.cy.preview', 'orders.collaboration.cy.confirm', 'orders.collaboration.cy.template', 'orders.collaboration.cy.price', 'orders.collaboration.cy.inventory', 'orders.collaboration.cy.accounting', 'orders.collaboration.cy.accounting.export', 'orders.collaboration.cy.export', 'orders.collaboration.cy.edit', 'orders.collaboration.cy.update', 'logout'], true)) {
            return $next($request);
        }
        if ($request->is('ui/preferences/grid.orders.chunyi.external.v1') && in_array($request->method(), ['GET', 'PUT'], true)) {
            return $next($request);
        }
        abort(403);
    }
}
