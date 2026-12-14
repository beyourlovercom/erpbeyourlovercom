<?php

namespace App\Modules\Products\Experience\Controllers;

use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Audit\Application\ProductActivityProjection;
use App\Modules\Identity\Application\AuthorizationKeys;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Inventory\Application\Contracts\InventoryAvailabilityReader;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Kol\Application\ProductKolProjection;
use App\Modules\Logistics\Application\ProductShipmentProjection;
use App\Modules\Orders\Application\ProductOrderProjection;
use App\Modules\Products\Application\Contracts\ProductExternalReferenceRepository;
use App\Modules\Products\Application\Contracts\SkuAliasRepository;
use App\Modules\Products\Application\ProductAttentionFilters;
use App\Modules\Products\Application\ProductPackagingPresentation;
use App\Modules\Products\Application\ProductService;
use App\Modules\Products\Application\ProductWeightEvidenceService;
use App\Modules\Products\Application\WooCommerceProductInboundService;
use App\Modules\Products\Infrastructure\Models\Product;
use App\Modules\Products\Infrastructure\Models\ProductExternalReference;
use App\Modules\Products\Infrastructure\Models\ProductMedia;
use App\Modules\Products\Infrastructure\Models\ProductPackagingProfile;
use App\Modules\Products\Infrastructure\Models\ProductParameterAccessory;
use App\Modules\Products\Infrastructure\Models\ProductParameterSubmission;
use App\Modules\Products\Infrastructure\Models\ProductParameterTask;
use App\Modules\Products\Infrastructure\Models\ProductProviderSnapshot;
use App\Modules\Products\Infrastructure\Models\ProductWarehouseSku;
use App\Modules\Shell\Application\GlobalGridPilot;
use App\Modules\Sync\Infrastructure\Models\SyncRunItem;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ProductController
{
    public function __construct(
        private readonly ProductService $products,
        private readonly ProductWeightEvidenceService $weightEvidence,
        private readonly ProductExternalReferenceRepository $externalRefs,
        private readonly SkuAliasRepository $skuAliases,
        private readonly InventoryAvailabilityReader $inventory,
        private readonly ProductOrderProjection $orderProjection,
        private readonly ProductShipmentProjection $shipmentProjection,
        private readonly ProductKolProjection $kolProjection,
        private readonly ProductActivityProjection $activityProjection,
        private readonly WooCommerceProductInboundService $wooInbound,
        private readonly ProductPackagingPresentation $packagingPresentation,
        private readonly AuditRecorder $audit,
    ) {}

    public function dashboard(): Response
    {
        // Read-only Product OS home: no warehouse extrapolation, product writes
        // or Woo requests. Snapshots are explicitly labelled as snapshots.
        $connection = (string) config('services.woocommerce.connection_key', 'beyourlover.com');
        $attentionCounts = ProductAttentionFilters::counts($connection);

        $recent = Product::query()->businessCatalog()
            ->orderByDesc('updated_at')->orderByDesc('id')->limit(8)
            ->get(['id', 'sku', 'name', 'updated_at'])
            ->map(fn (Product $p): array => [
                'id' => (int) $p->id,
                'sku' => $p->sku,
                'name' => $p->name,
                'updated_at' => $p->updated_at?->toDateTimeString(),
            ])->all();

        return Inertia::render('Products/Dashboard', [
            'totalProducts' => $this->products->totalCount(),
            'metrics' => [
                'erpActive' => Product::query()->businessCatalog()->where('is_active', true)->count(),
                'wooPublishedSnapshot' => Product::query()->businessCatalog()->whereHas('providerSnapshots',
                    fn ($q) => $q->where('provider', 'woocommerce')
                        ->where('connection_key', $connection)
                        ->where('provider_status', 'publish'))->count(),
                'needsData' => $attentionCounts['needs_data'],
                'pendingReview' => $attentionCounts['pending_review'],
            ],
            'attentionCounts' => $attentionCounts,
            'recentProducts' => $recent,
            'canOperate' => Auth::user()?->can(AuthorizationKeys::ProductsOperate->value) ?? false,
        ]);
    }

    /**
     * Read-only Product OS grid. The canonical Products table remains the owner:
     * Woo snapshots/media, packaging standards and inventory are projections only.
     */
    public function index(Request $request): Response
    {
        $filters = $request->only(['search', 'sort', 'direction', 'attention']);
        $view = in_array($request->query('view'), ['standard', 'measurements', 'accessories'], true)
            ? $request->query('view') : 'standard';
        $parameterStatus = (string) $request->query('parameter_status', '');
        if ($view !== 'standard') {
            $filters += ['view' => $view, 'parameter_status' => $parameterStatus];
        }
        $perPage = $this->productListPageSize($request);
        $products = $this->products->list($filters, $perPage);
        $this->loadGridRelations($products->getCollection());
        $searchTerm = trim((string) ($filters['search'] ?? ''));
        if ($searchTerm !== '') {
            $products->getCollection()->load('skuAliases');
        }
        $stock = $this->inventory->forProductIds($products->getCollection()->pluck('id')->all());
        $parameterRows = [];
        if ($view !== 'standard') {
            $ids = $products->getCollection()->pluck('id')->all();
            $tasks = ProductParameterTask::query()->whereIn('product_id', $ids)->get()->keyBy('product_id');
            $submissions = ProductParameterSubmission::query()->whereIn('product_id', $ids)
                ->whereIn('status', ['submitted', 'approved'])->orderByDesc('id')->get()->groupBy('product_id');
            $parts = ProductParameterAccessory::query()->whereIn('product_id', $ids)
                ->get()->groupBy('product_id');
            $shared = app(\App\Modules\Products\Application\SharedProductParameters::class)->forProductIds($ids);
            foreach ($ids as $id) {
                $history = $submissions->get($id, collect());
                $approved = $history->where('status', 'approved');
                $measures = [];
                foreach ($approved as $record) {
                    foreach ($record->measurements ?? [] as $key => $value) {
                        if (! array_key_exists($key, $measures) && $value !== null && $value !== '') {
                            $measures[$key] = $value;
                        }
                    }
                }
                $measures = $shared[$id]['values'] ?? $measures;
                $assigned = $tasks->get($id);
                $state = $history->isNotEmpty() ? '已填'
                    : ($assigned?->enabled ? ($assigned->is_required ? '必填' : '待填') : '其他');
                $accessories = $parts->get($id, collect());
                $parameterRows[$id] = [
                    'parameter_status' => $state,
                    'parameter_task_enabled' => (bool) ($assigned?->enabled ?? false),
                    'parameter_assigned_user_id' => $assigned?->assigned_user_id,
                    'parameter_is_required' => (bool) ($assigned?->is_required ?? false),
                    'parameter_review_status' => $history->first()?->status === 'submitted' ? '待审核'
                        : ($history->first()?->status === 'approved' ? '已采纳' : null),
                    'material' => $measures['material'] ?? null,
                    'net_weight_kg' => $measures['net_weight_kg'] ?? null,
                    'color_box_gross_kg' => $measures['color_box_gross_kg'] ?? null,
                    'courier_gross_kg' => $measures['courier_gross_kg'] ?? null,
                    'package_dimensions' => $this->measurementDimension($measures, 'package'),
                    'package_volume_l' => $this->measurementVolume($measures, 'package'),
                    'carton_dimensions' => $this->measurementDimension($measures, 'carton'),
                    'carton_gross_weight_kg' => $measures['carton_gross_weight_kg'] ?? null,
                    'accessories_count' => $accessories->count(),
                    'accessories_summary' => $accessories->map(fn ($a) => $a->name.' × '.$a->quantity.' '.$a->unit)->join('、'),
                ];
            }
        }

        return Inertia::render('Products/Index', [
            'products' => $products->through(fn (Product $p): array => [
                ...$this->gridRow($p, $stock[(int) $p->id] ?? []),
                'matched_alias' => $searchTerm !== ''
                    ? $p->skuAliases->first(fn ($alias) => mb_stripos((string) $alias->alias_sku, $searchTerm, 0, 'UTF-8') !== false)?->alias_sku
                    : null,
                ...($parameterRows[(int) $p->id] ?? []),
            ])->toArray(),
            'filters' => [...$request->only(['search', 'per_page', 'sort', 'direction', 'attention']),
                'view' => $view, 'parameter_status' => $parameterStatus],
            'parameterCounts' => $view === 'measurements' ? $this->parameterCoverageCounts() : [],
            'parameterFactoryUsers' => $view === 'measurements' &&
                (Auth::user()?->can(AuthorizationKeys::ProductsOperate->value) ?? false)
                ? User::query()->where('is_active', true)->orderBy('name')
                    ->get(['id', 'name', 'is_active', 'permission_mode'])
                    ->filter(fn ($u) => $u->hasPermission('products.parameters.submit'))
                    ->map(fn ($u) => ['id' => (int) $u->id, 'name' => $u->name])->values()->all()
                : [],
            'canOperate' => Auth::user()?->can(AuthorizationKeys::ProductsOperate->value) ?? false,
            'globalGridPilotAvailable' => GlobalGridPilot::available(),
            'globalGridPilotEnabled' => $view === 'standard' && GlobalGridPilot::enabled($request),
        ]);
    }

    /**
     * Export every row matching the current search, not merely the current page.
     * All cell values are explicit strings so untrusted product names cannot
     * become spreadsheet formulas when an XLSX file is opened.
     */
    public function export(Request $request): StreamedResponse
    {
        $filters = $request->only(['search', 'sort', 'direction', 'attention']);
        $products = $this->products->list($filters, max(1, $this->products->totalCount()));
        $this->loadGridRelations($products->getCollection());
        $stock = $this->inventory->forProductIds($products->getCollection()->pluck('id')->all());
        $fields = self::gridExportColumns();
        $requested = array_filter(explode(',', (string) $request->query('columns', '')));
        $columns = [];
        foreach ($requested as $key) {
            if (isset($fields[$key]) && ! isset($columns[$key])) {
                $columns[$key] = $fields[$key];
            }
        }
        if (! $columns) {
            $columns = $fields;
        }

        $rows = $products->getCollection()->map(fn (Product $p): array => $this->gridRow($p, $stock[(int) $p->id] ?? []))->all();

        return response()->streamDownload(static function () use ($rows, $columns): void {
            $spreadsheet = new Spreadsheet;
            $sheet = $spreadsheet->getActiveSheet();
            $sheet->setTitle('产品列表');
            $col = 1;
            foreach ($columns as $label) {
                $sheet->setCellValueExplicit(Coordinate::stringFromColumnIndex($col++).'1', $label, DataType::TYPE_STRING);
            }
            foreach ($rows as $offset => $row) {
                $col = 1;
                foreach ($columns as $key => $label) {
                    $value = $row[$key] ?? null;
                    if ($key === 'has_liquid') {
                        $value = $value ? '带液体' : '不带液体';
                    }
                    $sheet->setCellValueExplicit(
                        Coordinate::stringFromColumnIndex($col++).($offset + 2),
                        $value === null || $value === '' ? '—' : (string) $value,
                        DataType::TYPE_STRING
                    );
                }
            }
            $last = Coordinate::stringFromColumnIndex(count($columns));
            $sheet->getStyle('A1:'.$last.'1')->getFont()->setBold(true);
            $sheet->freezePane('C2');
            $sheet->setAutoFilter('A1:'.$last.(count($rows) + 1));
            foreach (range(1, count($columns)) as $index) {
                $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($index))->setWidth(24);
            }
            (new Xlsx($spreadsheet))->save('php://output');
            $spreadsheet->disconnectWorksheets();
        }, 'BYL-products-'.now()->format('Ymd-His').'.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function productListPageSize(Request $request): int
    {
        $requested = (string) $request->query('per_page', '50');
        if ($requested === 'all') {
            return max(1, $this->products->totalCount());
        }

        return in_array($requested, ['20', '50', '100'], true) ? (int) $requested : 50;
    }

    private function loadGridRelations(Collection $products): void
    {
        $connection = (string) config('services.woocommerce.connection_key', 'beyourlover.com');
        $products->load([
            'packagingProfile',
            'providerSnapshots' => fn ($query) => $query->where('provider', 'woocommerce')->where('connection_key', $connection),
            'media' => fn ($query) => $query->where(function ($q) use ($connection): void {
                $q->where(['provider' => 'erp_manual', 'connection_key' => 'local'])
                    ->orWhere(fn ($woo) => $woo->where(['provider' => 'woocommerce', 'connection_key' => $connection]));
            })->orderByDesc('is_primary')->orderBy('position'),
        ]);
    }

    /** @param array<int,array<string,mixed>> $warehouses */
    private function gridRow(Product $p, array $warehouses): array
    {
        $snapshot = $p->providerSnapshots->first();
        $media = $p->media->firstWhere('provider', 'erp_manual') ?? $p->media->first();
        // Partial or unverified warehouses must never be mistaken for zero stock.
        $stockKnown = $warehouses !== [] && collect($warehouses)->every(
            fn (array $row): bool => $row['quantity_available'] !== null
        );
        $dimensions = $p->length_cm !== null && $p->width_cm !== null && $p->height_cm !== null
            ? $p->length_cm.'×'.$p->width_cm.'×'.$p->height_cm
            : null;

        return [
            'id' => (int) $p->id,
            'sku' => $p->sku,
            'name' => $p->name,
            'has_liquid' => (bool) $p->has_liquid,
            'material_full_name' => $p->material_full_name,
            'source_type' => $p->source_type,
            'source' => $p->source_type === 'manual' ? '手动' : 'Woo',
            'is_active' => (bool) $p->is_active,
            'status' => $p->is_active ? '启用' : '停用',
            'gtin' => $p->gtin,
            'barcode_69' => $p->barcode_69,
            'label_description' => $p->label_description,
            'image_url' => $this->gridImageUrl($media),
            'woo_url' => $snapshot?->permalink,
            'units_per_carton' => $p->packagingProfile?->units_per_carton,
            // These are PRODUCT dimensions, not packaged dimensions.
            'dimensions_cm' => $dimensions,
            'weight_kg' => $p->weight_kg,
            'shipping_weight_kg' => $p->shipping_weight_kg,
            'unit' => $p->unit,
            'standard_production_cost' => $p->standard_production_cost,
            'standard_packaging_cost' => $p->standard_packaging_cost,
            'cost_currency' => $p->cost_currency,
            'sale_price' => $p->sale_price,
            'regular_price' => $p->regular_price,
            'available_stock' => $stockKnown ? array_sum(array_column($warehouses, 'quantity_available')) : null,
            // Tencent sheet-only fields lack canonical mappings in Product OS.
            'cnf' => null,
            'material_name' => $p->material_full_name,
            'packaging_dimensions' => null,
            'brand' => $p->brand,
        ];
    }

    /** Use canonical local media only when present; otherwise show the recorded Woo image. */
    private function gridImageUrl(?ProductMedia $media): ?string
    {
        if ($media === null) {
            return null;
        }
        if ($media->storage_path && Storage::disk('local')->exists($media->storage_path)) {
            return route('products.media.show', $media->id);
        }
        // Normalize the original URL BEFORE parse_url(): PHP replaces non-ASCII
        // bytes inside decoded paths, losing historic Chinese image filenames.
        $source = preg_replace_callback(
            '/[^\\x21-\\x7E]/u',
            static fn (array $match): string => rawurlencode($match[0]),
            trim((string) $media->source_url)
        );
        if ($source === null || ! filter_var($source, FILTER_VALIDATE_URL)) {
            return null;
        }
        $parts = parse_url($source);
        if (! is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
            return null;
        }
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            return null;
        }
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($host !== 'beyourlover.com' && ! str_ends_with($host, '.beyourlover.com')) {
            return null;
        }

        return $source;
    }

    /** @return array<string,string> */
    private function measurementDimension(array $m, string $prefix): ?string
    {
        $keys = [$prefix.'_length_cm', $prefix.'_width_cm', $prefix.'_height_cm'];
        if (! collect($keys)->every(fn ($key) => is_numeric($m[$key] ?? null)
            && (float) $m[$key] > 0)) {
            return null;
        }

        return implode(' × ', array_map(fn ($key) => (string) $m[$key], $keys)).' cm';
    }

    private function measurementVolume(array $m, string $prefix): ?float
    {
        $keys = [$prefix.'_length_cm', $prefix.'_width_cm', $prefix.'_height_cm'];
        if (! collect($keys)->every(fn ($key) => is_numeric($m[$key] ?? null)
            && (float) $m[$key] > 0)) {
            return null;
        }

        return round(array_product(array_map(fn ($key) => (float) $m[$key], $keys)) / 1000, 3);
    }

    private function parameterCoverageCounts(): array
    {
        $accepted = fn ($q) => $q->whereIn('status', ['submitted', 'approved']);
        $unfilled = Product::query()->businessCatalog()->whereDoesntHave('parameterSubmissions', $accepted);

        return [
            '全部' => Product::query()->businessCatalog()->count(),
            '已填' => Product::query()->businessCatalog()->whereHas('parameterSubmissions', $accepted)->count(),
            '必填' => (clone $unfilled)->whereHas('parameterTask', fn ($q) => $q->where('enabled', true)->where('is_required', true))->count(),
            '待填' => (clone $unfilled)->whereHas('parameterTask', fn ($q) => $q->where('enabled', true)->where('is_required', false))->count(),
            '其他' => (clone $unfilled)->whereDoesntHave('parameterTask', fn ($q) => $q->where('enabled', true))->count(),
        ];
    }

    private static function gridExportColumns(): array
    {
        return [
            'status' => '状态', 'sku' => 'SKU', 'cnf' => 'CNF（待接入）',
            'material_name' => '物料全称', 'has_liquid' => '是否带液体', 'name' => '产品名称',
            'image_url' => '图片链接', 'woo_url' => '官网链接',
            'units_per_carton' => '标准装箱数', 'packaging_dimensions' => '包装尺寸（待接入）',
            'weight_kg' => '商品重量 kg', 'regular_price' => '原价',
            'sale_price' => '售价', 'brand' => '品牌',
            'available_stock' => '可用库存（已核实仓库）',
            'gtin' => 'GTIN', 'barcode_69' => '69码', 'label_description' => '蓝标描述',
            'dimensions_cm' => '商品尺寸 cm', 'shipping_weight_kg' => '运重 kg',
            'standard_production_cost' => '标准生产成本',
            'standard_packaging_cost' => '标准包材成本',
            'cost_currency' => '成本币种', 'unit' => '单位', 'source' => '来源',
        ];
    }

    public function create(): Response
    {
        return Inertia::render('Products/Create');
    }

    public function show(Request $request, int $id): Response|RedirectResponse
    {
        $product = $this->products->findById($id);
        if ($product === null) {
            return redirect()->route('products.list');
        }

        $orderData = $this->orderProjection->forProduct($id);
        $inventoryRows = $this->inventory->forProductIds([$id])[$id] ?? [];
        $weight = $product->weight_evidence_id ? $this->weightEvidence->findById((int) $product->weight_evidence_id) : null;
        $shippingWeight = $product->shipping_weight_evidence_id ? $this->weightEvidence->findById((int) $product->shipping_weight_evidence_id) : null;
        $connection = (string) config('services.woocommerce.connection_key', 'beyourlover.com');
        $configuredProductReference = collect($this->externalRefs->forProduct($id))->first(fn (array $reference): bool => $reference['provider'] === 'woocommerce' && $reference['connection_key'] === $connection && $reference['reference_type'] === 'product');
        $snapshot = ProductProviderSnapshot::query()->where(['product_id' => $id, 'provider' => 'woocommerce', 'connection_key' => $connection])->first();
        $media = ProductMedia::query()->where('product_id', $id)->where(function ($query) use ($connection): void {
            $query->where(['provider' => 'erp_manual', 'connection_key' => 'local'])
                ->orWhere(fn ($woo) => $woo->where(['provider' => 'woocommerce', 'connection_key' => $connection]));
        })->orderByDesc('is_primary')->orderBy('position')->get();
        $primaryMedia = $media->first(fn (ProductMedia $item): bool => $item->provider === 'erp_manual' && $item->is_primary)
            ?? $media->firstWhere('provider', 'erp_manual')
            ?? $media->firstWhere('is_primary', true)
            ?? $media->first();
        $recentProductRuns = SyncRunItem::query()->with('run')->where('product_id', $id)->where('operation', 'woocommerce.product_inbound')->latest('id')->limit(10)->get()->map(fn ($item): array => ['status' => $item->status?->value ?? $item->status, 'result_code' => $item->result_code, 'error_message' => $item->error_message, 'completed_at' => $item->completed_at?->toIso8601String(), 'run_id' => $item->sync_run_id])->all();

        $canManageProduct = Auth::user()?->can(AuthorizationKeys::ProductsOperate->value) ?? false;
        $parameterTask = ProductParameterTask::query()->where('product_id', $id)->first();
        $parameterSubmissions = $canManageProduct
            ? ProductParameterSubmission::query()->where('product_id', $id)->whereNotIn('status',['design_draft','design_ref','parameter_master'])->with('media')->latest('id')->limit(15)->get()
            : collect();
        $approvedParameterMeasurements = [];
        // Overlay latest confirmed non-empty values, rather than hiding previously
        // approved fields when a later submission updates only one parameter.
        ProductParameterSubmission::query()->where('product_id', $id)
            ->where('status', 'approved')->orderByDesc('reviewed_at')->orderByDesc('id')
            ->get(['measurements'])->each(function ($record) use (&$approvedParameterMeasurements): void {
                foreach ($record->measurements ?? [] as $key => $value) {
                    if (! array_key_exists($key, $approvedParameterMeasurements) && $value !== null && $value !== '') {
                        $approvedParameterMeasurements[$key] = $value;
                    }
                }
            });

        return Inertia::render('Products/Show', [
            'productTags' => app(\App\Modules\Products\Application\ProductTagsService::class)->detail($product, $inventoryRows),
            'product' => [
                'id' => (int) $product->id,
                'name' => $product->name,
                'sku' => $product->sku,
                'brand' => $product->brand,
                'has_battery' => (bool) $product->has_battery,
                'has_liquid' => (bool) $product->has_liquid,
                'material_full_name' => $product->material_full_name,
                'material_versions' => $product->materialVersions()->orderBy('material_code')->get(['id','material_code','material_name','factory_stock_approved'])->toArray(),
                'barcode_69' => $product->barcode_69,
                'source_type' => $product->source_type,
                'status' => $product->is_active ? 'active' : 'inactive',
                'product_type' => $product->product_type,
                'woocommerce_product_id' => $product->woocommerce_product_id,
                'woo_url' => $snapshot?->permalink,
                'image_url' => $this->gridImageUrl($primaryMedia),
                'woo_sync_status' => $snapshot ? 'synced' : ($configuredProductReference ? 'not_synced' : 'not_configured'),
                'sale_price' => $product->sale_price,
                'regular_price' => $product->regular_price,
                'weight_kg' => $product->weight_kg,
                'shipping_weight_kg' => $product->shipping_weight_kg,
                'weight_evidence_source_type' => $weight?->getAttribute('source_type'),
                'weight_evidence_source_reference' => $weight?->getAttribute('source_reference'),
                'shipping_weight_evidence_source_type' => $shippingWeight?->getAttribute('source_type'),
                'shipping_weight_evidence_source_reference' => $shippingWeight?->getAttribute('source_reference'),
                'length_cm' => $product->length_cm,
                'width_cm' => $product->width_cm,
                'height_cm' => $product->height_cm,
                'standard_production_cost' => $product->standard_production_cost,
                'standard_packaging_cost' => $product->standard_packaging_cost,
                'standard_purchase_cost' => $product->standard_purchase_cost,
                'cost_currency' => $product->cost_currency,
                'cost_note' => $product->cost_note,
                'country_of_origin' => $product->country_of_origin,
                'hs_code' => $product->hs_code,
                ...$product->only(\App\Modules\Products\Application\ProductCustomsProfile::fields()),
            ],
            'externalReferences' => $this->externalRefs->forProduct($id),
            'warehouseSkus' => Warehouse::query()->whereIn('code', (array) config('warehouse_master.fulfillment_codes', []))
                ->where('is_active', true)->orderBy('priority')->get()->map(function (Warehouse $warehouse) use ($id): array {
                    $mapping = ProductWarehouseSku::query()->where('product_id', $id)
                        ->where('warehouse_id', $warehouse->id)->first();

                    return [
                        'warehouse_id' => $warehouse->id,
                        'warehouse_code' => $warehouse->code,
                        'warehouse_name' => $warehouse->name,
                        'sku' => $mapping?->sku,
                        'is_active' => (bool) $mapping?->is_active,
                        'verified_at' => $mapping?->verified_at?->toIso8601String(),
                        'verification_note' => $mapping?->verification_note,
                    ];
                })->values()->all(),
            'woo' => $snapshot ? ['provider_status' => $snapshot->provider_status, 'categories' => $snapshot->category_names ?? [], 'description' => $snapshot->description_text, 'short_description' => $snapshot->short_description_text, 'variation_count' => $snapshot->variation_count, 'provider_created_at' => $snapshot->provider_created_at?->toIso8601String(), 'provider_modified_at' => $snapshot->provider_modified_at?->toIso8601String(), 'last_synced_at' => $snapshot->last_synced_at?->toIso8601String(), 'connection_key' => $snapshot->connection_key] : null,
            'media' => $media->map(fn (ProductMedia $item): array => ['id' => $item->id, 'url' => $this->gridImageUrl($item), 'alt_text' => $item->alt_text, 'position' => $item->position, 'is_primary' => $item->is_primary])->filter(fn (array $item): bool => $item['url'] !== null)->values()->all(),
            'wooSyncHistory' => $recentProductRuns,
            'skuAliases' => collect($this->skuAliases->listForProduct($id))->map(function (array $alias): array {
                $editorId = $alias['updated_by_user_id'] ?? $alias['created_by_user_id'] ?? null;
                $editor = $editorId ? User::find($editorId) : null;

                return [
                    'id' => $alias['id'],
                    'alias_sku' => $alias['alias_sku'],
                    'source_type' => $alias['source_type'],
                    'source_reference' => $alias['source_reference'],
                    'notes' => $alias['notes'],
                    'is_active' => (bool) ($alias['is_active'] ?? true),
                    'oms_verified_at' => $alias['oms_verified_at'] ?? null,
                    'oms_dispatch_approved_at' => $alias['oms_dispatch_approved_at'] ?? null,
                    'oms_identity_evidence' => $alias['oms_identity_evidence'] ?? null,
                    'updated_by' => $editor?->name,
                    'updated_at' => $alias['updated_at'] ?? null,
                ];
            })->values()->all(),
            'sales' => [
                ...$orderData['summary'],
                'revenue_by_currency' => $orderData['revenue_by_currency'],
                'recent_orders' => $orderData['recent_orders'],
            ],
            'inventory' => $inventoryRows,
            'shipments' => $this->shipmentProjection->forProduct($id),
            'collaborations' => $this->kolProjection->forProduct($id),
            'kolShipping' => $this->kolProjection->shippingSummaryForProduct($id),
            'audit' => $this->activityProjection->forProduct($id),
            'parameterTask' => $canManageProduct && $parameterTask ? [
                'id' => $parameterTask->id, 'enabled' => $parameterTask->enabled,
                'is_required' => $parameterTask->is_required,
                'assigned_user_id' => $parameterTask->assigned_user_id,
                'required_fields' => $parameterTask->required_fields ?? [],
            ] : null,
            'parameterSubmissions' => $parameterSubmissions->map(fn ($r) => [
                'id' => $r->id, 'status' => $r->status,
                'created_by' => $r->created_by, 'review_note' => $r->review_note,
                'submitted_at' => $r->submitted_at?->toIso8601String(),
                'measurements' => $r->measurements ?? [],
                'accessories' => $r->accessories ?? [],
                'notes' => $r->notes,
                'media' => $r->media->map(fn ($m) => ['id' => $m->id,
                    'name' => $m->original_name,
                    'url' => route('products.parameter.media', $m->id)])->all(),
            ])->all(),
            'packagingProfile' => $canManageProduct
                ? (($packaging = ProductPackagingProfile::query()->with('media')->where('product_id', $id)->first())
                    ? $this->packagingPresentation->serialize($packaging) : null)
                : null,
            'packagingPresets' => $canManageProduct ? $this->packagingPresentation->presets() : [],
            'b2bStandard' => $request->user()->can('b2b.view') ? app(\App\Modules\B2b\Application\ProductStandardPrice::class)->read($request->user(), $product) : null,
            'approvedParameterMeasurements' => $approvedParameterMeasurements,
            'designReference' => null,
            'sharedRevision' => (app(\App\Modules\Products\Application\SharedProductParameters::class)->forProductIds([$id])[$id]??[])['revision']??null,
            'canDesign' => Auth::user()?->can('products.design.operate') || $canManageProduct,
            'restockDocumentCode' => app(\App\Modules\Products\Application\ProductRestockParameters::class)->forProductIds([$id])[$id]['code'],
            'sharedPackagingMeasurements' => app(\App\Modules\Products\Application\ProductRestockParameters::class)->productMeasurements($id),
            'approvedAccessories' => ProductParameterAccessory::query()->where('product_id', $id)
                ->orderBy('id')->get(['name', 'quantity', 'unit', 'notes'])->toArray(),
            'factoryUserOptions' => $canManageProduct
                ? User::query()->where('is_active', true)
                    ->where(function ($query): void {
                        $query->whereHas('roles.permissions', fn ($p) => $p->where('key', 'products.parameters.submit'))
                            ->orWhereHas('customPermissions', fn ($p) => $p->where('key', 'products.parameters.submit'));
                    })->orderBy('name')->get(['id', 'name'])->toArray()
                : [],
            'canOperate' => Auth::user()?->can(AuthorizationKeys::ProductsOperate->value) ?? false,
            'canSync' => (Auth::user()?->can(AuthorizationKeys::SyncOperate->value) ?? false) && $canManageProduct,
            'hasWooProductReference' => $configuredProductReference !== null,
        ]);
    }

    public function media(int $media): StreamedResponse|JsonResponse
    {
        $item = ProductMedia::query()->whereKey($media)->first();
        if ($item === null || ! $item->product()->exists() || ! Storage::disk('local')->exists($item->storage_path)) {
            abort(404);
        }

        return Storage::disk('local')->response($item->storage_path, null, ['Content-Type' => $item->mime_type, 'Cache-Control' => 'private, no-store']);
    }

    public function uploadMedia(Request $request, int $id): RedirectResponse
    {
        $product = $this->products->findById($id);
        abort_if($product === null, 404);
        $request->validate(['images' => ['required', 'array', 'max:12'], 'images.*' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:10240']]);
        $existing = ProductMedia::query()->where(['product_id' => $id, 'provider' => 'erp_manual'])->count();
        abort_if($existing + count($request->file('images', [])) > 12, 422, '产品图片最多 12 张。');
        $this->persistManualMedia($id, $request->file('images', []));
        $this->audit->record(
            AuditActor::user($request->user(), AuditSource::Web),
            'product.media.uploaded', Product::class, $id,
            after: ['source' => 'erp_manual', 'count' => count($request->file('images', []))],
            reason: 'product_editor_v3_manual_media_upload'
        );

        return back()->with('success', '产品图片已上传');
    }

    /** @param array<int, UploadedFile> $files */
    private function persistManualMedia(int $id, array $files, int $primaryIndex = 0): void
    {
        $position = (int) ProductMedia::query()->where('product_id', $id)->max('position') + 1;
        $hasPrimary = ProductMedia::query()->where(['product_id' => $id, 'provider' => 'erp_manual', 'connection_key' => 'local'])->where('is_primary', true)->exists();
        if ($primaryIndex < 0 || $primaryIndex >= count($files)) {
            $primaryIndex = 0;
        }
        $paths = [];
        try {
            foreach ($files as $fileIndex => $file) {
                $path = $file->store('products/'.$id, 'local');
                $paths[] = $path;
                $isPrimary = ! $hasPrimary && $fileIndex === $primaryIndex;
                ProductMedia::query()->create([
                    'product_id' => $id, 'provider' => 'erp_manual', 'connection_key' => 'local',
                    'provider_media_key' => (string) Str::uuid(), 'source_url' => 'local://products/'.$id.'/'.$position,
                    'storage_path' => $path, 'mime_type' => $file->getMimeType(), 'size_bytes' => $file->getSize(),
                    'sha256' => hash_file('sha256', $file->getRealPath()), 'position' => $position++, 'is_primary' => $isPrimary,
                ]);
                $hasPrimary = $hasPrimary || $isPrimary;
            }
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($paths);
            throw $e;
        }
    }

    public function updateMedia(Request $request, int $id): RedirectResponse
    {
        abort_if($this->products->findById($id) === null, 404);
        $data = $request->validate([
            'media' => ['required', 'array', 'min:1', 'max:12'],
            'media.*.id' => ['required', 'integer', 'distinct'],
            'media.*.position' => ['required', 'integer', 'min:0'],
            'primary_id' => ['required', 'integer'],
        ]);
        $items = ProductMedia::query()->where([
            'product_id' => $id, 'provider' => 'erp_manual', 'connection_key' => 'local',
        ])->get()->keyBy('id');
        $ids = collect($data['media'])->pluck('id')->map(fn ($value) => (int) $value)->sort()->values()->all();
        $allowedIds = $items->keys()->map(fn ($value) => (int) $value)->sort()->values()->all();
        $positions = collect($data['media'])->pluck('position')->map(fn ($value) => (int) $value)->sort()->values()->all();
        if ($ids !== $allowedIds || ! in_array((int) $data['primary_id'], $ids, true)
            || $positions !== range(0, count($data['media']) - 1)) {
            throw ValidationException::withMessages([
                'media' => '图片列表、顺序或主图不匹配，请刷新页面后重试。',
            ]);
        }
        $before = $items->map(fn (ProductMedia $item) => [
            'id' => (int) $item->id, 'position' => $item->position, 'is_primary' => (bool) $item->is_primary,
        ])->values()->all();
        DB::transaction(function () use ($data, $items): void {
            foreach ($data['media'] as $row) {
                $items[(int) $row['id']]->update([
                    'position' => (int) $row['position'],
                    'is_primary' => (int) $data['primary_id'] === (int) $row['id'],
                ]);
            }
        });
        $this->audit->record(
            AuditActor::user($request->user(), AuditSource::Web),
            'product.media.reordered', Product::class, $id,
            before: ['media' => $before],
            after: ['media' => $data['media'], 'primary_id' => (int) $data['primary_id']],
            reason: 'product_editor_v3_manual_media_reorder'
        );

        return back()->with('success', '产品图片顺序已保存');
    }

    public function destroyMedia(Request $request, int $id, int $media): RedirectResponse
    {
        $item = ProductMedia::query()->where([
            'id' => $media, 'product_id' => $id, 'provider' => 'erp_manual', 'connection_key' => 'local',
        ])->firstOrFail();
        $path = $item->storage_path;
        DB::transaction(function () use ($item, $id): void {
            $wasPrimary = (bool) $item->is_primary;
            $item->delete();
            if ($wasPrimary) {
                $first = ProductMedia::query()->where([
                    'product_id' => $id, 'provider' => 'erp_manual', 'connection_key' => 'local',
                ])->orderBy('position')->first();
                if ($first) {
                    $first->update(['is_primary' => true]);
                }
            }
        });
        Storage::disk('local')->delete($path);
        $this->audit->record(
            AuditActor::user($request->user(), AuditSource::Web),
            'product.media.deleted', Product::class, $id,
            before: ['media_id' => $media, 'source' => 'erp_manual'],
            reason: 'product_editor_v3_manual_media_delete'
        );

        return back()->with('success', '产品图片已删除');
    }

    public function syncWooCommerce(Request $request, int $id): RedirectResponse
    {
        $reference = ProductExternalReference::query()->where(['product_id' => $id, 'provider' => 'woocommerce', 'connection_key' => config('services.woocommerce.connection_key')])->where('reference_type', 'product')->first();
        if ($reference === null) {
            return back()->with('error', '当前产品没有配置 WooCommerce 产品引用。');
        }
        try {
            $result = $this->wooInbound->sync($request->user(), false, (int) $reference->reference);
            $status = $result['run']->status instanceof \BackedEnum ? $result['run']->status->value : (string) $result['run']->status;
            if ($status !== 'completed') {
                return back()->with('error', 'WooCommerce 产品同步未完成，请查看同步历史。');
            }
        } catch (\Throwable $e) {
            return back()->with('error', 'WooCommerce 产品同步失败：'.$e->getMessage());
        }

        return back()->with('success', 'WooCommerce 产品已刷新。');
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'sku' => ['required', 'string', 'max:128', 'unique:products,sku'],
            'label_sku' => ['nullable', 'string', 'max:128', 'unique:products,label_sku'],
            'label_description' => ['nullable', 'string', 'max:512'],
            'name' => ['nullable', 'string', 'max:512'],
            'product_type' => ['sometimes', 'string', 'max:64'],
            'gtin' => ['nullable', 'string', 'max:128'],
            'barcode_69' => ['nullable', 'regex:/^[0-9]{8,14}$/'],
            'brand' => ['nullable', 'string', 'max:255'],
            'brand_local_override' => ['sometimes', 'boolean'],
            'has_battery' => ['sometimes', 'boolean'],
            'has_liquid' => ['sometimes', 'boolean'],
            'material_full_name' => ['nullable', 'string', 'max:10000'],
            'unit' => ['nullable', 'string', 'max:32'],
            'is_active' => ['sometimes', 'boolean'],
            'weight_kg' => ['nullable', 'numeric', 'min:0'],
            'sale_price' => ['nullable', 'numeric', 'min:0'],
            'regular_price' => ['nullable', 'numeric', 'min:0'],
            'shipping_weight_kg' => ['nullable', 'numeric', 'min:0'],
            'length_cm' => ['nullable', 'numeric', 'min:0'],
            'width_cm' => ['nullable', 'numeric', 'min:0'],
            'height_cm' => ['nullable', 'numeric', 'min:0'],
            'country_of_origin' => ['nullable', 'string', 'max:128'],
            'hs_code' => ['nullable', 'string', 'max:32'],
            ...\App\Modules\Products\Application\ProductCustomsProfile::rules(),
            'standard_production_cost' => ['nullable', 'numeric', 'min:0'],
            'standard_packaging_cost' => ['nullable', 'numeric', 'min:0'],
            'standard_purchase_cost' => ['nullable', 'numeric', 'min:0'],
            'cost_currency' => ['nullable', 'string', 'size:3'],
            'cost_note' => ['nullable', 'string'],
            'notes' => ['nullable', 'string'],
            'images' => ['sometimes', 'array', 'max:12'],
            'images.*' => ['file', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
            'primary_index' => ['sometimes', 'integer', 'min:0', 'max:11'],
        ]);

        try {
            $product = DB::transaction(function () use ($data, $request) {
                $product = $this->products->createManual([...$data, 'name' => $data['name'] ?? '']);
                $this->persistManualMedia((int) $product->id, $request->file('images', []), (int) $request->input('primary_index', 0));
                $customs = array_filter($product->only(\App\Modules\Products\Application\ProductCustomsProfile::fields()), fn ($value) => filled($value));
                if ($customs !== []) {
                    $this->audit->record(AuditActor::user($request->user(), AuditSource::Web),
                        'product.customs_profile.updated', Product::class, $product->id,
                        before: [], after: $customs, reason: 'product_customs_profile_create');
                }

                return $product;
            });
        } catch (\RuntimeException $e) {
            $field = str_contains($e->getMessage(), '蓝标') ? 'label_sku' : 'sku';

            return back()->withErrors([$field => $e->getMessage()])->withInput();
        }

        if ($request->hasFile('images')) {
            $this->audit->record(
                AuditActor::user($request->user(), AuditSource::Web),
                'product.media.uploaded', Product::class, $product->id,
                after: ['source' => 'erp_manual', 'count' => count($request->file('images', []))],
                reason: 'product_editor_v3_create_with_media'
            );
        }

        return redirect()->route('products.edit', $product->id)->with('success', '产品已创建');
    }

    public function edit(int $id): Response|RedirectResponse
    {
        $product = $this->products->findById($id);
        if ($product === null) {
            return redirect()->route('products.list');
        }

        $weightEvidence = $product->weight_evidence_id
            ? $this->weightEvidence->findById((int) $product->weight_evidence_id)
            : null;
        $shippingWeightEvidence = $product->shipping_weight_evidence_id
            ? $this->weightEvidence->findById((int) $product->shipping_weight_evidence_id)
            : null;

        $manualMedia = ProductMedia::query()->where(['product_id' => $id, 'provider' => 'erp_manual', 'connection_key' => 'local'])->orderBy('position')->get();

        $approvedMeasurements = [];
        ProductParameterSubmission::query()->where('product_id', $id)->where('status', 'approved')
            ->orderByDesc('reviewed_at')->orderByDesc('id')->get(['measurements'])
            ->each(function ($record) use (&$approvedMeasurements): void {
                foreach ($record->measurements ?? [] as $key => $value) {
                    if (! array_key_exists($key, $approvedMeasurements) && $value !== null && $value !== '') {
                        $approvedMeasurements[$key] = $value;
                    }
                }
            });
        $packaging = ProductPackagingProfile::query()->with('media')->where('product_id', $id)->first();
        $wooMedia = ProductMedia::query()->where([
            'product_id' => $id,
            'provider' => 'woocommerce',
            'connection_key' => (string) config('services.woocommerce.connection_key', 'beyourlover.com'),
        ])->orderByDesc('is_primary')->orderBy('position')->get();

        return Inertia::render('Products/Edit', [
            'product' => [
                'id' => $product->id,
                'woocommerce_product_id' => $product->woocommerce_product_id,
                'source_type' => $product->source_type,
                'product_type' => $product->product_type,
                'sku' => $product->sku,
                'label_sku' => $product->label_sku,
                'label_description' => $product->label_description,
                'gtin' => $product->gtin,
                'barcode_69' => $product->barcode_69,
                'brand' => $product->brand,
                'brand_local_override' => (bool) $product->brand_local_override,
                'woocommerce_brand' => $product->woocommerce_brand,
                'has_battery' => (bool) $product->has_battery,
                'has_liquid' => (bool) $product->has_liquid,
                'material_full_name' => $product->material_full_name,
                'material_versions' => $product->materialVersions()->orderBy('material_code')->get(['id','material_code','material_name','factory_stock_approved'])->toArray(),
                'name' => $product->name,
                'unit' => $product->unit,
                'is_active' => $product->is_active,
                'weight_kg' => $product->weight_kg,
                'weight_evidence_id' => $product->weight_evidence_id,
                'weight_evidence_source_type' => $weightEvidence?->getAttribute('source_type'),
                'sale_price' => $product->sale_price,
                'regular_price' => $product->regular_price,
                'shipping_weight_kg' => $product->shipping_weight_kg,
                'shipping_weight_evidence_id' => $product->shipping_weight_evidence_id,
                'shipping_weight_evidence_source_type' => $shippingWeightEvidence?->getAttribute('source_type'),
                'length_cm' => $product->length_cm,
                'width_cm' => $product->width_cm,
                'height_cm' => $product->height_cm,
                'country_of_origin' => $product->country_of_origin,
                'hs_code' => $product->hs_code,
                ...$product->only(\App\Modules\Products\Application\ProductCustomsProfile::fields()),
                'standard_production_cost' => $product->standard_production_cost,
                'standard_packaging_cost' => $product->standard_packaging_cost,
                'standard_purchase_cost' => $product->standard_purchase_cost,
                'cost_currency' => $product->cost_currency,
                'cost_note' => $product->cost_note,
                'notes' => $product->notes,
                'external_references' => $this->externalRefs->forProduct((int) $product->id),
                'media' => $manualMedia->map(fn (ProductMedia $item): array => ['id' => (int) $item->id, 'url' => route('products.media.show', $item->id), 'position' => (int) $item->position, 'is_primary' => (bool) $item->is_primary])->values()->all(),
                'woo_media' => $wooMedia->map(fn (ProductMedia $item): array => [
                    'id' => (int) $item->id, 'url' => $this->gridImageUrl($item),
                    'is_primary' => (bool) $item->is_primary,
                ])->filter(fn (array $item): bool => $item['url'] !== null)->values()->all(),

            ],
            'approvedMeasurements' => $approvedMeasurements,
            'sharedPackagingMeasurements' => app(\App\Modules\Products\Application\ProductRestockParameters::class)->productMeasurements($id),
            'pendingParameterReviewCount' => ProductParameterSubmission::query()->where('product_id', $id)->where('status', 'submitted')->count(),
            'packagingProfile' => $packaging ? $this->packagingPresentation->serialize($packaging) : null,
            'packagingPresets' => $this->packagingPresentation->presets(),
        ]);
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        $product = $this->products->findById($id);
        if ($product === null) {
            return redirect()->route('products.list');
        }

        $data = $request->validate([
            'shared_revision'=>['sometimes','required','string','size:64'],
            'sku' => ['nullable', 'string', 'max:128', 'unique:products,sku,'.$id],
            'label_sku' => ['nullable', 'string', 'max:128', Rule::unique('products', 'label_sku')->ignore($id)],
            'label_description' => ['nullable', 'string', 'max:512'],
            'name' => ['nullable', 'string', 'max:512'],
            'product_type' => ['sometimes', 'string', 'max:64'],
            'gtin' => ['nullable', 'string', 'max:128'],
            'barcode_69' => ['nullable', 'regex:/^[0-9]{8,14}$/'],
            'brand' => ['nullable', 'string', 'max:255'],
            'brand_local_override' => ['sometimes', 'boolean'],
            'has_battery' => ['sometimes', 'boolean'],
            'has_liquid' => ['sometimes', 'boolean'],
            'material_full_name' => ['nullable', 'string', 'max:10000'],
            'unit' => ['nullable', 'string', 'max:32'],
            'is_active' => ['sometimes', 'boolean'],
            'weight_kg' => ['nullable', 'numeric', 'min:0'],
            'sale_price' => ['nullable', 'numeric', 'min:0'],
            'regular_price' => ['nullable', 'numeric', 'min:0'],
            'shipping_weight_kg' => ['nullable', 'numeric', 'min:0'],
            'length_cm' => ['nullable', 'numeric', 'min:0'],
            'width_cm' => ['nullable', 'numeric', 'min:0'],
            'height_cm' => ['nullable', 'numeric', 'min:0'],
            'country_of_origin' => ['nullable', 'string', 'max:128'],
            'hs_code' => ['nullable', 'string', 'max:32'],
            ...\App\Modules\Products\Application\ProductCustomsProfile::rules(),
            'standard_production_cost' => ['nullable', 'numeric', 'min:0'],
            'standard_packaging_cost' => ['nullable', 'numeric', 'min:0'],
            'standard_purchase_cost' => ['nullable', 'numeric', 'min:0'],
            'cost_currency' => ['nullable', 'string', 'size:3'],
            'cost_note' => ['nullable', 'string'],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            if (array_key_exists('name', $data)) $data['name'] = $data['name'] ?? '';
            DB::transaction(function () use ($product, $data, $request): void {
                $fields = \App\Modules\Products\Application\ProductCustomsProfile::fields();
                $current = Product::query()->lockForUpdate()->findOrFail($product->getKey());
                $before = $current->only($fields);
                $shared=app(\App\Modules\Products\Application\SharedProductParameters::class);
                $patch=[]; $native=array_flip(\App\Modules\Products\Application\SharedProductParameters::NATIVE_FIELDS);
                foreach(array_intersect_key($data,$native) as $column=>$value){
                    $old=$current->getAttribute($column);
                    $v=$value===null||$value===''?null:($column==='barcode_69'?(string)$value:(float)$value);
                    $old=$old===null?null:($column==='barcode_69'?(string)$old:(float)$old);
                    if($v!==$old)$patch[$native[$column]]=$v;
                }
                if($patch){
                    if(!isset($data['shared_revision']))throw \Illuminate\Validation\ValidationException::withMessages(['shared_revision'=>'请在产品参数表中重新加载后维护。']);
                    $shared->saveOperatorPatch($current->id,$data['shared_revision'],$patch,$request->user());
                    $current->refresh();
                }
                $this->products->updateProduct($current, array_diff_key($data,$native,['shared_revision'=>true]));
                $after = $current->refresh()->only($fields);
                if ($before !== $after) {
                    $this->audit->record(AuditActor::user($request->user(), AuditSource::Web),
                        'product.customs_profile.updated', Product::class, $current->id,
                        before: $before, after: $after, reason: 'product_customs_profile_edit');
                }
            });
        } catch (\RuntimeException $e) {
            $field = str_contains($e->getMessage(), '蓝标') ? 'label_sku' : 'sku';

            return back()->withErrors([$field => $e->getMessage()])->withInput();
        }

        return redirect()->route('products.edit', $id)->with('success', '产品已更新');
    }

    public function destroy(int $id): RedirectResponse
    {
        $product = $this->products->findById($id);
        if ($product !== null) {
            $this->products->deleteProduct($product);
        }

        return redirect()->route('products.list')->with('success', '产品已删除');
    }

    public function importPage(): Response
    {
        return Inertia::render('Products/Import');
    }

    public function importTemplate(): \Illuminate\Http\Response
    {
        $csv = "\xEF\xBB\xBF".'"ID","Type","SKU","GTIN, UPC, EAN, or ISBN","Name","Weight (kg)","Sale price","Regular price","Published","Parent"'."\r\n";

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="product-import-csv-template.csv"',
            'Cache-Control' => 'private, no-store, max-age=0',
        ]);
    }

    public function importStore(Request $request): Response
    {
        if ($request->input('action') === 'confirm') {
            $token = (string) $request->input('preview_token');
            $artifact = $request->session()->get("products.import.{$token}");
            if (! is_array($artifact) || ! isset($artifact['candidates']) || ! hash_equals((string) ($artifact['user_id'] ?? ''), (string) Auth::id())) {
                return Inertia::render('Products/Import', ['result' => ['invalid' => 1, 'errors' => ['预览已失效，请重新上传 CSV'], 'canConfirm' => false]]);
            }
            if (($artifact['can_confirm'] ?? false) !== true) {
                return Inertia::render('Products/Import', ['result' => [...($artifact['result'] ?? []), 'canConfirm' => false], 'previewToken' => $token]);
            }
            try {
                $result = $this->products->confirm($artifact['candidates']);
            } catch (\RuntimeException $exception) {
                return Inertia::render('Products/Import', ['result' => ['invalid' => 0, 'identityConflicts' => 1, 'errors' => [$exception->getMessage()], 'canConfirm' => false], 'previewToken' => $token]);
            }
            $request->session()->forget("products.import.{$token}");

            return Inertia::render('Products/Import', ['result' => $result->toArray(), 'confirmed' => true]);
        }

        $request->validate(['csv_file' => ['required', 'file', 'mimes:csv,txt', 'max:10240']]);
        $preview = $this->products->importFromUpload((string) $request->file('csv_file')->getRealPath());
        $token = (string) Str::uuid();
        $request->session()->put("products.import.{$token}", ['user_id' => (string) Auth::id(), 'candidates' => $preview['candidates'], 'can_confirm' => $preview['result']->toArray()['canConfirm'], 'result' => $preview['result']->toArray()]);

        return Inertia::render('Products/Import', [
            'result' => $preview['result']->toArray(),
            'previewToken' => $token,
        ]);
    }

    public function skuSearch(Request $request): JsonResponse
    {
        // This lookup does not confer access to the full Products module.
        abort_unless(
            $request->user()?->can('products.view') || $request->user()?->can('orders.create'),
            403,
        );
        $query = trim((string) $request->input('q', ''));
        $results = $this->products->searchSkus($query);

        return response()->json($results);
    }
}
