<?php

namespace App\Modules\Inventory\Experience\Controllers;

use App\Modules\Inventory\Application\RestockGapScope;
use App\Modules\Inventory\Application\RestockGapSource;
use App\Modules\Products\Application\ProductTagPolicy;
use App\Modules\Products\Infrastructure\Models\Product;
use App\Modules\Products\Infrastructure\Models\ProductTag;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class RestockGapSettingsController
{
    public function __construct(private readonly RestockGapScope $scope, private readonly RestockGapSource $source) {}

    public function index(): Response
    {
        abort_unless(config('restock_gap.enabled'), 404);
        $products = Product::query()->with('tags:id,name')->orderBy('sku')->get(['id', 'sku', 'name', 'is_active', 'lifecycle_status'])->map(fn ($p) => [
            'id' => $p->id, 'sku' => $p->sku, 'name' => $p->name, 'eligible' => $p->is_active && ! ProductTagPolicy::isMultiProductSku($p->sku) && ! ProductTagPolicy::excludesRestockSuggestions($p->lifecycle_status), 'multi_sku' => ProductTagPolicy::isMultiProductSku($p->sku), 'tag_ids' => $p->tags->pluck('id')->all(),
        ]);

        return Inertia::render('Inventory/RestockGapSettings', [
            'scope' => $this->scope->current(), 'products' => $products,
            'warehouses' => collect($this->source->warehouses())->map(fn ($w) => ['id' => $w->id, 'name' => $w->name, 'code' => $w->code])->all(),
            'tags' => ProductTag::where('is_active', true)->orderBy('sequence')->get(['id', 'name']),
            'paused' => DB::table('inventory_restock_gap_cases')->where('state', 'paused')->count(),
        ]);
    }

    private function configuration(Request $request): array
    {
        abort_unless(config('restock_gap.enabled'), 404);

        return $request->validate([
            'warehouse_ids' => ['present', 'nullable', 'array', 'max:100'], 'warehouse_ids.*' => ['integer', 'min:1'],
            'mode' => ['required', 'in:all,selected'], 'product_ids' => ['present', 'array', 'max:10000'], 'product_ids.*' => ['integer', 'min:1'],
            'exceptions' => ['present', 'array', 'max:10000'], 'exceptions.*' => ['array', 'max:100'], 'exceptions.*.*' => ['integer', 'min:1'],
        ]);
    }

    public function preview(Request $request): JsonResponse
    {
        return response()->json($this->scope->impact($this->scope->normalize($this->configuration($request))));
    }

    public function save(Request $request): JsonResponse
    {
        $config = $this->configuration($request);
        $extra = $request->validate(['revision' => ['required', 'integer', 'min:1'], 'token' => ['required', 'string', 'size:64'], 'confirmed' => ['accepted']]);
        $this->scope->save($config, $extra['token'], (int) $extra['revision'], $request->user());

        return response()->json(['scope' => $this->scope->current(), 'paused' => DB::table('inventory_restock_gap_cases')->where('state', 'paused')->count()]);
    }
}
