<?php

use App\Modules\Kol\Experience\Controllers\KolEmailCenterController;
use App\Modules\Kol\Experience\Controllers\WooEmailManagementController;
use App\Modules\Logistics\Experience\Controllers\ShippingEmailSettingsController;
use App\Modules\Marketing\Experience\Controllers\BlogPublicationController;
use App\Modules\Marketing\Experience\Controllers\MarketingController;
use App\Modules\Marketing\Experience\Controllers\SeoDirectControlController;
use App\Modules\Marketing\Experience\Controllers\SeoNativeEntryController;
use App\Modules\Marketing\Experience\Controllers\SeoSsoGatewayController;
use App\Modules\Products\Experience\Controllers\ProductReviewCenterController;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth'])->group(function (): void {
    Route::post('/sync/wpapi/subscribers', [MarketingController::class, 'syncWordPress'])->middleware(['can:sync.operate', 'can:marketing.operate'])->name('sync.wpapi.subscribers');
});

Route::middleware(['web', 'auth', 'can:marketing.view'])->group(function (): void {
    Route::get('/marketing', [MarketingController::class, 'overview'])->name('shell.marketing');
    Route::get('/seo', SeoNativeEntryController::class)->name('seo.native.entry');
    Route::middleware('can:marketing.operate')->prefix('marketing/reviews')->group(function (): void {
        Route::get('/', [ProductReviewCenterController::class, 'index'])->name('marketing.reviews');
        Route::post('/pull', [ProductReviewCenterController::class, 'pull'])->middleware('can:sync.operate')->name('marketing.reviews.pull');
        Route::post('/draft', [ProductReviewCenterController::class, 'draft'])->name('marketing.reviews.draft');
        Route::post('/plan', [ProductReviewCenterController::class, 'plan'])->name('marketing.reviews.plan');
        Route::get('/template', [ProductReviewCenterController::class, 'template'])->name('marketing.reviews.template');
        Route::post('/import-drafts', [ProductReviewCenterController::class, 'importDrafts'])->name('marketing.reviews.import-drafts');
        Route::post('/{record}/review', [ProductReviewCenterController::class, 'review'])->whereNumber('record')->name('marketing.reviews.review');
        Route::post('/{record}/trash', [ProductReviewCenterController::class, 'destroy'])->whereNumber('record')->name('marketing.reviews.trash');
        Route::post('/{record}/restore', [ProductReviewCenterController::class, 'restore'])->whereNumber('record')->middleware('can:sync.operate')->name('marketing.reviews.restore');
        Route::post('/{record}/sync-evidence', [ProductReviewCenterController::class, 'syncEvidence'])->whereNumber('record')->middleware('can:sync.operate')->name('marketing.reviews.sync-evidence');
    });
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

    Route::patch('/marketing/emails/erp/shipping/settings', [ShippingEmailSettingsController::class, 'update'])->name('marketing.emails.erp.shipping.settings');
    Route::post('/marketing/emails/erp/shipping/preview', [ShippingEmailSettingsController::class, 'preview'])->middleware('throttle:20,1')->name('marketing.emails.erp.shipping.preview');
    Route::post('/marketing/emails/woo', WooEmailManagementController::class)
        ->middleware('throttle:20,1')->name('marketing.emails.woo');
    Route::middleware(['can:kol.view', 'can:kol.affiliates.manage'])->group(function (): void {
        Route::patch('/marketing/emails/affiliate/settings', [KolEmailCenterController::class, 'update'])->name('marketing.emails.affiliate.settings');
        Route::post('/marketing/emails/affiliate/tasks/{task}/cancel', [KolEmailCenterController::class, 'cancel'])->name('marketing.emails.affiliate.cancel');
    });
});

// Dedicated origin FastCGI entry; never mounted on the ERP public host.
Route::domain('seo.beyourlover.com')->match(['GET', 'HEAD', 'POST'], '/internal/seo-sso/gateway', [SeoSsoGatewayController::class, 'gateway'])
    ->name('seo.sso.gateway');

// Dedicated asynchronous identity projection; not a data proxy.
Route::domain('erp.beyourlover.com')->get('/internal/seo-direct/projection', SeoDirectControlController::class)
    ->middleware('throttle:20,1')->name('seo.direct.projection');
