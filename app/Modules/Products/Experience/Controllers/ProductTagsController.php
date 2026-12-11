<?php

namespace App\Modules\Products\Experience\Controllers;

use App\Modules\Inventory\Application\Contracts\InventoryAvailabilityReader;
use App\Modules\Products\Application\ProductService;
use App\Modules\Products\Application\ProductTagPolicy;
use App\Modules\Products\Application\ProductTagsService;
use App\Modules\Products\Infrastructure\Models\Product;
use App\Modules\Products\Infrastructure\Models\ProductTag;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class ProductTagsController
{
    public function __construct(
        private readonly ProductService $products,
        private readonly ProductTagsService $tags,
        private readonly InventoryAvailabilityReader $inventory,
    ) {}

    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:200'],
            'lifecycle_status' => ['nullable', Rule::in(['unclassified', ...array_keys(ProductTagPolicy::LIFECYCLES)])],
            'supply_type' => ['nullable', Rule::in(['unclassified', ...array_keys(ProductTagPolicy::SUPPLY_TYPES)])],
            'tag_id' => ['nullable', 'integer', Rule::exists('product_tags', 'id')],
            'per_page' => ['nullable', 'integer', Rule::in([20, 50, 100])],
        ]);
        $page = $this->products->list($filters, (int) ($filters['per_page'] ?? 50));
        $page->getCollection()->load('tags');
        $stock = $this->inventory->forProductIds($page->getCollection()->modelKeys());
        $intents = $this->tags->saleIntents($page->getCollection());

        return Inertia::render('Products/Tags', [
            'products' => $page->through(fn (Product $product) => $this->tags->row($product, $stock[$product->id] ?? [], $intents[$product->id] ?? null)),
            'filters' => $filters,
            ...$this->tags->options(),
            'canOperate' => $request->user()->can('products.operate'),
            'canManageDefinitions' => $request->user()->can('products.operate') && $request->user()->can('system.permissions.manage'),
        ]);
    }

    public function update(Request $request, Product $product): RedirectResponse
    {
        $data = $request->validate([
            'lifecycle_status' => ['present', 'nullable', Rule::in(array_keys(ProductTagPolicy::LIFECYCLES))],
            'supply_type' => ['present', 'nullable', Rule::in(array_keys(ProductTagPolicy::SUPPLY_TYPES))],
            'tag_ids' => ['present', 'array', 'max:100'],
            'tag_ids.*' => ['integer', 'distinct', Rule::exists('product_tags', 'id')],
        ]);
        $this->tags->updateProducts([(int) $product->id], $data, $request->user());

        return back()->with('success', '产品标签已保存');
    }

    public function bulk(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'product_ids' => ['required', 'array', 'min:1', 'max:100'],
            'product_ids.*' => ['required', 'integer', 'distinct', Rule::exists('products', 'id')],
            'action' => ['required', Rule::in(['lifecycle', 'supply', 'add_tag', 'remove_tag'])],
            'value' => ['required_without:tag_ids', 'nullable', 'string', 'max:32'],
            'tag_ids' => ['required_without:value', 'prohibited_unless:action,add_tag,remove_tag', 'array', 'min:1', 'max:100'],
            'tag_ids.*' => ['integer', 'distinct', Rule::exists('product_tags', 'id')],
        ]);
        $value = $data['value'] ?? null;
        $changes = match ($data['action']) {
            'lifecycle' => ['lifecycle_status' => validator(['value' => $value], ['value' => [Rule::in(array_keys(ProductTagPolicy::LIFECYCLES))]])->validate()['value']],
            'supply' => ['supply_type' => validator(['value' => $value], ['value' => [Rule::in(array_keys(ProductTagPolicy::SUPPLY_TYPES))]])->validate()['value']],
            'add_tag', 'remove_tag' => [($data['action'] === 'add_tag' ? 'add_tag_ids' : 'remove_tag_ids') => isset($data['tag_ids']) ? array_map('intval', $data['tag_ids']) : [(int) validator(['value' => $value], ['value' => ['integer', Rule::exists('product_tags', 'id')]])->validate()['value']]],
        };
        $this->tags->updateProducts(array_map('intval', $data['product_ids']), $changes, $request->user());

        return back()->with('success', '所选产品标签已保存');
    }

    public function retrySale(Request $request, Product $product): RedirectResponse
    {
        $this->tags->retrySale($product, $request->user());
        return back()->with('success', '官网状态同步已重新排队');
    }

    public function storeDefinition(Request $request): RedirectResponse
    {
        $this->tags->saveDefinition(null, $this->definitionData($request), $request->user());
        return back()->with('success', '标签已创建');
    }

    public function updateDefinition(Request $request, ProductTag $tag): RedirectResponse
    {
        $this->tags->saveDefinition($tag, $this->definitionData($request, $tag), $request->user());
        return back()->with('success', '标签已更新');
    }

    private function definitionData(Request $request, ?ProductTag $tag = null): array
    {
        $request->merge(['name' => trim((string) $request->input('name'))]);

        return $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('product_tags', 'name')->ignore($tag?->id)],
            'color' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'sequence' => ['required', 'integer', 'min:0', 'max:100000'],
            'is_active' => ['required', 'boolean'],
        ]);
    }
}
