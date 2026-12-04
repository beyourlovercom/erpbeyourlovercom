<?php

namespace App\Modules\Backup\Experience\Controllers;

use App\Modules\Backup\Application\DatabaseLifecycleHealth;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class DatabaseLifecycleController
{
    public function __invoke(Request $request, DatabaseLifecycleHealth $health): Response
    {
        abort_unless($request->user()?->can('system.permissions.manage'), 403);

        return Inertia::render('Settings/DatabaseHealth', ['health' => $health->snapshot()]);
    }
}
