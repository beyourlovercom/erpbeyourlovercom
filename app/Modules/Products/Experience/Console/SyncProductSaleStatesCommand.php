<?php

namespace App\Modules\Products\Experience\Console;

use App\Modules\Products\Application\ProductSaleSyncService;
use Illuminate\Console\Command;

final class SyncProductSaleStatesCommand extends Command
{
    protected $signature = 'products:sync-sale-state {--apply} {--reconcile}';
    protected $description = 'Process explicit product lifecycle sale intents (disabled until R7 release).';

    public function handle(ProductSaleSyncService $service): int
    {
        if (!$this->option('apply') || !config('services.woocommerce.product_sale_sync_enabled',false)) {
            $this->info('Product sale outbound disabled; no remote writes.');
            return self::SUCCESS;
        }
        $result=$service->run((bool)$this->option('reconcile'));
        $this->line(json_encode($result,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
        return $result['failed']>0 ? self::FAILURE : self::SUCCESS;
    }
}
