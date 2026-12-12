<?php

namespace App\Modules\Orders\Application;

use App\Modules\B2b\Application\PriceBookService;
use App\Modules\Identity\Application\DealerWorkspaceRegistry;
use App\Modules\Products\Infrastructure\Models\Product;
use Illuminate\Support\Facades\DB;

final class ChunyiWorkspaceQuote
{
    public function __construct(private readonly PriceBookService $prices) {}

    /** Explicit binding to the existing B2B dealer record, never another partner book. */
    public function dealerBook(bool $lock = false, ?string $workspace = null): ?object
    {
        $w = DealerWorkspaceRegistry::get($workspace ?? DealerWorkspaceRegistry::requestKey());
        $companyId = $w['company_id'];
        $company = DB::table('companies')->where('id', $companyId)->where('name', $w['name'])->whereNull('archived_at')->first();
        if (! $company) {
            return null;
        }

        return DB::table('b2b_price_books')->where('kind', 'dealer')->where('company_id', $companyId)
            ->where('identity_key', 'dealer:'.$companyId)->when($lock, fn ($q) => $q->lockForUpdate())->first();
    }

    public function canViewInternal($user): bool
    {
        $book = $this->dealerBook();

        return $book !== null && $this->prices->canView($user, $book);
    }

    public function current(bool $lock = false): array
    {
        ChunyiWorkspaceAccess::partner();
        $book = $this->dealerBook($lock);
        if (! $book) {
            return ['revision' => null, 'rows' => [], 'message' => '尚未找到 B2B 经销商管理中的经销商专属报价。'];
        }
        // Dealer publication locks dealer then standard; use the same order if dynamic pricing is enabled.
        if ($lock) {
            DB::table('b2b_price_books')->where('identity_key', 'standard')->lockForUpdate()->firstOrFail();
        }
        $r = $this->prices->revision($book);
        if (! $r || ($r->payload['currency'] ?? null) !== 'USD') {
            return ['revision' => null, 'rows' => [], 'message' => '经销商报价尚未发布或币种待核。'];
        }
        $payload = $this->prices->effectivePayload($book, $r);
        $rows = collect($payload['rows'] ?? []);
        $live = Product::query()->businessCatalog()->where('is_active', true)->whereIn('id', $rows->pluck('product_id'))->pluck('sku', 'id');
        $rows = $rows->filter(fn ($v) => $live->get($v['product_id']) === ($v['sku'] ?? null) && preg_match('/^(?:0|[1-9][0-9]{0,7})(?:\.[0-9]{1,2})?$/D', (string) ($v['unit_price'] ?? '')))->map(fn ($v) => array_intersect_key($v, array_flip(['product_id', 'sku', 'name', 'unit_price'])))->values()->all();

        return ['revision' => (int) $r->id, 'rows' => $rows, 'warehouse_ids' => array_values(array_map('intval', $payload['warehouse_ids'] ?? [])), 'message' => $rows ? '' : '当前报价没有可订购商品。'];
    }
}
