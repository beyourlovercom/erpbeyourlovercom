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
    Route::get('/', [\App\Modules\Support\Experience\Controllers\TicketWorkbenchController::class, 'index'])->name('index');
    Route::get('/mail/inbox', [\App\Modules\Support\Experience\Controllers\TicketMailController::class, 'inbox'])->name('mail.inbox');
    Route::get('/{ticket}/mail', [\App\Modules\Support\Experience\Controllers\TicketMailController::class, 'index'])->whereNumber('ticket')->name('mail.index');
    Route::post('/{ticket}/mail', [\App\Modules\Support\Experience\Controllers\TicketMailController::class, 'link'])->whereNumber('ticket')->name('mail.link');
    Route::get('/{ticket}/mail/{link}', [\App\Modules\Support\Experience\Controllers\TicketMailController::class, 'messages'])->whereNumber(['ticket','link'])->name('mail.messages');
    Route::get('/claims', [\App\Modules\Support\Experience\Controllers\TicketClaimController::class, 'index'])->name('claims.index');
    Route::get('/claims/{claim}', [\App\Modules\Support\Experience\Controllers\TicketClaimController::class, 'show'])->whereNumber('claim')->name('claims.show');
    Route::post('/claims/{claim}/events', [\App\Modules\Support\Experience\Controllers\TicketClaimController::class, 'event'])->whereNumber('claim')->name('claims.event');
    Route::post('/{ticket}/claims', [\App\Modules\Support\Experience\Controllers\TicketClaimController::class, 'store'])->whereNumber('ticket')->name('claims.store');
    Route::get('/reports', [\App\Modules\Support\Experience\Controllers\TicketReportController::class, 'index'])->name('reports.index');
    Route::get('/reports/export', [\App\Modules\Support\Experience\Controllers\TicketReportController::class, 'export'])->name('reports.export');
    Route::post('/reports/freeze', [\App\Modules\Support\Experience\Controllers\TicketReportController::class, 'freeze'])->name('reports.freeze');
    Route::get('/quality', [\App\Modules\Support\Experience\Controllers\TicketWorkbenchController::class, 'quality'])->name('quality');
    Route::post('/', [\App\Modules\Support\Experience\Controllers\TicketWorkbenchController::class, 'store'])->name('store');
    Route::get('/{ticket}', [\App\Modules\Support\Experience\Controllers\TicketWorkbenchController::class, 'show'])->whereNumber('ticket')->name('show');
    Route::patch('/{ticket}', [\App\Modules\Support\Experience\Controllers\TicketWorkbenchController::class, 'update'])->whereNumber('ticket')->name('update');
    Route::post('/{ticket}/orders', [\App\Modules\Support\Experience\Controllers\TicketWorkbenchController::class, 'link'])->whereNumber('ticket')->name('orders.link');
    Route::post('/{ticket}/diagnoses', [\App\Modules\Support\Experience\Controllers\TicketWorkbenchController::class, 'diagnose'])->whereNumber('ticket')->name('diagnose');
    Route::post('/{ticket}/notes', [\App\Modules\Support\Experience\Controllers\TicketWorkbenchController::class, 'note'])->whereNumber('ticket')->name('note');
});
