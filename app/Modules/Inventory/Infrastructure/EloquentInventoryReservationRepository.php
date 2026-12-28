<?php

namespace App\Modules\Inventory\Infrastructure;

use App\Modules\Inventory\Application\Contracts\InventoryReservationRepository;
use App\Modules\Inventory\Application\InventoryStockUnavailable;
use App\Modules\Inventory\Infrastructure\Models\InventoryAdjustment;
use App\Modules\Inventory\Infrastructure\Models\InventoryReservation;
use App\Modules\Inventory\Infrastructure\Models\InventoryReservationItem;
use App\Modules\Inventory\Infrastructure\Models\InventorySyncBatch;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Inventory\Infrastructure\Models\WarehouseInventory;
use App\Modules\Logistics\Application\Xlwms\XlwmsInventoryCoverage;
use App\Modules\Orders\Infrastructure\Models\Order;
use DateTimeInterface;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class EloquentInventoryReservationRepository implements InventoryReservationRepository
{
    public function __construct(private readonly ?XlwmsInventoryCoverage $xlwmsCoverage = null) {}

    public function activeForOrder(int $orderId): ?array
    {
        $reservation = InventoryReservation::query()
            ->where('order_id', $orderId)
            ->where('status', 'reserved')
            ->lockForUpdate()
            ->first();

        return $reservation ? $this->snapshot($reservation->load('items'), true) : null;
    }

    public function reserve(int $orderId, int $warehouseId, string $reservationKey, ?DateTimeInterface $expiresAt, ?int $actorUserId): array
    {
        $order = Order::query()->whereKey($orderId)->lockForUpdate()->first();
        if (! $order || $order->isOperationallyArchived() || $order->order_status?->value !== 'pending_shipment') {
            throw new DomainException('Only pending-shipment orders can reserve inventory.');
        }

        $items = $order->items()->orderBy('id')->get(['product_id', 'quantity']);
        if ($items->isEmpty()) {
            throw new DomainException('Order has no reservable items.');
        }
        if ($items->contains(fn ($item): bool => ! $item->product_id || (int) $item->quantity <= 0)) {
            throw new DomainException('Every order item requires canonical product identity and positive quantity.');
        }

        $required = $items->groupBy('product_id')->map(fn ($rows): int => (int) $rows->sum('quantity'))->sortKeys();
        $expiry = $expiresAt ? Carbon::instance($expiresAt)->utc() : null;
        if ($expiry && $expiry->lte(now()->utc())) {
            throw new DomainException('Reservation expiry must be in the future.');
        }

        $payloadHash = hash('sha256', json_encode([
            'order_id' => $orderId,
            'warehouse_id' => $warehouseId,
            'items' => $required->all(),
            'expires_at' => $expiry?->toIso8601String(),
        ], JSON_THROW_ON_ERROR));

        $sameKey = InventoryReservation::query()->where('reservation_key', $reservationKey)->lockForUpdate()->first();
        if ($sameKey) {
            if (! hash_equals((string) $sameKey->payload_hash, $payloadHash)) {
                throw new DomainException('Reservation key already exists with different payload.');
            }

            return $this->snapshot($sameKey->load('items'), true);
        }

        $active = InventoryReservation::query()->where('order_id', $orderId)->where('status', 'reserved')->lockForUpdate()->first();
        if ($active) {
            if ((int) $active->warehouse_id === $warehouseId && hash_equals((string) $active->payload_hash, $payloadHash)) {
                return $this->snapshot($active->load('items'), true);
            }
            throw new DomainException('Order already has an active inventory reservation.');
        }

        $warehouse = Warehouse::query()->whereKey($warehouseId)->where('is_active', true)->lockForUpdate()->first();
        if (! $warehouse) {
            throw new DomainException('Warehouse is unavailable for reservation.');
        }

        $providerAuthoritative = strtoupper((string) $warehouse->code) === 'US-LA';
        $nyAuthoritative = $warehouse->code === 'US-NY' && config('xlwms.us_ny_inventory_physical_apply_enabled', false);
        $deAuthoritative = $warehouse->code === 'DE' && config('xlwms.de_authoritative_auto_apply_enabled', false);
        // MorePlus signed-stock mirror, not an old CSV full import, owns US-LA quantity.
        $caAuthoritative = $warehouse->code === 'CA' && config('wlwy.ca_inventory_apply_enabled');
        $authoritative = $providerAuthoritative || $deAuthoritative || $nyAuthoritative || $caAuthoritative || InventorySyncBatch::query()
            ->where('warehouse_id', $warehouseId)
            ->where('status', 'confirmed')
            ->where('sync_mode', 'full')
            ->exists();
        if (! $authoritative && config('inventory_sku_gate.enabled', false)) {
            // Never mistake a different SKU's full-import failure for failure
            // of the exact SKU(s) in this order. A provider-owned warehouse
            // still requires its own provider proof below.
            if (strtoupper((string) $warehouse->code) === 'US-SM') {
                $authoritative = app(XlwmsInventoryCoverage::class)
                    ->providerAvailableByProductId((int) $warehouseId) !== null;
            } else {
                $authoritative = WarehouseInventory::query()
                    ->where('warehouse_id', $warehouseId)
                    ->whereIn('product_id', $required->keys()->all())
                    ->count() === $required->count();
            }
        }
        if (! $authoritative) {
            throw new InventoryStockUnavailable(config('inventory_sku_gate.enabled', false)
                ? 'Warehouse has no confirmed inventory authority for the requested SKUs.'
                : 'Warehouse has no confirmed full inventory authority.', 'inventory_authority_unknown');
        }

        $lockedInventory = UsNyStockClock::withEpoch(WarehouseInventory::query())
            ->where('warehouse_id', $warehouseId)
            ->whereIn('product_id', $required->keys()->all())
            ->orderBy('product_id')
            ->lockForUpdate()
            ->get()
            ->keyBy('product_id');

        $xlwmsProviderAvailable = $warehouse->code === 'US-SM' || $deAuthoritative
            ? app(XlwmsInventoryCoverage::class)->providerAvailableByProductId((int) $warehouseId) : null;
        if ($deAuthoritative && $xlwmsProviderAvailable === null) $xlwmsProviderAvailable = [];
        foreach ($required as $productId => $quantity) {
            if ($xlwmsProviderAvailable !== null && ! array_key_exists((int) $productId, $xlwmsProviderAvailable)) {
                throw new InventoryStockUnavailable('OMS inventory SKU not confirmed for '.$warehouse->code.'.', 'oms_sku_not_confirmed', (int) $productId);
            }
            $inventory = $lockedInventory->get($productId);
            if (! $inventory) {
                throw new InventoryStockUnavailable("Inventory row is missing for product {$productId}.", 'inventory_row_missing', (int) $productId);
            }
            $effectiveAvailable = $inventory->factory_native_status === 'held' ? 0 : ProviderStockAvailability::calculate((int) $inventory->quantity_on_hand, (int) $inventory->quantity_reserved, null);
            if ($nyAuthoritative || $caAuthoritative) {
                if (! UsNyStockClock::fresh($inventory, $warehouse->code)) {
                    throw new InventoryStockUnavailable($caAuthoritative ? '加拿大仓该商品库存尚未完成有效 API 校对，请同步后重试。' : '美东仓该商品库存尚未完成有效 API 校对，请同步后重试。', 'oms_sku_not_confirmed', (int) $productId);
                }
                $effectiveAvailable = app(ProviderStockAvailability::class)->forRow($inventory, $warehouse->code);
            }
            if ($providerAuthoritative) {
                if ($inventory->provider_stock_synced_at === null || $inventory->provider_available_quantity === null) {
                    throw new InventoryStockUnavailable('MorePlus SKU requires an authoritative provider inventory sync before ERP reservation.', 'provider_sku_not_synced', (int) $productId);
                }
                // ERP reservations are an internal order ledger; they must never
                // rewrite the provider's reported physical or available quantities.
                $effectiveAvailable = app(ProviderStockAvailability::class)->forRow($inventory, $warehouse->code);
            }
            if ($xlwmsProviderAvailable !== null) {
                // Lock shown by OMS may belong to an OMS-only outgoing order.
                // Do not invent an ERP reservation, and never re-offer it here.
                $effectiveAvailable = app(ProviderStockAvailability::class)->forRow($inventory, $warehouse->code, 0, (int) $xlwmsProviderAvailable[(int) $productId]);
            }
            // Lot age is a financial reconciliation concern, not a reservation gate.
            if ($effectiveAvailable < $quantity) {
                throw new InventoryStockUnavailable($caAuthoritative ? "加拿大仓商品库存不足（商品 ID：{$productId}）。" : ($nyAuthoritative ? "美东仓商品库存不足（商品 ID：{$productId}），请重新选择仓库。" : "Insufficient available inventory for product {$productId}."), 'inventory_insufficient', (int) $productId);
            }
        }

        $reservation = InventoryReservation::query()->create([
            'reservation_key' => $reservationKey,
            'payload_hash' => $payloadHash,
            'order_id' => $orderId,
            'warehouse_id' => $warehouseId,
            'status' => 'reserved',
            'expires_at' => $expiry,
            'created_by' => $actorUserId,
        ]);

        foreach ($required as $productId => $quantity) {
            /** @var WarehouseInventory $inventory */
            $inventory = $lockedInventory->get($productId);
            $before = (int) $inventory->quantity_reserved;
            $inventory->forceFill(['quantity_reserved' => $before + $quantity])->save();
            InventoryReservationItem::query()->create([
                'inventory_reservation_id' => $reservation->id,
                'warehouse_inventory_id' => $inventory->id,
                'product_id' => $productId,
                'quantity' => $quantity,
            ]);
            $this->adjustment($inventory, $actorUserId, $inventory->quantity_on_hand, $inventory->quantity_on_hand, $before, $before + $quantity, 'reservation_reserved');
        }

        return $this->snapshot($reservation->fresh('items'), false);
    }

    public function release(int $reservationId, ?int $actorUserId, string $reason): array
    {
        $reservation = $this->locked($reservationId);
        if ($reservation->status === 'released') {
            return $this->snapshot($reservation, true);
        }
        if ($reservation->status !== 'reserved') {
            throw new DomainException('Only active reservations can be released.');
        }

        $this->assertProviderReleaseSafe($reservation);
        $this->releaseInventory($reservation, $actorUserId, 'reservation_released');
        $reservation->forceFill(['status' => 'released', 'released_at' => now(), 'release_reason' => $reason])->save();

        return $this->snapshot($reservation->fresh('items'), false);
    }

    public function commit(int $reservationId, ?int $actorUserId): array
    {
        $reservation = $this->locked($reservationId);
        if ($reservation->status === 'committed') {
            return $this->snapshot($reservation, true);
        }
        if ($reservation->status !== 'reserved') {
            throw new DomainException('Only active reservations can be committed.');
        }
        if ($reservation->expires_at && $reservation->expires_at->lte(now())) {
            throw new DomainException('Expired reservation cannot be committed.');
        }

        $inventories = $this->lockedInventories($reservation);
        $code = strtoupper((string) Warehouse::query()
            ->whereKey($reservation->warehouse_id)->value('code'));
        $nyAuthoritative = $code === 'US-NY' && config('xlwms.us_ny_inventory_physical_apply_enabled', false);
        $caAuthoritative = $code === 'CA' && config('wlwy.ca_inventory_apply_enabled');
        $providerAuthoritative = $nyAuthoritative || $caAuthoritative || $code === 'US-LA'
            || (config('inventory_sku_gate.enabled', false) && $code === 'US-SM')
            || ($code === 'DE' && config('xlwms.de_authoritative_auto_apply_enabled', false));
        foreach ($reservation->items as $item) {
            /** @var WarehouseInventory $inventory */
            $inventory = $inventories->get($item->warehouse_inventory_id);
            $quantity = (int) $item->quantity;
            $qoh = (int) $inventory->quantity_on_hand;
            $reserved = (int) $inventory->quantity_reserved;
            if ($reserved < $quantity || (!$providerAuthoritative && $qoh < $quantity)) {
                throw new DomainException('Inventory drift blocks reservation commit.');
            }
            $afterQoh = $providerAuthoritative ? $qoh : max(0, $qoh - $quantity);
            // Shipping evidence is not a warehouse physical-count update.
            // For provider-authoritative warehouses, only release the ERP reservation ledger.
            $values = ['quantity_on_hand' => $afterQoh, 'quantity_reserved' => $reserved - $quantity];
            $inventory->forceFill($values)->save();
            $this->adjustment($inventory, $actorUserId, $qoh, $afterQoh, $reserved, $reserved - $quantity, 'reservation_committed');
        }

        $reservation->forceFill(['status' => 'committed', 'committed_at' => now()])->save();

        return $this->snapshot($reservation->fresh('items'), false);
    }

    public function expire(int $reservationId, ?int $actorUserId): array
    {
        $reservation = $this->locked($reservationId);
        if ($reservation->status === 'expired') {
            return $this->snapshot($reservation, true);
        }
        if ($reservation->status !== 'reserved') {
            throw new DomainException('Only active reservations can expire.');
        }
        if (! $reservation->expires_at || $reservation->expires_at->gt(now())) {
            throw new DomainException('Reservation is not due for expiry.');
        }

        $this->assertProviderReleaseSafe($reservation);
        $this->releaseInventory($reservation, $actorUserId, 'reservation_expired');
        $reservation->forceFill(['status' => 'expired', 'expired_at' => now(), 'release_reason' => 'expired'])->save();

        return $this->snapshot($reservation->fresh('items'), false);
    }

    /** Never release a live or ambiguous external dispatch merely because a local hold expires. */
    private function assertProviderReleaseSafe(InventoryReservation $reservation): void
    {
        $code = strtoupper((string) Warehouse::query()->whereKey($reservation->warehouse_id)->value('code'));
        $blocked = false;
        if ($code === 'CA' && Schema::hasTable('wlwy_ca_batch_items')) {
            $blocked = DB::table('wlwy_ca_batch_items')->where('order_id',$reservation->order_id)->where('dry_run',false)
                ->where(function($q) {
                    $q->whereIn('status',['in_flight','uncertain','accepted','confirmed','existing','tracking_staged'])
                        ->orWhere(fn($q) => $q->where('status','exception')->whereNotNull('provider_order_id'));
                })->exists();
        }
        if (in_array($code,['US-NY','DE','US-SM'],true) && Schema::hasTable('xlwms_dispatch_attempts')) {
            $blocked = DB::table('xlwms_dispatch_attempts')->where('order_id',$reservation->order_id)->where('warehouse_id',$reservation->warehouse_id)
                ->whereIn('state',['request_in_flight','oms_create_acknowledged','uncertain_manual_reconcile','oms_create_confirmed'])
                ->where(fn($q) => $q->whereNull('oms_status_code')->orWhere('oms_status_code','!=','4')
                    ->orWhereNull('oms_status_checked_at')->orWhereNotNull('oms_status_failure_code'))->exists();
        }
        if ($code === 'US-LA' && Schema::hasTable('shipout_dispatch_attempts')) {
            $attempt = \App\Modules\Logistics\Application\ShipOut\ShipOutAttemptLedger::active((int)$reservation->order_id)->first();
            if ($attempt && in_array($attempt->status,['in_flight','sent_once','uncertain','acknowledged'],true)) {
                $readback = \App\Modules\Logistics\Application\ShipOut\ShipOutAttemptLedger::latestReadback((int)$reservation->order_id);
                $blocked = !$readback || $readback->state !== 'cancelled' || $readback->reason_code !== null
                    || blank($attempt->provider_order_id) || $readback->provider_order_id !== $attempt->provider_order_id;
            }
        }
        if ($blocked) throw new DomainException('Warehouse dispatch has been submitted or is uncertain; verify provider cancellation before releasing this reservation.');
    }

    private function locked(int $reservationId): InventoryReservation
    {
        // Match the reserve and dispatch-fence lock order; provider submission
        // must not race with manual release or expiry of the same order.
        $orderId = InventoryReservation::query()->whereKey($reservationId)->value('order_id');
        if ($orderId !== null) Order::query()->whereKey($orderId)->lockForUpdate()->first();
        $reservation = InventoryReservation::query()->whereKey($reservationId)->lockForUpdate()->first();
        if (! $reservation) {
            throw new DomainException('Inventory reservation does not exist.');
        }

        return $reservation->load('items');
    }

    private function lockedInventories(InventoryReservation $reservation)
    {
        return WarehouseInventory::query()
            ->whereIn('id', $reservation->items->pluck('warehouse_inventory_id')->all())
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');
    }

    private function releaseInventory(InventoryReservation $reservation, ?int $actorUserId, string $reason): void
    {
        $inventories = $this->lockedInventories($reservation);
        foreach ($reservation->items as $item) {
            /** @var WarehouseInventory $inventory */
            $inventory = $inventories->get($item->warehouse_inventory_id);
            $quantity = (int) $item->quantity;
            $reserved = (int) $inventory->quantity_reserved;
            if ($reserved < $quantity) {
                throw new DomainException('Inventory drift blocks reservation release.');
            }
            $inventory->forceFill(['quantity_reserved' => $reserved - $quantity])->save();
            $this->adjustment($inventory, $actorUserId, $inventory->quantity_on_hand, $inventory->quantity_on_hand, $reserved, $reserved - $quantity, $reason);
        }
    }

    private function adjustment(WarehouseInventory $inventory, ?int $actorUserId, int $qohBefore, int $qohAfter, int $reservedBefore, int $reservedAfter, string $reason): void
    {
        InventoryAdjustment::query()->create([
            'warehouse_id' => $inventory->warehouse_id,
            'product_id' => $inventory->product_id,
            'warehouse_inventory_id' => $inventory->id,
            'quantity_before' => $qohBefore,
            'quantity_after' => $qohAfter,
            'reserved_before' => $reservedBefore,
            'reserved_after' => $reservedAfter,
            'actor_user_id' => $actorUserId,
            'reason' => $reason,
        ]);
    }

    /** @return array<string,mixed> */
    private function snapshot(InventoryReservation $reservation, bool $idempotent): array
    {
        $reservation->loadMissing('items');

        return [
            'id' => (int) $reservation->id,
            'reservation_key' => (string) $reservation->reservation_key,
            'order_id' => (int) $reservation->order_id,
            'warehouse_id' => (int) $reservation->warehouse_id,
            'status' => (string) $reservation->status,
            'expires_at' => $reservation->expires_at?->toIso8601String(),
            'committed_at' => $reservation->committed_at?->toIso8601String(),
            'released_at' => $reservation->released_at?->toIso8601String(),
            'expired_at' => $reservation->expired_at?->toIso8601String(),
            'release_reason' => $reservation->release_reason,
            'items' => $reservation->items->sortBy('product_id')->map(fn ($item): array => [
                'product_id' => (int) $item->product_id,
                'warehouse_inventory_id' => (int) $item->warehouse_inventory_id,
                'quantity' => (int) $item->quantity,
            ])->values()->all(),
            'idempotent' => $idempotent,
        ];
    }
}
