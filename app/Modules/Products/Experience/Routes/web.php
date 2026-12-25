<?php

use App\Modules\Products\Experience\Controllers\MonthlyInventoryCostImportController;
use App\Modules\Products\Experience\Controllers\ProductBarcode69ImportController;
use App\Modules\Products\Experience\Controllers\ProductController;
use App\Modules\Products\Experience\Controllers\ProductTagsController;
use App\Modules\Products\Experience\Controllers\ProductInlineParameterController;
use App\Modules\Products\Experience\Controllers\ProductMaterialNameImportController;
use App\Modules\Products\Experience\Controllers\ProductPackagingProfileController;
use App\Modules\Products\Experience\Controllers\ProductParameterBatchController;
use App\Modules\Products\Experience\Controllers\ProductParameterFactoryController;
use App\Modules\Products\Experience\Controllers\ProductSkuAliasController;
use App\Modules\Products\Experience\Controllers\ProductSkuController;
use App\Modules\Products\Experience\Controllers\ProductWarehouseSkuController;
use App\Modules\Products\Experience\Controllers\ProductWeightEvidenceController;
use App\Modules\Products\Experience\Controllers\ProductDesignDataController;
use App\Modules\Identity\Experience\Middleware\RequireAnyPermission;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth'])->get('/products/packaging/media/{media}', [ProductPackagingProfileController::class, 'media'])->whereNumber('media')->name('products.packaging.media');

// Order creators can select an SKU without full product-module access.
// skuSearch() applies products.view OR orders.create to this endpoint only.
Route::middleware(['web', 'auth'])->get('/products/sku-search', [ProductController::class, 'skuSearch'])->name('products.sku-search');

Route::middleware(['web', 'auth', RequireAnyPermission::class.':products.view,products.design.operate'])->get('/products/weight-evidence', [ProductWeightEvidenceController::class, 'index'])->name('products.weight-evidence.index');
Route::middleware(['web', 'auth', RequireAnyPermission::class.':products.design.operate,products.operate'])->group(function (): void {
    Route::get('/products/weight-evidence/design-data', [\App\Modules\Products\Experience\Controllers\SharedProductParameterController::class, 'index'])->name('products.design.index');
    Route::post('/products/weight-evidence/design-data/{product}', [\App\Modules\Products\Experience\Controllers\SharedProductParameterController::class, 'store'])->whereNumber('product')->name('products.design.store');
});

Route::middleware(['web','auth'])->get('/products/parameter-center', [\App\Modules\Products\Experience\Controllers\ProductParameterCenterController::class,'index'])->name('products.parameter-center');

// One shared parameter master: factory access is scoped inside the controller.
Route::middleware(['web','auth'])->group(function (): void {
    Route::get('/products/parameter-master', [\App\Modules\Products\Experience\Controllers\SharedProductParameterController::class,'index'])->name('products.parameter-master.index');
    Route::post('/products/parameter-master/{product}', [\App\Modules\Products\Experience\Controllers\SharedProductParameterController::class,'store'])->whereNumber('product')->name('products.parameter-master.store');
    Route::put('/products/parameter-master/{product}/visibility', [\App\Modules\Products\Experience\Controllers\SharedProductParameterController::class,'visibility'])->whereNumber('product')->name('products.parameter-master.visibility');
    Route::get('/products/parameter-master/{product}/history', [\App\Modules\Products\Experience\Controllers\SharedProductParameterController::class,'history'])->whereNumber('product')->name('products.parameter-master.history');
});

// Dedicated factory routes do not grant products.view or products.operate.
Route::middleware(['web', 'auth'])->group(function (): void {
    Route::get('/products/factory-parameters', [ProductParameterFactoryController::class, 'inbox'])->name('products.parameter.inbox');
    Route::get('/products/factory-parameters/{product}', [ProductParameterFactoryController::class, 'factory'])->whereNumber('product')->name('products.parameter.factory');
    Route::post('/products/factory-parameters/{product}/draft', [ProductParameterFactoryController::class, 'saveDraft'])->whereNumber('product')->name('products.parameter.draft');
    Route::post('/products/factory-parameters/{product}/submissions/{submission}/submit', [ProductParameterFactoryController::class, 'submit'])->whereNumber('product')->whereNumber('submission')->name('products.parameter.submit');
    Route::post('/products/factory-parameters/{product}/submissions/{submission}/photo', [ProductParameterFactoryController::class, 'upload'])->whereNumber('product')->whereNumber('submission')->name('products.parameter.photo');
    Route::get('/products/parameter-evidence/media/{media}', [ProductParameterFactoryController::class, 'media'])->whereNumber('media')->name('products.parameter.media');
});

Route::middleware(['web','auth','can:products.operate'])->prefix('products/review-center')->group(function (): void {
    Route::get('/', [\App\Modules\Products\Experience\Controllers\ProductReviewCenterController::class,'index'])->name('products.review-center.index');
    Route::post('/pull', [\App\Modules\Products\Experience\Controllers\ProductReviewCenterController::class,'pull'])->middleware('can:sync.operate')->name('products.review-center.pull');
    Route::post('/draft', [\App\Modules\Products\Experience\Controllers\ProductReviewCenterController::class,'draft'])->name('products.review-center.draft');
        Route::post('/plan', [\App\Modules\Products\Experience\Controllers\ProductReviewCenterController::class,'plan'])->name('products.review-center.plan');
        Route::get('/template', [\App\Modules\Products\Experience\Controllers\ProductReviewCenterController::class,'template'])->name('products.review-center.template');
        Route::post('/import-drafts', [\App\Modules\Products\Experience\Controllers\ProductReviewCenterController::class,'importDrafts'])->name('products.review-center.import-drafts');
    Route::post('/{record}/trash', [\App\Modules\Products\Experience\Controllers\ProductReviewCenterController::class,'destroy'])->whereNumber('record')->name('products.review-center.trash');
    Route::post('/{record}/restore', [\App\Modules\Products\Experience\Controllers\ProductReviewCenterController::class,'restore'])->whereNumber('record')->middleware('can:sync.operate')->name('products.review-center.restore');
        Route::post('/{record}/sync-evidence', [\App\Modules\Products\Experience\Controllers\ProductReviewCenterController::class,'syncEvidence'])->whereNumber('record')->middleware('can:sync.operate')->name('products.review-center.sync-evidence');
    Route::post('/{record}/review', [\App\Modules\Products\Experience\Controllers\ProductReviewCenterController::class,'review'])->whereNumber('record')->name('products.review-center.review');
});

Route::middleware(['web', 'auth', 'can:products.operate'])->group(function (): void {
    Route::get('/products/skus/visibility', [ProductSkuController::class, 'visibility'])->name('products.skus.visibility');
    Route::put('/products/skus/visibility', [ProductSkuController::class, 'updateVisibility'])->name('products.skus.visibility.update');
    Route::post('/products/skus/auto-match', [ProductSkuController::class, 'autoMatch'])->name('products.skus.auto-match');
    Route::post('/products/skus/batch', [ProductSkuController::class, 'batch'])->name('products.skus.batch');
    Route::put('/products/{productId}/material-versions', [\App\Modules\Products\Experience\Controllers\ProductMaterialVersionController::class, 'upsert'])
        ->whereNumber('productId')->name('products.material-versions.upsert');
    Route::put('/products/{productId}/material-info', [\App\Modules\Products\Experience\Controllers\ProductMaterialVersionController::class, 'updateInfo'])
        ->whereNumber('productId')->name('products.material-info.update');
    Route::put('/products/{productId}/material-version-selection', [\App\Modules\Products\Experience\Controllers\ProductMaterialVersionController::class, 'selectVersion'])
        ->whereNumber('productId')->name('products.material-version-selection.update');
    Route::put('/products/{productId}/warehouse-skus/{warehouseId}', [ProductWarehouseSkuController::class, 'upsert'])
        ->whereNumber('productId')->whereNumber('warehouseId')->name('products.warehouse-skus.upsert');
    Route::patch('/products/{productId}/warehouse-skus/{warehouseId}/deactivate', [ProductWarehouseSkuController::class, 'deactivate'])
        ->whereNumber('productId')->whereNumber('warehouseId')->name('products.warehouse-skus.deactivate');
    Route::post('/products/parameter-tasks/bulk', [ProductParameterBatchController::class, 'update'])->name('products.parameter.tasks.bulk');
    Route::post('/products/parameter-tasks/{product}', [ProductParameterFactoryController::class, 'assign'])->whereNumber('product')->name('products.parameter.task');
    Route::post('/products/parameter-submissions/{product}/{submission}/review', [ProductParameterFactoryController::class, 'review'])->whereNumber('product')->whereNumber('submission')->name('products.parameter.review');
});

Route::middleware(['web', 'auth', 'can:products.view'])->group(function (): void {
    Route::get('/products', [ProductController::class, 'dashboard'])->name('products.dashboard');
    Route::get('/products/list', [ProductController::class, 'index'])->name('products.list');
    Route::get('/products/tags', [ProductTagsController::class, 'index'])->name('products.tags.index');
    Route::get('/products/list/export', [ProductController::class, 'export'])->name('products.list.export');
    Route::get('/products/skus/export', [ProductSkuController::class, 'export'])->name('products.skus.export');
    Route::get('/products/skus', [ProductSkuController::class, 'index'])->name('products.skus');
    Route::get('/products/sku-aliases', [ProductSkuAliasController::class, 'index'])->name('products.sku-aliases');
    Route::get('/products/{productId}/reviews', [\App\Modules\Products\Experience\Controllers\ProductReviewCenterController::class,'productReviews'])->whereNumber('productId')->name('products.reviews');
    Route::get('/products/{id}', [ProductController::class, 'show'])->whereNumber('id')->name('products.show');
    Route::get('/products/media/{media}', [ProductController::class, 'media'])->whereNumber('media')->name('products.media.show');
    Route::post('/products/{id}/sync-woocommerce', [ProductController::class, 'syncWooCommerce'])->whereNumber('id')->middleware(['can:products.operate', 'can:sync.operate'])->name('products.sync-woocommerce');
});

Route::middleware(['web', 'auth', 'can:products.operate'])->group(function (): void {
    Route::post('/products/tags/bulk', [ProductTagsController::class, 'bulk'])->name('products.tags.bulk');
    Route::post('/products/{product}/tags/retry-sale-sync', [ProductTagsController::class, 'retrySale'])->whereNumber('product')->name('products.tags.retry-sale');
    Route::patch('/products/{product}/tags', [ProductTagsController::class, 'update'])->whereNumber('product')->name('products.tags.update');
    Route::post('/products/tags/definitions', [ProductTagsController::class, 'storeDefinition'])->middleware('can:system.permissions.manage')->name('products.tags.definitions.store');
    Route::patch('/products/tags/definitions/{tag}', [ProductTagsController::class, 'updateDefinition'])->whereNumber('tag')->middleware('can:system.permissions.manage')->name('products.tags.definitions.update');
    // Weight evidence mutations
    Route::post('/products/weight-evidence', [ProductWeightEvidenceController::class, 'store'])->name('products.weight-evidence.store');
    Route::post('/products/weight-evidence/{id}/adopt', [ProductWeightEvidenceController::class, 'adopt'])->name('products.weight-evidence.adopt');
    Route::post('/products/weight-evidence/{id}/reject', [ProductWeightEvidenceController::class, 'reject'])->name('products.weight-evidence.reject');
    Route::post('/products/{productId}/clear-weight', [ProductWeightEvidenceController::class, 'clearWeight'])->name('products.weight.clear');
    Route::post('/products/weight-evidence/import/preview', [ProductWeightEvidenceController::class, 'importPreview'])->name('products.weight-evidence.import.preview');
    Route::post('/products/weight-evidence/import/confirm', [ProductWeightEvidenceController::class, 'importConfirm'])->name('products.weight-evidence.import.confirm');

    Route::get('/products/cost-import', [MonthlyInventoryCostImportController::class, 'index'])->name('products.cost-import.index');
    Route::get('/products/cost-import/catalog', [MonthlyInventoryCostImportController::class, 'catalog'])->name('products.cost-import.catalog');
    Route::post('/products/cost-import/preview', [MonthlyInventoryCostImportController::class, 'preview'])->name('products.cost-import.preview');
    Route::post('/products/cost-import/plan', [MonthlyInventoryCostImportController::class, 'plan'])->name('products.cost-import.plan');
    Route::post('/products/cost-import/confirm', [MonthlyInventoryCostImportController::class, 'confirm'])->name('products.cost-import.confirm');

    Route::get('/products/barcode-69/import', [ProductBarcode69ImportController::class, 'index'])->name('products.barcode-69.import');
    Route::post('/products/barcode-69/import/preview', [ProductBarcode69ImportController::class, 'preview'])->name('products.barcode-69.preview');
    Route::post('/products/barcode-69/import/confirm', [ProductBarcode69ImportController::class, 'confirm'])->name('products.barcode-69.confirm');
    Route::get('/products/material-names/import', [ProductMaterialNameImportController::class, 'index'])->name('products.material-names.import');
    Route::post('/products/material-names/import/preview', [ProductMaterialNameImportController::class, 'preview'])->name('products.material-names.preview');
    Route::post('/products/material-names/import/apply', [ProductMaterialNameImportController::class, 'applyReady'])->name('products.material-names.apply');
    Route::post('/products/material-names/import/resolve', [ProductMaterialNameImportController::class, 'resolve'])->name('products.material-names.resolve');
    Route::get('/products/create', [ProductController::class, 'create'])->name('products.create');
    Route::post('/products', [ProductController::class, 'store'])->name('products.store');
    Route::get('/products/import', [ProductController::class, 'importPage'])->name('products.import');
    Route::get('/products/import/template', [ProductController::class, 'importTemplate'])->name('products.import.template');
    Route::post('/products/import', [ProductController::class, 'importStore'])->name('products.import.store');
    Route::get('/products/{id}/edit', [ProductController::class, 'edit'])->name('products.edit');
    Route::get('/products/{product}/packaging', [ProductPackagingProfileController::class, 'edit'])->whereNumber('product')->name('products.packaging.edit');
    Route::put('/products/{product}/inline-parameters', [ProductInlineParameterController::class, 'update'])->whereNumber('product')->name('products.inline-parameters.update');
    Route::post('/products/{product}/measurement-submissions', [ProductInlineParameterController::class, 'submitMeasurements'])->whereNumber('product')->name('products.measurement-submissions.store');
    Route::put('/products/{product}/barcode-69', [ProductPackagingProfileController::class, 'updateBarcode69'])->whereNumber('product')->name('products.barcode-69.update');
    Route::put('/products/{product}/packaging', [ProductPackagingProfileController::class, 'update'])->whereNumber('product')->name('products.packaging.update');
    Route::post('/products/{product}/packaging/media', [ProductPackagingProfileController::class, 'upload'])->whereNumber('product')->name('products.packaging.media.store');
    Route::delete('/products/packaging/media/{media}', [ProductPackagingProfileController::class, 'destroyMedia'])->whereNumber('media')->name('products.packaging.media.destroy');
    Route::patch('/products/{id}', [ProductController::class, 'update'])->name('products.update');
    Route::post('/products/{id}/media', [ProductController::class, 'uploadMedia'])->whereNumber('id')->name('products.media.store');
    Route::patch('/products/{id}/media', [ProductController::class, 'updateMedia'])->whereNumber('id')->name('products.media.update');
    Route::delete('/products/{id}/media/{media}', [ProductController::class, 'destroyMedia'])->whereNumber('id')->whereNumber('media')->name('products.media.destroy');
    Route::delete('/products/{id}', [ProductController::class, 'destroy'])->name('products.destroy');

    // Product360 scoped alias management; separate from legacy SKU reconciliation.
    Route::post('/products/{productId}/aliases', [ProductSkuAliasController::class, 'storeForProduct'])->whereNumber('productId')->name('products.aliases.store');
    Route::patch('/products/{productId}/aliases/{id}/status', [ProductSkuAliasController::class, 'statusForProduct'])->whereNumber('productId')->whereNumber('id')->name('products.aliases.status');
    Route::post('/products/{productId}/aliases/{id}/verify', [ProductSkuAliasController::class, 'verifyForProduct'])->whereNumber('productId')->whereNumber('id')->name('products.aliases.verify');
    Route::delete('/products/{productId}/aliases/{id}', [ProductSkuAliasController::class, 'destroyForProduct'])->whereNumber('productId')->whereNumber('id')->name('products.aliases.delete');

    // SKU Alias mutations
    Route::post('/products/sku-aliases/aliases', [ProductSkuAliasController::class, 'storeAlias'])->name('products.sku-aliases.store');
    Route::delete('/products/sku-aliases/aliases/{id}', [ProductSkuAliasController::class, 'destroyAlias'])->name('products.sku-aliases.destroy');

    // Reconciliation mutations
    Route::post('/products/sku-aliases/reconciliations/{id}/resolve', [ProductSkuAliasController::class, 'resolveReconciliation'])->name('products.reconciliations.resolve');
    Route::post('/products/sku-aliases/reconciliations/{id}/ignore', [ProductSkuAliasController::class, 'ignoreReconciliation'])->name('products.reconciliations.ignore');
    Route::post('/products/sku-aliases/reconciliations/{id}/reopen', [ProductSkuAliasController::class, 'reopenReconciliation'])->name('products.reconciliations.reopen');
});
