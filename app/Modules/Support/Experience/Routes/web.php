<?php

use App\Modules\Support\Experience\Controllers\CustomerSupportTicketController;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth'])->prefix('/customers/library/{customer}/support-tickets')->name('customers.support-tickets.')->group(function (): void {
    Route::get('/create', [CustomerSupportTicketController::class, 'create'])->middleware('can:customers.operate')->name('create');
    Route::post('/', [CustomerSupportTicketController::class, 'store'])->middleware('can:customers.operate')->name('store');
    Route::get('/{ticket}', [CustomerSupportTicketController::class, 'show'])->middleware('can:customers.view')->name('show');
    Route::get('/{ticket}/edit', [CustomerSupportTicketController::class, 'edit'])->middleware('can:customers.operate')->name('edit');
    Route::patch('/{ticket}', [CustomerSupportTicketController::class, 'update'])->middleware('can:customers.operate')->name('update');
});

Route::middleware(['web', 'auth'])->prefix('/ticket-os')->name('ticket-os.')->group(function (): void {
    Route::get('/reports', [\App\Modules\Support\Experience\Controllers\TicketOperationsReportController::class, 'index'])->name('reports.index');
    Route::get('/overview', [\App\Modules\Support\Experience\Controllers\TicketOperationsReportController::class, 'overview'])->name('overview.index');
    Route::get('/overview/tickets/{ticket}/preview', [\App\Modules\Support\Experience\Controllers\TicketOperationsReportController::class, 'preview'])->whereNumber('ticket')->name('overview.ticket-preview');
    Route::get('/reports/export', [\App\Modules\Support\Experience\Controllers\TicketOperationsReportController::class, 'export'])->name('reports.export');
    Route::get('/lost-parcels', [\App\Modules\Support\Experience\Controllers\TicketLostParcelController::class, 'index'])->name('lost-parcels.index');
    Route::post('/lost-parcels', [\App\Modules\Support\Experience\Controllers\TicketLostParcelController::class, 'store'])->name('lost-parcels.store');
    Route::get('/factory-cases/export-csv', [\App\Modules\Support\Experience\Controllers\TicketFactoryCaseController::class, 'csvAll'])->name('factory-cases.csv-all');
    Route::get('/lost-parcels/export-csv', [\App\Modules\Support\Experience\Controllers\TicketLostParcelController::class, 'csv'])->name('lost-parcels.csv');
    Route::get('/lost-parcels/export', [\App\Modules\Support\Experience\Controllers\TicketLostParcelController::class, 'export'])->name('lost-parcels.export');
    Route::patch('/lost-parcels/{record}/complete', [\App\Modules\Support\Experience\Controllers\TicketLostParcelController::class, 'complete'])->whereNumber('record')->name('lost-parcels.complete');
    Route::get('/{ticket}/factory-cases', [\App\Modules\Support\Experience\Controllers\TicketFactoryCaseController::class, 'index'])->whereNumber('ticket')->name('factory-cases.index');
    Route::get('/{ticket}/factory-cases/export-csv', [\App\Modules\Support\Experience\Controllers\TicketFactoryCaseController::class, 'csv'])->whereNumber('ticket')->name('factory-cases.csv');
    Route::post('/{ticket}/factory-cases', [\App\Modules\Support\Experience\Controllers\TicketFactoryCaseController::class, 'store'])->whereNumber('ticket')->name('factory-cases.store');
    Route::get('/{ticket}/factory-cases/{case}/evidence', [\App\Modules\Support\Experience\Controllers\TicketFactoryCaseController::class, 'evidence'])->whereNumber('ticket')->whereNumber('case')->name('factory-cases.evidence');
    Route::post('/{ticket}/factory-cases/{case}/export', [\App\Modules\Support\Experience\Controllers\TicketFactoryCaseController::class, 'export'])->whereNumber('ticket')->whereNumber('case')->name('factory-cases.export');
    Route::get('/', [\App\Modules\Support\Experience\Controllers\TicketWorkbenchController::class, 'index'])->name('index');
    Route::post('/orders/search', [\App\Modules\Support\Experience\Controllers\TicketWorkbenchController::class, 'searchOrders'])->middleware('throttle:60,1')->name('orders.search');
    Route::get('/quality', [\App\Modules\Support\Experience\Controllers\TicketWorkbenchController::class, 'quality'])->name('quality');
    Route::post('/', [\App\Modules\Support\Experience\Controllers\TicketWorkbenchController::class, 'store'])->name('store');
    Route::get('/{ticket}', [\App\Modules\Support\Experience\Controllers\TicketWorkbenchController::class, 'show'])->whereNumber('ticket')->name('show');
    Route::patch('/{ticket}', [\App\Modules\Support\Experience\Controllers\TicketWorkbenchController::class, 'update'])->whereNumber('ticket')->name('update');
    Route::post('/{ticket}/orders', [\App\Modules\Support\Experience\Controllers\TicketWorkbenchController::class, 'link'])->whereNumber('ticket')->name('orders.link');
    Route::post('/{ticket}/diagnoses', [\App\Modules\Support\Experience\Controllers\TicketWorkbenchController::class, 'diagnose'])->whereNumber('ticket')->name('diagnose');
    Route::post('/{ticket}/notes', [\App\Modules\Support\Experience\Controllers\TicketWorkbenchController::class, 'note'])->whereNumber('ticket')->name('note');
});
