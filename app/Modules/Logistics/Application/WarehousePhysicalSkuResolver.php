<?php

namespace App\Modules\Logistics\Application;

use App\Modules\Orders\Infrastructure\Models\OrderItem;
use App\Modules\Products\Application\OutboundOrderSkuResolver;
use App\Modules\Products\Application\SkuMatchKey;
use App\Modules\Products\Application\VerifiedOmsProductIdentityResolver;
use App\Modules\Products\Infrastructure\Models\ProductSkuAlias;
use App\Modules\Products\Infrastructure\Models\Product;

/**
 * Resolve the physical SKU before an order enters warehouse fulfillment.
 * Never infer an OMS SKU from a shared product ID alone.
 */
final class WarehousePhysicalSkuResolver
{
    private ?array $morePlusSnapshot = null;

    public function __construct(
        private readonly GiftSkuResolutionService $gifts,
        private readonly MorePlusPhysicalStockReader $morePlus,
        private readonly VerifiedOmsProductIdentityResolver $identity,
        private readonly OutboundOrderSkuResolver $outboundSkus,
        private readonly WarehouseFinalSkuResolver $finalSkus,
    ) {}

    /** @return array<string,mixed> */
    public function resolve(OrderItem $item, string $warehouseCode, ?int $giftMappingId, bool $allowManualGiftStockException = false, ?int $replacementProductId = null): array
    {
        $sourceSku = trim((string) ($item->source_sku ?: $item->sku));
        $sourceProductId = $item->fulfillmentSourceProductId();
        abort_if($sourceSku === '', 422, '原订单缺少 SKU，请先补齐原始商品信息');
        abort_if($sourceProductId === null && $replacementProductId === null, 422, '原 SKU 未关联商品档案，请选择实际发货商品');

        $gift = $this->gifts->resolve($item, $warehouseCode, $giftMappingId, $allowManualGiftStockException);
        $targetId = (int) ($gift['resolved_product_id'] ?? $sourceProductId);
        $targetSku = trim((string) ($gift['resolved_fulfillment_sku'] ?? $sourceSku));
        $replacement = null;
        if ($replacementProductId !== null) {
            abort_unless($allowManualGiftStockException && $gift === null && strcasecmp($sourceSku, 'gift') !== 0, 422, '礼品须使用原有礼品映射');
            $replacement = Product::query()->find($replacementProductId);
            abort_unless($replacement && filled($replacement->sku) && strcasecmp(trim($replacement->sku), 'gift') !== 0, 422, '替换商品不存在或缺少有效 SKU');
            $targetId = (int) $replacement->id;
            $targetSku = trim($replacement->sku);
        }

        $targetSku = $this->finalSkus->resolveForAllocation($targetId, $warehouseCode, $targetSku, $allowManualGiftStockException);

        if (strtoupper($warehouseCode) === 'US-LA' && config('shipout.production_read_enabled', false)) {
            try {
                [$targetId, $targetSku] = $this->morePlusPhysical($replacement ? (string) $replacement->sku : $sourceSku, $targetId, $targetSku, (int) $item->quantity, $gift !== null, $allowManualGiftStockException);
            } catch (\Exception $exception) {
                if (! $allowManualGiftStockException) throw $exception;
                // OMS read failure is advisory during an explicit manual allocation.
                report($exception);
            }
        }

        return [
            'source_sku' => $sourceSku,
            'source_product_id' => $sourceProductId,
            'source_product_summary' => $item->source_product_summary ?: $item->product_summary,
            'gift_mapping_id' => $gift['gift_mapping_id'] ?? null,
            'manual_gift_stock_exception' => $gift['manual_gift_stock_exception'] ?? null,
            'resolved_product_id' => $targetId,
            'resolved_fulfillment_sku' => $targetSku,
            'resolved_product_summary' => $replacement?->name ?? $gift['resolved_product_summary'] ?? null,
        ];
    }

    /** @return array{int,string} */
    private function morePlusPhysical(string $sourceSku, int $productId, string $selectedSku, int $quantity, bool $gift, bool $manualAllocation): array
    {
        $snapshot = $this->morePlusSnapshot ??= $this->morePlus->snapshot();
        if ((string) ($snapshot['warehouse_id'] ?? '') !== trim((string) config('shipout.production_warehouse_id'))) {
            abort_unless($manualAllocation, 422, 'MorePlus 仓库库存身份不匹配');
            return [$productId, $selectedSku];
        }
        $options = [];
        $mapping = $manualAllocation && config('warehouse_final_sku.require_verified_mapping')
            ? ($this->finalSkus->mapped($productId, (int) \App\Modules\Inventory\Infrastructure\Models\Warehouse::query()->where('code', 'US-LA')->value('id')) ?? '')
            : $this->finalSkus->resolve($productId, 'US-LA', '');
        foreach ($snapshot['stock_rows'] ?? [] as $row) {
            if (! is_array($row) || ! ($row['in_product_catalog'] ?? false)
                || (string) ($row['product_status'] ?? '') !== '1') {
                continue;
            }
            $candidateSku = trim((string) ($row['provider_sku'] ?? ''));
            $verified = $this->identity->resolve($candidateSku);
            $verifiedIdentity = ($row['sku_alias_status'] ?? '') === 'verified'
                && ($verified['status'] ?? '') === 'resolved'
                && (int) ($verified['product_id'] ?? 0) === $productId;
            if (! $verifiedIdentity && ($mapping === '' || strcasecmp($candidateSku, $mapping) !== 0)) {
                continue;
            }
            if (! is_int($row['available_quantity'] ?? null) && ! $manualAllocation) {
                continue;
            }
            $options[] = ['sku' => $candidateSku, 'available' => $row['available_quantity'] ?? null];
        }
        $exact = array_values(array_filter($options, fn (array $candidate): bool => strcasecmp($candidate['sku'], $selectedSku) === 0
        ));
        if (count($exact) > 1) {
            abort(422, 'MorePlus 实际 SKU 存在重复记录，禁止推仓');
        }
        if ($exact !== []) {
            $selected = $exact[0];
        } else {
            if ($gift && $manualAllocation) return [$productId, $selectedSku];
            abort_if($gift, 422, "已选礼品 {$selectedSku} 不存在于 MorePlus 的有效库存与商品目录");
            $approved = array_values(array_filter($options, fn (array $candidate): bool => $this->approvedAlias($sourceSku, $candidate['sku'], $productId)
            ));
            if ($manualAllocation && count($approved) !== 1) return [$productId, $selectedSku];
            abort_if(count($approved) !== 1, 422, count($approved) > 1
                ? "MorePlus 商品 {$sourceSku} 存在多个已批准发货 SKU，需人工确认"
                : "MorePlus 商品 {$sourceSku} 没有已验证的实际 SKU 映射");
            $selected = $approved[0];
        }
        abort_if(! $manualAllocation && ($quantity < 1 || $selected['available'] < $quantity), 422, "MorePlus SKU {$selected['sku']} 库存不足");

        return [$productId, $selected['sku']];
    }

    private function approvedAlias(string $sourceSku, string $candidate, int $productId): bool
    {
        // A registered active ERP alias may use its own canonical Product SKU
        // only when that exact SKU is independently verified in the MorePlus
        // provider catalog and actual available stock above.
        if (strcasecmp($candidate, $this->outboundSkus->canonical($sourceSku, $productId)) === 0) {
            return true;
        }
        $key = SkuMatchKey::compute($candidate);
        $alias = $key ? ProductSkuAlias::query()
            ->where('product_id', $productId)->where('match_key', $key)
            ->where('is_active', true)->whereNotNull('oms_verified_at')
            ->whereNotNull('oms_dispatch_approved_at')
            ->whereNotNull('oms_identity_evidence')->first() : null;
        if ($alias && trim((string) $alias->oms_identity_evidence) !== ''
            && strcasecmp((string) $alias->oms_dispatch_canonical_sku, $sourceSku) === 0) {
            return true;
        }

        // Legacy exact pairs were individually approved; no wildcard inference.
        foreach (explode(',', (string) config('shipout.production_verified_alias_pairs', '')) as $pair) {
            $parts = array_map('trim', explode('=>', $pair, 2));
            if (count($parts) === 2 && strcasecmp($parts[0], $sourceSku) === 0
                && strcasecmp($parts[1], $candidate) === 0) {
                return true;
            }
        }

        return false;
    }
}
