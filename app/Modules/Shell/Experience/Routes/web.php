<?php

use App\Modules\Shell\Application\LegacyErpNavigationPaths;
use App\Modules\Shell\Experience\Controllers\ErpShellController;
use App\Modules\Shell\Experience\Controllers\ShellPlaceholderController;
use App\Modules\Shell\Experience\Controllers\UserUiPreferenceController;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth'])->prefix('/ui/preferences')->name('ui.preferences.')->group(function (): void {
    Route::get('/{namespace}', [UserUiPreferenceController::class, 'show'])
        ->where('namespace', '[A-Za-z0-9._:-]+')->name('show');
    Route::put('/{namespace}', [UserUiPreferenceController::class, 'update'])
        ->where('namespace', '[A-Za-z0-9._:-]+')->name('update');
});

Route::middleware(['web','auth','can:system.permissions.manage'])->group(function (): void {
    Route::get('/setting/api', [\App\Modules\Shell\Experience\Controllers\ApiProtectionController::class,'index'])->name('settings.api');
    Route::get('/settings/api', fn () => redirect()->route('settings.api'));
    Route::post('/setting/api/initialize', [\App\Modules\Shell\Experience\Controllers\ApiProtectionController::class,'initialize'])->middleware('throttle:5,1');
    Route::put('/setting/api/environment/{scope}', [\App\Modules\Shell\Experience\Controllers\ApiProtectionController::class,'updateEnvironment'])->where('scope','[a-z0-9-]+')->middleware('throttle:10,1');
    Route::post('/setting/api/wordpress-rest/test', [\App\Modules\Shell\Experience\Controllers\ApiProtectionController::class,'testWordPressRest'])->middleware('throttle:5,1,wordpress-rest-test:');
    Route::post('/setting/api/unlock', [\App\Modules\Shell\Experience\Controllers\ApiProtectionController::class,'unlock'])->middleware('throttle:10,1');
    Route::put('/setting/api/andy-core', [\App\Modules\Shell\Experience\Controllers\ApiProtectionController::class,'updateWordPress'])->middleware('throttle:10,1');
    Route::put('/setting/api/warehouse/{id}', [\App\Modules\Shell\Experience\Controllers\ApiProtectionController::class,'updateWarehouse'])->whereNumber('id')->middleware('throttle:10,1');
});

$legacyPaths = app(LegacyErpNavigationPaths::class);
$formalPaths = collect(config('erp_shell_navigation'))->pluck('path')->map($legacyPaths->normalize(...))->all();
$implementedPaths = [
    '/orders', '/customers/orders', '/customers/orders/create', '/kol/orders', '/kol/orders/create',
    '/dashboard', '/logistics', '/sync', '/kol', '/products', '/accounting', '/accounting/order-costs', '/settings/users', '/settings/roles-permissions',
    '/inventory', '/inventory/warehouses', '/guides', '/guides/videos', '/guides/manuals', '/settings', '/settings/emails', '/marketing/emails', '/settings/statuses', '/settings/changelog',
    '/customers', '/purchase',
    '/logistics/wait-stock', '/logistics/awaiting-tracking', '/logistics/in-transit', '/logistics/exceptions',
];

foreach (collect(config('erp_shell_navigation'))->reject(fn (array $module): bool => in_array($module['path'], $implementedPaths, true)) as $module) {
    Route::middleware(['web', 'auth'])->get($module['path'], ShellPlaceholderController::class)
        ->defaults('module', $module)
        ->name($module['route']);
}

Route::middleware(['web', 'auth', 'can:prototype.view'])->group(function () use ($formalPaths, $legacyPaths, $implementedPaths): void {
    foreach (config('erp_navigation') as $module => $definition) {
        $register = function (array $items) use (&$register, $module, $formalPaths, $legacyPaths, $implementedPaths): void {
            foreach ($items as $key => $item) {
                if (in_array($item['path'] ?? null, $implementedPaths, true) || ($module === 'logistics' && $key === 'pending')) {
                    continue;
                }
                if (! empty($item['path']) && ! in_array($legacyPaths->normalize($item['path']), $formalPaths, true)) {
                    Route::get($item['path'], [ErpShellController::class, 'show'])->defaults('module', $module)->name($module.'.'.$key);
                }
                if (! empty($item['children'])) {
                    $register($item['children']);
                }
            }
        };
        $register($definition['children']);
    }
});
