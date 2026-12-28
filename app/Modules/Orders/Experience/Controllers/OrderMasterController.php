<?php

namespace App\Modules\Orders\Experience\Controllers;

use App\Modules\Logistics\Application\LogisticsExecutionAccess;
use App\Modules\Logistics\Application\HistoricalImport\LegacyShipmentArchive;
use App\Modules\Logistics\Application\WarehouseExceptionResolution;
use App\Modules\Logistics\Application\WarehouseSkuPresentation;
use App\Modules\Orders\Application\KolOrderAccessScope;
use App\Modules\Orders\Application\OrderContactProjection;
use App\Modules\Orders\Application\OrderFieldRegistry;
use App\Modules\Orders\Application\OrderKind;
use App\Modules\Orders\Application\OrderOmsAvailability;
use App\Modules\Orders\Application\OrderSourceType;
use App\Modules\Orders\Application\OrderWarehouseRouting;
use App\Modules\Orders\Application\OrderWorkflowStatusPolicy;
use App\Modules\Orders\Application\OrderWorkflowStatusProjection;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Products\Application\ProductOrderItemMetadata;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Discovery of canonical orders, including operationally archived,
 * soft-deleted, legacy-trash and derived rows. The real status stays read-only;
 * staff workflow actions use the existing audited order-status endpoint.
 */
final class OrderMasterController
{
    // Direct, scalar business fields only. Multi-record and derived values
    // require their own reviewed SQL semantics before enabling global sorting.
    private const REGISTRY_QUERY_COLUMNS = [
        'of__orders__erp_order_id' => 'orders.erp_order_id',
        'of__orders__source_type' => 'orders.source_type',
        'of__orders__order_kind' => 'orders.order_kind',
        'of__orders__order_date' => 'orders.order_date',
        'of__orders__currency' => 'orders.currency',
    ];

    private const REGISTRY_RELATION_QUERY_COLUMNS = [
        'of__order_addresses__country' => ['order_addresses', 'country', 'orders.view'],
        'of__order_addresses__province_state' => ['order_addresses', 'province_state', 'orders.view'],
        'of__order_addresses__city' => ['order_addresses', 'city', 'orders.view'],
        'of__order_addresses__postal_code' => ['order_addresses', 'postal_code', 'orders.view'],
        'of__shipments__shipment_status' => ['shipments', 'shipment_status', 'orders.view'],
        'of__shipments__carrier' => ['shipments', 'carrier', 'orders.view'],
        'of__shipments__service' => ['shipments', 'service', 'orders.view'],
        'of__shipments__tracking_number' => ['shipments', 'tracking_number', 'orders.view'],
        'of__order_financials__payment_method' => ['order_financials', 'payment_method', 'analysis.view'],
        'of__order_financials__reconciliation_status' => ['order_financials', 'reconciliation_status', 'analysis.view'],
    ];

    public function index(Request $request, ProductOrderItemMetadata $metadata): Response
    {
        abort_unless($request->user()?->can('orders.view'), 403);
        $registryColumns = OrderFieldRegistry::enabled()
            ? self::REGISTRY_QUERY_COLUMNS : [];
        // Every query field uses the same field authority as its projected value.
        // Unique order_id on these tables permits a scalar subquery without
        // multiplying rows, including null relations. Derived finance is hidden.
        $relationColumns = OrderFieldRegistry::enabled()
            ? array_filter(self::REGISTRY_RELATION_QUERY_COLUMNS, fn ($f) => $request->user()->can($f[2])) : [];
        foreach ($relationColumns as $id => [$table,$attribute,$permission]) {
            $column = DB::table($table)->select($attribute)->whereColumn($table.'.order_id', 'orders.id');
            if ($permission === 'analysis.view') {
                $column->where('orders.order_kind', '!=', OrderKind::FulfillmentDerived->value);
            }
            $registryColumns[$id] = $column;
        }
        $registryFilterRules = array_fill_keys(array_map(fn ($id) => 'grid_'.$id, array_keys($registryColumns)), ['nullable', 'string', 'max:1600']);
        // Reject invented or unsupported registry filters, rather than
        // silently returning a misleading unfiltered page.
        foreach (array_keys($request->query()) as $key) {
            if (str_starts_with($key, 'grid_of__') && ! array_key_exists($key, $registryFilterRules)) {
                throw ValidationException::withMessages([$key => 'Unsupported registry query field.']);
            }
        }
        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'view' => ['nullable', Rule::in(['all', 'normal', 'operational', 'trash', 'pending', 'exception'])],
            'kind' => ['nullable', Rule::in(['all', ...array_column(OrderKind::cases(), 'value')])],
            'source' => ['nullable', Rule::in(['all', ...array_column(OrderSourceType::cases(), 'value')])],
            'sort' => ['nullable', Rule::in(['date', 'order_number', 'source', 'status', ...array_keys($registryColumns)])],
            'direction' => ['nullable', Rule::in(['asc', 'desc'])],
            'per_page' => ['nullable', Rule::in(['20', '50', '100'])],
            'grid_order_number' => ['nullable', 'string', 'max:1600'],
            'grid_contact' => ['nullable', 'string', 'max:1600'],
            'grid_external_number' => ['nullable', 'string', 'max:1600'],
            'grid_recipient' => ['nullable', 'string', 'max:1600'],
            'grid_sku' => ['nullable', 'string', 'max:1600'],
            'grid_warehouse' => ['nullable', 'string', 'max:1600'],
            'grid_status' => ['nullable', 'string', 'max:1600'],
            'grid_date' => ['nullable', 'string', 'max:1600'],
            'grid_source' => ['nullable', 'string', 'max:1600'],
            ...$registryFilterRules,
        ]);

        $filters = [
            'search' => trim((string) ($data['search'] ?? '')),
            'view' => $data['view'] ?? 'all',
            'kind' => $data['kind'] ?? 'all',
            'source' => $data['source'] ?? 'all',
            'sort' => $data['sort'] ?? 'date',
            'direction' => $data['direction'] ?? 'desc',
            'per_page' => (string) ($data['per_page'] ?? '50'),
        ];
        foreach (['order_number', 'external_number', 'recipient', 'sku', 'warehouse', 'status', 'date', 'source'] as $column) {
            $filters['grid_'.$column] = trim((string) ($data['grid_'.$column] ?? ''));
        }

        $canSeeTrash = (bool) $request->user()->can('system.permissions.manage');
        // The query is deliberately not eligibleForOperations(): that scope
        // hides the very records the Owner needs to audit.
        $base = Order::withTrashed();
        if (! $canSeeTrash) {
            // Existing trash details are already admin-only; the master list
            // must not turn their contents into a side-channel for employees.
            $base->whereNull('orders.deleted_at')->whereNull('orders.archived_at');
            $base->whereDoesntHave('fulfillmentParent', fn (Builder $parent) => $parent->withTrashed()
                ->where(fn (Builder $trash) => $trash->whereNotNull('archived_at')->orWhereNotNull('deleted_at')));
        }
        if (KolOrderAccessScope::isKolOnly($request->user())) {
            // Match showAny/detailAuthority and the registry. A derived row
            // inherits the root's kind and owner, not its own assigned owner.
            $ownerId = KolOrderAccessScope::isOwnerOnly($request->user())
                ? (int) $request->user()->getAuthIdentifier() : null;
            $base->where(function (Builder $scope) use ($ownerId): void {
                $scope->where(function (Builder $root) use ($ownerId): void {
                    $root->where('orders.order_kind', OrderKind::KolFulfillment->value);
                    if ($ownerId !== null) {
                        $root->where('orders.owner_id', $ownerId);
                    }
                })->orWhere(function (Builder $child) use ($ownerId): void {
                    $child->where('orders.order_kind', OrderKind::FulfillmentDerived->value)
                        ->whereHas('fulfillmentParent', function (Builder $parent) use ($ownerId): void {
                            $parent->withTrashed()->where('order_kind', OrderKind::KolFulfillment->value);
                            if ($ownerId !== null) {
                                $parent->where('owner_id', $ownerId);
                            }
                        });
                });
            });
        }
        if ($filters['kind'] !== 'all') {
            $base->where('orders.order_kind', $filters['kind']);
        }
        if ($filters['source'] !== 'all') {
            $base->where('orders.source_type', $filters['source']);
        }
        if ($filters['search'] !== '') {
            $search = $filters['search'];
            if (preg_match('/^dbid:(\d+)$/i', $search, $match) === 1) {
                $base->whereKey((int) $match[1]);
            } else {
                $like = $this->contains($search);
                $base->where(function (Builder $match) use ($like, $search, $request): void {
                    $match
                    ->where('erp_order_id', 'like', $like)
                    ->orWhere('internal_order_number', 'like', $like)
                    ->orWhere('external_order_number', 'like', $like)
                    ->orWhereHas('address', fn (Builder $address) => $address
                        ->where('recipient_name', 'like', $like)->orWhere('email', 'like', $like))
                    ->orWhereHas('customer', fn (Builder $customer) => $customer->where('email', 'like', $like))
                    ->orWhereHas('items', fn (Builder $items) => $items
                        ->where('sku', 'like', $like)->orWhere('source_sku', 'like', $like)
                        ->orWhere('final_sku', 'like', $like)->orWhere('product_summary', 'like', $like))
                    ->orWhereHas('externalReferences', fn (Builder $refs) => $refs->where('reference', 'like', $like))
                    ->orWhereHas('shipment', fn (Builder $shipment) => $shipment->where('tracking_number', 'like', $like))
                    ->orWhereExists(fn ($attempt) => $attempt->selectRaw('1')->from('shipment_attempts')->whereColumn('shipment_attempts.order_id', 'orders.id')->where('tracking_number', 'like', $like));
                    LegacyShipmentArchive::addOrderSearch($match, $request->user(), $search);
                });
            }
        }
        $filters['grid_contact'] = trim((string) ($data['grid_contact'] ?? ''));
        $this->applyTextFilter($base, 'grid_contact', $filters['grid_contact'], fn (Builder $q, string $term) => app(OrderContactProjection::class)->applyNameFilter($q, $term), 80);
        $this->applyColumnFilters($base, $filters);
        foreach ($registryColumns as $id => $column) {
            $key = 'grid_'.$id;
            $filters[$key] = trim((string) ($data[$key] ?? ''));
            $this->applyTextFilter($base, $key, $filters[$key], function (Builder $q, string $term) use ($id, $column): void {
                if ($id === 'of__shipments__carrier') {
                    $this->applyCarrierFilter($q, $term);
                    return;
                }
                // Explicit ESCAPE works in both MySQL and SQLite.
                $pattern = '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
                if ($column instanceof \Illuminate\Database\Query\Builder) {
                    $q->whereRaw('('.$column->toSql().") LIKE ? ESCAPE '!'", [...$column->getBindings(), $pattern]);
                } else {
                    $q->whereRaw($column." LIKE ? ESCAPE '!'", [$pattern]);
                }
            });
        }

        $counts = [];
        foreach (['all', 'normal', 'operational', 'trash', 'pending', 'exception'] as $view) {
            $countQuery = clone $base;
            $this->applyView($countQuery, $view);
            $counts[$view] = $countQuery->count();
        }

        $query = clone $base;
        $this->applyView($query, $filters['view']);
        $sortColumn = [
            'date' => 'orders.order_date',
            'order_number' => 'orders.erp_order_id',
            'source' => 'orders.source_type',
            'status' => 'orders.order_status',
            ...$registryColumns,
        ][$filters['sort']];
        $orders = $query->with([
            'owner:id,name', 'address', 'items.product', 'shipment.warehouse', 'collaborationPartner:id,name',
            'fulfillmentParent' => fn ($parent) => $parent->withTrashed()->select('id', 'operational_archived_at', 'archived_at', 'deleted_at', 'workflow_status', 'order_kind', 'owner_id', 'routing_warehouse_code'),
            'fulfillmentParent.operationalMarkers',
            'operationalMarkers', 'fulfillmentAllocation', 'shipment.overseaReview', 'procurementOrder', 'externalReferences',
            'originalFulfillmentChildren.shipment.warehouse', 'originalFulfillmentChildren.shipment.overseaReview',
            'originalFulfillmentChildren.operationalMarkers', 'originalFulfillmentChildren.fulfillmentParent.operationalMarkers',
            'activeFulfillmentChildren',
        ])->orderBy($sortColumn, $filters['direction'])->orderBy('orders.id', 'desc')
            ->paginate((int) $filters['per_page'])->withQueryString();

        $fallback = $metadata->fallbackProductsForOrders($orders->getCollection());
        app(OrderContactProjection::class)->prime($orders->getCollection());

        $orderFields = app(OrderFieldRegistry::class)->forPage($request, $orders->getCollection(), 'grid.orders.master.v1');

        return Inertia::render('Orders/Master', [
            'legacyArchive' => app(LegacyShipmentArchive::class)->masterResults($request->user(), $filters['search']),
            'orderFields' => $orderFields,
            'registryQueryColumns' => array_keys($registryColumns),
            'orders' => $orders->through(function (Order $order) use ($metadata, $fallback): array {
                $parent = $order->fulfillmentParent;
                $workflowPolicy = app(OrderWorkflowStatusPolicy::class)->for($order, auth()->user());
                $isTrash = $order->deleted_at !== null || $order->archived_at !== null
                    || $parent?->deleted_at !== null || $parent?->archived_at !== null;
                $isOperational = $order->operational_archived_at !== null || $parent?->operational_archived_at !== null;

                return [
                    'id' => $order->id,
                    'number' => $order->erp_order_id ?: $order->internal_order_number ?: '#'.$order->id,
                    'external_number' => $order->external_order_number,
                    'kind' => $order->order_kind?->value,
                    'source' => $order->source_type?->value,
                    'collaboration_partner' => $order->collaborationPartner?->name,
                    'status' => $order->order_status?->value,
                    'workflow_status_projection' => app(OrderWorkflowStatusProjection::class)->for($order),
                    'workflow_revision' => (int) $order->workflow_revision,
                    'can_edit_workflow_status' => $workflowPolicy['can_edit'],
                    'workflow_status_options' => $workflowPolicy['options'],
                    'archive_state' => $isTrash ? 'trash' : ($isOperational ? 'operational' : 'normal'),
                    'warehouse' => app(OrderWarehouseRouting::class)->project($order)['name'],
                    'tracking_carrier' => $order->shipment?->carrier,
                    'tracking_number' => $order->shipment?->tracking_number,
                    'recipient' => $order->address?->recipient_name,
                    'email' => $order->address?->email,
                    'skus' => $order->items->map(fn ($item) => WarehouseSkuPresentation::sku($item))->filter()->unique()->implode(' / '),
                    'sku_display' => $order->items->map(fn ($item) => WarehouseSkuPresentation::label($item, $metadata->productForItem($item, $fallback)))->unique()->implode(' / '),
                    'material_full_name' => $order->items->map(function ($item) use ($metadata, $fallback): ?string {
                        $name = $metadata->productForItem($item, $fallback)?->material_full_name;

                        return WarehouseSkuPresentation::compactMaterialName($name);
                    })->filter()->implode('；'),
                    'date' => $order->order_date?->toDateString(),
                    'owner' => $order->owner?->name,
                    ...app(OrderContactProjection::class)->for($order),
                    'detail_url' => $isTrash ? '/orders/trash' : '/orders/'.$order->id,
                ];
            })->toArray(),
            'counts' => $counts,
            'filters' => $filters,
            'canSeeTrash' => $canSeeTrash,
            'canResolveException' => app(LogisticsExecutionAccess::class)->allows($request->user()),
            'canImportOmsOrders' => $request->user()->can('orders.create')
                && ! KolOrderAccessScope::isKolOnly($request->user())
                && OrderOmsAvailability::importPreview($request->user()),
            'canConfirmOmsOrders' => $request->user()->can('orders.create')
                && ! KolOrderAccessScope::isKolOnly($request->user())
                && OrderOmsAvailability::import($request->user()),
        ]);
    }

    private function applyView(Builder $query, string $view): void
    {
        if ($view === 'trash') {
            $query->where(fn (Builder $trash) => $trash->whereNotNull('orders.deleted_at')
                ->orWhereNotNull('orders.archived_at')
                ->orWhereHas('fulfillmentParent', fn (Builder $parent) => $parent->withTrashed()
                    ->where(fn (Builder $hidden) => $hidden->whereNotNull('archived_at')->orWhereNotNull('deleted_at'))));
        } elseif ($view === 'operational') {
            $query->whereNull('orders.deleted_at')->whereNull('orders.archived_at')
                ->whereDoesntHave('fulfillmentParent', fn (Builder $parent) => $parent->withTrashed()
                    ->where(fn (Builder $trash) => $trash->whereNotNull('archived_at')->orWhereNotNull('deleted_at')))
                ->where(fn (Builder $archived) => $archived->whereNotNull('orders.operational_archived_at')
                    ->orWhereHas('fulfillmentParent', fn (Builder $parent) => $parent
                        ->withTrashed()->whereNotNull('operational_archived_at')));
        } elseif (in_array($view, ['normal', 'pending', 'exception'], true)) {
            $query->whereNull('orders.deleted_at')->whereNull('orders.archived_at')
                ->whereNull('orders.operational_archived_at')
                ->whereDoesntHave('fulfillmentParent', fn (Builder $parent) => $parent->withTrashed()
                    ->where(fn (Builder $hidden) => $hidden->whereNotNull('operational_archived_at')
                        ->orWhereNotNull('archived_at')->orWhereNotNull('deleted_at')));
            if ($view === 'exception') {
                $query->where('orders.order_status', '!=', 'cancelled');
                WarehouseExceptionResolution::applyOrderExceptionView($query);
            }
            if ($view === 'pending') {
                $query->where('orders.order_status', 'pending_shipment');
            }
        }
    }

    private function applyColumnFilters(Builder $query, array $filters): void
    {
        foreach (['order_number', 'external_number', 'recipient', 'sku', 'warehouse', 'status', 'date', 'source'] as $column) {
            $this->applyTextFilter($query, 'grid_'.$column, $filters['grid_'.$column], function (Builder $scope, string $term) use ($column): void {
                $like = $this->contains($term);
                match ($column) {
                    'order_number' => $scope->where('orders.erp_order_id', 'like', $like),
                    'external_number' => $scope->where('orders.external_order_number', 'like', $like),
                    'recipient' => $scope->whereHas('address', fn (Builder $address) => $address->where('recipient_name', 'like', $like)),
                    'sku' => $scope->whereHas('items', fn (Builder $item) => $item->where('sku', 'like', $like)
                        ->orWhere('source_sku', 'like', $like)->orWhere('final_sku', 'like', $like)),
                    'warehouse' => app(OrderWarehouseRouting::class)
                        ->filterCurrentWarehouse($scope, $term),
                    'status' => $scope->where('orders.order_status', 'like', $like),
                    'date' => $scope->where('orders.order_date', 'like', $like),
                    'source' => $scope->where('orders.source_type', 'like', $like),
                };
            });
        }
    }

    /** Two explicit contains terms; grouped OR cannot escape existing order visibility scopes. */
    private function applyTextFilter(Builder $query, string $key, string $value, \Closure $apply, int $limit = 120): void
    {
        if ($value === '') return;
        $invalid = static fn () => ValidationException::withMessages([$key => 'Invalid column filter.']);
        if (! str_starts_with($value, '@grid:')) {
            if (mb_strlen($value) > $limit) throw $invalid();
            $apply($query, $value);
            return;
        }
        $model = json_decode(substr($value, 6), true);
        if (! is_array($model) || ! in_array($model['op'] ?? null, ['and', 'or'], true)
            || ! is_array($model['terms'] ?? null) || ! array_is_list($model['terms']) || count($model['terms']) !== 2) {
            throw $invalid();
        }
        foreach ($model['terms'] as $term) {
            if (! is_string($term) || trim($term) === '' || mb_strlen(trim($term)) > $limit) throw $invalid();
        }
        [$first, $second] = array_map('trim', $model['terms']);
        $query->where(function (Builder $group) use ($apply, $first, $second, $model): void {
            $group->where(fn (Builder $q) => $apply($q, $first));
            if ($model['op'] === 'or') {
                $group->orWhere(fn (Builder $q) => $apply($q, $second));
            } else {
                $group->where(fn (Builder $q) => $apply($q, $second));
            }
        });
    }

    /** Search both canonical carrier keys and the known business/legacy labels. */
    private function applyCarrierFilter(Builder $query, string $term): void
    {
        $needle = mb_strtolower($term);
        $groups = [
            '4PX' => ['4px', '速达', 'speeda', '4px / 速达', '速达 / 4px'],
            'Weship' => ['weship', '纬狮', 'weship / 纬狮', '纬狮 / weship'],
        ];
        foreach (\App\Modules\Logistics\Infrastructure\Models\Carrier::query()->get(['name', 'name_en', 'name_zh', 'display_name']) as $carrier) {
            $groups[$carrier->name] = array_merge($groups[$carrier->name] ?? [], [$carrier->name, $carrier->name_en, $carrier->name_zh, $carrier->displayName()]);
        }
        $matches = [];
        foreach ($groups as $canonical => $labels) {
            $labels = array_values(array_filter(array_map(fn ($label) => mb_strtolower(trim((string) $label)), $labels)));
            if (array_filter($labels, fn ($label) => str_contains($label, $needle))) {
                $matches = array_merge($matches, [mb_strtolower($canonical)], $labels);
            }
        }
        $pattern = '%'.strtr($needle, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
        $query->whereHas('shipment', fn (Builder $shipment) => $shipment->where(function (Builder $q) use ($pattern, $matches): void {
            $q->whereRaw("LOWER(carrier) LIKE ? ESCAPE '!'", [$pattern]);
            if ($matches !== []) $q->orWhereIn(DB::raw('LOWER(TRIM(carrier))'), array_values(array_unique($matches)));
        }));
    }

    private function contains(string $input): string
    {
        return '%'.addcslashes($input, '\\%_').'%';
    }
}
