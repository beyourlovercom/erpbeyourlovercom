<?php

namespace App\Modules\Orders\Application;

use App\Modules\Orders\Infrastructure\Models\Order;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use App\Modules\Shell\Infrastructure\Models\UserUiPreference;

/**
 * R5.3 F2 isolated pilot. Not the final exhaustive directory.
 * Only explicit typed field definitions; no client-supplied paths/SQL, no raw
 * model serialization, no independent route accepting arbitrary order IDs.
 */
final class OrderFieldRegistry
{
    public static function enabled(): bool
    {
        return app()->environment(['local', 'testing']) && (bool) config('order_field_registry.pilot', false);
    }

    private function definitions(): array
    {
        return [
            ['id'=>'of__orders__id','label'=>'ERP数据库订单ID','group'=>'订单基础','relation'=>'','attribute'=>'id','permission'=>'orders.view'],
            ['id'=>'of__orders__internal_order_number','label'=>'ERP内部单号','group'=>'订单基础','relation'=>'','attribute'=>'internal_order_number','permission'=>'orders.view'],
            ['id'=>'of__orders__erp_order_id','label'=>'ERP前台订单号','group'=>'订单基础','relation'=>'','attribute'=>'erp_order_id','permission'=>'orders.view'],
            ['id'=>'of__orders__external_order_number','label'=>'来源订单号','group'=>'订单基础','relation'=>'','attribute'=>'external_order_number','permission'=>'orders.view'],
            ['id'=>'of__orders__source_type','label'=>'订单来源代码','group'=>'订单基础','relation'=>'','attribute'=>'source_type','permission'=>'orders.view'],
            ['id'=>'of__orders__order_kind','label'=>'订单类型','group'=>'订单基础','relation'=>'','attribute'=>'order_kind','permission'=>'orders.view'],
            ['id'=>'of__orders__order_date','label'=>'订单日期','group'=>'订单基础','relation'=>'','attribute'=>'order_date','permission'=>'orders.view'],
            ['id'=>'of__orders__order_note','label'=>'原始订单备注','group'=>'订单基础','relation'=>'','attribute'=>'order_note','permission'=>'orders.view'],
            ['id'=>'of__orders__owner_id','label'=>'负责人ID','group'=>'订单基础','relation'=>'','attribute'=>'owner_id','permission'=>'orders.view'],
            ['id'=>'of__orders__contact_user_id','label'=>'存储联络人ID','group'=>'订单基础','relation'=>'','attribute'=>'contact_user_id','permission'=>'orders.view'],
            ['id'=>'of__orders__customer_id','label'=>'客户ID','group'=>'订单基础','relation'=>'','attribute'=>'customer_id','permission'=>'orders.view'],
            ['id'=>'of__orders__kol_id','label'=>'网红ID','group'=>'订单基础','relation'=>'','attribute'=>'kol_id','permission'=>'orders.view'],
            ['id'=>'of__orders__order_status','label'=>'原始订单状态','group'=>'订单基础','relation'=>'','attribute'=>'order_status','permission'=>'orders.view'],
            ['id'=>'of__orders__currency','label'=>'订单币种','group'=>'订单基础','relation'=>'','attribute'=>'currency','permission'=>'orders.view'],
            ['id'=>'of__orders__workflow_status','label'=>'存储工作流状态','group'=>'订单基础','relation'=>'','attribute'=>'workflow_status','permission'=>'orders.view'],
            ['id'=>'of__orders__workflow_revision','label'=>'工作流版本','group'=>'订单基础','relation'=>'','attribute'=>'workflow_revision','permission'=>'orders.view'],
            ['id'=>'of__orders__routing_warehouse_code','label'=>'存储分仓代码','group'=>'订单基础','relation'=>'','attribute'=>'routing_warehouse_code','permission'=>'orders.view'],
            ['id'=>'of__orders__routing_revision','label'=>'分仓版本','group'=>'订单基础','relation'=>'','attribute'=>'routing_revision','permission'=>'orders.view'],
            ['id'=>'of__orders__fulfillment_parent_id','label'=>'母订单ID','group'=>'订单基础','relation'=>'','attribute'=>'fulfillment_parent_id','permission'=>'orders.view'],
            ['id'=>'of__orders__fulfillment_suffix','label'=>'子单后缀','group'=>'订单基础','relation'=>'','attribute'=>'fulfillment_suffix','permission'=>'orders.view'],
            ['id'=>'of__orders__fulfillment_role','label'=>'履约角色','group'=>'订单基础','relation'=>'','attribute'=>'fulfillment_role','permission'=>'orders.view'],
            ['id'=>'of__orders__fulfillment_origin_id','label'=>'原履约单ID','group'=>'订单基础','relation'=>'','attribute'=>'fulfillment_origin_id','permission'=>'orders.view'],
            ['id'=>'of__orders__fulfillment_reason','label'=>'补发或履约原因','group'=>'订单基础','relation'=>'','attribute'=>'fulfillment_reason','permission'=>'orders.view'],
            ['id'=>'of__orders__fulfillment_note','label'=>'履约备注','group'=>'订单基础','relation'=>'','attribute'=>'fulfillment_note','permission'=>'orders.view'],
            ['id'=>'of__orders__domestic_reject_reason','label'=>'国内驳回原因','group'=>'订单基础','relation'=>'','attribute'=>'domestic_reject_reason','permission'=>'orders.view'],
            ['id'=>'of__orders__domestic_rejected_at','label'=>'国内驳回时间','group'=>'订单基础','relation'=>'','attribute'=>'domestic_rejected_at','permission'=>'orders.view'],
            ['id'=>'of__orders__domestic_rejected_by','label'=>'国内驳回人ID','group'=>'订单基础','relation'=>'','attribute'=>'domestic_rejected_by','permission'=>'orders.view'],
            ['id'=>'of__orders__collaboration_partner_id','label'=>'合作经销商ID','group'=>'订单基础','relation'=>'','attribute'=>'collaboration_partner_id','permission'=>'orders.view'],
            ['id'=>'of__orders__created_at','label'=>'创建时间','group'=>'订单基础','relation'=>'','attribute'=>'created_at','permission'=>'orders.view'],
            ['id'=>'of__orders__updated_at','label'=>'更新时间','group'=>'订单基础','relation'=>'','attribute'=>'updated_at','permission'=>'orders.view'],
            ['id'=>'of__orders__operational_archived_at','label'=>'业务归档时间','group'=>'订单基础','relation'=>'','attribute'=>'operational_archived_at','permission'=>'orders.view'],
            ['id'=>'of__orders__operational_archived_by','label'=>'业务归档人ID','group'=>'订单基础','relation'=>'','attribute'=>'operational_archived_by','permission'=>'orders.view'],
            ['id'=>'of__order_addresses__recipient_name','label'=>'收件人','group'=>'收件与地址','relation'=>'address','attribute'=>'recipient_name','permission'=>'orders.view'],
            ['id'=>'of__order_addresses__phone','label'=>'收件电话','group'=>'收件与地址','relation'=>'address','attribute'=>'phone','permission'=>'orders.view'],
            ['id'=>'of__order_addresses__country','label'=>'收件国家代码','group'=>'收件与地址','relation'=>'address','attribute'=>'country','permission'=>'orders.view'],
            ['id'=>'of__order_addresses__province_state','label'=>'省州','group'=>'收件与地址','relation'=>'address','attribute'=>'province_state','permission'=>'orders.view'],
            ['id'=>'of__order_addresses__city','label'=>'城市','group'=>'收件与地址','relation'=>'address','attribute'=>'city','permission'=>'orders.view'],
            ['id'=>'of__order_addresses__address_line_1','label'=>'地址第一行','group'=>'收件与地址','relation'=>'address','attribute'=>'address_line_1','permission'=>'orders.view'],
            ['id'=>'of__order_addresses__address_line_2','label'=>'地址第二行','group'=>'收件与地址','relation'=>'address','attribute'=>'address_line_2','permission'=>'orders.view'],
            ['id'=>'of__order_addresses__postal_code','label'=>'邮编','group'=>'收件与地址','relation'=>'address','attribute'=>'postal_code','permission'=>'orders.view'],
            ['id'=>'of__order_addresses__recipient_customs_id','label'=>'收件税号','group'=>'收件与地址','relation'=>'address','attribute'=>'recipient_customs_id','permission'=>'orders.view'],
            ['id'=>'of__order_items__id','label'=>'商品行ID','group'=>'商品明细','relation'=>'items','attribute'=>'id','permission'=>'orders.view'],
            ['id'=>'of__order_items__product_id','label'=>'关联产品ID','group'=>'商品明细','relation'=>'items','attribute'=>'product_id','permission'=>'orders.view'],
            ['id'=>'of__order_items__product_summary','label'=>'订单商品名称快照','group'=>'商品明细','relation'=>'items','attribute'=>'product_summary','permission'=>'orders.view'],
            ['id'=>'of__order_items__sku','label'=>'订单存储SKU','group'=>'商品明细','relation'=>'items','attribute'=>'sku','permission'=>'orders.view'],
            ['id'=>'of__order_items__quantity','label'=>'商品行数量','group'=>'商品明细','relation'=>'items','attribute'=>'quantity','permission'=>'orders.view'],
            ['id'=>'of__order_items__source_sku','label'=>'来源SKU','group'=>'商品明细','relation'=>'items','attribute'=>'source_sku','permission'=>'orders.view'],
            ['id'=>'of__order_items__resolved_fulfillment_sku','label'=>'已解析履约SKU','group'=>'商品明细','relation'=>'items','attribute'=>'resolved_fulfillment_sku','permission'=>'orders.view'],
            ['id'=>'of__order_items__final_sku','label'=>'最终仓库SKU','group'=>'商品明细','relation'=>'items','attribute'=>'final_sku','permission'=>'orders.view'],
            ['id'=>'of__order_items__source_product_id','label'=>'来源产品ID','group'=>'商品明细','relation'=>'items','attribute'=>'source_product_id','permission'=>'orders.view'],
            ['id'=>'of__order_items__source_product_summary','label'=>'来源商品名称快照','group'=>'商品明细','relation'=>'items','attribute'=>'source_product_summary','permission'=>'orders.view'],
            ['id'=>'of__order_items__woocommerce_line_item_id','label'=>'Woo商品行ID','group'=>'商品明细','relation'=>'items','attribute'=>'woocommerce_line_item_id','permission'=>'orders.view'],
            ['id'=>'of__shipments__id','label'=>'发货记录ID','group'=>'发货信息','relation'=>'shipment','attribute'=>'id','permission'=>'orders.view'],
            ['id'=>'of__shipments__shipment_status','label'=>'发货状态','group'=>'发货信息','relation'=>'shipment','attribute'=>'shipment_status','permission'=>'orders.view'],
            ['id'=>'of__shipments__carrier','label'=>'物流商','group'=>'发货信息','relation'=>'shipment','attribute'=>'carrier','permission'=>'orders.view'],
            ['id'=>'of__shipments__service','label'=>'运输服务类型','group'=>'发货信息','relation'=>'shipment','attribute'=>'service','permission'=>'orders.view'],
            ['id'=>'of__shipments__tracking_number','label'=>'物流单号','group'=>'发货信息','relation'=>'shipment','attribute'=>'tracking_number','permission'=>'orders.view'],
            ['id'=>'of__shipments__shipped_at','label'=>'发货时间','group'=>'发货信息','relation'=>'shipment','attribute'=>'shipped_at','permission'=>'orders.view'],
            ['id'=>'of__shipments__logistics_note','label'=>'物流备注','group'=>'发货信息','relation'=>'shipment','attribute'=>'logistics_note','permission'=>'orders.view'],
            ['id'=>'of__shipments__handled_by','label'=>'物流操作人ID','group'=>'发货信息','relation'=>'shipment','attribute'=>'handled_by','permission'=>'orders.view'],
            ['id'=>'of__shipments__warehouse_id','label'=>'实际发货仓ID','group'=>'发货信息','relation'=>'shipment','attribute'=>'warehouse_id','permission'=>'orders.view'],
            ['id'=>'of__shipments__warehouse_selection_source','label'=>'实际发货仓选择来源','group'=>'发货信息','relation'=>'shipment','attribute'=>'warehouse_selection_source','permission'=>'orders.view'],
            ['id'=>'of__shipments__carrier_selection_source','label'=>'物流商选择来源','group'=>'发货信息','relation'=>'shipment','attribute'=>'carrier_selection_source','permission'=>'orders.view'],
            ['id'=>'of__shipments__carrier_service_id','label'=>'运输服务ID','group'=>'发货信息','relation'=>'shipment','attribute'=>'carrier_service_id','permission'=>'orders.view'],
            ['id'=>'of__order_financials__merchandise_list_amount','label'=>'商品原价金额','group'=>'财务信息','relation'=>'financials','attribute'=>'merchandise_list_amount','permission'=>'analysis.view'],
            ['id'=>'of__order_financials__discount_amount','label'=>'折扣金额','group'=>'财务信息','relation'=>'financials','attribute'=>'discount_amount','permission'=>'analysis.view'],
            ['id'=>'of__order_financials__shipping_revenue','label'=>'运费收入','group'=>'财务信息','relation'=>'financials','attribute'=>'shipping_revenue','permission'=>'analysis.view'],
            ['id'=>'of__order_financials__amount_paid','label'=>'实付金额','group'=>'财务信息','relation'=>'financials','attribute'=>'amount_paid','permission'=>'analysis.view'],
            ['id'=>'of__order_financials__refund_amount','label'=>'退款金额','group'=>'财务信息','relation'=>'financials','attribute'=>'refund_amount','permission'=>'analysis.view'],
            ['id'=>'of__order_financials__currency','label'=>'财务币种','group'=>'财务信息','relation'=>'financials','attribute'=>'currency','permission'=>'analysis.view'],
            ['id'=>'of__order_financials__tax_collected','label'=>'收取税费','group'=>'财务信息','relation'=>'financials','attribute'=>'tax_collected','permission'=>'analysis.view'],
            ['id'=>'of__order_financials__provider_order_total','label'=>'来源订单总额','group'=>'财务信息','relation'=>'financials','attribute'=>'provider_order_total','permission'=>'analysis.view'],
            ['id'=>'of__order_financials__refund_tax','label'=>'退款税费','group'=>'财务信息','relation'=>'financials','attribute'=>'refund_tax','permission'=>'analysis.view'],
            ['id'=>'of__order_financials__payment_method','label'=>'支付方式','group'=>'财务信息','relation'=>'financials','attribute'=>'payment_method','permission'=>'analysis.view'],
            ['id'=>'of__order_financials__paid_at','label'=>'支付时间','group'=>'财务信息','relation'=>'financials','attribute'=>'paid_at','permission'=>'analysis.view'],
            ['id'=>'of__order_financials__provider','label'=>'财务数据来源平台','group'=>'财务信息','relation'=>'financials','attribute'=>'provider','permission'=>'analysis.view'],
            ['id'=>'of__order_financials__provider_reference','label'=>'财务来源参考号','group'=>'财务信息','relation'=>'financials','attribute'=>'provider_reference','permission'=>'analysis.view'],
            ['id'=>'of__order_financials__provider_order_status','label'=>'来源订单状态','group'=>'财务信息','relation'=>'financials','attribute'=>'provider_order_status','permission'=>'analysis.view'],
            ['id'=>'of__order_financials__provider_modified_at','label'=>'来源订单修改时间','group'=>'财务信息','relation'=>'financials','attribute'=>'provider_modified_at','permission'=>'analysis.view'],
            ['id'=>'of__order_financials__revenue_provenance','label'=>'收入证据来源','group'=>'财务信息','relation'=>'financials','attribute'=>'revenue_provenance','permission'=>'analysis.view'],
            ['id'=>'of__order_financials__completeness_status','label'=>'财务完整性状态','group'=>'财务信息','relation'=>'financials','attribute'=>'completeness_status','permission'=>'analysis.view'],
            ['id'=>'of__order_financials__fx_rate','label'=>'交易汇率','group'=>'财务信息','relation'=>'financials','attribute'=>'fx_rate','permission'=>'analysis.view'],
            ['id'=>'of__order_financials__fx_rate_date','label'=>'交易汇率日期','group'=>'财务信息','relation'=>'financials','attribute'=>'fx_rate_date','permission'=>'analysis.view'],
            ['id'=>'of__order_financials__fx_rate_source','label'=>'交易汇率来源','group'=>'财务信息','relation'=>'financials','attribute'=>'fx_rate_source','permission'=>'analysis.view'],
            ['id'=>'of__order_financials__reconciliation_status','label'=>'对账状态','group'=>'财务信息','relation'=>'financials','attribute'=>'reconciliation_status','permission'=>'analysis.view'],
            ['id'=>'of__order_financials__reconciliation_exception','label'=>'对账异常','group'=>'财务信息','relation'=>'financials','attribute'=>'reconciliation_exception','permission'=>'analysis.view'],
            ['id'=>'of__order_financials__payment_transaction_id','label'=>'支付交易号','group'=>'财务信息','relation'=>'financials','attribute'=>'payment_transaction_id','permission'=>'analysis.view'],
            ['id'=>'of__order_financials__actual_payment_fee','label'=>'实际支付手续费','group'=>'财务信息','relation'=>'financials','attribute'=>'actual_payment_fee','permission'=>'analysis.view'],
            ['id'=>'of__order_financials__actual_payment_fee_source','label'=>'实际手续费来源','group'=>'财务信息','relation'=>'financials','attribute'=>'actual_payment_fee_source','permission'=>'analysis.view'],
            ['id'=>'of__order_financials__actual_payment_fee_status','label'=>'实际手续费状态','group'=>'财务信息','relation'=>'financials','attribute'=>'actual_payment_fee_status','permission'=>'analysis.view'],
            ['id'=>'of__order_addresses__email','label'=>'收件邮箱','group'=>'收件与地址','relation'=>'address','attribute'=>'email','permission'=>'system.permissions.manage'],
            ['id'=>'of__order_addresses__company','label'=>'收件公司','group'=>'收件与地址','relation'=>'address','attribute'=>'company','permission'=>'system.permissions.manage'],
            ['id'=>'of__orders__deleted_at','label'=>'移除时间','group'=>'归档信息','relation'=>'','attribute'=>'deleted_at','permission'=>'system.permissions.manage'],
            ['id'=>'of__orders__archived_at','label'=>'历史归档时间','group'=>'归档信息','relation'=>'','attribute'=>'archived_at','permission'=>'system.permissions.manage'],
            ['id'=>'of__order_items__unit_price','label'=>'商品行单价','group'=>'财务信息','relation'=>'items','attribute'=>'unit_price','permission'=>'analysis.view'],
            ['id'=>'of__order_items__line_revenue','label'=>'商品行收入','group'=>'财务信息','relation'=>'items','attribute'=>'line_revenue','permission'=>'analysis.view'],
        ];
    }

    private function allowed(Authenticatable $actor): array
    {
        if (! $actor->can('orders.view')) return [];
        $granted = [];
        foreach (['orders.view','analysis.view','system.permissions.manage'] as $permission) $granted[$permission] = $actor->can($permission);
        return array_values(array_filter($this->definitions(), fn (array $f): bool => $granted[$f['permission']] ?? false));
    }

    /** Trusted existing page collection ONLY. Never pass unscoped request IDs. */
    public function forPage(Request $request, Collection $scopedOrders, string $namespace): ?array
    {
        if (! self::enabled()) return null;
        $actor = $request->user();
        if (! $actor) return null;
        $fields = $this->allowed($actor);
        if ($fields === []) return null;
        $catalog = array_map(fn (array $f): array => [
            'id'=>$f['id'], 'label'=>$f['label'], 'group'=>$f['group'],
        ], $fields);
        // The only client input is a list of canonical IDs. Intersect with
        // actor-authorized registry metadata before any relation is loaded.
        $requested = $request->query('order_fields');
        if (is_string($requested)) {
            $selected = $requested === '' ? [] : explode(',', substr($requested, 0, 16000));
        } else {
            $saved = UserUiPreference::query()->where('user_id', $actor->getAuthIdentifier())
                ->where('namespace', $namespace)->value('value');
            $selected = collect(is_array($saved) ? ($saved['columns'] ?? []) : [])
                ->filter(fn ($c) => is_array($c) && ($c['hide'] ?? false) === false && is_string($c['colId'] ?? null))
                ->pluck('colId')->all();
        }
        $fields = array_values(array_filter($fields, fn (array $f): bool => in_array($f['id'], $selected, true)));
        $selected = array_column($fields, 'id');
        sort($selected, SORT_STRING);
        if ($fields === []) return ['catalog'=>$catalog,'selected'=>[],'values'=>[]];
        $ids = $scopedOrders->filter(fn ($o) => $o instanceof Order)->pluck('id')->unique()->values();
        if ($ids->count() > 200) return null; // retain existing bounded all-rows fallback
        if ($ids->isEmpty()) return ['catalog'=>$catalog,'selected'=>$selected,'values'=>[]];
        $relations = array_values(array_unique(array_filter(array_column($fields, 'relation'))));
        // Fresh models avoid partially-selected eager relations in legacy lists.
        $orders = Order::withTrashed()->whereKey($ids->all())->with([
            ...$relations,
            'fulfillmentParent'=>fn ($q) => $q->withTrashed()->select('id','order_kind','owner_id','deleted_at','archived_at'),
        ])->get();
        $values = [];
        $canTrash = $actor->can('system.permissions.manage');
        $kolOnly = KolOrderAccessScope::isKolOnly($actor);
        $ownerOnly = KolOrderAccessScope::isOwnerOnly($actor);
        foreach ($orders as $order) {
            $parent = $order->fulfillmentParent;
            if (! $canTrash && ($order->trashed() || $order->archived_at !== null || $parent?->trashed() || $parent?->archived_at !== null)) continue;
            // The detail authority is the parent for derived fulfillment.
            $authority = $order->order_kind === OrderKind::FulfillmentDerived ? $parent : $order;
            if (! $authority) continue;
            if ($kolOnly && ($authority->order_kind !== OrderKind::KolFulfillment || ($ownerOnly && (int)$authority->owner_id !== (int)$actor->getAuthIdentifier()))) continue;
            $row = [];
            foreach ($fields as $f) {
                $related = $f['relation'] === '' ? $order : $order->getRelation($f['relation']);
                $value = fn (Model $m) => $this->scalar($m->getAttribute($f['attribute']));
                $row[$f['id']] = $related instanceof Collection
                    ? $related->sortBy('id')->map(fn (Model $m): array => ['record_id'=>$m->getKey(),'value'=>$value($m)])->values()->all()
                    : ($related instanceof Model ? $value($related) : null);
            }
            $values[(string)$order->id] = $row;
        }
        return ['catalog'=>$catalog,'selected'=>$selected,'values'=>$values];
    }

    private function scalar(mixed $v): string|int|float|bool|null
    {
        if ($v instanceof \BackedEnum) return $v->value;
        if ($v instanceof \DateTimeInterface) return $v->format(DATE_ATOM);
        return is_scalar($v) ? $v : null;
    }
}
