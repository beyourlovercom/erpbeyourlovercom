<?php

use App\Modules\Traffic\Experience\Controllers\BossDashboardController;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth', 'can:marketing.view'])
    ->get('/marketing/traffic', BossDashboardController::class)
    ->name('traffic.boss-dashboard');

Route::middleware(['web', 'auth', 'can:marketing.view'])
    ->get('/ana', \App\Modules\Traffic\Experience\Controllers\AnalyticsEntryController::class)
    ->name('analytics.entry');

Route::middleware(['web', 'auth', 'can:marketing.view'])
    ->get('/ana/native', [\App\Modules\Traffic\Experience\Controllers\AnalyticsEntryController::class, 'native'])
    ->name('analytics.native');

Route::middleware(['web', 'auth', 'can:marketing.view'])
    ->get('/ana/workspace', [\App\Modules\Traffic\Experience\Controllers\AnalyticsEntryController::class, 'workspace'])
    ->name('analytics.workspace');
