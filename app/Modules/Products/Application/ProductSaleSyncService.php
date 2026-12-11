<?php

namespace App\Modules\Products\Application;

use App\Modules\Inventory\Application\Contracts\InventoryAvailabilityReader;
use App\Modules\Products\Application\Contracts\ProductExternalReferenceRepository;
use App\Modules\Products\Application\Contracts\WooCommerceProductGateway;
use App\Modules\Products\Application\Contracts\WooCommerceProductSaleGateway;
use App\Modules\Products\Infrastructure\Models\Product;
use App\Modules\Products\Infrastructure\Models\ProductExternalReference;
use App\Modules\Shell\Application\WooApiCircuit;
use App\Modules\Sync\Application\SyncOutboxService;
use App\Modules\Sync\Infrastructure\Models\SyncOutbox;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Serial, bounded consumer of the existing durable outbox. Product lifecycle
 * remains the business authority; website stock remains separate evidence.
 */
final class ProductSaleSyncService
{
    public const OPERATION = 'woocommerce.product_sale_outbound';

    public function __construct(
        private readonly WooCommerceProductGateway $catalog,
        private readonly WooCommerceProductSaleGateway $gateway,
        private readonly ProductExternalReferenceRepository $refs,
        private readonly ProductSaleFamilyResolver $resolver,
        private readonly InventoryAvailabilityReader $inventory,
        private readonly SyncOutboxService $outbox,
        private readonly ProductTagsService $tags,
    ) {}

    public function run(bool $reconcile = false): array
    {
        $stats = ['completed'=>0,'retry'=>0,'failed'=>0,'superseded'=>0,'checked'=>0,'requeued'=>0,'skipped'=>0];
        if (!config('services.woocommerce.product_sale_sync_enabled', false)
            || app(WooApiCircuit::class)->paused()) return [...$stats, 'skipped'=>1];
        $descriptor = $this->catalog->descriptor();
        if (!($descriptor['configured'] ?? false)) return [...$stats, 'skipped'=>1];
        $connection = (string)$descriptor['connection_key'];
        $lock = Cache::lock('woo-product-sale:'.hash('sha256', $connection), 900);
        if (!$lock->get()) return [...$stats, 'skipped'=>1];
        try {
            if ($reconcile) return $this->reconcile($connection, $stats);
            $records = SyncOutbox::query()->where('operation', self::OPERATION)
                ->where('connection_key', $connection)->where('status','pending')
                ->where('available_at','<=',now())->orderBy('id')->limit(5)->get();
            foreach ($records as $record) {
                if (app(WooApiCircuit::class)->paused()) break;
                // Do not start a later intent in the same family while a prior
                // consumer is actively processing it; global lease serializes runs.
                $claimed = $this->outbox->claim((int)$record->id);
                $token = (string)$claimed->lock_token;
                try {
                    $product = $this->current($claimed);
                    $verified = $this->applyProduct($product, $connection, $claimed);
                    DB::transaction(function () use ($claimed,$token,$verified):void {
                        $product = Product::query()->lockForUpdate()->findOrFail((int)$claimed->payload['product_id']);
                        $this->current($claimed);
                        $product->sale_sync_checked_at=now();
                        $product->sale_sync_attempted_at=now();
                        $product->sale_sync_verified_status=$verified;
                        $product->save();
                        $this->outbox->complete($claimed->id,$token);
                    });
                    $stats['completed']++;
                } catch (Throwable $e) {
                    $code = $this->errorCode($e);
                    if ($code === 'sale_intent_superseded') {
                        $this->outbox->fail($claimed->id, $token, $code, '产品生命周期已改变，旧任务不再执行。');
                        $stats['superseded']++;
                    } elseif ((int)$claimed->attempts < (int)$claimed->max_attempts) {
                        $this->outbox->retry($claimed->id, $token, $code, '官网销售状态未核实，保留原始库存与当前决策。');
                        $stats['retry']++;
                    } else {
                        $this->outbox->fail($claimed->id, $token, $code, '官网销售状态未核实，请核对商品绑定、接口或库存后重试。');
                        $stats['failed']++;
                    }
                }
            }
            return $stats;
        } finally {
            $lock->release();
        }
    }

    private function current($intent): Product
    {
        $p = Product::query()->find((int)($intent->payload['product_id'] ?? 0));
        if (!$p || (int)$p->sale_sync_outbox_id !== (int)$intent->id
            || (int)$p->sale_sync_revision !== (int)($intent->payload['revision'] ?? -1)
            || ProductTagPolicy::requiresSoldOut($p->lifecycle_status) !== ($intent->payload['desired_sold_out'] ?? null)) {
            throw new RuntimeException('sale_intent_superseded');
        }
        return $p;
    }

    private function productRefs(Product $product, string $connection): array
    {
        return array_values(array_filter($this->refs->forProduct($product->id), fn ($ref) =>
            $ref['provider']==='woocommerce' && $ref['connection_key']===$connection));
    }

    private function applyProduct(Product $product, string $connection, $intent): string
    {
        $refs = $this->productRefs($product,$connection);
        $families = $this->resolver->familyIds($refs);
        $scope = [];
        $verified = [];
        // Preflight all families and all selected reference identities before
        // making a single write. A disappearing variation is not success.
        foreach ($families as $parentId) {
            $this->current($intent);
            $family = $this->family($connection,$parentId);
            foreach ($refs as $ref) {
                $id=(int)$ref['reference'];
                if ($ref['reference_type']==='product' && $id===$parentId) {
                    $scope[$id]=[$parentId,null];
                } elseif ($ref['reference_type']==='variation' && isset($family['children'][$id])) {
                    $scope[$id]=[$parentId,$id];
                }
            }
        }
        if (count($scope)!==count($refs)) throw new RuntimeException('woo_reference_changed');
        foreach ($families as $parentId) {
            $this->current($intent);
            $this->applyFamily($connection,$parentId,$this->family($connection,$parentId),$intent);
        }
        // Verify effective state again after parent/child synchronization.
        foreach ($scope as [$parentId,$variationId]) {
            $this->current($intent);
            $status=$this->gateway->readSaleTarget($parentId,$variationId)['stock_status']??null;
            if (!in_array($status,['instock','outofstock'],true)
                || (($intent->payload['desired_sold_out']??false) && $status!=='outofstock')) {
                throw new RuntimeException('woo_readback_failed');
            }
            $verified[]=$status;
        }
        return count(array_unique($verified))===1?$verified[0]:'mixed';
    }

    /**
     * All family members are read before any writes. The parent owner is the
     * only storage location for the shared baseline, including independent
     * SKU variations. No inferred or cross-connection product bindings.
     */
    private function family(string $connection, int $parentId): array
    {
        $parent = $this->gateway->readSaleTarget($parentId);
        $type = $parent['type'] ?? null;
        if (!in_array($type, ['simple','variable'], true)) throw new RuntimeException('woo_product_type_unsupported');
        $children = array_map('intval', $parent['variations'] ?? []);
        if (count($children) > 100 || count($children) !== count(array_unique($children))
            || in_array(0,$children,true) || ($type==='simple' && $children)) throw new RuntimeException('woo_family_invalid');
        $references = ProductExternalReference::query()->where('provider','woocommerce')
            ->where('connection_key',$connection)->whereIn('reference',array_map('strval',[$parentId,...$children]))->get();
        $rootRef = $references->first(fn ($r) => $r->reference_type==='product' && (string)$r->reference===(string)$parentId);
        if (!$rootRef) throw new RuntimeException('woo_parent_owner_missing');
        $owners = Product::query()->whereIn('id',$references->pluck('product_id')->unique())->get()->keyBy('id');
        $root = $owners->get($rootRef->product_id);
        if (!$root) throw new RuntimeException('woo_parent_owner_missing');
        $targets = [];
        foreach ($children as $id) {
            $ref = $references->first(fn ($r) => $r->reference_type==='variation' && (string)$r->reference===(string)$id);
            $owner = $ref ? $owners->get($ref->product_id) : $root;
            if (!$owner) throw new RuntimeException('woo_variation_owner_missing');
            $targets[$id] = ['owner'=>$owner,'remote'=>$this->gateway->readSaleTarget($parentId,$id)];
        }
        foreach ([$parent,...array_column($targets,'remote')] as $remote) {
            if (($remote['manage_stock'] ?? null)!==false || ($remote['backorders'] ?? null)!=='no'
                || !in_array($remote['stock_status'] ?? null,['instock','outofstock'],true)) {
                throw new RuntimeException('woo_stock_ownership_unsupported');
            }
        }
        return ['root'=>$root,'remote'=>$parent,'children'=>$targets,'owners'=>$owners];
    }

    private function blocked(Product $p): bool
    {
        return ProductTagPolicy::requiresSoldOut($p->lifecycle_status);
    }

    private function state(Product $root, string $key): array
    {
        return ($root->fresh()->sale_sync_state ?? [])[$key] ?? [];
    }

    /** Persist the original status before a write, so retries never overwrite baseline evidence. */
    private function saveState(Product $root, string $key, array $state): void
    {
        DB::transaction(function () use ($root,$key,$state): void {
            $p = Product::query()->lockForUpdate()->findOrFail($root->id);
            $all = $p->sale_sync_state ?? [];
            if ($state === []) unset($all[$key]); else $all[$key]=$state;
            $p->sale_sync_state = $all ?: null;
            $p->save();
        });
    }

    private function available(Product $owner, array $stock): ?bool
    {
        if (!$owner->is_active) return false;
        $rows = array_values(array_filter($stock[$owner->id] ?? [], fn ($row) => $row['can_auto_allocate'] ?? false));
        foreach ($rows as $row) {
            if (($row['quantity_available'] ?? 0) > 0) return true;
        }
        if (!$rows || collect($rows)->contains(fn ($row) => ($row['quantity_available'] ?? null) === null)) return null;
        return false;
    }

    private function applyFamily(string $connection, int $parentId, array $family, $intent): void
    {
        $root = $family['root'];
        $key = hash('sha256',$connection.'|'.$parentId);
        $state = $this->state($root,$key);
        $stock = [];
        if (!($intent->payload['desired_sold_out'] ?? true) || $state) {
            $stock = $this->inventory->forProductIds($family['owners']->modelKeys());
        }
        $rootBlocked = $this->blocked($root);
        $children = $family['children'];
        $parentStatus = $family['remote']['stock_status'];
        // Capture the root baseline before native variation synchronization can
        // change it. Keep it only while at least one family control is active.
        $hasChildControl = false;
        foreach ($children as $id => $target) {
            if ($rootBlocked || $this->blocked($target['owner']) || isset($state['v'.$id])) $hasChildControl = true;
        }
        if ($rootBlocked || $hasChildControl) {
            if (!isset($state['root'])) {
                $state['root']=['baseline'=>$parentStatus];
                $this->saveState($root,$key,$state);
            }
        }

        foreach ($children as $id => $target) {
            $blocked = $rootBlocked || $this->blocked($target['owner']);
            $this->applyTarget($connection,$parentId,$id,$target['owner'],$target['remote']['stock_status'],$blocked,$root,$key,$state,$stock,$intent);
        }

        $allOut = count($children)>0;
        foreach ($children as $id => $_) {
            $this->current($intent);
            $actual = $this->gateway->readSaleTarget($parentId,$id)['stock_status'] ?? null;
            if (!in_array($actual,['instock','outofstock'],true)) throw new RuntimeException('woo_readback_failed');
            if ($actual==='instock') $allOut=false;
        }
        $parentStatus = $this->gateway->readSaleTarget($parentId)['stock_status'] ?? null;
        if (!in_array($parentStatus,['instock','outofstock'],true)) throw new RuntimeException('woo_readback_failed');
        if (!$children) {
            $this->applyTarget($connection,$parentId,null,$root,$parentStatus,$rootBlocked,$root,$key,$state,$stock,$intent);
        } elseif ($rootBlocked || $allOut) {
            // Parent follows effective family saleability. Never stop the parent
            // merely because one independently owned variation was stopped.
            if ($rootBlocked || $hasChildControl || isset($state['root'])) {
                $this->current($intent);
                $this->gateway->setSaleStatus($parentId,null,'outofstock');
                // The native child stock state is sufficient if no explicit
                // lifecycle control remains; no baseline is retained forever.
                if (!$rootBlocked && count(array_filter(array_keys($state),fn ($k)=>str_starts_with($k,'v')))===0) {
                    unset($state['root']);
                    $this->saveState($root,$key,$state);
                }
            }
        } elseif (isset($state['root'])) {
            // Releasing a family must not undo an independent pre-existing
            // website Sold Out. When any child is sellable the parent can
            // reopen only if it was previously in stock.
            $desired=$state['root']['baseline']==='instock'?'instock':'outofstock';
            $this->current($intent);
            $this->gateway->setSaleStatus($parentId,null,$desired);
            if (count(array_filter(array_keys($state),fn ($k)=>str_starts_with($k,'v')))===0) {
                unset($state['root']);
                $this->saveState($root,$key,$state);
            }
        }
    }

    private function applyTarget(string $connection,int $parentId,?int $variationId,Product $owner,string $actual,bool $blocked,Product $root,string $key,array &$state,array $stock,$intent): void
    {
        $targetKey = $variationId===null ? 'root' : 'v'.$variationId;
        if ($blocked) {
            if (!isset($state[$targetKey])) {
                $state[$targetKey]=['baseline'=>$actual];
                $this->saveState($root,$key,$state);
            }
            $this->current($intent);
            $this->gateway->setSaleStatus($parentId,$variationId,'outofstock');
            return;
        }
        if (!isset($state[$targetKey])) return;
        $baseline = $state[$targetKey]['baseline'];
        $desired = $baseline;
        if ($baseline==='instock' && $actual!=='instock') {
            $available = $this->available($owner,$stock);
            if ($available===null) throw new RuntimeException('erp_sellable_stock_unknown');
            $desired=$available?'instock':'outofstock';
        }
        $this->current($intent);
        $this->gateway->setSaleStatus($parentId,$variationId,$desired);
        unset($state[$targetKey]);
        $this->saveState($root,$key,$state);
    }

    /** Recheck a bounded set of completed protected products. Drift creates a
     * new intent; a stable read merely overwrites the last-check timestamp. */
    private function reconcile(string $connection, array $stats): array
    {
        $products = Product::query()->whereIn('lifecycle_status',['paused','discontinued','obsolete'])
            ->whereIn('sale_sync_outbox_id',SyncOutbox::query()->select('id')->where('operation',self::OPERATION)
                ->where('connection_key',$connection)->where('status','completed'))
            ->orderBy('sale_sync_attempted_at')->orderBy('id')->limit(10)->get();
        $intents = $this->tags->saleIntents($products);
        foreach ($products as $p) {
            $intent=$intents[$p->id]??null;
            if (!$intent || $intent->connection_key!==$connection || $intent->status->value!=='completed') continue;
            try {
                $this->current($intent);
                Product::query()->whereKey($p->id)->where('sale_sync_outbox_id',$intent->id)
                    ->update(['sale_sync_attempted_at'=>now()]);
                $drift=false;
                foreach ($this->resolver->familyIds($this->productRefs($p,$connection)) as $parentId) {
                    $family=$this->family($connection,$parentId);
                    if ($this->blocked($family['root']) && $family['remote']['stock_status']!=='outofstock') $drift=true;
                    foreach ($family['children'] as $target) {
                        if (($this->blocked($family['root']) || $this->blocked($target['owner']))
                            && $target['remote']['stock_status']!=='outofstock') $drift=true;
                    }
                    if ($family['children'] && collect($family['children'])->every(fn ($t)=>$t['remote']['stock_status']==='outofstock')
                        && $family['remote']['stock_status']!=='outofstock') $drift=true;
                }
                DB::transaction(function () use ($p,$intent,$drift,&$stats):void {
                    $current=Product::query()->lockForUpdate()->findOrFail($p->id);
                    if ((int)$current->sale_sync_outbox_id!==(int)$intent->id || !$this->blocked($current)) return;
                    if ($drift) {
                        $this->tags->enqueueSaleDecision($current,true);
                        $stats['requeued']++;
                    } else {
                        $current->sale_sync_checked_at=now();
                        $current->sale_sync_verified_status='outofstock';
                        $stats['checked']++;
                    }
                    $current->save();
                });
            } catch (Throwable $e) {
                $stats['failed']++;
                // Keep the previous verification timestamp, never declare a
                // failed read as a current website fact.
                if (app(WooApiCircuit::class)->paused()) break;
            }
        }
        return $stats;
    }

    private function errorCode(Throwable $e): string
    {
        $message=$e->getMessage();
        if (preg_match('/^(woo_[a-z_]+|erp_sellable_stock_unknown|sale_intent_superseded)$/D',$message)) return $message;
        if ($e instanceof \Illuminate\Http\Client\RequestException) return 'woo_http_'.$e->response->status();
        return 'woo_sale_sync_unverified';
    }
}
