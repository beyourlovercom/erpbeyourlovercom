<?php

namespace App\Modules\Products\Application;

use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Products\Infrastructure\Models\Product;
use App\Support\Countries\CountryStandard;
use RuntimeException;

final class ProductCustomsProfile
{
    public const REGIONS = ['us', 'other'];

    public const KEYS = ['title', 'chinese_title', 'unit_usd', 'evidence'];

    public static function fields(): array
    {
        return array_merge(...array_map(fn ($region) => array_map(fn ($key) => 'customs_'.$region.'_'.$key, self::KEYS), self::REGIONS));
    }

    public static function rules(): array
    {
        $rules = [];
        foreach (self::REGIONS as $region) {
            $prefix = 'customs_'.$region.'_';
            $rules[$prefix.'title'] = ['sometimes', 'nullable', 'string', 'max:255', 'regex:/^[ -~]+$/D'];
            $rules[$prefix.'chinese_title'] = ['sometimes', 'nullable', 'string', 'max:255'];
            $rules[$prefix.'unit_usd'] = ['sometimes', 'nullable', 'numeric', 'gt:0', 'max:9999999999.99', 'decimal:0,2'];
            $rules[$prefix.'evidence'] = ['sometimes', 'nullable', 'string', 'max:500'];
        }

        return $rules;
    }

    /** Stored references are not automatic proof of a lawful order-level customs valuation. */
    public static function forProduct(Product $product, string $country): ?array
    {
        if (CountryStandard::resolve($country) === null || blank($country)) {
            return null;
        }
        $region = CountryStandard::resolve($country) === 'US' ? 'us' : 'other';
        $p = 'customs_'.$region.'_';
        $title = trim((string) $product->{$p.'title'});
        $chinese = trim((string) $product->{$p.'chinese_title'});
        $amount = $product->{$p.'unit_usd'};
        $evidence = trim((string) $product->{$p.'evidence'});
        if (! preg_match('/[A-Za-z]/', $title) || blank($chinese) || ! is_numeric($amount) || (float) $amount <= 0 || blank($evidence)) {
            return null;
        }

        return ['title' => $title, 'chinese_title' => $chinese, 'unit_usd' => $amount, 'evidence' => $evidence, 'currency' => 'USD'];
    }

    /**
     * Conservative automatic route for verified USD transaction values only.
     * Alternate valuation methods and foreign currency conversion need a documented
     * order-level assessment; do not silently substitute a SKU reference value.
     */
    public static function orderDeclarations(Order $order): array
    {
        if (strtoupper((string) $order->currency) !== 'USD' || $order->items->isEmpty()) {
            throw new RuntimeException('申报需核对本单估价依据及币种换算');
        }
        $country = CountryStandard::resolve($order->address?->country);
        if (! is_string($country) || strlen($country) !== 2) {
            throw new RuntimeException('申报目的国家未核实');
        }
        $declarations = [];
        foreach ($order->items as $item) {
            $d = $item->product ? self::forProduct($item->product, $country) : null;
            $quantity = (int) $item->quantity;
            if (! $d || $quantity < 1 || ! is_numeric($item->line_revenue)) {
                throw new RuntimeException('商品申报资料或估价依据未填写');
            }
            $cents = (int) round((float) $d['unit_usd'] * 100) * $quantity;
            $revenue = (int) round((float) $item->line_revenue * 100);
            if ($cents !== $revenue || $revenue <= 0) {
                throw new RuntimeException('商品参考申报价值与本单成交价值不同，需核对合法估价依据');
            }
            $declarations[$item->id] = ['title' => $d['title'], 'chinese_title' => $d['chinese_title'],
                'currency' => 'USD', 'total_amount' => number_format($cents / 100, 2, '.', '')];
        }

        return $declarations;
    }
}
