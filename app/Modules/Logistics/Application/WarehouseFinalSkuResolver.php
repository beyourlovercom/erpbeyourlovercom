<?php

namespace App\Modules\Logistics\Application;

use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Logistics\Infrastructure\Models\Shipment;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Orders\Infrastructure\Models\OrderItem;
use App\Modules\Products\Application\OutboundOrderSkuResolver;
use App\Modules\Products\Infrastructure\Models\Product;
use App\Modules\Products\Infrastructure\Models\ProductWarehouseSku;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** One warehouse-specific SKU contract shared by allocation and every outbound path. */
final class WarehouseFinalSkuResolver
{
    public function __construct(private readonly OutboundOrderSkuResolver $legacyCanonicalSkus) {}

    public function mapped(int $productId, int $warehouseId): ?string
    {
        if ($productId < 1 || $warehouseId < 1) {
            return null;
        }

        $mapping = ProductWarehouseSku::query()
            ->where('product_id', $productId)
            ->where('warehouse_id', $warehouseId)
            ->where('is_active', true)
            ->whereNotNull('verified_at')
            ->first();

        $sku = trim((string) $mapping?->sku);

        return $sku !== '' ? $sku : null;
    }

    /**
     * FACTORY (including OUTSOURCE received/fulfilled there) uses the selected
     * active Product OS SKU when no explicit factory override exists. There is
     * no independent warehouse SKU catalog for a future procurement. Never
     * use the caller's old SKU, gift placeholder or another warehouse's alias.
     * Every external warehouse still requires its own verified mapping.
     */
    public function expected(int $productId, int $warehouseId): ?string
    {
        $mapped = $this->mapped($productId, $warehouseId);
        if ($mapped !== null || ! config('warehouse_final_sku.require_verified_mapping')) {
            return $mapped;
        }

        $warehouse = Warehouse::query()->whereKey($warehouseId)->where('is_active', true)->first();
        if (strtoupper(trim((string) $warehouse?->code)) !== 'FACTORY') {
            return null;
        }

        $sku = trim((string) Product::query()->whereKey($productId)->where('is_active', true)->value('sku'));

        return $sku !== '' && strcasecmp($sku, 'gift') !== 0 ? $sku : null;
    }

    public function resolve(int $productId, string $warehouseCode, string $fallbackSku): string
    {
        $code = strtoupper(trim($warehouseCode));
        $warehouse = Warehouse::query()->whereRaw('UPPER(code) = ?', [$code])->first();
        abort_unless($warehouse, 422, "找不到发货仓 {$warehouseCode}");

        $mapped = $this->expected($productId, (int) $warehouse->getKey());
        if ($mapped !== null) {
            return $mapped;
        }

        abort_if((bool) config('warehouse_final_sku.require_verified_mapping'), 422,
            "产品 #{$productId} 在 {$code} 仓库没有已校验的最终 SKU 映射，禁止发货");

        return trim($fallbackSku);
    }

    /** @return list<string> */
    public function blockers(Order $order): array
    {
        $order->loadMissing(['shipment', 'items']);
        if (! $order->shipment) {
            return ['缺少实际发货仓'];
        }

        $blockers = [];
        foreach ($order->items as $item) {
            try {
                $this->forShipment($order->shipment, $item);
            } catch (HttpExceptionInterface $exception) {
                if ($exception->getStatusCode() !== 422) {
                    throw $exception;
                }
                $message = $exception->getMessage();
                $blockers[] = str_starts_with($message, '产品 ') ? $message : $item->sku.'：'.$message;
            }
        }

        return $blockers;
    }

    /**
     * Resolve the physical SKU from the current product and actual warehouse.
     * final_sku is a materialized snapshot, not a prerequisite for dispatch.
     * This read path never writes an order or changes source identity.
     */
    public function forShipment(Shipment $shipment, OrderItem $item, bool $legacyCanonical = false): string
    {
        $final = trim((string) $item->final_sku);
        if ((bool) config('warehouse_final_sku.require_verified_mapping')) {
            $warehouseId = (int) $shipment->warehouse_id;
            $productId = (int) $item->product_id;
            $mapped = $this->expected($productId, $warehouseId);
            if ($mapped === null || strcasecmp($mapped, 'gift') === 0) {
                $warehouse = Warehouse::query()->find($warehouseId);
                $product = Product::query()->find($productId);
                $warehouseName = strtoupper((string) $warehouse?->code) === 'FACTORY' ? '中国工厂' : ($warehouse?->name ?: '当前发货仓');
                $sku = $product?->sku ?: $item->sku;
                $reason = match (true) {
                    $product === null => '未关联有效 ERP 产品，请在订单中核对产品 SKU。',
                    strtoupper((string) $warehouse?->code) === 'FACTORY' && ! $product->is_active => 'ERP 产品已停用，请在产品管理中核实并启用后重试。',
                    ! $warehouse || ! $warehouse->is_active => '发货仓不存在或已停用，请核实分仓。',
                    default => '缺少已核实的发货 SKU，请在 SKU 映射中心核对该仓库的 SKU 后重试。',
                };
                abort(422, "产品 {$sku}（{$warehouseName}）：{$reason}");
            }

            // A stored alias from a previous allocation is never authoritative
            // over the verified mapping of the actual current warehouse.
            return $mapped;
        }

        $legacy = trim((string) ($item->resolved_fulfillment_sku ?: $item->sku));
        $sku = $final !== '' ? $final : $legacy;
        abort_if($sku === '' || strcasecmp($sku, 'gift') === 0, 422, '订单最终发货 SKU 缺失，禁止发货');

        if ($final === '' && $legacyCanonical) {
            return $this->legacyCanonicalSkus->canonical($sku, (int) $item->product_id);
        }

        return $sku;
    }
}
