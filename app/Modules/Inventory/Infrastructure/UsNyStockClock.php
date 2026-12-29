<?php

namespace App\Modules\Inventory\Infrastructure;

use App\Modules\Inventory\Infrastructure\Models\WarehouseInventory;
use Closure;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** MySQL TIMESTAMP is session-zone dependent; compare absolute epoch seconds. */
final class UsNyStockClock
{
    public static function utc(Closure $work): mixed
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            return $work();
        }
        $original = (string) DB::scalar('SELECT @@session.time_zone');
        DB::statement("SET time_zone = '+00:00'");
        try {
            return $work();
        } finally {
            DB::statement('SET time_zone = ?', [$original]);
        }
    }

    /** Stamp only the verified provider observation, never a quantity or historical updated_at.
     * MySQL TIMESTAMP converts wall time using its session zone; pin that single
     * write to UTC so absolute freshness remains valid even on PST hosts.
     */
    public static function stamp(WarehouseInventory $stock, ?DateTimeInterface $observedAt): void
    {
        self::utc(fn () => DB::table($stock->getTable())->where('id', $stock->getKey())
            ->update(['provider_stock_synced_at' => $observedAt ? CarbonImmutable::instance($observedAt)->utc()->toDateTimeString() : null,
                'provider_stock_state' => 'verified']));
    }

    public static function withEpoch(Builder $query, array $columns = ['warehouse_inventory.*']): Builder
    {
        $query->select($columns);
        if ($query->getModel()->getConnection()->getDriverName() === 'mysql') {
            $query->selectRaw('UNIX_TIMESTAMP(warehouse_inventory.provider_stock_synced_at) AS ny_stock_epoch');
        }

        return $query;
    }

    /** UI dates use the same absolute observation as allocation, never the session wall time. */
    public static function iso8601(WarehouseInventory $stock): ?string
    {
        if ($stock->getConnection()->getDriverName() !== 'mysql') {
            return $stock->provider_stock_synced_at?->utc()->toIso8601String();
        }
        $epoch = $stock->getAttribute('ny_stock_epoch');
        return is_numeric($epoch) ? CarbonImmutable::createFromTimestampUTC((int) $epoch)->toIso8601String() : null;
    }

    /** Informational only. Never use to decide allocation, recommendation or dispatch. */
    public static function fresh(?WarehouseInventory $stock, string $warehouseCode = 'US-NY'): bool
    {
        if (! $stock || $stock->provider_available_quantity === null) {
            return false;
        }
        $epoch = $stock->getConnection()->getDriverName() === 'mysql'
            ? $stock->getAttribute('ny_stock_epoch')
            : $stock->provider_stock_synced_at?->getTimestamp();
        if ($epoch === null || ! is_numeric($epoch)) {
            return false;
        }
        $age = now()->getTimestamp() - (int) $epoch;

        // CA02 has an Owner-approved daily mirror plus one hour of scheduler grace.
        // All other warehouses retain the existing two-hour proof window.
        $maxAge = strtoupper($warehouseCode) === 'CA' ? 25 * 3600 : 7200;

        return $age >= 0 && $age <= $maxAge;
    }
}
