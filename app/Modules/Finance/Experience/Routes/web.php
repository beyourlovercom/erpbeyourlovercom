<?php

use App\Modules\Finance\Experience\Controllers\FxSettingsController;
use App\Modules\Finance\Experience\Controllers\OrderAnalysisController;
use App\Modules\Finance\Experience\Controllers\ProfitDashboardController;
use App\Modules\Finance\Experience\Controllers\WarehouseBillingController;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth'])->group(function (): void {
    Route::get('/settings/fx', [FxSettingsController::class, 'index'])->middleware('can:system.permissions.manage')->name('settings.fx');
    Route::put('/settings/fx', [FxSettingsController::class, 'update'])->middleware('can:system.permissions.manage')->name('settings.fx.update');
    Route::get('/accounting', [ProfitDashboardController::class, 'index'])->middleware('can:accounting.view')->name('accounting.index');
    Route::prefix('/accounting/warehouse-billing')->middleware('can:analysis.view')->group(function () {
        Route::get('/', [WarehouseBillingController::class, 'index'])->name('accounting.warehouse-billing');
        Route::get('/export', [WarehouseBillingController::class, 'export'])->name('accounting.warehouse-billing.export');
        Route::get('/original/{invoice}', [WarehouseBillingController::class, 'original'])->whereNumber('invoice');
        Route::post('/sync', [WarehouseBillingController::class, 'sync'])->middleware('throttle:2,1,warehouse-billing-sync');
        Route::post('/upload', [WarehouseBillingController::class, 'upload'])->middleware('throttle:10,1,warehouse-billing-upload');
    });
    Route::get('/accounting/order-costs', [OrderAnalysisController::class, 'index'])->middleware('can:analysis.view')->name('accounting.order-costs');
    Route::get('/accounting/order-costs/export', [OrderAnalysisController::class, 'export'])->middleware('can:analysis.view')->name('analysis.export');
    Route::get('/accounting/order-costs/{order}', [OrderAnalysisController::class, 'show'])->middleware('can:analysis.view')->name('analysis.show');
    Route::put('/accounting/order-costs/{order}', [OrderAnalysisController::class, 'update'])->middleware('can:analysis.view')->name('analysis.update');
});
