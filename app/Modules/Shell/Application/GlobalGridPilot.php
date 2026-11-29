<?php

namespace App\Modules\Shell\Application;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

final class GlobalGridPilot
{
    public static function available(): bool
    {
        // Explicit release flag enables the verified shared read grids for authenticated staff.
        // Without it, preserve the original owner-only opt-in. Mutation gates are independent.
        return app()->environment(['local', 'testing', 'development'])
            || (app()->environment('production') && (Auth::id() === 1
                || (Auth::id() !== null && config('order_field_registry.production_enabled') === true)));
    }

    public static function enabled(Request $request): bool
    {
        if (! self::available()) return false;
        if (app()->environment('production') && config('order_field_registry.production_enabled') === true) {
            return in_array($request->query('global_grid'), [null, '1'], true);
        }
        return $request->query('global_grid') === '1';
    }
}
