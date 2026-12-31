<?php

use App\Models\User;
use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\B2b\Application\Wallet\DropshippingWallet;
use App\Modules\Finance\Application\WarehouseBillingCenter;
use App\Modules\Identity\Application\MailCenterHotCache;
use App\Modules\Identity\Application\MailCenterReadSyncIntents;
use App\Modules\Inventory\Application\MorePlusInventorySyncService;
use App\Modules\Inventory\Application\RestockGapCases;
use App\Modules\Inventory\Application\RestockGapSource;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Kol\Application\Contracts\WelcomeMailTransport;
use App\Modules\Kol\Application\Email\WelcomeMailCenter;
use App\Modules\Kol\Application\KolAccountOnboardingV2;
use App\Modules\Logistics\Application\AllocationReviewBatch;
use App\Modules\Logistics\Application\Domestic\SpeedaPendingDispatch;
use App\Modules\Logistics\Application\Domestic\SpeedaReadbackPoll;
use App\Modules\Logistics\Application\Domestic\SpeedaReadbackPreview;
use App\Modules\Logistics\Application\Email\ShippingEmailCenter;
use App\Modules\Logistics\Application\Email\ShippingMailTransport;
use App\Modules\Logistics\Application\ShipOut\ShipOutAttemptLedger;
use App\Modules\Logistics\Application\ShipOut\ShipOutCompletedShipmentRepair;
use App\Modules\Logistics\Application\ShipOut\ShipOutMorePlusVerifiedTrackingCompletion;
use App\Modules\Logistics\Application\ShipOut\ShipOutPeriodicTrackingStage;
use App\Modules\Logistics\Application\ShipOut\ShipOutProductionDispatchState;
use App\Modules\Logistics\Application\ShipOut\ShipOutProductionOmsReadbackService;
use App\Modules\Logistics\Application\ShipOut\ShipOutSandboxLabelStage;
use App\Modules\Logistics\Application\Wlwy\CanadaOutboundBatch;
use App\Modules\Logistics\Application\Wlwy\CanadaPhysicalStockSync;
use App\Modules\Logistics\Application\Wlwy\CanadaTrackingRefresh;
use App\Modules\Logistics\Application\Xlwms\DeAuthoritativePhysicalStockSyncService;
use App\Modules\Logistics\Application\Xlwms\DeTianyunStatusRefresh;
use App\Modules\Logistics\Application\Xlwms\UsNyOutboundBatch;
use App\Modules\Logistics\Application\Xlwms\UsNyPhysicalStockSyncService;
use App\Modules\Logistics\Application\Xlwms\UsNyTrackingRefresh;
use App\Modules\Logistics\Experience\Jobs\ProcessDeTianyunOutboundBatch;
use App\Modules\Logistics\Infrastructure\SpeedaDeliveryEvidenceGateway;
use App\Modules\Marketing\Application\Blog\BlogPublicationService;
use App\Modules\Marketing\Application\Blog\GoogleDocsArticleParser;
use App\Modules\Marketing\Infrastructure\GoogleDocs\GoogleDocsBlogImporter;
use App\Modules\Orders\Application\Contracts\WooCommerceOrderGateway;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Shell\Application\ApiConfigVault;
use App\Modules\Shell\Application\WooApiCircuit;
use App\Modules\Sync\Application\Contracts\SyncOrchestrationRepository;
use App\Modules\Sync\Application\OrderSyncProgressSnapshot;
use App\Modules\Sync\Application\SyncOrchestrationService;
use App\Modules\Sync\Application\SyncOutboxService;
use App\Modules\Sync\Application\WooCommerceOrderStatusOutboundService;
use Illuminate\Console\Command;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Schema;

if ((bool) config('xlwms.inventory_sync_schedule_enabled', false)) {
    $xlwmsSyncMode = config('xlwms.inventory_apply_enabled', false) && config('xlwms.lot_reconciliation_v2_enabled', false)
        ? '--apply' : '--dry-run';
    Schedule::command('xlwms:sync-inventory '.$xlwmsSyncMode)
        ->cron('*/'.(int) config('xlwms.inventory_sync_schedule_minutes', 30).' * * * *')
        ->name('xlwms.inventory.sync')->withoutOverlapping();
}

// Signed GET only; reuse the existing ERP mirror and its per-SKU quarantine.
Artisan::command('shipout:sync-inventory', function (MorePlusInventorySyncService $sync): int {
    if (! app()->environment('production') || ! config('shipout.production_inventory_schedule_enabled', false)
        || ! config('shipout.production_read_enabled', false)) {
        $this->error('MOREPLUS_SCHEDULE_DISABLED');

        return Command::FAILURE;
    }
    try {
        $warehouse = Warehouse::query()->whereRaw('UPPER(code) = ?', ['US-LA'])->where('is_active', true)->sole();
        $result = $sync->syncProvider($warehouse, null);
        $this->line(json_encode(array_intersect_key($result, array_flip(['updated', 'created', 'unchanged', 'blocked', 'absent_zeroed'])), JSON_THROW_ON_ERROR));

        return Command::SUCCESS;
    } catch (Throwable $error) {
        report($error);
        $this->error('MOREPLUS_INVENTORY_SYNC_FAILED');

        return Command::FAILURE;
    }
});

if (app()->environment('production') && config('shipout.production_inventory_schedule_enabled', false)
    && config('shipout.production_read_enabled', false)) {
    Schedule::command('shipout:sync-inventory --no-interaction')->everyTenMinutes()
        ->name('shipout.moreplus.inventory.sync')->withoutOverlapping(15)->runInBackground();
}

// DE/Hannover owner policy: the OMS is physical-stock authority. The CLI
// applies verified per-SKU stock only when separately enabled; all historical
// order reservations and FIFO/aging ledgers remain unchanged.
Artisan::command('xlwms:sync-de-physical {--apply} {--dry-run}', function (DeAuthoritativePhysicalStockSyncService $sync): int {
    if ($this->option('apply') && $this->option('dry-run')) {
        $this->error('Choose --apply or --dry-run.');

        return Command::INVALID;
    }
    try {
        $result = $sync->run((bool) $this->option('apply'));
        $this->line(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return Command::SUCCESS;
    } catch (Throwable $error) {
        $this->error('DE_PHYSICAL_SYNC_FAILED:'.$error->getMessage());

        return Command::FAILURE;
    }
});

// DE/Hannover schedule is isolated from US-SM, defaults OFF and uses one
// cross-worker lock. A read-only scheduled fetch never silently applies stock.
if ((bool) config('xlwms.de_inventory_sync_schedule_enabled', false)) {
    $deApplyReady = (bool) config('xlwms.de_authoritative_auto_apply_enabled', false);
    Schedule::command('xlwms:sync-de-physical '.($deApplyReady ? '--apply' : '--dry-run'))
        ->cron('*/'.(int) config('xlwms.de_inventory_sync_schedule_minutes', 30).' * * * *')
        ->name('xlwms.de.inventory.sync')->withoutOverlapping();
}

// DE production batches: one durable claimed item per scheduler invocation.
// Dedicated long-running process, not the shared 55-second/90-second queue.
Artisan::command('xlwms:drain-de-batch', function (): int {
    if (! app()->environment('production') || ! config('xlwms.de_operator_batch_enabled', false)
        || ! config('xlwms.de_order_batch_live_enabled', false)) {
        return Command::SUCCESS;
    }
    $id = DB::table('xlwms_de_dispatch_batches')->where('dry_run', false)
        ->whereIn('status', ['queued', 'running'])->orderBy('created_at')->value('id');
    if ($id) {
        ProcessDeTianyunOutboundBatch::dispatchSync($id);
    }

    return Command::SUCCESS;
});
Artisan::command('xlwms:refresh-de-status', function (): int {
    if (app()->environment('production') && config('xlwms.de_status_refresh_enabled', false)) {
        $this->info(json_encode(app(DeTianyunStatusRefresh::class)->run()));
    }

    return Command::SUCCESS;
});
if (app()->environment('production') && config('xlwms.de_operator_batch_enabled', false) && config('xlwms.de_order_batch_live_enabled', false)) {
    Schedule::command('xlwms:drain-de-batch')->everyMinute()
        ->name('xlwms.de.outbound.drain')->withoutOverlapping(15)->onOneServer()->runInBackground();
}
if (app()->environment('production') && config('xlwms.de_status_refresh_enabled', false)) {
    Schedule::command('xlwms:refresh-de-status')->everyFiveMinutes()
        ->name('xlwms.de.outbound.refresh')->withoutOverlapping(5)->onOneServer()->runInBackground();
}

// US-NY physical inventory authority; separate from tracking and historical FIFO.
Artisan::command('xlwms:sync-us-ny-physical {--apply} {--dry-run}', function (UsNyPhysicalStockSyncService $sync): int {
    if ($this->option('apply') && $this->option('dry-run')) {
        return Command::INVALID;
    }
    try {
        $this->line(json_encode($sync->run((bool) $this->option('apply')), JSON_THROW_ON_ERROR));

        return Command::SUCCESS;
    } catch (Throwable $error) {
        $reason = preg_match('/^(?:US_NY|XLWMS|OMS)_[A-Z0-9_]+$/D', $error->getMessage())
            ? $error->getMessage() : 'US_NY_SYNC_UNCLASSIFIED_FAILURE';
        // Scheduled background stdout/stderr may be discarded. Preserve a safe
        // durable reason in the existing audit ledger, not raw provider payloads.
        try {
            $warehouseId = Warehouse::query()->where('code', 'US-NY')->value('id');
            app(AuditRecorder::class)->record(
                AuditActor::system(AuditSource::InternalSystem),
                'inventory.us_ny_physical_sync_failed', Warehouse::class, $warehouseId,
                after: ['warehouse_code' => 'US-NY', 'reason_code' => $reason,
                    'exception_class' => get_class($error), 'apply' => (bool) $this->option('apply')],
                reason: 'warehouse_inventory_sync_failure',
            );
        } catch (Throwable $auditError) {
            Log::error('us_ny.inventory_sync.failure_audit_unavailable', [
                'reason_code' => $reason, 'exception_class' => get_class($auditError),
            ]);
        }
        $this->error('US_NY_PHYSICAL_SYNC_FAILED:'.$reason);

        return Command::FAILURE;
    }
});
if (app()->environment('production') && config('xlwms.us_ny_inventory_hourly_enabled', false)) {
    $nyMode = config('xlwms.us_ny_inventory_physical_apply_enabled', false) ? '--apply' : '--dry-run';
    Schedule::command('xlwms:sync-us-ny-physical '.$nyMode)
        ->hourlyAt(13)->name('xlwms.us-ny.inventory.sync')->withoutOverlapping(15)->onOneServer()->runInBackground();
}

// US-NY tracking only: offset from the other half-hourly tasks.
Artisan::command('xlwms:refresh-us-ny-tracking', function (): int {
    if (app()->environment('production') && config('xlwms.us_ny_tracking_refresh_enabled', false)) {
        $this->info(json_encode(app(UsNyTrackingRefresh::class)->run()));
    }

    return Command::SUCCESS;
});
if (app()->environment('production') && config('xlwms.us_ny_tracking_refresh_enabled', false)) {
    Schedule::command('xlwms:refresh-us-ny-tracking')->cron('2-59/5 * * * *')
        ->name('xlwms.us-ny.tracking.refresh')->withoutOverlapping(10)->onOneServer()->runInBackground();
}

// Read-only Sync status index: the full Woo batch inspection must never
// block a human /sync/orders filter request. No Woo writes are performed.
Artisan::command('sync:refresh-progress-index', function (): int {
    try {
        $snapshot = app(OrderSyncProgressSnapshot::class)->refresh();
        $this->line(json_encode([
            'result' => 'ok',
            'generated_at' => $snapshot['generated_at'],
            'total_orders' => $snapshot['total'],
            'candidate_orders' => $snapshot['candidates'],
            'remote_configured' => $snapshot['remote_configured'],
        ]));

        return Command::SUCCESS;
    } catch (Throwable $exception) {
        report($exception);
        $this->error('只读全库状态核验失败：'.get_class($exception));

        return Command::FAILURE;
    }
})->purpose('Build a read-only cached status index for Sync AG Grid filtering');

// A full verified Woo status index can take over a minute. Run it as a
// background schedule event so it never delays the independent 30-minute
// orders/Tracking sync jobs. Existing locks prevent overlapping refreshes.
Schedule::command('sync:refresh-progress-index --no-interaction')
    ->everyFiveMinutes()
    ->name('sync.orders.progress-index')
    ->withoutOverlapping(10)
    ->onOneServer()
    ->runInBackground();

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('runtime:health --quiet --no-interaction')
    ->everyFiveMinutes()
    ->name('runtime.health')
    ->withoutOverlapping(10)
    ->onOneServer();

// Database backup V1 is manual only; legacy scheduled backup commands are not scheduled.

if ((bool) config('services.woocommerce.product_sync_enabled', false)) {
    Schedule::command('products:sync-woocommerce --incremental')
        ->hourly()
        ->name('products.woocommerce.inbound.hourly')
        ->withoutOverlapping(55)
        ->onOneServer();
}

if ((bool) config('services.woocommerce.product_sale_sync_enabled', false)) {
    Schedule::command('products:sync-sale-state --apply --no-interaction')
        ->everyFiveMinutes()->name('products.woocommerce.sale.outbound')->withoutOverlapping(15)->onOneServer();
    Schedule::command('products:sync-sale-state --reconcile --apply --no-interaction')
        ->everyFifteenMinutes()->name('products.woocommerce.sale.reconcile')->withoutOverlapping(15)->onOneServer();
}

if ((bool) config('services.woocommerce.order_sync_enabled', false)) {
    Schedule::command('orders:sync-woocommerce --no-interaction')
        ->everyThirtyMinutes()
        ->name('orders.woocommerce.inbound.half-hourly')
        ->withoutOverlapping(55)
        ->onOneServer();
}

// Tracking is an independent outbound channel. A cutover snapshot is mandatory;
// enabling this never drains historical failed/pending Tracking intents.
Artisan::command('api-protection:seal-environment {--path=}', function (): int {
    try {
        app(ApiConfigVault::class)->seal((string) $this->option('path'));
        $this->info('API_VAULT_SEALED');

        return Command::SUCCESS;
    } catch (Throwable) {
        $this->error('API_VAULT_SEAL_FAILED');

        return Command::FAILURE;
    }
})->purpose('Seal existing API config into an environment-local encrypted vault; never overwrite.');

Artisan::command('api-protection:woo-probe', function (): int {
    $circuit = app(WooApiCircuit::class);
    $health = $circuit->state();
    if (! $health['read_paused'] && ! $health['write_paused']) {
        return Command::SUCCESS;
    }
    try {
        $probe = app(WooCommerceOrderGateway::class)->probe();
        if ($probe['ok'] ?? false) {
            $circuit->offerWriteTrial();
        }
    } catch (Throwable) {
        // Only circuit metadata is retained; no raw response, credentials or body.
    }

    return Command::SUCCESS;
})->purpose('Probe paused Woo read authentication without changing any order or API credential.');
if (app()->environment('production')) {
    Schedule::command('api-protection:woo-probe')->everyFiveMinutes()->name('api-protection.woo-probe')->withoutOverlapping(10)->onOneServer();
}

Artisan::command('tracking:retry-woocommerce {--apply}', function (): int {
    $baseline = (string) config('tracking_sync_v2.min_outbox_id', '');
    $shipmentBaseline = (string) config('tracking_sync_v2.min_shipment_id', '');
    if (! (bool) config('tracking_sync_v2.periodic_enabled', false)
        || ! ctype_digit($baseline) || (int) $baseline < 1
        || ! ctype_digit($shipmentBaseline)) {
        $this->warn('Tracking V2 is disabled or reviewed Outbox/Shipment activation baselines are missing.');

        return Command::SUCCESS;
    }

    $limit = min(50, max(1, (int) config('tracking_sync_v2.max_batch', 50)));
    $minimum = (int) $baseline;
    $minimumShipment = (int) $shipmentBaseline;
    $repo = app(SyncOrchestrationRepository::class);
    $due = $repo->dueTrackingOutbox($limit, $minimum)->count();
    $available = max(0, $limit - $due);
    $newShipments = $available > 0 ? $repo->eligibleTrackingOrders($available, $minimumShipment)->count() : 0;

    if (! $this->option('apply')) {
        $this->info(json_encode([
            'mode' => 'preview', 'due_retry' => $due, 'new_shipments' => $newShipments,
            'min_outbox_id_exclusive' => $minimum, 'min_shipment_id_exclusive' => $minimumShipment,
        ]));

        return Command::SUCCESS;
    }

    if ($due === 0 && $newShipments === 0) {
        $this->info(json_encode(['mode' => 'apply', 'status' => 'no_work']));

        return Command::SUCCESS;
    }

    $sync = app(SyncOrchestrationService::class);
    $runs = [];
    if ($due > 0) {
        $runs[] = $sync->retryPending(null, $due, $minimum);
    }
    if ($newShipments > 0) {
        $runs[] = $sync->trackingAllPending(null, $newShipments, $minimumShipment);
    }

    $failures = 0;
    foreach ($runs as $run) {
        $failures += (int) $run->failed_items;
        $this->info(json_encode([
            'mode' => 'apply',
            'run_id' => (int) $run->id,
            'status' => $run->status instanceof BackedEnum ? $run->status->value : (string) $run->status,
            'requested' => (int) $run->requested_items,
            'succeeded' => (int) $run->succeeded_items,
            'failed' => (int) $run->failed_items,
        ]));
    }

    return $failures ? Command::FAILURE : Command::SUCCESS;
})->purpose('Retry only post-activation Woo tracking outbox rows; preview by default.');

$trackingOutboxBaseline = (string) config('tracking_sync_v2.min_outbox_id', '');
$trackingShipmentBaseline = (string) config('tracking_sync_v2.min_shipment_id', '');
if ((bool) config('tracking_sync_v2.periodic_enabled', false)
    && ctype_digit($trackingOutboxBaseline) && (int) $trackingOutboxBaseline >= 1
    && ctype_digit($trackingShipmentBaseline)) {
    Schedule::command('tracking:retry-woocommerce --apply --no-interaction')
        ->everyThirtyMinutes()
        ->name('tracking.woocommerce.outbound.retry.half-hourly')
        ->withoutOverlapping(25)
        ->onOneServer();
}

if ((bool) config('erp_accounting.continuous_delta.enabled', false)) {
    Schedule::command('finance:materialize-continuous-delta --apply --limit=10000 --no-interaction')
        ->hourlyAt(10)
        ->name('finance.accounting.continuous-delta.hourly')
        ->withoutOverlapping(50)
        ->onOneServer();
}

if ((bool) config('inventory_auto_allocation.scheduler_enabled', false)) {
    Schedule::command('inventory:auto-allocate --limit='.(int) config('inventory_auto_allocation.catch_up_limit', 100).' --apply')
        ->hourly()
        ->name('inventory.auto-allocation.catch-up.hourly')
        ->withoutOverlapping(55)
        ->onOneServer();
}
if ((bool) config('warehouse_storage_aging.monthly_enabled', false)) {
    Schedule::command('inventory:run-storage-aging-monthly')
        ->monthlyOn(1, (string) config('warehouse_storage_aging.scheduler.time', '02:20'))
        ->timezone((string) config('warehouse_storage_aging.scheduler.timezone', config('app.timezone', 'UTC')))
        ->name('inventory.storage-aging.monthly')
        ->withoutOverlapping(180)
        ->onOneServer();
}

// ERP1 overseas status-only compensation. A separate cutover fence prevents
// historical intents from silently draining. Never sends warehouse requests.
Artisan::command('tracking:retry-oversea-status {--apply}', function (): int {
    $baseline = (string) config('tracking_sync_v2.oversea_status_min_outbox_id', '');
    if (! app()->environment('production') || ! config('tracking_sync_v2.oversea_immediate_enabled', false)
        || ! ctype_digit($baseline)) {
        $this->warn('OVERSEA_STATUS_RETRY_DISABLED');

        return Command::SUCCESS;
    }
    $records = DB::table('sync_outbox as b')
        ->where('b.id', '>', (int) $baseline)->where('b.operation', 'woocommerce.order_status_outbound')
        ->where('b.aggregate_type', 'order')->where('b.status', 'pending')
        ->where('b.available_at', '<=', now())->whereColumn('b.attempts', '<', 'b.max_attempts')
        ->whereIn('b.payload->woo_status', ['completed', 'delivered', 'completed-delivered'])
        ->whereExists(function ($q): void {
            $q->selectRaw('1')->from('orders as root')->whereRaw('root.id = b.aggregate_id')
                ->whereNull('root.deleted_at')->whereNull('root.archived_at')->whereNull('root.operational_archived_at')
                ->whereIn('root.order_status', ['completed', 'completed_delivered'])
                ->whereExists(function ($s): void {
                    $s->selectRaw('1')->from('shipments as sh')->join('warehouses as w', 'w.id', '=', 'sh.warehouse_id')
                        ->join('orders as child', 'child.id', '=', 'sh.order_id')
                        ->whereRaw('(child.id = root.id OR child.fulfillment_parent_id = root.id)')
                        ->whereNull('child.deleted_at')->whereNull('child.archived_at')->whereNull('child.operational_archived_at')
                        ->where('sh.shipment_status', 'shipped')
                        ->whereIn(DB::raw('UPPER(w.code)'), ['US-LA', 'US-NY', 'US-SM', 'DE', 'CA']);
                });
        })
        ->orderBy('b.updated_at')->orderBy('b.id')->limit(20)->get(['b.id', 'b.aggregate_id', 'b.idempotency_key']);
    $counts = ['candidates' => $records->count()];
    if ($this->option('apply')) {
        foreach ($records as $record) {
            try {
                $order = Order::query()->eligibleForOperations()->find((int) $record->aggregate_id);
                $result = $order ? app(WooCommerceOrderStatusOutboundService::class)
                    ->pushOne($order, deferTrackingEvidence: true, expectedIntentKey: $record->idempotency_key) : ['status' => 'missing'];
                $status = $result['status'] ?? 'unknown';
                if ($status === 'truth_changed') {
                    // Retire the exact stale intent rather than retrying it forever.
                    $outbox = app(SyncOutboxService::class);
                    $claimed = $outbox->claim((int) $record->id);
                    $outbox->fail($claimed->id, (string) $claimed->lock_token, 'oversea_status_truth_changed', '订单履约状态已变化，旧同步任务停止，请核对最新记录。');
                }
            } catch (Throwable $error) {
                $status = 'exception';
                Log::warning('OVERSEA_STATUS_RETRY_ERROR', ['outbox_id' => $record->id, 'type' => $error::class]);
            }
            $counts[$status] = ($counts[$status] ?? 0) + 1;
        }
    }
    $this->info(json_encode($counts));

    return Command::SUCCESS;
})->purpose('Retry post-cutover overseas Woo completion intents only; preview by default.');

if (app()->environment('production') && config('tracking_sync_v2.oversea_immediate_enabled', false)
    && ctype_digit((string) config('tracking_sync_v2.oversea_status_min_outbox_id', ''))) {
    Schedule::command('tracking:retry-oversea-status --apply --no-interaction')->everyFiveMinutes()
        ->name('tracking.woocommerce.oversea-status.retry')->withoutOverlapping(10)->onOneServer();
}

// Expired encrypted ShipOut sandbox labels are disposable and must not be
// retained indefinitely. Enabled only for an authorized mode 6 environment.
if (! app()->environment('production')
    && in_array('6', explode(',', str_replace(' ', '', (string) config('shipout.sandbox_enabled_modes', '9'))), true)) {
    Artisan::command('shipout:prune-label-stages', function (): int {
        if (! Schema::hasTable('shipout_label_stages')) {
            return Command::SUCCESS;
        }
        $count = app(ShipOutSandboxLabelStage::class)->prune();
        $this->info('Expired/consumed ShipOut label stages deleted: '.$count);

        return Command::SUCCESS;
    })->purpose('Delete expired or consumed sandbox ShipOut encrypted PDF label stages');
    Schedule::command('shipout:prune-label-stages --no-interaction')
        ->dailyAt('03:10')->name('shipout.label-stages.prune')
        ->withoutOverlapping(25);
}

// V2: signed OMS GET-only observation, tracking staging and verified local fulfillment.
// No provider POST; website handoff uses the existing audited sync channel.
Artisan::command('shipout:reconcile-oms {--apply} {--limit=20}', function (): int {
    $limit = min(50, max(1, (int) $this->option('limit')));
    if (! app()->environment('production')
        || ! (bool) config('shipout.production_read_enabled', false)
        || ! (bool) config('shipout.oms_reconciliation_enabled', false)) {
        $this->warn('R12 OMS readback not authorized in this environment.');

        return Command::SUCCESS;
    }

    $ids = DB::table('shipout_dispatch_attempts as a')
        ->join('shipments as s', 's.order_id', '=', 'a.order_id')
        ->where('a.provider_warehouse_id', ShipOutProductionDispatchState::MOREPLUS_PROVIDER_WAREHOUSE_ID)
        ->where('a.active_slot', 1)
        ->join('warehouses as w', 'w.id', '=', 's.warehouse_id')
        ->whereRaw('UPPER(w.code) = ?', ['US-LA'])
        ->where('s.shipment_status', 'pending')->whereNull('s.shipped_at')
        ->whereExists(fn ($q) => $q->selectRaw('1')->from('orders as o')
            ->whereColumn('o.id', 'a.order_id')->where('o.order_status', 'pending_shipment')
            ->whereNull('o.deleted_at')->whereNull('o.archived_at')->whereNull('o.operational_archived_at'))
        ->whereNotExists(function ($q): void {
            $q->selectRaw('1')->from('shipout_oms_readbacks as r')
                ->whereColumn('r.order_id', 'a.order_id')
                ->where('r.state', 'cancelled');
            ShipOutAttemptLedger::matchReadback($q, 'r', 'a');
            $q->where('r.id', '=', function ($latest): void {
                $latest->selectRaw('MAX(r2.id)')->from('shipout_oms_readbacks as r2')->whereColumn('r2.order_id', 'a.order_id');
                ShipOutAttemptLedger::matchReadback($latest, 'r2', 'a');
            });
        })
        // Only the current attempt determines its polling priority.
        ->orderByRaw('(SELECT MAX(r3.id) FROM shipout_oms_readbacks r3 WHERE r3.order_id = a.order_id AND (r3.dispatch_attempt_id = a.id OR (r3.dispatch_attempt_id IS NULL AND r3.provider_order_id = a.provider_order_id))) ASC')->orderBy('a.id')->limit($limit)
        ->pluck('a.order_id')->map(fn ($id) => (int) $id)->all();

    if (! $this->option('apply')) {
        $this->info(json_encode(['mode' => 'preview', 'readback_candidates' => count($ids)]));

        return Command::SUCCESS;
    }

    $result = ['mode' => 'signed_get_and_local_audit', 'checked' => 0, 'unverified' => 0, 'tracking_staged' => 0, 'shipped' => 0, 'terminal_tracking_review' => 0];
    $observer = app(ShipOutProductionOmsReadbackService::class);
    foreach ($ids as $id) {
        try {
            $read = $observer->inspectAndRecord($id);
            $result['checked']++;
            if (($read['active_attempt'] ?? false) && in_array($read['oms_persisted_state'] ?? null, ['warehouse_awaiting', 'visible', 'confirmed', 'provider_shipped'], true)) {
                $staged = false;
                try {
                    if (DB::table('shipments')->where('order_id', $id)
                        ->where(fn ($q) => $q->whereNull('tracking_number')->orWhere('tracking_number', ''))->exists()) {
                        $staged = app(ShipOutPeriodicTrackingStage::class)->stage($id);
                    }
                } catch (Throwable) {
                    // Final status is verified, but tracking/outbound proof is not.
                }
                if ($staged) {
                    $result['tracking_staged']++;
                }
                if (($read['oms_persisted_state'] ?? null) === 'provider_shipped') {
                    $order = Order::query()->eligibleForOperations()->find($id);
                    $completion = $order
                        ? app(ShipOutMorePlusVerifiedTrackingCompletion::class)->tryComplete($order, null)
                        : ['status' => 'awaiting_outbound_proof'];
                    if ($completion['status'] === 'shipped') {
                        $result['shipped']++;
                    } else {
                        $last = ShipOutAttemptLedger::latestReadback($id);
                        if ($last && $last->state === 'provider_shipped') {
                            DB::table('shipout_oms_readbacks')->insert([
                                'order_id' => $id, 'dispatch_attempt_id' => $last->dispatch_attempt_id, 'provider_order_id' => $last->provider_order_id,
                                'provider_status' => $last->provider_status, 'state' => 'provider_shipped',
                                'reason_code' => 'TERMINAL_TRACKING_REVIEW',
                                'checked_at' => $last->checked_at, 'created_at' => now(),
                            ]);
                        }
                        $result['terminal_tracking_review']++;
                    }
                }
            }
        } catch (Throwable) {
            // Never log provider payload, recipient PII, credentials or exceptions.
            // The original one-shot ledger retains its permanent no-POST lock.
            $result['unverified']++;
        }
    }
    $this->info(json_encode($result));

    return Command::SUCCESS;
})->purpose('Signed MorePlus OMS snapshots and verified shipment completion; zero provider writes.');

if (app()->environment('production') && (bool) config('shipout.oms_reconciliation_enabled', false)) {
    Schedule::command('shipout:reconcile-oms --apply --no-interaction')
        ->cron('4-59/5 * * * *')
        ->name('shipout.moreplus.oms-readback.five-minutes')
        ->withoutOverlapping(15)
        ->onOneServer()->runInBackground();
}

// Explicit selection only: historical completed/pending mismatch repair.
Artisan::command('shipout:repair-completed-shipment {ids*} {--apply}', function (): int {
    if (! app()->environment('production') || ! config('shipout.production_read_enabled', false)) {
        $this->warn('MOREPLUS_HISTORY_REPAIR_DISABLED');

        return Command::FAILURE;
    }
    $ids = $this->argument('ids');
    if (count($ids) > 20 || collect($ids)->contains(fn ($id) => ! ctype_digit((string) $id) || (int) $id < 1)) {
        return Command::FAILURE;
    }
    $failed = 0;
    foreach (array_unique($ids) as $id) {
        try {
            $result = app(ShipOutCompletedShipmentRepair::class)
                ->repair((int) $id, (bool) $this->option('apply'));
        } catch (Throwable $error) {
            $failed++;
            $result = ['order_id' => (int) $id, 'status' => 'needs_review', 'code' => 'MOREPLUS_HISTORY_REPAIR_BLOCKED'];
            Log::warning('MOREPLUS_HISTORY_REPAIR_BLOCKED', ['order_id' => (int) $id, 'type' => $error::class]);
        }
        $this->info(json_encode($result));
    }

    return $failed ? Command::FAILURE : Command::SUCCESS;
})->purpose('Explicit historical MorePlus completed-order shipment repair; signed preview by default.');

// CA02 stock mirror: disabled until exact mapping and production release approval.
Artisan::command('wlwy:sync-ca-physical {--apply} {--dry-run}', function (): int {
    if ($this->option('apply') && $this->option('dry-run')) {
        return Command::INVALID;
    }
    try {
        $this->line(json_encode(app(CanadaPhysicalStockSync::class)->run((bool) $this->option('apply')), JSON_THROW_ON_ERROR));

        return Command::SUCCESS;
    } catch (Throwable $error) {
        $this->error('CA_PHYSICAL_SYNC_FAILED');

        return Command::FAILURE;
    }
});
if (app()->environment('production') && config('wlwy.ca_inventory_daily_enabled')) {
    $caMode = config('wlwy.ca_inventory_apply_enabled') ? '--apply' : '--dry-run';
    Schedule::command('wlwy:sync-ca-physical '.$caMode)
        ->dailyAt('09:23')->timezone('Asia/Shanghai')->name('wlwy.ca.inventory.sync')->withoutOverlapping(15)->onOneServer()->runInBackground();
}

Artisan::command('wlwy:drain-ca-batch', function (): int {
    $this->line(json_encode(app(CanadaOutboundBatch::class)->drain(), JSON_THROW_ON_ERROR));

    return Command::SUCCESS;
});
Artisan::command('wlwy:refresh-ca-tracking', function (): int {
    if (app()->environment('production') && config('wlwy.ca_tracking_enabled')) {
        $this->line(json_encode(app(CanadaTrackingRefresh::class)->run(), JSON_THROW_ON_ERROR));
    }

    return Command::SUCCESS;
});
if (app()->environment('production') && config('wlwy.ca_dispatch_enabled') && config('wlwy.ca_dispatch_owner_approved')) {
    Schedule::command('wlwy:drain-ca-batch')->everyMinute()->name('wlwy.ca.batch.drain')->withoutOverlapping(10)->onOneServer()->runInBackground();
}
if (app()->environment('production') && config('wlwy.ca_tracking_enabled')) {
    Schedule::command('wlwy:refresh-ca-tracking')->cron('3-59/5 * * * *')->name('wlwy.ca.tracking.refresh')->withoutOverlapping(10)->onOneServer()->runInBackground();
}

Artisan::command('xlwms:drain-us-ny-batch', function (): int {
    $this->line(json_encode(app(UsNyOutboundBatch::class)->drain(), JSON_THROW_ON_ERROR));

    return Command::SUCCESS;
});
if (app()->environment('production') && UsNyOutboundBatch::liveEnabled()) {
    Schedule::command('xlwms:drain-us-ny-batch')->everyMinute()->name('xlwms.us-ny.batch.drain')->withoutOverlapping(15)->onOneServer()->runInBackground();
}

Artisan::command('kol:drain-account-onboarding', function (): int {
    $this->line((string) app(KolAccountOnboardingV2::class)->drain());

    return Command::SUCCESS;
});
if (app()->environment('production') && config('kol.create_auto_provision.local_first', false)) {
    Schedule::command('kol:drain-account-onboarding')->everyMinute()->name('kol.account-onboarding')->withoutOverlapping(20)->onOneServer();
}

// ERP1 KOL welcome dispatcher. No live sends in local/UAT; never auto-retry uncertain mail.
Artisan::command('kol:drain-welcome-email', function (): int {
    if (! app()->environment('production')) {
        return Command::SUCCESS;
    }
    $this->line(json_encode(app(WelcomeMailCenter::class)->drain(app(WelcomeMailTransport::class))));

    return Command::SUCCESS;
});
if (app()->environment('production') && config('kol.email_center.enabled', false)) {
    Schedule::command('kol:drain-welcome-email')->everyMinute()->name('kol.email-center.welcome')->withoutOverlapping(15)->onOneServer();
}

// Tracking-ready email: separate committed-event worker; no automatic sends
// from local/UAT and no schedule until the deployment activation gate is on.
Artisan::command('shipping-email:drain', function (): int {
    if (! app()->environment('production') || config('shipping_email.enabled') !== true) {
        return Command::SUCCESS;
    }
    $this->line(json_encode(app(ShippingEmailCenter::class)->drain(app(ShippingMailTransport::class))));

    return Command::SUCCESS;
});
if (app()->environment('production') && config('shipping_email.enabled') === true) {
    Schedule::command('shipping-email:drain')->everyTenSeconds()->runInBackground()->name('shipping.email-center')->withoutOverlapping(15)->onOneServer();
}

// Daily bounded lifecycle preview; destructive retention is separately gated.
if (config('data_lifecycle.schedule_enabled', true)) {
    Schedule::command('erp:data-lifecycle --scheduled')->dailyAt('03:30')->timezone('Asia/Shanghai')
        ->name('erp.data-lifecycle.daily')->withoutOverlapping(60);
}

// Append-only warehouse API cost evidence; independent of final accounting.
Artisan::command('warehouse-billing:sync-moreplus', function (): int {
    if (! app()->environment('production') || ! config('warehouse_billing.moreplus_sync_enabled')) {
        $this->warn('BILLING_SYNC_DISABLED');

        return Command::FAILURE;
    }
    try {
        $this->line(json_encode(app(WarehouseBillingCenter::class)->sync(), JSON_THROW_ON_ERROR));

        return Command::SUCCESS;
    } catch (Throwable $e) {
        $this->error('BILLING_SYNC_FAILED');

        return Command::FAILURE;
    }
});
if (app()->environment('production') && config('warehouse_billing.moreplus_sync_enabled') && config('warehouse_billing.schedule_enabled')) {
    Schedule::command('warehouse-billing:sync-moreplus')->everyThirtyMinutes()->name('warehouse-billing.moreplus')->withoutOverlapping(15)->onOneServer();
}

// Explicit finance operator only, run at R8 after database migration.
Artisan::command('warehouse-billing:archive-existing-moreplus {actor}', function (): int {
    if (! app()->environment('production') || ! config('warehouse_billing.moreplus_sync_enabled') || ! ctype_digit((string) $this->argument('actor'))) {
        return Command::FAILURE;
    }
    $actor = User::find((int) $this->argument('actor'));
    if (! $actor || ! $actor->is_active || ! $actor->can('accounting.view') || ! $actor->can('analysis.view')) {
        return Command::FAILURE;
    }
    $this->line(json_encode(app(WarehouseBillingCenter::class)->archiveExisting($actor->id), JSON_THROW_ON_ERROR));

    return Command::SUCCESS;
});

// Wallet posts physical shipment facts independently of current customer balance.
// Only the gated live feature may run this task; no production writes by default.
Artisan::command('b2b-wallet:reconcile-shipments', function (): int {
    if (! app()->environment('production') || ! config('b2b_wallet.enabled') || ! config('b2b_wallet.dispatch_enabled')) {
        return Command::FAILURE;
    }
    $wallet = app(DropshippingWallet::class);
    $counts = ['processed' => 0, 'review' => 0];
    DB::table('b2b_wallet_orders as w')->whereIn('w.state', ['reserved', 'partial', 'charged'])
        ->whereExists(function ($q) {
            $q->selectRaw('1')->from('orders as o')->join('shipments as s', 's.order_id', '=', 'o.id')
                ->where(fn ($j) => $j->whereColumn('o.id', 'w.order_id')->orWhereColumn('o.fulfillment_parent_id', 'w.order_id'))
                ->whereNotNull('s.shipped_at')->whereIn('s.shipment_status', ['shipped', 'completed', 'exception']);
        })->select('w.id')->chunkById(100, function ($rows) use ($wallet, &$counts) {
            foreach ($rows as $r) {
                try {
                    $wallet->settle((int) $r->id);
                    $counts['processed']++;
                } catch (Throwable $e) {
                    $counts['review']++;
                    Log::warning('B2B wallet settlement requires review', ['wallet_order_id' => $r->id, 'exception_class' => get_class($e)]);
                }
            }
        }, 'w.id', 'id');
    $this->line(json_encode($counts));

    return $counts['review'] ? Command::FAILURE : Command::SUCCESS;
});
if (app()->environment('production') && config('b2b_wallet.enabled') && config('b2b_wallet.dispatch_enabled')) {
    Schedule::command('b2b-wallet:reconcile-shipments')->everyFiveMinutes()->name('b2b-wallet.reconcile')->withoutOverlapping(15)->onOneServer();
}

// Release-only read probe: use the normal importer, never persist a job or contact WordPress.
Artisan::command('marketing:verify-blog-import {url}', function (): int {
    if (! app()->environment('testing') || config('database.default') !== 'sqlite'
        || config('database.connections.sqlite.database') !== ':memory:' || config('blog_publishing.enabled')) {
        $this->error('BLOG_PREFLIGHT_REQUIRES_ISOLATED_DISABLED_RUNTIME');

        return Command::FAILURE;
    }
    try {
        $source = GoogleDocsArticleParser::source((string) $this->argument('url'));
        $image = imagecreatetruecolor(48, 48);
        ob_start();
        imagepng($image);
        $cover = ob_get_clean();
        imagedestroy($image);
        $article = app(GoogleDocsBlogImporter::class)->import($source, $cover);
        $this->line(json_encode([
            'status' => 'PASS',
            'slug' => $article['slug'],
            'category' => $article['category'],
            'tags' => count($article['tags']),
            'inline_images' => count($article['media']) - 1,
            'links' => substr_count($article['html'], '<a '),
            'list_items' => substr_count($article['html'], '<li>'),
            'seo_fields' => array_keys($article['seo']),
        ], JSON_THROW_ON_ERROR));

        return Command::SUCCESS;
    } catch (Throwable $e) {
        $allowed = [
            'Google Docs read-only OAuth is not configured.',
            'Google Docs OAuth refresh failed.',
            'Google Docs OAuth scope does not match the approved read-only grant.',
            'Google Docs read failed; verify the approved writer OAuth account has access.',
            'Unsupported Google Docs image host.',
            'Google Docs inline image download failed.',
            'Google Docs ZIP export requires approved Drive read-only access.',
            'Google Docs export ZIP exceeds 10 MB.',
            'Google Docs export does not match article text and image positions.',
            'Inline image exceeds 3 MB.',
            'Total article images exceed 12 MB.',
            'Images must be bounded JPEG, PNG or WebP, max 3 MB each.',
            'Requested Google Docs tab is missing.',
            'Unsupported article element; import stopped to avoid losing content.',
            'Unsupported document structure; import stopped to avoid losing content.',
        ];
        $this->error(in_array($e->getMessage(), $allowed, true) || preg_match('/^Google Docs inline image download failed \(HTTP [1-5][0-9]{2}\)\.$/D', $e->getMessage()) ? $e->getMessage() : 'BLOG_PREFLIGHT_FAILED: '.get_class($e));

        return Command::FAILURE;
    }
});

Artisan::command('marketing:drain-blog-publications', function (): void {
    app(BlogPublicationService::class)->drain();
});
if (config('blog_publishing.enabled')) {
    Schedule::command('marketing:drain-blog-publications')
        ->everyMinute()->name('marketing.blog-publications')->withoutOverlapping(15)->onOneServer()->runInBackground();
}

// Independent carrier evidence only; never auto-dispatch or write Woo status.
if (app()->environment('production') && config('speeda.tracking_enabled')
    && SpeedaDeliveryEvidenceGateway::transportAllowed() && config('speeda.apply_enabled')
    && config('speeda.schedule_enabled')) {
    Schedule::command('logistics:sync-speeda-delivery --scheduled --apply')->everyThirtyMinutes()
        ->name('speeda.delivery-evidence')->withoutOverlapping(15)->onOneServer();
}

// R5 candidate. Real production activation remains hard-disabled pending R5.4.
Artisan::command('logistics:speeda-pending-scan', function (): int {
    $service = app(SpeedaPendingDispatch::class);
    $rows = $service->scan();
    $readback = $service->refreshAccepted();
    $this->line(json_encode(['considered' => count($rows), 'readback' => count($readback)], JSON_THROW_ON_ERROR));

    return Command::SUCCESS;
});
if (app()->environment('testing') && config('speeda_outbound.auto_enabled') && config('speeda_outbound.pending_enabled')) {
    Schedule::command('logistics:speeda-pending-scan')->everyFiveMinutes()->name('speeda.pending.scan')->withoutOverlapping(10)->onOneServer();
}

// Advisory stock-gap monitoring; explicitly enabled after isolated UAT.
Artisan::command('inventory:refresh-restock-gaps', function (
    RestockGapSource $source,
    RestockGapCases $cases
): int {
    if (! config('restock_gap.enabled')) {
        return 0;
    }
    $failed = false;
    foreach ($source->warehouses() as $warehouse) {
        try {
            $cases->refresh($warehouse);
        } catch (Throwable $e) {
            report($e);
            $failed = true;
            $this->error('Restock gap refresh failed: '.$warehouse->code);
        }
    }

    return $failed ? 1 : 0;
});
if (config('restock_gap.enabled')) {
    Schedule::command('inventory:refresh-restock-gaps --no-interaction')->dailyAt('08:00')
        ->timezone('Asia/Shanghai')->name('inventory.restock-gaps.refresh')->withoutOverlapping(30);
}

// Speeda V2 read-only evidence. No scheduling or write permission in this phase.
Artisan::command('logistics:speeda-readback-preview {--after=0}', function (): int {
    $result = app(SpeedaReadbackPreview::class)
        ->preview([], max(0, (int) $this->option('after')));
    $this->line(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

    return 0;
})->purpose('Preview 4PX manual order readback; never write shipment data');

Artisan::command('logistics:speeda-readback-poll', function (): int {
    $result = app(SpeedaReadbackPoll::class)->run();
    $this->line(json_encode($result, JSON_THROW_ON_ERROR));

    return $result['status'] === 'unverified' ? 1 : 0;
})->purpose('Poll 4PX manual order readback into expiring evidence cache');

if (app()->environment('production') && config('speeda_outbound.readback_poll_enabled')) {
    Schedule::command('logistics:speeda-readback-poll')->everyTenMinutes()->name('speeda.readback.poll')->withoutOverlapping(3)->onOneServer();
}

// Fast Mode V2: bounded encrypted hot reads; no original mailbox writes.
Artisan::command('mail:hot-cache-warm', function (): int {
    $count = app(MailCenterHotCache::class)->warm();
    $this->line(json_encode(['considered' => $count], JSON_THROW_ON_ERROR));

    return 0;
})->purpose('Warm recent authorized mail projections, without marking read');

if (app()->environment('production') && config('byl_mail_center.hot_cache.enabled') && config('byl_mail_center.hot_cache.warm_enabled')) {
    Schedule::command('mail:hot-cache-warm')->everyThreeMinutes()->name('mail.hot-cache.warm')->withoutOverlapping(3)->onOneServer()->runInBackground();
}

// Product review publication is never registered until the independent release switch is enabled.
if (config('services.woocommerce.review_publication_enabled', false)) {
    Schedule::command('reviews:publish-scheduled --no-interaction')->everyMinute()->withoutOverlapping(15)->onOneServer();
}

// Unknown evidence/trash operations are read back only when their independent switch permits.
if (config('services.woocommerce.review_evidence_write', false) || config('services.woocommerce.review_delete_enabled', false)) {
    Schedule::command('reviews:reconcile-operations --no-interaction')->everyFiveMinutes()->withoutOverlapping(10)->onOneServer();
}

// Historical read-state candidates are never implicitly queued or sent.
Artisan::command('mail:read-sync-history {--enqueue}', function (): int {
    $result = app(MailCenterReadSyncIntents::class)->historicalPlan((bool) $this->option('enqueue'));
    $this->line(json_encode($result, JSON_THROW_ON_ERROR));

    return 0;
})->purpose('Preview local historical read candidates; explicit enqueue only with separate gate');

// Recover durable administrator-admitted allocation review operations independently of the browser.
Artisan::command('logistics:allocation-review-batch-recover', function (): int {
    app(AllocationReviewBatch::class)->recover();

    return 0;
});
if (app()->environment('production')) {
    Schedule::command('logistics:allocation-review-batch-recover')->everyMinute()->withoutOverlapping(2)->onOneServer()->runInBackground();
}
