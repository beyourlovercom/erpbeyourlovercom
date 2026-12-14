<?php

namespace App\Modules\Logistics\Providers;

use App\Modules\Inventory\Application\Contracts\InventoryAvailabilityReader;
use App\Modules\Logistics\Application\Reshipment\ReshipmentProviderRegistry;
use App\Modules\Logistics\Application\Xlwms\XlwmsReissueAdapter;
use App\Modules\Logistics\Application\CarrierRoutingPolicy;
use App\Modules\Logistics\Application\Contracts\CarrierBillingEvidenceReader;
use App\Modules\Logistics\Application\Contracts\DeliveryEvidenceGateway;
use App\Modules\Logistics\Application\Contracts\FulfillmentOriginEvidenceReader;
use App\Modules\Logistics\Application\Contracts\LastMileEstimateEvidenceReader;
use App\Modules\Logistics\Application\Contracts\OverseasHandlingEvidenceReader;
use App\Modules\Logistics\Application\FulfillmentPlanCostEstimator;
use App\Modules\Logistics\Application\FulfillmentPlanPreviewService;
use App\Modules\Logistics\Application\UsFulfillmentZoneResolver;
use App\Modules\Logistics\Application\WarehouseRoutingPolicy;
use App\Modules\Logistics\Experience\Console\Commands\BackfillCustomerHistoricalShipmentsCommand;
use App\Modules\Logistics\Experience\Console\Commands\BackfillHistoricalFulfillmentShipmentsCommand;
use App\Modules\Logistics\Experience\Console\Commands\ImportCarrierBillCommand;
use App\Modules\Logistics\Experience\Console\Commands\RepairProductionUatFulfillmentCommand;
use App\Modules\Logistics\Experience\Console\Commands\SyncDeliveryEvidenceCommand;
use App\Modules\Logistics\Experience\Console\Commands\SyncSpeedaDeliveryCommand;
use App\Modules\Logistics\Experience\Console\Commands\VerifyXlwmsOutboundReadOnlyCommand;
use App\Modules\Logistics\Infrastructure\AfterShipBrandedPageDeliveryEvidenceGateway;
use App\Modules\Logistics\Infrastructure\ShipOut\ShipOutReadOnlyGateway;
use App\Modules\Logistics\Infrastructure\ShipOut\ShipOutSandboxOutboundTransport;
use App\Modules\Logistics\Infrastructure\EloquentCarrierBillingEvidenceReader;
use App\Modules\Logistics\Infrastructure\EloquentFulfillmentOriginEvidenceReader;
use App\Modules\Logistics\Infrastructure\EloquentLastMileEstimateEvidenceReader;
use App\Modules\Logistics\Infrastructure\EloquentOverseasHandlingEvidenceReader;
use Illuminate\Support\ServiceProvider;
use App\Modules\Logistics\Infrastructure\Xlwms\XlwmsOmsWebGateway;

final class LogisticsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Mapping identity is independent from inventory; run only after the product is committed.
        \App\Modules\Products\Infrastructure\Models\Product::created(function ($product): void {
            if (config('warehouse_final_sku.auto_exact_mapping_enabled') && config('warehouse_final_sku.require_verified_mapping')) {
                $id = (int) $product->id;
                \Illuminate\Support\Facades\DB::afterCommit(function () use ($id): void {
                    try {
                        app(\App\Modules\Logistics\Application\AutoExactWarehouseSkuMapping::class)->reconcileKnownProduct($id);
                    } catch (\Throwable $e) {
                        \Illuminate\Support\Facades\Log::warning('warehouse.auto_exact_new_product_pending',
                            ['product_id' => $id, 'exception' => get_class($e)]);
                    }
                });
            }
        });
        $this->loadRoutesFrom(__DIR__.'/../Experience/Routes/web.php');
        $this->loadRoutesFrom(__DIR__.'/../Experience/Routes/oversea_manual.php');
        if ($this->app->runningInConsole()) {
            $this->commands([
                BackfillCustomerHistoricalShipmentsCommand::class,
                BackfillHistoricalFulfillmentShipmentsCommand::class,
                ImportCarrierBillCommand::class,
                RepairProductionUatFulfillmentCommand::class,
                SyncDeliveryEvidenceCommand::class,
                SyncSpeedaDeliveryCommand::class,
                VerifyXlwmsOutboundReadOnlyCommand::class,
                \App\Modules\Logistics\Experience\Console\Commands\UsNyCanaryCommand::class,
            ]);
        }
    }

    public function register(): void
    {
        $this->app->scoped(\App\Modules\Logistics\Application\RegionalRoutingPolicy::class);
        $this->app->singleton(XlwmsOmsWebGateway::class, fn (): XlwmsOmsWebGateway => new XlwmsOmsWebGateway(
            (string) config('xlwms.oms_web_base_url'),
            (string) config('xlwms.oms_web_token'),
            (string) config('xlwms.oms_web_hmac_key'),
        ));
        // Explicit US-SM adapter only. Other warehouse APIs must be registered
        // independently; no generic fallback capable of external creation.
        $this->app->singleton(ReshipmentProviderRegistry::class,
            fn($app)=>new ReshipmentProviderRegistry([$app->make(XlwmsReissueAdapter::class)]));
        // Sandbox connectors have no default credentials, and all network
        // operations remain explicitly disabled in config/shipout.php.
        $this->app->bind(ShipOutReadOnlyGateway::class, fn (): ShipOutReadOnlyGateway => new ShipOutReadOnlyGateway(
            (string) config('shipout.sandbox_app_key', ''),
            (string) config('shipout.sandbox_app_secret', ''),
            (string) config('shipout.sandbox_bearer', ''),
        ));
        $this->app->bind(ShipOutSandboxOutboundTransport::class, fn (): ShipOutSandboxOutboundTransport => new ShipOutSandboxOutboundTransport(
            (string) config('shipout.sandbox_app_key', ''),
            (string) config('shipout.sandbox_app_secret', ''),
            (string) config('shipout.sandbox_bearer', ''),
        ));
        $this->app->bind(CarrierBillingEvidenceReader::class, EloquentCarrierBillingEvidenceReader::class);
        $this->app->bind(DeliveryEvidenceGateway::class, AfterShipBrandedPageDeliveryEvidenceGateway::class);
        $this->app->bind(FulfillmentOriginEvidenceReader::class, EloquentFulfillmentOriginEvidenceReader::class);
        $this->app->bind(LastMileEstimateEvidenceReader::class, EloquentLastMileEstimateEvidenceReader::class);
        $this->app->bind(OverseasHandlingEvidenceReader::class, EloquentOverseasHandlingEvidenceReader::class);
        $this->app->bind(FulfillmentPlanPreviewService::class, fn ($app): FulfillmentPlanPreviewService => new FulfillmentPlanPreviewService(
            $app->make(InventoryAvailabilityReader::class),
            $app->make(WarehouseRoutingPolicy::class),
            $app->make(CarrierRoutingPolicy::class),
            $app->make(UsFulfillmentZoneResolver::class),
            $app->make(FulfillmentPlanCostEstimator::class),
        ));
    }
}
