<?php

namespace App\Modules\B2b\Application;

use App\Modules\Products\Infrastructure\Models\Product;
use App\Modules\Products\Infrastructure\Models\ProductExternalReference;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

final class WwwMsrpReader
{
    public function read(Product $product): array
    {
        $url = rtrim((string) config('services.woocommerce.url'), '/');
        $connection = (string) config('services.woocommerce.connection_key', 'beyourlover.com');
        $parts = parse_url($url);
        $key = (string) config('services.woocommerce.consumer_key');
        $secret = (string) config('services.woocommerce.consumer_secret');
        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || ! in_array(strtolower($parts['host'] ?? ''), ['www.beyourlover.com', 'beyourlover.com'], true) || isset($parts['user']) || isset($parts['pass']) || isset($parts['port']) || isset($parts['query']) || isset($parts['fragment']) || ! in_array($parts['path'] ?? '', ['', '/'], true) || ! $key || ! $secret) {
            throw ValidationException::withMessages(['msrp_source' => 'WWW 正式连接未验证，无法跟随价格。']);
        }
        $refs = ProductExternalReference::query()->where('product_id', $product->id)->where('provider', 'woocommerce')->where('connection_key', $connection)->get();
        $products = $refs->where('reference_type', 'product')->values();
        // Only unambiguous simple product identities; never read parent price for variation.
        if ($products->count() !== 1 || $refs->where('reference_type', 'variation')->isNotEmpty() || ! ctype_digit((string) $products[0]->reference)) {
            throw ValidationException::withMessages(['msrp_source' => '官网商品身份不唯一或属于变体，请独立维护 MSRP。']);
        }
        try {
            $client = Http::acceptJson()->withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; BYL-ERP-WooCommerce-Inbound/1.0; +https://www.beyourlover.com/)'])->withBasicAuth($key, $secret)->withoutRedirecting()->connectTimeout(5)->timeout(12);
            $currency = $client->get($url.'/wp-json/wc/v3/settings/general/woocommerce_currency')->throw()->json();
            $remote = $client->get($url.'/wp-json/wc/v3/products/'.$products[0]->reference)->throw()->json();
        } catch (\Throwable) {
            throw ValidationException::withMessages(['msrp_source' => '无法读取官网币种或原价；当前已发布价格保持不变。']);
        }
        $price = (string) ($remote['regular_price'] ?? '');
        if (($currency['id'] ?? '') !== 'woocommerce_currency' || ($currency['value'] ?? '') !== 'USD' || (string) ($remote['id'] ?? '') !== (string) $products[0]->reference || ($remote['sku'] ?? '') !== $product->sku || ($remote['type'] ?? '') !== 'simple' || ! preg_match('/^(?:0|[1-9][0-9]{0,7})(?:\.[0-9]{1,2})?$/D', $price)) {
            throw ValidationException::withMessages(['msrp_source' => '官网币种、型号、产品类型或原价未通过验证。']);
        }

        return ['msrp' => number_format((float) $price, 2, '.', ''), 'currency' => 'USD', 'provider' => 'woocommerce', 'connection_key' => $connection, 'remote_product_id' => (string) $products[0]->reference, 'observed_at' => now()->toIso8601String()];
    }
}
