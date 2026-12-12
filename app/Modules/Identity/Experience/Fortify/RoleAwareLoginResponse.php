<?php

namespace App\Modules\Identity\Experience\Fortify;

use App\Modules\Identity\Application\DealerAccountAccess;
use App\Modules\Shell\Application\WorkspacePreference;
use Laravel\Fortify\Contracts\LoginResponse as LoginResponseContract;

final class RoleAwareLoginResponse implements LoginResponseContract
{
    public function toResponse($request)
    {
        if (DealerAccountAccess::external($request->user())) {
            $request->session()->forget('url.intended');

            return $request->wantsJson() ? response()->json(['two_factor' => false, 'redirect' => DealerAccountAccess::landing($request->user())]) : redirect()->to(DealerAccountAccess::landing($request->user()));
        }
        if ($request->wantsJson()) {
            return response()->json(['two_factor' => false]);
        }

        $user = $request->user();
        // Explicit intended URLs always win. Only ordinary login resumes an
        // authorized durable work entry; transient editors are never restored.
        if ($user && ! $request->session()->has('url.intended')) {
            $resume = app(WorkspacePreference::class)->resume($user);
            if ($resume !== null) {
                return redirect()->to($resume);
            }
        }

        return redirect()->intended(route('dashboard'));
    }
}
