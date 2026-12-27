<?php

use App\Modules\Identity\Application\DealerAccountAccess;
use App\Modules\Identity\Experience\Controllers\AuthController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::middleware('web')->group(function (): void {
    Route::get('/', [AuthController::class, 'root'])->name('root');
    Route::get('/login', [AuthController::class, 'login'])->middleware('guest')->name('login');
});

Route::middleware(['web', 'auth'])->get('/dealer/workspace', function (Request $r) {
    abort_unless(DealerAccountAccess::external($r->user()), 403);

    return Inertia::render('Identity/DealerPending');
})->name('dealer.workspace.pending');

Route::post('/internal/andy-app-access/check', \App\Modules\Identity\Experience\Controllers\AndyAppAccessController::class)
    ->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class)
    ->middleware('throttle:240,1,andy-app-access')
    ->name('andy-app-access.check');
