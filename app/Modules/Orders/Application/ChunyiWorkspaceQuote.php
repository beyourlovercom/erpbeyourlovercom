<?php

namespace App\Modules\Orders\Application;

use App\Modules\B2b\Application\PriceBookService;
use App\Modules\Products\Infrastructure\Models\Product;
use Illuminate\Support\Facades\DB;

final class ChunyiWorkspaceQuote
{
    public function __construct(private readonly PriceBookService $prices) {}

    public function current(bool $lock = false): array
    {
        $partner = ChunyiWorkspaceAccess::partner();
        $books = DB::table('b2b_price_books')->where('kind', 'partner')->where('partner_id', $partner->id)->when($lock, fn ($q) => $q->lockForUpdate())->get();
        if ($books->count() !== 1) {
            return ['revision' => null, 'rows' => [], 'message' => '尚未找到唯一有效的春意已发布合作报价，请内部人员核对原报价。'];
        }
        $book = $books->first();
        $r = $this->prices->revision($book);
        if (! $r || ($r->payload['currency'] ?? null) !== 'USD') {
            return ['revision' => null, 'rows' => [], 'message' => '春意报价尚未发布或币种待核。'];
        }
        $rows = collect($this->prices->effectivePayload($book, $r)['rows'] ?? []);
        $live = Product::query()->businessCatalog()->where('is_active', true)->whereIn('id', $rows->pluck('product_id'))->pluck('sku', 'id');
        $rows = $rows->filter(fn ($v) => $live->get($v['product_id']) === ($v['sku'] ?? null) && preg_match('/^(?:0|[1-9][0-9]{0,7})(?:\.[0-9]{1,2})?$/D', (string) ($v['unit_price'] ?? '')))->map(fn ($v) => array_intersect_key($v, array_flip(['product_id', 'sku', 'name', 'unit_price'])))->values()->all();

        return ['revision' => (int) $r->id, 'rows' => $rows, 'message' => $rows ? '' : '当前报价没有可订购商品。'];
    }
}
