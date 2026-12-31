<?php

use App\Modules\Identity\Experience\Controllers\AccountController;
use App\Modules\Identity\Experience\Controllers\MailboxSettingsController;
use App\Modules\Identity\Experience\Controllers\MailboxWorkspaceController;
use App\Modules\Identity\Experience\Controllers\OriginalErpIdentityController;
use App\Modules\Identity\Experience\Controllers\RolePermissionsController;
use App\Modules\Identity\Experience\Controllers\UserController;
use Illuminate\Support\Facades\Route;


Route::domain('mail.beyourlover.com')->match(['GET','POST','PATCH','DELETE','PUT'], '/internal/mail-native/gateway', [\App\Modules\Identity\Experience\Controllers\MailNativeGatewayController::class,'gateway'])->middleware('throttle:120,1,mail-native')->name('mail.native.gateway');

Route::domain('mail.beyourlover.com')->match(['GET','POST','PATCH','DELETE','PUT'], '/internal/mail-native/vita-gateway', [\App\Modules\Identity\Experience\Controllers\VitaMailGatewayController::class,'gateway'])->middleware('throttle:120,1,mail-vita-native')->name('mail.native.vita.gateway');

Route::middleware(['web', 'auth'])->group(function (): void {
    Route::get('/mail/vita', [\App\Modules\Identity\Experience\Controllers\VitaMailGatewayController::class,'launch'])->name('mail.native.vita.launch');
    // Self-only authenticated projection for ERP2 Dev verification.
    // No arbitrary user selector or Production business/order read API.
    Route::get('/_erp2/identity', OriginalErpIdentityController::class)
        ->name('erp2.original.identity');

    // Restore the existing production-only Greta sender overlay without altering its ACL.
    if (class_exists(\App\Modules\Identity\Experience\Controllers\GretaAliasController::class)) {
        Route::prefix('/exmail/greta')->controller(\App\Modules\Identity\Experience\Controllers\GretaAliasController::class)
            ->middleware('throttle:60,1,greta-alias')->group(function (): void {
                Route::get('/', 'page')->name('mail.greta.alias');
                Route::get('/inbox/{before?}', 'inbox')->where('before','[a-f0-9]{32}');
                Route::get('/messages/{message}', 'detail')->where('message','[a-f0-9]{32}');
                Route::get('/messages/{message}/attachments/{part}', 'attachment')->where(['message'=>'[a-f0-9]{32}','part'=>'[0-9]{1,6}']);
                Route::get('/sent/{job?}', 'sent')->where('job','[a-f0-9]{32}');
                Route::get('/send-status/{job}', 'composeStatus')->where('job','[a-f0-9]{32}');
                Route::post('/send', 'compose')->middleware('throttle:10,1,greta-send');
            });
    }
    // Read-only delegation: never routes to the owner actor or mutation endpoints.
    Route::prefix('/exmail/greta/andy-read')->controller(\App\Modules\Identity\Experience\Controllers\GretaAndyReadController::class)
        ->middleware('throttle:60,1,greta-andy-read')->group(function (): void {
            Route::get('/', 'page')->name('mail.greta.andy-read');
            Route::get('/{folder}/{message}/attachments/{part}', 'attachment')->where(['folder'=>'inbox|sent','message'=>'[a-f0-9]{32}','part'=>'[0-9]{1,6}']);
            Route::get('/{folder}/messages/{message}', 'message')->where(['folder'=>'inbox|sent','message'=>'[a-f0-9]{32}']);
            Route::get('/{folder}/{before?}', 'folder')->where(['folder'=>'inbox|sent','before'=>'[a-f0-9]{32}']);
        });
    Route::get('/mail', [MailboxWorkspaceController::class, 'home'])->middleware('throttle:30,1,mail-index')->name('mail.index');
    Route::get('/mail/workspace', [MailboxWorkspaceController::class, 'home'])->middleware('throttle:30,1,mail-index')->name('mail.workspace');
    Route::get('/mail/workspace/{mailbox}', [MailboxWorkspaceController::class, 'index'])
        ->where('mailbox', '[a-f0-9]{32}')->middleware('throttle:30,1,mail-index')->name('mail.workspace.show');
    Route::get('/mail/settings', [MailboxSettingsController::class, 'index'])->name('mail.settings');
    Route::get('/mail/settings/signatures', [\App\Modules\Identity\Experience\Controllers\MailSignatureController::class,'index'])->middleware('throttle:30,1,mail-signature')->name('mail.signatures.index');
    Route::get('/mail/signatures/current/{mailbox}', [\App\Modules\Identity\Experience\Controllers\MailSignatureController::class,'current'])->where('mailbox','(?:[a-f0-9]{32}|greta)')->middleware('throttle:60,1,mail-signature')->name('mail.signatures.current');
    Route::post('/mail/settings/signatures/{key}/preview', [\App\Modules\Identity\Experience\Controllers\MailSignatureController::class,'preview'])->where('key','[a-f0-9]{64}')->middleware('throttle:30,1,mail-signature')->name('mail.signatures.preview');
    Route::post('/mail/settings/signatures/{key}', [\App\Modules\Identity\Experience\Controllers\MailSignatureController::class,'save'])->where('key','[a-f0-9]{64}')->middleware('throttle:20,1,mail-signature')->name('mail.signatures.save');
    Route::get('/mail/contacts', [\App\Modules\Identity\Experience\Controllers\MailContactsController::class, 'index'])->middleware('throttle:60,1,mail-contacts')->name('mail.contacts.index');
    Route::put('/mail/contacts', [\App\Modules\Identity\Experience\Controllers\MailContactsController::class, 'save'])->middleware('throttle:30,1,mail-contacts')->name('mail.contacts.save');
    Route::get('/mail/{entry}', [MailboxWorkspaceController::class, 'entry'])
        ->whereIn('entry', \App\Modules\Identity\Application\ExmailDirectory::keys())
        ->middleware('throttle:30,1,mail-index')->name('mail.entry');

    Route::prefix('/account/mailboxes')->name('account.mailboxes.')->group(function (): void {
        Route::get('/', [\App\Modules\Identity\Experience\Controllers\MailboxSettingsController::class, 'index'])->name('index');
        Route::get('/data', [\App\Modules\Identity\Experience\Controllers\MailboxSettingsController::class, 'data'])->middleware('throttle:30,1,mailbox-data')->name('data');
        Route::post('/provision', [\App\Modules\Identity\Experience\Controllers\MailboxSettingsController::class, 'provision'])->middleware('throttle:10,1,mailbox-provision')->name('provision');
        Route::post('/{mailbox}/settings', [\App\Modules\Identity\Experience\Controllers\MailboxSettingsController::class, 'update'])->where('mailbox','[a-f0-9]{32}')->middleware('throttle:10,1,mailbox-settings')->name('update');
        Route::post('/{mailbox}/grants', [\App\Modules\Identity\Experience\Controllers\MailboxSettingsController::class, 'grant'])->where('mailbox','[a-f0-9]{32}')->middleware('throttle:20,1,mailbox-grants')->name('grants');
        Route::post('/{mailbox}/default', [\App\Modules\Identity\Experience\Controllers\MailboxSettingsController::class, 'defaultSender'])->where('mailbox','[a-f0-9]{32}')->middleware('throttle:20,1,mailbox-default')->name('default');
        Route::post('/{mailbox}/test', [\App\Modules\Identity\Experience\Controllers\MailboxSettingsController::class, 'testConnection'])->where('mailbox','[a-f0-9]{32}')->middleware('throttle:5,1,mailbox-test')->name('test');
    });

    Route::prefix('/account/mailboxes/{mailbox}/workspace')->name('account.mailboxes.workspace.')
        ->where(['mailbox'=>'[a-f0-9]{32}'])->controller(MailboxWorkspaceController::class)->group(function (): void {
            Route::get('/', 'index')->middleware('throttle:30,1,mail-index')->name('index');
            Route::match(['get','post'], '/tags', 'tags')->middleware('throttle:120,1,mail-tags')->name('tags');
            Route::post('/messages/{message}/orders', 'orders')->where('message','[a-f0-9]{32}')->middleware(['can:orders.view','throttle:60,1,mail-orders'])->name('orders');
            Route::post('/folders/{folder}/search', 'folderSearch')->whereIn('folder',['inbox','sent','all_mail'])->middleware('throttle:30,1,mail-folder-search')->name('folder-search');
            Route::get('/folders/{folder}', 'folder')->whereIn('folder',['inbox','sent'])->middleware('throttle:60,1,mail-folder')->name('folder');
            Route::get('/sync/{folder}', 'sync')->whereIn('folder',['inbox','sent'])->middleware('throttle:60,1,mail-sync-status')->name('sync-status');
            Route::post('/sync/{folder}', 'sync')->whereIn('folder',['inbox','sent'])->middleware('throttle:10,1,mail-sync')->name('sync');
            Route::post('/bulk-read-state','bulkRead')->middleware('throttle:30,1,mail-bulk-read')->name('bulk-read-state');
            Route::post('/statuses','statuses')->middleware('throttle:60,1,mail-status')->name('statuses');
            Route::post('/messages/{message}/star','star')->where('message','[a-f0-9]{32}')->middleware('throttle:120,1,mail-star')->name('star');
            Route::post('/messages/{message}/read-state', 'markRead')->where('message','[a-f0-9]{32}')->middleware('throttle:120,1,mail-read-state')->name('read-state');
            Route::post('/messages/{message}/customer-communication', 'customerCommunication')->where('message','[a-f0-9]{32}')->middleware('throttle:20,1,mail-customer-communication')->name('customer-communication');
            Route::post('/messages/{message}/conversation', 'conversation')->where('message','[a-f0-9]{32}')->middleware('throttle:20,1,mail-conversation')->name('conversation');
            Route::get('/messages/{message}', 'message')->where('message','[a-f0-9]{32}')->middleware('throttle:60,1,mail-message')->name('message');
            Route::get('/messages/{message}/attachments/{part}', 'attachment')->where(['message'=>'[a-f0-9]{32}','part'=>'[0-9]{1,6}'])->middleware('throttle:20,1,mail-attachment')->name('attachment');
            Route::get('/outbox/{job?}', 'outbox')->where('job','[a-f0-9]{32}')->middleware('throttle:60,1,mail-outbox')->name('outbox');
            Route::post('/outbox', 'send')->middleware('throttle:10,1,mail-send')->name('send');
            Route::post('/outbox/recover', 'recoverSend')->middleware('throttle:30,1,mail-send-recover')->name('recover-send');
        });

    Route::get('/account/profile', [AccountController::class, 'profile'])->name('account.profile');
    Route::match(['put', 'patch'], '/account/profile', [AccountController::class, 'updateProfile'])->name('account.profile.update');
    Route::get('/account/password', [AccountController::class, 'password'])->name('account.password');
    Route::put('/account/password', [AccountController::class, 'updatePassword'])->name('account.password.update');
});

Route::middleware(['web', 'auth', 'can:system.permissions.manage'])->group(function (): void {
    Route::get('/settings/users', [UserController::class, 'index'])->name('user.index');
    Route::get('/settings/users/create', [UserController::class, 'create'])->name('user.create');
    Route::post('/settings/users', [UserController::class, 'store'])->name('user.store');
    Route::get('/settings/users/{user}/edit', [UserController::class, 'edit'])->name('user.edit');
    Route::match(['put', 'patch'], '/settings/users/{user}', [UserController::class, 'update'])->name('user.update');
    Route::post('/settings/users/{user}/password', [UserController::class, 'setPassword'])->name('user.password');
    Route::post('/settings/users/{user}/role', [UserController::class, 'setRole'])->name('user.role');
    Route::post('/settings/users/{user}/permissions', [UserController::class, 'updatePermissions'])->name('user.permissions');
    Route::post('/settings/users/{user}/enable', [UserController::class, 'enable'])->name('user.enable');
    Route::post('/settings/users/{user}/disable', [UserController::class, 'disable'])->name('user.disable');
    Route::delete('/settings/users/{user}', [UserController::class, 'destroy'])->name('user.destroy');

    Route::get('/settings/roles-permissions', [RolePermissionsController::class, 'index'])->name('settings.roles-permissions');
    Route::put('/settings/roles-permissions/{preset}', [RolePermissionsController::class, 'update'])->name('settings.roles-permissions.update');
    Route::patch('/settings/roles-permissions/{preset}/modules', [RolePermissionsController::class, 'updateModule'])->name('settings.roles-permissions.modules.update');

    // Temporary GET-only compatibility redirects. Legacy mutation routes do not exist.
    Route::get('/user', fn () => redirect('/settings/users'));
    Route::get('/user/create', fn () => redirect('/settings/users/create'));
    Route::get('/user/{user}/edit', fn (string $user) => redirect("/settings/users/{$user}/edit"));
});
