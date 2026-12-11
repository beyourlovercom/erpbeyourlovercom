<?php

use App\Modules\B2b\Experience\Controllers\PricingController as C;
use App\Modules\B2b\Experience\Controllers\SourceWorkbookController as W;
use App\Modules\B2b\Experience\Controllers\WalletController;
use App\Modules\B2b\Experience\Controllers\WalletPortalController;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth'])->group(function () {
    Route::get('/b2b/wallets/{book}/statement', [WalletController::class, 'statement'])->whereNumber('book')->middleware('throttle:10,1,b2b-wallet-statement');
    Route::get('/b2b/wallets', [WalletController::class, 'index'])->name('b2b.wallets');
    Route::post('/b2b/wallets/{book}/open', [WalletController::class, 'open'])->whereNumber('book')->middleware('throttle:10,1,b2b-wallet-open');
    Route::post('/b2b/wallets/{book}/recharge', [WalletController::class, 'recharge'])->whereNumber('book')->middleware('throttle:10,1,b2b-wallet-recharge');
    Route::post('/b2b/wallets/{book}/orders', [WalletController::class, 'createOrder'])->whereNumber('book')->middleware('throttle:20,1,b2b-wallet-order');
    Route::post('/b2b/wallets/{book}/orders/{order}/{action}', [WalletController::class, 'orderAction'])->whereNumber(['book', 'order'])->whereIn('action', ['cancel', 'refund'])->middleware('throttle:10,1,b2b-wallet-order-action');
    Route::post('/b2b/wallets/{book}/entries/{entry}/reverse', [WalletController::class, 'reverse'])->whereNumber(['book', 'entry'])->middleware('throttle:10,1,b2b-wallet-reverse');
    Route::get('/b2b/wallets/{book}/entries/{entry}/receipt', [WalletController::class, 'receipt'])->whereNumber(['book', 'entry'])->middleware('throttle:20,1,b2b-wallet-receipt');
    Route::post('/b2b/wallets/{book}/portal', [WalletController::class, 'portal'])->whereNumber('book')->middleware('throttle:5,1,b2b-wallet-portal-admin');
    Route::get('/b2b', [C::class, 'page'])->name('b2b.index')->defaults('mode', 'standard')->middleware('can:b2b.view');
    Route::get('/b2b/dealers', [C::class, 'page'])->name('b2b.dealers')->defaults('mode', 'dealer')->middleware('can:b2b.view');
    Route::get('/b2b/quotes', [C::class, 'page'])->name('b2b.quotes')->defaults('mode', 'quotes')->middleware('can:b2b.view');
    Route::get('/b2b/approvals', [C::class, 'page'])->name('b2b.approvals')->defaults('mode', 'approvals')->middleware(['can:b2b.view', 'can:b2b.approve']);
    Route::get('/orders/collaboration/pricing', [C::class, 'page'])->name('b2b.partner')->defaults('mode', 'partner')->middleware('any.permission:b2b.partner.view,b2b.approve');
    Route::get('/b2b/data/source-workbooks', [W::class, 'index'])->name('b2b.sources.index');
    Route::post('/b2b/data/source-workbooks', [W::class, 'store'])->middleware('throttle:8,1,b2b-source-upload')->name('b2b.sources.store');
    Route::get('/b2b/data/source-workbooks/{version}', [W::class, 'show'])->whereNumber('version')->name('b2b.sources.show');
    Route::get('/b2b/data/source-workbooks/{version}/image/{image}', [W::class, 'image'])->whereNumber(['version', 'image'])->name('b2b.sources.image');
    Route::get('/b2b/data/source-workbooks/{version}/download', [W::class, 'download'])->whereNumber('version')->name('b2b.sources.download');
    Route::get('/b2b/data/source-workbooks/{version}/updated-download', [W::class, 'downloadUpdated'])->whereNumber('version')->name('b2b.sources.updated-download');
    Route::post('/b2b/data/source-workbooks/{version}/mapping', [W::class, 'map'])->whereNumber('version')->middleware('throttle:30,1,b2b-map')->name('b2b.sources.mapping');
    Route::post('/b2b/data/source-workbooks/{version}/create-product', [W::class, 'createProduct'])->whereNumber('version')->middleware('throttle:30,1,b2b-source-create')->name('b2b.sources.create-product');
    Route::post('/b2b/data/source-workbooks/{version}/mapping-review', [W::class, 'reviewMapping'])->whereNumber('version')->middleware('throttle:30,1,b2b-map-review')->name('b2b.sources.mapping-review');
    Route::post('/b2b/data/source-workbooks/{version}/submit', [W::class, 'submit'])->whereNumber('version')->middleware('throttle:10,1,b2b-source-submit')->name('b2b.sources.submit');
    Route::get('/b2b/data/books', [C::class, 'books'])->name('b2b.books');
    Route::get('/b2b/data/entities', [C::class, 'entities'])->name('b2b.entities');
    Route::get('/b2b/data/brand-shares', [C::class, 'brandShares']);
    Route::post('/b2b/data/brand-shares', [C::class, 'issueBrandShare'])->middleware('throttle:20,1,b2b-brand-share');
    Route::get('/b2b/data/approved-catalogue', [C::class, 'approvedCatalogue'])->name('b2b.approved-catalogue');
    Route::get('/b2b/data/products', [C::class, 'products'])->name('b2b.products');
    Route::post('/b2b/data/companies', [C::class, 'createCompany'])->middleware('throttle:30,1,b2b-company')->name('b2b.company.store');
    Route::post('/b2b/data/books', [C::class, 'createBook'])->middleware('throttle:30,1,b2b-book')->name('b2b.book.store');
    Route::get('/b2b/data/books/{book}', [C::class, 'show'])->whereNumber('book')->name('b2b.book.show');
    Route::get('/b2b/data/books/{book}/export', [C::class, 'export'])->whereNumber('book')->middleware('throttle:20,1,b2b-export')->name('b2b.book.export');
    Route::post('/b2b/data/books/{book}/submit', [C::class, 'submit'])->whereNumber('book')->middleware('throttle:20,1,b2b-submit')->name('b2b.book.submit');
    Route::post('/b2b/data/books/{book}/review', [C::class, 'review'])->whereNumber('book')->middleware('throttle:30,1,b2b-review')->name('b2b.book.review');
    Route::post('/b2b/data/books/{book}/short-share', [C::class, 'configureShortShare'])->whereNumber('book')->middleware('throttle:15,1,b2b-short-share');
    Route::post('/b2b/data/books/{book}/share-expiry', [C::class, 'updateShareExpiry'])->whereNumber('book')->middleware('throttle:30,1,b2b-link-expiry')->name('b2b.book.share.expiry');
    Route::post('/b2b/data/books/{book}/existing-share', [C::class, 'existingShare'])->whereNumber('book')->middleware('throttle:60,1,b2b-link-read')->name('b2b.book.share.existing');
    Route::post('/b2b/data/books/{book}/share', [C::class, 'share'])->whereNumber('book')->middleware('throttle:10,1,b2b-link')->name('b2b.book.share');
    Route::post('/b2b/data/product/{product}/submit', [C::class, 'submitProduct'])->whereNumber('product')->middleware(['can:products.operate', 'throttle:20,1,b2b-product-price'])->name('b2b.product.submit');
    Route::post('/b2b/data/import-preview', [C::class, 'importPreview'])->middleware('throttle:5,1,b2b-import')->name('b2b.import.preview');
});
Route::middleware(['web', 'throttle:30,1,b2b-shared-data'])->group(function () {
    Route::get('/b2b/share/{shareId}', [C::class, 'sharedPage'])->where('shareId', '[0-9a-f]{24}|[a-z][a-z0-9-]{0,47}')->name('b2b.share.page');
    Route::get('/b2b/shared', [C::class, 'sharedPage'])->name('b2b.shared');
    Route::post('/b2b/shared/data', [C::class, 'sharedData'])->name('b2b.shared.data');
});

Route::post('/b2b/shared/image', [C::class, 'sharedImage'])->middleware(['web', 'throttle:180,1,b2b-shared-image'])->name('b2b.shared.image');

Route::middleware(['web', 'throttle:30,1,b2b-wallet-portal'])->group(function () {
    Route::get('/b2b/wallet-portal/statement', [WalletPortalController::class, 'statement'])->middleware('throttle:10,1,b2b-wallet-customer-statement');
    Route::get('/b2b/wallet-portal', [WalletPortalController::class, 'page'])->name('b2b.wallet.portal');
    Route::post('/b2b/wallet-portal/login', [WalletPortalController::class, 'login'])->middleware('throttle:5,1,b2b-wallet-login');
    Route::post('/b2b/wallet-portal/logout', [WalletPortalController::class, 'logout']);
});
