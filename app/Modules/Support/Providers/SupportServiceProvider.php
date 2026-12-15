<?php

namespace App\Modules\Support\Providers;

use Illuminate\Support\ServiceProvider;

final class SupportServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(\App\Modules\Support\Application\TicketOS\MailThreadReader::class, fn($app)=> $app->make(\App\Modules\Support\Application\TicketOS\NativeMailThreadReader::enabled() ? \App\Modules\Support\Application\TicketOS\NativeMailThreadReader::class : \App\Modules\Support\Application\TicketOS\OfflineMailThreadReader::class));
        $this->app->singleton(\App\Modules\Support\Application\SupportTicketService::class);
        $this->app->singleton(\App\Modules\Support\Application\CustomerSupportProjection::class);
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/../Experience/Routes/web.php');
    }
}
