<?php

namespace App\Modules\Logistics\Experience\Jobs;

use App\Modules\Logistics\Application\Restock\InboundReadSync;
use App\Modules\Logistics\Application\Restock\TrackingImport;
use App\Modules\Logistics\Application\Restock\WarehouseReceiptEvidence;
use App\Modules\Logistics\Infrastructure\ShipOut\ShipOutProductionReadOnlyGateway;
use App\Modules\Logistics\Infrastructure\Xlwms\WarehouseOpenApiConnection;
use App\Modules\Logistics\Infrastructure\Xlwms\XlwmsInventoryReadOnlyGateway;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use RuntimeException;
use Throwable;

/** Uses existing production queue and credentials, strictly read-only provider methods. */
final class ProcessScmInboundRead implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 45;

    public function __construct(public readonly string $jobId) {}

    public function handle(InboundReadSync $sync, TrackingImport $imports, WarehouseReceiptEvidence $evidence): void
    {
        if (! app()->environment('production')) {
            return;
        }
        $job = $sync->claim($this->jobId);
        if (! $job) {
            return;
        }
        $row = null;
        $ok = false;
        try {
            $code = $job['warehouse'];
            $ref = $job['reference'];
            if ($code === 'US-LA') {
                if ((string) config('shipout.production_warehouse_id') !== '1265864414750314497') {
                    throw new RuntimeException('SCM_SHIPOUT_SCOPE');
                }
                $result = app(ShipOutProductionReadOnlyGateway::class)->inboundByReference($ref);
                $row = $result['records'][0] ?? null;
            } else {
                $warehouses = ['US-SM' => [7, 'Yangfan'], 'DE' => [3, 'Hannover'], 'US-NY' => [2, 'US01']];
                if (! isset($warehouses[$code])) {
                    throw new RuntimeException('SCM_WAREHOUSE_SCOPE');
                }
                [$id, $providerCode] = $warehouses[$code];
                $connection = WarehouseOpenApiConnection::where('warehouse_id', $id)->where('provider', 'xlwms')->where('oms_warehouse_code', $providerCode)->firstOrFail();
                $row = app(XlwmsInventoryReadOnlyGateway::class)->inboundDetail($connection, $ref);
            }
            $ok = true;
        } catch (Throwable) {
            // Do not leak credentials or raw provider response to the employee or queue log.
        }
        $sync->finish($job['id'], $job['claim'], $row, $ok, $imports, $evidence);
    }
}
