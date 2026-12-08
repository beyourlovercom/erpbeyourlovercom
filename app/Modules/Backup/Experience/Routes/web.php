<?php

use App\Modules\Backup\Experience\Controllers\BackupController;
use App\Modules\Backup\Experience\Controllers\FullBackupController;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth', 'can:backup.view'])->group(function (): void {
    Route::get('/settings/backup', [BackupController::class, 'index'])->name('backup.index');
    Route::get('/setting/backup', fn () => redirect()->route('backup.index'))->name('backup.legacy');
    Route::get('/settings/backup/files', [BackupController::class, 'files'])->middleware(['can:backup.manage', 'can:backup.create', 'can:backup.download'])->name('backup.files');
    Route::post('/settings/backup/create', [BackupController::class, 'create'])->middleware(['can:backup.manage', 'can:backup.create', 'can:backup.download'])->name('backup.create');
    Route::get('/settings/backup/file', [BackupController::class, 'file'])->middleware(['can:backup.manage', 'can:backup.create', 'can:backup.download'])->name('backup.file');
    Route::post('/settings/backup/download', [BackupController::class, 'download'])->middleware(['can:backup.manage', 'can:backup.create', 'can:backup.download'])->name('backup.download');
    Route::middleware(['can:backup.manage', 'can:backup.create', 'can:backup.download'])->group(function (): void {
        Route::get('/settings/backup/full', [FullBackupController::class, 'index'])->name('backup.full.index');
        Route::post('/settings/backup/full', [FullBackupController::class, 'create'])->name('backup.full.create');
        Route::get('/settings/backup/full/{runId}/download', [FullBackupController::class, 'download'])->whereNumber('runId')->name('backup.full.download');
    });
    if (app()->environment('testing') && config('backup.restore.synthetic_local_enabled') === true) {
        Route::middleware(['can:backup.manage', 'can:backup.restore'])->group(function (): void {
            Route::post('/settings/backup/local-restore/upload', [\App\Modules\Backup\Experience\Controllers\LocalRestoreController::class, 'upload']);
            Route::post('/settings/backup/local-restore/{id}/approve', [\App\Modules\Backup\Experience\Controllers\LocalRestoreController::class, 'approve'])->where('id', '[a-f0-9]{32}');
            Route::get('/settings/backup/local-restore/{id}', [\App\Modules\Backup\Experience\Controllers\LocalRestoreController::class, 'status'])->where('id', '[a-f0-9]{32}');
        });
    }
    Route::put('/settings/backup/automatic', [BackupController::class, 'updateAutomaticBackup'])->middleware('can:backup.manage')->name('backup.automatic.update');
});
