<?php

namespace App\Modules\Logistics\Application\OverseaFiles;

use App\Modules\Orders\Application\OrderSourceType;
use App\Modules\Orders\Infrastructure\Models\Order;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class WarehouseOrderReference
{
    public function warehouse(Order $order): string
    {
        return $this->resolve($order, false);
    }

    public function canada(Order $order): string
    {
        return $this->resolve($order, true);
    }

    public function reserveWarehouse(Order $order, ?string $expected = null): string
    {
        return $this->reserve($order, false, $expected);
    }

    public function reserveCanada(Order $order, ?string $expected = null): string
    {
        return $this->reserve($order, true, $expected);
    }

    private function candidate(Order $order, bool $canada): string
    {
        $raw = trim((string) $order->erp_order_id);
        if ($order->fulfillment_parent_id !== null
            && preg_match('/-R[1-9][0-9]*$/iD', $raw, $suffix)
            && $order->fulfillmentParent !== null
            && strcasecmp($raw, $order->fulfillmentParent->erp_order_id.$suffix[0]) === 0) {
            return $this->candidate($order->fulfillmentParent, $canada).strtoupper($suffix[0]);
        }
        try {
            [$prefix, $number, $suffix] = $this->parts($order);

            return $prefix.$number.($canada ? '' : '-007').$suffix;
        } catch (DomainException) {
            return $raw;
        }
    }

    /** No credentials are persisted: account identity is hashed. */
    private function scope(Order $order, bool $canada): array
    {
        $shipment = $order->shipment;
        $id = (int) ($shipment?->warehouse_id ?? 0);
        $code = strtoupper((string) $shipment?->warehouse?->code);
        $carrier = strtoupper((string) $shipment?->carrier);
        if ($canada) {
            $provider = 'wlwy';
            $account = (string) config('wlwy.ca_customer_code');
        } elseif ($code === 'US-LA') {
            $provider = 'shipout';
            $account = (string) config('shipout.production_client_org_id').'|'.(string) config('shipout.production_warehouse_id');
        } elseif ($code === 'FACTORY' && $carrier === '4PX') {
            $provider = 'speeda';
            $account = (string) (config('speeda_outbound.customer_id') ?: config('speeda_outbound.username'));
        } else {
            $provider = $code === 'FACTORY' ? 'domestic-'.$carrier : 'xlwms-file';
            $account = '';
        }
        if ($id && Schema::hasTable('warehouse_openapi_connections')) {
            $connections = DB::table('warehouse_openapi_connections')->where('warehouse_id', $id)
                ->orderBy('id')->get(['id', 'provider', 'oms_warehouse_code']);
            $account .= '|'.$connections->toJson();
        }
        $connection = hash('sha256', $account);

        return [$provider, $id, $connection, hash('sha256', $provider.'|'.$id.'|'.$connection), $code];
    }

    private function key(string $reference): string
    {
        return hash('sha256', mb_strtoupper(preg_replace('/\s+/u', '', trim($reference)) ?? $reference));
    }

    private function wireCompatible(string $reference, string $provider, string $code): bool
    {
        return match ($provider) {
            'shipout' => preg_match('/^[A-Za-z0-9._-]{1,60}$/D', $reference) === 1,
            'speeda' => preg_match('/^[A-Za-z0-9-]{4,80}$/D', $reference) === 1,
            'wlwy' => strlen($reference) > 0 && strlen($reference) <= 50 && ! preg_match('/[\x00-\x1f\x7f]/', $reference),
            default => in_array($code, ['US-SM', 'US-3SM'], true)
                ? preg_match('/^[A-Za-z0-9_-]{6,100}$/D', $reference) === 1
                : strlen($reference) > 0 && strlen($reference) <= 100 && ! preg_match('/[\x00-\x1f\x7f]/', $reference),
        };
    }

    private function historical(Order $order, string $provider): ?string
    {
        if (! $order->getKey()) {
            return null;
        }
        $refs = match ($provider) {
            'shipout' => DB::table('shipout_dispatch_attempts')->where('order_id', $order->id)
                ->whereNull('retry_of_attempt_id')->pluck('order_no')->all(),
            'wlwy' => DB::table('wlwy_ca_batch_items')->where('order_id', $order->id)
                ->where('dry_run', false)->pluck('reference')->all(),
            default => [],
        };
        $refs = array_values(array_unique($refs));
        if (count($refs) > 1) {
            throw new DomainException('仓库历史参考号冲突，请单独核对原始仓库回执，禁止重复提交。');
        }

        return $refs[0] ?? null;
    }

    private function occupied(Order $order, string $provider, string $scope, string $reference): bool
    {
        if (DB::table('warehouse_order_references')->where('scope_key', $scope)
            ->where('normalized_key', $this->key($reference))->where('order_id', '!=', $order->id)->exists()) {
            return true;
        }

        return $this->historicallyOccupied($order, $provider, $reference);
    }

    private function historicallyOccupied(Order $order, string $provider, string $reference): bool
    {
        // Existing provider ledgers predate this mapping. Never reuse a
        // possibly submitted identity, even when connection has changed.
        $normalized = mb_strtoupper(preg_replace('/\s+/u', '', trim($reference)) ?? $reference);

        return match ($provider) {
            'shipout' => DB::table('shipout_dispatch_attempts')->where('order_id', '!=', $order->id)
                ->whereRaw("UPPER(REPLACE(TRIM(order_no), ' ', '')) = ?", [$normalized])->exists(),
            'wlwy' => DB::table('wlwy_ca_batch_items')->where('order_id', '!=', $order->id)->where('dry_run', false)
                ->whereRaw("UPPER(REPLACE(TRIM(reference), ' ', '')) = ?", [$normalized])->exists(),
            default => false,
        };
    }

    private function resolve(Order $order, bool $canada): string
    {
        [$provider, $warehouse, $connection, $scope, $code] = $this->scope($order, $canada);
        $raw = $this->candidate($order, $canada);
        if (! $order->getKey() || ! $warehouse) {
            if ($raw === '') {
                throw new DomainException('订单缺少参考号及仓库身份。');
            }

            return $raw;
        }
        $stored = DB::table('warehouse_order_references')->where('scope_key', $scope)
            ->where('order_id', $order->id)->value('reference');
        $otherScopes = DB::table('warehouse_order_references')->where('order_id', $order->id)
            ->where('provider', $provider)->where('warehouse_id', $warehouse)
            ->where('scope_key', '!=', $scope)->pluck('reference')->unique()->all();
        $history = $this->historical($order, $provider);
        if ($stored === null && $otherScopes !== []) {
            if (count($otherScopes) !== 1 || ($history !== null && $history !== $otherScopes[0])) {
                throw new DomainException('仓库连接变更，参考号存在历史冲突，请核对原始回执。');
            }
            $history = $otherScopes[0];
        }
        if ($stored !== null || $history !== null) {
            $reference = $stored ?? $history;
            if (($history !== null && $reference !== $history) || $this->occupied($order, $provider, $scope, $reference)) {
                throw new DomainException('仓库历史参考号冲突，请单独核对原始仓库回执，禁止重复提交。');
            }

            return $reference;
        }

        // Existing canonical projections may collide (e.g. two stores ending
        // in the same c123). Keep legacy values only when unique in this scope.
        if ($this->historicallyOccupied($order, $provider, $raw)) {
            throw new DomainException('仓库历史参考号已由另一订单占用，请核对原始回执。');
        }
        $candidateCollision = false;
        if ($this->wireCompatible($raw, $provider, $code)) {
            $query = Order::withTrashed()->whereKeyNot($order->id)
                ->where(fn ($q) => $q->whereHas('shipment', fn ($ship) => $ship->where('warehouse_id', $warehouse))
                    ->orWhereHas('shipmentAttempts', fn ($attempt) => $attempt->where('warehouse_id', $warehouse)));
            if (preg_match('/[0-9]+/', $raw, $digits)) {
                // A legacy projection cannot alter its numeric order component.
                $query->where('erp_order_id', 'like', '%'.$digits[0].'%');
            } else {
                $normalized = mb_strtoupper(preg_replace('/\s+/u', '', $raw) ?? $raw);
                $query->whereRaw("UPPER(REPLACE(TRIM(erp_order_id), ' ', '')) = ?", [$normalized]);
            }
            $candidateCollision = $query->with('fulfillmentParent')->get(['id', 'erp_order_id', 'source_type', 'fulfillment_parent_id'])
                ->contains(fn (Order $other) => $this->key($this->candidate($other, $canada)) === $this->key($raw));
        }
        if ($this->wireCompatible($raw, $provider, $code)
            && ! preg_match('/^BYL-ERP-/i', $raw)
            && ! $candidateCollision && ! $this->occupied($order, $provider, $scope, $raw)) {
            return $raw;
        }
        $fallback = 'BYL-ERP-'.$order->id;
        if ($this->occupied($order, $provider, $scope, $fallback)) {
            $fallback .= '-'.substr(hash('sha256', $scope.'|'.$order->id), 0, 12);
        }
        if ($this->occupied($order, $provider, $scope, $fallback)) {
            throw new DomainException('仓库参考号已被使用，请人工核对。');
        }
        // A previously shipped record without an authoritative customer
        // reference must not acquire a new identity merely on a readback.
        if ($order->shipment?->shipped_at !== null || filled($order->shipment?->tracking_number)
            || DB::table('warehouse_dispatch_states')->where('order_id', $order->id)
                ->where('warehouse_id', $warehouse)->exists()
            || $this->hasHistoricalExport($order)
            || $order->shipmentAttempts()->where('warehouse_id', $warehouse)->exists()) {
            throw new DomainException('已有物流或导出记录，参考号缺少历史凭据，请人工核对，禁止重复提交。');
        }

        return $fallback;
    }

    private function hasHistoricalExport(Order $order, bool $usSmOnly = false): bool
    {
        $query = DB::table('audit_records')->where('entity_type', Order::class)
            ->where('entity_id', (string) $order->id)->where('action', 'order.dispatch_export_result')
            ->where('after->outcome', 'generated');
        if ($usSmOnly) {
            $query->whereIn('after->route', ['logistics.xlwms.manual.export', 'logistics.oversea.export']);
        }

        return $query->exists();
    }

    private function reserve(Order $order, bool $canada, ?string $expected): string
    {
        return DB::transaction(function () use ($order, $canada, $expected): string {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
            [$provider, $warehouse, $connection, $scope, $code] = $this->scope($locked, $canada);
            if (! $warehouse) {
                throw new DomainException('订单没有发货仓库。');
            }
            // Pre-V2 US-SM files used random references not stored in a ledger.
            // An old generated file may already be imported. Never guess a new
            // identity in that case; operator must reconcile the existing OMS draft.
            if (in_array($code, ['US-SM', 'US-3SM'], true)
                && ! DB::table('warehouse_order_references')->where('order_id', $locked->id)
                    ->where('provider', $provider)->where('warehouse_id', $warehouse)->exists()
                && $this->hasHistoricalExport($locked, true)) {
                throw new DomainException('世迈历史导出参考号未登记，须先核对已有 OMS 草稿，禁止重复生成。');
            }
            $reference = $this->resolve($locked, $canada);
            if ($expected !== null && $reference !== $expected) {
                throw new DomainException('仓库参考号已变化，请重新预检此订单。');
            }
            DB::table('warehouse_order_references')->insertOrIgnore([
                'order_id' => $locked->id, 'provider' => $provider, 'warehouse_id' => $warehouse,
                'connection_key' => $connection, 'scope_key' => $scope, 'reference' => $reference,
                'normalized_key' => $this->key($reference), 'created_at' => now(),
            ]);
            $frozen = DB::table('warehouse_order_references')->where('scope_key', $scope)
                ->where('order_id', $locked->id)->value('reference');
            if ($frozen !== $reference) {
                throw new DomainException('仓库参考号存在并发冲突，请重新预检此订单。');
            }

            return $frozen;
        }, 3);
    }

    /** @return array{0:string,1:string,2:string} */
    private function parts(Order $order): array
    {
        $erp = trim((string) $order->erp_order_id);
        if (preg_match('/^(C|K|KOL)(\d+)-007([A-Z](?:-(?:[2-9]|[1-9][0-9]))?)?$/iD', $erp, $canonical) === 1) {
            return [strtoupper($canonical[1]), $canonical[2], strtoupper($canonical[3] ?? '')];
        }
        // A persisted collaboration identity remains valid after partner prefix changes.
        // Derived split orders inherit the source from their fulfillment parent.
        if (preg_match('/^([A-Z]{2,8})([0-9]{5,}(?:-[0-9]+)?)-007([A-Z](?:-(?:[2-9]|[1-9][0-9]))?)?$/iD', $erp, $collaboration) === 1
            && ($order->source_type === OrderSourceType::Collaboration
                || ($order->fulfillment_parent_id !== null
                    && $order->fulfillmentParent?->source_type === OrderSourceType::Collaboration))) {
            return [strtoupper($collaboration[1]), $collaboration[2], strtoupper($collaboration[3] ?? '')];
        }
        if (preg_match('/-(c|k)(\d+)([A-Z](?:-(?:[2-9]|[1-9][0-9]))?)?$/i', $erp, $matches) !== 1) {
            throw new DomainException("订单 {$erp} 无法生成海外仓客户参考号");
        }

        return [strtolower($matches[1]) === 'k' ? 'KOL' : 'C', $matches[2], strtoupper((string) ($matches[3] ?? ''))];
    }
}
