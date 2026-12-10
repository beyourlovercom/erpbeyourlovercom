<?php

namespace App\Modules\Sync\Application;

use DomainException;
use Illuminate\Database\Eloquent\Model;

final class WooCompositeTrackingBindings
{
    /** Optional enrichment only. A real package never requires a Woo product line. */
    public static function optionalForPackage(Model $order, Model $root): array
    {
        try {
            return self::forPackage($order, $root);
        } catch (DomainException) {
            return [];
        }
    }

    /** @return list<array{id:int,quantity:int}> */
    public static function forPackage(Model $order, Model $root): array
    {
        $root->loadMissing('items');
        $order->loadMissing('items');
        $bindings = [];
        $orderLevel = false;
        $rootGroups = $root->items->groupBy('woocommerce_line_item_id');

        if ($order->items->isEmpty()) {
            throw new DomainException('履约包裹没有可绑定的 Woo line items。');
        }

        foreach ($order->items->groupBy('woocommerce_line_item_id') as $id => $group) {
            $id = (int) $id;
            if ($id <= 0 || $group->contains(fn ($item) => (int) $item->quantity <= 0)) {
                throw new DomainException('履约包裹缺少可靠的 Woo line-item identity，禁止按 SKU 猜测写回。');
            }
            $rootGroup = $rootGroups->get($id);
            $composite = $rootGroup && $rootGroup->contains(fn ($item) => (int) $item->woocommerce_component_index > 0);
            if (! $composite) {
                if ($group->count() !== 1) {
                    throw new DomainException('履约包裹包含重复的 Woo line-item identity。');
                }
                $bindings[] = ['id' => $id, 'quantity' => (int) $group->first()->quantity];
                continue;
            }

            $expected = $rootGroup->keyBy('woocommerce_component_index');
            $actual = $group->keyBy('woocommerce_component_index');
            if ($expected->count() !== $rootGroup->count() || $actual->count() !== $group->count()
                || $expected->has(0) || $actual->keys()->diff($expected->keys())->isNotEmpty()) {
                throw new DomainException('组合 SKU 的 Woo 商品行组件身份异常。');
            }
            $quantity = (int) $rootGroup->first()->quantity;
            if ($quantity <= 0 || $rootGroup->contains(fn ($item) => (int) $item->quantity !== $quantity)) {
                throw new DomainException('组合 SKU 的原始商品行数量不一致。');
            }

            // A partial bundle cannot truthfully claim the original Woo line.
            // Publish the package at order level; the existing completion gate
            // still requires all active shipments to have verified tracking.
            if ($actual->count() !== $expected->count()
                || $group->contains(fn ($item) => (int) $item->quantity !== $quantity)
                || $order->fulfillment_parent_id) {
                $orderLevel = true;
            }
            $bindings[] = ['id' => $id, 'quantity' => $quantity];
        }

        return $orderLevel ? [] : $bindings;
    }
}
