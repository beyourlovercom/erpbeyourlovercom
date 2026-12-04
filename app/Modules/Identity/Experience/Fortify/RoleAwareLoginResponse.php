<?php

namespace App\Modules\Identity\Experience\Fortify;

use App\Modules\Identity\Application\AuthorizationKeys;
use Laravel\Fortify\Contracts\LoginResponse as LoginResponseContract;
use Laravel\Fortify\Fortify;

final class RoleAwareLoginResponse implements LoginResponseContract
{
    public function toResponse($request)
    {
        if ($request->wantsJson()) {
            return response()->json(['two_factor' => false]);
        }

        $user = $request->user();
        // Explicit intended URLs always win. Only ordinary login resumes an
        // authorized durable work entry; transient editors are never restored.
        if ($user && ! $request->session()->has('url.intended')) {
            $resume = app(\App\Modules\Shell\Application\WorkspacePreference::class)->resume($user);
            if ($resume !== null) return redirect()->to($resume);
        }
        $hasDashboard = $user?->can(AuthorizationKeys::DashboardView->value) ?? false;

        if (! $hasDashboard && $user?->can(AuthorizationKeys::InventoryPackagingSubmit->value)) {
            return redirect()->intended(route('inventory.packaging.index'));
        }

        if (! $hasDashboard && $user?->can(AuthorizationKeys::ProcurementView->value)) {
            return redirect()->intended(route('procurement.index'));
        }

        if (! $hasDashboard && $user?->can('b2b.view')) {
            return redirect()->intended(route('b2b.index'));
        }

        if (! $hasDashboard && $user?->can('b2b.partner.view')) {
            return redirect()->intended(route('b2b.partner'));
        }

        return redirect()->intended(Fortify::redirects('login'));
    }
}
