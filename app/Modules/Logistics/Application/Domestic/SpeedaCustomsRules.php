<?php

namespace App\Modules\Logistics\Application\Domestic;

use App\Modules\Logistics\Infrastructure\Models\Carrier;
use App\Modules\Orders\Application\OrderKind;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Products\Application\ProductCustomsProfile;
use App\Modules\Products\Infrastructure\Models\Product;
use App\Support\Countries\CountryStandard;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class SpeedaCustomsRules
{
    public static function rules(): array
    {
        return [
            'rules' => ['present', 'array', 'max:50'],
            'rules.*' => ['required', 'array:region,product_ids,title,chinese_title,evidence'],
            'rules.*.region' => ['required', 'in:us,other'],
            'rules.*.product_ids' => ['required', 'array', 'min:1', 'max:200'],
            'rules.*.product_ids.*' => ['required', 'integer', 'min:1', 'exists:products,id'],
            'rules.*.title' => ['required', 'string', 'max:255', 'regex:/^[ -~]+$/D'],
            'rules.*.chinese_title' => ['required', 'string', 'max:255'],
            'rules.*.evidence' => ['required', 'string', 'max:500'],
        ];
    }

    public static function normalize(array $rules): array
    {
        $seen = [];
        foreach ($rules as &$rule) {
            $rule['product_ids'] = array_values(array_unique(array_map('intval', $rule['product_ids'])));
            sort($rule['product_ids']);
            foreach (['title', 'chinese_title', 'evidence'] as $field) {
                $rule[$field] = trim($rule[$field]);
            }
            if (! preg_match('/[A-Za-z]/', $rule['title']) || blank($rule['chinese_title']) || blank($rule['evidence'])) {
                throw ValidationException::withMessages(['rules' => '请填写真实商品品名及分类依据。']);
            }
            foreach ($rule['product_ids'] as $id) {
                $key = $rule['region'].':'.$id;
                if (isset($seen[$key])) {
                    throw ValidationException::withMessages(['rules' => '同一地区的商品不能匹配多条申报规则。']);
                }
                $seen[$key] = true;
            }
        }
        unset($rule);

        return array_values($rules);
    }

    public static function current(): array
    {
        return Carrier::query()->where('name', '4PX')->where('is_active', true)->first()?->customs_rules ?? [];
    }

    /** Existing per-product configuration takes precedence; central classification does not store fixed values. */
    public static function declarations(Order $order): array
    {
        if ($order->shipment?->carrier !== '4PX') {
            throw new RuntimeException('非4PX订单不得使用速达申报规则');
        }
        $country = CountryStandard::resolve($order->address?->country);
        if (! is_string($country) || strlen($country) !== 2) {
            throw new RuntimeException('申报目的国家未核实');
        }
        if (strtoupper((string) $order->currency) !== 'USD' || $order->items->isEmpty()) {
            throw new RuntimeException('申报需核对本单估价依据及币种换算');
        }
        $region = $country === 'US' ? 'us' : 'other';
        $prefix = 'customs_'.$region.'_';
        $rules = self::current();
        $result = [];
        foreach ($order->items as $item) {
            $product = $item->product;
            $qty = (int) $item->quantity;
            if (! $product instanceof Product || $qty < 1 || ! is_numeric($item->line_revenue)) {
                throw new RuntimeException('商品身份、数量或实际成交价值未核实');
            }
            $revenue = (int) round((float) $item->line_revenue * 100);
            if ($revenue <= 0 || $order->order_kind !== OrderKind::Customer) {
                throw new RuntimeException('赠品或非销售订单需独立核实合法估价依据');
            }
            $profile = ProductCustomsProfile::forProduct($product, $country);
            if ($profile !== null) {
                if ((int) round((float) $profile['unit_usd'] * 100) * $qty !== $revenue) {
                    throw new RuntimeException('商品参考申报价值与本单成交价值不同，需核对合法估价依据');
                }
                $title = $profile['title'];
                $chinese = $profile['chinese_title'];
            } else {
                // Incomplete explicit overrides must not be silently ignored.
                if (filled($product->{$prefix.'title'}) || filled($product->{$prefix.'chinese_title'}) || filled($product->{$prefix.'unit_usd'})) {
                    throw new RuntimeException('商品独立申报资料不完整');
                }
                $matches = array_values(array_filter($rules, fn ($rule) => ($rule['region'] ?? null) === $region
                    && in_array((int) $product->id, $rule['product_ids'] ?? [], true)));
                if (count($matches) !== 1 || blank($matches[0]['evidence'] ?? null)) {
                    throw new RuntimeException('商品申报资料或已核实的集中分类规则未填写');
                }
                $title = $matches[0]['title'];
                $chinese = $matches[0]['chinese_title'];
            }
            $result[$item->id] = ['title' => $title, 'chinese_title' => $chinese,
                'currency' => 'USD', 'total_amount' => number_format($revenue / 100, 2, '.', '')];
        }

        return $result;
    }
}
