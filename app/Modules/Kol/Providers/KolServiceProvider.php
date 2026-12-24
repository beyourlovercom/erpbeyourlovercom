<?php

namespace App\Modules\Kol\Providers;

use App\Modules\Kol\Application\Contracts\AffiliateCommissionEvidenceReader;
use App\Modules\Kol\Application\Contracts\AffiliateWpGateway;
use App\Modules\Kol\Application\Contracts\WelcomeMailTransport;
use App\Modules\Kol\Application\Contracts\WooCouponSettingsGateway;
use App\Modules\Kol\Application\Contracts\WooEmailManagementGateway;
use App\Modules\Kol\Experience\Console\Commands\AffiliateAccountPreviewCommand;
use App\Modules\Kol\Experience\Console\Commands\AffiliateWpHealthCommand;
use App\Modules\Kol\Experience\Console\Commands\ApplyKolAffiliateBindingProductionCommand;
use App\Modules\Kol\Experience\Console\Commands\ResolveReferralOrdersCommand;
use App\Modules\Kol\Infrastructure\AffiliateWp\HttpAffiliateWpGateway;
use App\Modules\Kol\Infrastructure\AffiliateWp\LocalUatAffiliateWpGateway;
use App\Modules\Kol\Infrastructure\EloquentAffiliateCommissionEvidenceReader;
use App\Modules\Kol\Infrastructure\WooCommerce\HttpWooCouponSettingsGateway;
use App\Modules\Kol\Infrastructure\WooCommerce\LocalUatWooCouponSettingsGateway;
use Illuminate\Support\ServiceProvider;

final class KolServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(AffiliateCommissionEvidenceReader::class, EloquentAffiliateCommissionEvidenceReader::class);
        $gateway = $this->app->environment(['local', 'testing']) && (bool) config('services.andy_core.uat_fake', false)
            ? LocalUatAffiliateWpGateway::class
            : HttpAffiliateWpGateway::class;

        $this->app->bind(AffiliateWpGateway::class, $gateway);
        $this->app->bind(WelcomeMailTransport::class, HttpAffiliateWpGateway::class);
        $this->app->bind(WooEmailManagementGateway::class, HttpAffiliateWpGateway::class);
        $this->app->bind(WooCouponSettingsGateway::class,
            $this->app->environment(['local', 'testing']) && (bool) config('services.andy_core.uat_fake', false)
                ? LocalUatWooCouponSettingsGateway::class
                : HttpWooCouponSettingsGateway::class);
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/../Experience/Routes/web.php');

        if ($this->app->runningInConsole()) {
            $this->commands([\App\Modules\Kol\Experience\Console\ImportKolHistoricalArchiveCommand::class, AffiliateWpHealthCommand::class, AffiliateAccountPreviewCommand::class, ApplyKolAffiliateBindingProductionCommand::class, ResolveReferralOrdersCommand::class]);
        }
    }
}
