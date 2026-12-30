<?php

namespace App\Modules\Logistics\Application\Domestic;

use Illuminate\Support\Facades\DB;

/** Read-only, page-bounded published storefront URLs. Never synthesize a variant URL. */
final class DomesticProductSalesLinks
{
    public function forSkus(array $skus): array
    {
        $connection = (string) config('services.woocommerce.connection_key', 'beyourlover.com');
        $base = parse_url((string) config('services.woocommerce.url'));
        $hosts = ['beyourlover.com', 'www.beyourlover.com'];
        if (($base['scheme'] ?? '') !== 'https' || ! in_array(strtolower($base['host'] ?? ''), $hosts, true)) {
            return [];
        }
        $products = DB::table('products')->whereIn('sku', array_unique(array_filter($skus)))
            ->get(['id', 'sku'])->groupBy('sku');
        $ids = $products->flatten(1)->pluck('id');
        $snapshots = DB::table('product_provider_snapshots')->whereIn('product_id', $ids)
            ->where('provider', 'woocommerce')->where('connection_key', $connection)
            ->get(['product_id', 'remote_product_id', 'provider_sku', 'provider_status', 'permalink'])->groupBy('product_id');
        $refs = DB::table('product_external_references')->whereIn('product_id', $ids)
            ->where('provider', 'woocommerce')->where('connection_key', $connection)
            ->get(['product_id', 'reference_type', 'reference'])->groupBy('product_id');
        $links = [];
        foreach ($products as $sku => $items) {
            if ($items->count() !== 1 || ! in_array($sku, $skus, true)) {
                continue;
            }
            $id = $items->first()->id;
            $s = $snapshots->get($id, collect());
            $r = $refs->get($id, collect());
            if ($s->count() !== 1 || $r->count() !== 1 || $r->first()->reference_type !== 'product') {
                continue;
            }
            $snapshot = $s->first();
            if ($snapshot->provider_status !== 'publish'
                || (string) $snapshot->remote_product_id !== (string) $r->first()->reference
                || ($snapshot->provider_sku !== null && $snapshot->provider_sku !== $sku)) {
                continue;
            }
            $url = (string) $snapshot->permalink;
            $parts = parse_url($url);
            if (! filter_var($url, FILTER_VALIDATE_URL) || preg_match('/[[:cntrl:][:space:]]/', $url) || str_contains($url, chr(92))
                || ($parts['scheme'] ?? '') !== 'https' || ! in_array(strtolower($parts['host'] ?? ''), $hosts, true)
                || isset($parts['user']) || isset($parts['pass']) || isset($parts['port']) || isset($parts['query']) || isset($parts['fragment'])
                || in_array($parts['path'] ?? '', ['', '/'], true)
                || preg_match('~/(?:wp-admin|wp-json|wp-login\\.php)(?:/|$)~i', rawurldecode($parts['path'] ?? ''))) {
                continue;
            }
            $links[$sku] = $url;
        }
        return $links;
    }
}
