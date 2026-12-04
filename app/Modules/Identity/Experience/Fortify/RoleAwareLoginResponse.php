<?php

namespace App\Modules\Identity\Experience\Fortify;

use Laravel\Fortify\Contracts\LoginResponse as LoginResponseContract;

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
        return redirect()->intended(route('dashboard'));
    }
}
