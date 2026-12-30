<?php

namespace App\Modules\Logistics\Experience\Controllers;

use App\Modules\Audit\Application\OrderOperationOutcome;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Logistics\Application\CarrierServiceCatalog;
use App\Modules\Logistics\Application\Domestic\ChinaSmallPacketBarcode69Reader;
use App\Modules\Logistics\Application\Domestic\DomesticCarrierDefaults;
use App\Modules\Logistics\Application\Domestic\DomesticPendingBatchExporter;
use App\Modules\Logistics\Application\Domestic\DomesticProductSalesLinks;
use App\Modules\Logistics\Application\Domestic\DomesticReviewAccess;
use App\Modules\Logistics\Application\Domestic\DomesticReviewDecisionService;
use App\Modules\Logistics\Application\Domestic\DomesticTodayOrdersExporter;
use App\Modules\Logistics\Application\Domestic\DomesticTrackingReturnReader;
use App\Modules\Logistics\Application\Domestic\DomesticTrackingReturnService;
use App\Modules\Logistics\Application\Domestic\SpeedaOutboundExporter;
use App\Modules\Logistics\Application\Domestic\SpeedaPendingDispatch;
use App\Modules\Logistics\Application\Domestic\SpeedaReadbackPoll;
use App\Modules\Logistics\Application\LogisticsExecutionAccess;
use App\Modules\Logistics\Application\LogisticsTrackingListStatus;
use App\Modules\Logistics\Application\LogisticsTrackingPushAccess;
use App\Modules\Logistics\Application\SelectedExportOrderIds;
use App\Modules\Logistics\Application\WarehouseSkuPresentation;
use App\Modules\Logistics\Application\WebsiteSyncException;
use App\Modules\Orders\Application\DomesticReviewAmountResolver;
use App\Modules\Orders\Application\DomesticShippingHold;
use App\Modules\Orders\Application\OrderBusinessDateResolver;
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
use App\Modules\Shell\Application\GlobalGridPilot;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class DomesticLogisticsController
{
    private const REVIEW_MARKER = 'domestic_reviewed';

    private const VIEWS = ['review', 'stockout', 'outsource', 'pending', 'frozen', 'today-4px', 'today-weship', 'exceptions', 'today', 'all'];

    private const ALL_FILTERS = [
        'carrier', 'status', 'warehouse_route', 'review', 'shipment_status', 'service', 'tracking', 'recipient', 'sku', 'destination',
    ];

    public function __construct(
        private readonly SpeedaOutboundExporter $speeda,
        private readonly DomesticPendingBatchExporter $pendingBatch,
        private readonly DomesticTodayOrdersExporter $todayOrders,
        private readonly DomesticTrackingReturnService $tracking,
        private readonly DomesticReviewDecisionService $decisions,
        private readonly DomesticReviewAccess $reviewAccess,
        private readonly OrderProgressQuery $progressQueries,
        private readonly DomesticCarrierDefaults $carrierDefaults,
    ) {}

    /** Procurement-owned entrypoint keeps Zhang's left navigation on 采购 → 外采单. */
    public function externalIndex(Request $request): Response
    {
        $request->query->set('view', 'outsource');

        return $this->index($request);
    }

    public function index(Request $request): Response|RedirectResponse
    {
        // Retired cumulative-provider URLs keep their exact carrier scope as
        // bookmarked links, while only the unified workbench is rendered.
        $legacy = strtolower((string) $request->query('view', ''));
        if (in_array($legacy, ['4px', 'weship'], true)) {
            $parameters = $request->query();
            $parameters['view'] = 'all';
            $parameters['filter_carrier'] = $legacy;

            return redirect('/logistics/china?'.http_build_query($parameters));
        }
        $factory = $this->factory();
        $view = in_array((string) $request->query('view', 'review'), self::VIEWS, true)
            ? (string) $request->query('view', 'review')
            : 'review';

        $canLogisticsView = $request->user()?->can('logistics.view') ?? false;
        abort_unless($canLogisticsView || ($view === 'outsource' && $request->user()?->can('procurement.view')), 403);

        $query = $this->baseQuery((int) $factory->id)->with([
            'procurementOrder.items',
            'address',
            'items.product',
            'shipment.warehouse',
            'operationalMarkers',
            'manualSync',
            'financials',
            'kolCollaboration',
            'fulfillmentParent.financials',
            'fulfillmentParent.shipment.warehouse',
            'fulfillmentParent.kolCollaboration',
            'fulfillmentParent',
            'fulfillmentAllocation',
            'shipment.overseaReview',
            'originalFulfillmentChildren.shipment.warehouse',
            'originalFulfillmentChildren.shipment.overseaReview',
            'originalFulfillmentChildren.operationalMarkers',
        ]);

        $this->applyView($query, $view);
        $approvedGridView = in_array($view, self::VIEWS, true);
        $gridSetting = $request->query('global_grid');
        $gridAvailable = $approvedGridView || GlobalGridPilot::available();
        $gridPilot = $approvedGridView
            ? ($gridSetting === null || $gridSetting === '1')
            : GlobalGridPilot::enabled($request);
        $search = $gridPilot ? trim(mb_substr((string) $request->query('search', ''), 0, 100)) : '';
        if ($search !== '') {
            $term = '%'.addcslashes($search, '%_\\').'%';
            $query->where(function (Builder $query) use ($term): void {
                $query->where('erp_order_id', 'like', $term)
                    ->orWhereHas('address', fn (Builder $address) => $address->where('recipient_name', 'like', $term));
            });
        }
        $gridFilters = [];
        if ($view === 'all') {
            foreach (self::ALL_FILTERS as $key) {
                $gridFilters[$key] = trim(mb_substr((string) $request->query('filter_'.$key, ''), 0, 100));
            }
            $this->applyAllFilters($query, $gridFilters);
        }
        $gridFilters['contact'] = mb_substr(trim((string) $request->query('filter_contact', '')), 0, 80);
        app(OrderContactProjection::class)->applyNameFilter($query, $gridFilters['contact']);
        $requestedSize = (int) $request->query('per_page', 50);
        $pageSize = $gridPilot && in_array($requestedSize, [20, 50, 100], true) ? $requestedSize : 50;
        $rows = $query->orderBy('order_date')->orderBy('id')->paginate($pageSize)->withQueryString();
        app(OrderContactProjection::class)->prime($rows->getCollection());
        $itemMetadata = app(ProductOrderItemMetadata::class);
        $fallbackProducts = $itemMetadata->fallbackProductsForOrders($rows->getCollection());
        $trackingStatuses = app(LogisticsTrackingListStatus::class)->forShipments($rows->getCollection()
            ->map(fn (Order $order): int => (int) $order->shipment?->id)->all());
        $orderFields = app(OrderFieldRegistry::class)->forPage($request, $rows->getCollection(), 'grid.logistics.domestic.'.$view.'.global.v1');
        $speedaStates = $view === 'pending' ? DB::table('warehouse_dispatch_states')
            ->where('provider', 'speeda')->whereIn('shipment_id', $rows->getCollection()->pluck('shipment.id')->filter()->all())
            ->get(['shipment_id', 'status', 'failure_code', 'provider_order_no'])->keyBy('shipment_id') : collect();
        $salesLinks = $canLogisticsView && $view !== 'outsource'
            ? app(DomesticProductSalesLinks::class)->forSkus($rows->getCollection()->flatMap(
                fn (Order $order) => $order->items->map(fn ($item) => WarehouseSkuPresentation::sku($item)))->all())
            : [];
        $rows->through(fn (Order $order, int $index): array => $this->row($order, (($rows->currentPage() - 1) * $rows->perPage()) + $index + 1, $trackingStatuses[(int) $order->shipment?->id] ?? null, $view === 'exceptions', $itemMetadata, $fallbackProducts, $canLogisticsView && $view !== 'outsource', $salesLinks) + ['speeda_dispatch' => $speedaStates->get((int) $order->shipment?->id), 'speeda_readback' => $view === 'pending' && $order->shipment?->carrier === '4PX' && config('speeda_outbound.readback_poll_enabled') && app(LogisticsExecutionAccess::class)->allows($request->user()) ? $this->speedaReadbackStatus((int) $order->id) : null]);

        // Inertia partial row reloads do not need nine independent view counts.
        // Keep every count identical on full loads and when viewCounts is requested.
        $loadViewCounts = function () use ($factory, $canLogisticsView): array {
            $counts = [];
            foreach ($canLogisticsView ? self::VIEWS : ['outsource'] as $key) {
                $countQuery = $this->baseQuery((int) $factory->id);
                $this->applyView($countQuery, $key);
                $counts[$key] = $countQuery->count();
            }

            return $counts;
        };

        $previewProvider = session('domestic_tracking_preview_provider');
        $preview = $previewProvider ? session("domestic_tracking_preview_{$previewProvider}") : null;

        return Inertia::render('Logistics/Domestic/Index', [
            'billingManagerEntry'=>config('billing_manager.enabled')&&$request->user()->can('billing.domestic'),
            'billingManagerEnabled'=>(bool)config('billing_manager.enabled'),
            'orderFields' => $orderFields,
            'orderRegistryPilotEnabled' => OrderFieldRegistry::enabled(),
            'view' => $view,
            'rows' => $rows,
            'globalGridPilotAvailable' => $gridAvailable,
            'globalGridPilotEnabled' => $gridPilot,
            'gridSearch' => $search,
            'gridFilters' => $gridFilters,
            'viewCounts' => $loadViewCounts,
            'canOperate' => app(LogisticsExecutionAccess::class)->allows($request->user()),
            'canLogisticsView' => $canLogisticsView,
            'canProcurementOperate' => (bool) $request->user()?->can('procurement.operate'),
            'canProcurementRelease' => (bool) ($request->user()?->can('orders.edit') && $request->user()?->can('domestic.review')),
            'canReview' => $this->reviewAccess->allows($request->user()),
            'canArchive' => (bool) $request->user()?->can('orders.archive'),
            'canTrackingSync' => app(LogisticsTrackingPushAccess::class)->allows($request->user()),
            'canEditWorkflowStatus' => OrderLogisticsAuthority::allows($request->user()),
            'workflowStatusOptions' => OrderWorkflowGridOptions::customer(),
            'canEditWarehouseRoute' => OrderLogisticsAuthority::allows($request->user()),
            'warehouseRouteOptions' => app(OrderWarehouseRouting::class)->options(),
            'carrierOptions' => fn () => app(CarrierServiceCatalog::class)->options(),
            'trackingImportProvider' => $previewProvider,
            'trackingImportPreview' => $preview ? [
                'token' => $preview['token'],
                'rows' => $preview['rows'],
                'apply_count' => $preview['apply_count'],
                'risk_count' => $preview['risk_count'] ?? 0,
                'noop_count' => $preview['noop_count'],
                'blocked_count' => $preview['blocked_count'],
            ] : null,
            'speedaDispatch' => ['enabled' => app(SpeedaPendingDispatch::class)->enabled(),
                'label_enabled' => (app()->environment('testing') || config('speeda_outbound.readback_label_enabled')) && config('speeda_outbound.label_enabled', false), 'readback_apply_enabled' => (bool) config('speeda_outbound.readback_apply_enabled'), 'readback_poll_enabled' => (bool) config('speeda_outbound.readback_poll_enabled'), 'tracking_confirmation_enabled' => (bool) config('speeda_outbound.tracking_confirmation_enabled'), 'reference_auto_enabled' => (bool) config('speeda_outbound.readback_auto_enabled') && (bool) config('speeda_outbound.readback_poll_enabled') && (bool) config('speeda_outbound.tracking_confirmation_enabled')],
            'providerStatus' => [
                '4px' => ['export_ready' => true, 'return_ready' => true, 'label' => '速达'],
                'weship' => ['export_ready' => true, 'return_ready' => true, 'label' => '纬狮', 'note' => '纬狮独立保留原 24 列模板 · XLSX 下载 · XLS/XLSX 回传'],
            ],
        ]);
    }

    private function speedaReadbackStatus(int $id): ?array
    {
        $row = app(SpeedaReadbackPoll::class)->cached($id);

        return $row ? array_intersect_key($row, array_flip(['status', 'checked_at', 'fulfillment_status'])) : null;
    }

    /** Run the existing authorized per-order review service, without bulk bypass. */
    public function batchReview(Request $request): JsonResponse
    {
        abort_unless($this->reviewAccess->allows($request->user()), 403);
        $data = $request->validate([
            'order_ids' => ['required', 'array', 'min:1', 'max:50'],
            'order_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'action' => ['required', 'in:approve,stockout,reject,restock,return_allocation'],
            'reason' => ['required_if:action,reject', 'nullable', 'string', 'min:3', 'max:500'],
        ]);
        $results = [];
        foreach ($data['order_ids'] as $id) {
            $id = (int) $id;
            try {
                $order = Order::query()->findOrFail($id);
                $this->decisions->decide($order, $data['action'], $data['reason'] ?? null, $request->user());
                $results[] = ['order_id' => $id, 'ok' => true, 'message' => '已处理'];
            } catch (HttpExceptionInterface $exception) {
                $results[] = ['order_id' => $id, 'ok' => false,
                    'message' => $exception->getStatusCode() === 403 ? '无操作权限' : ($exception->getMessage() ?: '状态已变化，无法执行')];
            } catch (ModelNotFoundException) {
                $results[] = ['order_id' => $id, 'ok' => false, 'message' => '订单不存在'];
            }
        }

        app(OrderOperationOutcome::class)->recordBatch($request, $results, 'order.batch_domestic_review');

        return response()->json([
            'results' => $results,
            'success_count' => count(array_filter($results, fn (array $row): bool => $row['ok'])),
            'failed_count' => count(array_filter($results, fn (array $row): bool => ! $row['ok'])),
        ]);
    }

    public function approve(Request $request, Order $order): RedirectResponse
    {
        abort_unless($this->reviewAccess->allows($request->user()), 403);
        $this->decisions->decide($order, 'approve', null, $request->user());

        return back()->with('success', '有货确认通过，订单已进入待发货。');
    }

    public function restock(Request $request, Order $order): RedirectResponse
    {
        abort_unless($this->reviewAccess->allows($request->user()), 403);
        $this->decisions->decide($order, 'restock', null, $request->user());

        $pendingReview = $order->fresh()->workflow_status === 'pending_review';

        return redirect('/logistics/china?view='.($pendingReview ? 'review' : 'pending'))
            ->with('success', $pendingReview ? '已解除缺货，等待国内商务审核。' : '已确认到货，订单已进入待发货。');
    }

    public function returnAllocation(Request $request, Order $order): RedirectResponse
    {
        abort_unless($this->reviewAccess->allows($request->user()), 403);
        $this->decisions->decide($order, 'return_allocation', null, $request->user());

        return redirect('/logistics/china?view=stockout&global_grid=1')
            ->with('success', '缺货订单已退回 Vita 待分仓，可重新选择其他仓库。');
    }

    public function stockout(Request $request, Order $order): RedirectResponse
    {
        abort_unless($this->reviewAccess->allows($request->user()), 403);
        $this->decisions->decide($order, 'stockout', null, $request->user());

        return back()->with('success', '已标记缺货，发货流程已阻断。');
    }

    public function reject(Request $request, Order $order): RedirectResponse
    {
        abort_unless($this->reviewAccess->allows($request->user()), 403);
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            'return_view' => ['sometimes', 'in:review,pending'],
        ]);
        $this->decisions->decide($order, 'reject', $data['reason'], $request->user());

        return redirect('/logistics/china?view='.($data['return_view'] ?? 'review'))
            ->with('success', '已驳回并退回 Vita 待分仓，原因已写入订单详情。');
    }

    public function reopenReview(Request $request, Order $order): RedirectResponse
    {
        abort_unless($this->reviewAccess->allows($request->user()), 403);
        $this->assertDomesticPending($order);
        $order->operationalMarkers()->where('marker', self::REVIEW_MARKER)->delete();

        return back()->with('success', '订单已退回待审核。');
    }

    public function export(string $provider): HttpResponse
    {
        $provider = $this->provider($provider);
        $carrier = $provider === '4px' ? '4px' : 'weship';
        $label = $this->providerLabel($provider);

        $factory = $this->factory();
        $query = $this->baseQuery((int) $factory->id);
        $this->applyView($query, 'pending');
        $orders = $query->with(['address', 'shipment.warehouse', 'items.product', 'externalReferences', 'operationalMarkers', 'procurementOrder'])
            ->whereHas('shipment', fn ($q) => $q->whereRaw('LOWER(carrier) = ?', [$carrier])
                ->whereIn('carrier_selection_source', ['manual', 'automatic']))
            ->orderBy('order_date')
            ->orderBy('id')
            ->get()->filter(fn (Order $order): bool => $order->shipment?->carrier_selection_source === 'manual'
                || $this->carrierDefaults->ready($order));

        try {
            $result = $this->speeda->exportReady($orders, $label);
            $blockedIds = array_column($result['blocked'], 'order_id');
            foreach ($orders as $order) {
                app(OrderOperationOutcome::class)->record(request(), $order,
                    'order.dispatch_export_result', in_array((int) $order->id, $blockedIds, true) ? 'not_completed' : 'generated');
            }

        } catch (\DomainException $e) {
            abort(422, $e->getMessage());
        }

        return response($result['bytes'], 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="007-'.$provider.'-orders-'.now()->format('ymd').'.xlsx"',
            'Cache-Control' => 'no-store, private',
            'X-BYL-Exported-Orders' => (string) $result['exported_count'],
            'X-BYL-Blocked-Orders' => (string) count($result['blocked']),
            'X-BYL-Blocked-Details' => rawurlencode(collect($result['blocked'])->take(5)->map(fn (array $row): string => ($row['erp_order_id'] ?: '#'.$row['order_id']).'：'.implode('、', $row['reasons']))->implode('；')),
        ]);
    }

    /**
     * Read-only XLSX report: exactly the same unpaginated order population as
     * the "今日订单" tab. Each order line item is a separate spreadsheet row.
     */
    public function exportTodayOrders(): HttpResponse
    {
        $factory = $this->factory();
        $query = $this->baseQuery((int) $factory->id)
            ->with(['items', 'address', 'shipment', 'fulfillmentParent', 'externalReferences']);
        $this->applyView($query, 'today');
        $orders = $query->orderBy('order_date')->orderBy('id')->get();

        $bytes = $this->todayOrders->export($orders);

        return response($bytes, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="007-domestic-today-'.now('Asia/Shanghai')->format('Ymd').'.xlsx"',
            'Cache-Control' => 'no-store, private',
            'X-BYL-Exported-Orders' => (string) $orders->count(),
            'X-BYL-Exported-Lines' => (string) $orders->sum(fn (Order $order): int => max(1, $order->items->count())),
        ]);
    }

    public function exportPendingBatch(Request $request): HttpResponse
    {
        $selectedIds = SelectedExportOrderIds::fromRequest($request);
        $factory = $this->factory();
        $query = $this->baseQuery((int) $factory->id);
        $this->applyView($query, 'pending');
        if ($selectedIds !== null) {
            $query->whereIn('orders.id', $selectedIds);
        }
        $orders = $query->with(['address', 'items.product', 'shipment.warehouse', 'externalReferences', 'operationalMarkers', 'procurementOrder'])
            ->orderBy('order_date')
            ->orderBy('id')
            ->get();
        if ($selectedIds !== null) {
            abort_unless($orders->count() === count($selectedIds), 422, '所选订单不属于当前国内待发货列表，请刷新后重选。');
        }

        $partition = $this->pendingBatch->partition($orders);
        $blocked = $partition['blocked'];
        $orders = $partition['ready'];
        abort_if($orders->isEmpty(), 422,
            '存在不可导出的国内待发货订单。'.implode('；', array_slice($blocked, 0, 10)));

        try {
            $bytes = $this->pendingBatch->export($orders, true);
            foreach ($orders as $order) {
                app(OrderOperationOutcome::class)->record($request, $order,
                    'order.dispatch_export_result', 'generated');
            }

        } catch (\DomainException $e) {
            abort(422, $e->getMessage());
        }

        return response($bytes, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="007-domestic-pending-'.now()->format('ymd').'.xlsx"',
            'Cache-Control' => 'no-store, private',
            'X-BYL-Exported-Orders' => (string) $orders->count(),
            'X-BYL-Blocked-Orders' => (string) count($blocked),
            'X-BYL-Blocked-Details' => rawurlencode(implode('；', array_slice($blocked, 0, 5))),
        ]);
    }

    public function exportPendingBatchSkuMerged(Request $request): HttpResponse
    {
        $selectedIds = SelectedExportOrderIds::fromRequest($request);
        $factory = $this->factory();
        $query = $this->progressQueries->domesticReady($this->baseQuery((int) $factory->id));
        if ($selectedIds !== null) {
            $query->whereIn('orders.id', $selectedIds);
        }
        $orders = $query
            ->with(['address', 'items.product', 'shipment', 'externalReferences', 'operationalMarkers'])
            ->orderBy('order_date')
            ->orderBy('id')
            ->get();
        if ($selectedIds !== null) {
            abort_unless($orders->count() === count($selectedIds), 422, '所选订单不属于当前国内待发货列表，请刷新后重选。');
        }

        $partition = $this->pendingBatch->partition($orders);
        $blocked = $partition['blocked'];
        $orders = $partition['ready'];
        abort_if($orders->isEmpty(), 422,
            '存在不可导出的国内待发货订单。'.implode('；', array_slice($blocked, 0, 10)));

        try {
            $bytes = $this->pendingBatch->exportSkuMerged($orders, true);
            foreach ($orders as $order) {
                app(OrderOperationOutcome::class)->record($request, $order,
                    'order.dispatch_export_result', 'generated');
            }

        } catch (\DomainException $e) {
            abort(422, $e->getMessage());
        }

        return response($bytes, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="007-domestic-pending-sku-merged-'.now()->format('ymd').'.xlsx"',
            'Cache-Control' => 'no-store, private',
            'X-BYL-Exported-Orders' => (string) $orders->count(),
            'X-BYL-Blocked-Orders' => (string) count($blocked),
            'X-BYL-Blocked-Details' => rawurlencode(implode('；', array_slice($blocked, 0, 5))),
        ]);
    }

    /** Risk confirmation is an authenticated POST, never a side effect of a read-only download. */
    public function exportStockoutSelected(Request $request): HttpResponse
    {
        $data = $request->validate([
            'order_ids' => ['required', 'array', 'min:1', 'max:200'],
            'order_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'merged' => ['sometimes', 'boolean'],
            'risk_confirmation' => ['sometimes', 'nullable', 'string', 'max:4096'],
        ]);
        $ids = array_map('intval', $data['order_ids']);
        $merged = (bool) ($data['merged'] ?? false);

        return DB::transaction(function () use ($request, $data, $ids, $merged): HttpResponse {
            $query = $this->baseQuery((int) $this->factory()->id)->whereIn('orders.id', $ids);
            $this->applyView($query, 'stockout');
            $orders = $query->orderBy('id')->lockForUpdate()->get();
            abort_unless($orders->count() === count($ids), 422, '所选订单不属于当前国内缺货列表，请刷新后重选。');
            foreach ($orders as $order) {
                $order->setRelation('shipment', $order->shipment()->lockForUpdate()->firstOrFail());
                $order->setRelation('items', $order->items()->orderBy('id')->lockForUpdate()->get());
                $order->setRelation('address', $order->address()->lockForUpdate()->first());
            }
            try {
                $result = $this->pendingBatch->exportConfirmedStockout($orders, $merged, $request->user(), $data['risk_confirmation'] ?? null);
            } catch (\DomainException $error) {
                abort(422, $error->getMessage());
            }

            return response($result['bytes'], 200, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => 'attachment; filename="007-domestic-stockout-'.($merged ? 'merged-' : '').now()->format('ymd').'.xlsx"',
                'Cache-Control' => 'no-store, private',
                'X-BYL-Exported-Orders' => (string) $result['exported_count'],
                'X-BYL-Blocked-Orders' => (string) count($result['blocked']),
                'X-BYL-Blocked-Details' => rawurlencode(implode('；', array_slice($result['blocked'], 0, 5))),
            ]);
        });
    }

    public function previewUnifiedTrackingReturn(Request $request): RedirectResponse|JsonResponse
    {
        $data = $request->validate(['file' => ['required', 'file', 'max:10240']]);
        try {
            $provider = app(DomesticTrackingReturnReader::class)->detectProvider($data['file']);
        } catch (InvalidArgumentException $e) {
            abort(422, $e->getMessage());
        }

        return $this->previewTrackingReturn($request, $provider);
    }

    public function previewPendingBatch(Request $request): RedirectResponse|JsonResponse
    {
        return $this->previewTrackingReturn($request, 'generic');
    }

    public function applyPendingBatch(Request $request): RedirectResponse|JsonResponse
    {
        return $this->applyTrackingReturn($request, 'generic');
    }

    public function previewTrackingReturn(Request $request, string $provider): RedirectResponse|JsonResponse
    {
        $provider = $this->provider($provider);
        $data = $request->validate(['file' => ['required', 'file', 'max:10240']]);
        $preview = $this->tracking->preview($provider, $data['file']);

        session()->put("domestic_tracking_preview_{$provider}", $preview);
        session()->put('domestic_tracking_preview_provider', $provider);

        $message = "已生成{$this->providerLabel($provider)}回传预览；确认前未写业务数据。";
        if ($request->expectsJson()) {
            return response()->json(['message' => $message, 'provider' => $provider,
                'apply_count' => $preview['apply_count'], 'noop_count' => $preview['noop_count'],
                'blocked_count' => $preview['blocked_count']]);
        }

        return redirect('/logistics/china?view=pending')->with('success', $message);
    }

    public function applyTrackingReturn(Request $request, string $provider): RedirectResponse|JsonResponse
    {
        $provider = $this->provider($provider);
        $data = $request->validate(['token' => ['required', 'string', 'size:64'], 'risk_confirmation' => ['sometimes', 'nullable', 'string', 'max:4096']]);
        $key = "domestic_tracking_preview_{$provider}";
        $stored = session($key);
        abort_unless(is_array($stored), 409, '没有可应用的国内物流回传预览。');

        $result = $this->tracking->apply($provider, $stored, $data['token'], $request->user(), $data['risk_confirmation'] ?? null);
        app(OrderOperationOutcome::class)->recordTrackingImport($request, $result['rows']);

        session()->forget([$key, 'domestic_tracking_preview_provider']);

        $message = sprintf(
            '%s回传完成：成功 %d，重复 %d，阻断 %d，执行失败 %d。阻断/失败订单不会影响其他正常订单。',
            $this->providerLabel($provider),
            $result['applied_count'],
            $result['noop_count'],
            $result['blocked_count'],
            $result['failed_count'],
        );

        if ($request->expectsJson()) {
            return response()->json(['message' => $message,
                'applied_count' => $result['applied_count'],
                'noop_count' => $result['noop_count'],
                'blocked_count' => $result['blocked_count'],
                'failed_count' => $result['failed_count'],
                'sync_pending_count' => collect($result['rows'])->where('sync', 'pending')->count(),
                'sync_handoff_failed_count' => collect($result['rows'])->where('sync', 'handoff_failed')->count(),
            ]);
        }

        return redirect('/logistics/china?view=pending')->with('success', $message);
    }

    private function baseQuery(int $factoryId): Builder
    {
        return Order::query()->eligibleForOperations()
            ->where('order_status', '!=', 'cancelled')
            ->whereDoesntHave('activeFulfillmentChildren')
            ->whereDoesntHave('externalReferences', fn ($q) => $q->where('provider', 'historical_logistics'))
            ->where(function (Builder $routes) use ($factoryId): void {
                $routes->whereIn('routing_warehouse_code', ['FACTORY', 'OUTSOURCE'])
                    ->orWhere(fn (Builder $fallback) => $fallback->whereNull('routing_warehouse_code')
                        ->whereHas('shipment', fn ($s) => $s->where('warehouse_id', $factoryId)));
            });
    }

    private function applyView(Builder $query, string $view): void
    {
        // Purchasing is NOT stock on hand. No other domestic queue may use
        // a pre-release procurement fulfillment even if a marker is stale.
        if ($view !== 'outsource') {
            $query->where(fn (Builder $q) => $q->whereNull('routing_warehouse_code')
                ->orWhere('routing_warehouse_code', '!=', 'OUTSOURCE'))
                ->whereDoesntHave('procurementOrder', fn ($q) => $q->where('origin', 'external')->whereNull('released_at'));
        }
        if (! in_array($view, ['frozen', 'all'], true)) {
            $query->where(fn (Builder $q) => $q->whereNull('workflow_status')
                ->orWhereNotIn('workflow_status', DomesticShippingHold::STORED_CODES));
        }
        match ($view) {
            'frozen' => $query->whereIn('workflow_status', DomesticShippingHold::STORED_CODES)
                ->where('order_status', 'pending_shipment')
                ->whereHas('shipment', fn ($s) => $s->where('shipment_status', 'pending')->whereNull('shipped_at')),
            'outsource' => $query->where('order_status', 'pending_shipment')
                ->where(function (Builder $q): void {
                    $q->where('routing_warehouse_code', 'OUTSOURCE')
                        ->orWhere(function (Builder $legacy): void {
                            $legacy->whereNull('routing_warehouse_code')
                                ->whereHas('shipment', fn ($s) => $s->where('shipment_status', 'pending'))
                                ->whereHas('procurementOrder', fn ($p) => $p->where('origin', 'external')
                                    ->whereNotIn('status', ['cancelled', 'completed']));
                        });
                }),
            'review' => $this->progressQueries->domesticReview($query),
            'stockout' => $this->progressQueries->domesticStockout($query),
            'pending' => $this->progressQueries->domesticReady($query),
            'today-4px' => $this->progressQueries->domesticTodayProvider($query, '4px'),
            'today-weship' => $this->progressQueries->domesticTodayProvider($query, 'weship'),
            'exceptions' => $query->where(function (Builder $issues): void {
                $issues->whereHas('shipment', fn ($q) => $q->where('shipment_status', 'exception'))
                    ->orWhere(fn (Builder $manual) => $this->progressQueries->applyPhase($manual, 'exception'))
                    ->orWhere(fn (Builder $conflicts) => $this->progressQueries->applyPhase($conflicts, 'progress_conflict'))
                    ->orWhereHas('shipment', fn ($s) => WebsiteSyncException::forShipment($s));
            }),
            'today' => $this->progressQueries->domesticToday($query),
            // All domestic carriers and historical fulfillment states share
            // one paginated list; provider choice is a separate filter.
            'all' => null,
            default => null,
        };
    }

    /** Explicit allowlisted server filters. No client-only filtering of a 50-row page. */
    private function applyAllFilters(Builder $query, array $filters): void
    {
        if ($filters['carrier'] !== '') {
            $query->whereHas('shipment', fn ($shipment) => $shipment->whereRaw('LOWER(carrier) = ?', [mb_strtolower($filters['carrier'])]));
        }
        if ($filters['status'] !== '') {
            $allowed = ['pending_review', 'sending', 'out_of_stock', 'sent', 'shipping', 'completed', 'progress_conflict', 'partially_shipped', ...DomesticShippingHold::CODES];
            in_array($filters['status'], $allowed, true)
                ? $this->progressQueries->applyPhase($query, $filters['status'])
                : $query->whereRaw('1=0');
        }
        if ($filters['warehouse_route'] !== '') {
            $code = strtoupper($filters['warehouse_route']);
            $allowed = collect(app(OrderWarehouseRouting::class)->options())->pluck('code')->all();
            if (! in_array($code, $allowed, true)) {
                $query->whereRaw('1=0');
            } elseif ($code === OrderWarehouseRouting::UNASSIGNED) {
                $query->whereNull('routing_warehouse_code')->whereDoesntHave('shipment.warehouse');
            } else {
                $query->where(fn (Builder $route) => $route->where('routing_warehouse_code', $code)
                    ->orWhere(fn (Builder $fallback) => $fallback->whereNull('routing_warehouse_code')
                        ->whereHas('shipment.warehouse', fn ($warehouse) => $warehouse->where('code', $code))));
            }
        }
        if ($filters['review'] !== '') {
            match ($filters['review']) {
                'approved' => $query->whereHas('operationalMarkers', fn ($m) => $m->where('marker', self::REVIEW_MARKER))
                    ->where(fn (Builder $q) => $q->whereNull('workflow_status')->orWhere('workflow_status', '!=', 'out_of_stock'))
                    ->whereDoesntHave('operationalMarkers', fn ($m) => $m->where('marker', 'domestic_stockout')),
                'stockout' => $query->where(fn (Builder $q) => $q->where('workflow_status', 'out_of_stock')
                    ->orWhereHas('operationalMarkers', fn ($m) => $m->where('marker', 'domestic_stockout'))),
                'pending' => $query->whereDoesntHave('operationalMarkers', fn ($m) => $m->whereIn('marker', [self::REVIEW_MARKER, 'domestic_stockout']))
                    ->where(fn (Builder $q) => $q->whereNull('workflow_status')->orWhere('workflow_status', '!=', 'out_of_stock')),
                'conflict' => $this->progressQueries->applyPhase($query, 'progress_conflict'),
                default => $query->whereRaw('1=0'),
            };
        }
        if ($filters['shipment_status'] !== '') {
            in_array($filters['shipment_status'], ['pending', 'shipped', 'completed', 'exception'], true)
                ? $query->whereHas('shipment', fn ($s) => $s->where('shipment_status', $filters['shipment_status']))
                : $query->whereRaw('1=0');
        }
        foreach (['service', 'tracking', 'recipient', 'sku', 'destination'] as $field) {
            if ($filters[$field] === '') {
                continue;
            }
            $pattern = '%'.addcslashes($filters[$field], '%_\\').'%';
            match ($field) {
                'service' => $query->whereHas('shipment', fn ($s) => $s->where('service', 'like', $pattern)),
                'tracking' => $query->whereHas('shipment', fn ($s) => $s->where('tracking_number', 'like', $pattern)),
                'recipient' => $query->whereHas('address', fn ($a) => $a->where('recipient_name', 'like', $pattern)),
                'sku' => $query->whereHas('items', fn ($i) => $i->where('sku', 'like', $pattern)
                    ->orWhere('source_sku', 'like', $pattern)->orWhere('final_sku', 'like', $pattern)),
                'destination' => $query->whereHas('address', fn ($a) => $a->where('country', 'like', $pattern)
                    ->orWhere('province_state', 'like', $pattern)->orWhere('city', 'like', $pattern)),
                default => null,
            };
        }
    }

    private function row(Order $order, int $line, ?array $tracking, bool $includeException, ProductOrderItemMetadata $metadata, array $fallbackProducts, bool $includeRecipientCustomsId, array $salesLinks): array
    {
        $shipment = $order->shipment;
        $trackingState = app(LogisticsTrackingListStatus::class)->currentStatus($tracking, $order->manualSync?->website_sync_status);
        $stockout = $order->workflow_status === 'out_of_stock' || $order->operationalMarkers->contains('marker', 'domestic_stockout');
        $approved = ! $stockout && $order->operationalMarkers->contains('marker', self::REVIEW_MARKER);
        $projection = $this->workflowProjection($order);
        $conflict = $projection['code'] === 'progress_conflict';
        $businessDate = app(OrderBusinessDateResolver::class)->domesticReview($order);
        $amount = app(DomesticReviewAmountResolver::class)->resolve($order);
        $barcodeReader = app(ChinaSmallPacketBarcode69Reader::class);
        $items = $order->items->map(function ($item) use ($metadata, $fallbackProducts, $barcodeReader, $shipment, $includeRecipientCustomsId, $salesLinks): array {
            $product = $metadata->productForItem($item, $fallbackProducts);

            return [
                'sku' => WarehouseSkuPresentation::sku($item),
                'sales_url' => $salesLinks[WarehouseSkuPresentation::sku($item)] ?? null,
                'sku_display' => WarehouseSkuPresentation::label($item, $product),
                'final_sku' => $item->final_sku,
                'source_sku' => $item->source_sku ?: $item->sku,
                'quantity' => (int) $item->quantity,
                'has_liquid' => (bool) ($product?->has_liquid ?? false),
                'material_full_name' => $product?->material_full_name,
                'barcode_69' => $includeRecipientCustomsId
                    ? $barcodeReader->forListItem($item, $product, $shipment?->warehouse_id)
                    : null,
            ];
        })->values();
        $liquidSkus = $items->filter(fn (array $item): bool => $item['has_liquid'])
            ->pluck('sku')->filter()->unique()->values()->all();

        $exception = $includeException
            ? (in_array($trackingState['status'], ['failed', 'conflict', 'retry_wait'], true) ? ['exception_type' => '官网同步异常', 'exception_reason' => $trackingState['reason'] ?? '官网同步失败，请重新核对'] : $this->exceptionSummary($order, $conflict, $stockout))
            : [];

        return [
            ...$exception,
            'line' => $line,
            'paid_date' => $businessDate['date'],
            'paid_date_source' => $businessDate['source'],
            'amount' => $amount['amount'],
            'amount_currency' => $amount['currency'],
            'amount_source' => $amount['source'],
            'order_id' => (int) $order->id,
            'has_liquid' => count($liquidSkus) > 0,
            'liquid_skus' => $liquidSkus,
            'source_type' => ($order->fulfillment_parent_id ? $order->fulfillmentParent?->source_type : $order->source_type) instanceof \BackedEnum
                ? ($order->fulfillment_parent_id ? $order->fulfillmentParent?->source_type : $order->source_type)->value
                : (string) ($order->fulfillment_parent_id ? $order->fulfillmentParent?->source_type : $order->source_type),
            'tracking_sync_status' => $trackingState['status'],
            'tracking_sync_reason' => $trackingState['reason'],
            'tracking_sync_verified_at' => $trackingState['verified_at'] ?? null,
            'erp_order_id' => $order->erp_order_id,
            ...app(OrderContactProjection::class)->for($order),
            'workflow_status_projection' => $projection,
            'routing_warehouse' => app(OrderWarehouseRouting::class)->project($order),
            'workflow_revision' => (int) $order->workflow_revision,
            'order_kind' => $order->order_kind?->value,
            'can_edit_workflow_status' => app(OrderWorkflowStatusPolicy::class)->for($order, auth()->user())['can_edit'],
            'workflow_status_options' => app(OrderWorkflowStatusPolicy::class)->for($order, auth()->user())['options'],
            // Generic details route redirects by order kind (customer, KOL, derived).
            'order_url' => '/orders/'.$order->id,
            'recipient_name' => $order->address?->recipient_name,
            'phone' => $order->address?->phone,
            ...($includeRecipientCustomsId ? ['recipient_customs_id' => $order->address?->recipient_customs_id] : []),
            'country' => $order->address?->country,
            'state' => $order->address?->province_state,
            'city' => $order->address?->city,
            'postal_code' => $order->address?->postal_code,
            'carrier' => $shipment?->carrier,
            'service' => $shipment?->service,
            'carrier_selection_source' => $shipment?->carrier_selection_source,
            'carrier_ready' => $this->carrierDefaults->ready($order),
            'tracking_number' => $shipment?->tracking_number,
            'shipment_status' => $shipment?->shipment_status,
            'shipped_at' => $shipment?->shipped_at?->toIso8601String(),
            'review_status' => $conflict ? 'conflict' : ($stockout ? 'stockout' : ($approved ? 'approved' : 'pending')),
            'procurement' => $order->procurementOrder ? [
                'id' => (int) $order->procurementOrder->id,
                'number' => $order->procurementOrder->procurement_number,
                'status' => $order->procurementOrder->status,
                'carrier' => $order->procurementOrder->carrier,
                'tracking_number' => $order->procurementOrder->tracking_number,
                'received_at' => $order->procurementOrder->received_at?->toIso8601String(),
                'released_at' => $order->procurementOrder->released_at?->toIso8601String(),
                'items' => $order->procurementOrder->items->map(fn ($line): array => [
                    'id' => (int) $line->id,
                    'sku' => $line->sku,
                    'quantity' => (int) $line->source_quantity,
                    'purchase_quantity' => (int) $line->purchase_quantity,
                    'purchase_url' => $line->purchase_url,
                    'purchase_size' => $line->purchase_size,
                    'received_sku' => $line->received_sku,
                    'received_quantity' => (int) $line->received_quantity,
                ])->values()->all(),
            ] : null,
            'export_blockers' => DomesticShippingHold::isHeld($order->workflow_status)
                ? ['冻结发货订单禁止导出']
                : ($shipment?->shipment_status !== 'pending'
                ? ['该单已离开待发货队列，禁止重复导出']
                : ($stockout ? ['缺货，禁止导出'] : (! $this->carrierDefaults->ready($order)
                        ? ['请检查物流商和服务类型']
                        : (in_array(strtolower((string) $shipment?->carrier), ['4px', 'weship'], true)
                        ? $this->speeda->blockers($order, strtolower((string) $shipment?->carrier) === '4px' ? '速达' : '纬狮')
                        : ['未选定速达或纬狮物流商'])))),
            'items' => $items->all(),
        ];
    }

    /**
     * Read-only reason based exclusively on existing shipment/order facts.
     * Do not create new exception codes or imply a resolution was performed.
     *
     * @return array{exception_type: string, exception_reason: string}
     */
    private function exceptionSummary(Order $order, bool $conflict, bool $stockout): array
    {
        $shipment = $order->shipment;
        if ($shipment?->shipment_status === 'exception') {
            $note = trim((string) ($shipment->logistics_note ?? ''));

            return [
                'exception_type' => '发货异常',
                'exception_reason' => $note !== '' ? mb_substr($note, 0, 200) : '发货被标记异常，请查看原物流记录',
            ];
        }

        $reason = match (true) {
            $stockout && in_array($shipment?->shipment_status, ['shipped', 'completed'], true) => '订单标记缺货，但物流已发货',
            $shipment?->shipment_status === 'shipped' && $shipment->shipped_at === null => '物流已发货，但缺少发货时间',
            $order->order_status?->value === 'shipped' && $shipment?->shipment_status === 'pending' => '订单已标记发货，但物流仍为待发货',
            default => '履约状态不一致，请打开订单详情核对',
        };

        return [
            'exception_type' => $conflict ? '进度冲突' : '发货异常',
            'exception_reason' => $reason,
        ];
    }

    private function workflowProjection(Order $order): array
    {
        return app(OrderWorkflowStatusProjection::class)->for($order);
    }

    private function assertDomesticPending(Order $order): void
    {
        $factory = $this->factory();
        $order->loadMissing(['shipment', 'externalReferences']);
        abort_if($order->externalReferences->contains('provider', 'historical_logistics'), 422, '历史物流证据订单不能进入当前国内发货。');
        abort_unless($order->shipment && (int) $order->shipment->warehouse_id === (int) $factory->id, 422, '订单不属于中国工厂。');
        abort_unless($order->shipment->shipment_status === 'pending', 422, '只有待发货订单可以审核。');
    }

    private function factory(): Warehouse
    {
        return Warehouse::query()->whereRaw('UPPER(code) = ?', ['FACTORY'])->where('is_active', true)->firstOrFail();
    }

    private function provider(string $provider): string
    {
        $provider = strtolower(trim($provider));
        abort_unless(in_array($provider, ['4px', 'weship', 'generic'], true), 404);

        return $provider;
    }

    private function providerLabel(string $provider): string
    {
        return match ($provider) {
            '4px' => '速达', 'weship' => '纬狮', default => '待发货批量'
        };
    }
}
