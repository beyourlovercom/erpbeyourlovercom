<?php

namespace App\Modules\Products\Application;

use App\Modules\Products\Application\Contracts\WooCommerceProductGateway;
use RuntimeException;

/**
 * Uses Woo's explicit variation arrays, never numeric guesses or SKU prefixes.
 * The catalogue is read once per worker invocation, only when there is work.
 */
final class ProductSaleFamilyResolver
{
    private ?array $roots = null;
    private array $parents = [];

    public function __construct(private readonly WooCommerceProductGateway $gateway) {}

    public function familyIds(array $refs): array
    {
        $this->load();
        $ids = [];
        foreach ($refs as $ref) {
            $raw = (string) $ref['reference'];
            if (!ctype_digit($raw) || (int)$raw <= 0) {
                throw new RuntimeException('woo_reference_invalid');
            }
            $id = (int)$raw;
            $root = match ($ref['reference_type']) {
                'product' => isset($this->roots[$id]) ? $id : null,
                'variation' => $this->parents[$id] ?? null,
                default => null,
            };
            if ($root === null) {
                throw new RuntimeException('woo_parent_reference_unresolved');
            }
            $ids[$root] = $root;
        }
        if (!$ids) throw new RuntimeException('woo_reference_missing');
        sort($ids);

        return array_values($ids);
    }

    private function load(): void
    {
        if ($this->roots !== null) return;
        $roots = []; $parents = [];
        for ($page = 1; $page <= 10; $page++) {
            $items = $this->gateway->products($page, 100);
            foreach ($items as $item) {
                $id = (int)($item['id'] ?? 0);
                if ($id <= 0 || isset($roots[$id])) throw new RuntimeException('woo_catalog_identity_conflict');
                $roots[$id] = true;
                foreach ($item['variations'] ?? [] as $variation) {
                    $vid = (int)$variation;
                    if ($vid <= 0 || isset($parents[$vid])) throw new RuntimeException('woo_catalog_variation_conflict');
                    $parents[$vid] = $id;
                }
            }
            if (count($items) < 100) {
                $this->roots = $roots; $this->parents = $parents;
                return;
            }
        }
        throw new RuntimeException('woo_catalog_page_limit');
    }
}
