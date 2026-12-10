<?php

namespace App\Modules\B2b\Application;

use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Products\Infrastructure\Models\Product;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class ProductStandardPrice
{
    public function __construct(private readonly PriceBookService $prices) {}

    private function book(): object
    {
        return DB::table('b2b_price_books')->where('identity_key', 'standard')->firstOrFail();
    }

    public function read(User $actor, Product $product): ?array
    {
        $book = $this->book();
        if (! $this->prices->canView($actor, $book)) {
            return null;
        }
        $revision = $this->prices->revision($book);
        $row = collect($revision?->payload['rows'] ?? [])->firstWhere('product_id', $product->id);
        $pending = $this->prices->revision($book, 'pending');

        return [
            'dropshipping_markup' => $revision?->payload['terms']['dropshipping_markup'] ?? PriceBookService::DEFAULT_DROPSHIPPING_MARKUP,
            'revision_id' => $revision?->id,
            'published' => $row,
            'pending' => collect($pending?->payload['rows'] ?? [])->firstWhere('product_id', $product->id),
            'pending_revision_id' => $pending?->id,
            'can_edit' => $actor->can('products.operate') && $this->prices->canEdit($actor, $book),
            'reviewed_at' => $revision?->reviewed_at,
        ];
    }

    public function submit(User $actor, Product $product, array $input): int
    {
        abort_unless($actor->can('products.operate'), 403);
        $book = $this->book();
        $data = Validator::make($input, [
            'base_revision_id' => 'present|nullable|integer|min:1',
            'msrp' => 'required|string',
            'msrp_source' => 'sometimes|in:manual,www',
            'refresh_www' => 'sometimes|boolean',
            'wholesale_price' => 'required|string',
            'distributor_price' => 'required|string',
            'specifications' => 'nullable|string|max:4000',
            'features' => 'nullable|string|max:4000',
        ])->validate();
        $revision = $this->prices->revision($book);
        abort_unless((string) $revision?->id === (string) $data['base_revision_id'], 409, '标准价表已更新，请刷新。');
        $rows = collect($revision?->payload['rows'] ?? [])->keyBy('product_id');
        $rows->put($product->id, array_merge($rows->get($product->id, []), array_diff_key($data, ['base_revision_id' => true]), ['product_id' => $product->id]));

        return $this->prices->submit($actor, $book->id, ['base_revision_id' => $data['base_revision_id'], 'currency' => 'USD', 'rows' => $rows->values()->all(), 'warehouse_ids' => []]);
    }
}
