<?php

use App\Modules\Finance\Experience\Controllers\FxSettingsController;
use App\Modules\Finance\Experience\Controllers\BillingManagerController;
use App\Modules\Finance\Experience\Controllers\BillingManagerFinanceController;
use App\Modules\Finance\Experience\Controllers\LogisticsCostController;
use App\Modules\Finance\Experience\Controllers\OrderAnalysisController;
use App\Modules\Finance\Experience\Controllers\ProfitDashboardController;
use App\Modules\Finance\Experience\Controllers\WarehouseBillingController;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth'])->group(function (): void {
    Route::get('/settings/fx', [FxSettingsController::class, 'index'])->middleware('can:system.permissions.manage')->name('settings.fx');
    Route::put('/settings/fx', [FxSettingsController::class, 'update'])->middleware('can:system.permissions.manage')->name('settings.fx.update');
    Route::prefix('/accounting/billing-manager')->group(function (): void {
        Route::get('/',[BillingManagerController::class,'index'])->name('accounting.billing-manager');
        Route::get('/warehouse-trends',[BillingManagerFinanceController::class,'index'])->name('accounting.billing-manager.trends');
        Route::get('/warehouse-trends/export',[BillingManagerFinanceController::class,'export'])->name('accounting.billing-manager.trends.export');
        Route::get('/{warehouse}/{month}/fee-preview',[BillingManagerFinanceController::class,'preview'])->whereNumber('warehouse')->middleware('throttle:6,1,billing-fee-preview');
        Route::post('/{warehouse}/{month}/verify-fees',[BillingManagerFinanceController::class,'verify'])->whereNumber('warehouse')->middleware('throttle:6,1,billing-fee-verify');

        Route::get('/{warehouse}/{month}/order-sync-preview',[BillingManagerFinanceController::class,'syncPreview'])->whereNumber('warehouse')->middleware('throttle:6,1,billing-order-sync-preview');
        Route::post('/{warehouse}/{month}/order-sync',[BillingManagerFinanceController::class,'syncApply'])->whereNumber('warehouse')->middleware('throttle:6,1,billing-order-sync');

        Route::post('/warehouse-trends/refresh-domestic',[BillingManagerFinanceController::class,'refreshDomestic'])->middleware('throttle:2,1,billing-domestic-classification');
        Route::get('/{warehouse}/{month}',[BillingManagerController::class,'detail'])->whereNumber('warehouse');
        Route::post('/{warehouse}/{month}/upload',[BillingManagerController::class,'upload'])->whereNumber('warehouse')->middleware('throttle:10,1,billing-manager-upload');
        Route::post('/{warehouse}/{month}/approve',[BillingManagerController::class,'approve'])->whereNumber('warehouse');
        Route::get('/{warehouse}/{month}/original/{version}',[BillingManagerController::class,'download'])->whereNumber(['warehouse','version']);
    });
    Route::get('/accounting', [ProfitDashboardController::class, 'index'])->middleware('can:accounting.view')->name('accounting.index');
    Route::prefix('/accounting/warehouse-billing')->middleware('can:analysis.view')->group(function () {
        Route::get('/', [WarehouseBillingController::class, 'index'])->name('accounting.warehouse-billing');
        Route::get('/export', [WarehouseBillingController::class, 'export'])->name('accounting.warehouse-billing.export');
        Route::get('/original/{invoice}', [WarehouseBillingController::class, 'original'])->whereNumber('invoice');
        Route::post('/sync', [WarehouseBillingController::class, 'sync'])->middleware('throttle:2,1,warehouse-billing-sync');
        Route::post('/upload', [WarehouseBillingController::class, 'upload'])->middleware('throttle:10,1,warehouse-billing-upload');
    });
    Route::get('/accounting/logistics-cost', [LogisticsCostController::class, 'index'])->middleware('can:analysis.view')->name('accounting.logistics-cost');
    Route::get('/accounting/logistics-cost/trend', [LogisticsCostController::class, 'trend'])->middleware(['can:analysis.view','throttle:6,1,logistics-cost-trend']);
    Route::get('/logistics/cost-bill-upload', [LogisticsCostController::class, 'uploadPage'])->middleware('can:logistics.operate')->name('logistics.cost-bill-upload');
    Route::post('/logistics/cost-bill-upload', [LogisticsCostController::class, 'upload'])->middleware('throttle:10,1,logistics-cost-upload');
    Route::prefix('/accounting/logistics-cost')->middleware(['can:analysis.view','can:accounting.view'])->group(function (): void {
        Route::get('/drafts', [LogisticsCostController::class, 'drafts']);
        Route::post('/publish/{id}', [LogisticsCostController::class, 'publish'])->whereNumber('id');
        Route::post('/refresh-sales', [LogisticsCostController::class, 'refreshSales'])->middleware('throttle:2,1,logistics-cost-sales');
    });
    Route::get('/accounting/order-costs', [OrderAnalysisController::class, 'index'])->middleware('can:analysis.view')->name('accounting.order-costs');
    Route::get('/accounting/order-costs/export', [OrderAnalysisController::class, 'export'])->middleware('can:analysis.view')->name('analysis.export');
    Route::get('/accounting/order-costs/{order}', [OrderAnalysisController::class, 'show'])->middleware('can:analysis.view')->name('analysis.show');
    Route::put('/accounting/order-costs/{order}', [OrderAnalysisController::class, 'update'])->middleware('can:analysis.view')->name('analysis.update');
});
