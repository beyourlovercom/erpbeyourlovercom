<?php

use App\Modules\Kol\Experience\Controllers\KolEmailCenterController;
use App\Modules\Kol\Experience\Controllers\WooEmailManagementController;
use App\Modules\Marketing\Experience\Controllers\BlogPublicationController;
use App\Modules\Marketing\Experience\Controllers\MarketingController;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth'])->group(function (): void {
    Route::post('/sync/wpapi/subscribers', [MarketingController::class, 'syncWordPress'])->middleware(['can:sync.operate', 'can:marketing.operate'])->name('sync.wpapi.subscribers');
});

Route::middleware(['web', 'auth', 'can:marketing.view'])->group(function (): void {
    Route::get('/marketing', [MarketingController::class, 'overview'])->name('shell.marketing');
    Route::get('/marketing/blog-publishing', [BlogPublicationController::class, 'index'])->name('marketing.blog-publishing');
    Route::middleware('can:marketing.operate')->group(function (): void {
        Route::get('/marketing/blog-publishing/categories', [BlogPublicationController::class, 'categories'])->name('marketing.blog-publishing.categories');
        Route::get('/marketing/blog-publishing/{blogPublication}/categories', [BlogPublicationController::class, 'currentCategories'])->name('marketing.blog-publishing.categories.current');
        Route::post('/marketing/blog-publishing/{blogPublication}/categories', [BlogPublicationController::class, 'updateCategories'])->name('marketing.blog-publishing.categories.update');
        Route::post('/marketing/blog-publishing/reconcile-links-batch', [BlogPublicationController::class, 'reconcileLinksBatch'])->name('marketing.blog-publishing.reconcile-links.batch');
        Route::post('/marketing/blog-publishing/{blogPublication}/reconcile-links', [BlogPublicationController::class, 'reconcileLinks'])->name('marketing.blog-publishing.reconcile-links');
        Route::post('/marketing/blog-publishing', [BlogPublicationController::class, 'store'])->name('marketing.blog-publishing.store');
        Route::get('/marketing/blog-publishing/{blogPublication}/review/cover', [BlogPublicationController::class, 'editorialCover'])->name('marketing.blog-publishing.review.cover');
        Route::post('/marketing/blog-publishing/{blogPublication}/review', [BlogPublicationController::class, 'confirmEditorial'])->name('marketing.blog-publishing.review.confirm');
        Route::post('/marketing/blog-publishing/{blogPublication}/decision', [BlogPublicationController::class, 'decide'])->name('marketing.blog-publishing.decide');
    });
    Route::get('/marketing/subscribers', [MarketingController::class, 'subscribers'])->name('marketing.subscribers');
    Route::get('/marketing/newsletters', fn () => app(MarketingController::class)->planned('newsletters'))->name('marketing.newsletters');
    Route::get('/marketing/campaigns', fn () => app(MarketingController::class)->planned('campaigns'))->name('marketing.campaigns');
    Route::get('/marketing/automations', fn () => app(MarketingController::class)->planned('automations'))->name('marketing.automations');
    Route::get('/marketing/promotions', fn () => app(MarketingController::class)->planned('promotions'))->name('marketing.promotions');
});

Route::middleware(['web', 'auth', 'any.permission:marketing.emails.view,system.permissions.manage'])->group(function (): void {
    Route::get('/marketing/emails', [KolEmailCenterController::class, 'index'])->name('marketing.emails');
});

// Global email administration retains its original permission boundary.
Route::middleware(['web', 'auth', 'can:system.permissions.manage'])->group(function (): void {

    Route::post('/marketing/emails/woo', WooEmailManagementController::class)
        ->middleware('throttle:20,1')->name('marketing.emails.woo');
    Route::middleware(['can:kol.view', 'can:kol.affiliates.manage'])->group(function (): void {
        Route::patch('/marketing/emails/affiliate/settings', [KolEmailCenterController::class, 'update'])->name('marketing.emails.affiliate.settings');
        Route::post('/marketing/emails/affiliate/tasks/{task}/cancel', [KolEmailCenterController::class, 'cancel'])->name('marketing.emails.affiliate.cancel');
    });
});
