<?php

namespace App\Modules\Inventory\Application;

use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use App\Modules\Products\Infrastructure\Models\Product;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class RestockGapScope
{
    public function __construct(private readonly RestockGapSource $source, private readonly AuditRecorder $audit) {}

    public function current(): array
    {
        $row = DB::table('inventory_restock_gap_scope')->where('id', 1)->first();

        return ['revision' => (int) $row->revision, ...json_decode($row->configuration, true, 512, JSON_THROW_ON_ERROR)];
    }

    public function allows(array $scope, int $warehouse, int $product): bool
    {
        return ($scope['warehouse_ids'] === null || in_array($warehouse, $scope['warehouse_ids'], true))
            && ($scope['mode'] === 'all' ? ! in_array($product, $scope['product_ids'], true) : in_array($product, $scope['product_ids'], true))
            && ! in_array($warehouse, $scope['exceptions'][(string) $product] ?? [], true);
    }

    public function normalize(array $data): array
    {
        $allowed = array_map(fn ($w) => (int) $w->id, $this->source->warehouses());
        $ids = static function (array $v): array {
            $v = array_values(array_unique(array_map('intval', $v)));
            sort($v);

            return $v;
        };
        $warehouse = $data['warehouse_ids'] === null ? null : $ids($data['warehouse_ids']);
        $products = $ids($data['product_ids']);
        $exceptions = [];
        foreach ($data['exceptions'] ?? [] as $pid => $ws) {
            if (! ctype_digit((string) $pid) || (int) $pid < 1 || ! is_array($ws)) {
                throw ValidationException::withMessages(['exceptions' => '商品仓库例外格式错误。']);
            }
            $list = $ids($ws);
            if (array_diff($list, $allowed)) {
                throw ValidationException::withMessages(['exceptions' => '包含不支持的仓库。']);
            }
            if ($list) {
                $exceptions[(string) (int) $pid] = $list;
            }
        }
        ksort($exceptions, SORT_NUMERIC);
        if ($warehouse !== null && array_diff($warehouse, $allowed)) {
            throw ValidationException::withMessages(['warehouse_ids' => '包含不支持的仓库。']);
        }
        $all = $ids([...$products, ...array_keys($exceptions)]);
        if (count($all) > 10000 || Product::whereIn('id', $all)->count() !== count($all)) {
            throw ValidationException::withMessages(['product_ids' => '商品不存在或配置数量超过上限。']);
        }

        // Multi-SKU cannot be made eligible through a crafted scope request.
        $multiIds=Product::whereIn('id',$all)->where('sku','like','%&%')->pluck('id')->map(fn($id)=>(int)$id)->all();
        $products=array_values(array_diff($products,$multiIds));
        foreach($multiIds as $id)unset($exceptions[(string)$id]);
        return ['warehouse_ids' => $warehouse, 'mode' => $data['mode'], 'product_ids' => $products, 'exceptions' => $exceptions];
    }

    public function impact(array $next): array
    {
        $current = $this->current();
        $paused = 0;
        $resume = 0;
        $pending = 0;
        $affected = [];
        foreach (DB::table('inventory_restock_gap_cases as c')->join('products as p','p.id','=','c.product_id')->orderBy('c.id')->get(['c.id', 'c.warehouse_id', 'c.product_id', 'c.state', 'c.revision','p.sku']) as $row) {
            $included = ! \App\Modules\Products\Application\ProductTagPolicy::isMultiProductSku($row->sku) && $this->allows($next, (int) $row->warehouse_id, (int) $row->product_id);
            if (! $included && $row->state !== 'paused') {
                $paused++;
                if ($row->state === 'needs_action') {
                    $pending++;
                }$affected[] = [$row->id, $row->revision, 'pause'];
            } elseif ($included && $row->state === 'paused') {
                $resume++;
                $affected[] = [$row->id, $row->revision, 'resume'];
            }
        }

        return ['revision' => $current['revision'], 'pause' => $paused, 'pending' => $pending, 'resume' => $resume, 'token' => hash('sha256', json_encode([$current['revision'], $next, $affected], JSON_THROW_ON_ERROR))];
    }

    public function save(array $data, string $token, int $revision, User $actor): void
    {
        $warehouses = $this->source->warehouses();
        DB::transaction(function () use ($data, $token, $revision, $actor, $warehouses) {
            // Lock before the first consistent read, including under MySQL REPEATABLE READ.
            $ids = array_map(fn ($w) => (int) $w->id, $warehouses);
            sort($ids);
            Warehouse::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
            DB::table('inventory_restock_gap_scope')->where('id', 1)->lockForUpdate()->first();
            $next = $this->normalize($data);
            $before = $this->current();
            $impact = $this->impact($next);
            abort_unless($revision === $before['revision'] && hash_equals($impact['token'], $token), 409, '预警状态或设置已变化，请重新预览。');
            $prior = $before;
            unset($prior['revision']);
            if ($prior === $next) {
                return;
            }
            DB::table('inventory_restock_gap_scope')->where('id', 1)->update(['configuration' => json_encode($next, JSON_THROW_ON_ERROR), 'revision' => $revision + 1, 'updated_at' => now()]);
            $this->audit->record(AuditActor::user($actor, AuditSource::Web), 'inventory.restock_gap.scope_changed', 'inventory_restock_gap_scope', 1, $before, ['revision' => $revision + 1, ...$next, 'impact' => $impact]);
            foreach ($warehouses as $warehouse) {
                app(RestockGapCases::class)->refresh($warehouse);
            }
        });
    }
}
