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

// SCM P1: authenticated, isolated UI preview only. No production route or writes.
if (app()->environment(['local', 'staging', 'development', 'testing'])) {
    Route::get('/logistics/restock', [\App\Modules\Logistics\Application\Restock\TrackingController::class, 'index'])
        ->middleware([HandleInertiaRequests::class, 'auth', 'can:logistics.view'])
        ->name('logistics.restock');
    Route::post('/logistics/restock/import/preview', [\App\Modules\Logistics\Application\Restock\TrackingController::class, 'preview'])
        ->middleware(['auth','can:logistics.view','can:logistics.operate','throttle:10,1'])->name('logistics.restock.preview');
    Route::post('/logistics/restock/import/apply', [\App\Modules\Logistics\Application\Restock\TrackingController::class, 'apply'])
        ->middleware(['auth','can:logistics.view','can:logistics.operate','throttle:10,1'])->name('logistics.restock.apply');
    Route::post('/logistics/restock/{batch}/note', [\App\Modules\Logistics\Application\Restock\TrackingController::class, 'appendNote'])
        ->whereUuid('batch')->middleware(['auth','can:logistics.view','can:logistics.operate','throttle:30,1']);
    Route::post('/logistics/restock/{batch}/milestone', [\App\Modules\Logistics\Application\Restock\TrackingController::class, 'confirmMilestone'])
        ->whereUuid('batch')->middleware(['auth','can:logistics.view','can:logistics.operate','throttle:60,1'])->name('logistics.restock.milestone');


    Route::post('/logistics/restock/sku/confirm', [\App\Modules\Logistics\Application\Restock\TrackingController::class, 'confirmSku'])
        ->middleware(['auth','can:logistics.view','can:logistics.operate','throttle:60,1'])->name('logistics.restock.sku.confirm');
    Route::get('/logistics/restock/{batch}/warehouse-evidence', [\App\Modules\Logistics\Application\Restock\TrackingController::class, 'warehouseEvidence'])
        ->whereUuid('batch')->middleware(['auth','can:logistics.view','throttle:60,1'])->name('logistics.restock.warehouse-evidence');
    Route::post('/logistics/restock/{batch}/inbound-link', [\App\Modules\Logistics\Application\Restock\TrackingController::class, 'bindInbound'])
        ->whereUuid('batch')->middleware(['auth','can:logistics.view','can:logistics.operate','throttle:30,1']);
    Route::post('/logistics/restock/{batch}/inbound-sync', [\App\Modules\Logistics\Application\Restock\TrackingController::class, 'syncInbound'])
        ->whereUuid('batch')->middleware(['auth','can:logistics.view','can:logistics.operate','throttle:20,1']);
    Route::get('/logistics/restock/{batch}/inbound-sync/{job}', [\App\Modules\Logistics\Application\Restock\TrackingController::class, 'syncInboundState'])
        ->whereUuid('batch')->whereUuid('job')->middleware(['auth','can:logistics.view','can:logistics.operate','throttle:120,1']);
    Route::post('/_scm-read-worker/claim', [\App\Modules\Logistics\Application\Restock\TrackingController::class, 'claimInbound'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class])->middleware('throttle:60,1');
    Route::post('/_scm-read-worker/finish', [\App\Modules\Logistics\Application\Restock\TrackingController::class, 'finishInbound'])
        ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class])->middleware('throttle:30,1');
}
