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
        $w = DealerAccountAccess::workspace($request->user());
        abort_unless($w, 403);
        $prefix = 'orders.collaboration.'.$w['key'];
        $allowed = ['', 'order', 'import', 'preview', 'confirm', 'template', 'price', 'inventory', 'accounting', 'accounting.export', 'export', 'edit', 'update', 'woo.list', 'woo.sync', 'woo.decision', 'settings', 'woo.configure', 'woo.test'];
        if ($w['key'] === 'cy' && str_starts_with((string) $name, 'orders.collaboration.cy.woo.')) {
            abort(403);
        }
        if ($w['key'] === 'cy' && in_array($name, ['orders.collaboration.cy.lingxing.configure', 'orders.collaboration.cy.lingxing.test'], true)) {
            return $next($request);
        }
        if ($w['key'] === 'mtzn') {
            $allowed[] = 'guide';
        }
        if (in_array($name, array_map(fn ($suffix) => $prefix.($suffix === '' ? '' : '.'.$suffix), $allowed), true)) {
            return $next($request);
        }
        $grid = $w['key'] === 'cy' ? 'chunyi' : $w['key'];
        if ($request->is('ui/preferences/grid.orders.'.$grid.'.external.v1') && in_array($request->method(), ['GET', 'PUT'], true)) {
            return $next($request);
        }
        abort(403);
    }
}
