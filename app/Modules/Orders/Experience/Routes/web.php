<?php

use App\Modules\Identity\Application\DealerAccountAccess;
use App\Modules\Orders\Application\ChunyiWorkspaceAccess;
use App\Modules\Orders\Experience\Controllers\ChunyiAccountingController;
use App\Modules\Orders\Experience\Controllers\ChunyiWorkspaceController;
use App\Modules\Orders\Experience\Controllers\KolLogisticsController;
use App\Modules\Orders\Experience\Controllers\KolOrderLinkPreviewController;
use App\Modules\Orders\Experience\Controllers\OrderAddressController;
use App\Modules\Orders\Experience\Controllers\OrderAmazonShipmentController;
use App\Modules\Orders\Experience\Controllers\OrderCollaborationPartnerController;
use App\Modules\Orders\Experience\Controllers\OrderContactController;
use App\Modules\Orders\Experience\Controllers\OrderController;
use App\Modules\Orders\Experience\Controllers\OrderMasterController;
use App\Modules\Orders\Experience\Controllers\OrderNoteController;
use App\Modules\Orders\Experience\Controllers\OrderOmsTransferController;
use App\Modules\Orders\Experience\Controllers\OrderOperationalArchiveController;
use App\Modules\Orders\Experience\Controllers\OrderSavedViewController;
use App\Modules\Orders\Experience\Controllers\OrderTrashController;
use App\Modules\Orders\Experience\Controllers\OrderWarehouseRouteController;
use App\Modules\Orders\Experience\Controllers\OrderWorkflowStatusSettingsController;
use App\Modules\Orders\Experience\Controllers\WooCommerceInboundController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth'])->group(function (): void {
    Route::get('/settings/statuses', [OrderWorkflowStatusSettingsController::class, 'index'])->middleware('can:system.permissions.manage')->name('settings.statuses');
    Route::put('/settings/statuses', [OrderWorkflowStatusSettingsController::class, 'update'])->middleware(['can:system.permissions.manage', 'throttle:10,1'])->name('settings.statuses.update');
    Route::get('/sync/woocommerce', [WooCommerceInboundController::class, 'index'])->middleware('can:sync.view')->name('woocommerce.inbound.index');
    Route::post('/sync/woocommerce/probe', [WooCommerceInboundController::class, 'probe'])->middleware('can:sync.operate')->name('woocommerce.inbound.probe');
    Route::post('/sync/woocommerce/single', [WooCommerceInboundController::class, 'single'])->middleware('can:sync.operate')->name('woocommerce.inbound.single');
    Route::post('/sync/woocommerce/incremental', [WooCommerceInboundController::class, 'incremental'])->name('woocommerce.inbound.incremental');
    Route::get('/sync/woocommerce/reconcile-today', [WooCommerceInboundController::class, 'reconcileToday'])->name('woocommerce.inbound.reconcile-today');
    Route::post('/sync/woocommerce/historical', [WooCommerceInboundController::class, 'historical'])->middleware('can:sync.operate')->name('woocommerce.inbound.historical');
    Route::get('/orders/trash', [OrderTrashController::class, 'index'])->middleware('can:system.permissions.manage')->name('orders.trash.index');
    Route::get('/orders/archive', [OrderOperationalArchiveController::class, 'index'])->middleware('can:orders.view')->name('orders.archive.index');
    Route::get('/orders/master', fn (Request $request) => redirect()->route('orders.index', $request->query()))->middleware('can:orders.view')->name('orders.master.index');
    Route::post('/orders/archive/batch', [OrderOperationalArchiveController::class, 'batch'])
        ->middleware(['can:orders.view', 'can:orders.archive', 'throttle:15,1'])->name('orders.archive.batch');
    Route::post('/orders/{order}/archive', [OrderOperationalArchiveController::class, 'archive'])->middleware(['can:orders.view', 'can:orders.archive'])->whereNumber('order')->name('orders.archive');
    Route::post('/orders/archive/{order}/restore', [OrderOperationalArchiveController::class, 'restore'])->middleware(['can:orders.view', 'any.permission:orders.restore,system.permissions.manage'])->whereNumber('order')->name('orders.archive.restore');
    Route::post('/orders/trash/{order}/restore', [OrderTrashController::class, 'restore'])->middleware('can:system.permissions.manage')->whereNumber('order')->name('orders.trash.restore');
    Route::delete('/orders/trash/{order}', [OrderTrashController::class, 'purge'])->middleware('can:system.permissions.manage')->whereNumber('order')->name('orders.trash.purge');
    Route::delete('/orders/{order}/trash', [OrderTrashController::class, 'destroy'])->middleware(['can:orders.view', 'can:orders.edit'])->whereNumber('order')->name('orders.trash.destroy');
    Route::get('/orders/oms/export', [OrderOmsTransferController::class, 'export'])->middleware('can:orders.view')->name('orders.oms.export');
    Route::get('/orders/oms/import/template', [OrderOmsTransferController::class, 'template'])->middleware(['can:orders.view', 'can:orders.create', 'can:orders.import'])->name('orders.oms.import.template');
    Route::post('/orders/oms/import/amazon-fields', [OrderOmsTransferController::class, 'amazonFields'])->middleware(['can:orders.view', 'can:orders.create', 'can:orders.import'])->name('orders.oms.import.amazon-fields');
    Route::post('/orders/oms/import/preview', [OrderOmsTransferController::class, 'preview'])->middleware(['can:orders.view', 'can:orders.create', 'can:orders.import'])->name('orders.oms.import.preview');
    Route::post('/orders/oms/import/confirm', [OrderOmsTransferController::class, 'confirm'])->middleware(['can:orders.view', 'can:orders.create', 'can:orders.import'])->name('orders.oms.import.confirm');
    Route::get('/orders', [OrderMasterController::class, 'index'])->middleware('can:orders.view')->name('orders.index');
    Route::get('/orders/export', [OrderController::class, 'export'])->middleware('can:orders.view')->name('orders.export.all')->defaults('order_kind', 'all');
    Route::post('/orders/views', [OrderSavedViewController::class, 'store'])->middleware('can:orders.view')->name('orders.views.store');
    Route::patch('/orders/views/{savedView}', [OrderSavedViewController::class, 'update'])->middleware('can:orders.view')->name('orders.views.update');
    Route::delete('/orders/views/{savedView}', [OrderSavedViewController::class, 'destroy'])->middleware('can:orders.view')->name('orders.views.destroy');
    Route::post('/orders/{order}/operational-markers/{marker}', [OrderController::class, 'setOperationalMarker'])->middleware('can:orders.edit')->where('order', '[0-9]+')->whereIn('marker', ['exception', 'in_transit', 'return', 'stockout'])->name('orders.operational-markers.update');
    Route::patch('/orders/{order}/contact', [OrderContactController::class, 'update'])
        ->middleware(['can:orders.view', 'can:orders.edit'])->whereNumber('order')->name('orders.contact.update');
    Route::patch('/orders/{order}/warehouse-route', [OrderWarehouseRouteController::class, 'update'])
        ->middleware('can:orders.view')->whereNumber('order')->name('orders.warehouse-route.update');
    Route::patch('/orders/{order}/workflow-status', [OrderController::class, 'updateWorkflowStatus'])->middleware('can:orders.view')->whereNumber('order')->name('orders.workflow-status.update');
    Route::delete('/orders/{order}/auxiliary-status/{code}', [OrderController::class, 'removeAuxiliaryStatus'])
        ->middleware(['can:orders.view', 'can:orders.edit'])->whereNumber('order')->where('code', '[a-z_]+')->name('orders.auxiliary-status.remove');
    Route::get('/orders/collaboration/cy', function (Request $r) {
        ChunyiWorkspaceAccess::authorize($r->user());

        return redirect(ChunyiWorkspaceAccess::external($r->user()) ? DealerAccountAccess::landing($r->user()) : '/orders/collaboration/cy/order');
    })->name('orders.collaboration.cy');
    Route::get('/orders/collaboration/cy/import', [ChunyiWorkspaceController::class, 'import'])->name('orders.collaboration.cy.import');
    Route::get('/orders/collaboration/cy/order/{order}/edit', [ChunyiWorkspaceController::class, 'edit'])->whereNumber('order')->name('orders.collaboration.cy.edit');
    Route::patch('/orders/collaboration/cy/order/{order}', [ChunyiWorkspaceController::class, 'update'])->whereNumber('order')->middleware('throttle:10,1')->name('orders.collaboration.cy.update');
    Route::get('/orders/collaboration/cy/settings', [ChunyiWorkspaceController::class, 'settings'])->name('orders.collaboration.cy.settings');
    Route::post('/orders/collaboration/cy/settings/lingxing/configure', [ChunyiWorkspaceController::class, 'lingxingConfigure'])->middleware('throttle:5,1')->name('orders.collaboration.cy.lingxing.configure');
    Route::post('/orders/collaboration/cy/settings/lingxing/test', [ChunyiWorkspaceController::class, 'lingxingTest'])->middleware('throttle:5,1')->name('orders.collaboration.cy.lingxing.test');
    Route::post('/orders/collaboration/cy/settings/woo/test', [ChunyiWorkspaceController::class, 'wooTest'])->middleware('throttle:5,1')->name('orders.collaboration.cy.woo.test');
    Route::post('/orders/collaboration/cy/import/woo/configure', [ChunyiWorkspaceController::class, 'wooConfigure'])->middleware('throttle:5,1')->name('orders.collaboration.cy.woo.configure');
    Route::get('/orders/collaboration/cy/import/woo/list', [ChunyiWorkspaceController::class, 'wooList'])->middleware('throttle:10,1')->name('orders.collaboration.cy.woo.list');
    Route::post('/orders/collaboration/cy/import/woo/sync', [ChunyiWorkspaceController::class, 'wooSync'])->middleware('throttle:10,1')->name('orders.collaboration.cy.woo.sync');
    Route::post('/orders/collaboration/cy/import/woo/decision', [ChunyiWorkspaceController::class, 'wooDecision'])->middleware('throttle:30,1')->name('orders.collaboration.cy.woo.decision');
    Route::get('/orders/collaboration/cy/import/template', [ChunyiWorkspaceController::class, 'template'])->name('orders.collaboration.cy.template');
    Route::post('/orders/collaboration/cy/import/preview', [ChunyiWorkspaceController::class, 'preview'])->middleware('throttle:10,1')->name('orders.collaboration.cy.preview');
    Route::post('/orders/collaboration/cy/import/confirm', [ChunyiWorkspaceController::class, 'confirm'])->middleware('throttle:5,1')->name('orders.collaboration.cy.confirm');
    Route::get('/orders/collaboration/cy/inventory', [ChunyiWorkspaceController::class, 'inventory'])->name('orders.collaboration.cy.inventory');
    Route::get('/orders/collaboration/cy/price', [ChunyiWorkspaceController::class, 'price'])->name('orders.collaboration.cy.price');
    Route::get('/orders/collaboration/cy/order', [ChunyiWorkspaceController::class, 'order'])->name('orders.collaboration.cy.order')->defaults('order_kind', 'all')->defaults('order_scope', 'collaboration')->defaults('fixed_partner', 'CHUNYI');
    Route::get('/orders/collaboration/cy/order/export', [ChunyiWorkspaceController::class, 'export'])->name('orders.collaboration.cy.export')->defaults('order_kind', 'all')->defaults('order_scope', 'collaboration')->defaults('fixed_partner', 'CHUNYI');
    Route::get('/orders/collaboration/cy/accounting', [ChunyiWorkspaceController::class, 'accounting'])->name('orders.collaboration.cy.accounting');
    Route::post('/orders/collaboration/cy/accounting/operation-fee/{order}', [ChunyiAccountingController::class, 'operationFee'])->whereNumber('order')->middleware(['can:orders.view', 'can:accounting.view', 'throttle:10,1']);
    Route::post('/orders/collaboration/cy/accounting/archives', [ChunyiAccountingController::class, 'archive'])->middleware(['can:orders.view', 'can:accounting.view', 'throttle:5,1']);
    Route::get('/orders/collaboration/cy/accounting/archives/{archive}', [ChunyiAccountingController::class, 'original'])->whereNumber('archive')->middleware(['can:orders.view', 'can:accounting.view', 'throttle:10,1']);
    Route::get('/orders/collaboration/cy/accounting/export', [ChunyiWorkspaceController::class, 'accountingExport'])->middleware('throttle:10,1')->name('orders.collaboration.cy.accounting.export');
    Route::get('/orders/collaboration/mtzn', function (Request $r) {
        ChunyiWorkspaceAccess::authorize($r->user());

        return redirect(ChunyiWorkspaceAccess::external($r->user()) ? DealerAccountAccess::landing($r->user()) : '/orders/collaboration/mtzn/order');
    })->name('orders.collaboration.mtzn');
    Route::get('/orders/collaboration/mtzn/import', [ChunyiWorkspaceController::class, 'import'])->name('orders.collaboration.mtzn.import');
    Route::get('/orders/collaboration/mtzn/order/{order}/edit', [ChunyiWorkspaceController::class, 'edit'])->whereNumber('order')->name('orders.collaboration.mtzn.edit');
    Route::patch('/orders/collaboration/mtzn/order/{order}', [ChunyiWorkspaceController::class, 'update'])->whereNumber('order')->middleware('throttle:10,1')->name('orders.collaboration.mtzn.update');
    Route::get('/orders/collaboration/mtzn/guide', [ChunyiWorkspaceController::class, 'guide'])->name('orders.collaboration.mtzn.guide');
    Route::get('/orders/collaboration/mtzn/settings', [ChunyiWorkspaceController::class, 'settings'])->name('orders.collaboration.mtzn.settings');
    Route::post('/orders/collaboration/mtzn/settings/woo/test', [ChunyiWorkspaceController::class, 'wooTest'])->middleware('throttle:5,1')->name('orders.collaboration.mtzn.woo.test');
    Route::post('/orders/collaboration/mtzn/import/woo/configure', [ChunyiWorkspaceController::class, 'wooConfigure'])->middleware('throttle:5,1')->name('orders.collaboration.mtzn.woo.configure');
    Route::get('/orders/collaboration/mtzn/import/woo/list', [ChunyiWorkspaceController::class, 'wooList'])->middleware('throttle:10,1')->name('orders.collaboration.mtzn.woo.list');
    Route::post('/orders/collaboration/mtzn/import/woo/sync', [ChunyiWorkspaceController::class, 'wooSync'])->middleware('throttle:10,1')->name('orders.collaboration.mtzn.woo.sync');
    Route::post('/orders/collaboration/mtzn/import/woo/decision', [ChunyiWorkspaceController::class, 'wooDecision'])->middleware('throttle:30,1')->name('orders.collaboration.mtzn.woo.decision');
    Route::get('/orders/collaboration/mtzn/import/template', [ChunyiWorkspaceController::class, 'template'])->name('orders.collaboration.mtzn.template');
    Route::post('/orders/collaboration/mtzn/import/preview', [ChunyiWorkspaceController::class, 'preview'])->middleware('throttle:10,1')->name('orders.collaboration.mtzn.preview');
    Route::post('/orders/collaboration/mtzn/import/confirm', [ChunyiWorkspaceController::class, 'confirm'])->middleware('throttle:5,1')->name('orders.collaboration.mtzn.confirm');
    Route::get('/orders/collaboration/mtzn/inventory', [ChunyiWorkspaceController::class, 'inventory'])->name('orders.collaboration.mtzn.inventory');
    Route::get('/orders/collaboration/mtzn/price', [ChunyiWorkspaceController::class, 'price'])->name('orders.collaboration.mtzn.price');
    Route::get('/orders/collaboration/mtzn/order', [ChunyiWorkspaceController::class, 'order'])->name('orders.collaboration.mtzn.order')->defaults('order_kind', 'all')->defaults('order_scope', 'collaboration')->defaults('fixed_partner', 'MTZN');
    Route::get('/orders/collaboration/mtzn/order/export', [ChunyiWorkspaceController::class, 'export'])->name('orders.collaboration.mtzn.export')->defaults('order_kind', 'all')->defaults('order_scope', 'collaboration')->defaults('fixed_partner', 'MTZN');
    Route::get('/orders/collaboration/mtzn/accounting', [ChunyiWorkspaceController::class, 'accounting'])->name('orders.collaboration.mtzn.accounting');
    Route::get('/orders/collaboration/mtzn/accounting/export', [ChunyiWorkspaceController::class, 'accountingExport'])->middleware('throttle:10,1')->name('orders.collaboration.mtzn.accounting.export');
    Route::get('/orders/collaboration', [OrderController::class, 'index'])->middleware('can:orders.view')->name('orders.collaboration')->defaults('order_kind', 'all')->defaults('order_scope', 'collaboration');
    Route::patch('/orders/collaboration/shipment-notifications', [OrderController::class, 'setShipmentNotifications'])->middleware(['can:orders.view', 'can:orders.edit', 'throttle:100,1'])->name('orders.collaboration.shipment-notifications');
    Route::get('/orders/collaboration/partners', [OrderCollaborationPartnerController::class, 'index'])->middleware('can:orders.view')->name('orders.collaboration.partners');
    Route::post('/orders/collaboration/partners', [OrderCollaborationPartnerController::class, 'store'])->middleware('can:system.permissions.manage')->name('orders.collaboration.partners.store');
    Route::patch('/orders/collaboration/partners/{partner}', [OrderCollaborationPartnerController::class, 'update'])->middleware('can:system.permissions.manage')->name('orders.collaboration.partners.update');
    Route::get('/orders/collaboration/amazon-shipment-export', [OrderAmazonShipmentController::class, 'export'])->middleware('can:orders.view')->name('orders.collaboration.amazon-shipment-export');
    Route::get('/orders/collaboration/export', [OrderController::class, 'export'])->middleware('can:orders.view')->name('orders.export.collaboration')->defaults('order_kind', 'all')->defaults('order_scope', 'collaboration');
    Route::get('/orders/procurement', [OrderController::class, 'index'])->middleware('can:orders.view')->name('orders.procurement')->defaults('order_kind', 'all')->defaults('order_scope', 'external_warehouse');
    Route::patch('/orders/{order}/address', [OrderAddressController::class, 'updateDerived'])
        ->middleware(['can:orders.view', 'can:orders.content.update'])->whereNumber('order')->name('orders.derived.address.update');
    Route::post('/orders/{order}/address/sync-children', [OrderAddressController::class, 'syncOriginalChildren'])
        ->middleware(['can:orders.view', 'can:orders.content.update'])->whereNumber('order')->name('orders.address.sync-children');
    Route::get('/orders/{order}', [OrderController::class, 'showAny'])->middleware('can:orders.view')->whereNumber('order')->name('orders.show');
    Route::get('/orders/procurement/export', [OrderController::class, 'export'])->middleware('can:orders.view')->name('orders.export.procurement')->defaults('order_kind', 'all')->defaults('order_scope', 'external_warehouse');
    Route::get('/customers/orders', [OrderController::class, 'index'])->middleware('can:orders.view')->name('customers.orders')->defaults('order_kind', 'customer');
    Route::get('/customers/orders/create', [OrderController::class, 'create'])->middleware('can:orders.create')->name('customers.orders.create')->defaults('order_kind', 'customer');
    Route::post('/customers/orders', [OrderController::class, 'store'])->middleware('can:orders.create')->name('orders.store.customers')->defaults('order_kind', 'customer');
    Route::get('/customers/orders/export', [OrderController::class, 'export'])->middleware(['can:customers.export', 'can:system.permissions.manage'])->name('orders.export')->defaults('order_kind', 'customer');
    Route::get('/customers/orders/{order}', [OrderController::class, 'show'])->middleware('can:orders.view')->where('order', '[A-Z]{3}-[0-9]{8}-[A-Z0-9]{6}|[0-9]+')->name('customers.orders.show')->defaults('order_kind', 'customer');
    Route::post('/customers/orders/{order}/refresh-website', [WooCommerceInboundController::class, 'refreshExisting'])
        ->middleware(['can:orders.view', 'throttle:10,1'])->whereNumber('order')->name('customers.orders.refresh-website');
    Route::post('/customers/orders/{order}/notes', [OrderNoteController::class, 'store'])->middleware(['can:orders.view', 'throttle:30,1'])->whereNumber('order')->name('customers.orders.notes.store')->defaults('order_kind', 'customer');
    Route::post('/customers/orders/{order}/items/preview', [OrderController::class, 'previewItemAmendment'])->middleware('can:orders.content.update')->whereNumber('order')->name('customers.orders.items.preview')->defaults('order_kind', 'customer');
    Route::patch('/customers/orders/{order}', [OrderController::class, 'update'])->middleware('can:orders.content.update')->where('order', '[A-Z]{3}-[0-9]{8}-[A-Z0-9]{6}|[0-9]+')->name('orders.update.customers')->defaults('order_kind', 'customer');

    Route::get('/kol/logistics', [KolLogisticsController::class, 'index'])->middleware('can:kol.view')->name('kol.logistics');
    Route::get('/kol/orders/link-preview', KolOrderLinkPreviewController::class)->middleware(['can:orders.view', 'can:kol.views.manage'])->name('kol.orders.link-preview');
    Route::get('/kol/orders', [OrderController::class, 'index'])->middleware('can:orders.view')->name('kol.orders')->defaults('order_kind', 'kol_fulfillment');
    Route::get('/kol/orders/kol-address', [OrderController::class, 'kolAddress'])->middleware(['can:orders.create', 'can:kol.view', 'throttle:60,1'])->name('kol.orders.kol-address');
    Route::get('/kol/orders/kol-search', [OrderController::class, 'searchKolOptions'])->middleware(['can:orders.create', 'can:kol.view', 'throttle:60,1'])->name('kol.orders.kol-search');
    Route::get('/kol/orders/create', [OrderController::class, 'create'])->middleware('can:orders.create')->name('kol.orders.create')->defaults('order_kind', 'kol_fulfillment');
    Route::post('/kol/orders', [OrderController::class, 'store'])->middleware('can:orders.create')->name('orders.store')->defaults('order_kind', 'kol_fulfillment');
    Route::get('/kol/orders/{order}', [OrderController::class, 'show'])->middleware('can:orders.view')->where('order', '[A-Z]{3}-[0-9]{8}-[A-Z0-9]{6}|KOL[0-9]{8}-[0-9]{3}|[0-9]+')->name('kol.orders.show')->defaults('order_kind', 'kol_fulfillment');
    Route::post('/kol/orders/{order}/notes', [OrderNoteController::class, 'store'])->middleware(['can:orders.view', 'throttle:30,1'])->whereNumber('order')->name('kol.orders.notes.store')->defaults('order_kind', 'kol_fulfillment');
    Route::post('/kol/orders/{order}/items/preview', [OrderController::class, 'previewItemAmendment'])->middleware('can:orders.content.update')->whereNumber('order')->name('kol.orders.items.preview')->defaults('order_kind', 'kol_fulfillment');
    Route::patch('/kol/orders/{order}', [OrderController::class, 'update'])->middleware('can:orders.content.update')->name('orders.update')->defaults('order_kind', 'kol_fulfillment');
});
