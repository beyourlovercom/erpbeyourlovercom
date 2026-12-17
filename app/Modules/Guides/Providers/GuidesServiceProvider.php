<?php

namespace App\Modules\Guides\Providers;

use Illuminate\Support\ServiceProvider;

final class GuidesServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/../Experience/Routes/web.php');
        if ($this->app->runningInConsole()) {
            $this->commands([\App\Modules\Guides\Experience\Console\Commands\ImportRestockManualCommand::class, \App\Modules\Guides\Experience\Console\Commands\ImportHelpCenterCommand::class, \App\Modules\Guides\Experience\Console\Commands\ImportTrackingManualCommand::class, \App\Modules\Guides\Experience\Console\Commands\ImportRestockGapManualCommand::class, \App\Modules\Guides\Experience\Console\Commands\ImportRestockGapSettingsManualCommand::class, \App\Modules\Guides\Experience\Console\Commands\ImportCountryCarrierRulesManualCommand::class, \App\Modules\Guides\Experience\Console\Commands\ImportLogisticsCostControlManualCommand::class, \App\Modules\Guides\Experience\Console\Commands\ImportBillingManagerCoreManualCommand::class, \App\Modules\Guides\Experience\Console\Commands\ImportBillingManagerFinanceManualCommand::class, \App\Modules\Guides\Experience\Console\Commands\ImportTicketOsManualCommand::class]);
        }
    }
}
