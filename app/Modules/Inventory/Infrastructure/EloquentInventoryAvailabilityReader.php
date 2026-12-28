<?php

namespace App\Modules\Inventory\Infrastructure;

use App\Modules\Inventory\Application\Contracts\InventoryAvailabilityReader;
use App\Modules\Inventory\Infrastructure\Models\InventorySyncBatch;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Inventory\Infrastructure\Models\WarehouseInventory;
use App\Modules\Logistics\Application\Xlwms\XlwmsInventoryCoverage;
use App\Modules\Logistics\Infrastructure\Xlwms\XlwmsInventorySnapshot;
use Illuminate\Support\Facades\Schema;

final class EloquentInventoryAvailabilityReader implements InventoryAvailabilityReader
{
    /** @var array<int,array<string,mixed>>|null */
    private ?array $activeWarehousesCache = null;

    public function __construct(private readonly ?XlwmsInventoryCoverage $xlwmsCoverage = null) {}

    public function activeWarehouses(): array
    {
        if ($this->activeWarehousesCache !== null) {
            return $this->activeWarehousesCache;
        }

        $confirmedBatches = InventorySyncBatch::query()
            ->where('status', 'confirmed')
            ->orderByDesc('confirmed_at')
            ->orderByDesc('id')
            ->get()
            ->groupBy('warehouse_id');

        return $this->activeWarehousesCache = Warehouse::query()
            ->with(['serviceRegions' => fn ($query) => $query->orderBy('priority')->orderBy('country_code')])
            ->withCount('inventories')
            ->where('is_active', true)
            ->orderBy('priority')
            ->orderBy('name')
            ->get(['id', 'slug', 'name', 'code', 'country_code', 'priority', 'fulfillment_available_on'])
            ->map(function (Warehouse $warehouse) use ($confirmedBatches): array {
                $batches = $confirmedBatches->get($warehouse->id, collect());
                $latest = $batches->first();
                $hasFullBaseline = $batches->contains(fn ($batch): bool => $batch->sync_mode === 'full');
                $state = match (true) {
                    $hasFullBaseline => 'confirmed',
                    $latest !== null => 'partial_only',
                    (int) $warehouse->inventories_count > 0 => 'manual',
                    default => 'never_imported',
                };

                return [
                    'id' => $warehouse->id, 'slug' => $warehouse->slug, 'name' => $warehouse->name,
                    'code' => $warehouse->code, 'country_code' => $warehouse->country_code,
                    'priority' => (int) $warehouse->priority, 'inventory_state' => $state,
                    'fulfillment_available_on' => $warehouse->fulfillment_available_on?->toDateString(),
                    // A missing full-warehouse import must not suppress an
                    // independently known SKU in another product row.
                    'can_auto_allocate' => strtoupper((string) $warehouse->code) !== 'US-AMZ'
                        && ($state === 'confirmed' || (config('inventory_sku_gate.enabled', false)
                            && $state === 'manual' && (int) $warehouse->inventories_count > 0))
                        && ($warehouse->fulfillment_available_on === null
                            || $warehouse->fulfillment_available_on->isToday()
                            || $warehouse->fulfillment_available_on->isPast()),
                    'service_regions' => $warehouse->serviceRegions->map(fn ($region): array => [
                        'country_code' => strtoupper((string) $region->country_code), 'priority' => (int) $region->priority,
                    ])->values()->all(),
                ];
            })->all();
    }

    public function forProductIds(array $productIds, ?array $ownReservation = null): array
    {
        $ids = collect($productIds)->map(fn ($id) => (int) $id)->filter()->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }

        $warehouses = collect($this->activeWarehouses());
        $rows = UsNyStockClock::withEpoch(WarehouseInventory::query(), ['id', 'product_id', 'warehouse_id', 'quantity_on_hand', 'quantity_reserved', 'expected_restock_qty',
                'provider_stock_synced_at', 'provider_available_quantity', 'factory_native_status'])
            ->whereIn('product_id', $ids->all())
            ->whereIn('warehouse_id', $warehouses->pluck('id')->all())
            ->get()
            ->keyBy(fn (WarehouseInventory $row): string => $row->product_id.':'.$row->warehouse_id);
        $calc = app(ProviderStockAvailability::class);
        $recentCommits = $calc->recentCommitMap($rows->pluck('id')->all());
        $usSm = $warehouses->firstWhere('code', 'US-SM');
        $providerAvailable = $usSm !== null
            ? app(XlwmsInventoryCoverage::class)->providerAvailableByProductId((int) $usSm['id']) : null;
        $de = $warehouses->firstWhere('code', 'DE');
        $deProviderAvailable = $de !== null && config('xlwms.de_authoritative_auto_apply_enabled', false)
            ? (app(XlwmsInventoryCoverage::class)->providerAvailableByProductId((int) $de['id']) ?? [])
            : null;
        // Read-only diagnostics. Never use a blocked OMS snapshot to authorize a shipment.
        $latestUsSmSnapshot = $usSm !== null && Schema::hasTable('xlwms_inventory_snapshots')
            ? XlwmsInventorySnapshot::query()->where('warehouse_id', $usSm['id'])->orderByDesc('fetched_at')->orderByDesc('id')->first()
            : null;
        $omsSnapshotUnapplied = $latestUsSmSnapshot !== null
            && (bool) ($latestUsSmSnapshot->summary['v2'] ?? false)
            && ! (($latestUsSmSnapshot->summary['us_sm_authoritative_physical_v1'] ?? false) === true)
            && ! in_array($latestUsSmSnapshot->status, ['applied', 'partial_applied'], true);
        $ownWarehouse = (int) ($ownReservation['warehouse_id'] ?? 0);
        $ownOrderId = isset($ownReservation['order_id']) ? (int) $ownReservation['order_id'] : null;
        $ownItems = collect($ownReservation['items'] ?? [])->pluck('quantity', 'product_id');
        $result = [];
        foreach ($ids as $productId) {
            $result[$productId] = $warehouses->map(function (array $warehouse) use ($rows, $productId, $usSm, $providerAvailable, $omsSnapshotUnapplied, $latestUsSmSnapshot, $de, $deProviderAvailable, $ownWarehouse, $ownItems, $ownOrderId, $calc, $recentCommits): array {
                /** @var WarehouseInventory|null $row */
                $row = $rows->get($productId.':'.$warehouse['id']);
                $state = (string) $warehouse['inventory_state'];
                $knownForProduct = $state === 'confirmed' || $row !== null;
                $onHand = $knownForProduct ? (int) ($row?->quantity_on_hand ?? 0) : null;
                $reserved = $knownForProduct ? (int) ($row?->quantity_reserved ?? 0) : null;
                // The order can consume its own verified active reservation.
                // Never credit a different warehouse, product or another order.
                if ($reserved !== null && $ownWarehouse === (int) $warehouse['id']) {
                    $reserved = max(0, $reserved - (int) $ownItems->get($productId, 0));
                }
                $available = $knownForProduct ? ProviderStockAvailability::calculate($onHand, $reserved, null) : null;
                $erpAvailable = $available;
                $stockGateReason = null;
                $isMorePlus = strtoupper((string) $warehouse['code']) === 'US-LA';
                // MorePlus' signed provider stock is the authority for this
                // SKU; a different SKU's failed sync must not poison it.
                if (config('inventory_sku_gate.enabled', false)
                    && $isMorePlus && ($row?->provider_stock_synced_at === null
                    || $row?->provider_available_quantity === null)) {
                    $available = 0;
                } elseif (config('inventory_sku_gate.enabled', false)
                    && $isMorePlus && $available !== null) {
                    $available = $calc->forRow($row, 'US-LA', $ownWarehouse === (int) $warehouse['id'] ? (int) $ownItems->get($productId, 0) : 0, ownOrderId: $ownOrderId, recentCommitOverride: $recentCommits[$row->id] ?? 0);
                }
                if ((strtoupper((string) $warehouse['code']) === 'US-NY' && config('xlwms.us_ny_inventory_physical_apply_enabled', false))
                    || (strtoupper((string) $warehouse['code']) === 'CA' && config('wlwy.ca_inventory_apply_enabled'))) {
                    $confirmed = UsNyStockClock::fresh($row, (string) $warehouse['code']);
                    $available = $confirmed ? $calc->forRow($row, (string) $warehouse['code'], $ownWarehouse === (int) $warehouse['id'] ? (int) $ownItems->get($productId, 0) : 0, ownOrderId: $ownOrderId, recentCommitOverride: $recentCommits[$row->id] ?? 0) : 0;
                    if (!$confirmed) $stockGateReason = 'oms_sku_not_confirmed';
                }
                $isUsSm = $usSm !== null && (int) $warehouse['id'] === (int) $usSm['id'];
                $stockGateReason = ($stockGateReason ?? null) ?: (config('inventory_sku_gate.enabled', false)
                    && $isMorePlus
                    && ($row?->provider_stock_synced_at === null || $row?->provider_available_quantity === null)
                    ? 'provider_sku_not_synced' : null);
                if ($isUsSm && $erpAvailable !== null && $erpAvailable > 0 && $providerAvailable !== null) {
                    if ($omsSnapshotUnapplied) {
                        $stockGateReason = $latestUsSmSnapshot->status === 'blocked'
                            ? 'oms_snapshot_blocked' : 'oms_snapshot_not_applied';
                    } elseif (! array_key_exists((int) $productId, $providerAvailable)) {
                        $stockGateReason = 'oms_sku_not_confirmed';
                    }
                }
                if ($available !== null && $usSm !== null && (int) $warehouse['id'] === (int) $usSm['id']
                    && $providerAvailable !== null) {
                    // Count OMS locked physical stock in QOH, NOT in automatic
                    // fulfillment availability. Conservatively subtract ERP
                    // reservations too: they may cover unrelated reservations.
                    $available = $row ? $calc->forRow($row, 'US-SM', $ownWarehouse === (int) $warehouse['id'] ? (int) $ownItems->get($productId, 0) : 0, (int) ($providerAvailable[(int) $productId] ?? 0), recentCommitOverride: $recentCommits[$row->id] ?? 0) : 0;
                }
                // Financial lot age is not a fulfillment availability gate.

                if ($deProviderAvailable !== null && (int) $warehouse['id'] === (int) $de['id']) {
                    $confirmed = array_key_exists((int) $productId, $deProviderAvailable);
                    $available = $confirmed && $available !== null
                        ? ($row ? $calc->forRow($row, 'DE', $ownWarehouse === (int) $warehouse['id'] ? (int) $ownItems->get($productId, 0) : 0, (int) $deProviderAvailable[(int) $productId], recentCommitOverride: $recentCommits[$row->id] ?? 0) : 0)
                        : 0;
                    if (! $confirmed) $stockGateReason = 'oms_sku_not_confirmed';
                }

                if (($isUsSm || $isMorePlus) && $stockGateReason === null
                    && $erpAvailable !== null && $erpAvailable > 0
                    && $available !== null && $available === 0) {
                    $stockGateReason = $providerAvailable !== null
                        && (int) ($providerAvailable[(int) $productId] ?? 0) === 0
                        ? 'oms_no_available_stock' : 'stock_age_or_reservation_gate';
                }

                if (strtoupper((string)$warehouse['code']) === 'FACTORY' && $row?->factory_native_status === 'held') {
                    $available=0;
                    $stockGateReason='factory_material_scope_unverified';
                }

                return [
                    'warehouse_id' => $warehouse['id'],
                    'warehouse_slug' => $warehouse['slug'],
                    'warehouse_name' => $warehouse['name'],
                    'inventory_state' => $state,
                    'can_auto_allocate' => (bool) $warehouse['can_auto_allocate'],
                    'quantity_on_hand' => $onHand,
                    'quantity_reserved' => $reserved,
                    'quantity_available' => $available,
                    'erp_quantity_available' => $erpAvailable,
                    'stock_gate_reason' => $stockGateReason,
                    // A missing product row does not prove that expected restock is zero.
                    'expected_restock_qty' => $row !== null && $row->expected_restock_qty !== null ? (int) $row->expected_restock_qty : null,
                ];
            })->all();
        }

        return $result;
    }
}
