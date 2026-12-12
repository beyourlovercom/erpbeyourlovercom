<?php

use App\Modules\Inventory\Experience\Controllers\InventoryController;
use App\Modules\Inventory\Experience\Controllers\InventorySyncController;
use App\Modules\Inventory\Experience\Controllers\WarehouseOverdueInventoryController;
use App\Modules\Inventory\Experience\Controllers\MorePlusInventorySyncController;
use App\Modules\Inventory\Experience\Controllers\WarehouseController;
use App\Modules\Inventory\Experience\Controllers\HistoricalBillReviewController;
use App\Modules\Inventory\Experience\Controllers\WarehouseBillBatchImportController;
use App\Modules\Inventory\Experience\Controllers\PackagingMeasurementController;
use App\Modules\Inventory\Experience\Controllers\BlueLabelWorkerController;
use App\Modules\Inventory\Experience\Middleware\RequireBlueLabelWorkerToken;
use Illuminate\Support\Facades\Route;

Route::middleware(['web','auth'])->group(function (): void {
    Route::get('/inventory/packaging/media/{media}', [PackagingMeasurementController::class, 'media'])->whereNumber('media')->name('inventory.packaging.media');
    Route::get('/inventory/packaging', [PackagingMeasurementController::class, 'index'])->name('inventory.packaging.index');
    Route::get('/inventory/packaging/create', [PackagingMeasurementController::class, 'create'])->name('inventory.packaging.create');
    Route::get('/inventory/packaging/{record}/edit', [PackagingMeasurementController::class, 'edit'])->whereNumber('record')->name('inventory.packaging.edit');
    Route::get('/inventory/packaging/{record}', [PackagingMeasurementController::class, 'show'])->whereNumber('record')->name('inventory.packaging.show');
    Route::get('/inventory/product-search',[InventoryController::class,'productSearch'])->name('inventory.product-search');
    Route::get('/inventory/packaging/product/{product}/guide', [PackagingMeasurementController::class, 'productGuide'])->whereNumber('product')->name('inventory.packaging.product-guide');
});

Route::middleware(['web','auth','can:inventory.packaging.submit'])->group(function (): void {
    Route::post('/inventory/packaging/product/{product}/upgrade',[PackagingMeasurementController::class,'startUpgrade'])->whereNumber('product')->name('inventory.packaging.upgrade');
    Route::post('/inventory/packaging', [PackagingMeasurementController::class, 'store'])->name('inventory.packaging.store');
    Route::patch('/inventory/packaging/{record}', [PackagingMeasurementController::class, 'update'])->whereNumber('record')->name('inventory.packaging.update');
    Route::post('/inventory/packaging/{record}/resubmit', [PackagingMeasurementController::class, 'resubmit'])->whereNumber('record')->name('inventory.packaging.resubmit');
    Route::post('/inventory/packaging/{record}/submit', [PackagingMeasurementController::class, 'submit'])->whereNumber('record')->name('inventory.packaging.submit');
    Route::post('/inventory/packaging/{record}/media', [PackagingMeasurementController::class, 'upload'])->whereNumber('record')->name('inventory.packaging.media.store');
    Route::delete('/inventory/packaging/media/{media}', [PackagingMeasurementController::class, 'removeMedia'])->whereNumber('media')->name('inventory.packaging.media.destroy');
});

Route::middleware(['web','auth','can:inventory.packaging.review'])->group(function (): void {
    Route::get('/inventory/packaging/{record}/upgrade-quote',[PackagingMeasurementController::class,'upgradeQuote'])->whereNumber('record')->name('inventory.packaging.upgrade-quote');
    Route::post('/inventory/packaging/{record}/review', [PackagingMeasurementController::class, 'review'])->whereNumber('record')->name('inventory.packaging.review');
    Route::post('/inventory/packaging/{record}/adopt-standard', [PackagingMeasurementController::class, 'adoptStandard'])->whereNumber('record')->name('inventory.packaging.adopt-standard');
});

Route::middleware(['web','auth','can:inventory.view'])->group(function (): void {
    Route::get('/inventory',[InventoryController::class,'dashboard'])->name('shell.inventory');
    Route::get('/inventory/list',[InventoryController::class,'warehouses'])->name('inventory.list');
    Route::get('/inventory/products',[InventoryController::class,'products'])->name('inventory.products');
    Route::post('/inventory/products/{product}/rate-preview',[InventoryController::class,'previewProductRate'])->whereNumber('product')->middleware('throttle:100,1,erp-inventory:product-rate-preview:')->name('inventory.products.rate-preview');
    Route::get('/inventory/products/export-logistics',[InventoryController::class,'exportProductLogistics'])->name('inventory.products.export-logistics');
    Route::get('/inventory/overdue',[WarehouseOverdueInventoryController::class,'index'])->name('inventory.overdue');
    Route::get('/inventory/overdue/export',[WarehouseOverdueInventoryController::class,'export'])->name('inventory.overdue.export');
    Route::get('/inventory/warehouses',fn()=>redirect()->route('inventory.list'))->name('inventory.warehouses');
    Route::get('/inventory/restock-gaps',[\App\Modules\Inventory\Experience\Controllers\RestockGapController::class,'index'])->name('inventory.restock-gaps');
    Route::get('/inventory/{warehouse}',[WarehouseController::class,'show'])->where('warehouse','^(?!add$|list$|overdue$|products$|product-search$|warehouses$|sync$)[^/]+$')->name('inventory.warehouse.show');
});

Route::middleware(['web','auth','can:inventory.warehouses.manage'])->group(function (): void {
    Route::get('/inventory/add',[WarehouseController::class,'create'])->name('inventory.add');
    Route::post('/inventory',[WarehouseController::class,'store'])->name('inventory.store');
    Route::patch('/inventory/{warehouse}',[WarehouseController::class,'update'])->name('inventory.warehouse.update');
    Route::patch('/inventory/{warehouse}/billing',[WarehouseController::class,'billing'])->name('inventory.warehouse.billing');
    Route::patch('/inventory/{warehouse}/regions',[WarehouseController::class,'regions'])->name('inventory.warehouse.regions');
    Route::post('/inventory/{warehouse}/costs',[WarehouseController::class,'addCost'])->name('inventory.warehouse.costs.store');
    Route::delete('/inventory/{warehouse}/costs/{cost}',[WarehouseController::class,'removeCost'])->whereNumber('cost')->name('inventory.warehouse.costs.destroy');
    Route::post('/inventory/{warehouse}/costs/batch-import/preview',[WarehouseBillBatchImportController::class,'preview'])->name('inventory.warehouse.costs.batch-import.preview');
    Route::post('/inventory/{warehouse}/costs/batch-import/apply',[WarehouseBillBatchImportController::class,'apply'])->name('inventory.warehouse.costs.batch-import.apply');
    Route::get('/inventory/{warehouse}/costs/historical-review',[HistoricalBillReviewController::class,'index'])->middleware('can:analysis.view')->name('inventory.warehouse.costs.historical-review');
    Route::post('/inventory/{warehouse}/costs/historical-review/preview',[HistoricalBillReviewController::class,'preview'])->middleware('can:analysis.view')->name('inventory.warehouse.costs.historical-review.preview');
    Route::post('/inventory/{warehouse}/costs/historical-review/apply',[HistoricalBillReviewController::class,'apply'])->middleware('can:analysis.view')->name('inventory.warehouse.costs.historical-review.apply');
    Route::post('/inventory/{warehouse}/costs/historical-review/shipments/preview',[HistoricalBillReviewController::class,'shipmentPreview'])->middleware('can:analysis.view')->name('inventory.warehouse.costs.historical-review.shipments.preview');
    Route::post('/inventory/{warehouse}/costs/historical-review/shipments/apply',[HistoricalBillReviewController::class,'shipmentApply'])->middleware('can:analysis.view')->name('inventory.warehouse.costs.historical-review.shipments.apply');
    Route::post('/inventory/{warehouse}/costs/import/preview',[WarehouseController::class,'previewBillImport'])->name('inventory.warehouse.costs.import.preview');
    Route::post('/inventory/{warehouse}/costs/import/apply',[WarehouseController::class,'applyBillImport'])->name('inventory.warehouse.costs.import.apply');
    Route::post('/inventory/{warehouse}/costs/reconciliation/{batch}/preview',[WarehouseController::class,'previewBillReconciliation'])->whereNumber('batch')->name('inventory.warehouse.costs.reconciliation.preview');
    Route::post('/inventory/{warehouse}/costs/reconciliation/{batch}/apply',[WarehouseController::class,'applyBillReconciliation'])->whereNumber('batch')->name('inventory.warehouse.costs.reconciliation.apply');
});

Route::middleware(['web','auth','can:inventory.overdue.manage'])->group(function (): void {
    Route::patch('/inventory/overdue/exclusions/{product}',[WarehouseOverdueInventoryController::class,'setExcluded'])->whereNumber('product')->name('inventory.overdue.exclusions.update');
});

Route::middleware(['web','auth','can:inventory.operate'])->group(function (): void {
    Route::post('/inventory/restock-gaps/refresh',[\App\Modules\Inventory\Experience\Controllers\RestockGapController::class,'refresh'])->middleware('can:inventory.view')->name('inventory.restock-gaps.refresh');
    Route::post('/inventory/restock-gaps/eta',[\App\Modules\Inventory\Experience\Controllers\RestockGapController::class,'eta'])->middleware('can:inventory.view')->name('inventory.restock-gaps.eta');
    Route::post('/inventory/restock-gaps/{case}/acknowledge',[\App\Modules\Inventory\Experience\Controllers\RestockGapController::class,'acknowledge'])->whereNumber('case')->middleware('can:inventory.view')->name('inventory.restock-gaps.acknowledge');
    Route::post('/inventory/{warehouse}/provider-stock/sync',[MorePlusInventorySyncController::class,'sync'])->name('inventory.moreplus-stock.sync');
    Route::post('/inventory/{warehouse}/provider-stock/preview',[MorePlusInventorySyncController::class,'preview'])->name('inventory.moreplus-stock.preview');
    Route::post('/inventory/{warehouse}/provider-stock/apply',[MorePlusInventorySyncController::class,'apply'])->name('inventory.moreplus-stock.apply');
    Route::post('/inventory/{warehouse}/stock',[WarehouseController::class,'saveInventory'])->name('inventory.stock.store');
    Route::post('/inventory/{warehouse}/stock/add',[WarehouseController::class,'addInventory'])->name('inventory.stock.add');
    Route::patch('/inventory/{warehouse}/stock/{inventory}',[WarehouseController::class,'updateInventory'])->name('inventory.stock.update');
    Route::patch('/inventory/{warehouse}/stock/{inventory}/factory-demand',[WarehouseController::class,'saveFactoryDemand'])->whereNumber('inventory')->name('inventory.factory-demand.update');
    Route::delete('/inventory/{warehouse}/stock/{inventory}',[WarehouseController::class,'removeInventory'])->whereNumber('inventory')->name('inventory.stock.remove');
    Route::patch('/inventory/{warehouse}/stock/{inventory}/cell',[WarehouseController::class,'updateInventoryCell'])->name('inventory.stock.cell.update');
    Route::patch('/inventory/{warehouse}/inbound/{batch}/advance',[WarehouseController::class,'advanceInbound'])->whereNumber('batch')->name('inventory.inbound.advance');
    Route::patch('/inventory/{warehouse}/inbound/{batch}/items/{item}/review',[WarehouseController::class,'reviewInboundItem'])->whereNumber('batch')->whereNumber('item')->name('inventory.inbound.item.review');
    Route::patch('/inventory/{warehouse}/restock-supplement',[WarehouseController::class,'saveRestockSupplement'])->name('inventory.restock.supplement');
    Route::post('/inventory/{warehouse}/restock-plans/confirm',[WarehouseController::class,'confirmRestockPlan'])->name('inventory.restock.plan.confirm');
    Route::post('/inventory/{warehouse}/restock-plans/{plan}/blue-label-jobs',[WarehouseController::class,'requestRestockBlueLabels'])->whereNumber('plan')->name('inventory.restock.blue-label-job.store');
    Route::get('/inventory/{warehouse}/restock-plans/{plan}/blue-label-jobs/{job}/download/{artifact}',[WarehouseController::class,'downloadRestockDocument'])
        ->whereNumber('plan')->whereNumber('job')->whereIn('artifact',['pi','package'])
        ->name('inventory.restock.blue-label-job.download');
    Route::post('/inventory/{warehouse}/clearance',[WarehouseController::class,'addClearance'])->name('inventory.clearance.store');
    Route::patch('/inventory/{warehouse}/clearance/{clearance}',[WarehouseController::class,'updateClearance'])->whereNumber('clearance')->name('inventory.clearance.update');
    Route::delete('/inventory/{warehouse}/clearance/{clearance}',[WarehouseController::class,'removeClearance'])->whereNumber('clearance')->name('inventory.clearance.destroy');
    Route::get('/inventory/sync',[InventorySyncController::class,'index'])->name('inventory.sync');
    Route::post('/inventory/sync/factory-native/preview',[InventorySyncController::class,'previewFactory'])->name('inventory.sync.factory-native.preview');
    Route::post('/inventory/sync/factory-native',[InventorySyncController::class,'importFactory'])->name('inventory.sync.factory-native');
    Route::post('/inventory/sync/preview',[InventorySyncController::class,'preview'])->name('inventory.sync.preview');
    Route::post('/inventory/sync/{batch}/confirm',[InventorySyncController::class,'confirm'])->whereNumber('batch')->name('inventory.sync.confirm');
    Route::get('/inventory/sync/history',[InventorySyncController::class,'history'])->name('inventory.sync.history');
    Route::get('/inventory/sync/{batch}',[InventorySyncController::class,'show'])->whereNumber('batch')->name('inventory.sync.show');
});

Route::prefix('/api/internal/blue-label-worker')
    ->middleware(RequireBlueLabelWorkerToken::class)
    ->group(function (): void {
        Route::post('/claim', [BlueLabelWorkerController::class, 'claim'])
            ->name('inventory.blue-label-worker.claim');
        Route::post('/jobs/{job}/start', [BlueLabelWorkerController::class, 'start'])
            ->name('inventory.blue-label-worker.start');
        Route::post('/jobs/{job}/heartbeat', [BlueLabelWorkerController::class, 'heartbeat'])
            ->name('inventory.blue-label-worker.heartbeat');
        Route::post('/jobs/{job}/artifacts/{kind}/{labelSku}', [BlueLabelWorkerController::class, 'artifact'])
            ->whereIn('kind', ['btw', 'pdf'])
            ->where('labelSku', '[A-Za-z0-9._-]+')
            ->name('inventory.blue-label-worker.artifact');
        Route::post('/jobs/{job}/complete', [BlueLabelWorkerController::class, 'complete'])
            ->name('inventory.blue-label-worker.complete');
        Route::post('/jobs/{job}/fail', [BlueLabelWorkerController::class, 'fail'])
            ->name('inventory.blue-label-worker.fail');
    });

Route::middleware(['web', 'auth', 'can:inventory.view', 'can:inventory.warehouses.manage'])->group(function (): void {
    Route::get('/inventory/restock-gaps/settings', [\App\Modules\Inventory\Experience\Controllers\RestockGapSettingsController::class, 'index'])->name('inventory.restock-gaps.settings');
    Route::post('/inventory/restock-gaps/settings/preview', [\App\Modules\Inventory\Experience\Controllers\RestockGapSettingsController::class, 'preview'])->name('inventory.restock-gaps.settings.preview');
    Route::post('/inventory/restock-gaps/settings',[\App\Modules\Inventory\Experience\Controllers\RestockGapSettingsController::class, 'save'])->name('inventory.restock-gaps.settings.save');
});
