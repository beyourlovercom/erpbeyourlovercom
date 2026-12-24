<?php

use App\Http\Middleware\HandleInertiaRequests;
use Inertia\Inertia;
use Illuminate\Support\Facades\Route;

Route::get('/architecture/foundation', fn () => Inertia::render('Architecture/Foundation', [
    'title' => 'BYL ERP Foundation',
    'status' => 'ARCHITECTURE VALIDATION',
]))->middleware([HandleInertiaRequests::class, 'auth', 'can:architecture.foundation.view'])->name('architecture.foundation');

// OMS Grid R0–R2: authenticated non-Production visual and interaction UAT only.
if (in_array(app()->environment(), ['local', 'staging', 'development', 'testing'], true)) {
    Route::get('/_uat/oms-grid', fn () => Inertia::render('Architecture/OmsGridPreview'))
        ->middleware(['auth'])->name('architecture.oms-grid-uat');
}

// Independent restock documents use the same employee logistics permissions as SCM.
Route::middleware([HandleInertiaRequests::class, 'auth', 'can:logistics.view'])->prefix('logistics/independent-restock')->group(function (): void {
    Route::get('/', [\App\Modules\Inventory\Application\IndependentRestock\RestockController::class, 'index']);
    Route::get('/products', [\App\Modules\Inventory\Application\IndependentRestock\RestockController::class, 'products']);
    Route::get('/shortfalls', [\App\Modules\Inventory\Application\IndependentRestock\RestockController::class, 'shortfalls']);
    Route::get('/suggestions', [\App\Modules\Inventory\Application\IndependentRestock\RestockController::class, 'suggestions']);
    Route::get('/products/{product}/parameters', [\App\Modules\Inventory\Application\IndependentRestock\RestockController::class, 'sharedParameters'])->whereNumber('product');
    Route::get('/{id}', [\App\Modules\Inventory\Application\IndependentRestock\RestockController::class, 'show'])->whereNumber('id');
    Route::get('/{id}/versions/{version}/download', [\App\Modules\Inventory\Application\IndependentRestock\RestockController::class, 'download'])->whereNumber('id')->whereNumber('version');
    Route::get('/{id}/scm', [\App\Modules\Inventory\Application\IndependentRestock\RestockController::class, 'scm'])->whereNumber('id');
    Route::get('/{id}/actual-draft/download', [\App\Modules\Inventory\Application\IndependentRestock\RestockController::class, 'downloadActualDraft'])->whereNumber('id');
    Route::get('/{id}/ca-inbound/documents', [\App\Modules\Logistics\Application\Wlwy\CanadaInboundController::class, 'documents'])->whereNumber('id');
    Route::get('/{id}/ca-inbound', [\App\Modules\Logistics\Application\Wlwy\CanadaInboundController::class, 'status'])->whereNumber('id');
    Route::get('/{id}/de-inbound', [\App\Modules\Logistics\Application\Xlwms\DeRestockController::class, 'status'])->whereNumber('id');
    Route::get('/{id}/moreplus-inbound', [\App\Modules\Logistics\Application\ShipOut\MorePlusRestockController::class, 'status'])->whereNumber('id');
    Route::middleware('can:logistics.operate')->group(function (): void {
        Route::post('/{id}/de-inbound/preview', [\App\Modules\Logistics\Application\Xlwms\DeRestockController::class, 'preview'])->whereNumber('id');
        Route::post('/{id}/de-inbound/sku-register', [\App\Modules\Logistics\Application\Xlwms\DeRestockController::class, 'registerSku'])->whereNumber('id');
        Route::post('/{id}/de-inbound/submit', [\App\Modules\Logistics\Application\Xlwms\DeRestockController::class, 'submit'])->whereNumber('id');
        Route::post('/{id}/de-inbound/bind', [\App\Modules\Logistics\Application\Xlwms\DeRestockController::class, 'bind'])->whereNumber('id');
        Route::post('/{id}/de-inbound/blue', [\App\Modules\Logistics\Application\Xlwms\DeRestockController::class, 'blue'])->whereNumber('id');
        Route::post('/{id}/de-inbound/carton', [\App\Modules\Logistics\Application\Xlwms\DeRestockController::class, 'carton'])->whereNumber('id');
        Route::post('/{id}/de-inbound/sku', [\App\Modules\Logistics\Application\Xlwms\DeRestockController::class, 'sku'])->whereNumber('id');
        Route::post('/{id}/de-inbound/download', [\App\Modules\Logistics\Application\Xlwms\DeRestockController::class, 'download'])->whereNumber('id');
        Route::post('/{id}/moreplus-inbound/preview', [\App\Modules\Logistics\Application\ShipOut\MorePlusRestockController::class, 'preview'])->whereNumber('id');
        Route::post('/{id}/moreplus-inbound/sku-register', [\App\Modules\Logistics\Application\ShipOut\MorePlusRestockController::class, 'registerSku'])->whereNumber('id');
        Route::post('/{id}/moreplus-inbound/submit', [\App\Modules\Logistics\Application\ShipOut\MorePlusRestockController::class, 'submit'])->whereNumber('id');
        Route::post('/{id}/moreplus-inbound/bind', [\App\Modules\Logistics\Application\ShipOut\MorePlusRestockController::class, 'bind'])->whereNumber('id');
        Route::post('/{id}/moreplus-inbound/blue', [\App\Modules\Logistics\Application\ShipOut\MorePlusRestockController::class, 'blue'])->whereNumber('id');
        Route::post('/{id}/moreplus-inbound/carton', [\App\Modules\Logistics\Application\ShipOut\MorePlusRestockController::class, 'carton'])->whereNumber('id');
        Route::post('/{id}/moreplus-inbound/download', [\App\Modules\Logistics\Application\ShipOut\MorePlusRestockController::class, 'download'])->whereNumber('id');
        Route::post('/{id}/ca-inbound/preview', [\App\Modules\Logistics\Application\Wlwy\CanadaInboundController::class, 'preview'])->whereNumber('id');
        Route::post('/{id}/ca-inbound/sku-preview', [\App\Modules\Logistics\Application\Wlwy\CanadaInboundController::class, 'skuPreview'])->whereNumber('id');
        Route::post('/{id}/ca-inbound/sku-register', [\App\Modules\Logistics\Application\Wlwy\CanadaInboundController::class, 'skuRegister'])->whereNumber('id');
        Route::post('/{id}/ca-inbound/submit', [\App\Modules\Logistics\Application\Wlwy\CanadaInboundController::class, 'submit'])->whereNumber('id');
        Route::post('/{id}/ca-inbound/refresh', [\App\Modules\Logistics\Application\Wlwy\CanadaInboundController::class, 'refresh'])->whereNumber('id');
        Route::post('/{id}/ca-inbound/blue', [\App\Modules\Logistics\Application\Wlwy\CanadaInboundController::class, 'requestBlue'])->whereNumber('id');
        Route::post('/{id}/ca-inbound/documents/{kind}', [\App\Modules\Logistics\Application\Wlwy\CanadaInboundController::class, 'downloadDocuments'])->whereNumber('id')->whereIn('kind',['all','sku','blue']);
        Route::post('/{id}/ca-inbound/one-click/{kind}', [\App\Modules\Logistics\Application\Wlwy\CanadaInboundController::class, 'oneClickDocument'])->whereNumber('id')->whereIn('kind',['carton','sku','blue','all']);
        Route::post('/{id}/ca-inbound/document-preview', [\App\Modules\Logistics\Application\Wlwy\CanadaInboundController::class, 'documentPreview'])->whereNumber('id');
        Route::post('/{id}/ca-inbound/catalog-document-preview', [\App\Modules\Logistics\Application\Wlwy\CanadaInboundController::class, 'catalogDocumentPreview'])->whereNumber('id');
        Route::post('/{id}/ca-inbound/independent-document/{kind}', [\App\Modules\Logistics\Application\Wlwy\CanadaInboundController::class, 'independentDocument'])->whereNumber('id')->whereIn('kind',['carton','sku','blue']);
        Route::post('/{id}/ca-inbound/labels', [\App\Modules\Logistics\Application\Wlwy\CanadaInboundController::class, 'label'])->whereNumber('id');
        Route::post('/', [\App\Modules\Inventory\Application\IndependentRestock\RestockController::class, 'store']);
        Route::put('/products/{product}/parameters', [\App\Modules\Inventory\Application\IndependentRestock\RestockController::class, 'saveSharedParameters'])->whereNumber('product');
        Route::put('/{id}', [\App\Modules\Inventory\Application\IndependentRestock\RestockController::class, 'update'])->whereNumber('id');
        Route::post('/{id}/reconciliation', [\App\Modules\Inventory\Application\IndependentRestock\RestockController::class, 'reconciliation'])->whereNumber('id');
        Route::post('/shortfalls/{id}/cancel', [\App\Modules\Inventory\Application\IndependentRestock\RestockController::class, 'cancelShortfall'])->whereNumber('id');
        Route::post('/{id}/scm', [\App\Modules\Inventory\Application\IndependentRestock\RestockController::class, 'bindScm'])->whereNumber('id');
        Route::post('/{id}/actual-preview', [\App\Modules\Inventory\Application\IndependentRestock\RestockController::class, 'previewActual'])->whereNumber('id');
        Route::post('/{id}/cancel', [\App\Modules\Inventory\Application\IndependentRestock\RestockController::class, 'cancel'])->whereNumber('id');
    });
});

// SCM: employee-authorized tracking; machine bridge remains isolated to Dev.
{
    Route::get('/logistics/restock', [\App\Modules\Logistics\Application\Restock\TrackingController::class, 'index'])
        ->middleware([HandleInertiaRequests::class, 'auth', 'can:logistics.view'])
        ->name('logistics.restock');
    // Manual procurement/restock log only; no inventory, fulfillment or supplier side effects.
    Route::get('/logistics/restock/records', [\App\Modules\Logistics\Application\Restock\ManualRestockRecordController::class, 'index'])
        ->middleware([HandleInertiaRequests::class, 'auth', 'can:logistics.view'])->name('logistics.restock.records');
    Route::get('/logistics/restock/records/sku-search', [\App\Modules\Logistics\Application\Restock\ManualRestockRecordController::class, 'skuLookup'])
        ->middleware(['auth','can:logistics.view','throttle:120,1'])->name('logistics.restock.records.sku-search');
    Route::get('/logistics/restock/records/export', [\App\Modules\Logistics\Application\Restock\ManualRestockRecordController::class, 'export'])
        ->middleware(['auth','can:logistics.view'])->name('logistics.restock.records.export');
    Route::post('/logistics/restock/records', [\App\Modules\Logistics\Application\Restock\ManualRestockRecordController::class, 'store'])
        ->middleware(['auth','can:logistics.view','can:logistics.operate'])->name('logistics.restock.records.store');
    Route::patch('/logistics/restock/records/{record}', [\App\Modules\Logistics\Application\Restock\ManualRestockRecordController::class, 'update'])
        ->whereNumber('record')->middleware(['auth','can:logistics.view','can:logistics.operate'])->name('logistics.restock.records.update');

    Route::post('/logistics/restock/import/preview', [\App\Modules\Logistics\Application\Restock\TrackingController::class, 'preview'])
        ->middleware(['auth','can:logistics.view','can:logistics.operate','throttle:120,1'])->name('logistics.restock.preview');
    Route::post('/logistics/restock/import/apply', [\App\Modules\Logistics\Application\Restock\TrackingController::class, 'apply'])
        ->middleware(['auth','can:logistics.view','can:logistics.operate','throttle:120,1'])->name('logistics.restock.apply');
    Route::post('/logistics/restock/{batch}/note', [\App\Modules\Logistics\Application\Restock\TrackingController::class, 'appendNote'])
        ->whereUuid('batch')->middleware(['auth','can:logistics.view','can:logistics.operate','throttle:120,1']);
    Route::post('/logistics/restock/{batch}/milestone', [\App\Modules\Logistics\Application\Restock\TrackingController::class, 'confirmMilestone'])
        ->whereUuid('batch')->middleware(['auth','can:logistics.view','can:logistics.operate','throttle:120,1'])->name('logistics.restock.milestone');


    Route::post('/logistics/restock/sku/confirm', [\App\Modules\Logistics\Application\Restock\TrackingController::class, 'confirmSku'])
        ->middleware(['auth','can:logistics.view','can:logistics.operate','throttle:120,1'])->name('logistics.restock.sku.confirm');
    Route::get('/logistics/restock/{batch}/warehouse-evidence', [\App\Modules\Logistics\Application\Restock\TrackingController::class, 'warehouseEvidence'])
        ->whereUuid('batch')->middleware(['auth','can:logistics.view','throttle:120,1'])->name('logistics.restock.warehouse-evidence');
    Route::post('/logistics/restock/{batch}/inbound-link', [\App\Modules\Logistics\Application\Restock\TrackingController::class, 'bindInbound'])
        ->whereUuid('batch')->middleware(['auth','can:logistics.view','can:logistics.operate','throttle:120,1']);
    Route::post('/logistics/restock/{batch}/inbound-sync', [\App\Modules\Logistics\Application\Restock\TrackingController::class, 'syncInbound'])
        ->whereUuid('batch')->middleware(['auth','can:logistics.view','can:logistics.operate','throttle:120,1']);
    Route::get('/logistics/restock/{batch}/inbound-sync/{job}', [\App\Modules\Logistics\Application\Restock\TrackingController::class, 'syncInboundState'])
        ->whereUuid('batch')->whereUuid('job')->middleware(['auth','can:logistics.view','can:logistics.operate','throttle:120,1']);
}
if (app()->environment(['local','testing'])) {
    Route::post('/_scm-read-worker/claim', [\App\Modules\Logistics\Application\Restock\TrackingController::class, 'claimInbound'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class])->middleware('throttle:60,1');
    Route::post('/_scm-read-worker/finish', [\App\Modules\Logistics\Application\Restock\TrackingController::class, 'finishInbound'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class])->middleware('throttle:30,1');
}

Route::post('/integration/support-mail/index', [\App\Modules\Identity\Experience\Controllers\SupportMailTriageController::class, 'ingest'])
    ->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class)
    ->middleware('throttle:30,1,support-mail-push');
Route::post('/integration/support-mail/threads', [\App\Modules\Identity\Experience\Controllers\SupportMailTriageController::class, 'threads'])
    ->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class)
    ->middleware('throttle:30,1,support-mail-thread-push');
Route::post('/integration/mail-read-sync/claim', [\App\Modules\Identity\Experience\Controllers\MailCenterReadSyncWorkerController::class, 'claim'])
    ->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class)->middleware('throttle:30,1,mail-read-sync-claim');
Route::post('/integration/mail-read-sync/receipt', [\App\Modules\Identity\Experience\Controllers\MailCenterReadSyncWorkerController::class, 'receipt'])
    ->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class)->middleware('throttle:60,1,mail-read-sync-receipt');
Route::post('/integration/mail-read-sync/observe', [\App\Modules\Identity\Experience\Controllers\MailCenterReadSyncWorkerController::class, 'observe'])
    ->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class)->middleware('throttle:60,1,mail-read-sync-observe');
Route::middleware('auth')->prefix('/exmail/support-triage')->group(function (): void {
    Route::get('/', [\App\Modules\Identity\Experience\Controllers\SupportMailTriageController::class, 'index']);
    Route::post('/{message}/orders', [\App\Modules\Identity\Experience\Controllers\SupportMailTriageController::class, 'order'])
        ->where('message', '[a-f0-9]{32}')->middleware('throttle:60,1,support-mail-links');
    Route::post('/{message}/tickets', [\App\Modules\Identity\Experience\Controllers\SupportMailTriageController::class, 'ticket'])
        ->where('message', '[a-f0-9]{32}')->middleware('throttle:60,1,support-mail-links');
});
