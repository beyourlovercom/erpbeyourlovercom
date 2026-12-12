<?php

namespace App\Modules\Orders\Application;

use App\Modules\Orders\Infrastructure\Models\Order;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use App\Modules\Shell\Infrastructure\Models\UserUiPreference;

/**
 * R5.3 business-column directory. Only human-useful order fields.
 * Only explicit typed field definitions; no client-supplied paths/SQL, no raw
 * model serialization, no independent route accepting arbitrary order IDs.
 */
final class OrderFieldRegistry
{
    public static function enabled(): bool
    {
        return (app()->environment(['local', 'testing']) && config('order_field_registry.pilot') === true)
            || (app()->environment('production') && config('order_field_registry.production_enabled') === true);
    }

    private function definitions(): array
    {
        return [
            ['id'=>'of__orders__erp_order_id','label'=>'订单号','group'=>'订单基础','relation'=>'','attribute'=>'erp_order_id','permission'=>'orders.view'],
            ['id'=>'of__orders__external_order_number','label'=>'来源订单号','group'=>'订单基础','relation'=>'','attribute'=>'external_order_number','permission'=>'orders.view'],
            ['id'=>'of__orders__source_type','label'=>'订单来源','group'=>'订单基础','relation'=>'','attribute'=>'source_type','permission'=>'orders.view'],
            ['id'=>'of__orders__order_kind','label'=>'订单类型','group'=>'订单基础','relation'=>'','attribute'=>'order_kind','permission'=>'orders.view'],
            ['id'=>'of__orders__order_date','label'=>'订单日期','group'=>'订单基础','relation'=>'','attribute'=>'order_date','permission'=>'orders.view'],
            ['id'=>'of__orders__order_note','label'=>'订单备注','group'=>'订单基础','relation'=>'latestNoteEntry','attribute'=>'body','permission'=>'orders.view','resolver'=>'latest_note'],
            ['id'=>'of__orders__currency','label'=>'订单币种','group'=>'订单基础','relation'=>'','attribute'=>'currency','permission'=>'orders.view'],
            ['id'=>'of__orders__fulfillment_reason','label'=>'补发或履约原因','group'=>'订单基础','relation'=>'','attribute'=>'fulfillment_reason','permission'=>'orders.view'],
            ['id'=>'of__orders__domestic_reject_reason','label'=>'国内驳回原因','group'=>'订单基础','relation'=>'','attribute'=>'domestic_reject_reason','permission'=>'orders.view'],
            ['id'=>'of__order_addresses__recipient_name','label'=>'收件人','group'=>'收件与地址','relation'=>'address','attribute'=>'recipient_name','permission'=>'orders.view'],
            ['id'=>'of__order_addresses__phone','label'=>'收件电话','group'=>'收件与地址','relation'=>'address','attribute'=>'phone','permission'=>'orders.view'],
            ['id'=>'of__order_addresses__country','label'=>'收件国家代码','group'=>'收件与地址','relation'=>'address','attribute'=>'country','permission'=>'orders.view'],
            ['id'=>'of__order_addresses__province_state','label'=>'省州','group'=>'收件与地址','relation'=>'address','attribute'=>'province_state','permission'=>'orders.view'],
            ['id'=>'of__order_addresses__city','label'=>'城市','group'=>'收件与地址','relation'=>'address','attribute'=>'city','permission'=>'orders.view'],
            ['id'=>'of__order_addresses__address_line_1','label'=>'地址第一行','group'=>'收件与地址','relation'=>'address','attribute'=>'address_line_1','permission'=>'orders.view'],
            ['id'=>'of__order_addresses__address_line_2','label'=>'地址第二行','group'=>'收件与地址','relation'=>'address','attribute'=>'address_line_2','permission'=>'orders.view'],
            ['id'=>'of__order_addresses__postal_code','label'=>'邮编','group'=>'收件与地址','relation'=>'address','attribute'=>'postal_code','permission'=>'orders.view'],
            ['id'=>'of__order_addresses__recipient_customs_id','label'=>'收件税号','group'=>'收件与地址','relation'=>'address','attribute'=>'recipient_customs_id','permission'=>'orders.view'],
            ['id'=>'of__order_items__product_summary','label'=>'下单商品名称','group'=>'商品明细','relation'=>'items','attribute'=>'product_summary','permission'=>'orders.view'],
            ['id'=>'of__order_items__quantity','label'=>'数量','group'=>'商品明细','relation'=>'items','attribute'=>'quantity','permission'=>'orders.view'],
            ['id'=>'of__shipments__shipment_status','label'=>'发货状态','group'=>'发货信息','relation'=>'shipment','attribute'=>'shipment_status','permission'=>'orders.view'],
            ['id'=>'of__shipments__carrier','label'=>'物流商','group'=>'发货信息','relation'=>'shipment','attribute'=>'carrier','permission'=>'orders.view'],
            ['id'=>'of__shipments__service','label'=>'运输服务类型','group'=>'发货信息','relation'=>'shipment','attribute'=>'service','permission'=>'orders.view'],
            ['id'=>'of__shipments__tracking_number','label'=>'物流单号','group'=>'发货信息','relation'=>'shipment','attribute'=>'tracking_number','permission'=>'orders.view'],
            ['id'=>'of__shipments__shipped_at','label'=>'发货时间','group'=>'发货信息','relation'=>'shipment','attribute'=>'shipped_at','permission'=>'orders.view'],
            ['id'=>'of__tracking__status','label'=>'物流进度','group'=>'物流追踪','relation'=>'shipment.billingEvidence','attribute'=>'status','permission'=>'orders.view','resolver'=>'tracking_progress'],
            ['id'=>'of__tracking__updated_at','label'=>'最近物流更新时间','group'=>'物流追踪','relation'=>'shipment.billingEvidence','attribute'=>'updated_at','permission'=>'orders.view','resolver'=>'tracking_progress'],
            ['id'=>'of__tracking__description','label'=>'物流最新轨迹描述','group'=>'物流追踪','relation'=>'shipment.billingEvidence','attribute'=>'description','permission'=>'orders.view','resolver'=>'tracking_progress'],
            ['id'=>'of__tracking__days','label'=>'运输天数','group'=>'物流追踪','relation'=>'shipment.billingEvidence','attribute'=>'days','permission'=>'orders.view','resolver'=>'tracking_progress'],
            ['id'=>'of__shipments__logistics_note','label'=>'物流备注','group'=>'发货信息','relation'=>'shipment','attribute'=>'logistics_note','permission'=>'orders.view'],
            ['id'=>'of__order_financials__discount_amount','label'=>'折扣金额','group'=>'财务信息','relation'=>'financials','attribute'=>'discount_amount','permission'=>'analysis.view'],
            ['id'=>'of__order_financials__shipping_revenue','label'=>'运费收入','group'=>'财务信息','relation'=>'financials','attribute'=>'shipping_revenue','permission'=>'analysis.view'],
            ['id'=>'of__order_financials__amount_paid','label'=>'实付金额','group'=>'财务信息','relation'=>'financials','attribute'=>'amount_paid','permission'=>'analysis.view'],
            ['id'=>'of__order_financials__refund_amount','label'=>'退款金额','group'=>'财务信息','relation'=>'financials','attribute'=>'refund_amount','permission'=>'analysis.view'],
            ['id'=>'of__order_financials__tax_collected','label'=>'收取税费','group'=>'财务信息','relation'=>'financials','attribute'=>'tax_collected','permission'=>'analysis.view'],
            ['id'=>'of__order_financials__payment_method','label'=>'支付方式','group'=>'财务信息','relation'=>'financials','attribute'=>'payment_method','permission'=>'analysis.view'],
            ['id'=>'of__order_financials__paid_at','label'=>'支付时间','group'=>'财务信息','relation'=>'financials','attribute'=>'paid_at','permission'=>'analysis.view'],
            ['id'=>'of__order_financials__reconciliation_status','label'=>'对账状态','group'=>'财务信息','relation'=>'financials','attribute'=>'reconciliation_status','permission'=>'analysis.view'],
            ['id'=>'of__order_addresses__email','label'=>'收件邮箱','group'=>'收件与地址','relation'=>'address','attribute'=>'email','permission'=>'system.permissions.manage'],
            ['id'=>'of__order_addresses__company','label'=>'收件公司','group'=>'收件与地址','relation'=>'address','attribute'=>'company','permission'=>'system.permissions.manage'],
            ['id'=>'of__oversea_warehouse_reviews__status','label'=>'海外审核状态','group'=>'海外仓审核','relation'=>'overseaWarehouseReview','attribute'=>'status','permission'=>'logistics.view'],
            ['id'=>'of__oversea_warehouse_reviews__note','label'=>'海外审核备注','group'=>'海外仓审核','relation'=>'overseaWarehouseReview','attribute'=>'note','permission'=>'logistics.view'],
            ['id'=>'of__procurement_orders__procurement_number','label'=>'采购单号','group'=>'外采订单','relation'=>'procurementOrder','attribute'=>'procurement_number','permission'=>'procurement.view'],
            ['id'=>'of__derived__effective_contact_name','label'=>'联络人','group'=>'人员','relation'=>'','attribute'=>'contact_user_name','permission'=>'orders.view','resolver'=>'contact'],
            ['id'=>'of__derived__effective_route_name','label'=>'所属仓库','group'=>'分仓','relation'=>'shipment.warehouse','attribute'=>'name','permission'=>'orders.view','resolver'=>'route'],
            ['id'=>'of__derived__domestic_business_date','label'=>'国内业务成交日期（月日）','group'=>'业务日期','relation'=>'','attribute'=>'date','permission'=>'orders.view','resolver'=>'business_date'],
            ['id'=>'of__derived__workflow_zh','label'=>'业务状态','group'=>'业务状态','relation'=>'','attribute'=>'zh','permission'=>'orders.view','resolver'=>'workflow'],
            ['id'=>'of__derived__warehouse_sku','label'=>'仓库履约SKU','group'=>'商品明细','relation'=>'items.product','attribute'=>'sku','permission'=>'orders.view','resolver'=>'item'],
            ['id'=>'of__derived__sku_display','label'=>'显示SKU','group'=>'商品明细','relation'=>'items.product','attribute'=>'label','permission'=>'orders.view','resolver'=>'item'],
            ['id'=>'of__warehouse_dispatch_states__status','label'=>'推单状态','group'=>'物流推单状态','relation'=>'','attribute'=>'status','permission'=>'logistics.view','resolver'=>'evidence','table'=>'warehouse_dispatch_states','scope'=>'shipment_order'],
            ['id'=>'of__warehouse_dispatch_states__provider_order_no','label'=>'仓库OMS订单号','group'=>'物流推单状态','relation'=>'','attribute'=>'provider_order_no','permission'=>'logistics.view','resolver'=>'evidence','table'=>'warehouse_dispatch_states','scope'=>'shipment_order'],
            ['id'=>'of__shipment_carrier_billing__chargeable_weight_kg','label'=>'尾程物流账单 · 计费重量kg','group'=>'尾程账单','relation'=>'','attribute'=>'chargeable_weight_kg','permission'=>'analysis.view','resolver'=>'evidence','table'=>'shipment_carrier_billing','scope'=>'shipment'],
            ['id'=>'of__shipment_carrier_billing__actual_cost','label'=>'尾程物流账单 · 实际费用','group'=>'尾程账单','relation'=>'','attribute'=>'actual_cost','permission'=>'analysis.view','resolver'=>'evidence','table'=>'shipment_carrier_billing','scope'=>'shipment'],
            ['id'=>'of__shipment_carrier_billing__currency','label'=>'尾程物流账单 · 币种','group'=>'尾程账单','relation'=>'','attribute'=>'currency','permission'=>'analysis.view','resolver'=>'evidence','table'=>'shipment_carrier_billing','scope'=>'shipment'],
            ['id'=>'of__shipment_carrier_billing__delivery_status','label'=>'尾程物流账单 · 妥投状态','group'=>'尾程账单','relation'=>'','attribute'=>'delivery_status','permission'=>'analysis.view','resolver'=>'evidence','table'=>'shipment_carrier_billing','scope'=>'shipment'],
            ['id'=>'of__derived__finance_profit_status','label'=>'利润确认状态','group'=>'财务计算','relation'=>'financials','attribute'=>'profit_status','permission'=>'analysis.view','resolver'=>'finance_summary'],
            ['id'=>'of__derived__finance_net_revenue','label'=>'净收入','group'=>'财务计算','relation'=>'financials','attribute'=>'net_revenue','permission'=>'analysis.view','resolver'=>'finance_summary'],
            ['id'=>'of__derived__finance_total_cost','label'=>'总成本','group'=>'财务计算','relation'=>'financials','attribute'=>'total_cost','permission'=>'analysis.view','resolver'=>'finance_summary'],
            ['id'=>'of__derived__finance_contribution_profit','label'=>'贡献利润','group'=>'财务计算','relation'=>'financials','attribute'=>'contribution_profit','permission'=>'analysis.view','resolver'=>'finance_summary'],
            ['id'=>'of__derived__finance_margin','label'=>'贡献利润率（比例）','group'=>'财务计算','relation'=>'financials','attribute'=>'margin','permission'=>'analysis.view','resolver'=>'finance_summary'],
        ];
    }

    private function allowed(Authenticatable $actor, bool $completeSync = false, string $namespace = ''): array
    {
        if (! $actor->can('orders.view')) return [];
        $definitions = $this->definitions();
        if (!in_array($namespace, ['grid.orders.master.v1','grid.orders.customer.global.v1','grid.orders.collaboration.global.v1','grid.orders.kol.global.v1','grid.orders.procurement.global.v1'],true)) {
            $definitions=array_values(array_filter($definitions,fn ($f)=>($f['resolver'] ?? null)!=='tracking_progress'));
        }
        // Sync uses the complete order master catalogue, including the few
        // master native columns not otherwise represented in the registry.
        if ($completeSync) {
            $definitions = [...$definitions,
                ['id'=>'of__orders__order_status','label'=>'真实订单状态','group'=>'订单基础','relation'=>'','attribute'=>'order_status','permission'=>'orders.view'],
                ['id'=>'of__derived__order_owner_name','label'=>'负责人','group'=>'人员','relation'=>'owner','attribute'=>'name','permission'=>'orders.view'],
                ['id'=>'of__derived__collaboration_partner_name','label'=>'合作商','group'=>'订单基础','relation'=>'collaborationPartner','attribute'=>'name','permission'=>'orders.view'],
                ['id'=>'of__derived__material_full_name','label'=>'库存表名称','group'=>'商品明细','relation'=>'items.product','attribute'=>'material_full_name','permission'=>'orders.view','resolver'=>'item'],
            ];
        }
        $granted = [];
        foreach (array_unique(array_column($definitions, 'permission')) as $permission) $granted[$permission] = $actor->can($permission);
        return array_values(array_filter($definitions, fn (array $f): bool => $granted[$f['permission']] ?? false));
    }

    /** Trusted existing page collection ONLY. Never pass unscoped request IDs. */
    public function forPage(Request $request, Collection $scopedOrders, string $namespace, ?array $surfaceFields = null): ?array
    {
        if (! self::enabled()) return null;
        $actor = $request->user();
        if (! $actor) return null;
        $completeSync = in_array($namespace, ['grid.sync.orders.global.v2', 'grid.sync.orders.global.mobile.v2'], true);
        $fields = $this->allowed($actor, $completeSync, $namespace);
        if ($surfaceFields !== null) $fields = array_values(array_filter($fields,fn ($f) => in_array($f['id'],$surfaceFields,true)));
        if ($fields === []) return null;
        $catalog = array_map(fn (array $f): array => [
            'id'=>$f['id'], 'label'=>$f['label'], 'group'=>$f['group'],
        ], $fields);
        $catalogRevision = hash('sha256', implode("\n", array_column($catalog, 'id')));
        // The only client input is a list of canonical IDs. Intersect with
        // actor-authorized registry metadata before any relation is loaded.
        $requested = $request->query('order_fields');
        if (is_string($requested)) {
            $selected = $requested === '' ? [] : explode(',', substr($requested, 0, 16000));
            // Compact selection avoids exceeding proxy URL limits when selecting
            // hundreds of fields. Digest binds the bit positions to this actor's
            // current authorized catalogue; stale or malformed input fails closed.
            if (str_starts_with($requested, 'b1.')) {
                $parts = explode('.', $requested);
                $bits = $parts[2] ?? '';
                $selected = [];
                if (count($parts) === 3 && hash_equals($catalogRevision, $parts[1])
                    && strlen($bits) === (int) ceil(count($catalog) / 4)
                    && ctype_xdigit($bits)) {
                    foreach ($catalog as $index => $field) {
                        if ((hexdec($bits[intdiv($index, 4)]) & (1 << ($index % 4))) !== 0) $selected[] = $field['id'];
                    }
                }
            }
        } else {
            $saved = UserUiPreference::query()->where('user_id', $actor->getAuthIdentifier())
                ->where('namespace', $namespace)->value('value');
            $savedColumns = is_array($saved) ? ($saved['columns'] ?? []) : [];
            if (is_array($saved) && is_array($saved['compactColumns'] ?? null)) {
                $savedColumns = array_map(fn ($c) => is_array($c) ? ['colId'=>$c[0] ?? null,'hide'=>($c[1] ?? 1) === 1] : [], $saved['compactColumns']);
            }
            $selected = collect($savedColumns)
                ->filter(fn ($c) => is_array($c) && ($c['hide'] ?? false) === false && is_string($c['colId'] ?? null))
                ->pluck('colId')->all();
            if ($completeSync && ! is_array($saved)) $selected = array_column($catalog, 'id');
        }
        $fields = array_values(array_filter($fields, fn (array $f): bool => in_array($f['id'], $selected, true)));
        $selected = array_column($fields, 'id');
        sort($selected, SORT_STRING);
        if ($fields === []) return ['catalog'=>$catalog,'catalogRevision'=>$catalogRevision,'selected'=>[],'values'=>[]];
        $ids = $scopedOrders->filter(fn ($o) => $o instanceof Order)->pluck('id')->unique()->values();
        if ($ids->count() > 200) return null; // retain existing bounded all-rows fallback
        if ($ids->isEmpty()) return ['catalog'=>$catalog,'catalogRevision'=>$catalogRevision,'selected'=>$selected,'values'=>[]];
        $relations = array_values(array_unique(array_filter(array_column($fields, 'relation'))));
        $collaborationTracking = $namespace === 'grid.orders.collaboration.global.v1'
            && array_intersect($selected, ['of__shipments__carrier', 'of__shipments__tracking_number']) !== [];
        if ($collaborationTracking) $relations[] = 'collaborationTrackingChildren.shipment';
        if (in_array('tracking_progress',array_column($fields,'resolver'),true)) $relations[]='collaborationTrackingChildren.shipment.billingEvidence';
        if (in_array('finance_summary', array_column($fields,'resolver'), true)) $relations[] = 'costEntries';
        $needsBusinessDate = in_array('business_date',array_column($fields,'resolver'),true);
        if ($needsBusinessDate) $relations=array_merge($relations,['financials','kolCollaboration','fulfillmentParent.financials','fulfillmentParent.kolCollaboration']);
        $needsWorkflow = in_array('workflow',array_column($fields,'resolver'),true);
        if ($needsWorkflow) $relations=array_merge($relations,[
            'shipment.warehouse','shipment.overseaReview','operationalMarkers','fulfillmentAllocation',
            'fulfillmentParent.operationalMarkers','originalFulfillmentChildren.shipment.warehouse',
            'originalFulfillmentChildren.shipment.overseaReview','originalFulfillmentChildren.operationalMarkers',
            'originalFulfillmentChildren.fulfillmentParent.operationalMarkers',
        ]);

        // Fresh models avoid partially-selected eager relations in legacy lists.
        $orders = Order::withTrashed()->whereKey($ids->all())->with([
            ...$relations,
            'fulfillmentParent'=>fn ($q) => $q->withTrashed()->select('id','order_kind','owner_id','deleted_at','archived_at','operational_archived_at','routing_warehouse_code','workflow_status','source_type','order_date','created_at'),
        ])->get();
        $resolvers = array_column($fields, 'resolver');
        if (in_array('contact', $resolvers, true)) app(OrderContactProjection::class)->prime($orders);
        $metadata = app(\App\Modules\Products\Application\ProductOrderItemMetadata::class);
        $fallback = in_array('item', $resolvers, true) ? $metadata->fallbackProductsForOrders($orders) : [];
        $values = [];
        $canTrash = $actor->can('system.permissions.manage');
        $kolOnly = KolOrderAccessScope::isKolOnly($actor);
        $ownerOnly = KolOrderAccessScope::isOwnerOnly($actor);
        $orders = $orders->filter(function (Order $order) use ($actor, $canTrash, $kolOnly, $ownerOnly): bool {
            $parent = $order->fulfillmentParent;
            if (! $canTrash && ($order->trashed() || $order->archived_at !== null || $parent?->trashed() || $parent?->archived_at !== null)) return false;
            // The detail authority is the parent for derived fulfillment.
            $authority = $order->order_kind === OrderKind::FulfillmentDerived ? $parent : $order;
            if (! $authority) return false;
            if ($kolOnly && ($authority->order_kind !== OrderKind::KolFulfillment || ($ownerOnly && (int)$authority->owner_id !== (int)$actor->getAuthIdentifier()))) return false;
            return true;
        });
        $evidence = $this->evidenceForOrders($fields, $orders->pluck('id')->all());
        foreach ($orders as $order) {
            $row = [];
            $financeSummary = null;
            $workflowProjection = null;
            $businessDate = null;
            $tracking = $collaborationTracking ? CollaborationShipmentTracking::forOrder($order) : null;
            foreach ($fields as $f) {
                if ($tracking !== null && in_array($f['id'], ['of__shipments__carrier', 'of__shipments__tracking_number'], true)) {
                    $row[$f['id']] = $tracking[$f['attribute']];
                    continue;
                }
                // Derived order profit is not separately authorized by the detail view.
                if ($f['permission'] === 'analysis.view' && $order->order_kind === OrderKind::FulfillmentDerived) {
                    $row[$f['id']] = null;
                    continue;
                }
                $resolver = $f['resolver'] ?? null;
                if ($resolver === 'tracking_progress') {
                    $row[$f['id']]=\App\Modules\Logistics\Application\TrackingProgress::listField($order,$f['attribute']);
                    continue;
                }
                if ($resolver === 'finance_summary') {
                    if ($order->order_kind !== OrderKind::Customer) {
                        $row[$f['id']] = null;
                        continue;
                    }
                    $financeSummary ??= app(\App\Modules\Finance\Application\OrderAnalysisService::class)->summary($order);
                    $row[$f['id']] = $this->scalar($financeSummary[$f['attribute']] ?? null);
                    continue;
                }
                if ($resolver === 'evidence') {
                    $row[$f['id']] = ($evidence[$f['table']][(string)$order->id] ?? collect())
                        ->map(fn ($record): array => ['record_id'=>$record->id,'value'=>$this->scalar($record->{$f['attribute']} ?? null)])->values()->all();
                    continue;
                }
                if ($resolver === 'business_date') {
                    $businessDate ??= app(OrderBusinessDateResolver::class)->domesticReview($order);
                    $row[$f['id']] = $this->scalar($businessDate[$f['attribute']] ?? null);
                    continue;
                }
                if ($resolver === 'workflow') {
                    $workflowProjection ??= app(OrderWorkflowStatusProjection::class)->for($order);
                    $row[$f['id']] = $this->scalar($workflowProjection[$f['attribute']] ?? null);
                    continue;
                }
                if ($resolver === 'latest_note') {
                    $row[$f['id']] = $this->scalar($order->latestNoteEntry?->body ?: $order->order_note);
                    continue;
                }
                if ($resolver === 'contact' || $resolver === 'route') {
                    $projection = $resolver === 'contact'
                        ? app(OrderContactProjection::class)->for($order)
                        : app(OrderWarehouseRouting::class)->project($order);
                    $row[$f['id']] = $this->scalar($projection[$f['attribute']] ?? null);
                    continue;
                }
                if ($resolver === 'item') {
                    $row[$f['id']] = $order->items->sortBy('id')->map(function ($item) use ($f, $metadata, $fallback): array {
                        $product = $metadata->productForItem($item, $fallback);
                        $value = match ($f['attribute']) {
                            'sku' => \App\Modules\Logistics\Application\WarehouseSkuPresentation::sku($item),
                            'label' => \App\Modules\Logistics\Application\WarehouseSkuPresentation::label($item, $product),
                            'material_full_name' => \App\Modules\Logistics\Application\WarehouseSkuPresentation::compactMaterialName($product?->material_full_name),
                            default => null,
                        };
                        return ['record_id'=>$item->id, 'value'=>$this->scalar($value)];
                    })->values()->all();
                    continue;
                }
                $related = $order;
                foreach (array_filter(explode('.', $f['relation'])) as $segment) {
                    $related = $related instanceof Model && $related->relationLoaded($segment) ? $related->getRelation($segment) : null;
                }
                $value = fn (Model $m) => $this->scalar($m->getAttribute($f['attribute']));
                $row[$f['id']] = $related instanceof Collection
                    ? $related->sortBy('id')->map(fn (Model $m): array => ['record_id'=>$m->getKey(),'value'=>$value($m)])->values()->all()
                    : ($related instanceof Model ? $value($related) : null);
            }
            $values[(string)$order->id] = $row;
        }
        return ['catalog'=>$catalog,'catalogRevision'=>$catalogRevision,'selected'=>$selected,'values'=>$values];
    }

    /**
     * Read only selected columns from explicitly registered local evidence
     * tables. Scope keys come from already-authorized page rows, never the URL.
     * Each source table is queried once and histories retain record identity.
     */
    private function evidenceForOrders(array $fields, array $orderIds): array
    {
        if ($orderIds === []) return [];
        $byTable = collect($fields)->filter(fn ($f) => ($f['resolver'] ?? null)==='evidence')->groupBy('table');
        $result = [];
        foreach ($byTable as $table => $definitions) {
            $scope=$definitions->first()['scope'];
            $query=\Illuminate\Support\Facades\DB::table($table.' as t');
            if ($scope==='order') $orderKey='t.order_id';
            elseif (in_array($scope,['shipment','shipment_order'],true)) {
                $query->join('shipments as s','s.id','=','t.shipment_id');
                if ($scope==='shipment_order') $query->whereColumn('s.order_id','t.order_id');
                $orderKey='s.order_id';
            } else throw new \LogicException('Unregistered order business field scope');
            $columns=$definitions->pluck('attribute')->push('id')->unique()->map(fn($name)=>'t.'.$name)->all();
            $result[$table]=$query->whereIn($orderKey,$orderIds)->orderBy('t.id')->get([...$columns,$orderKey.' as scope_order_id'])->groupBy('scope_order_id')->all();
        }
        return $result;
    }

    private function scalar(mixed $v): string|int|float|bool|null
    {
        if ($v instanceof \BackedEnum) return $v->value;
        if ($v instanceof \DateTimeInterface) return $v->format(DATE_ATOM);
        return is_scalar($v) ? $v : null;
    }
}
