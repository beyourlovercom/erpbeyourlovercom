<?php

namespace App\Modules\Logistics\Experience\Controllers;

use App\Modules\Audit\Application\OrderOperationOutcome;
use App\Modules\Inventory\Application\ExternalWarehouseInventoryPolicy;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Logistics\Application\AllocationCostReviewSettings;
use App\Modules\Logistics\Application\CarrierServiceCatalog;
use App\Modules\Logistics\Application\LogisticsExecutionAccess;
use App\Modules\Logistics\Application\LogisticsReviewAccess;
use App\Modules\Logistics\Application\LogisticsTrackingListStatus;
use App\Modules\Logistics\Application\LogisticsTrackingPushAccess;
use App\Modules\Logistics\Application\OverseaFiles\OverseaOutboundFileService;
use App\Modules\Logistics\Application\OverseaManualShipmentService;
use App\Modules\Logistics\Application\OverseaShipmentCompletion;
use App\Modules\Logistics\Application\OverseaTrackingReturnService;
use App\Modules\Logistics\Application\OverseaWarehouseQueueQuery;
use App\Modules\Logistics\Application\OverseaWarehouseReviewService;
use App\Modules\Logistics\Application\SelectedExportOrderIds;
use App\Modules\Logistics\Application\ShipOut\ShipOutAttemptLedger;
use App\Modules\Logistics\Application\ShipOut\ShipOutMorePlusVerifiedTrackingCompletion;
use App\Modules\Logistics\Application\ShipOut\ShipOutProductionDispatchState;
use App\Modules\Logistics\Application\ShipOut\ShipOutProductionV1OperatorAccess;
use App\Modules\Logistics\Application\ShipOut\ShipOutRetryDispatchService;
use App\Modules\Logistics\Application\WarehouseDispatchStatus;
use App\Modules\Logistics\Application\WarehouseExceptionResolution;
use App\Modules\Logistics\Application\WarehouseFinalSkuResolver;
use App\Modules\Logistics\Application\WarehouseSkuPresentation;
use App\Modules\Logistics\Application\Wlwy\CanadaOutboundBatch;
use App\Modules\Logistics\Application\Xlwms\UsNyOutboundBatch;
use App\Modules\Logistics\Infrastructure\Models\Shipment;
use App\Modules\Logistics\Infrastructure\Xlwms\XlwmsDispatchAttempt;
use App\Modules\Logistics\Infrastructure\Xlwms\XlwmsWebDraftAttempt;
use App\Modules\Orders\Application\OrderContactProjection;
use App\Modules\Orders\Application\OrderFieldRegistry;
use App\Modules\Orders\Application\OrderLogisticsAuthority;
use App\Modules\Orders\Application\OrderProgressQuery;
use App\Modules\Orders\Application\OrderWarehouseRouting;
use App\Modules\Orders\Application\OrderWorkflowGridOptions;
use App\Modules\Orders\Application\OrderWorkflowStatusPolicy;
use App\Modules\Orders\Application\OrderWorkflowStatusProjection;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Products\Application\ProductOrderItemMetadata;
use DomainException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class OverseaWarehouseController
{
    private const DEFAULT_PER_PAGE = 50;

    private const PER_PAGE_OPTIONS = [20, 50, 100];

    private const VIEWS = ['review', 'stockout', 'pending', 'issued', 'shipped', 'exceptions', 'all'];

    public function __construct(
        private readonly OverseaWarehouseReviewService $reviews,
        private readonly OverseaTrackingReturnService $trackingReturns,
        private readonly LogisticsExecutionAccess $executionAccess,
        private readonly ShipOutProductionV1OperatorAccess $shipOutV1Access,
        private readonly LogisticsReviewAccess $reviewAccess,
        private readonly CarrierServiceCatalog $carrierServices,
        private readonly OverseaOutboundFileService $outboundFiles,
        private readonly OrderWorkflowStatusProjection $workflowStatusProjection,
        private readonly OrderProgressQuery $progressQueries,
    ) {}

    public function index(Request $request, ?string $warehouse = null): Response
    {
        $warehouse = in_array($warehouse, ['us-sm', 'us-sj', 'usa-sj'], true) ? 'us-3sm' : $warehouse;
        $warehouseKey = $warehouse ?: 'all';
        abort_unless($warehouseKey === 'all' || array_key_exists($warehouseKey, OverseaWarehouseReviewService::WAREHOUSE_CODE_BY_KEY), 404);
        $requested = (string) $request->query('view');
        // Existing bookmarks remain usable; there are six visible queues.
        $view = match ($requested) {
            'pending_dispatch' => 'pending',
            'dispatched' => 'issued',
            default => in_array($requested, self::VIEWS, true) ? $requested : 'review',
        };
        $perPage = (int) $request->query('per_page', self::DEFAULT_PER_PAGE);
        if (! in_array($perPage, self::PER_PAGE_OPTIONS, true)) {
            $perPage = self::DEFAULT_PER_PAGE;
        }
        $warehouseMap = $this->warehouseMap();
        $selectedWarehouse = $warehouseKey === 'all' ? null : ($warehouseMap[$warehouseKey] ?? null);
        if ($warehouseKey !== 'all') {
            abort_unless($selectedWarehouse, 404, '仓库尚未建立');
        }

        $base = Shipment::query()
            ->with(['order.address', 'order.items.product', 'order.shipment.warehouse', 'order.manualSync', 'order.fulfillmentParent', 'order.fulfillmentAllocation', 'order.operationalMarkers', 'order.originalFulfillmentChildren.shipment.warehouse', 'order.originalFulfillmentChildren.shipment.overseaReview', 'order.originalFulfillmentChildren.operationalMarkers', 'warehouse', 'overseaReview.reviewer'])
            // Staff route owns workbench placement; keep real Shipment facts
            // independent for dispatch and warehouse review.
            ->where(function ($route) use ($warehouseMap): void {
                $route->whereHas('order', fn ($o) => $o->whereIn('routing_warehouse_code',
                    collect($warehouseMap)->pluck('code')->all()))
                    ->orWhere(function ($physical) use ($warehouseMap): void {
                        $physical->whereIn('warehouse_id', collect($warehouseMap)->pluck('id')->all())
                            ->whereHas('order', fn ($o) => $o->whereNull('routing_warehouse_code'));
                    });
            })
            ->whereHas('order', fn ($q) => $q->eligibleForOperations()
                ->where('order_status', '!=', 'cancelled')
                ->whereDoesntHave('externalReferences', fn ($r) => $r->where('provider', 'historical_logistics')));
        if ($selectedWarehouse) {
            OrderWarehouseRouting::shipmentIn($base, $selectedWarehouse['code'], (int) $selectedWarehouse['id']);
        }
        $this->applyView($base, $view);

        // Global Grid V1: keep queries on canonical Shipment/Order records.
        // The legacy UI is a reversible presentation choice, not a new data path.
        $gridEnabled = (string) $request->query('global_grid', '1') !== '0';
        $gridSearch = mb_substr(trim((string) $request->query('search', '')), 0, 100);
        $gridFilters = [
            'carrier' => mb_substr(trim((string) $request->query('filter_carrier', '')), 0, 80),
            'tracking' => mb_substr(trim((string) $request->query('filter_tracking', '')), 0, 100),
        ];
        $gridFilters['contact'] = mb_substr(trim((string) $request->query('filter_contact', '')), 0, 80);
        if ($gridFilters['contact'] !== '') {
            $base->whereHas('order', fn ($q) => app(OrderContactProjection::class)->applyNameFilter($q, $gridFilters['contact']));
        }
        $sortable = ['line' => 'id', 'shipped_at' => 'shipped_at', 'tracking' => 'tracking_number'];
        $sortCol = (string) $request->query('sort_col', 'line');
        $sortCol = array_key_exists($sortCol, $sortable) ? $sortCol : 'line';
        $sortDir = strtolower((string) $request->query('sort_dir', 'desc')) === 'asc' ? 'asc' : 'desc';
        if ($gridEnabled) {
            if ($gridSearch !== '') {
                $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $gridSearch).'%';
                $base->where(fn ($q) => $q
                    ->where('tracking_number', 'like', $like)
                    ->orWhereHas('order', fn ($orders) => $orders->where('erp_order_id', 'like', $like))
                    ->orWhereHas('order.address', fn ($addresses) => $addresses->where('recipient_name', 'like', $like))
                    ->orWhereHas('order.items', fn ($items) => $items->where('sku', 'like', $like)
                        ->orWhere('source_sku', 'like', $like)->orWhere('final_sku', 'like', $like)));
            }
            foreach (['carrier' => 'carrier', 'tracking' => 'tracking_number'] as $key => $field) {
                if ($gridFilters[$key] !== '') {
                    $base->where($field, 'like', '%'.str_replace(['%', '_'], ['\\%', '\\_'], $gridFilters[$key]).'%');
                }
            }
        }

        $shipments = $base->orderBy($sortable[$gridEnabled ? $sortCol : 'line'], $gridEnabled ? $sortDir : 'desc')
            ->paginate($perPage)->withQueryString();
        app(OrderContactProjection::class)->prime($shipments->getCollection()->pluck('order'));
        $trackingStatuses = app(LogisticsTrackingListStatus::class)
            ->forShipments($shipments->getCollection()->pluck('id')->all());
        $start = ($shipments->currentPage() - 1) * $shipments->perPage();
        // One indexed batch read of OMS audit snapshots; no per-row network
        // queries. Nothing from the provider is fetched just to render a list.
        $xlwmsAttempts = in_array($warehouseKey, ['us-ny', 'us-3sm', 'de-tianyun', 'all'], true)
            ? XlwmsDispatchAttempt::query()
                ->whereIn('order_id', $shipments->getCollection()->pluck('order_id')->all())
                ->get()->keyBy(fn ($attempt) => $attempt->order_id.':'.$attempt->warehouse_id)
            : collect();
        // Production V1 projection: local signed attempt ledger only; no
        // ShipOut HTTP request on list render or tab counts.
        $shipOutAttempts = in_array($warehouseKey, ['us-moreplus', 'all'], true)
            ? DB::table('shipout_dispatch_attempts')->where('active_slot', 1)
                ->whereIn('order_id', $shipments->getCollection()->pluck('order_id')->all())
                ->where('provider_warehouse_id', ShipOutProductionDispatchState::MOREPLUS_PROVIDER_WAREHOUSE_ID)
                ->get(['id', 'order_id', 'status', 'provider_order_id', 'provider_warehouse_id'])
                ->keyBy('order_id')
            : collect();
        // Read-only, paginated batch audit projection; never calls ShipOut on list render.
        $shipOutBatchItems = in_array($warehouseKey, ['us-moreplus', 'all'], true)
            && Schema::hasTable('shipout_production_batch_items')
            ? DB::table('shipout_production_batch_items')
                ->where(fn ($q) => ShipOutAttemptLedger::excludeSupersededBatch($q, 'shipout_production_batch_items'))
                ->whereIn('order_id', $shipments->getCollection()->pluck('order_id')->all())
                ->orderByDesc('id')->get(['order_id', 'status', 'result_code', 'provider_order_id', 'updated_at'])->unique('order_id')->keyBy('order_id')
            : collect();
        // Latest durable, sanitized signed OMS evidence: no provider HTTP
        // while listing, pagination or counting.
        $shipOutReadbacks = in_array($warehouseKey, ['us-moreplus', 'all'], true)
            && Schema::hasTable('shipout_oms_readbacks')
            ? DB::table('shipout_oms_readbacks as r')
                ->join('shipout_dispatch_attempts as a', 'a.order_id', '=', 'r.order_id')
                ->where('a.active_slot', 1)
                ->where(fn ($q) => ShipOutAttemptLedger::matchReadback($q, 'r', 'a'))
                ->whereIn('r.order_id', $shipments->getCollection()->pluck('order_id')->all())
                ->orderByDesc('r.id')->get(['r.order_id', 'r.provider_order_id', 'r.provider_status', 'r.state', 'r.reason_code', 'r.checked_at', 'r.last_observed_at'])
                ->unique('order_id')->keyBy('order_id')
            : collect();
        $caAttempts = in_array($warehouseKey, ['ca', 'all'], true)
            ? DB::table('wlwy_ca_batch_items')->where('dry_run', false)
                ->whereIn('shipment_id', $shipments->getCollection()->pluck('id')->all())
                ->orderByDesc('id')->get()->unique('shipment_id')->keyBy('shipment_id') : collect();
        $webDraftAttempts = $warehouseKey === 'us-3sm'
            ? XlwmsWebDraftAttempt::query()->whereIn('order_id', $shipments->getCollection()->pluck('order_id')->all())
                ->latest('id')->get()->unique('order_id')->keyBy('order_id')
            : collect();
        $canRunXlwms = $warehouseKey === 'us-3sm'
            && $this->executionAccess->allows($request->user())
            && (bool) config('xlwms.live_dispatch_enabled', false);

        $metadata = app(ProductOrderItemMetadata::class);
        $fallbackProducts = $metadata->fallbackProductsForOrders($shipments->getCollection()->pluck('order')->filter()->values());

        // Amazon's manual-only table has a different column catalog. A shared legacy
        // provider layout can contain visible OMS columns that cannot be migrated safely.
        // Keep existing staff preferences byte-for-byte intact in their previous namespace.
        $gridPreferenceNamespace = 'grid.logistics.oversea.'.($warehouseKey === 'us-amz' ? 'us-amz.' : '').$view.'.global.v1';
        $orderFields = app(OrderFieldRegistry::class)->forPage($request, $shipments->getCollection()->pluck('order')->filter()->values(), $gridPreferenceNamespace);

        return Inertia::render('Logistics/Oversea/Show', [
            'billingManagerEntry' => config('billing_manager.enabled') && $request->user()->can('billing.overseas'),
            'billingManagerEnabled' => (bool) config('billing_manager.enabled'),
            'orderFields' => $orderFields,
            'gridPreferenceNamespace' => $gridPreferenceNamespace,
            'warehouseKey' => $warehouseKey,
            'warehouse' => $selectedWarehouse,
            'warehouseOptions' => array_values($warehouseMap),
            'view' => $view,
            'globalGridEnabled' => $gridEnabled,
            'gridSearch' => $gridEnabled ? $gridSearch : '',
            'gridSort' => $gridEnabled ? ['colId' => $sortCol, 'direction' => $sortDir] : null,
            'gridFilters' => $gridEnabled ? $gridFilters : ['carrier' => '', 'tracking' => '', 'contact' => $gridFilters['contact']],
            'rows' => $shipments->through(fn (Shipment $shipment, int $index): array => [
                ...$this->row($shipment, $start + $index + 1, $xlwmsAttempts->get($shipment->order_id.':'.$shipment->warehouse_id), $trackingStatuses[(int) $shipment->id] ?? null, $webDraftAttempts->get($shipment->order_id), $shipOutAttempts->get($shipment->order_id), $shipOutBatchItems->get($shipment->order_id), $shipOutReadbacks->get($shipment->order_id), $fallbackProducts),
                ...($shipment->warehouse?->code === 'CA' && $caAttempts->has($shipment->id)
                    ? ['warehouse_dispatch' => CanadaOutboundBatch::projection($caAttempts->get($shipment->id), (string) $shipment->shipment_status)] : []),
                // Logistics access alone is not enough for editing an order's staff workflow progress.
                'can_edit_workflow_status' => $shipment->order !== null
                    && app(OrderWorkflowStatusPolicy::class)->for($shipment->order, $request->user())['can_edit'],
                'workflow_status_options' => $shipment->order !== null
                    ? app(OrderWorkflowStatusPolicy::class)->for($shipment->order, $request->user())['options'] : [],
            ])->toArray(),
            'workflowStatusOptions' => OrderWorkflowGridOptions::customer(),
            'canEditWarehouseRoute' => OrderLogisticsAuthority::allows($request->user()),
            'warehouseRouteOptions' => app(OrderWarehouseRouting::class)->options(),
            'xlwmsAuthorizedOrderId' => $canRunXlwms ? (int) config('xlwms.live_order_id', 0) : 0,
            'xlwmsOmsWebEnabled' => $warehouseKey === 'us-3sm'
                && (bool) config('xlwms.oms_web_enabled', false)
                && filled(config('xlwms.oms_web_token'))
                && filled(config('xlwms.oms_web_hmac_key')),
            // R5-R6 DE uses the approved MorePlus selected-order workflow,
            // with a distinct dry-run-only OMS queue and warehouse audit.
            'nyBatchUi' => $warehouseKey === 'us-ny' && UsNyOutboundBatch::visible()
                && $this->executionAccess->allows($request->user()),
            'nyBatchPaused' => $warehouseKey === 'us-ny' && app()->environment('production') && ! UsNyOutboundBatch::liveEnabled(),
            'nyLatestBatch' => $warehouseKey === 'us-ny' && UsNyOutboundBatch::visible()
                && Schema::hasTable('xlwms_ny_dispatch_batches')
                ? DB::table('xlwms_ny_dispatch_batches')->where('operator_user_id', (int) $request->user()->id)->orderByDesc('created_at')->first(['id', 'status', 'dry_run', 'total']) : null,
            'deTianyunBatchUi' => $warehouseKey === 'de-tianyun'
                && (app()->environment('local', 'testing')
                    || (app()->environment('production')
                        && (bool) config('xlwms.de_order_batch_read_enabled', false)))
                && $this->executionAccess->allows($request->user()),
            'deTianyunBatchSimulation' => $warehouseKey === 'de-tianyun'
                && app()->environment('local', 'testing'),
            'deTianyunBatchLiveEnabled' => $warehouseKey === 'de-tianyun'
                && app()->environment('production')
                && (bool) config('xlwms.de_order_batch_read_enabled', false)
                && (bool) config('xlwms.de_order_batch_live_enabled', false)
                && (array) config('xlwms.de_verified_channel_codes', []) !== []
                && (config('xlwms.de_operator_batch_enabled', false) || (array) config('xlwms.de_order_batch_live_order_ids', []) !== [])
                && $this->executionAccess->allows($request->user()),
            'deTianyunLatestBatch' => $warehouseKey === 'de-tianyun'
                && (app()->environment('local', 'testing')
                    || (app()->environment('production')
                        && (bool) config('xlwms.de_order_batch_read_enabled', false)))
                && Schema::hasTable('xlwms_de_dispatch_batches')
                ? DB::table('xlwms_de_dispatch_batches')
                    ->where('operator_user_id', (int) $request->user()->id)
                    ->orderByDesc('created_at')->orderByDesc('id')
                    ->first(['id', 'status', 'dry_run', 'total'])
                : null,
            // Production V1 is visible as a separate, default-OFF workbench;
            // never make Sandbox flags active in Production.
            // Administrative visibility and read-only history remain available
            // while the real POST batch gate is OFF after provider duplicates.
            // Never couple viewing a disabled button to permission to POST.
            'caBatchUi' => $warehouseKey === 'ca' && CanadaOutboundBatchController::visible(),
            'caBatchPaused' => $warehouseKey === 'ca' && app()->environment('production') && (! config('wlwy.ca_dispatch_enabled') || ! config('wlwy.ca_dispatch_owner_approved') || ! config('wlwy.ca_duplicate_contract_verified') || ! config('wlwy.ca_batch_contract_verified')),
            'caLatestBatch' => $warehouseKey === 'ca' && CanadaOutboundBatchController::visible()
                ? DB::table('wlwy_ca_batches')->where('operator_user_id', $request->user()->id)->orderByDesc('created_at')->first(['id', 'status', 'dry_run', DB::raw('(select count(*) from wlwy_ca_batch_items where batch_id=wlwy_ca_batches.id) as total')]) : null,
            'shipoutProductionBatchUi' => $warehouseKey === 'us-moreplus'
                && (app()->environment(['local', 'testing'])
                    ? $request->user()?->can('logistics.view')
                    : (app()->environment('production')
                        && $this->shipOutV1Access->allows($request->user())
                        && (bool) config('shipout.production_read_enabled', false))),
            'shipoutProductionBatchPaused' => app()->environment('production')
                && (! (bool) config('shipout.production_v1_batch_enabled', false)
                    || ! (bool) config('shipout.production_v1_batch_owner_approved', false)),
            'shipoutProductionBatchDryRun' => ! app()->environment('production'),
            'shipoutProductionLatestBatch' => $warehouseKey === 'us-moreplus'
                && (app()->environment(['local', 'testing'])
                    || (app()->environment('production') && $this->shipOutV1Access->allows($request->user())))
                && Schema::hasTable('shipout_production_batches')
                ? DB::table('shipout_production_batches')
                    ->where('operator_user_id', (int) $request->user()->id)
                    ->orderByDesc('created_at')->orderByDesc('id')
                    ->first(['id', 'status', 'dry_run', 'total'])
                : null,
            'shipoutProductionUi' => $warehouseKey === 'us-moreplus'
                && app()->environment('production'),
            'shipoutProductionReadEnabled' => $warehouseKey === 'us-moreplus'
                && app()->environment('production')
                && (bool) config('shipout.production_read_enabled', false)
                && (bool) config('shipout.production_v1_read_enabled', false),
            'shipoutProductionMinOrderId' => $warehouseKey === 'us-moreplus'
                ? (int) config('shipout.production_v1_min_order_id', 0) : 0,
            'shipoutProductionOperatorAllowed' => $warehouseKey === 'us-moreplus'
                && app()->environment('production')
                && $this->shipOutV1Access->allows($request->user()),
            'shipoutProductionDispatchEnabled' => $warehouseKey === 'us-moreplus'
                && app()->environment('production')
                && (bool) config('shipout.production_read_enabled', false)
                && (bool) config('shipout.production_dispatch_enabled', false)
                && (bool) config('shipout.production_v1_read_enabled', false)
                && (bool) config('shipout.production_v1_dispatch_enabled', false)
                && (bool) config('shipout.production_v1_owner_approved', false)
                && $this->shipOutV1Access->allows($request->user())
                && (int) config('shipout.production_v1_min_order_id', 0) > 0,
            'shipoutSandboxReadEnabled' => $warehouseKey === 'us-moreplus'
                && ! app()->environment('production')
                && (bool) config('shipout.sandbox_read_enabled', false),
            'shipoutSandboxDispatchEnabled' => $warehouseKey === 'us-moreplus'
                && ! app()->environment('production')
                && (bool) config('shipout.sandbox_dispatch_enabled', false),
            'shipoutSandboxOwnLabelEnabled' => $warehouseKey === 'us-moreplus'
                && ! app()->environment('production')
                && in_array('6', array_map('trim', explode(',', (string) config('shipout.sandbox_enabled_modes', '9'))), true)
                && (bool) config('shipout.sandbox_dispatch_enabled', false),
            'shipoutSandboxSpecifiedChannel' => $warehouseKey === 'us-moreplus'
                && ! app()->environment('production')
                && in_array('10', array_map('trim', explode(',', (string) config('shipout.sandbox_enabled_modes', '9'))), true)
                && trim((string) config('shipout.sandbox_service_group_id', '')) !== ''
                ? [
                    'id' => trim((string) config('shipout.sandbox_service_group_id')),
                    'label' => trim((string) config('shipout.sandbox_service_group_label', '指定仓库渠道')),
                ] : null,
            'shipoutSandboxTrackingApplyEnabled' => $warehouseKey === 'us-moreplus'
                && ! app()->environment('production')
                && (bool) config('shipout.sandbox_tracking_apply_enabled', false),
            'shipoutSandboxAuthorizedOrderNo' => $warehouseKey === 'us-moreplus'
                ? trim((string) config('shipout.sandbox_order_allowlist', '')) : '',

            'xlwmsBatchEnabled' => $canRunXlwms && (bool) config('xlwms.warehouse_batch_dispatch_enabled', false) && (int) config('xlwms.live_order_id', 0) > 0,
            // Inertia partial row/filter reloads must not run seven expensive
            // count subqueries for counts the browser did not request.
            'viewCounts' => fn () => $this->viewCounts($warehouseMap, $selectedWarehouse),
            'canResolveException' => $this->executionAccess->allows($request->user()),
            'manualTransferWarehouses' => fn () => Warehouse::query()->where('is_active', true)
                ->whereIn(DB::raw('UPPER(code)'), [...array_values(OverseaWarehouseReviewService::WAREHOUSE_CODE_BY_KEY), 'FACTORY'])
                ->orderBy('name')->get(['id', 'code', 'name']),
            'canReview' => $this->reviewAccess->allows($request->user()),
            'canArchive' => (bool) ($request->user()?->can('orders.view') && $request->user()?->can('orders.archive')),
            'canOperate' => ($warehouseKey !== 'all' || $view === 'pending')
                && $this->executionAccess->allows($request->user()),
            'canTrackingSync' => app(LogisticsTrackingPushAccess::class)->allows($request->user()),
            'carrierOptions' => $this->carrierServices->options(),
            'trackingImportPreview' => $warehouseKey === 'all' ? null : (collect((array) $request->session()->get($this->trackingSessionKey($warehouseKey), []))->except('normalized_rows')->all() ?: null),
        ]);
    }

    /**
     * Final US-SM V1: export a single manually-importable OMS file, never a
     * provider CREATE. Ordinary downloads keep one durable reference; approved reship is separate.
     */
    public function exportManualUsSmOrder(int $order): HttpResponse
    {
        $warehouseId = $this->warehouseMap()['us-3sm']['id'] ?? null;
        abort_unless($warehouseId, 404, '世迈仓未配置');
        $shipment = Shipment::query()
            ->with(['order.address', 'order.items', 'warehouse', 'overseaReview'])
            ->where('order_id', $order)->where('warehouse_id', $warehouseId)
            ->firstOrFail();
        abort_if($shipment->order?->routing_warehouse_code !== null
            && $shipment->order->routing_warehouse_code !== 'US-SM',
            409, '订单已转移至另一所属分仓，禁止原世迈仓重复导出。');
        $approved = $shipment->overseaReview?->status === 'approved'
            && (int) $shipment->overseaReview->reviewed_warehouse_id === (int) $shipment->warehouse_id;
        abort_unless($approved, 422, '订单尚未通过海外仓审核，请先审核。');
        abort_unless($shipment->order && $shipment->order->order_status?->value !== 'cancelled',
            422, '已取消的 ERP 订单不能导出。');
        abort_if($shipment->order->isOperationallyArchived(), 409, '运营归档订单不可导出发货文件。');
        $file = $this->outboundFiles->exportManualUsSmOrder($shipment);
        app(OrderOperationOutcome::class)->record(request(), $shipment->order, 'order.dispatch_export_result', 'generated');

        return response($file['bytes'], 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$file['filename'].'"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function export(Request $request, string $warehouse): HttpResponse
    {
        $selectedIds = SelectedExportOrderIds::fromRequest($request);
        $warehouse = in_array($warehouse, ['us-sm', 'us-sj', 'usa-sj'], true) ? 'us-3sm' : $warehouse;
        $warehouseMap = $this->warehouseMap();
        $selectedWarehouse = $warehouseMap[$warehouse] ?? null;
        abort_unless($selectedWarehouse && $selectedWarehouse['code'] !== 'US-AMZ', 404, '仓库尚未建立或仅支持人工逐单发货');

        $shipments = Shipment::query()
            ->with(['order.address', 'order.items.product', 'order.shipment.warehouse', 'order.manualSync', 'order.fulfillmentParent', 'order.fulfillmentAllocation', 'order.operationalMarkers', 'order.originalFulfillmentChildren.shipment.warehouse', 'order.originalFulfillmentChildren.shipment.overseaReview', 'order.originalFulfillmentChildren.operationalMarkers', 'warehouse', 'overseaReview'])
            ->where('warehouse_id', $selectedWarehouse['id'])
            ->whereHas('order', fn ($q) => $q->eligibleForOperations()
                ->where(fn ($routing) => $routing->whereNull('routing_warehouse_code')
                    ->orWhere('routing_warehouse_code', $selectedWarehouse['code']))
                ->where('order_status', '!=', 'cancelled')
                ->whereDoesntHave('externalReferences', fn ($r) => $r->where('provider', 'historical_logistics')));
        $this->applyView($shipments, 'pending');
        if ($selectedIds !== null) {
            $shipments->whereIn('order_id', $selectedIds);
        }
        $exportShipments = $shipments->latest('id')->get();
        if ($selectedIds !== null) {
            abort_unless($exportShipments->count() === count($selectedIds), 422, '所选订单不属于该仓库待发货列表，请刷新后重选。');
        }
        $blocked = [];
        if ((bool) config('warehouse_final_sku.require_verified_mapping')) {
            $resolver = app(WarehouseFinalSkuResolver::class);
            $exportShipments = $exportShipments->filter(function (Shipment $shipment) use ($resolver, &$blocked): bool {
                $order = $shipment->order;
                $reasons = $order ? $resolver->blockers($order) : ['找不到订单'];
                if ($reasons !== []) {
                    $blocked[] = ($order?->erp_order_id ?: '#'.$shipment->order_id).'：'.implode('、', $reasons);

                    return false;
                }

                return true;
            })->values();
            abort_if($blocked !== [] && $exportShipments->isEmpty(), 422,
                '存在不可导出的海外仓订单。'.implode('；', array_slice($blocked, 0, 10)));
        }
        try {
            $file = $this->outboundFiles->exportReady($warehouse, $exportShipments);
            $blocked = [...$blocked, ...$file['blocked']];
            foreach ($exportShipments as $shipment) {
                if ($shipment->order && in_array((int) $shipment->order_id, $file['exported_order_ids'], true)) {
                    app(OrderOperationOutcome::class)->record($request, $shipment->order, 'order.dispatch_export_result', 'generated');
                } elseif ($shipment->order && in_array((int) $shipment->order_id, $file['blocked_order_ids'], true)) {
                    app(OrderOperationOutcome::class)->record($request, $shipment->order, 'order.dispatch_export_result', 'not_completed');
                }
            }

        } catch (DomainException|InvalidArgumentException $e) {
            abort(422, $e->getMessage());
        }

        return response($file['bytes'], 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$file['filename'].'"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'X-BYL-Exported-Orders' => (string) $file['exported_count'],
            'X-BYL-Blocked-Orders' => (string) count($blocked),
            'X-BYL-Blocked-Details' => rawurlencode(implode('；', array_slice($blocked, 0, 5))),
        ]);
    }

    public function previewTrackingReturn(Request $request, string $warehouse): RedirectResponse
    {
        $warehouse = in_array($warehouse, ['us-sm', 'us-sj', 'usa-sj'], true) ? 'us-3sm' : $warehouse;
        abort_unless($warehouse !== 'us-amz' && array_key_exists($warehouse, OverseaWarehouseReviewService::WAREHOUSE_CODE_BY_KEY), 404);
        $request->validate(['file' => ['required', 'file', 'extensions:xlsx,csv,txt', 'max:10240']]);
        $preview = $this->trackingReturns->preview($warehouse, $request->file('file'));
        $request->session()->put($this->trackingSessionKey($warehouse), $preview);

        return redirect("/logistics/oversea/{$warehouse}?view=pending")
            ->with('success', sprintf('单号表预览完成：可应用 %d，重复/已应用 %d，阻断 %d。', $preview['apply_count'], $preview['noop_count'], $preview['blocked_count']));
    }

    public function applyTrackingReturn(Request $request, string $warehouse): RedirectResponse|JsonResponse
    {
        $warehouse = in_array($warehouse, ['us-sm', 'us-sj', 'usa-sj'], true) ? 'us-3sm' : $warehouse;
        abort_unless($warehouse !== 'us-amz' && array_key_exists($warehouse, OverseaWarehouseReviewService::WAREHOUSE_CODE_BY_KEY), 404);
        $data = $request->validate(['token' => ['required', 'string', 'size:64'], 'risk_confirmation' => ['sometimes', 'nullable', 'string', 'max:4096']]);
        $key = $this->trackingSessionKey($warehouse);
        $stored = $request->session()->get($key);
        abort_unless(is_array($stored), 409, '没有有效的单号表预览，请重新上传。');
        $result = $this->trackingReturns->apply($warehouse, $stored, $data['token'], $request->user(), $data['risk_confirmation'] ?? null);
        app(OrderOperationOutcome::class)->recordTrackingImport($request, $result['rows']);

        $request->session()->forget($key);
        $pending = collect($result['sync'])->where('status', 'pending')->count();
        $handoffFailed = collect($result['sync'])->where('status', 'handoff_failed')->count();

        $issues = collect($result['rows'])->whereIn('status', ['blocked', 'failed']);
        $details = $issues->take(5)->map(fn ($row) => $row['order_number'].'：'.$row['message'])->implode('；');
        $message = sprintf('ERP 发货已登记 %d 单，重复跳过 %d 单，阻断 %d 单，执行失败 %d 单；官网待同步 %d 单，任务登记异常 %d 单。',
            $result['applied_count'], $result['noop_count'], $result['blocked_count'], $result['failed_count'], $pending, $handoffFailed);

        if ($request->expectsJson()) {
            return response()->json(['message' => $message, 'applied_count' => $result['applied_count'],
                'blocked_count' => $result['blocked_count'], 'failed_count' => $result['failed_count'],
                'sync_handoff_failed_count' => $handoffFailed]);
        }

        return redirect("/logistics/oversea/{$warehouse}?view=".($result['applied_count'] > 0 ? 'shipped' : 'pending'))
            ->with($handoffFailed || $issues->isNotEmpty() ? 'warning' : 'success',
                $message.($details !== '' ? ' '.$details.($issues->count() > 5 ? '（仅显示前5条，请核对原文件）' : '') : ''));
    }

    public function updateDraft(Request $request, Order $order): RedirectResponse|JsonResponse
    {
        $data = $request->validate([
            'warehouse_id' => ['sometimes', 'required', 'integer', Rule::exists('warehouses', 'id')->where('is_active', true)],
            'expected_warehouse_id' => ['sometimes', 'required_with:warehouse_id', 'integer'],
            'note' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'carrier' => ['sometimes', 'required', 'string', 'max:191', Rule::exists('logistics_carriers', 'name')->where('is_active', true)],
            'service' => ['sometimes', 'nullable', 'string', 'max:191'],
            'tracking_number' => ['sometimes', 'nullable', 'string', 'max:128'],
            'confirm_shipped' => ['sometimes', 'boolean'],
            'risk_confirmation' => ['sometimes', 'nullable', 'string', 'max:4096'],
        ]);
        $confirmShipped = (bool) ($data['confirm_shipped'] ?? false);
        $riskConfirmation = $data['risk_confirmation'] ?? null;
        unset($data['confirm_shipped'], $data['risk_confirmation']);
        $movedTracking = false;
        $remark = trim((string) ($data['note'] ?? ''));
        // MorePlus: a strict USPS 22-digit tracking value belongs to Tracking,
        // not free-form review notes. Never alter actual fulfillment status.
        if (preg_match('/\A(?:92|93|94)[0-9]{20}\z/D', $remark) === 1) {
            $order->loadMissing('shipment.warehouse');
            $shipment = $order->shipment;
            if (strcasecmp((string) ($shipment?->warehouse?->code ?? ''), 'US-LA') === 0) {
                abort_unless($this->executionAccess->allows($request->user()), 403,
                    '仅具有发货执行权限的员工可以填写 Tracking');
                abort_unless($shipment?->shipment_status === 'pending', 409,
                    '已发货订单不能通过备注改写 Tracking');
                $existing = trim((string) $shipment->tracking_number);
                abort_if(($existing !== '' && $existing !== $remark)
                    || (isset($data['tracking_number'])
                        && filled($data['tracking_number'])
                        && trim((string) $data['tracking_number']) !== $remark), 409,
                    '订单已有不同 Tracking，禁止用备注覆盖');
                abort_if(DB::table('shipments')->where('tracking_number', $remark)
                    ->where('order_id', '!=', $order->id)->exists(), 409,
                    'Tracking 已关联其他订单，禁止重复使用');
                $data['tracking_number'] = $remark;
                $data['note'] = null;
                $movedTracking = true;
            }
        }

        if ($confirmShipped) {
            abort_unless($this->executionAccess->allows($request->user()), 403, '当前账号没有确认发货权限');
            $order->loadMissing('shipment.warehouse');
            $currentCode = OverseaWarehouseReviewService::canonicalWarehouseCode($order->shipment?->warehouse?->code);
            $targetCode = isset($data['warehouse_id']) ? Warehouse::query()->whereKey($data['warehouse_id'])->value('code') : null;
            abort_if($currentCode === 'US-AMZ' || OverseaWarehouseReviewService::canonicalWarehouseCode($targetCode) === 'US-AMZ',
                409, '亚马逊仓请先暂存 Tracking，再逐单确认真实发货。');
        }
        if (! $this->executionAccess->allows($request->user())) {
            $forbidden = array_diff(array_keys($data), ['warehouse_id', 'expected_warehouse_id', 'note']);
            abort_if($forbidden !== [], 403, '当前账号仅可审核，不可修改发货执行字段');
        }

        if (array_key_exists('warehouse_id', $data)) {
            abort_unless($this->reviewAccess->allows($request->user()), 403, '当前账号没有审核改仓权限');
        }
        $scopedCompletion = OverseaShipmentCompletion::enabled();
        $priorTracking = $scopedCompletion && filled($data['tracking_number'] ?? null)
            ? trim((string) $order->shipment()->value('tracking_number')) : null;
        $isNewTracking = filled($data['tracking_number'] ?? null)
            && (! $scopedCompletion || (! $movedTracking && trim((string) $data['tracking_number']) !== $priorTracking));
        $manualRisk = $request->expectsJson() && array_keys($data) === ['tracking_number'] && $this->executionAccess->allows($request->user())
            ? ['confirmation' => $riskConfirmation, 'intent' => $confirmShipped ? 'confirm_shipped' : 'save_tracking'] : null;
        $updated = $this->reviews->updateDraft($order, $data, $request->user(), $manualRisk);

        $completion = null;
        $morePlus = OverseaWarehouseReviewService::canonicalWarehouseCode($updated->shipment?->warehouse?->code) === 'US-LA';
        if ($isNewTracking
            && (! $confirmShipped || $scopedCompletion)
            && $morePlus
            && $this->executionAccess->allows($request->user())) {
            // One independent signed GET only for MorePlus: exact OMS Shipped
            // and physical outbound proof. Never write to ShipOut.
            $completion = app(ShipOutMorePlusVerifiedTrackingCompletion::class)
                ->tryComplete($updated, $request->user());
        }
        $completionError = null;
        if ($confirmShipped && $isNewTracking && ! $movedTracking && ! ($scopedCompletion && $morePlus)) {
            try {
                $tracking = trim((string) $data['tracking_number']);
                abort_unless(preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:\/\+\-]*\z/D', $tracking) === 1, 422, '请填写有效物流单号');
                abort_if(DB::table('shipments')->where('tracking_number', $tracking)->where('order_id', '!=', $order->id)->exists(), 409, 'Tracking 已关联其他订单');
                $service = app(OverseaManualShipmentService::class);
                $code = OverseaWarehouseReviewService::canonicalWarehouseCode($updated->shipment?->warehouse?->code);
                $result = $code === 'US-SM'
                    ? $service->confirmUsSm($updated, (string) $data['tracking_number'], $request->user())
                    : $service->confirmNonOms($updated, (string) $data['tracking_number'], $request->user());
                $completion = ['status' => 'shipped', 'website_sync' => data_get($result, 'sync.status')];
            } catch (\Throwable $error) {
                $completionError = $error instanceof HttpExceptionInterface
                    ? $error->getMessage() : '请核对发货记录及同步回执';
                Log::warning('OVERSEA_TRACKING_CONFIRM_FAILED', ['order_id' => $order->id, 'type' => $error::class]);
            }
        }
        $latest = $updated->fresh(['shipment.warehouse', 'shipment.overseaReview']);
        $saved = $latest->shipment;
        $erpCompleted = $scopedCompletion && $latest->order_status?->value === 'completed';
        $message = $completion && $completion['status'] === 'shipped'
            ? ($erpCompleted ? '海外发货已核实，ERP 工作状态已完成；如有官网订单，由同步模块处理'
                : ($confirmShipped ? '人工确认成功，ERP 已发货；官网由同步模块处理' : '仓库真实出库凭证已核实，ERP 已发货；官网由同步模块处理'))
            : ($completionError ? 'Tracking 已保存，但确认发货未完成：'.$completionError.' [OVERSEA_TRACKING_CONFIRM_FAILED]' : ($movedTracking
                ? '已将 USPS 单号自动归位 Tracking No.；仍待真实出库核实'
                : ($completion && ($confirmShipped || $scopedCompletion) ? 'Tracking 已保存，仓库尚未确认真实出库，系统继续查询' : '字段已保存，无需刷新页面')));

        // Axios inline edit: one tiny JSON response, no Inertia redirect,
        // no full order-list SQL query, and no page reload.
        if ($request->expectsJson()) {
            return response()->json([
                'order_id' => (int) $latest->id,
                'warehouse_id' => $saved?->warehouse_id,
                'warehouse_code' => $saved?->warehouse?->code,
                'warehouse_name' => $saved?->warehouse?->name,
                'routing_warehouse' => app(OrderWarehouseRouting::class)->project($latest),
                'review_status' => $saved?->overseaReview?->status ?? 'pending',
                'carrier_selection_source' => $saved?->carrier_selection_source,
                'shipment_status' => $saved?->shipment_status,
                'tracking_number' => $saved?->tracking_number,
                'carrier' => $saved?->carrier,
                'service' => $saved?->service,
                'note' => $saved?->overseaReview?->note,
                'auto_shipped' => $completion && $completion['status'] === 'shipped',
                'website_sync' => $completion['website_sync'] ?? null,
                'completion_error' => $completionError,
                'tracking_moved' => $movedTracking,
                'message' => $message,
            ])->header('Cache-Control', 'no-store, private');
        }

        return back()->with('success', $message);
    }

    /** The same review privileges as single-order actions; each row validates independently. */
    public function batchReview(Request $request): JsonResponse
    {
        abort_unless($this->reviewAccess->allows($request->user()), 403);
        $data = $request->validate([
            'order_ids' => ['required', 'array', 'min:1', 'max:50'],
            'order_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'action' => ['required', Rule::in(['approve', 'stockout', 'reject', 'restock'])],
            'reason' => ['required_if:action,reject', 'nullable', 'string', 'min:3', 'max:500'],
        ]);
        $results = [];
        foreach ($data['order_ids'] as $orderId) {
            $id = (int) $orderId;
            try {
                $order = Order::query()->findOrFail($id);
                $outcome = match ($data['action']) {
                    'approve' => $this->reviews->approve($order, $request->user()),
                    'stockout' => $this->reviews->stockout($order, $request->user()),
                    'restock' => $this->reviews->restock($order, $request->user()),
                    'reject' => $this->reviews->reject($order, trim($data['reason']), $request->user()),
                };
                $warnings = $data['action'] === 'approve' && is_array($outcome) ? $outcome : [];
                $results[] = ['order_id' => $id, 'ok' => true, 'message' => '已处理', 'stock_warnings' => $warnings];
            } catch (HttpExceptionInterface $e) {
                $results[] = ['order_id' => $id, 'ok' => false, 'message' => $e->getStatusCode() === 403 ? '无操作权限' : ($e->getMessage() ?: '状态已变化')];
            } catch (ModelNotFoundException $e) {
                $results[] = ['order_id' => $id, 'ok' => false, 'message' => '订单不存在'];
            } catch (DomainException|InvalidArgumentException $e) {
                $results[] = ['order_id' => $id, 'ok' => false, 'message' => '业务状态不允许操作'];
            }
        }

        app(OrderOperationOutcome::class)->recordBatch($request, $results, 'order.batch_oversea_review');

        return response()->json([
            'results' => $results,
            'success_count' => count(array_filter($results, fn (array $r): bool => $r['ok'])),
            'failed_count' => count(array_filter($results, fn (array $r): bool => ! $r['ok'])),
        ]);
    }

    public function stockout(Request $request, Order $order): RedirectResponse
    {
        abort_unless($this->reviewAccess->allows($request->user()), 403);
        $this->reviews->stockout($order, $request->user());

        return back()->with('success', '订单已标记缺货，禁止发货。');
    }

    public function restock(Request $request, Order $order): RedirectResponse
    {
        abort_unless($this->reviewAccess->allows($request->user()), 403);
        $this->reviews->restock($order, $request->user());

        return back()->with('success', $order->fresh()->workflow_status === 'pending_review' ? '已解除缺货，等待当前仓库审核。' : '已确认到货并审核通过，进入待发货。');
    }

    public function approve(Request $request, Order $order): RedirectResponse
    {
        $data = $request->validate(['note' => ['sometimes', 'nullable', 'string', 'max:1000']]);
        $warnings = $this->reviews->approve($order, $request->user(), isset($data['note']) ? trim((string) $data['note']) : null);

        return back()->with('success', '订单已通过审核，进入待发货'.($warnings === [] ? '' : '；库存提示（不影响人工审核）：'.implode('；', $warnings).'。实际 API 发货仍须校验。'));
    }

    public function reopenReview(Request $request, Order $order): RedirectResponse
    {
        $reopened = $this->reviews->reopenReview($order, $request->user());
        $code = OverseaWarehouseReviewService::canonicalWarehouseCode($reopened->shipment?->warehouse?->code);
        $key = array_search($code, OverseaWarehouseReviewService::WAREHOUSE_CODE_BY_KEY, true);
        abort_unless(is_string($key), 422, '该订单不是海外仓订单');

        return redirect("/logistics/oversea/{$key}?view=review")->with('success', '订单已重新进入审核，可重新分配仓库');
    }

    public function reject(Request $request, Order $order): RedirectResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'min:3', 'max:500']]);
        $this->reviews->reject($order, trim($data['note']), $request->user());

        return back()->with('success', '订单已驳回并退回运营重新分仓');
    }

    private function trackingSessionKey(string $warehouseKey): string
    {
        return 'logistics.oversea_tracking_return.'.$warehouseKey;
    }

    private function warehouseMap(): array
    {
        $byCode = Warehouse::query()
            ->where('is_active', true)
            ->get()
            ->filter(fn (Warehouse $warehouse): bool => OverseaWarehouseReviewService::canonicalWarehouseCode($warehouse->code) !== null)
            ->keyBy(fn (Warehouse $warehouse): string => (string) OverseaWarehouseReviewService::canonicalWarehouseCode($warehouse->code));

        return collect(OverseaWarehouseReviewService::WAREHOUSE_CODE_BY_KEY)
            ->mapWithKeys(function (string $code, string $key) use ($byCode): array {
                $warehouse = $byCode->get($code);
                if (! $warehouse) {
                    return [];
                }

                return [$key => [
                    'key' => $key,
                    'id' => $warehouse->id,
                    'code' => $code,
                    'label' => $code === 'US-AMZ' ? '亚马逊仓库发货' : $warehouse->name,
                    'carrier' => OverseaWarehouseReviewService::CARRIER_BY_CODE[$code] ?? null,
                    'url' => "/logistics/oversea/{$key}",
                ]];
            })->all();
    }

    private function applyView($query, string $view): void
    {
        app(OverseaWarehouseQueueQuery::class)->applyView($query, $view);
    }

    private function viewCounts(array $warehouseMap, ?array $selectedWarehouse): array
    {
        $counts = [];
        foreach (self::VIEWS as $view) {
            $query = Shipment::query()
                ->where(function ($route) use ($warehouseMap): void {
                    $route->whereHas('order', fn ($o) => $o->whereIn('routing_warehouse_code',
                        collect($warehouseMap)->pluck('code')->all()))
                        ->orWhere(fn ($fallback) => $fallback
                            ->whereIn('warehouse_id', collect($warehouseMap)->pluck('id')->all())
                            ->whereHas('order', fn ($o) => $o->whereNull('routing_warehouse_code')));
                })
                ->whereHas('order', fn ($q) => $q->eligibleForOperations()->where('order_status', '!=', 'cancelled')
                    ->whereDoesntHave('externalReferences', fn ($r) => $r->where('provider', 'historical_logistics')));
            if ($selectedWarehouse) {
                OrderWarehouseRouting::shipmentIn($query, $selectedWarehouse['code'], (int) $selectedWarehouse['id']);
            }
            $this->applyView($query, $view);
            $counts[$view] = $query->count();
        }

        return $counts;
    }

    private function row(Shipment $shipment, int $line, ?XlwmsDispatchAttempt $xlwms = null, ?array $tracking = null, ?XlwmsWebDraftAttempt $webDraft = null, ?object $shipOutAttempt = null, ?object $shipOutBatchItem = null, ?object $shipOutReadback = null, array $fallbackProducts = []): array
    {
        $order = $shipment->order;
        $trackingState = app(LogisticsTrackingListStatus::class)
            ->currentStatus($tracking, $order?->manualSync?->website_sync_status);
        $review = $shipment->overseaReview;
        $effectiveApproved = $review?->status === 'approved'
            && (int) $review->reviewed_warehouse_id === (int) $shipment->warehouse_id;

        // Mirror the queue's release fence in the row projection. Retain
        // historical batch evidence; only suppress an acknowledged pre-CREATE skip.
        $release = $order?->operationalMarkers->firstWhere('marker', WarehouseExceptionResolution::RETRY_RELEASED);
        if ($shipOutAttempt === null && $shipOutReadback === null && ($shipOutBatchItem->status ?? null) === 'skipped'
            && blank($shipOutBatchItem->provider_order_id ?? null)
            && $release?->marked_at !== null && isset($shipOutBatchItem->updated_at)
            && $release->marked_at->gte(Carbon::parse($shipOutBatchItem->updated_at))) {
            $shipOutBatchItem = null;
        }

        $manualTakeover = $order?->operationalMarkers->contains('marker', 'warehouse_manual_takeover') ?? false;
        $dispatch = strtoupper((string) $shipment->warehouse?->code) === 'US-LA'
            ? ShipOutProductionDispatchState::warehouseDispatch($shipOutAttempt, (string) $shipment->shipment_status, $shipOutBatchItem, $shipOutReadback)
            : WarehouseDispatchStatus::from((string) $shipment->shipment_status, $xlwms, $shipment->warehouse?->code);
        if ($manualTakeover && $shipment->shipment_status === 'pending') {
            $dispatch['label'] = '已人工接管 · '.$dispatch['label'];
            $dispatch['can_prepare_cancelled_retry'] = false;
        }

        return [
            'line' => $line,
            'order_id' => $order?->id,
            'erp_order_id' => $order?->erp_order_id,
            ...app(OrderContactProjection::class)->for($order),
            'order_url' => $order ? "/orders/{$order->id}" : null,
            'fulfillment_parent_id' => $order?->fulfillment_parent_id,
            'recipient_name' => $order?->address?->recipient_name,
            'order_date' => $order?->order_date?->toDateString(),
            'country' => $order?->address?->country,
            'warehouse_id' => $shipment->warehouse_id,
            'warehouse_code' => $shipment->warehouse?->code,
            'warehouse_name' => $shipment->warehouse?->name,
            'carrier' => $shipment->carrier ?: OverseaWarehouseReviewService::carrierForWarehouseCode($shipment->warehouse?->code),
            'service' => $shipment->service,
            'carrier_selection_source' => $shipment->carrier_selection_source,
            'tracking_number' => $shipment->tracking_number,
            'progress' => $review?->progress ?? 'pending_review',
            'note' => $review?->note,
            'reviewer_name' => $review?->reviewer?->name,
            'reviewed_at' => $review?->reviewed_at?->copy()->timezone('Asia/Shanghai')->format('Y-m-d H:i'),
            'review_status' => $order?->workflow_status === 'out_of_stock' && $shipment->shipment_status === 'pending'
                ? 'stockout'
                : ($effectiveApproved ? 'approved'
                    : ($review?->status === 'stockout'
                        && (int) $review->reviewed_warehouse_id === (int) $shipment->warehouse_id ? 'stockout' : 'pending')),
            'shipment_status' => $shipment->shipment_status,
            'stock_details' => $order && $shipment->warehouse?->code === 'US-SM' ? ExternalWarehouseInventoryPolicy::advisory($order, 'US-SM') : [],
            'retry_released' => $order?->operationalMarkers->contains('marker', WarehouseExceptionResolution::RETRY_RELEASED) ?? false,
            'workflow_status_projection' => $order ? $this->workflowStatusProjection->for($order) : null,
            'routing_warehouse' => $order ? app(OrderWarehouseRouting::class)->project($order) : null,
            'workflow_revision' => (int) ($order?->workflow_revision ?? 0),
            'routing_revision' => (int) ($order?->routing_revision ?? 0),
            'can_request_unsubmitted_transfer' => $order && ($order->fulfillment_parent_id === null || $order->fulfillment_role === 'original') && $shipment->shipment_status === 'pending'
                && blank($shipment->tracking_number) && $shipment->shipped_at === null
                && ! $manualTakeover && ! $shipOutAttempt && ! $xlwms && ! $webDraft
                && ! $order?->allocation_frozen
                && ! in_array($order?->fulfillmentAllocation?->status, [AllocationCostReviewSettings::PENDING], true),
            // Visibility only: the transfer service repeats all family, stock, OMS and review gates.
            'can_request_cancelled_moreplus_ny_transfer' => strtoupper((string) $shipment->warehouse?->code) === 'US-LA'
                && $order?->fulfillment_parent_id !== null && $order?->fulfillment_role === 'original'
                && $order?->fulfillment_suffix === 'A' && $shipment->shipment_status === 'pending'
                && blank($shipment->tracking_number) && $shipment->shipped_at === null
                && ($shipOutReadback->state ?? null) === 'cancelled'
                && (int) ($shipOutReadback->provider_status ?? 0) === 6
                && ($shipOutReadback->reason_code ?? null) !== 'PROVIDER_DUPLICATE_ORDER'
                && filled($shipOutAttempt->provider_order_id ?? null),
            'order_kind' => $order?->order_kind?->value,
            'warehouse_dispatch' => $dispatch,
            'manual_takeover' => $manualTakeover,
            'shipout_retry_enabled' => $manualTakeover && $effectiveApproved && $shipment->shipment_status === 'pending'
                && blank($shipment->tracking_number) && ($shipOutReadback->state ?? null) === 'cancelled'
                && (int) ($shipOutReadback->provider_status ?? 0) === 6
                && filled($shipOutAttempt->provider_order_id ?? null)
                && ShipOutRetryDispatchService::enabledFor((int) $order?->id),
            'shipout_production' => strtoupper((string) $shipment->warehouse?->code) === 'US-LA'
                ? ShipOutProductionDispatchState::from($shipOutAttempt, $shipOutBatchItem, $shipOutReadback) : null,
            'source_type' => ($order?->fulfillment_parent_id ? $order->fulfillmentParent?->source_type : $order?->source_type) instanceof \BackedEnum
                ? ($order?->fulfillment_parent_id ? $order->fulfillmentParent?->source_type : $order?->source_type)->value
                : (string) ($order?->fulfillment_parent_id ? $order->fulfillmentParent?->source_type : $order?->source_type),
            'tracking_sync_status' => $trackingState['status'],
            'tracking_sync_reason' => $trackingState['reason'],
            'tracking_sync_verified_at' => $trackingState['verified_at'] ?? null,
            'shipped_at' => $shipment->shipped_at?->toIso8601String(),
            'xlwms' => $xlwms ? [
                'state' => $xlwms->state,
                'oms_order_no' => $xlwms->oms_order_no,
                'oms_status_code' => $xlwms->oms_status_code,
                'oms_status_checked_at' => $xlwms->oms_status_checked_at,
                'oms_tracking_no' => $xlwms->oms_tracking_no,
                'failure_code' => $xlwms->failure_code,
                'oms_status_failure_code' => $xlwms->oms_status_failure_code,
            ] : null,
            'web_draft' => $webDraft ? [
                'state' => $webDraft->state, 'oms_order_no' => $webDraft->oms_order_no,
                'attempt_ref' => $webDraft->attempt_ref, 'failure_code' => $webDraft->failure_code,
            ] : null,

            'items' => $order?->items->map(fn ($item): array => [
                'sku' => WarehouseSkuPresentation::sku($item),
                'sku_display' => WarehouseSkuPresentation::label($item, app(ProductOrderItemMetadata::class)->productForItem($item, $fallbackProducts)),
                'final_sku' => $item->final_sku,
                'source_sku' => $item->source_sku ?: $item->sku,
                'quantity' => (int) $item->quantity,
                'material_full_name' => $item->product?->material_full_name,
            ])->values()->all() ?? [],
        ];
    }
}
