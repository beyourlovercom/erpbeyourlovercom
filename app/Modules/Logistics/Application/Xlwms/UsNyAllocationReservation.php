<?php

namespace App\Modules\Logistics\Application\Xlwms;

use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Inventory\Application\Contracts\InventoryReservationRepository;
use App\Modules\Inventory\Application\InventoryStockUnavailable;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Inventory\Infrastructure\Models\WarehouseInventory;
use App\Modules\Inventory\Infrastructure\UsNyStockClock;
use App\Modules\Inventory\Infrastructure\ProviderStockAvailability;
use DomainException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;

/** Called inside the shipment/allocation transaction after final SKU materialization. */
final class UsNyAllocationReservation
{
    public function __construct(private readonly InventoryReservationRepository $reservations, private readonly AuditRecorder $audit) {}

    public function sync(Model $order, int $warehouseId, ?Authenticatable $actor, string $warehouseCode = 'US-NY', bool $allowUnreservedAllocation = false): void
    {
        $ny = (int) Warehouse::query()->where('code', $warehouseCode)->value('id');
        if (! $ny) {
            return;
        }
        $active = $this->reservations->activeForOrder((int) $order->id);
        $targetNy = $warehouseId === $ny;
        if (! $targetNy && (! $active || (int) $active['warehouse_id'] !== $ny)) {
            return;
        }
        $actorId = $actor ? (int) $actor->getAuthIdentifier() : null;
        if ($active) {
            $actual = $order->items()->get(['product_id', 'quantity'])->groupBy('product_id')
                ->map(fn ($items) => (int) $items->sum('quantity'))->sortKeys()->all();
            $prior = collect($active['items'])->pluck('quantity', 'product_id')->sortKeys()->all();
            if ($targetNy && (int) $active['warehouse_id'] === $ny && $actual === $prior) {
                return;
            }
            $result = $this->reservations->release((int) $active['id'], $actorId, ($warehouseCode === 'CA' ? 'ca_allocation_changed' : 'us_ny_allocation_changed'));
            $this->record($actor, 'inventory.reservation.released', $result, $warehouseCode);
        }
        if (! $targetNy) {
            return;
        }
        try {
            $result = DB::transaction(fn () => $this->reservations->reserve((int) $order->id, $ny, ($warehouseCode === 'CA' ? 'ca-alloc-' : 'ny-alloc-').$order->id.'-'.Str::uuid(), null, $actorId));
            $this->record($actor, 'inventory.reservation.reserved', $result, $warehouseCode);
        } catch (InventoryStockUnavailable $error) {
            if (! $allowUnreservedAllocation || ! $actor) {
                abort(409, $error->getMessage());
            }
            $this->audit->record(AuditActor::user($actor, AuditSource::Web),
                'inventory.reservation.deferred_for_manual_allocation', get_class($order), $order->id,
                after: ['warehouse_code' => $warehouseCode, 'product_id' => $error->productId,
                    'reason_code' => $error->reason, 'reservation_created' => false],
                reason: 'manual_allocation_stock_advisory');
        } catch (DomainException $error) {
            abort(409, $error->getMessage());
        }
    }

    public function commit(Model $order, int $warehouseId, ?Authenticatable $actor, string $warehouseCode = 'US-NY'): void
    {
        $ny = (int) Warehouse::query()->where('code', $warehouseCode)->value('id');
        if (! $ny || $warehouseId !== $ny) {
            return;
        }
        $active = $this->reservations->activeForOrder((int) $order->id);
        if (! $active || (int) $active['warehouse_id'] !== $ny) {
            return;
        } // pre-cutover legacy shipments
        $result = $this->reservations->commit((int) $active['id'], $actor ? (int) $actor->getAuthIdentifier() : null);
        $this->record($actor, 'inventory.reservation.committed', $result, $warehouseCode);
    }

    /** The order may consume its own hold, never another order's reserved stock. */
    public function dispatchBlockers(Model $order, string $warehouseCode = 'US-NY'): array
    {
        return array_values(array_unique(array_column($this->dispatchBlockerDetails($order, $warehouseCode), 'code')));
    }

    /** Per-SKU diagnostic using the same inventory evidence as the dispatch gate. */
    public function dispatchBlockerDetails(Model $order, string $warehouseCode = 'US-NY'): array
    {
        $ny = (int) Warehouse::query()->where('code', $warehouseCode)->value('id');
        $active = $this->reservations->activeForOrder((int) $order->id);
        $own = $active && (int) $active['warehouse_id'] === $ny
            ? collect($active['items'])->pluck('quantity', 'product_id') : collect();
        $required = $order->items()->get(['product_id', 'quantity', 'sku', 'final_sku'])->groupBy('product_id');
        $blockers = [];
        foreach ($required as $pid => $items) {
            $qty = (int) $items->sum('quantity');
            $sku = (string) ($items->first()->final_sku ?: $items->first()->sku);
            $stock = UsNyStockClock::withEpoch(WarehouseInventory::query())
                ->where('warehouse_id', $ny)->where('product_id', $pid)->first();
            if (! UsNyStockClock::fresh($stock, $warehouseCode)) {
                $blockers[] = ['code' => $warehouseCode === 'CA' ? 'CA_OMS_SKU_NOT_FRESH' : 'US_NY_OMS_SKU_NOT_FRESH',
                    'sku' => $sku, 'required' => $qty, 'available' => null];

                continue;
            }
            $available = app(ProviderStockAvailability::class)->forRow($stock, $warehouseCode, (int) $own->get($pid, 0), ownOrderId: (int)$order->id);
            if ($qty < 1 || $available < $qty) {
                $blockers[] = ['code' => $warehouseCode === 'CA' ? 'CA_STOCK_RESERVED_OR_INSUFFICIENT' : 'US_NY_STOCK_RESERVED_OR_INSUFFICIENT',
                    'sku' => $sku, 'required' => $qty, 'available' => $available];
            }
        }

        return $blockers;
    }

    private function record(?Authenticatable $actor, string $action, array $result, string $warehouseCode): void
    {
        if ($result['idempotent'] ?? false) {
            return;
        }
        $this->audit->record($actor ? AuditActor::user($actor, AuditSource::InternalSystem) : AuditActor::system(AuditSource::InternalSystem),
            $action, 'inventory_reservation', $result['id'], after: $result, reason: $warehouseCode === 'CA' ? 'ca_allocation_reservation' : 'us_ny_allocation_reservation');
    }
}
