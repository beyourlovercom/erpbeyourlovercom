<?php

namespace App\Modules\B2b\Providers;

use Illuminate\Support\ServiceProvider;

final class B2bServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/../Experience/Routes/web.php');
    }
}
