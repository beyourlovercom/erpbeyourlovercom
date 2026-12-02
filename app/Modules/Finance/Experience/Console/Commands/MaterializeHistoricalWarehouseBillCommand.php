<?php

namespace App\Modules\Finance\Experience\Console\Commands;

use App\Modules\Finance\Application\CostMaterializationService;
use App\Modules\Orders\Infrastructure\Models\Order;
use Illuminate\Console\Command;

final class MaterializeHistoricalWarehouseBillCommand extends Command
{
    protected $signature = 'finance:materialize-historical-warehouse-bill
        {--order= : Exact ERP order ID}
        {--evidence= : Immutable matched group evidence key}
        {--apply : Apply only the explicitly reviewed order}
        {--expect-plan= : Exact preview plan checksum}
        {--confirm-complete-fee-scope : Confirm this is the complete fee scope for the order}';
    protected $description = 'Preview or explicitly gated-apply an order-only historical warehouse bill.';

    public function handle(CostMaterializationService $service): int
    {
        $order=Order::query()->findOrFail($this->option('order'));
        $evidence=(string)$this->option('evidence');
        if (!preg_match('/^[a-f0-9]{64}$/D',$evidence)) {$this->error('Exact evidence key required.');return self::FAILURE;}
        if (!$this->option('apply')) {
            $result=$service->previewHistoricalWarehouseBillGate($order,$evidence);
        } else {
            $result=$service->applyHistoricalWarehouseBillGate($order,$evidence,(string)$this->option('expect-plan'),(bool)$this->option('confirm-complete-fee-scope'));
        }
        // Only return financial values and exact source identifiers, not raw supplier cells.
        unset($result['group']);
        $this->line(json_encode($result,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
        return self::SUCCESS;
    }
}
