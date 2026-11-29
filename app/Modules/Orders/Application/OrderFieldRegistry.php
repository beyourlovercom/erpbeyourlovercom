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
            ['id'=>'of__orders__deleted_by','label'=>'移除人ID','group'=>'归档与审计','relation'=>'','attribute'=>'deleted_by','permission'=>'system.permissions.manage'],
            ['id'=>'of__orders__archived_by','label'=>'历史归档人ID','group'=>'归档与审计','relation'=>'','attribute'=>'archived_by','permission'=>'system.permissions.manage'],
            ['id'=>'of__order_addresses__id','label'=>'收件地址记录ID','group'=>'收件与地址','relation'=>'address','attribute'=>'id','permission'=>'orders.view'],
            ['id'=>'of__order_addresses__order_id','label'=>'地址所属订单ID','group'=>'收件与地址','relation'=>'address','attribute'=>'order_id','permission'=>'orders.view'],
            ['id'=>'of__order_addresses__created_at','label'=>'地址创建时间','group'=>'收件与地址','relation'=>'address','attribute'=>'created_at','permission'=>'orders.view'],
            ['id'=>'of__order_addresses__updated_at','label'=>'地址更新时间','group'=>'收件与地址','relation'=>'address','attribute'=>'updated_at','permission'=>'orders.view'],
            ['id'=>'of__order_items__order_id','label'=>'商品所属订单ID','group'=>'商品明细','relation'=>'items','attribute'=>'order_id','permission'=>'orders.view'],
            ['id'=>'of__order_items__created_at','label'=>'商品行创建时间','group'=>'商品明细','relation'=>'items','attribute'=>'created_at','permission'=>'orders.view'],
            ['id'=>'of__order_items__updated_at','label'=>'商品行更新时间','group'=>'商品明细','relation'=>'items','attribute'=>'updated_at','permission'=>'orders.view'],
            ['id'=>'of__shipments__order_id','label'=>'发货所属订单ID','group'=>'发货信息','relation'=>'shipment','attribute'=>'order_id','permission'=>'orders.view'],
            ['id'=>'of__shipments__created_at','label'=>'发货记录创建时间','group'=>'发货信息','relation'=>'shipment','attribute'=>'created_at','permission'=>'orders.view'],
            ['id'=>'of__shipments__updated_at','label'=>'发货记录更新时间','group'=>'发货信息','relation'=>'shipment','attribute'=>'updated_at','permission'=>'orders.view'],
            ['id'=>'of__order_financials__id','label'=>'订单财务记录ID','group'=>'财务信息','relation'=>'financials','attribute'=>'id','permission'=>'analysis.view'],
            ['id'=>'of__order_financials__order_id','label'=>'财务所属订单ID','group'=>'财务信息','relation'=>'financials','attribute'=>'order_id','permission'=>'analysis.view'],
            ['id'=>'of__order_financials__created_at','label'=>'财务记录创建时间','group'=>'财务信息','relation'=>'financials','attribute'=>'created_at','permission'=>'analysis.view'],
            ['id'=>'of__order_financials__updated_at','label'=>'财务记录更新时间','group'=>'财务信息','relation'=>'financials','attribute'=>'updated_at','permission'=>'analysis.view'],
            ['id'=>'of__order_cost_entries__id','label'=>'成本行ID','group'=>'成本明细','relation'=>'costEntries','attribute'=>'id','permission'=>'analysis.view'],
            ['id'=>'of__order_cost_entries__order_id','label'=>'成本所属订单ID','group'=>'成本明细','relation'=>'costEntries','attribute'=>'order_id','permission'=>'analysis.view'],
            ['id'=>'of__order_cost_entries__cost_type','label'=>'成本类型','group'=>'成本明细','relation'=>'costEntries','attribute'=>'cost_type','permission'=>'analysis.view'],
            ['id'=>'of__order_cost_entries__amount','label'=>'成本金额','group'=>'成本明细','relation'=>'costEntries','attribute'=>'amount','permission'=>'analysis.view'],
            ['id'=>'of__order_cost_entries__currency','label'=>'成本币种','group'=>'成本明细','relation'=>'costEntries','attribute'=>'currency','permission'=>'analysis.view'],
            ['id'=>'of__order_cost_entries__note','label'=>'成本备注','group'=>'成本明细','relation'=>'costEntries','attribute'=>'note','permission'=>'analysis.view'],
            ['id'=>'of__order_cost_entries__created_at','label'=>'成本创建时间','group'=>'成本明细','relation'=>'costEntries','attribute'=>'created_at','permission'=>'analysis.view'],
            ['id'=>'of__order_cost_entries__updated_at','label'=>'成本更新时间','group'=>'成本明细','relation'=>'costEntries','attribute'=>'updated_at','permission'=>'analysis.view'],
            ['id'=>'of__order_cost_entries__provenance','label'=>'成本证据来源','group'=>'成本明细','relation'=>'costEntries','attribute'=>'provenance','permission'=>'analysis.view'],
            ['id'=>'of__order_cost_entries__status','label'=>'成本确认状态','group'=>'成本明细','relation'=>'costEntries','attribute'=>'status','permission'=>'analysis.view'],
            ['id'=>'of__order_cost_entries__source_reference','label'=>'成本来源参考','group'=>'成本明细','relation'=>'costEntries','attribute'=>'source_reference','permission'=>'analysis.view'],
            ['id'=>'of__order_cost_entries__effective_at','label'=>'成本生效时间','group'=>'成本明细','relation'=>'costEntries','attribute'=>'effective_at','permission'=>'analysis.view'],
            ['id'=>'of__order_cost_entries__source_at','label'=>'成本来源时间','group'=>'成本明细','relation'=>'costEntries','attribute'=>'source_at','permission'=>'analysis.view'],
            ['id'=>'of__order_cost_entries__created_by','label'=>'成本录入人ID','group'=>'成本明细','relation'=>'costEntries','attribute'=>'created_by','permission'=>'analysis.view'],
            ['id'=>'of__order_cost_entries__confirmed_by','label'=>'成本确认人ID','group'=>'成本明细','relation'=>'costEntries','attribute'=>'confirmed_by','permission'=>'analysis.view'],
            ['id'=>'of__order_cost_entries__exchange_rate','label'=>'成本汇率','group'=>'成本明细','relation'=>'costEntries','attribute'=>'exchange_rate','permission'=>'analysis.view'],
            ['id'=>'of__order_cost_entries__exchange_rate_date','label'=>'成本汇率日期','group'=>'成本明细','relation'=>'costEntries','attribute'=>'exchange_rate_date','permission'=>'analysis.view'],
            ['id'=>'of__order_cost_entries__exchange_rate_source','label'=>'成本汇率来源','group'=>'成本明细','relation'=>'costEntries','attribute'=>'exchange_rate_source','permission'=>'analysis.view'],
            ['id'=>'of__order_cost_entries__base_amount','label'=>'成本原币金额','group'=>'成本明细','relation'=>'costEntries','attribute'=>'base_amount','permission'=>'analysis.view'],
            ['id'=>'of__order_cost_entries__base_currency','label'=>'成本原币币种','group'=>'成本明细','relation'=>'costEntries','attribute'=>'base_currency','permission'=>'analysis.view'],
            ['id'=>'of__order_note_entries__id','label'=>'备注记录ID','group'=>'订单备注历史','relation'=>'noteEntries','attribute'=>'id','permission'=>'orders.view'],
            ['id'=>'of__order_note_entries__order_id','label'=>'备注所属订单ID','group'=>'订单备注历史','relation'=>'noteEntries','attribute'=>'order_id','permission'=>'orders.view'],
            ['id'=>'of__order_note_entries__author_user_id','label'=>'备注人ID','group'=>'订单备注历史','relation'=>'noteEntries','attribute'=>'author_user_id','permission'=>'orders.view'],
            ['id'=>'of__order_note_entries__author_name','label'=>'备注人名称','group'=>'订单备注历史','relation'=>'noteEntries','attribute'=>'author_name','permission'=>'orders.view'],
            ['id'=>'of__order_note_entries__body','label'=>'备注正文','group'=>'订单备注历史','relation'=>'noteEntries','attribute'=>'body','permission'=>'orders.view'],
            ['id'=>'of__order_note_entries__created_at','label'=>'备注创建时间','group'=>'订单备注历史','relation'=>'noteEntries','attribute'=>'created_at','permission'=>'orders.view'],
            ['id'=>'of__order_note_entries__updated_at','label'=>'备注更新时间','group'=>'订单备注历史','relation'=>'noteEntries','attribute'=>'updated_at','permission'=>'orders.view'],
            ['id'=>'of__order_operational_markers__id','label'=>'业务标记ID','group'=>'业务标记','relation'=>'operationalMarkers','attribute'=>'id','permission'=>'orders.view'],
            ['id'=>'of__order_operational_markers__order_id','label'=>'标记所属订单ID','group'=>'业务标记','relation'=>'operationalMarkers','attribute'=>'order_id','permission'=>'orders.view'],
            ['id'=>'of__order_operational_markers__marker','label'=>'业务标记代码','group'=>'业务标记','relation'=>'operationalMarkers','attribute'=>'marker','permission'=>'orders.view'],
            ['id'=>'of__order_operational_markers__marked_by','label'=>'标记人ID','group'=>'业务标记','relation'=>'operationalMarkers','attribute'=>'marked_by','permission'=>'orders.view'],
            ['id'=>'of__order_operational_markers__marked_at','label'=>'标记时间','group'=>'业务标记','relation'=>'operationalMarkers','attribute'=>'marked_at','permission'=>'orders.view'],
            ['id'=>'of__order_operational_markers__created_at','label'=>'标记创建时间','group'=>'业务标记','relation'=>'operationalMarkers','attribute'=>'created_at','permission'=>'orders.view'],
            ['id'=>'of__order_operational_markers__updated_at','label'=>'标记更新时间','group'=>'业务标记','relation'=>'operationalMarkers','attribute'=>'updated_at','permission'=>'orders.view'],
            ['id'=>'of__order_workflow_status_histories__id','label'=>'状态历史ID','group'=>'状态变更历史','relation'=>'workflowStatusHistory','attribute'=>'id','permission'=>'system.permissions.manage'],
            ['id'=>'of__order_workflow_status_histories__order_id','label'=>'状态历史所属订单ID','group'=>'状态变更历史','relation'=>'workflowStatusHistory','attribute'=>'order_id','permission'=>'system.permissions.manage'],
            ['id'=>'of__order_workflow_status_histories__actor_id','label'=>'状态变更人ID','group'=>'状态变更历史','relation'=>'workflowStatusHistory','attribute'=>'actor_id','permission'=>'system.permissions.manage'],
            ['id'=>'of__order_workflow_status_histories__from_status','label'=>'变更前状态','group'=>'状态变更历史','relation'=>'workflowStatusHistory','attribute'=>'from_status','permission'=>'system.permissions.manage'],
            ['id'=>'of__order_workflow_status_histories__to_status','label'=>'变更后状态','group'=>'状态变更历史','relation'=>'workflowStatusHistory','attribute'=>'to_status','permission'=>'system.permissions.manage'],
            ['id'=>'of__order_workflow_status_histories__revision','label'=>'状态变更版本','group'=>'状态变更历史','relation'=>'workflowStatusHistory','attribute'=>'revision','permission'=>'system.permissions.manage'],
            ['id'=>'of__order_workflow_status_histories__created_at','label'=>'状态变更时间','group'=>'状态变更历史','relation'=>'workflowStatusHistory','attribute'=>'created_at','permission'=>'system.permissions.manage'],
            ['id'=>'of__fulfillment_allocations__id','label'=>'分仓决策ID','group'=>'分仓决策','relation'=>'fulfillmentAllocation','attribute'=>'id','permission'=>'logistics.view'],
            ['id'=>'of__fulfillment_allocations__order_id','label'=>'分仓决策所属订单ID','group'=>'分仓决策','relation'=>'fulfillmentAllocation','attribute'=>'order_id','permission'=>'logistics.view'],
            ['id'=>'of__fulfillment_allocations__status','label'=>'分仓决策状态','group'=>'分仓决策','relation'=>'fulfillmentAllocation','attribute'=>'status','permission'=>'logistics.view'],
            ['id'=>'of__fulfillment_allocations__decision_source','label'=>'分仓决策来源','group'=>'分仓决策','relation'=>'fulfillmentAllocation','attribute'=>'decision_source','permission'=>'logistics.view'],
            ['id'=>'of__fulfillment_allocations__recommended_plan_key','label'=>'系统推荐方案','group'=>'分仓决策','relation'=>'fulfillmentAllocation','attribute'=>'recommended_plan_key','permission'=>'logistics.view'],
            ['id'=>'of__fulfillment_allocations__selected_plan_key','label'=>'实际选择方案','group'=>'分仓决策','relation'=>'fulfillmentAllocation','attribute'=>'selected_plan_key','permission'=>'logistics.view'],
            ['id'=>'of__fulfillment_allocations__decision_note','label'=>'分仓决策备注','group'=>'分仓决策','relation'=>'fulfillmentAllocation','attribute'=>'decision_note','permission'=>'logistics.view'],
            ['id'=>'of__fulfillment_allocations__submitted_by','label'=>'分仓提交人ID','group'=>'分仓决策','relation'=>'fulfillmentAllocation','attribute'=>'submitted_by','permission'=>'logistics.view'],
            ['id'=>'of__fulfillment_allocations__submitted_at','label'=>'分仓提交时间','group'=>'分仓决策','relation'=>'fulfillmentAllocation','attribute'=>'submitted_at','permission'=>'logistics.view'],
            ['id'=>'of__fulfillment_allocations__created_at','label'=>'分仓记录创建时间','group'=>'分仓决策','relation'=>'fulfillmentAllocation','attribute'=>'created_at','permission'=>'logistics.view'],
            ['id'=>'of__fulfillment_allocations__updated_at','label'=>'分仓记录更新时间','group'=>'分仓决策','relation'=>'fulfillmentAllocation','attribute'=>'updated_at','permission'=>'logistics.view'],
            ['id'=>'of__shipment_attempts__id','label'=>'发货尝试ID','group'=>'历史发货','relation'=>'shipmentAttempts','attribute'=>'id','permission'=>'logistics.view'],
            ['id'=>'of__shipment_attempts__order_id','label'=>'发货历史所属订单ID','group'=>'历史发货','relation'=>'shipmentAttempts','attribute'=>'order_id','permission'=>'logistics.view'],
            ['id'=>'of__shipment_attempts__shipment_id','label'=>'关联发货记录ID','group'=>'历史发货','relation'=>'shipmentAttempts','attribute'=>'shipment_id','permission'=>'logistics.view'],
            ['id'=>'of__shipment_attempts__attempt_number','label'=>'发货尝试序号','group'=>'历史发货','relation'=>'shipmentAttempts','attribute'=>'attempt_number','permission'=>'logistics.view'],
            ['id'=>'of__shipment_attempts__shipment_status','label'=>'历史发货状态','group'=>'历史发货','relation'=>'shipmentAttempts','attribute'=>'shipment_status','permission'=>'logistics.view'],
            ['id'=>'of__shipment_attempts__warehouse_id','label'=>'历史发货仓ID','group'=>'历史发货','relation'=>'shipmentAttempts','attribute'=>'warehouse_id','permission'=>'logistics.view'],
            ['id'=>'of__shipment_attempts__warehouse_selection_source','label'=>'历史仓库选择来源','group'=>'历史发货','relation'=>'shipmentAttempts','attribute'=>'warehouse_selection_source','permission'=>'logistics.view'],
            ['id'=>'of__shipment_attempts__carrier','label'=>'历史物流商','group'=>'历史发货','relation'=>'shipmentAttempts','attribute'=>'carrier','permission'=>'logistics.view'],
            ['id'=>'of__shipment_attempts__service','label'=>'历史运输服务','group'=>'历史发货','relation'=>'shipmentAttempts','attribute'=>'service','permission'=>'logistics.view'],
            ['id'=>'of__shipment_attempts__carrier_selection_source','label'=>'历史物流商选择来源','group'=>'历史发货','relation'=>'shipmentAttempts','attribute'=>'carrier_selection_source','permission'=>'logistics.view'],
            ['id'=>'of__shipment_attempts__tracking_number','label'=>'历史物流单号','group'=>'历史发货','relation'=>'shipmentAttempts','attribute'=>'tracking_number','permission'=>'logistics.view'],
            ['id'=>'of__shipment_attempts__shipped_at','label'=>'历史发货时间','group'=>'历史发货','relation'=>'shipmentAttempts','attribute'=>'shipped_at','permission'=>'logistics.view'],
            ['id'=>'of__shipment_attempts__logistics_note','label'=>'历史物流备注','group'=>'历史发货','relation'=>'shipmentAttempts','attribute'=>'logistics_note','permission'=>'logistics.view'],
            ['id'=>'of__shipment_attempts__handled_by','label'=>'历史物流操作人ID','group'=>'历史发货','relation'=>'shipmentAttempts','attribute'=>'handled_by','permission'=>'logistics.view'],
            ['id'=>'of__shipment_attempts__snapshotted_by','label'=>'快照操作人ID','group'=>'历史发货','relation'=>'shipmentAttempts','attribute'=>'snapshotted_by','permission'=>'logistics.view'],
            ['id'=>'of__shipment_attempts__snapshotted_at','label'=>'快照时间','group'=>'历史发货','relation'=>'shipmentAttempts','attribute'=>'snapshotted_at','permission'=>'logistics.view'],
            ['id'=>'of__shipment_attempts__created_at','label'=>'发货历史创建时间','group'=>'历史发货','relation'=>'shipmentAttempts','attribute'=>'created_at','permission'=>'logistics.view'],
            ['id'=>'of__shipment_attempts__updated_at','label'=>'发货历史更新时间','group'=>'历史发货','relation'=>'shipmentAttempts','attribute'=>'updated_at','permission'=>'logistics.view'],
            ['id'=>'of__manual_syncs__id','label'=>'人工同步记录ID','group'=>'官网同步','relation'=>'manualSync','attribute'=>'id','permission'=>'orders.view'],
            ['id'=>'of__manual_syncs__order_id','label'=>'同步所属订单ID','group'=>'官网同步','relation'=>'manualSync','attribute'=>'order_id','permission'=>'orders.view'],
            ['id'=>'of__manual_syncs__website_sync_status','label'=>'官网人工同步状态','group'=>'官网同步','relation'=>'manualSync','attribute'=>'website_sync_status','permission'=>'orders.view'],
            ['id'=>'of__manual_syncs__synced_at','label'=>'人工同步时间','group'=>'官网同步','relation'=>'manualSync','attribute'=>'synced_at','permission'=>'orders.view'],
            ['id'=>'of__manual_syncs__synced_by','label'=>'同步操作人ID','group'=>'官网同步','relation'=>'manualSync','attribute'=>'synced_by','permission'=>'orders.view'],
            ['id'=>'of__manual_syncs__sync_note','label'=>'同步备注','group'=>'官网同步','relation'=>'manualSync','attribute'=>'sync_note','permission'=>'orders.view'],
            ['id'=>'of__manual_syncs__created_at','label'=>'同步记录创建时间','group'=>'官网同步','relation'=>'manualSync','attribute'=>'created_at','permission'=>'orders.view'],
            ['id'=>'of__manual_syncs__updated_at','label'=>'同步记录更新时间','group'=>'官网同步','relation'=>'manualSync','attribute'=>'updated_at','permission'=>'orders.view'],
            ['id'=>'of__oversea_warehouse_reviews__id','label'=>'海外审核ID','group'=>'海外仓审核','relation'=>'overseaWarehouseReview','attribute'=>'id','permission'=>'logistics.view'],
            ['id'=>'of__oversea_warehouse_reviews__order_id','label'=>'海外审核所属订单ID','group'=>'海外仓审核','relation'=>'overseaWarehouseReview','attribute'=>'order_id','permission'=>'logistics.view'],
            ['id'=>'of__oversea_warehouse_reviews__submitted_warehouse_id','label'=>'提交审核仓ID','group'=>'海外仓审核','relation'=>'overseaWarehouseReview','attribute'=>'submitted_warehouse_id','permission'=>'logistics.view'],
            ['id'=>'of__oversea_warehouse_reviews__reviewed_warehouse_id','label'=>'实际审核仓ID','group'=>'海外仓审核','relation'=>'overseaWarehouseReview','attribute'=>'reviewed_warehouse_id','permission'=>'logistics.view'],
            ['id'=>'of__oversea_warehouse_reviews__status','label'=>'海外审核状态','group'=>'海外仓审核','relation'=>'overseaWarehouseReview','attribute'=>'status','permission'=>'logistics.view'],
            ['id'=>'of__oversea_warehouse_reviews__progress','label'=>'海外审核进度','group'=>'海外仓审核','relation'=>'overseaWarehouseReview','attribute'=>'progress','permission'=>'logistics.view'],
            ['id'=>'of__oversea_warehouse_reviews__note','label'=>'海外审核备注','group'=>'海外仓审核','relation'=>'overseaWarehouseReview','attribute'=>'note','permission'=>'logistics.view'],
            ['id'=>'of__oversea_warehouse_reviews__reviewed_by','label'=>'海外审核人ID','group'=>'海外仓审核','relation'=>'overseaWarehouseReview','attribute'=>'reviewed_by','permission'=>'logistics.view'],
            ['id'=>'of__oversea_warehouse_reviews__reviewed_at','label'=>'海外审核时间','group'=>'海外仓审核','relation'=>'overseaWarehouseReview','attribute'=>'reviewed_at','permission'=>'logistics.view'],
            ['id'=>'of__oversea_warehouse_reviews__created_at','label'=>'海外审核创建时间','group'=>'海外仓审核','relation'=>'overseaWarehouseReview','attribute'=>'created_at','permission'=>'logistics.view'],
            ['id'=>'of__oversea_warehouse_reviews__updated_at','label'=>'海外审核更新时间','group'=>'海外仓审核','relation'=>'overseaWarehouseReview','attribute'=>'updated_at','permission'=>'logistics.view'],
            ['id'=>'of__logistics_reviews__id','label'=>'物流复核ID','group'=>'物流复核','relation'=>'logisticsReview','attribute'=>'id','permission'=>'logistics.view'],
            ['id'=>'of__logistics_reviews__order_id','label'=>'物流复核所属订单ID','group'=>'物流复核','relation'=>'logisticsReview','attribute'=>'order_id','permission'=>'logistics.view'],
            ['id'=>'of__logistics_reviews__status','label'=>'物流复核状态','group'=>'物流复核','relation'=>'logisticsReview','attribute'=>'status','permission'=>'logistics.view'],
            ['id'=>'of__logistics_reviews__requested_by','label'=>'复核申请人ID','group'=>'物流复核','relation'=>'logisticsReview','attribute'=>'requested_by','permission'=>'logistics.view'],
            ['id'=>'of__logistics_reviews__reviewed_by','label'=>'复核人ID','group'=>'物流复核','relation'=>'logisticsReview','attribute'=>'reviewed_by','permission'=>'logistics.view'],
            ['id'=>'of__logistics_reviews__requested_at','label'=>'复核申请时间','group'=>'物流复核','relation'=>'logisticsReview','attribute'=>'requested_at','permission'=>'logistics.view'],
            ['id'=>'of__logistics_reviews__reviewed_at','label'=>'复核完成时间','group'=>'物流复核','relation'=>'logisticsReview','attribute'=>'reviewed_at','permission'=>'logistics.view'],
            ['id'=>'of__logistics_reviews__reason','label'=>'复核原因','group'=>'物流复核','relation'=>'logisticsReview','attribute'=>'reason','permission'=>'logistics.view'],
            ['id'=>'of__logistics_reviews__trigger','label'=>'复核触发条件','group'=>'物流复核','relation'=>'logisticsReview','attribute'=>'trigger','permission'=>'logistics.view'],
            ['id'=>'of__logistics_reviews__destination','label'=>'复核目标','group'=>'物流复核','relation'=>'logisticsReview','attribute'=>'destination','permission'=>'logistics.view'],
            ['id'=>'of__logistics_reviews__decision_note','label'=>'复核决定备注','group'=>'物流复核','relation'=>'logisticsReview','attribute'=>'decision_note','permission'=>'logistics.view'],
            ['id'=>'of__logistics_reviews__created_at','label'=>'复核创建时间','group'=>'物流复核','relation'=>'logisticsReview','attribute'=>'created_at','permission'=>'logistics.view'],
            ['id'=>'of__logistics_reviews__updated_at','label'=>'复核更新时间','group'=>'物流复核','relation'=>'logisticsReview','attribute'=>'updated_at','permission'=>'logistics.view'],
            ['id'=>'of__order_external_references__id','label'=>'外部关联ID','group'=>'外部订单关联','relation'=>'externalReferences','attribute'=>'id','permission'=>'system.permissions.manage'],
            ['id'=>'of__order_external_references__order_id','label'=>'外部关联所属订单ID','group'=>'外部订单关联','relation'=>'externalReferences','attribute'=>'order_id','permission'=>'system.permissions.manage'],
            ['id'=>'of__order_external_references__provider','label'=>'外部平台','group'=>'外部订单关联','relation'=>'externalReferences','attribute'=>'provider','permission'=>'system.permissions.manage'],
            ['id'=>'of__order_external_references__reference','label'=>'外部关联单号','group'=>'外部订单关联','relation'=>'externalReferences','attribute'=>'reference','permission'=>'system.permissions.manage'],
            ['id'=>'of__order_external_references__created_at','label'=>'外部关联创建时间','group'=>'外部订单关联','relation'=>'externalReferences','attribute'=>'created_at','permission'=>'system.permissions.manage'],
            ['id'=>'of__order_external_references__updated_at','label'=>'外部关联更新时间','group'=>'外部订单关联','relation'=>'externalReferences','attribute'=>'updated_at','permission'=>'system.permissions.manage'],
            ['id'=>'of__order_external_references__connection_key','label'=>'外部连接标识','group'=>'外部订单关联','relation'=>'externalReferences','attribute'=>'connection_key','permission'=>'system.permissions.manage'],
            ['id'=>'of__order_external_references__provider_modified_at','label'=>'外部修改时间','group'=>'外部订单关联','relation'=>'externalReferences','attribute'=>'provider_modified_at','permission'=>'system.permissions.manage'],
            ['id'=>'of__procurement_orders__id','label'=>'采购订单ID','group'=>'外采订单','relation'=>'procurementOrder','attribute'=>'id','permission'=>'procurement.view'],
            ['id'=>'of__procurement_orders__procurement_number','label'=>'采购单号','group'=>'外采订单','relation'=>'procurementOrder','attribute'=>'procurement_number','permission'=>'procurement.view'],
            ['id'=>'of__procurement_orders__source_order_id','label'=>'采购来源订单ID','group'=>'外采订单','relation'=>'procurementOrder','attribute'=>'source_order_id','permission'=>'procurement.view'],
            ['id'=>'of__procurement_orders__status','label'=>'采购状态','group'=>'外采订单','relation'=>'procurementOrder','attribute'=>'status','permission'=>'procurement.view'],
            ['id'=>'of__procurement_orders__created_by','label'=>'采购创建人ID','group'=>'外采订单','relation'=>'procurementOrder','attribute'=>'created_by','permission'=>'procurement.view'],
            ['id'=>'of__procurement_orders__created_at','label'=>'采购创建时间','group'=>'外采订单','relation'=>'procurementOrder','attribute'=>'created_at','permission'=>'procurement.view'],
            ['id'=>'of__procurement_orders__updated_at','label'=>'采购更新时间','group'=>'外采订单','relation'=>'procurementOrder','attribute'=>'updated_at','permission'=>'procurement.view'],
            ['id'=>'of__procurement_orders__carrier','label'=>'采购物流商','group'=>'外采订单','relation'=>'procurementOrder','attribute'=>'carrier','permission'=>'procurement.view'],
            ['id'=>'of__procurement_orders__tracking_number','label'=>'采购物流单号','group'=>'外采订单','relation'=>'procurementOrder','attribute'=>'tracking_number','permission'=>'procurement.view'],
            ['id'=>'of__procurement_orders__updated_by','label'=>'采购更新人ID','group'=>'外采订单','relation'=>'procurementOrder','attribute'=>'updated_by','permission'=>'procurement.view'],
            ['id'=>'of__procurement_orders__status_updated_at','label'=>'采购状态更新时间','group'=>'外采订单','relation'=>'procurementOrder','attribute'=>'status_updated_at','permission'=>'procurement.view'],
            ['id'=>'of__procurement_orders__completion_reason','label'=>'采购完成原因','group'=>'外采订单','relation'=>'procurementOrder','attribute'=>'completion_reason','permission'=>'procurement.view'],
            ['id'=>'of__procurement_orders__completed_at','label'=>'采购完成时间','group'=>'外采订单','relation'=>'procurementOrder','attribute'=>'completed_at','permission'=>'procurement.view'],
            ['id'=>'of__procurement_orders__origin','label'=>'采购来源','group'=>'外采订单','relation'=>'procurementOrder','attribute'=>'origin','permission'=>'procurement.view'],
            ['id'=>'of__procurement_orders__received_at','label'=>'采购收货时间','group'=>'外采订单','relation'=>'procurementOrder','attribute'=>'received_at','permission'=>'procurement.view'],
            ['id'=>'of__procurement_orders__received_by','label'=>'采购收货人ID','group'=>'外采订单','relation'=>'procurementOrder','attribute'=>'received_by','permission'=>'procurement.view'],
            ['id'=>'of__procurement_orders__receipt_note','label'=>'采购收货备注','group'=>'外采订单','relation'=>'procurementOrder','attribute'=>'receipt_note','permission'=>'procurement.view'],
            ['id'=>'of__procurement_orders__released_at','label'=>'采购放行时间','group'=>'外采订单','relation'=>'procurementOrder','attribute'=>'released_at','permission'=>'procurement.view'],
            ['id'=>'of__procurement_orders__released_by','label'=>'采购放行人ID','group'=>'外采订单','relation'=>'procurementOrder','attribute'=>'released_by','permission'=>'procurement.view'],
            ['id'=>'of__procurement_order_items__id','label'=>'采购商品行ID','group'=>'采购商品','relation'=>'procurementOrder.items','attribute'=>'id','permission'=>'procurement.view'],
            ['id'=>'of__procurement_order_items__procurement_order_id','label'=>'采购所属采购单ID','group'=>'采购商品','relation'=>'procurementOrder.items','attribute'=>'procurement_order_id','permission'=>'procurement.view'],
            ['id'=>'of__procurement_order_items__source_order_item_id','label'=>'原订单商品行ID','group'=>'采购商品','relation'=>'procurementOrder.items','attribute'=>'source_order_item_id','permission'=>'procurement.view'],
            ['id'=>'of__procurement_order_items__product_id','label'=>'采购产品ID','group'=>'采购商品','relation'=>'procurementOrder.items','attribute'=>'product_id','permission'=>'procurement.view'],
            ['id'=>'of__procurement_order_items__sku','label'=>'采购SKU','group'=>'采购商品','relation'=>'procurementOrder.items','attribute'=>'sku','permission'=>'procurement.view'],
            ['id'=>'of__procurement_order_items__product_summary','label'=>'采购商品摘要','group'=>'采购商品','relation'=>'procurementOrder.items','attribute'=>'product_summary','permission'=>'procurement.view'],
            ['id'=>'of__procurement_order_items__source_quantity','label'=>'原订单需求数量','group'=>'采购商品','relation'=>'procurementOrder.items','attribute'=>'source_quantity','permission'=>'procurement.view'],
            ['id'=>'of__procurement_order_items__purchase_url','label'=>'采购链接','group'=>'采购商品','relation'=>'procurementOrder.items','attribute'=>'purchase_url','permission'=>'procurement.view'],
            ['id'=>'of__procurement_order_items__purchase_size','label'=>'采购规格','group'=>'采购商品','relation'=>'procurementOrder.items','attribute'=>'purchase_size','permission'=>'procurement.view'],
            ['id'=>'of__procurement_order_items__purchase_quantity','label'=>'实际采购数量','group'=>'采购商品','relation'=>'procurementOrder.items','attribute'=>'purchase_quantity','permission'=>'procurement.view'],
            ['id'=>'of__procurement_order_items__created_at','label'=>'采购商品创建时间','group'=>'采购商品','relation'=>'procurementOrder.items','attribute'=>'created_at','permission'=>'procurement.view'],
            ['id'=>'of__procurement_order_items__updated_at','label'=>'采购商品更新时间','group'=>'采购商品','relation'=>'procurementOrder.items','attribute'=>'updated_at','permission'=>'procurement.view'],
            ['id'=>'of__procurement_order_items__received_quantity','label'=>'采购实收数量','group'=>'采购商品','relation'=>'procurementOrder.items','attribute'=>'received_quantity','permission'=>'procurement.view'],
            ['id'=>'of__procurement_order_items__received_sku','label'=>'实收SKU','group'=>'采购商品','relation'=>'procurementOrder.items','attribute'=>'received_sku','permission'=>'procurement.view'],
            ['id'=>'of__warehouses__id','label'=>'实际发货仓档案 · 记录ID','group'=>'实际发货仓档案','relation'=>'shipment.warehouse','attribute'=>'id','permission'=>'logistics.view'],
            ['id'=>'of__warehouses__slug','label'=>'实际发货仓档案 · 实际仓路径标识','group'=>'实际发货仓档案','relation'=>'shipment.warehouse','attribute'=>'slug','permission'=>'logistics.view'],
            ['id'=>'of__warehouses__code','label'=>'实际发货仓档案 · 实际仓代码','group'=>'实际发货仓档案','relation'=>'shipment.warehouse','attribute'=>'code','permission'=>'logistics.view'],
            ['id'=>'of__warehouses__name','label'=>'实际发货仓档案 · 实际仓名称','group'=>'实际发货仓档案','relation'=>'shipment.warehouse','attribute'=>'name','permission'=>'logistics.view'],
            ['id'=>'of__warehouses__country_code','label'=>'实际发货仓档案 · 国家代码','group'=>'实际发货仓档案','relation'=>'shipment.warehouse','attribute'=>'country_code','permission'=>'logistics.view'],
            ['id'=>'of__warehouses__timezone','label'=>'实际发货仓档案 · 时区','group'=>'实际发货仓档案','relation'=>'shipment.warehouse','attribute'=>'timezone','permission'=>'logistics.view'],
            ['id'=>'of__warehouses__type','label'=>'实际发货仓档案 · 类型','group'=>'实际发货仓档案','relation'=>'shipment.warehouse','attribute'=>'type','permission'=>'logistics.view'],
            ['id'=>'of__warehouses__is_active','label'=>'实际发货仓档案 · 是否启用','group'=>'实际发货仓档案','relation'=>'shipment.warehouse','attribute'=>'is_active','permission'=>'logistics.view'],
            ['id'=>'of__warehouses__ownership_type','label'=>'实际发货仓档案 · 归属类型','group'=>'实际发货仓档案','relation'=>'shipment.warehouse','attribute'=>'ownership_type','permission'=>'logistics.view'],
            ['id'=>'of__warehouses__is_domestic','label'=>'实际发货仓档案 · 是否国内仓','group'=>'实际发货仓档案','relation'=>'shipment.warehouse','attribute'=>'is_domestic','permission'=>'logistics.view'],
            ['id'=>'of__order_collaboration_partners__id','label'=>'合作经销商档案 · 记录ID','group'=>'合作经销商','relation'=>'collaborationPartner','attribute'=>'id','permission'=>'orders.view'],
            ['id'=>'of__order_collaboration_partners__code','label'=>'合作经销商档案 · 代码','group'=>'合作经销商','relation'=>'collaborationPartner','attribute'=>'code','permission'=>'orders.view'],
            ['id'=>'of__order_collaboration_partners__name','label'=>'合作经销商档案 · 名称','group'=>'合作经销商','relation'=>'collaborationPartner','attribute'=>'name','permission'=>'orders.view'],
            ['id'=>'of__order_collaboration_partners__is_active','label'=>'合作经销商档案 · 是否启用','group'=>'合作经销商','relation'=>'collaborationPartner','attribute'=>'is_active','permission'=>'orders.view'],
            ['id'=>'of__order_collaboration_partners__identity_prefix','label'=>'合作经销商档案 · 编号前缀','group'=>'合作经销商','relation'=>'collaborationPartner','attribute'=>'identity_prefix','permission'=>'orders.view'],
            ['id'=>'of__derived__effective_contact_name','label'=>'有效订单联络人','group'=>'人员','relation'=>'','attribute'=>'contact_user_name','permission'=>'orders.view','resolver'=>'contact'],
            ['id'=>'of__derived__effective_contact_id','label'=>'有效联络人ID','group'=>'人员','relation'=>'','attribute'=>'contact_user_id','permission'=>'orders.view','resolver'=>'contact'],
            ['id'=>'of__derived__effective_route_name','label'=>'有效所属分仓名称','group'=>'分仓','relation'=>'shipment.warehouse','attribute'=>'name','permission'=>'orders.view','resolver'=>'route'],
            ['id'=>'of__derived__effective_route_code','label'=>'有效所属分仓代码','group'=>'分仓','relation'=>'shipment.warehouse','attribute'=>'code','permission'=>'orders.view','resolver'=>'route'],
            ['id'=>'of__derived__effective_route_source','label'=>'分仓判定来源','group'=>'分仓','relation'=>'shipment.warehouse','attribute'=>'source','permission'=>'orders.view','resolver'=>'route'],
            ['id'=>'of__derived__warehouse_sku','label'=>'仓库履约展示SKU','group'=>'商品明细','relation'=>'items.product','attribute'=>'sku','permission'=>'orders.view','resolver'=>'item'],
            ['id'=>'of__derived__warehouse_sku_verified','label'=>'仓库履约SKU已核实','group'=>'商品明细','relation'=>'items.product','attribute'=>'verified','permission'=>'orders.view','resolver'=>'item'],
            ['id'=>'of__derived__sku_display','label'=>'订单商品列表展示名称','group'=>'商品明细','relation'=>'items.product','attribute'=>'label','permission'=>'orders.view','resolver'=>'item'],
            ['id'=>'of__derived__material_full_name','label'=>'库存表原样名称','group'=>'商品明细','relation'=>'items.product','attribute'=>'material_full_name','permission'=>'orders.view','resolver'=>'item'],
            ['id'=>'of__derived__product_name','label'=>'当前商品主数据名称','group'=>'商品明细','relation'=>'items.product','attribute'=>'product_name','permission'=>'products.view','resolver'=>'item'],
            ['id'=>'of__derived__product_weight','label'=>'当前商品重量kg','group'=>'商品明细','relation'=>'items.product','attribute'=>'weight_kg','permission'=>'products.view','resolver'=>'item'],
            ['id'=>'of__derived__shipping_weight','label'=>'当前物流重量kg','group'=>'商品明细','relation'=>'items.product','attribute'=>'shipping_weight_kg','permission'=>'products.view','resolver'=>'item'],
            ['id'=>'of__derived__product_length','label'=>'当前商品长cm','group'=>'商品明细','relation'=>'items.product','attribute'=>'length_cm','permission'=>'products.view','resolver'=>'item'],
            ['id'=>'of__derived__product_width','label'=>'当前商品宽cm','group'=>'商品明细','relation'=>'items.product','attribute'=>'width_cm','permission'=>'products.view','resolver'=>'item'],
            ['id'=>'of__derived__product_height','label'=>'当前商品高cm','group'=>'商品明细','relation'=>'items.product','attribute'=>'height_cm','permission'=>'products.view','resolver'=>'item'],
            ['id'=>'of__warehouse_dispatch_states__id','label'=>'推单状态记录ID','group'=>'物流推单状态','relation'=>'','attribute'=>'id','permission'=>'logistics.view','resolver'=>'evidence','table'=>'warehouse_dispatch_states','scope'=>'shipment_order'],
            ['id'=>'of__warehouse_dispatch_states__shipment_id','label'=>'推单发货ID','group'=>'物流推单状态','relation'=>'','attribute'=>'shipment_id','permission'=>'logistics.view','resolver'=>'evidence','table'=>'warehouse_dispatch_states','scope'=>'shipment_order'],
            ['id'=>'of__warehouse_dispatch_states__order_id','label'=>'推单订单ID','group'=>'物流推单状态','relation'=>'','attribute'=>'order_id','permission'=>'logistics.view','resolver'=>'evidence','table'=>'warehouse_dispatch_states','scope'=>'shipment_order'],
            ['id'=>'of__warehouse_dispatch_states__warehouse_id','label'=>'推单仓ID','group'=>'物流推单状态','relation'=>'','attribute'=>'warehouse_id','permission'=>'logistics.view','resolver'=>'evidence','table'=>'warehouse_dispatch_states','scope'=>'shipment_order'],
            ['id'=>'of__warehouse_dispatch_states__provider','label'=>'推单服务商','group'=>'物流推单状态','relation'=>'','attribute'=>'provider','permission'=>'logistics.view','resolver'=>'evidence','table'=>'warehouse_dispatch_states','scope'=>'shipment_order'],
            ['id'=>'of__warehouse_dispatch_states__status','label'=>'推单状态','group'=>'物流推单状态','relation'=>'','attribute'=>'status','permission'=>'logistics.view','resolver'=>'evidence','table'=>'warehouse_dispatch_states','scope'=>'shipment_order'],
            ['id'=>'of__warehouse_dispatch_states__provider_order_no','label'=>'仓库OMS订单号','group'=>'物流推单状态','relation'=>'','attribute'=>'provider_order_no','permission'=>'logistics.view','resolver'=>'evidence','table'=>'warehouse_dispatch_states','scope'=>'shipment_order'],
            ['id'=>'of__warehouse_dispatch_states__provider_status_code','label'=>'仓库状态代码','group'=>'物流推单状态','relation'=>'','attribute'=>'provider_status_code','permission'=>'logistics.view','resolver'=>'evidence','table'=>'warehouse_dispatch_states','scope'=>'shipment_order'],
            ['id'=>'of__warehouse_dispatch_states__failure_code','label'=>'推单失败代码','group'=>'物流推单状态','relation'=>'','attribute'=>'failure_code','permission'=>'logistics.view','resolver'=>'evidence','table'=>'warehouse_dispatch_states','scope'=>'shipment_order'],
            ['id'=>'of__warehouse_dispatch_states__last_checked_at','label'=>'仓库最后检查时间','group'=>'物流推单状态','relation'=>'','attribute'=>'last_checked_at','permission'=>'logistics.view','resolver'=>'evidence','table'=>'warehouse_dispatch_states','scope'=>'shipment_order'],
            ['id'=>'of__warehouse_dispatch_states__created_at','label'=>'推单状态创建时间','group'=>'物流推单状态','relation'=>'','attribute'=>'created_at','permission'=>'logistics.view','resolver'=>'evidence','table'=>'warehouse_dispatch_states','scope'=>'shipment_order'],
            ['id'=>'of__warehouse_dispatch_states__updated_at','label'=>'推单状态更新时间','group'=>'物流推单状态','relation'=>'','attribute'=>'updated_at','permission'=>'logistics.view','resolver'=>'evidence','table'=>'warehouse_dispatch_states','scope'=>'shipment_order'],
            ['id'=>'of__warehouse_dispatch_events__id','label'=>'仓库事件ID','group'=>'物流推单历史','relation'=>'','attribute'=>'id','permission'=>'logistics.view','resolver'=>'evidence','table'=>'warehouse_dispatch_events','scope'=>'shipment'],
            ['id'=>'of__warehouse_dispatch_events__shipment_id','label'=>'事件发货ID','group'=>'物流推单历史','relation'=>'','attribute'=>'shipment_id','permission'=>'logistics.view','resolver'=>'evidence','table'=>'warehouse_dispatch_events','scope'=>'shipment'],
            ['id'=>'of__warehouse_dispatch_events__provider','label'=>'事件仓库服务商','group'=>'物流推单历史','relation'=>'','attribute'=>'provider','permission'=>'logistics.view','resolver'=>'evidence','table'=>'warehouse_dispatch_events','scope'=>'shipment'],
            ['id'=>'of__warehouse_dispatch_events__previous_status','label'=>'事件前状态','group'=>'物流推单历史','relation'=>'','attribute'=>'previous_status','permission'=>'logistics.view','resolver'=>'evidence','table'=>'warehouse_dispatch_events','scope'=>'shipment'],
            ['id'=>'of__warehouse_dispatch_events__status','label'=>'事件后状态','group'=>'物流推单历史','relation'=>'','attribute'=>'status','permission'=>'logistics.view','resolver'=>'evidence','table'=>'warehouse_dispatch_events','scope'=>'shipment'],
            ['id'=>'of__warehouse_dispatch_events__provider_order_no','label'=>'事件OMS单号','group'=>'物流推单历史','relation'=>'','attribute'=>'provider_order_no','permission'=>'logistics.view','resolver'=>'evidence','table'=>'warehouse_dispatch_events','scope'=>'shipment'],
            ['id'=>'of__warehouse_dispatch_events__event_code','label'=>'事件代码','group'=>'物流推单历史','relation'=>'','attribute'=>'event_code','permission'=>'logistics.view','resolver'=>'evidence','table'=>'warehouse_dispatch_events','scope'=>'shipment'],
            ['id'=>'of__warehouse_dispatch_events__created_at','label'=>'仓库事件时间','group'=>'物流推单历史','relation'=>'','attribute'=>'created_at','permission'=>'logistics.view','resolver'=>'evidence','table'=>'warehouse_dispatch_events','scope'=>'shipment'],
            ['id'=>'of__shipment_item_packaging_snapshots__id','label'=>'包装快照ID','group'=>'历史物流包装','relation'=>'','attribute'=>'id','permission'=>'logistics.view','resolver'=>'evidence','table'=>'shipment_item_packaging_snapshots','scope'=>'shipment'],
            ['id'=>'of__shipment_item_packaging_snapshots__shipment_id','label'=>'包装所属发货ID','group'=>'历史物流包装','relation'=>'','attribute'=>'shipment_id','permission'=>'logistics.view','resolver'=>'evidence','table'=>'shipment_item_packaging_snapshots','scope'=>'shipment'],
            ['id'=>'of__shipment_item_packaging_snapshots__order_item_id','label'=>'包装所属商品行ID','group'=>'历史物流包装','relation'=>'','attribute'=>'order_item_id','permission'=>'logistics.view','resolver'=>'evidence','table'=>'shipment_item_packaging_snapshots','scope'=>'shipment'],
            ['id'=>'of__shipment_item_packaging_snapshots__product_id','label'=>'包装产品ID','group'=>'历史物流包装','relation'=>'','attribute'=>'product_id','permission'=>'logistics.view','resolver'=>'evidence','table'=>'shipment_item_packaging_snapshots','scope'=>'shipment'],
            ['id'=>'of__shipment_item_packaging_snapshots__product_packaging_profile_id','label'=>'包装标准ID','group'=>'历史物流包装','relation'=>'','attribute'=>'product_packaging_profile_id','permission'=>'logistics.view','resolver'=>'evidence','table'=>'shipment_item_packaging_snapshots','scope'=>'shipment'],
            ['id'=>'of__shipment_item_packaging_snapshots__packaging_measurement_record_id','label'=>'包装测量记录ID','group'=>'历史物流包装','relation'=>'','attribute'=>'packaging_measurement_record_id','permission'=>'logistics.view','resolver'=>'evidence','table'=>'shipment_item_packaging_snapshots','scope'=>'shipment'],
            ['id'=>'of__shipment_item_packaging_snapshots__packaging_method_key','label'=>'包装方案代码','group'=>'历史物流包装','relation'=>'','attribute'=>'packaging_method_key','permission'=>'logistics.view','resolver'=>'evidence','table'=>'shipment_item_packaging_snapshots','scope'=>'shipment'],
            ['id'=>'of__shipment_item_packaging_snapshots__packaging_method_label','label'=>'包装方案名称','group'=>'历史物流包装','relation'=>'','attribute'=>'packaging_method_label','permission'=>'logistics.view','resolver'=>'evidence','table'=>'shipment_item_packaging_snapshots','scope'=>'shipment'],
            ['id'=>'of__shipment_item_packaging_snapshots__packaging_length_cm','label'=>'历史物流包装长cm','group'=>'历史物流包装','relation'=>'','attribute'=>'packaging_length_cm','permission'=>'logistics.view','resolver'=>'evidence','table'=>'shipment_item_packaging_snapshots','scope'=>'shipment'],
            ['id'=>'of__shipment_item_packaging_snapshots__packaging_width_cm','label'=>'历史物流包装宽cm','group'=>'历史物流包装','relation'=>'','attribute'=>'packaging_width_cm','permission'=>'logistics.view','resolver'=>'evidence','table'=>'shipment_item_packaging_snapshots','scope'=>'shipment'],
            ['id'=>'of__shipment_item_packaging_snapshots__packaging_height_cm','label'=>'历史物流包装高cm','group'=>'历史物流包装','relation'=>'','attribute'=>'packaging_height_cm','permission'=>'logistics.view','resolver'=>'evidence','table'=>'shipment_item_packaging_snapshots','scope'=>'shipment'],
            ['id'=>'of__shipment_item_packaging_snapshots__packaged_weight_kg','label'=>'历史包装重量kg','group'=>'历史物流包装','relation'=>'','attribute'=>'packaged_weight_kg','permission'=>'logistics.view','resolver'=>'evidence','table'=>'shipment_item_packaging_snapshots','scope'=>'shipment'],
            ['id'=>'of__shipment_item_packaging_snapshots__measured_at','label'=>'包装测量时间','group'=>'历史物流包装','relation'=>'','attribute'=>'measured_at','permission'=>'logistics.view','resolver'=>'evidence','table'=>'shipment_item_packaging_snapshots','scope'=>'shipment'],
            ['id'=>'of__shipment_item_packaging_snapshots__captured_at','label'=>'包装快照采集时间','group'=>'历史物流包装','relation'=>'','attribute'=>'captured_at','permission'=>'logistics.view','resolver'=>'evidence','table'=>'shipment_item_packaging_snapshots','scope'=>'shipment'],
            ['id'=>'of__shipment_item_packaging_snapshots__created_at','label'=>'包装快照创建时间','group'=>'历史物流包装','relation'=>'','attribute'=>'created_at','permission'=>'logistics.view','resolver'=>'evidence','table'=>'shipment_item_packaging_snapshots','scope'=>'shipment'],
            ['id'=>'of__shipment_item_packaging_snapshots__updated_at','label'=>'包装快照更新时间','group'=>'历史物流包装','relation'=>'','attribute'=>'updated_at','permission'=>'logistics.view','resolver'=>'evidence','table'=>'shipment_item_packaging_snapshots','scope'=>'shipment'],
            ['id'=>'of__shipment_carrier_billing__id','label'=>'尾程物流账单 · 记录ID','group'=>'尾程账单','relation'=>'','attribute'=>'id','permission'=>'analysis.view','resolver'=>'evidence','table'=>'shipment_carrier_billing','scope'=>'shipment'],
            ['id'=>'of__shipment_carrier_billing__shipment_id','label'=>'尾程物流账单 · 关联发货ID','group'=>'尾程账单','relation'=>'','attribute'=>'shipment_id','permission'=>'analysis.view','resolver'=>'evidence','table'=>'shipment_carrier_billing','scope'=>'shipment'],
            ['id'=>'of__shipment_carrier_billing__chargeable_weight_kg','label'=>'尾程物流账单 · 计费重量kg','group'=>'尾程账单','relation'=>'','attribute'=>'chargeable_weight_kg','permission'=>'analysis.view','resolver'=>'evidence','table'=>'shipment_carrier_billing','scope'=>'shipment'],
            ['id'=>'of__shipment_carrier_billing__actual_cost','label'=>'尾程物流账单 · 实际费用','group'=>'尾程账单','relation'=>'','attribute'=>'actual_cost','permission'=>'analysis.view','resolver'=>'evidence','table'=>'shipment_carrier_billing','scope'=>'shipment'],
            ['id'=>'of__shipment_carrier_billing__currency','label'=>'尾程物流账单 · 币种','group'=>'尾程账单','relation'=>'','attribute'=>'currency','permission'=>'analysis.view','resolver'=>'evidence','table'=>'shipment_carrier_billing','scope'=>'shipment'],
            ['id'=>'of__shipment_carrier_billing__billing_document_number','label'=>'尾程物流账单 · 账单编号','group'=>'尾程账单','relation'=>'','attribute'=>'billing_document_number','permission'=>'analysis.view','resolver'=>'evidence','table'=>'shipment_carrier_billing','scope'=>'shipment'],
            ['id'=>'of__shipment_carrier_billing__provider_reference','label'=>'尾程物流账单 · 服务商参考号','group'=>'尾程账单','relation'=>'','attribute'=>'provider_reference','permission'=>'analysis.view','resolver'=>'evidence','table'=>'shipment_carrier_billing','scope'=>'shipment'],
            ['id'=>'of__shipment_carrier_billing__delivery_status','label'=>'尾程物流账单 · 妥投状态','group'=>'尾程账单','relation'=>'','attribute'=>'delivery_status','permission'=>'analysis.view','resolver'=>'evidence','table'=>'shipment_carrier_billing','scope'=>'shipment'],
            ['id'=>'of__shipment_carrier_billing__data_source','label'=>'尾程物流账单 · 数据来源','group'=>'尾程账单','relation'=>'','attribute'=>'data_source','permission'=>'analysis.view','resolver'=>'evidence','table'=>'shipment_carrier_billing','scope'=>'shipment'],
            ['id'=>'of__shipment_carrier_billing__billed_at','label'=>'尾程物流账单 · 账单时间','group'=>'尾程账单','relation'=>'','attribute'=>'billed_at','permission'=>'analysis.view','resolver'=>'evidence','table'=>'shipment_carrier_billing','scope'=>'shipment'],
            ['id'=>'of__shipment_carrier_billing__created_at','label'=>'尾程物流账单 · 创建时间','group'=>'尾程账单','relation'=>'','attribute'=>'created_at','permission'=>'analysis.view','resolver'=>'evidence','table'=>'shipment_carrier_billing','scope'=>'shipment'],
            ['id'=>'of__shipment_carrier_billing__updated_at','label'=>'尾程物流账单 · 更新时间','group'=>'尾程账单','relation'=>'','attribute'=>'updated_at','permission'=>'analysis.view','resolver'=>'evidence','table'=>'shipment_carrier_billing','scope'=>'shipment'],
            ['id'=>'of__shipment_overseas_handling_billing__id','label'=>'海外仓操作费账单 · 记录ID','group'=>'海外仓操作费','relation'=>'','attribute'=>'id','permission'=>'analysis.view','resolver'=>'evidence','table'=>'shipment_overseas_handling_billing','scope'=>'shipment'],
            ['id'=>'of__shipment_overseas_handling_billing__shipment_id','label'=>'海外仓操作费账单 · 关联发货ID','group'=>'海外仓操作费','relation'=>'','attribute'=>'shipment_id','permission'=>'analysis.view','resolver'=>'evidence','table'=>'shipment_overseas_handling_billing','scope'=>'shipment'],
            ['id'=>'of__shipment_overseas_handling_billing__actual_cost','label'=>'海外仓操作费账单 · 实际费用','group'=>'海外仓操作费','relation'=>'','attribute'=>'actual_cost','permission'=>'analysis.view','resolver'=>'evidence','table'=>'shipment_overseas_handling_billing','scope'=>'shipment'],
            ['id'=>'of__shipment_overseas_handling_billing__currency','label'=>'海外仓操作费账单 · 币种','group'=>'海外仓操作费','relation'=>'','attribute'=>'currency','permission'=>'analysis.view','resolver'=>'evidence','table'=>'shipment_overseas_handling_billing','scope'=>'shipment'],
            ['id'=>'of__shipment_overseas_handling_billing__billing_document_number','label'=>'海外仓操作费账单 · 账单编号','group'=>'海外仓操作费','relation'=>'','attribute'=>'billing_document_number','permission'=>'analysis.view','resolver'=>'evidence','table'=>'shipment_overseas_handling_billing','scope'=>'shipment'],
            ['id'=>'of__shipment_overseas_handling_billing__provider_reference','label'=>'海外仓操作费账单 · 服务商参考号','group'=>'海外仓操作费','relation'=>'','attribute'=>'provider_reference','permission'=>'analysis.view','resolver'=>'evidence','table'=>'shipment_overseas_handling_billing','scope'=>'shipment'],
            ['id'=>'of__shipment_overseas_handling_billing__data_source','label'=>'海外仓操作费账单 · 数据来源','group'=>'海外仓操作费','relation'=>'','attribute'=>'data_source','permission'=>'analysis.view','resolver'=>'evidence','table'=>'shipment_overseas_handling_billing','scope'=>'shipment'],
            ['id'=>'of__shipment_overseas_handling_billing__billed_at','label'=>'海外仓操作费账单 · 账单时间','group'=>'海外仓操作费','relation'=>'','attribute'=>'billed_at','permission'=>'analysis.view','resolver'=>'evidence','table'=>'shipment_overseas_handling_billing','scope'=>'shipment'],
            ['id'=>'of__shipment_overseas_handling_billing__created_at','label'=>'海外仓操作费账单 · 创建时间','group'=>'海外仓操作费','relation'=>'','attribute'=>'created_at','permission'=>'analysis.view','resolver'=>'evidence','table'=>'shipment_overseas_handling_billing','scope'=>'shipment'],
            ['id'=>'of__shipment_overseas_handling_billing__updated_at','label'=>'海外仓操作费账单 · 更新时间','group'=>'海外仓操作费','relation'=>'','attribute'=>'updated_at','permission'=>'analysis.view','resolver'=>'evidence','table'=>'shipment_overseas_handling_billing','scope'=>'shipment'],
            ['id'=>'of__inventory_reservations__id','label'=>'库存预留 · 记录ID','group'=>'库存预留','relation'=>'','attribute'=>'id','permission'=>'inventory.view','resolver'=>'evidence','table'=>'inventory_reservations','scope'=>'order'],
            ['id'=>'of__inventory_reservations__order_id','label'=>'库存预留 · 关联订单ID','group'=>'库存预留','relation'=>'','attribute'=>'order_id','permission'=>'inventory.view','resolver'=>'evidence','table'=>'inventory_reservations','scope'=>'order'],
            ['id'=>'of__inventory_reservations__warehouse_id','label'=>'库存预留 · 仓库ID','group'=>'库存预留','relation'=>'','attribute'=>'warehouse_id','permission'=>'inventory.view','resolver'=>'evidence','table'=>'inventory_reservations','scope'=>'order'],
            ['id'=>'of__inventory_reservations__status','label'=>'库存预留 · 状态','group'=>'库存预留','relation'=>'','attribute'=>'status','permission'=>'inventory.view','resolver'=>'evidence','table'=>'inventory_reservations','scope'=>'order'],
            ['id'=>'of__inventory_reservations__expires_at','label'=>'库存预留 · 过期时间','group'=>'库存预留','relation'=>'','attribute'=>'expires_at','permission'=>'inventory.view','resolver'=>'evidence','table'=>'inventory_reservations','scope'=>'order'],
            ['id'=>'of__inventory_reservations__committed_at','label'=>'库存预留 · 提交时间','group'=>'库存预留','relation'=>'','attribute'=>'committed_at','permission'=>'inventory.view','resolver'=>'evidence','table'=>'inventory_reservations','scope'=>'order'],
            ['id'=>'of__inventory_reservations__released_at','label'=>'库存预留 · 释放时间','group'=>'库存预留','relation'=>'','attribute'=>'released_at','permission'=>'inventory.view','resolver'=>'evidence','table'=>'inventory_reservations','scope'=>'order'],
            ['id'=>'of__inventory_reservations__expired_at','label'=>'库存预留 · 失效时间','group'=>'库存预留','relation'=>'','attribute'=>'expired_at','permission'=>'inventory.view','resolver'=>'evidence','table'=>'inventory_reservations','scope'=>'order'],
            ['id'=>'of__inventory_reservations__release_reason','label'=>'库存预留 · 释放原因','group'=>'库存预留','relation'=>'','attribute'=>'release_reason','permission'=>'inventory.view','resolver'=>'evidence','table'=>'inventory_reservations','scope'=>'order'],
            ['id'=>'of__inventory_reservations__created_by','label'=>'库存预留 · 创建人ID','group'=>'库存预留','relation'=>'','attribute'=>'created_by','permission'=>'inventory.view','resolver'=>'evidence','table'=>'inventory_reservations','scope'=>'order'],
            ['id'=>'of__inventory_reservations__created_at','label'=>'库存预留 · 创建时间','group'=>'库存预留','relation'=>'','attribute'=>'created_at','permission'=>'inventory.view','resolver'=>'evidence','table'=>'inventory_reservations','scope'=>'order'],
            ['id'=>'of__inventory_reservations__updated_at','label'=>'库存预留 · 更新时间','group'=>'库存预留','relation'=>'','attribute'=>'updated_at','permission'=>'inventory.view','resolver'=>'evidence','table'=>'inventory_reservations','scope'=>'order'],
            ['id'=>'of__inventory_reservation_items__id','label'=>'库存预留商品 · 记录ID','group'=>'预留商品','relation'=>'','attribute'=>'id','permission'=>'inventory.view','resolver'=>'evidence','table'=>'inventory_reservation_items','scope'=>'reservation'],
            ['id'=>'of__inventory_reservation_items__inventory_reservation_id','label'=>'库存预留商品 · 库存预留ID','group'=>'预留商品','relation'=>'','attribute'=>'inventory_reservation_id','permission'=>'inventory.view','resolver'=>'evidence','table'=>'inventory_reservation_items','scope'=>'reservation'],
            ['id'=>'of__inventory_reservation_items__warehouse_inventory_id','label'=>'库存预留商品 · 仓库库存ID','group'=>'预留商品','relation'=>'','attribute'=>'warehouse_inventory_id','permission'=>'inventory.view','resolver'=>'evidence','table'=>'inventory_reservation_items','scope'=>'reservation'],
            ['id'=>'of__inventory_reservation_items__product_id','label'=>'库存预留商品 · 关联产品ID','group'=>'预留商品','relation'=>'','attribute'=>'product_id','permission'=>'inventory.view','resolver'=>'evidence','table'=>'inventory_reservation_items','scope'=>'reservation'],
            ['id'=>'of__inventory_reservation_items__quantity','label'=>'库存预留商品 · 数量','group'=>'预留商品','relation'=>'','attribute'=>'quantity','permission'=>'inventory.view','resolver'=>'evidence','table'=>'inventory_reservation_items','scope'=>'reservation'],
            ['id'=>'of__inventory_reservation_items__created_at','label'=>'库存预留商品 · 创建时间','group'=>'预留商品','relation'=>'','attribute'=>'created_at','permission'=>'inventory.view','resolver'=>'evidence','table'=>'inventory_reservation_items','scope'=>'reservation'],
            ['id'=>'of__inventory_reservation_items__updated_at','label'=>'库存预留商品 · 更新时间','group'=>'预留商品','relation'=>'','attribute'=>'updated_at','permission'=>'inventory.view','resolver'=>'evidence','table'=>'inventory_reservation_items','scope'=>'reservation'],
            ['id'=>'of__shipout_dispatch_attempts__id','label'=>'MorePlus推单记录 · 记录ID','group'=>'MorePlus推单历史','relation'=>'','attribute'=>'id','permission'=>'logistics.view','resolver'=>'evidence','table'=>'shipout_dispatch_attempts','scope'=>'order'],
            ['id'=>'of__shipout_dispatch_attempts__order_id','label'=>'MorePlus推单记录 · 关联订单ID','group'=>'MorePlus推单历史','relation'=>'','attribute'=>'order_id','permission'=>'logistics.view','resolver'=>'evidence','table'=>'shipout_dispatch_attempts','scope'=>'order'],
            ['id'=>'of__shipout_dispatch_attempts__order_no','label'=>'MorePlus推单记录 · 订单号','group'=>'MorePlus推单历史','relation'=>'','attribute'=>'order_no','permission'=>'logistics.view','resolver'=>'evidence','table'=>'shipout_dispatch_attempts','scope'=>'order'],
            ['id'=>'of__shipout_dispatch_attempts__provider_warehouse_id','label'=>'MorePlus推单记录 · 服务商仓库ID','group'=>'MorePlus推单历史','relation'=>'','attribute'=>'provider_warehouse_id','permission'=>'logistics.view','resolver'=>'evidence','table'=>'shipout_dispatch_attempts','scope'=>'order'],
            ['id'=>'of__shipout_dispatch_attempts__status','label'=>'MorePlus推单记录 · 状态','group'=>'MorePlus推单历史','relation'=>'','attribute'=>'status','permission'=>'logistics.view','resolver'=>'evidence','table'=>'shipout_dispatch_attempts','scope'=>'order'],
            ['id'=>'of__shipout_dispatch_attempts__provider_order_id','label'=>'MorePlus推单记录 · 服务商订单ID','group'=>'MorePlus推单历史','relation'=>'','attribute'=>'provider_order_id','permission'=>'logistics.view','resolver'=>'evidence','table'=>'shipout_dispatch_attempts','scope'=>'order'],
            ['id'=>'of__shipout_dispatch_attempts__result_code','label'=>'MorePlus推单记录 · 结果代码','group'=>'MorePlus推单历史','relation'=>'','attribute'=>'result_code','permission'=>'logistics.view','resolver'=>'evidence','table'=>'shipout_dispatch_attempts','scope'=>'order'],
            ['id'=>'of__shipout_dispatch_attempts__created_at','label'=>'MorePlus推单记录 · 创建时间','group'=>'MorePlus推单历史','relation'=>'','attribute'=>'created_at','permission'=>'logistics.view','resolver'=>'evidence','table'=>'shipout_dispatch_attempts','scope'=>'order'],
            ['id'=>'of__shipout_dispatch_attempts__updated_at','label'=>'MorePlus推单记录 · 更新时间','group'=>'MorePlus推单历史','relation'=>'','attribute'=>'updated_at','permission'=>'logistics.view','resolver'=>'evidence','table'=>'shipout_dispatch_attempts','scope'=>'order'],
            ['id'=>'of__shipout_oms_readbacks__id','label'=>'MorePlus仓库回读 · 记录ID','group'=>'MorePlus回读历史','relation'=>'','attribute'=>'id','permission'=>'logistics.view','resolver'=>'evidence','table'=>'shipout_oms_readbacks','scope'=>'order'],
            ['id'=>'of__shipout_oms_readbacks__order_id','label'=>'MorePlus仓库回读 · 关联订单ID','group'=>'MorePlus回读历史','relation'=>'','attribute'=>'order_id','permission'=>'logistics.view','resolver'=>'evidence','table'=>'shipout_oms_readbacks','scope'=>'order'],
            ['id'=>'of__shipout_oms_readbacks__provider_order_id','label'=>'MorePlus仓库回读 · 服务商订单ID','group'=>'MorePlus回读历史','relation'=>'','attribute'=>'provider_order_id','permission'=>'logistics.view','resolver'=>'evidence','table'=>'shipout_oms_readbacks','scope'=>'order'],
            ['id'=>'of__shipout_oms_readbacks__provider_status','label'=>'MorePlus仓库回读 · 服务商状态','group'=>'MorePlus回读历史','relation'=>'','attribute'=>'provider_status','permission'=>'logistics.view','resolver'=>'evidence','table'=>'shipout_oms_readbacks','scope'=>'order'],
            ['id'=>'of__shipout_oms_readbacks__state','label'=>'MorePlus仓库回读 · 处理状态','group'=>'MorePlus回读历史','relation'=>'','attribute'=>'state','permission'=>'logistics.view','resolver'=>'evidence','table'=>'shipout_oms_readbacks','scope'=>'order'],
            ['id'=>'of__shipout_oms_readbacks__reason_code','label'=>'MorePlus仓库回读 · 原因代码','group'=>'MorePlus回读历史','relation'=>'','attribute'=>'reason_code','permission'=>'logistics.view','resolver'=>'evidence','table'=>'shipout_oms_readbacks','scope'=>'order'],
            ['id'=>'of__shipout_oms_readbacks__checked_at','label'=>'MorePlus仓库回读 · 检查时间','group'=>'MorePlus回读历史','relation'=>'','attribute'=>'checked_at','permission'=>'logistics.view','resolver'=>'evidence','table'=>'shipout_oms_readbacks','scope'=>'order'],
            ['id'=>'of__shipout_oms_readbacks__created_at','label'=>'MorePlus仓库回读 · 创建时间','group'=>'MorePlus回读历史','relation'=>'','attribute'=>'created_at','permission'=>'logistics.view','resolver'=>'evidence','table'=>'shipout_oms_readbacks','scope'=>'order'],
            ['id'=>'of__shipout_production_batch_items__id','label'=>'MorePlus推单批次行 · 记录ID','group'=>'MorePlus批次明细','relation'=>'','attribute'=>'id','permission'=>'logistics.view','resolver'=>'evidence','table'=>'shipout_production_batch_items','scope'=>'order'],
            ['id'=>'of__shipout_production_batch_items__batch_id','label'=>'MorePlus推单批次行 · 批次ID','group'=>'MorePlus批次明细','relation'=>'','attribute'=>'batch_id','permission'=>'logistics.view','resolver'=>'evidence','table'=>'shipout_production_batch_items','scope'=>'order'],
            ['id'=>'of__shipout_production_batch_items__order_id','label'=>'MorePlus推单批次行 · 关联订单ID','group'=>'MorePlus批次明细','relation'=>'','attribute'=>'order_id','permission'=>'logistics.view','resolver'=>'evidence','table'=>'shipout_production_batch_items','scope'=>'order'],
            ['id'=>'of__shipout_production_batch_items__order_no','label'=>'MorePlus推单批次行 · 订单号','group'=>'MorePlus批次明细','relation'=>'','attribute'=>'order_no','permission'=>'logistics.view','resolver'=>'evidence','table'=>'shipout_production_batch_items','scope'=>'order'],
            ['id'=>'of__shipout_production_batch_items__status','label'=>'MorePlus推单批次行 · 状态','group'=>'MorePlus批次明细','relation'=>'','attribute'=>'status','permission'=>'logistics.view','resolver'=>'evidence','table'=>'shipout_production_batch_items','scope'=>'order'],
            ['id'=>'of__shipout_production_batch_items__result_code','label'=>'MorePlus推单批次行 · 结果代码','group'=>'MorePlus批次明细','relation'=>'','attribute'=>'result_code','permission'=>'logistics.view','resolver'=>'evidence','table'=>'shipout_production_batch_items','scope'=>'order'],
            ['id'=>'of__shipout_production_batch_items__provider_order_id','label'=>'MorePlus推单批次行 · 服务商订单ID','group'=>'MorePlus批次明细','relation'=>'','attribute'=>'provider_order_id','permission'=>'logistics.view','resolver'=>'evidence','table'=>'shipout_production_batch_items','scope'=>'order'],
            ['id'=>'of__shipout_production_batch_items__created_at','label'=>'MorePlus推单批次行 · 创建时间','group'=>'MorePlus批次明细','relation'=>'','attribute'=>'created_at','permission'=>'logistics.view','resolver'=>'evidence','table'=>'shipout_production_batch_items','scope'=>'order'],
            ['id'=>'of__shipout_production_batch_items__updated_at','label'=>'MorePlus推单批次行 · 更新时间','group'=>'MorePlus批次明细','relation'=>'','attribute'=>'updated_at','permission'=>'logistics.view','resolver'=>'evidence','table'=>'shipout_production_batch_items','scope'=>'order'],
            ['id'=>'of__xlwms_dispatch_attempts__id','label'=>'XLWMS推单历史 · 记录ID','group'=>'XLWMS推单历史','relation'=>'','attribute'=>'id','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_dispatch_attempts','scope'=>'order'],
            ['id'=>'of__xlwms_dispatch_attempts__order_id','label'=>'XLWMS推单历史 · 关联订单ID','group'=>'XLWMS推单历史','relation'=>'','attribute'=>'order_id','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_dispatch_attempts','scope'=>'order'],
            ['id'=>'of__xlwms_dispatch_attempts__warehouse_id','label'=>'XLWMS推单历史 · 仓库ID','group'=>'XLWMS推单历史','relation'=>'','attribute'=>'warehouse_id','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_dispatch_attempts','scope'=>'order'],
            ['id'=>'of__xlwms_dispatch_attempts__third_order_no','label'=>'XLWMS推单历史 · 第三方订单号','group'=>'XLWMS推单历史','relation'=>'','attribute'=>'third_order_no','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_dispatch_attempts','scope'=>'order'],
            ['id'=>'of__xlwms_dispatch_attempts__state','label'=>'XLWMS推单历史 · 处理状态','group'=>'XLWMS推单历史','relation'=>'','attribute'=>'state','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_dispatch_attempts','scope'=>'order'],
            ['id'=>'of__xlwms_dispatch_attempts__oms_order_no','label'=>'XLWMS推单历史 · OMS订单号','group'=>'XLWMS推单历史','relation'=>'','attribute'=>'oms_order_no','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_dispatch_attempts','scope'=>'order'],
            ['id'=>'of__xlwms_dispatch_attempts__failure_code','label'=>'XLWMS推单历史 · 失败代码','group'=>'XLWMS推单历史','relation'=>'','attribute'=>'failure_code','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_dispatch_attempts','scope'=>'order'],
            ['id'=>'of__xlwms_dispatch_attempts__requested_by','label'=>'XLWMS推单历史 · 申请人ID','group'=>'XLWMS推单历史','relation'=>'','attribute'=>'requested_by','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_dispatch_attempts','scope'=>'order'],
            ['id'=>'of__xlwms_dispatch_attempts__created_at','label'=>'XLWMS推单历史 · 创建时间','group'=>'XLWMS推单历史','relation'=>'','attribute'=>'created_at','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_dispatch_attempts','scope'=>'order'],
            ['id'=>'of__xlwms_dispatch_attempts__updated_at','label'=>'XLWMS推单历史 · 更新时间','group'=>'XLWMS推单历史','relation'=>'','attribute'=>'updated_at','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_dispatch_attempts','scope'=>'order'],
            ['id'=>'of__xlwms_dispatch_attempts__last_checked_at','label'=>'XLWMS推单历史 · 最后检查时间','group'=>'XLWMS推单历史','relation'=>'','attribute'=>'last_checked_at','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_dispatch_attempts','scope'=>'order'],
            ['id'=>'of__xlwms_dispatch_attempts__duplicate_match_field','label'=>'XLWMS推单历史 · 重复匹配字段','group'=>'XLWMS推单历史','relation'=>'','attribute'=>'duplicate_match_field','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_dispatch_attempts','scope'=>'order'],
            ['id'=>'of__xlwms_dispatch_attempts__oms_status_code','label'=>'XLWMS推单历史 · OMS状态代码','group'=>'XLWMS推单历史','relation'=>'','attribute'=>'oms_status_code','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_dispatch_attempts','scope'=>'order'],
            ['id'=>'of__xlwms_dispatch_attempts__oms_status_checked_at','label'=>'XLWMS推单历史 · OMS状态检查时间','group'=>'XLWMS推单历史','relation'=>'','attribute'=>'oms_status_checked_at','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_dispatch_attempts','scope'=>'order'],
            ['id'=>'of__xlwms_dispatch_attempts__oms_tracking_no','label'=>'XLWMS推单历史 · OMS物流单号','group'=>'XLWMS推单历史','relation'=>'','attribute'=>'oms_tracking_no','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_dispatch_attempts','scope'=>'order'],
            ['id'=>'of__xlwms_dispatch_attempts__oms_status_failure_code','label'=>'XLWMS推单历史 · OMS状态失败代码','group'=>'XLWMS推单历史','relation'=>'','attribute'=>'oms_status_failure_code','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_dispatch_attempts','scope'=>'order'],
            ['id'=>'of__xlwms_de_dispatch_batch_items__id','label'=>'德国推单批次行 · 记录ID','group'=>'德国推单批次历史','relation'=>'','attribute'=>'id','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_de_dispatch_batch_items','scope'=>'order'],
            ['id'=>'of__xlwms_de_dispatch_batch_items__batch_id','label'=>'德国推单批次行 · 批次ID','group'=>'德国推单批次历史','relation'=>'','attribute'=>'batch_id','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_de_dispatch_batch_items','scope'=>'order'],
            ['id'=>'of__xlwms_de_dispatch_batch_items__order_id','label'=>'德国推单批次行 · 关联订单ID','group'=>'德国推单批次历史','relation'=>'','attribute'=>'order_id','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_de_dispatch_batch_items','scope'=>'order'],
            ['id'=>'of__xlwms_de_dispatch_batch_items__order_no','label'=>'德国推单批次行 · 订单号','group'=>'德国推单批次历史','relation'=>'','attribute'=>'order_no','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_de_dispatch_batch_items','scope'=>'order'],
            ['id'=>'of__xlwms_de_dispatch_batch_items__status','label'=>'德国推单批次行 · 状态','group'=>'德国推单批次历史','relation'=>'','attribute'=>'status','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_de_dispatch_batch_items','scope'=>'order'],
            ['id'=>'of__xlwms_de_dispatch_batch_items__result_code','label'=>'德国推单批次行 · 结果代码','group'=>'德国推单批次历史','relation'=>'','attribute'=>'result_code','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_de_dispatch_batch_items','scope'=>'order'],
            ['id'=>'of__xlwms_de_dispatch_batch_items__created_at','label'=>'德国推单批次行 · 创建时间','group'=>'德国推单批次历史','relation'=>'','attribute'=>'created_at','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_de_dispatch_batch_items','scope'=>'order'],
            ['id'=>'of__xlwms_de_dispatch_batch_items__updated_at','label'=>'德国推单批次行 · 更新时间','group'=>'德国推单批次历史','relation'=>'','attribute'=>'updated_at','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_de_dispatch_batch_items','scope'=>'order'],
            ['id'=>'of__xlwms_ny_dispatch_batch_items__id','label'=>'美东纽约推单批次行 · 记录ID','group'=>'纽约推单批次历史','relation'=>'','attribute'=>'id','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_ny_dispatch_batch_items','scope'=>'order'],
            ['id'=>'of__xlwms_ny_dispatch_batch_items__batch_id','label'=>'美东纽约推单批次行 · 批次ID','group'=>'纽约推单批次历史','relation'=>'','attribute'=>'batch_id','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_ny_dispatch_batch_items','scope'=>'order'],
            ['id'=>'of__xlwms_ny_dispatch_batch_items__order_id','label'=>'美东纽约推单批次行 · 关联订单ID','group'=>'纽约推单批次历史','relation'=>'','attribute'=>'order_id','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_ny_dispatch_batch_items','scope'=>'order'],
            ['id'=>'of__xlwms_ny_dispatch_batch_items__order_no','label'=>'美东纽约推单批次行 · 订单号','group'=>'纽约推单批次历史','relation'=>'','attribute'=>'order_no','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_ny_dispatch_batch_items','scope'=>'order'],
            ['id'=>'of__xlwms_ny_dispatch_batch_items__status','label'=>'美东纽约推单批次行 · 状态','group'=>'纽约推单批次历史','relation'=>'','attribute'=>'status','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_ny_dispatch_batch_items','scope'=>'order'],
            ['id'=>'of__xlwms_ny_dispatch_batch_items__result_code','label'=>'美东纽约推单批次行 · 结果代码','group'=>'纽约推单批次历史','relation'=>'','attribute'=>'result_code','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_ny_dispatch_batch_items','scope'=>'order'],
            ['id'=>'of__xlwms_ny_dispatch_batch_items__created_at','label'=>'美东纽约推单批次行 · 创建时间','group'=>'纽约推单批次历史','relation'=>'','attribute'=>'created_at','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_ny_dispatch_batch_items','scope'=>'order'],
            ['id'=>'of__xlwms_ny_dispatch_batch_items__updated_at','label'=>'美东纽约推单批次行 · 更新时间','group'=>'纽约推单批次历史','relation'=>'','attribute'=>'updated_at','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_ny_dispatch_batch_items','scope'=>'order'],
            ['id'=>'of__wlwy_ca_batch_items__id','label'=>'加拿大推单批次行 · 记录ID','group'=>'加拿大推单批次历史','relation'=>'','attribute'=>'id','permission'=>'logistics.view','resolver'=>'evidence','table'=>'wlwy_ca_batch_items','scope'=>'shipment_order'],
            ['id'=>'of__wlwy_ca_batch_items__batch_id','label'=>'加拿大推单批次行 · 批次ID','group'=>'加拿大推单批次历史','relation'=>'','attribute'=>'batch_id','permission'=>'logistics.view','resolver'=>'evidence','table'=>'wlwy_ca_batch_items','scope'=>'shipment_order'],
            ['id'=>'of__wlwy_ca_batch_items__order_id','label'=>'加拿大推单批次行 · 关联订单ID','group'=>'加拿大推单批次历史','relation'=>'','attribute'=>'order_id','permission'=>'logistics.view','resolver'=>'evidence','table'=>'wlwy_ca_batch_items','scope'=>'shipment_order'],
            ['id'=>'of__wlwy_ca_batch_items__shipment_id','label'=>'加拿大推单批次行 · 关联发货ID','group'=>'加拿大推单批次历史','relation'=>'','attribute'=>'shipment_id','permission'=>'logistics.view','resolver'=>'evidence','table'=>'wlwy_ca_batch_items','scope'=>'shipment_order'],
            ['id'=>'of__wlwy_ca_batch_items__order_no','label'=>'加拿大推单批次行 · 订单号','group'=>'加拿大推单批次历史','relation'=>'','attribute'=>'order_no','permission'=>'logistics.view','resolver'=>'evidence','table'=>'wlwy_ca_batch_items','scope'=>'shipment_order'],
            ['id'=>'of__wlwy_ca_batch_items__reference','label'=>'加拿大推单批次行 · 参考标识','group'=>'加拿大推单批次历史','relation'=>'','attribute'=>'reference','permission'=>'logistics.view','resolver'=>'evidence','table'=>'wlwy_ca_batch_items','scope'=>'shipment_order'],
            ['id'=>'of__wlwy_ca_batch_items__status','label'=>'加拿大推单批次行 · 状态','group'=>'加拿大推单批次历史','relation'=>'','attribute'=>'status','permission'=>'logistics.view','resolver'=>'evidence','table'=>'wlwy_ca_batch_items','scope'=>'shipment_order'],
            ['id'=>'of__wlwy_ca_batch_items__result_code','label'=>'加拿大推单批次行 · 结果代码','group'=>'加拿大推单批次历史','relation'=>'','attribute'=>'result_code','permission'=>'logistics.view','resolver'=>'evidence','table'=>'wlwy_ca_batch_items','scope'=>'shipment_order'],
            ['id'=>'of__wlwy_ca_batch_items__provider_order_id','label'=>'加拿大推单批次行 · 服务商订单ID','group'=>'加拿大推单批次历史','relation'=>'','attribute'=>'provider_order_id','permission'=>'logistics.view','resolver'=>'evidence','table'=>'wlwy_ca_batch_items','scope'=>'shipment_order'],
            ['id'=>'of__wlwy_ca_batch_items__dry_run','label'=>'加拿大推单批次行 · 是否模拟运行','group'=>'加拿大推单批次历史','relation'=>'','attribute'=>'dry_run','permission'=>'logistics.view','resolver'=>'evidence','table'=>'wlwy_ca_batch_items','scope'=>'shipment_order'],
            ['id'=>'of__wlwy_ca_batch_items__tracking_checked_at','label'=>'加拿大推单批次行 · 物流单号检查时间','group'=>'加拿大推单批次历史','relation'=>'','attribute'=>'tracking_checked_at','permission'=>'logistics.view','resolver'=>'evidence','table'=>'wlwy_ca_batch_items','scope'=>'shipment_order'],
            ['id'=>'of__wlwy_ca_batch_items__created_at','label'=>'加拿大推单批次行 · 创建时间','group'=>'加拿大推单批次历史','relation'=>'','attribute'=>'created_at','permission'=>'logistics.view','resolver'=>'evidence','table'=>'wlwy_ca_batch_items','scope'=>'shipment_order'],
            ['id'=>'of__wlwy_ca_batch_items__updated_at','label'=>'加拿大推单批次行 · 更新时间','group'=>'加拿大推单批次历史','relation'=>'','attribute'=>'updated_at','permission'=>'logistics.view','resolver'=>'evidence','table'=>'wlwy_ca_batch_items','scope'=>'shipment_order'],
            ['id'=>'of__order_warehouse_route_histories__id','label'=>'分仓历史ID','group'=>'分仓变更历史','relation'=>'','attribute'=>'id','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'order_warehouse_route_histories','scope'=>'order'],
            ['id'=>'of__order_warehouse_route_histories__order_id','label'=>'分仓历史所属订单ID','group'=>'分仓变更历史','relation'=>'','attribute'=>'order_id','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'order_warehouse_route_histories','scope'=>'order'],
            ['id'=>'of__order_warehouse_route_histories__actor_id','label'=>'分仓操作人ID','group'=>'分仓变更历史','relation'=>'','attribute'=>'actor_id','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'order_warehouse_route_histories','scope'=>'order'],
            ['id'=>'of__order_warehouse_route_histories__from_code','label'=>'变更前仓库代码','group'=>'分仓变更历史','relation'=>'','attribute'=>'from_code','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'order_warehouse_route_histories','scope'=>'order'],
            ['id'=>'of__order_warehouse_route_histories__to_code','label'=>'变更后仓库代码','group'=>'分仓变更历史','relation'=>'','attribute'=>'to_code','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'order_warehouse_route_histories','scope'=>'order'],
            ['id'=>'of__order_warehouse_route_histories__revision','label'=>'分仓变更版本','group'=>'分仓变更历史','relation'=>'','attribute'=>'revision','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'order_warehouse_route_histories','scope'=>'order'],
            ['id'=>'of__order_warehouse_route_histories__created_at','label'=>'分仓变更时间','group'=>'分仓变更历史','relation'=>'','attribute'=>'created_at','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'order_warehouse_route_histories','scope'=>'order'],
            ['id'=>'of__audit_records__id','label'=>'操作审计 · 记录ID','group'=>'操作审计','relation'=>'','attribute'=>'id','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'audit_records','scope'=>'audit_typed'],
            ['id'=>'of__audit_records__actor_id','label'=>'操作审计 · 操作人ID','group'=>'操作审计','relation'=>'','attribute'=>'actor_id','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'audit_records','scope'=>'audit_typed'],
            ['id'=>'of__audit_records__action','label'=>'操作审计 · 操作','group'=>'操作审计','relation'=>'','attribute'=>'action','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'audit_records','scope'=>'audit_typed'],
            ['id'=>'of__audit_records__entity_type','label'=>'操作审计 · 实体类型','group'=>'操作审计','relation'=>'','attribute'=>'entity_type','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'audit_records','scope'=>'audit_typed'],
            ['id'=>'of__audit_records__entity_id','label'=>'操作审计 · 实体ID','group'=>'操作审计','relation'=>'','attribute'=>'entity_id','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'audit_records','scope'=>'audit_typed'],
            ['id'=>'of__audit_records__source','label'=>'操作审计 · 来源','group'=>'操作审计','relation'=>'','attribute'=>'source','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'audit_records','scope'=>'audit_typed'],
            ['id'=>'of__audit_records__request_id','label'=>'操作审计 · 请求ID','group'=>'操作审计','relation'=>'','attribute'=>'request_id','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'audit_records','scope'=>'audit_typed'],
            ['id'=>'of__audit_records__reason','label'=>'操作审计 · 原因','group'=>'操作审计','relation'=>'','attribute'=>'reason','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'audit_records','scope'=>'audit_typed'],
            ['id'=>'of__audit_records__created_at','label'=>'操作审计 · 创建时间','group'=>'操作审计','relation'=>'','attribute'=>'created_at','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'audit_records','scope'=>'audit_typed'],
            ['id'=>'of__carrier_billing_import_rows__id','label'=>'物流账单导入 · 记录ID','group'=>'物流账单导入','relation'=>'','attribute'=>'id','permission'=>'analysis.view','resolver'=>'evidence','table'=>'carrier_billing_import_rows','scope'=>'shipment'],
            ['id'=>'of__carrier_billing_import_rows__batch_id','label'=>'物流账单导入 · 批次ID','group'=>'物流账单导入','relation'=>'','attribute'=>'batch_id','permission'=>'analysis.view','resolver'=>'evidence','table'=>'carrier_billing_import_rows','scope'=>'shipment'],
            ['id'=>'of__carrier_billing_import_rows__source_row_number','label'=>'物流账单导入 · 来源行号','group'=>'物流账单导入','relation'=>'','attribute'=>'source_row_number','permission'=>'analysis.view','resolver'=>'evidence','table'=>'carrier_billing_import_rows','scope'=>'shipment'],
            ['id'=>'of__carrier_billing_import_rows__tracking_number','label'=>'物流账单导入 · 物流单号','group'=>'物流账单导入','relation'=>'','attribute'=>'tracking_number','permission'=>'analysis.view','resolver'=>'evidence','table'=>'carrier_billing_import_rows','scope'=>'shipment'],
            ['id'=>'of__carrier_billing_import_rows__shipment_id','label'=>'物流账单导入 · 关联发货ID','group'=>'物流账单导入','relation'=>'','attribute'=>'shipment_id','permission'=>'analysis.view','resolver'=>'evidence','table'=>'carrier_billing_import_rows','scope'=>'shipment'],
            ['id'=>'of__carrier_billing_import_rows__billing_id','label'=>'物流账单导入 · 关联尾程账单ID','group'=>'物流账单导入','relation'=>'','attribute'=>'billing_id','permission'=>'analysis.view','resolver'=>'evidence','table'=>'carrier_billing_import_rows','scope'=>'shipment'],
            ['id'=>'of__carrier_billing_import_rows__decision','label'=>'物流账单导入 · 处理决定','group'=>'物流账单导入','relation'=>'','attribute'=>'decision','permission'=>'analysis.view','resolver'=>'evidence','table'=>'carrier_billing_import_rows','scope'=>'shipment'],
            ['id'=>'of__carrier_billing_import_rows__reason_code','label'=>'物流账单导入 · 原因代码','group'=>'物流账单导入','relation'=>'','attribute'=>'reason_code','permission'=>'analysis.view','resolver'=>'evidence','table'=>'carrier_billing_import_rows','scope'=>'shipment'],
            ['id'=>'of__carrier_billing_import_rows__actual_cost','label'=>'物流账单导入 · 实际费用','group'=>'物流账单导入','relation'=>'','attribute'=>'actual_cost','permission'=>'analysis.view','resolver'=>'evidence','table'=>'carrier_billing_import_rows','scope'=>'shipment'],
            ['id'=>'of__carrier_billing_import_rows__currency','label'=>'物流账单导入 · 币种','group'=>'物流账单导入','relation'=>'','attribute'=>'currency','permission'=>'analysis.view','resolver'=>'evidence','table'=>'carrier_billing_import_rows','scope'=>'shipment'],
            ['id'=>'of__carrier_billing_import_rows__chargeable_weight_kg','label'=>'物流账单导入 · 计费重量kg','group'=>'物流账单导入','relation'=>'','attribute'=>'chargeable_weight_kg','permission'=>'analysis.view','resolver'=>'evidence','table'=>'carrier_billing_import_rows','scope'=>'shipment'],
            ['id'=>'of__carrier_billing_import_rows__billing_document_number','label'=>'物流账单导入 · 账单编号','group'=>'物流账单导入','relation'=>'','attribute'=>'billing_document_number','permission'=>'analysis.view','resolver'=>'evidence','table'=>'carrier_billing_import_rows','scope'=>'shipment'],
            ['id'=>'of__carrier_billing_import_rows__provider_reference','label'=>'物流账单导入 · 服务商参考号','group'=>'物流账单导入','relation'=>'','attribute'=>'provider_reference','permission'=>'analysis.view','resolver'=>'evidence','table'=>'carrier_billing_import_rows','scope'=>'shipment'],
            ['id'=>'of__carrier_billing_import_rows__billed_at','label'=>'物流账单导入 · 账单时间','group'=>'物流账单导入','relation'=>'','attribute'=>'billed_at','permission'=>'analysis.view','resolver'=>'evidence','table'=>'carrier_billing_import_rows','scope'=>'shipment'],
            ['id'=>'of__carrier_billing_import_rows__created_at','label'=>'物流账单导入 · 创建时间','group'=>'物流账单导入','relation'=>'','attribute'=>'created_at','permission'=>'analysis.view','resolver'=>'evidence','table'=>'carrier_billing_import_rows','scope'=>'shipment'],
            ['id'=>'of__carrier_billing_import_rows__updated_at','label'=>'物流账单导入 · 更新时间','group'=>'物流账单导入','relation'=>'','attribute'=>'updated_at','permission'=>'analysis.view','resolver'=>'evidence','table'=>'carrier_billing_import_rows','scope'=>'shipment'],
            ['id'=>'of__kol_affiliate_referrals__id','label'=>'网红佣金关联 · 记录ID','group'=>'网红佣金','relation'=>'','attribute'=>'id','permission'=>'analysis.view','resolver'=>'evidence','table'=>'kol_affiliate_referrals','scope'=>'order'],
            ['id'=>'of__kol_affiliate_referrals__connection_key','label'=>'网红佣金关联 · 连接标识','group'=>'网红佣金','relation'=>'','attribute'=>'connection_key','permission'=>'analysis.view','resolver'=>'evidence','table'=>'kol_affiliate_referrals','scope'=>'order'],
            ['id'=>'of__kol_affiliate_referrals__referral_id','label'=>'网红佣金关联 · 佣金记录ID','group'=>'网红佣金','relation'=>'','attribute'=>'referral_id','permission'=>'analysis.view','resolver'=>'evidence','table'=>'kol_affiliate_referrals','scope'=>'order'],
            ['id'=>'of__kol_affiliate_referrals__affiliate_id','label'=>'网红佣金关联 · 推广账号ID','group'=>'网红佣金','relation'=>'','attribute'=>'affiliate_id','permission'=>'analysis.view','resolver'=>'evidence','table'=>'kol_affiliate_referrals','scope'=>'order'],
            ['id'=>'of__kol_affiliate_referrals__kol_id','label'=>'网红佣金关联 · 网红ID','group'=>'网红佣金','relation'=>'','attribute'=>'kol_id','permission'=>'analysis.view','resolver'=>'evidence','table'=>'kol_affiliate_referrals','scope'=>'order'],
            ['id'=>'of__kol_affiliate_referrals__order_id','label'=>'网红佣金关联 · 关联订单ID','group'=>'网红佣金','relation'=>'','attribute'=>'order_id','permission'=>'analysis.view','resolver'=>'evidence','table'=>'kol_affiliate_referrals','scope'=>'order'],
            ['id'=>'of__kol_affiliate_referrals__order_reference','label'=>'网红佣金关联 · 订单参考号','group'=>'网红佣金','relation'=>'','attribute'=>'order_reference','permission'=>'analysis.view','resolver'=>'evidence','table'=>'kol_affiliate_referrals','scope'=>'order'],
            ['id'=>'of__kol_affiliate_referrals__commission_amount','label'=>'网红佣金关联 · 佣金金额','group'=>'网红佣金','relation'=>'','attribute'=>'commission_amount','permission'=>'analysis.view','resolver'=>'evidence','table'=>'kol_affiliate_referrals','scope'=>'order'],
            ['id'=>'of__kol_affiliate_referrals__currency','label'=>'网红佣金关联 · 币种','group'=>'网红佣金','relation'=>'','attribute'=>'currency','permission'=>'analysis.view','resolver'=>'evidence','table'=>'kol_affiliate_referrals','scope'=>'order'],
            ['id'=>'of__kol_affiliate_referrals__provider_status','label'=>'网红佣金关联 · 服务商状态','group'=>'网红佣金','relation'=>'','attribute'=>'provider_status','permission'=>'analysis.view','resolver'=>'evidence','table'=>'kol_affiliate_referrals','scope'=>'order'],
            ['id'=>'of__kol_affiliate_referrals__referral_date','label'=>'网红佣金关联 · 佣金日期','group'=>'网红佣金','relation'=>'','attribute'=>'referral_date','permission'=>'analysis.view','resolver'=>'evidence','table'=>'kol_affiliate_referrals','scope'=>'order'],
            ['id'=>'of__kol_affiliate_referrals__payout_id','label'=>'网红佣金关联 · 付款记录ID','group'=>'网红佣金','relation'=>'','attribute'=>'payout_id','permission'=>'analysis.view','resolver'=>'evidence','table'=>'kol_affiliate_referrals','scope'=>'order'],
            ['id'=>'of__kol_affiliate_referrals__affiliate_resolution_status','label'=>'网红佣金关联 · 推广账号匹配状态','group'=>'网红佣金','relation'=>'','attribute'=>'affiliate_resolution_status','permission'=>'analysis.view','resolver'=>'evidence','table'=>'kol_affiliate_referrals','scope'=>'order'],
            ['id'=>'of__kol_affiliate_referrals__order_resolution_status','label'=>'网红佣金关联 · 订单匹配状态','group'=>'网红佣金','relation'=>'','attribute'=>'order_resolution_status','permission'=>'analysis.view','resolver'=>'evidence','table'=>'kol_affiliate_referrals','scope'=>'order'],
            ['id'=>'of__kol_affiliate_referrals__reconciliation_status','label'=>'网红佣金关联 · 对账状态','group'=>'网红佣金','relation'=>'','attribute'=>'reconciliation_status','permission'=>'analysis.view','resolver'=>'evidence','table'=>'kol_affiliate_referrals','scope'=>'order'],
            ['id'=>'of__kol_affiliate_referrals__sync_status','label'=>'网红佣金关联 · 同步状态','group'=>'网红佣金','relation'=>'','attribute'=>'sync_status','permission'=>'analysis.view','resolver'=>'evidence','table'=>'kol_affiliate_referrals','scope'=>'order'],
            ['id'=>'of__kol_affiliate_referrals__last_synced_at','label'=>'网红佣金关联 · 最后同步时间','group'=>'网红佣金','relation'=>'','attribute'=>'last_synced_at','permission'=>'analysis.view','resolver'=>'evidence','table'=>'kol_affiliate_referrals','scope'=>'order'],
            ['id'=>'of__kol_affiliate_referrals__last_successful_sync_at','label'=>'网红佣金关联 · 最后成功同步时间','group'=>'网红佣金','relation'=>'','attribute'=>'last_successful_sync_at','permission'=>'analysis.view','resolver'=>'evidence','table'=>'kol_affiliate_referrals','scope'=>'order'],
            ['id'=>'of__kol_affiliate_referrals__created_at','label'=>'网红佣金关联 · 创建时间','group'=>'网红佣金','relation'=>'','attribute'=>'created_at','permission'=>'analysis.view','resolver'=>'evidence','table'=>'kol_affiliate_referrals','scope'=>'order'],
            ['id'=>'of__kol_affiliate_referrals__updated_at','label'=>'网红佣金关联 · 更新时间','group'=>'网红佣金','relation'=>'','attribute'=>'updated_at','permission'=>'analysis.view','resolver'=>'evidence','table'=>'kol_affiliate_referrals','scope'=>'order'],
            ['id'=>'of__kol_collaborations__id','label'=>'网红合作 · 记录ID','group'=>'网红合作','relation'=>'','attribute'=>'id','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'kol_collaborations','scope'=>'order'],
            ['id'=>'of__kol_collaborations__kol_id','label'=>'网红合作 · 网红ID','group'=>'网红合作','relation'=>'','attribute'=>'kol_id','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'kol_collaborations','scope'=>'order'],
            ['id'=>'of__kol_collaborations__opportunity_id','label'=>'网红合作 · 合作机会ID','group'=>'网红合作','relation'=>'','attribute'=>'opportunity_id','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'kol_collaborations','scope'=>'order'],
            ['id'=>'of__kol_collaborations__owner_id','label'=>'网红合作 · 负责人ID','group'=>'网红合作','relation'=>'','attribute'=>'owner_id','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'kol_collaborations','scope'=>'order'],
            ['id'=>'of__kol_collaborations__title','label'=>'网红合作 · 合作标题','group'=>'网红合作','relation'=>'','attribute'=>'title','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'kol_collaborations','scope'=>'order'],
            ['id'=>'of__kol_collaborations__post_url','label'=>'网红合作 · 发布链接','group'=>'网红合作','relation'=>'','attribute'=>'post_url','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'kol_collaborations','scope'=>'order'],
            ['id'=>'of__kol_collaborations__cooperation_type','label'=>'网红合作 · 合作类型','group'=>'网红合作','relation'=>'','attribute'=>'cooperation_type','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'kol_collaborations','scope'=>'order'],
            ['id'=>'of__kol_collaborations__status','label'=>'网红合作 · 状态','group'=>'网红合作','relation'=>'','attribute'=>'status','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'kol_collaborations','scope'=>'order'],
            ['id'=>'of__kol_collaborations__agreement_amount','label'=>'网红合作 · 协议金额','group'=>'网红合作','relation'=>'','attribute'=>'agreement_amount','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'kol_collaborations','scope'=>'order'],
            ['id'=>'of__kol_collaborations__currency','label'=>'网红合作 · 币种','group'=>'网红合作','relation'=>'','attribute'=>'currency','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'kol_collaborations','scope'=>'order'],
            ['id'=>'of__kol_collaborations__agreed_at','label'=>'网红合作 · 协议时间','group'=>'网红合作','relation'=>'','attribute'=>'agreed_at','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'kol_collaborations','scope'=>'order'],
            ['id'=>'of__kol_collaborations__planned_publish_at','label'=>'网红合作 · 计划发布时间','group'=>'网红合作','relation'=>'','attribute'=>'planned_publish_at','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'kol_collaborations','scope'=>'order'],
            ['id'=>'of__kol_collaborations__fulfillment_required','label'=>'网红合作 · 是否需要发货','group'=>'网红合作','relation'=>'','attribute'=>'fulfillment_required','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'kol_collaborations','scope'=>'order'],
            ['id'=>'of__kol_collaborations__notes','label'=>'网红合作 · 备注','group'=>'网红合作','relation'=>'','attribute'=>'notes','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'kol_collaborations','scope'=>'order'],
            ['id'=>'of__kol_collaborations__created_at','label'=>'网红合作 · 创建时间','group'=>'网红合作','relation'=>'','attribute'=>'created_at','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'kol_collaborations','scope'=>'order'],
            ['id'=>'of__kol_collaborations__updated_at','label'=>'网红合作 · 更新时间','group'=>'网红合作','relation'=>'','attribute'=>'updated_at','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'kol_collaborations','scope'=>'order'],
            ['id'=>'of__kol_collaborations__order_id','label'=>'网红合作 · 关联订单ID','group'=>'网红合作','relation'=>'','attribute'=>'order_id','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'kol_collaborations','scope'=>'order'],
            ['id'=>'of__kol_collaborations__approval_status','label'=>'网红合作 · 审批状态','group'=>'网红合作','relation'=>'','attribute'=>'approval_status','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'kol_collaborations','scope'=>'order'],
            ['id'=>'of__kol_collaborations__approval_updated_at','label'=>'网红合作 · 审批更新时间','group'=>'网红合作','relation'=>'','attribute'=>'approval_updated_at','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'kol_collaborations','scope'=>'order'],
            ['id'=>'of__kol_collaborations__approved_by_user_id','label'=>'网红合作 · 审批人ID','group'=>'网红合作','relation'=>'','attribute'=>'approved_by_user_id','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'kol_collaborations','scope'=>'order'],
            ['id'=>'of__kol_collaborations__approved_at','label'=>'网红合作 · 审批时间','group'=>'网红合作','relation'=>'','attribute'=>'approved_at','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'kol_collaborations','scope'=>'order'],
            ['id'=>'of__logistics_historical_order_date_correction_rows__id','label'=>'历史订单日期修正 · 记录ID','group'=>'历史日期修正','relation'=>'','attribute'=>'id','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_order_date_correction_rows','scope'=>'order'],
            ['id'=>'of__logistics_historical_order_date_correction_rows__correction_batch_id','label'=>'历史订单日期修正 · 修正批次ID','group'=>'历史日期修正','relation'=>'','attribute'=>'correction_batch_id','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_order_date_correction_rows','scope'=>'order'],
            ['id'=>'of__logistics_historical_order_date_correction_rows__materialization_row_id','label'=>'历史订单日期修正 · 物化行ID','group'=>'历史日期修正','relation'=>'','attribute'=>'materialization_row_id','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_order_date_correction_rows','scope'=>'order'],
            ['id'=>'of__logistics_historical_order_date_correction_rows__order_id','label'=>'历史订单日期修正 · 关联订单ID','group'=>'历史日期修正','relation'=>'','attribute'=>'order_id','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_order_date_correction_rows','scope'=>'order'],
            ['id'=>'of__logistics_historical_order_date_correction_rows__historical_evidence_id','label'=>'历史订单日期修正 · 历史证据ID','group'=>'历史日期修正','relation'=>'','attribute'=>'historical_evidence_id','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_order_date_correction_rows','scope'=>'order'],
            ['id'=>'of__logistics_historical_order_date_correction_rows__source_row_number','label'=>'历史订单日期修正 · 来源行号','group'=>'历史日期修正','relation'=>'','attribute'=>'source_row_number','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_order_date_correction_rows','scope'=>'order'],
            ['id'=>'of__logistics_historical_order_date_correction_rows__decision','label'=>'历史订单日期修正 · 处理决定','group'=>'历史日期修正','relation'=>'','attribute'=>'decision','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_order_date_correction_rows','scope'=>'order'],
            ['id'=>'of__logistics_historical_order_date_correction_rows__decision_reason','label'=>'历史订单日期修正 · 决定原因','group'=>'历史日期修正','relation'=>'','attribute'=>'decision_reason','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_order_date_correction_rows','scope'=>'order'],
            ['id'=>'of__logistics_historical_order_date_correction_rows__current_order_date','label'=>'历史订单日期修正 · 当前订单日期','group'=>'历史日期修正','relation'=>'','attribute'=>'current_order_date','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_order_date_correction_rows','scope'=>'order'],
            ['id'=>'of__logistics_historical_order_date_correction_rows__proposed_order_date','label'=>'历史订单日期修正 · 建议订单日期','group'=>'历史日期修正','relation'=>'','attribute'=>'proposed_order_date','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_order_date_correction_rows','scope'=>'order'],
            ['id'=>'of__logistics_historical_order_date_correction_rows__created_at','label'=>'历史订单日期修正 · 创建时间','group'=>'历史日期修正','relation'=>'','attribute'=>'created_at','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_order_date_correction_rows','scope'=>'order'],
            ['id'=>'of__logistics_historical_order_date_correction_rows__updated_at','label'=>'历史订单日期修正 · 更新时间','group'=>'历史日期修正','relation'=>'','attribute'=>'updated_at','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_order_date_correction_rows','scope'=>'order'],
            ['id'=>'of__logistics_historical_order_materialization_rows__id','label'=>'历史订单物化 · 记录ID','group'=>'历史订单物化','relation'=>'','attribute'=>'id','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_order_materialization_rows','scope'=>'order'],
            ['id'=>'of__logistics_historical_order_materialization_rows__materialization_batch_id','label'=>'历史订单物化 · 物化批次ID','group'=>'历史订单物化','relation'=>'','attribute'=>'materialization_batch_id','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_order_materialization_rows','scope'=>'order'],
            ['id'=>'of__logistics_historical_order_materialization_rows__historical_evidence_id','label'=>'历史订单物化 · 历史证据ID','group'=>'历史订单物化','relation'=>'','attribute'=>'historical_evidence_id','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_order_materialization_rows','scope'=>'order'],
            ['id'=>'of__logistics_historical_order_materialization_rows__source_row_number','label'=>'历史订单物化 · 来源行号','group'=>'历史订单物化','relation'=>'','attribute'=>'source_row_number','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_order_materialization_rows','scope'=>'order'],
            ['id'=>'of__logistics_historical_order_materialization_rows__source_order_no','label'=>'历史订单物化 · 来源订单号','group'=>'历史订单物化','relation'=>'','attribute'=>'source_order_no','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_order_materialization_rows','scope'=>'order'],
            ['id'=>'of__logistics_historical_order_materialization_rows__decision','label'=>'历史订单物化 · 处理决定','group'=>'历史订单物化','relation'=>'','attribute'=>'decision','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_order_materialization_rows','scope'=>'order'],
            ['id'=>'of__logistics_historical_order_materialization_rows__decision_reason','label'=>'历史订单物化 · 决定原因','group'=>'历史订单物化','relation'=>'','attribute'=>'decision_reason','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_order_materialization_rows','scope'=>'order'],
            ['id'=>'of__logistics_historical_order_materialization_rows__order_id','label'=>'历史订单物化 · 关联订单ID','group'=>'历史订单物化','relation'=>'','attribute'=>'order_id','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_order_materialization_rows','scope'=>'order'],
            ['id'=>'of__logistics_historical_order_materialization_rows__created_at','label'=>'历史订单物化 · 创建时间','group'=>'历史订单物化','relation'=>'','attribute'=>'created_at','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_order_materialization_rows','scope'=>'order'],
            ['id'=>'of__logistics_historical_order_materialization_rows__updated_at','label'=>'历史订单物化 · 更新时间','group'=>'历史订单物化','relation'=>'','attribute'=>'updated_at','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_order_materialization_rows','scope'=>'order'],
            ['id'=>'of__logistics_historical_rescue_attempt_projection_rows__id','label'=>'历史救援发货投影 · 记录ID','group'=>'历史救援发货','relation'=>'','attribute'=>'id','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_rescue_attempt_projection_rows','scope'=>'order'],
            ['id'=>'of__logistics_historical_rescue_attempt_projection_rows__projection_batch_id','label'=>'历史救援发货投影 · 投影批次ID','group'=>'历史救援发货','relation'=>'','attribute'=>'projection_batch_id','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_rescue_attempt_projection_rows','scope'=>'order'],
            ['id'=>'of__logistics_historical_rescue_attempt_projection_rows__rescue_order_projection_row_id','label'=>'历史救援发货投影 · 救援订单投影行ID','group'=>'历史救援发货','relation'=>'','attribute'=>'rescue_order_projection_row_id','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_rescue_attempt_projection_rows','scope'=>'order'],
            ['id'=>'of__logistics_historical_rescue_attempt_projection_rows__historical_evidence_id','label'=>'历史救援发货投影 · 历史证据ID','group'=>'历史救援发货','relation'=>'','attribute'=>'historical_evidence_id','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_rescue_attempt_projection_rows','scope'=>'order'],
            ['id'=>'of__logistics_historical_rescue_attempt_projection_rows__order_id','label'=>'历史救援发货投影 · 关联订单ID','group'=>'历史救援发货','relation'=>'','attribute'=>'order_id','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_rescue_attempt_projection_rows','scope'=>'order'],
            ['id'=>'of__logistics_historical_rescue_attempt_projection_rows__source_row_number','label'=>'历史救援发货投影 · 来源行号','group'=>'历史救援发货','relation'=>'','attribute'=>'source_row_number','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_rescue_attempt_projection_rows','scope'=>'order'],
            ['id'=>'of__logistics_historical_rescue_attempt_projection_rows__attempt_number','label'=>'历史救援发货投影 · 尝试序号','group'=>'历史救援发货','relation'=>'','attribute'=>'attempt_number','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_rescue_attempt_projection_rows','scope'=>'order'],
            ['id'=>'of__logistics_historical_rescue_attempt_projection_rows__decision','label'=>'历史救援发货投影 · 处理决定','group'=>'历史救援发货','relation'=>'','attribute'=>'decision','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_rescue_attempt_projection_rows','scope'=>'order'],
            ['id'=>'of__logistics_historical_rescue_attempt_projection_rows__decision_reason','label'=>'历史救援发货投影 · 决定原因','group'=>'历史救援发货','relation'=>'','attribute'=>'decision_reason','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_rescue_attempt_projection_rows','scope'=>'order'],
            ['id'=>'of__logistics_historical_rescue_attempt_projection_rows__shipment_attempt_id','label'=>'历史救援发货投影 · 发货历史ID','group'=>'历史救援发货','relation'=>'','attribute'=>'shipment_attempt_id','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_rescue_attempt_projection_rows','scope'=>'order'],
            ['id'=>'of__logistics_historical_rescue_attempt_projection_rows__created_at','label'=>'历史救援发货投影 · 创建时间','group'=>'历史救援发货','relation'=>'','attribute'=>'created_at','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_rescue_attempt_projection_rows','scope'=>'order'],
            ['id'=>'of__logistics_historical_rescue_attempt_projection_rows__updated_at','label'=>'历史救援发货投影 · 更新时间','group'=>'历史救援发货','relation'=>'','attribute'=>'updated_at','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_rescue_attempt_projection_rows','scope'=>'order'],
            ['id'=>'of__logistics_historical_rescue_order_projection_rows__id','label'=>'历史救援订单投影 · 记录ID','group'=>'历史救援订单','relation'=>'','attribute'=>'id','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_rescue_order_projection_rows','scope'=>'order'],
            ['id'=>'of__logistics_historical_rescue_order_projection_rows__projection_batch_id','label'=>'历史救援订单投影 · 投影批次ID','group'=>'历史救援订单','relation'=>'','attribute'=>'projection_batch_id','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_rescue_order_projection_rows','scope'=>'order'],
            ['id'=>'of__logistics_historical_rescue_order_projection_rows__source_row_number','label'=>'历史救援订单投影 · 来源行号','group'=>'历史救援订单','relation'=>'','attribute'=>'source_row_number','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_rescue_order_projection_rows','scope'=>'order'],
            ['id'=>'of__logistics_historical_rescue_order_projection_rows__source_order_no','label'=>'历史救援订单投影 · 来源订单号','group'=>'历史救援订单','relation'=>'','attribute'=>'source_order_no','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_rescue_order_projection_rows','scope'=>'order'],
            ['id'=>'of__logistics_historical_rescue_order_projection_rows__decision','label'=>'历史救援订单投影 · 处理决定','group'=>'历史救援订单','relation'=>'','attribute'=>'decision','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_rescue_order_projection_rows','scope'=>'order'],
            ['id'=>'of__logistics_historical_rescue_order_projection_rows__decision_reason','label'=>'历史救援订单投影 · 决定原因','group'=>'历史救援订单','relation'=>'','attribute'=>'decision_reason','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_rescue_order_projection_rows','scope'=>'order'],
            ['id'=>'of__logistics_historical_rescue_order_projection_rows__order_id','label'=>'历史救援订单投影 · 关联订单ID','group'=>'历史救援订单','relation'=>'','attribute'=>'order_id','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_rescue_order_projection_rows','scope'=>'order'],
            ['id'=>'of__logistics_historical_rescue_order_projection_rows__created_at','label'=>'历史救援订单投影 · 创建时间','group'=>'历史救援订单','relation'=>'','attribute'=>'created_at','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_rescue_order_projection_rows','scope'=>'order'],
            ['id'=>'of__logistics_historical_rescue_order_projection_rows__updated_at','label'=>'历史救援订单投影 · 更新时间','group'=>'历史救援订单','relation'=>'','attribute'=>'updated_at','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_rescue_order_projection_rows','scope'=>'order'],
            ['id'=>'of__logistics_historical_shipment_attempt_projection_rows__id','label'=>'历史发货投影 · 记录ID','group'=>'历史发货投影','relation'=>'','attribute'=>'id','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_shipment_attempt_projection_rows','scope'=>'materialization'],
            ['id'=>'of__logistics_historical_shipment_attempt_projection_rows__projection_batch_id','label'=>'历史发货投影 · 投影批次ID','group'=>'历史发货投影','relation'=>'','attribute'=>'projection_batch_id','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_shipment_attempt_projection_rows','scope'=>'materialization'],
            ['id'=>'of__logistics_historical_shipment_attempt_projection_rows__materialization_row_id','label'=>'历史发货投影 · 物化行ID','group'=>'历史发货投影','relation'=>'','attribute'=>'materialization_row_id','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_shipment_attempt_projection_rows','scope'=>'materialization'],
            ['id'=>'of__logistics_historical_shipment_attempt_projection_rows__historical_evidence_id','label'=>'历史发货投影 · 历史证据ID','group'=>'历史发货投影','relation'=>'','attribute'=>'historical_evidence_id','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_shipment_attempt_projection_rows','scope'=>'materialization'],
            ['id'=>'of__logistics_historical_shipment_attempt_projection_rows__source_row_number','label'=>'历史发货投影 · 来源行号','group'=>'历史发货投影','relation'=>'','attribute'=>'source_row_number','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_shipment_attempt_projection_rows','scope'=>'materialization'],
            ['id'=>'of__logistics_historical_shipment_attempt_projection_rows__decision','label'=>'历史发货投影 · 处理决定','group'=>'历史发货投影','relation'=>'','attribute'=>'decision','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_shipment_attempt_projection_rows','scope'=>'materialization'],
            ['id'=>'of__logistics_historical_shipment_attempt_projection_rows__decision_reason','label'=>'历史发货投影 · 决定原因','group'=>'历史发货投影','relation'=>'','attribute'=>'decision_reason','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_shipment_attempt_projection_rows','scope'=>'materialization'],
            ['id'=>'of__logistics_historical_shipment_attempt_projection_rows__shipment_attempt_id','label'=>'历史发货投影 · 发货历史ID','group'=>'历史发货投影','relation'=>'','attribute'=>'shipment_attempt_id','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_shipment_attempt_projection_rows','scope'=>'materialization'],
            ['id'=>'of__logistics_historical_shipment_attempt_projection_rows__created_at','label'=>'历史发货投影 · 创建时间','group'=>'历史发货投影','relation'=>'','attribute'=>'created_at','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_shipment_attempt_projection_rows','scope'=>'materialization'],
            ['id'=>'of__logistics_historical_shipment_attempt_projection_rows__updated_at','label'=>'历史发货投影 · 更新时间','group'=>'历史发货投影','relation'=>'','attribute'=>'updated_at','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_shipment_attempt_projection_rows','scope'=>'materialization'],
            ['id'=>'of__logistics_review_histories__id','label'=>'复核历史 · 记录ID','group'=>'物流复核历史','relation'=>'','attribute'=>'id','permission'=>'logistics.view','resolver'=>'evidence','table'=>'logistics_review_histories','scope'=>'order'],
            ['id'=>'of__logistics_review_histories__logistics_review_id','label'=>'复核历史 · 复核记录ID','group'=>'物流复核历史','relation'=>'','attribute'=>'logistics_review_id','permission'=>'logistics.view','resolver'=>'evidence','table'=>'logistics_review_histories','scope'=>'order'],
            ['id'=>'of__logistics_review_histories__order_id','label'=>'复核历史 · 关联订单ID','group'=>'物流复核历史','relation'=>'','attribute'=>'order_id','permission'=>'logistics.view','resolver'=>'evidence','table'=>'logistics_review_histories','scope'=>'order'],
            ['id'=>'of__logistics_review_histories__event','label'=>'复核历史 · 事件','group'=>'物流复核历史','relation'=>'','attribute'=>'event','permission'=>'logistics.view','resolver'=>'evidence','table'=>'logistics_review_histories','scope'=>'order'],
            ['id'=>'of__logistics_review_histories__status','label'=>'复核历史 · 状态','group'=>'物流复核历史','relation'=>'','attribute'=>'status','permission'=>'logistics.view','resolver'=>'evidence','table'=>'logistics_review_histories','scope'=>'order'],
            ['id'=>'of__logistics_review_histories__actor_id','label'=>'复核历史 · 操作人ID','group'=>'物流复核历史','relation'=>'','attribute'=>'actor_id','permission'=>'logistics.view','resolver'=>'evidence','table'=>'logistics_review_histories','scope'=>'order'],
            ['id'=>'of__logistics_review_histories__destination','label'=>'复核历史 · 目标','group'=>'物流复核历史','relation'=>'','attribute'=>'destination','permission'=>'logistics.view','resolver'=>'evidence','table'=>'logistics_review_histories','scope'=>'order'],
            ['id'=>'of__logistics_review_histories__note','label'=>'复核历史 · 备注','group'=>'物流复核历史','relation'=>'','attribute'=>'note','permission'=>'logistics.view','resolver'=>'evidence','table'=>'logistics_review_histories','scope'=>'order'],
            ['id'=>'of__logistics_review_histories__created_at','label'=>'复核历史 · 创建时间','group'=>'物流复核历史','relation'=>'','attribute'=>'created_at','permission'=>'logistics.view','resolver'=>'evidence','table'=>'logistics_review_histories','scope'=>'order'],
            ['id'=>'of__oms_order_import_claims__id','label'=>'订单导入关联 · 记录ID','group'=>'OMS订单导入关联','relation'=>'','attribute'=>'id','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'oms_order_import_claims','scope'=>'order'],
            ['id'=>'of__oms_order_import_claims__batch_id','label'=>'订单导入关联 · 批次ID','group'=>'OMS订单导入关联','relation'=>'','attribute'=>'batch_id','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'oms_order_import_claims','scope'=>'order'],
            ['id'=>'of__oms_order_import_claims__source_number_normalized','label'=>'订单导入关联 · 标准化来源单号','group'=>'OMS订单导入关联','relation'=>'','attribute'=>'source_number_normalized','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'oms_order_import_claims','scope'=>'order'],
            ['id'=>'of__oms_order_import_claims__order_id','label'=>'订单导入关联 · 关联订单ID','group'=>'OMS订单导入关联','relation'=>'','attribute'=>'order_id','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'oms_order_import_claims','scope'=>'order'],
            ['id'=>'of__oms_order_import_claims__created_at','label'=>'订单导入关联 · 创建时间','group'=>'OMS订单导入关联','relation'=>'','attribute'=>'created_at','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'oms_order_import_claims','scope'=>'order'],
            ['id'=>'of__oms_order_import_claims__updated_at','label'=>'订单导入关联 · 更新时间','group'=>'OMS订单导入关联','relation'=>'','attribute'=>'updated_at','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'oms_order_import_claims','scope'=>'order'],
            ['id'=>'of__oms_order_import_batches__id','label'=>'订单导入批次 · 记录ID','group'=>'OMS订单导入批次','relation'=>'','attribute'=>'id','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'oms_order_import_batches','scope'=>'import_batch'],
            ['id'=>'of__oms_order_import_batches__actor_id','label'=>'订单导入批次 · 操作人ID','group'=>'OMS订单导入批次','relation'=>'','attribute'=>'actor_id','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'oms_order_import_batches','scope'=>'import_batch'],
            ['id'=>'of__oms_order_import_batches__order_count','label'=>'订单导入批次 · 批次订单数量','group'=>'OMS订单导入批次','relation'=>'','attribute'=>'order_count','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'oms_order_import_batches','scope'=>'import_batch'],
            ['id'=>'of__oms_order_import_batches__created_at','label'=>'订单导入批次 · 创建时间','group'=>'OMS订单导入批次','relation'=>'','attribute'=>'created_at','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'oms_order_import_batches','scope'=>'import_batch'],
            ['id'=>'of__oms_order_import_batches__updated_at','label'=>'订单导入批次 · 更新时间','group'=>'OMS订单导入批次','relation'=>'','attribute'=>'updated_at','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'oms_order_import_batches','scope'=>'import_batch'],
            ['id'=>'of__order_manual_field_overrides__id','label'=>'人工字段保护 · 记录ID','group'=>'人工字段保护','relation'=>'','attribute'=>'id','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'order_manual_field_overrides','scope'=>'order'],
            ['id'=>'of__order_manual_field_overrides__order_id','label'=>'人工字段保护 · 关联订单ID','group'=>'人工字段保护','relation'=>'','attribute'=>'order_id','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'order_manual_field_overrides','scope'=>'order'],
            ['id'=>'of__order_manual_field_overrides__field_key','label'=>'人工字段保护 · 保护字段标识','group'=>'人工字段保护','relation'=>'','attribute'=>'field_key','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'order_manual_field_overrides','scope'=>'order'],
            ['id'=>'of__order_manual_field_overrides__actor_id','label'=>'人工字段保护 · 操作人ID','group'=>'人工字段保护','relation'=>'','attribute'=>'actor_id','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'order_manual_field_overrides','scope'=>'order'],
            ['id'=>'of__order_manual_field_overrides__created_at','label'=>'人工字段保护 · 创建时间','group'=>'人工字段保护','relation'=>'','attribute'=>'created_at','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'order_manual_field_overrides','scope'=>'order'],
            ['id'=>'of__order_manual_field_overrides__updated_at','label'=>'人工字段保护 · 更新时间','group'=>'人工字段保护','relation'=>'','attribute'=>'updated_at','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'order_manual_field_overrides','scope'=>'order'],
            ['id'=>'of__shipout_label_stages__id','label'=>'MorePlus面单阶段 · 记录ID','group'=>'MorePlus面单历史','relation'=>'','attribute'=>'id','permission'=>'logistics.view','resolver'=>'evidence','table'=>'shipout_label_stages','scope'=>'order'],
            ['id'=>'of__shipout_label_stages__order_id','label'=>'MorePlus面单阶段 · 关联订单ID','group'=>'MorePlus面单历史','relation'=>'','attribute'=>'order_id','permission'=>'logistics.view','resolver'=>'evidence','table'=>'shipout_label_stages','scope'=>'order'],
            ['id'=>'of__shipout_label_stages__actor_id','label'=>'MorePlus面单阶段 · 操作人ID','group'=>'MorePlus面单历史','relation'=>'','attribute'=>'actor_id','permission'=>'logistics.view','resolver'=>'evidence','table'=>'shipout_label_stages','scope'=>'order'],
            ['id'=>'of__shipout_label_stages__tracking_number','label'=>'MorePlus面单阶段 · 物流单号','group'=>'MorePlus面单历史','relation'=>'','attribute'=>'tracking_number','permission'=>'logistics.view','resolver'=>'evidence','table'=>'shipout_label_stages','scope'=>'order'],
            ['id'=>'of__shipout_label_stages__carrier_id','label'=>'MorePlus面单阶段 · 物流商ID','group'=>'MorePlus面单历史','relation'=>'','attribute'=>'carrier_id','permission'=>'logistics.view','resolver'=>'evidence','table'=>'shipout_label_stages','scope'=>'order'],
            ['id'=>'of__shipout_label_stages__expires_at','label'=>'MorePlus面单阶段 · 过期时间','group'=>'MorePlus面单历史','relation'=>'','attribute'=>'expires_at','permission'=>'logistics.view','resolver'=>'evidence','table'=>'shipout_label_stages','scope'=>'order'],
            ['id'=>'of__shipout_label_stages__used_at','label'=>'MorePlus面单阶段 · 使用时间','group'=>'MorePlus面单历史','relation'=>'','attribute'=>'used_at','permission'=>'logistics.view','resolver'=>'evidence','table'=>'shipout_label_stages','scope'=>'order'],
            ['id'=>'of__shipout_label_stages__created_at','label'=>'MorePlus面单阶段 · 创建时间','group'=>'MorePlus面单历史','relation'=>'','attribute'=>'created_at','permission'=>'logistics.view','resolver'=>'evidence','table'=>'shipout_label_stages','scope'=>'order'],
            ['id'=>'of__shipout_label_stages__updated_at','label'=>'MorePlus面单阶段 · 更新时间','group'=>'MorePlus面单历史','relation'=>'','attribute'=>'updated_at','permission'=>'logistics.view','resolver'=>'evidence','table'=>'shipout_label_stages','scope'=>'order'],
            ['id'=>'of__sync_outbox__id','label'=>'同步队列 · 记录ID','group'=>'同步任务','relation'=>'','attribute'=>'id','permission'=>'sync.view','resolver'=>'evidence','table'=>'sync_outbox','scope'=>'outbox_typed'],
            ['id'=>'of__sync_outbox__operation','label'=>'同步队列 · 操作类型','group'=>'同步任务','relation'=>'','attribute'=>'operation','permission'=>'sync.view','resolver'=>'evidence','table'=>'sync_outbox','scope'=>'outbox_typed'],
            ['id'=>'of__sync_outbox__aggregate_type','label'=>'同步队列 · 聚合实体类型','group'=>'同步任务','relation'=>'','attribute'=>'aggregate_type','permission'=>'sync.view','resolver'=>'evidence','table'=>'sync_outbox','scope'=>'outbox_typed'],
            ['id'=>'of__sync_outbox__aggregate_id','label'=>'同步队列 · 聚合实体ID','group'=>'同步任务','relation'=>'','attribute'=>'aggregate_id','permission'=>'sync.view','resolver'=>'evidence','table'=>'sync_outbox','scope'=>'outbox_typed'],
            ['id'=>'of__sync_outbox__provider_key','label'=>'同步队列 · 服务商标识','group'=>'同步任务','relation'=>'','attribute'=>'provider_key','permission'=>'sync.view','resolver'=>'evidence','table'=>'sync_outbox','scope'=>'outbox_typed'],
            ['id'=>'of__sync_outbox__connection_key','label'=>'同步队列 · 连接标识','group'=>'同步任务','relation'=>'','attribute'=>'connection_key','permission'=>'sync.view','resolver'=>'evidence','table'=>'sync_outbox','scope'=>'outbox_typed'],
            ['id'=>'of__sync_outbox__status','label'=>'同步队列 · 状态','group'=>'同步任务','relation'=>'','attribute'=>'status','permission'=>'sync.view','resolver'=>'evidence','table'=>'sync_outbox','scope'=>'outbox_typed'],
            ['id'=>'of__sync_outbox__attempts','label'=>'同步队列 · 尝试次数','group'=>'同步任务','relation'=>'','attribute'=>'attempts','permission'=>'sync.view','resolver'=>'evidence','table'=>'sync_outbox','scope'=>'outbox_typed'],
            ['id'=>'of__sync_outbox__max_attempts','label'=>'同步队列 · 最大尝试次数','group'=>'同步任务','relation'=>'','attribute'=>'max_attempts','permission'=>'sync.view','resolver'=>'evidence','table'=>'sync_outbox','scope'=>'outbox_typed'],
            ['id'=>'of__sync_outbox__available_at','label'=>'同步队列 · 可执行时间','group'=>'同步任务','relation'=>'','attribute'=>'available_at','permission'=>'sync.view','resolver'=>'evidence','table'=>'sync_outbox','scope'=>'outbox_typed'],
            ['id'=>'of__sync_outbox__locked_at','label'=>'同步队列 · 锁定时间','group'=>'同步任务','relation'=>'','attribute'=>'locked_at','permission'=>'sync.view','resolver'=>'evidence','table'=>'sync_outbox','scope'=>'outbox_typed'],
            ['id'=>'of__sync_outbox__last_attempted_at','label'=>'同步队列 · 最后尝试时间','group'=>'同步任务','relation'=>'','attribute'=>'last_attempted_at','permission'=>'sync.view','resolver'=>'evidence','table'=>'sync_outbox','scope'=>'outbox_typed'],
            ['id'=>'of__sync_outbox__completed_at','label'=>'同步队列 · 完成时间','group'=>'同步任务','relation'=>'','attribute'=>'completed_at','permission'=>'sync.view','resolver'=>'evidence','table'=>'sync_outbox','scope'=>'outbox_typed'],
            ['id'=>'of__sync_outbox__failed_at','label'=>'同步队列 · 失败时间','group'=>'同步任务','relation'=>'','attribute'=>'failed_at','permission'=>'sync.view','resolver'=>'evidence','table'=>'sync_outbox','scope'=>'outbox_typed'],
            ['id'=>'of__sync_outbox__last_error_code','label'=>'同步队列 · 最后错误代码','group'=>'同步任务','relation'=>'','attribute'=>'last_error_code','permission'=>'sync.view','resolver'=>'evidence','table'=>'sync_outbox','scope'=>'outbox_typed'],
            ['id'=>'of__sync_outbox__created_at','label'=>'同步队列 · 创建时间','group'=>'同步任务','relation'=>'','attribute'=>'created_at','permission'=>'sync.view','resolver'=>'evidence','table'=>'sync_outbox','scope'=>'outbox_typed'],
            ['id'=>'of__sync_outbox__updated_at','label'=>'同步队列 · 更新时间','group'=>'同步任务','relation'=>'','attribute'=>'updated_at','permission'=>'sync.view','resolver'=>'evidence','table'=>'sync_outbox','scope'=>'outbox_typed'],
            ['id'=>'of__sync_run_items__id','label'=>'同步运行明细 · 记录ID','group'=>'同步运行历史','relation'=>'','attribute'=>'id','permission'=>'sync.view','resolver'=>'evidence','table'=>'sync_run_items','scope'=>'order_or_shipment'],
            ['id'=>'of__sync_run_items__sync_run_id','label'=>'同步运行明细 · 同步运行ID','group'=>'同步运行历史','relation'=>'','attribute'=>'sync_run_id','permission'=>'sync.view','resolver'=>'evidence','table'=>'sync_run_items','scope'=>'order_or_shipment'],
            ['id'=>'of__sync_run_items__sequence','label'=>'同步运行明细 · 序号','group'=>'同步运行历史','relation'=>'','attribute'=>'sequence','permission'=>'sync.view','resolver'=>'evidence','table'=>'sync_run_items','scope'=>'order_or_shipment'],
            ['id'=>'of__sync_run_items__operation','label'=>'同步运行明细 · 操作类型','group'=>'同步运行历史','relation'=>'','attribute'=>'operation','permission'=>'sync.view','resolver'=>'evidence','table'=>'sync_run_items','scope'=>'order_or_shipment'],
            ['id'=>'of__sync_run_items__order_id','label'=>'同步运行明细 · 关联订单ID','group'=>'同步运行历史','relation'=>'','attribute'=>'order_id','permission'=>'sync.view','resolver'=>'evidence','table'=>'sync_run_items','scope'=>'order_or_shipment'],
            ['id'=>'of__sync_run_items__shipment_id','label'=>'同步运行明细 · 关联发货ID','group'=>'同步运行历史','relation'=>'','attribute'=>'shipment_id','permission'=>'sync.view','resolver'=>'evidence','table'=>'sync_run_items','scope'=>'order_or_shipment'],
            ['id'=>'of__sync_run_items__outbox_id','label'=>'同步运行明细 · 队列记录ID','group'=>'同步运行历史','relation'=>'','attribute'=>'outbox_id','permission'=>'sync.view','resolver'=>'evidence','table'=>'sync_run_items','scope'=>'order_or_shipment'],
            ['id'=>'of__sync_run_items__provider_reference','label'=>'同步运行明细 · 服务商参考号','group'=>'同步运行历史','relation'=>'','attribute'=>'provider_reference','permission'=>'sync.view','resolver'=>'evidence','table'=>'sync_run_items','scope'=>'order_or_shipment'],
            ['id'=>'of__sync_run_items__status','label'=>'同步运行明细 · 状态','group'=>'同步运行历史','relation'=>'','attribute'=>'status','permission'=>'sync.view','resolver'=>'evidence','table'=>'sync_run_items','scope'=>'order_or_shipment'],
            ['id'=>'of__sync_run_items__result_code','label'=>'同步运行明细 · 结果代码','group'=>'同步运行历史','relation'=>'','attribute'=>'result_code','permission'=>'sync.view','resolver'=>'evidence','table'=>'sync_run_items','scope'=>'order_or_shipment'],
            ['id'=>'of__sync_run_items__error_code','label'=>'同步运行明细 · 错误代码','group'=>'同步运行历史','relation'=>'','attribute'=>'error_code','permission'=>'sync.view','resolver'=>'evidence','table'=>'sync_run_items','scope'=>'order_or_shipment'],
            ['id'=>'of__sync_run_items__started_at','label'=>'同步运行明细 · 开始时间','group'=>'同步运行历史','relation'=>'','attribute'=>'started_at','permission'=>'sync.view','resolver'=>'evidence','table'=>'sync_run_items','scope'=>'order_or_shipment'],
            ['id'=>'of__sync_run_items__completed_at','label'=>'同步运行明细 · 完成时间','group'=>'同步运行历史','relation'=>'','attribute'=>'completed_at','permission'=>'sync.view','resolver'=>'evidence','table'=>'sync_run_items','scope'=>'order_or_shipment'],
            ['id'=>'of__sync_run_items__created_at','label'=>'同步运行明细 · 创建时间','group'=>'同步运行历史','relation'=>'','attribute'=>'created_at','permission'=>'sync.view','resolver'=>'evidence','table'=>'sync_run_items','scope'=>'order_or_shipment'],
            ['id'=>'of__sync_run_items__updated_at','label'=>'同步运行明细 · 更新时间','group'=>'同步运行历史','relation'=>'','attribute'=>'updated_at','permission'=>'sync.view','resolver'=>'evidence','table'=>'sync_run_items','scope'=>'order_or_shipment'],
            ['id'=>'of__sync_run_items__product_id','label'=>'同步运行明细 · 关联产品ID','group'=>'同步运行历史','relation'=>'','attribute'=>'product_id','permission'=>'sync.view','resolver'=>'evidence','table'=>'sync_run_items','scope'=>'order_or_shipment'],
            ['id'=>'of__warehouse_inventory_lot_consumptions__id','label'=>'订单库存批次消耗 · 记录ID','group'=>'订单库存批次消耗','relation'=>'','attribute'=>'id','permission'=>'inventory.view','resolver'=>'evidence','table'=>'warehouse_inventory_lot_consumptions','scope'=>'shipment_order'],
            ['id'=>'of__warehouse_inventory_lot_consumptions__shipment_id','label'=>'订单库存批次消耗 · 关联发货ID','group'=>'订单库存批次消耗','relation'=>'','attribute'=>'shipment_id','permission'=>'inventory.view','resolver'=>'evidence','table'=>'warehouse_inventory_lot_consumptions','scope'=>'shipment_order'],
            ['id'=>'of__warehouse_inventory_lot_consumptions__order_id','label'=>'订单库存批次消耗 · 关联订单ID','group'=>'订单库存批次消耗','relation'=>'','attribute'=>'order_id','permission'=>'inventory.view','resolver'=>'evidence','table'=>'warehouse_inventory_lot_consumptions','scope'=>'shipment_order'],
            ['id'=>'of__warehouse_inventory_lot_consumptions__order_item_id','label'=>'订单库存批次消耗 · 关联商品行ID','group'=>'订单库存批次消耗','relation'=>'','attribute'=>'order_item_id','permission'=>'inventory.view','resolver'=>'evidence','table'=>'warehouse_inventory_lot_consumptions','scope'=>'shipment_order'],
            ['id'=>'of__warehouse_inventory_lot_consumptions__warehouse_id','label'=>'订单库存批次消耗 · 仓库ID','group'=>'订单库存批次消耗','relation'=>'','attribute'=>'warehouse_id','permission'=>'inventory.view','resolver'=>'evidence','table'=>'warehouse_inventory_lot_consumptions','scope'=>'shipment_order'],
            ['id'=>'of__warehouse_inventory_lot_consumptions__product_id','label'=>'订单库存批次消耗 · 关联产品ID','group'=>'订单库存批次消耗','relation'=>'','attribute'=>'product_id','permission'=>'inventory.view','resolver'=>'evidence','table'=>'warehouse_inventory_lot_consumptions','scope'=>'shipment_order'],
            ['id'=>'of__warehouse_inventory_lot_consumptions__stock_status','label'=>'订单库存批次消耗 · 库存状态','group'=>'订单库存批次消耗','relation'=>'','attribute'=>'stock_status','permission'=>'inventory.view','resolver'=>'evidence','table'=>'warehouse_inventory_lot_consumptions','scope'=>'shipment_order'],
            ['id'=>'of__warehouse_inventory_lot_consumptions__putaway_date','label'=>'订单库存批次消耗 · 上架日期','group'=>'订单库存批次消耗','relation'=>'','attribute'=>'putaway_date','permission'=>'inventory.view','resolver'=>'evidence','table'=>'warehouse_inventory_lot_consumptions','scope'=>'shipment_order'],
            ['id'=>'of__warehouse_inventory_lot_consumptions__source_sync_batch_id','label'=>'订单库存批次消耗 · 来源同步批次ID','group'=>'订单库存批次消耗','relation'=>'','attribute'=>'source_sync_batch_id','permission'=>'inventory.view','resolver'=>'evidence','table'=>'warehouse_inventory_lot_consumptions','scope'=>'shipment_order'],
            ['id'=>'of__warehouse_inventory_lot_consumptions__quantity','label'=>'订单库存批次消耗 · 数量','group'=>'订单库存批次消耗','relation'=>'','attribute'=>'quantity','permission'=>'inventory.view','resolver'=>'evidence','table'=>'warehouse_inventory_lot_consumptions','scope'=>'shipment_order'],
            ['id'=>'of__warehouse_inventory_lot_consumptions__consumed_at','label'=>'订单库存批次消耗 · 库存消耗时间','group'=>'订单库存批次消耗','relation'=>'','attribute'=>'consumed_at','permission'=>'inventory.view','resolver'=>'evidence','table'=>'warehouse_inventory_lot_consumptions','scope'=>'shipment_order'],
            ['id'=>'of__warehouse_inventory_lot_consumptions__lot_business_key','label'=>'订单库存批次消耗 · 批次业务标识','group'=>'订单库存批次消耗','relation'=>'','attribute'=>'lot_business_key','permission'=>'inventory.view','resolver'=>'evidence','table'=>'warehouse_inventory_lot_consumptions','scope'=>'shipment_order'],
            ['id'=>'of__warehouse_inventory_lot_consumptions__source_reference','label'=>'订单库存批次消耗 · 来源参考','group'=>'订单库存批次消耗','relation'=>'','attribute'=>'source_reference','permission'=>'inventory.view','resolver'=>'evidence','table'=>'warehouse_inventory_lot_consumptions','scope'=>'shipment_order'],
            ['id'=>'of__warehouse_inventory_lot_consumptions__captured_at','label'=>'订单库存批次消耗 · 采集时间','group'=>'订单库存批次消耗','relation'=>'','attribute'=>'captured_at','permission'=>'inventory.view','resolver'=>'evidence','table'=>'warehouse_inventory_lot_consumptions','scope'=>'shipment_order'],
            ['id'=>'of__warehouse_inventory_lot_consumptions__created_at','label'=>'订单库存批次消耗 · 创建时间','group'=>'订单库存批次消耗','relation'=>'','attribute'=>'created_at','permission'=>'inventory.view','resolver'=>'evidence','table'=>'warehouse_inventory_lot_consumptions','scope'=>'shipment_order'],
            ['id'=>'of__warehouse_inventory_lot_consumptions__updated_at','label'=>'订单库存批次消耗 · 更新时间','group'=>'订单库存批次消耗','relation'=>'','attribute'=>'updated_at','permission'=>'inventory.view','resolver'=>'evidence','table'=>'warehouse_inventory_lot_consumptions','scope'=>'shipment_order'],
            ['id'=>'of__warehouse_inventory_lot_consumptions__source_inventory_lot_id','label'=>'订单库存批次消耗 · 来源库存批次ID','group'=>'订单库存批次消耗','relation'=>'','attribute'=>'source_inventory_lot_id','permission'=>'inventory.view','resolver'=>'evidence','table'=>'warehouse_inventory_lot_consumptions','scope'=>'shipment_order'],
            ['id'=>'of__warehouse_inventory_lot_consumptions__aging_months_charged','label'=>'订单库存批次消耗 · 计费库龄月数','group'=>'库存消耗费用','relation'=>'','attribute'=>'aging_months_charged','permission'=>'analysis.view','resolver'=>'evidence','table'=>'warehouse_inventory_lot_consumptions','scope'=>'shipment_order'],
            ['id'=>'of__warehouse_inventory_lot_consumptions__unit_storage_cost_cny','label'=>'订单库存批次消耗 · 单位仓储费人民币','group'=>'库存消耗费用','relation'=>'','attribute'=>'unit_storage_cost_cny','permission'=>'analysis.view','resolver'=>'evidence','table'=>'warehouse_inventory_lot_consumptions','scope'=>'shipment_order'],
            ['id'=>'of__warehouse_inventory_lot_consumptions__allocated_storage_cost_cny','label'=>'订单库存批次消耗 · 分摊仓储费人民币','group'=>'库存消耗费用','relation'=>'','attribute'=>'allocated_storage_cost_cny','permission'=>'analysis.view','resolver'=>'evidence','table'=>'warehouse_inventory_lot_consumptions','scope'=>'shipment_order'],
            ['id'=>'of__warehouse_storage_cost_import_rows__id','label'=>'仓储费导入行 · 记录ID','group'=>'仓储费导入','relation'=>'','attribute'=>'id','permission'=>'analysis.view','resolver'=>'evidence','table'=>'warehouse_storage_cost_import_rows','scope'=>'order_or_shipment'],
            ['id'=>'of__warehouse_storage_cost_import_rows__batch_id','label'=>'仓储费导入行 · 批次ID','group'=>'仓储费导入','relation'=>'','attribute'=>'batch_id','permission'=>'analysis.view','resolver'=>'evidence','table'=>'warehouse_storage_cost_import_rows','scope'=>'order_or_shipment'],
            ['id'=>'of__warehouse_storage_cost_import_rows__source_row_number','label'=>'仓储费导入行 · 来源行号','group'=>'仓储费导入','relation'=>'','attribute'=>'source_row_number','permission'=>'analysis.view','resolver'=>'evidence','table'=>'warehouse_storage_cost_import_rows','scope'=>'order_or_shipment'],
            ['id'=>'of__warehouse_storage_cost_import_rows__reference_number','label'=>'仓储费导入行 · 参考单号','group'=>'仓储费导入','relation'=>'','attribute'=>'reference_number','permission'=>'analysis.view','resolver'=>'evidence','table'=>'warehouse_storage_cost_import_rows','scope'=>'order_or_shipment'],
            ['id'=>'of__warehouse_storage_cost_import_rows__tracking_number','label'=>'仓储费导入行 · 物流单号','group'=>'仓储费导入','relation'=>'','attribute'=>'tracking_number','permission'=>'analysis.view','resolver'=>'evidence','table'=>'warehouse_storage_cost_import_rows','scope'=>'order_or_shipment'],
            ['id'=>'of__warehouse_storage_cost_import_rows__outbound_units','label'=>'仓储费导入行 · 出库数量','group'=>'仓储费导入','relation'=>'','attribute'=>'outbound_units','permission'=>'analysis.view','resolver'=>'evidence','table'=>'warehouse_storage_cost_import_rows','scope'=>'order_or_shipment'],
            ['id'=>'of__warehouse_storage_cost_import_rows__shipment_id','label'=>'仓储费导入行 · 关联发货ID','group'=>'仓储费导入','relation'=>'','attribute'=>'shipment_id','permission'=>'analysis.view','resolver'=>'evidence','table'=>'warehouse_storage_cost_import_rows','scope'=>'order_or_shipment'],
            ['id'=>'of__warehouse_storage_cost_import_rows__order_id','label'=>'仓储费导入行 · 关联订单ID','group'=>'仓储费导入','relation'=>'','attribute'=>'order_id','permission'=>'analysis.view','resolver'=>'evidence','table'=>'warehouse_storage_cost_import_rows','scope'=>'order_or_shipment'],
            ['id'=>'of__warehouse_storage_cost_import_rows__decision','label'=>'仓储费导入行 · 处理决定','group'=>'仓储费导入','relation'=>'','attribute'=>'decision','permission'=>'analysis.view','resolver'=>'evidence','table'=>'warehouse_storage_cost_import_rows','scope'=>'order_or_shipment'],
            ['id'=>'of__warehouse_storage_cost_import_rows__reason_code','label'=>'仓储费导入行 · 原因代码','group'=>'仓储费导入','relation'=>'','attribute'=>'reason_code','permission'=>'analysis.view','resolver'=>'evidence','table'=>'warehouse_storage_cost_import_rows','scope'=>'order_or_shipment'],
            ['id'=>'of__warehouse_storage_cost_import_rows__allocated_source_amount','label'=>'仓储费导入行 · 来源分摊金额','group'=>'仓储费导入','relation'=>'','attribute'=>'allocated_source_amount','permission'=>'analysis.view','resolver'=>'evidence','table'=>'warehouse_storage_cost_import_rows','scope'=>'order_or_shipment'],
            ['id'=>'of__warehouse_storage_cost_import_rows__created_at','label'=>'仓储费导入行 · 创建时间','group'=>'仓储费导入','relation'=>'','attribute'=>'created_at','permission'=>'analysis.view','resolver'=>'evidence','table'=>'warehouse_storage_cost_import_rows','scope'=>'order_or_shipment'],
            ['id'=>'of__warehouse_storage_cost_import_rows__updated_at','label'=>'仓储费导入行 · 更新时间','group'=>'仓储费导入','relation'=>'','attribute'=>'updated_at','permission'=>'analysis.view','resolver'=>'evidence','table'=>'warehouse_storage_cost_import_rows','scope'=>'order_or_shipment'],
            ['id'=>'of__xlwms_reshipments__id','label'=>'XLWMS补发记录 · 记录ID','group'=>'XLWMS补发历史','relation'=>'','attribute'=>'id','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_reshipments','scope'=>'original_shipment_order'],
            ['id'=>'of__xlwms_reshipments__original_order_id','label'=>'XLWMS补发记录 · 原订单ID','group'=>'XLWMS补发历史','relation'=>'','attribute'=>'original_order_id','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_reshipments','scope'=>'original_shipment_order'],
            ['id'=>'of__xlwms_reshipments__original_shipment_id','label'=>'XLWMS补发记录 · 原发货ID','group'=>'XLWMS补发历史','relation'=>'','attribute'=>'original_shipment_id','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_reshipments','scope'=>'original_shipment_order'],
            ['id'=>'of__xlwms_reshipments__warehouse_id','label'=>'XLWMS补发记录 · 仓库ID','group'=>'XLWMS补发历史','relation'=>'','attribute'=>'warehouse_id','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_reshipments','scope'=>'original_shipment_order'],
            ['id'=>'of__xlwms_reshipments__request_id','label'=>'XLWMS补发记录 · 请求ID','group'=>'XLWMS补发历史','relation'=>'','attribute'=>'request_id','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_reshipments','scope'=>'original_shipment_order'],
            ['id'=>'of__xlwms_reshipments__third_order_no','label'=>'XLWMS补发记录 · 第三方订单号','group'=>'XLWMS补发历史','relation'=>'','attribute'=>'third_order_no','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_reshipments','scope'=>'original_shipment_order'],
            ['id'=>'of__xlwms_reshipments__original_oms_order_no','label'=>'XLWMS补发记录 · 原OMS单号','group'=>'XLWMS补发历史','relation'=>'','attribute'=>'original_oms_order_no','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_reshipments','scope'=>'original_shipment_order'],
            ['id'=>'of__xlwms_reshipments__oms_order_no','label'=>'XLWMS补发记录 · OMS订单号','group'=>'XLWMS补发历史','relation'=>'','attribute'=>'oms_order_no','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_reshipments','scope'=>'original_shipment_order'],
            ['id'=>'of__xlwms_reshipments__status','label'=>'XLWMS补发记录 · 状态','group'=>'XLWMS补发历史','relation'=>'','attribute'=>'status','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_reshipments','scope'=>'original_shipment_order'],
            ['id'=>'of__xlwms_reshipments__reason','label'=>'XLWMS补发记录 · 原因','group'=>'XLWMS补发历史','relation'=>'','attribute'=>'reason','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_reshipments','scope'=>'original_shipment_order'],
            ['id'=>'of__xlwms_reshipments__memo','label'=>'XLWMS补发记录 · 补充备注','group'=>'XLWMS补发历史','relation'=>'','attribute'=>'memo','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_reshipments','scope'=>'original_shipment_order'],
            ['id'=>'of__xlwms_reshipments__requested_by','label'=>'XLWMS补发记录 · 申请人ID','group'=>'XLWMS补发历史','relation'=>'','attribute'=>'requested_by','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_reshipments','scope'=>'original_shipment_order'],
            ['id'=>'of__xlwms_reshipments__approved_by','label'=>'XLWMS补发记录 · 批准人ID','group'=>'XLWMS补发历史','relation'=>'','attribute'=>'approved_by','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_reshipments','scope'=>'original_shipment_order'],
            ['id'=>'of__xlwms_reshipments__oms_checked_at','label'=>'XLWMS补发记录 · OMS检查时间','group'=>'XLWMS补发历史','relation'=>'','attribute'=>'oms_checked_at','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_reshipments','scope'=>'original_shipment_order'],
            ['id'=>'of__xlwms_reshipments__last_error_code','label'=>'XLWMS补发记录 · 最后错误代码','group'=>'XLWMS补发历史','relation'=>'','attribute'=>'last_error_code','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_reshipments','scope'=>'original_shipment_order'],
            ['id'=>'of__xlwms_reshipments__created_at','label'=>'XLWMS补发记录 · 创建时间','group'=>'XLWMS补发历史','relation'=>'','attribute'=>'created_at','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_reshipments','scope'=>'original_shipment_order'],
            ['id'=>'of__xlwms_reshipments__updated_at','label'=>'XLWMS补发记录 · 更新时间','group'=>'XLWMS补发历史','relation'=>'','attribute'=>'updated_at','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_reshipments','scope'=>'original_shipment_order'],
            ['id'=>'of__xlwms_reshipments__oms_status_code','label'=>'XLWMS补发记录 · OMS状态代码','group'=>'XLWMS补发历史','relation'=>'','attribute'=>'oms_status_code','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_reshipments','scope'=>'original_shipment_order'],
            ['id'=>'of__xlwms_reshipments__oms_tracking_no','label'=>'XLWMS补发记录 · OMS物流单号','group'=>'XLWMS补发历史','relation'=>'','attribute'=>'oms_tracking_no','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_reshipments','scope'=>'original_shipment_order'],
            ['id'=>'of__xlwms_reshipments__oms_status_checked_at','label'=>'XLWMS补发记录 · OMS状态检查时间','group'=>'XLWMS补发历史','relation'=>'','attribute'=>'oms_status_checked_at','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_reshipments','scope'=>'original_shipment_order'],
            ['id'=>'of__xlwms_reshipments__cost_status','label'=>'XLWMS补发记录 · 成本状态','group'=>'补发成本','relation'=>'','attribute'=>'cost_status','permission'=>'analysis.view','resolver'=>'evidence','table'=>'xlwms_reshipments','scope'=>'original_shipment_order'],
            ['id'=>'of__xlwms_reshipments__additional_cost_cny','label'=>'XLWMS补发记录 · 额外成本人民币','group'=>'补发成本','relation'=>'','attribute'=>'additional_cost_cny','permission'=>'analysis.view','resolver'=>'evidence','table'=>'xlwms_reshipments','scope'=>'original_shipment_order'],
            ['id'=>'of__xlwms_reshipments__cost_evidence_reference','label'=>'XLWMS补发记录 · 成本证据参考','group'=>'补发成本','relation'=>'','attribute'=>'cost_evidence_reference','permission'=>'analysis.view','resolver'=>'evidence','table'=>'xlwms_reshipments','scope'=>'original_shipment_order'],
            ['id'=>'of__xlwms_web_draft_attempts__id','label'=>'XLWMS草稿推单 · 记录ID','group'=>'XLWMS草稿推单历史','relation'=>'','attribute'=>'id','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_web_draft_attempts','scope'=>'order'],
            ['id'=>'of__xlwms_web_draft_attempts__order_id','label'=>'XLWMS草稿推单 · 关联订单ID','group'=>'XLWMS草稿推单历史','relation'=>'','attribute'=>'order_id','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_web_draft_attempts','scope'=>'order'],
            ['id'=>'of__xlwms_web_draft_attempts__warehouse_id','label'=>'XLWMS草稿推单 · 仓库ID','group'=>'XLWMS草稿推单历史','relation'=>'','attribute'=>'warehouse_id','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_web_draft_attempts','scope'=>'order'],
            ['id'=>'of__xlwms_web_draft_attempts__attempt_ref','label'=>'XLWMS草稿推单 · 尝试参考标识','group'=>'XLWMS草稿推单历史','relation'=>'','attribute'=>'attempt_ref','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_web_draft_attempts','scope'=>'order'],
            ['id'=>'of__xlwms_web_draft_attempts__state','label'=>'XLWMS草稿推单 · 处理状态','group'=>'XLWMS草稿推单历史','relation'=>'','attribute'=>'state','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_web_draft_attempts','scope'=>'order'],
            ['id'=>'of__xlwms_web_draft_attempts__oms_order_no','label'=>'XLWMS草稿推单 · OMS订单号','group'=>'XLWMS草稿推单历史','relation'=>'','attribute'=>'oms_order_no','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_web_draft_attempts','scope'=>'order'],
            ['id'=>'of__xlwms_web_draft_attempts__duplicate_match_field','label'=>'XLWMS草稿推单 · 重复匹配字段','group'=>'XLWMS草稿推单历史','relation'=>'','attribute'=>'duplicate_match_field','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_web_draft_attempts','scope'=>'order'],
            ['id'=>'of__xlwms_web_draft_attempts__failure_code','label'=>'XLWMS草稿推单 · 失败代码','group'=>'XLWMS草稿推单历史','relation'=>'','attribute'=>'failure_code','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_web_draft_attempts','scope'=>'order'],
            ['id'=>'of__xlwms_web_draft_attempts__requested_by','label'=>'XLWMS草稿推单 · 申请人ID','group'=>'XLWMS草稿推单历史','relation'=>'','attribute'=>'requested_by','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_web_draft_attempts','scope'=>'order'],
            ['id'=>'of__xlwms_web_draft_attempts__created_at','label'=>'XLWMS草稿推单 · 创建时间','group'=>'XLWMS草稿推单历史','relation'=>'','attribute'=>'created_at','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_web_draft_attempts','scope'=>'order'],
            ['id'=>'of__xlwms_web_draft_attempts__updated_at','label'=>'XLWMS草稿推单 · 更新时间','group'=>'XLWMS草稿推单历史','relation'=>'','attribute'=>'updated_at','permission'=>'logistics.view','resolver'=>'evidence','table'=>'xlwms_web_draft_attempts','scope'=>'order'],
            ['id'=>'of__structured__manual_assignments_list_order_item_id','label'=>'订单商品行ID','group'=>'分仓历史方案','relation'=>'fulfillmentAllocation','attribute'=>'manual_assignments','permission'=>'logistics.view','resolver'=>'structured','path'=>'[].order_item_id'],
            ['id'=>'of__structured__manual_assignments_list_source_code','label'=>'分配来源仓代码','group'=>'分仓历史方案','relation'=>'fulfillmentAllocation','attribute'=>'manual_assignments','permission'=>'logistics.view','resolver'=>'structured','path'=>'[].source_code'],
            ['id'=>'of__structured__manual_assignments_list_gift_mapping_id','label'=>'赠品映射ID','group'=>'分仓历史方案','relation'=>'fulfillmentAllocation','attribute'=>'manual_assignments','permission'=>'logistics.view','resolver'=>'structured','path'=>'[].gift_mapping_id'],
            ['id'=>'of__structured__manual_assignments_list_replacement_product_id','label'=>'替换产品ID','group'=>'分仓历史方案','relation'=>'fulfillmentAllocation','attribute'=>'manual_assignments','permission'=>'logistics.view','resolver'=>'structured','path'=>'[].replacement_product_id'],
            ['id'=>'of__structured__manual_assignments_list_carrier','label'=>'指定物流商','group'=>'分仓历史方案','relation'=>'fulfillmentAllocation','attribute'=>'manual_assignments','permission'=>'logistics.view','resolver'=>'structured','path'=>'[].carrier'],
            ['id'=>'of__structured__manual_assignments_list_service','label'=>'指定运输服务','group'=>'分仓历史方案','relation'=>'fulfillmentAllocation','attribute'=>'manual_assignments','permission'=>'logistics.view','resolver'=>'structured','path'=>'[].service'],
            ['id'=>'of__structured__manual_assignments_list_carrier_selection_source','label'=>'物流商选择来源','group'=>'分仓历史方案','relation'=>'fulfillmentAllocation','attribute'=>'manual_assignments','permission'=>'logistics.view','resolver'=>'structured','path'=>'[].carrier_selection_source'],
            ['id'=>'of__structured__manual_assignments_list_resolved_fulfillment_sku','label'=>'分配后履约SKU','group'=>'分仓历史方案','relation'=>'fulfillmentAllocation','attribute'=>'manual_assignments','permission'=>'logistics.view','resolver'=>'structured','path'=>'[].resolved_fulfillment_sku'],
            ['id'=>'of__structured__manual_assignments_list_resolved_product_id','label'=>'分配后产品ID','group'=>'分仓历史方案','relation'=>'fulfillmentAllocation','attribute'=>'manual_assignments','permission'=>'logistics.view','resolver'=>'structured','path'=>'[].resolved_product_id'],
            ['id'=>'of__structured__plan_snapshot_plan_key','label'=>'方案键','group'=>'分仓历史方案','relation'=>'fulfillmentAllocation','attribute'=>'plan_snapshot','permission'=>'logistics.view','resolver'=>'structured','path'=>'plan_key'],
            ['id'=>'of__structured__plan_snapshot_plan_type','label'=>'方案类型','group'=>'分仓历史方案','relation'=>'fulfillmentAllocation','attribute'=>'plan_snapshot','permission'=>'logistics.view','resolver'=>'structured','path'=>'plan_type'],
            ['id'=>'of__structured__plan_snapshot_is_split','label'=>'是否拆单','group'=>'分仓历史方案','relation'=>'fulfillmentAllocation','attribute'=>'plan_snapshot','permission'=>'logistics.view','resolver'=>'structured','path'=>'is_split'],
            ['id'=>'of__structured__plan_snapshot_shipment_count','label'=>'发货段数量','group'=>'分仓历史方案','relation'=>'fulfillmentAllocation','attribute'=>'plan_snapshot','permission'=>'logistics.view','resolver'=>'structured','path'=>'shipment_count'],
            ['id'=>'of__structured__plan_snapshot_human_review_required','label'=>'是否需人工核验','group'=>'分仓历史方案','relation'=>'fulfillmentAllocation','attribute'=>'plan_snapshot','permission'=>'logistics.view','resolver'=>'structured','path'=>'human_review_required'],
            ['id'=>'of__structured__plan_snapshot_execution_status','label'=>'执行状态','group'=>'分仓历史方案','relation'=>'fulfillmentAllocation','attribute'=>'plan_snapshot','permission'=>'logistics.view','resolver'=>'structured','path'=>'execution_status'],
            ['id'=>'of__structured__plan_snapshot_segments_list_source_type','label'=>'分配来源类型','group'=>'分仓历史方案','relation'=>'fulfillmentAllocation','attribute'=>'plan_snapshot','permission'=>'logistics.view','resolver'=>'structured','path'=>'segments[].source_type'],
            ['id'=>'of__structured__plan_snapshot_segments_list_source_code','label'=>'分配来源仓代码','group'=>'分仓历史方案','relation'=>'fulfillmentAllocation','attribute'=>'plan_snapshot','permission'=>'logistics.view','resolver'=>'structured','path'=>'segments[].source_code'],
            ['id'=>'of__structured__plan_snapshot_segments_list_procurement_required','label'=>'是否需外采','group'=>'分仓历史方案','relation'=>'fulfillmentAllocation','attribute'=>'plan_snapshot','permission'=>'logistics.view','resolver'=>'structured','path'=>'segments[].procurement_required'],
            ['id'=>'of__structured__plan_snapshot_segments_list_warehouse_id','label'=>'分配仓ID','group'=>'分仓历史方案','relation'=>'fulfillmentAllocation','attribute'=>'plan_snapshot','permission'=>'logistics.view','resolver'=>'structured','path'=>'segments[].warehouse_id'],
            ['id'=>'of__structured__plan_snapshot_segments_list_warehouse_name','label'=>'分配仓名称','group'=>'分仓历史方案','relation'=>'fulfillmentAllocation','attribute'=>'plan_snapshot','permission'=>'logistics.view','resolver'=>'structured','path'=>'segments[].warehouse_name'],
            ['id'=>'of__structured__plan_snapshot_segments_list_carrier','label'=>'分配物流商','group'=>'分仓历史方案','relation'=>'fulfillmentAllocation','attribute'=>'plan_snapshot','permission'=>'logistics.view','resolver'=>'structured','path'=>'segments[].carrier'],
            ['id'=>'of__structured__plan_snapshot_segments_list_service','label'=>'分配运输服务','group'=>'分仓历史方案','relation'=>'fulfillmentAllocation','attribute'=>'plan_snapshot','permission'=>'logistics.view','resolver'=>'structured','path'=>'segments[].service'],
            ['id'=>'of__structured__plan_snapshot_segments_list_carrier_selection_source','label'=>'物流商选择来源','group'=>'分仓历史方案','relation'=>'fulfillmentAllocation','attribute'=>'plan_snapshot','permission'=>'logistics.view','resolver'=>'structured','path'=>'segments[].carrier_selection_source'],
            ['id'=>'of__structured__plan_snapshot_segments_list_items_list_order_item_id','label'=>'分配商品行ID','group'=>'分仓历史方案','relation'=>'fulfillmentAllocation','attribute'=>'plan_snapshot','permission'=>'logistics.view','resolver'=>'structured','path'=>'segments[].items[].order_item_id'],
            ['id'=>'of__structured__plan_snapshot_segments_list_items_list_product_id','label'=>'分配产品ID','group'=>'分仓历史方案','relation'=>'fulfillmentAllocation','attribute'=>'plan_snapshot','permission'=>'logistics.view','resolver'=>'structured','path'=>'segments[].items[].product_id'],
            ['id'=>'of__structured__plan_snapshot_segments_list_items_list_sku','label'=>'分配SKU','group'=>'分仓历史方案','relation'=>'fulfillmentAllocation','attribute'=>'plan_snapshot','permission'=>'logistics.view','resolver'=>'structured','path'=>'segments[].items[].sku'],
            ['id'=>'of__structured__plan_snapshot_segments_list_items_list_source_sku','label'=>'来源SKU','group'=>'分仓历史方案','relation'=>'fulfillmentAllocation','attribute'=>'plan_snapshot','permission'=>'logistics.view','resolver'=>'structured','path'=>'segments[].items[].source_sku'],
            ['id'=>'of__structured__plan_snapshot_segments_list_items_list_source_product_id','label'=>'来源产品ID','group'=>'分仓历史方案','relation'=>'fulfillmentAllocation','attribute'=>'plan_snapshot','permission'=>'logistics.view','resolver'=>'structured','path'=>'segments[].items[].source_product_id'],
            ['id'=>'of__structured__plan_snapshot_segments_list_items_list_source_product_summary','label'=>'来源商品名称','group'=>'分仓历史方案','relation'=>'fulfillmentAllocation','attribute'=>'plan_snapshot','permission'=>'logistics.view','resolver'=>'structured','path'=>'segments[].items[].source_product_summary'],
            ['id'=>'of__structured__plan_snapshot_segments_list_items_list_product_summary','label'=>'商品摘要','group'=>'分仓历史方案','relation'=>'fulfillmentAllocation','attribute'=>'plan_snapshot','permission'=>'logistics.view','resolver'=>'structured','path'=>'segments[].items[].product_summary'],
            ['id'=>'of__structured__plan_snapshot_segments_list_items_list_quantity','label'=>'分配数量','group'=>'分仓历史方案','relation'=>'fulfillmentAllocation','attribute'=>'plan_snapshot','permission'=>'logistics.view','resolver'=>'structured','path'=>'segments[].items[].quantity'],
            ['id'=>'of__structured__plan_snapshot_segments_list_items_list_gift_mapping_id','label'=>'赠品映射ID','group'=>'分仓历史方案','relation'=>'fulfillmentAllocation','attribute'=>'plan_snapshot','permission'=>'logistics.view','resolver'=>'structured','path'=>'segments[].items[].gift_mapping_id'],
            ['id'=>'of__structured__plan_snapshot_segments_list_items_list_resolved_product_id','label'=>'解析后产品ID','group'=>'分仓历史方案','relation'=>'fulfillmentAllocation','attribute'=>'plan_snapshot','permission'=>'logistics.view','resolver'=>'structured','path'=>'segments[].items[].resolved_product_id'],
            ['id'=>'of__structured__plan_snapshot_segments_list_items_list_resolved_fulfillment_sku','label'=>'解析后履约SKU','group'=>'分仓历史方案','relation'=>'fulfillmentAllocation','attribute'=>'plan_snapshot','permission'=>'logistics.view','resolver'=>'structured','path'=>'segments[].items[].resolved_fulfillment_sku'],
            ['id'=>'of__structured__plan_snapshot_segments_list_items_list_resolved_product_summary','label'=>'解析后商品名称','group'=>'分仓历史方案','relation'=>'fulfillmentAllocation','attribute'=>'plan_snapshot','permission'=>'logistics.view','resolver'=>'structured','path'=>'segments[].items[].resolved_product_summary'],
            ['id'=>'of__structured__plan_snapshot_cost_status','label'=>'方案费用状态','group'=>'分仓历史方案','relation'=>'fulfillmentAllocation','attribute'=>'plan_snapshot','permission'=>'analysis.view','resolver'=>'structured','path'=>'cost.status'],
            ['id'=>'of__structured__plan_snapshot_cost_amount','label'=>'方案费用','group'=>'分仓历史方案','relation'=>'fulfillmentAllocation','attribute'=>'plan_snapshot','permission'=>'analysis.view','resolver'=>'structured','path'=>'cost.amount'],
            ['id'=>'of__structured__plan_snapshot_cost_currency','label'=>'方案币种','group'=>'分仓历史方案','relation'=>'fulfillmentAllocation','attribute'=>'plan_snapshot','permission'=>'analysis.view','resolver'=>'structured','path'=>'cost.currency'],
            ['id'=>'of__structured__plan_snapshot_cost_source','label'=>'费用证据来源','group'=>'分仓历史方案','relation'=>'fulfillmentAllocation','attribute'=>'plan_snapshot','permission'=>'analysis.view','resolver'=>'structured','path'=>'cost.source'],
            ['id'=>'of__structured__plan_snapshot_cost_reason_code','label'=>'费用原因代码','group'=>'分仓历史方案','relation'=>'fulfillmentAllocation','attribute'=>'plan_snapshot','permission'=>'analysis.view','resolver'=>'structured','path'=>'cost.reason_code'],
            ['id'=>'of__structured__plan_snapshot_cost_reason','label'=>'费用原因','group'=>'分仓历史方案','relation'=>'fulfillmentAllocation','attribute'=>'plan_snapshot','permission'=>'analysis.view','resolver'=>'structured','path'=>'cost.reason'],
            ['id'=>'of__structured__plan_snapshot_label','label'=>'人工方案名称','group'=>'分仓历史方案','relation'=>'fulfillmentAllocation','attribute'=>'plan_snapshot','permission'=>'logistics.view','resolver'=>'structured','path'=>'label'],
            ['id'=>'of__structured__plan_snapshot_stock_exception_acknowledgement_acknowledged','label'=>'是否确认','group'=>'分仓历史方案','relation'=>'fulfillmentAllocation','attribute'=>'plan_snapshot','permission'=>'logistics.view','resolver'=>'structured','path'=>'stock_exception_acknowledgement.acknowledged'],
            ['id'=>'of__structured__plan_snapshot_stock_exception_acknowledgement_actor_id','label'=>'确认人ID','group'=>'分仓历史方案','relation'=>'fulfillmentAllocation','attribute'=>'plan_snapshot','permission'=>'logistics.view','resolver'=>'structured','path'=>'stock_exception_acknowledgement.actor_id'],
            ['id'=>'of__structured__plan_snapshot_stock_exception_acknowledgement_acknowledged_at','label'=>'确认时间','group'=>'分仓历史方案','relation'=>'fulfillmentAllocation','attribute'=>'plan_snapshot','permission'=>'logistics.view','resolver'=>'structured','path'=>'stock_exception_acknowledgement.acknowledged_at'],
            ['id'=>'of__structured__plan_snapshot_gift_stock_exception_acknowledgement_acknowledged','label'=>'是否确认','group'=>'分仓历史方案','relation'=>'fulfillmentAllocation','attribute'=>'plan_snapshot','permission'=>'logistics.view','resolver'=>'structured','path'=>'gift_stock_exception_acknowledgement.acknowledged'],
            ['id'=>'of__structured__plan_snapshot_gift_stock_exception_acknowledgement_actor_id','label'=>'确认人ID','group'=>'分仓历史方案','relation'=>'fulfillmentAllocation','attribute'=>'plan_snapshot','permission'=>'logistics.view','resolver'=>'structured','path'=>'gift_stock_exception_acknowledgement.actor_id'],
            ['id'=>'of__structured__plan_snapshot_gift_stock_exception_acknowledgement_acknowledged_at','label'=>'确认时间','group'=>'分仓历史方案','relation'=>'fulfillmentAllocation','attribute'=>'plan_snapshot','permission'=>'logistics.view','resolver'=>'structured','path'=>'gift_stock_exception_acknowledgement.acknowledged_at'],
            ['id'=>'of__structured__financial_missing_facts','label'=>'缺失财务事实代码','group'=>'财务信息','relation'=>'financials','attribute'=>'missing_facts','permission'=>'analysis.view','resolver'=>'structured','path'=>'[]'],
            ['id'=>'of__derived__finance_completeness','label'=>'财务完整性','group'=>'财务计算','relation'=>'financials','attribute'=>'completeness','permission'=>'analysis.view','resolver'=>'finance_summary'],
            ['id'=>'of__derived__finance_finance_status','label'=>'财务确认状态','group'=>'财务计算','relation'=>'financials','attribute'=>'finance_status','permission'=>'analysis.view','resolver'=>'finance_summary'],
            ['id'=>'of__derived__finance_revenue_status','label'=>'收入确认状态','group'=>'财务计算','relation'=>'financials','attribute'=>'revenue_status','permission'=>'analysis.view','resolver'=>'finance_summary'],
            ['id'=>'of__derived__finance_cost_status','label'=>'成本确认状态','group'=>'财务计算','relation'=>'financials','attribute'=>'cost_status','permission'=>'analysis.view','resolver'=>'finance_summary'],
            ['id'=>'of__derived__finance_profit_status','label'=>'利润确认状态','group'=>'财务计算','relation'=>'financials','attribute'=>'profit_status','permission'=>'analysis.view','resolver'=>'finance_summary'],
            ['id'=>'of__derived__finance_missing_facts_list','label'=>'计算缺失财务事实','group'=>'财务计算','relation'=>'financials','attribute'=>'missing_facts[]','permission'=>'analysis.view','resolver'=>'finance_summary'],
            ['id'=>'of__derived__finance_aggregation_missing_facts_list','label'=>'汇总缺失事实','group'=>'财务计算','relation'=>'financials','attribute'=>'aggregation_missing_facts[]','permission'=>'analysis.view','resolver'=>'finance_summary'],
            ['id'=>'of__derived__finance_fx_status','label'=>'汇率确认状态','group'=>'财务计算','relation'=>'financials','attribute'=>'fx_status','permission'=>'analysis.view','resolver'=>'finance_summary'],
            ['id'=>'of__derived__finance_base_currency_aggregate_eligible','label'=>'基准币汇总资格','group'=>'财务计算','relation'=>'financials','attribute'=>'base_currency_aggregate_eligible','permission'=>'analysis.view','resolver'=>'finance_summary'],
            ['id'=>'of__derived__finance_commercial_revenue_before_refund','label'=>'退款前商业收入','group'=>'财务计算','relation'=>'financials','attribute'=>'commercial_revenue_before_refund','permission'=>'analysis.view','resolver'=>'finance_summary'],
            ['id'=>'of__derived__finance_net_revenue','label'=>'净收入','group'=>'财务计算','relation'=>'financials','attribute'=>'net_revenue','permission'=>'analysis.view','resolver'=>'finance_summary'],
            ['id'=>'of__derived__finance_known_cost','label'=>'已知成本','group'=>'财务计算','relation'=>'financials','attribute'=>'known_cost','permission'=>'analysis.view','resolver'=>'finance_summary'],
            ['id'=>'of__derived__finance_current_stage_profit','label'=>'当前阶段利润','group'=>'财务计算','relation'=>'financials','attribute'=>'current_stage_profit','permission'=>'analysis.view','resolver'=>'finance_summary'],
            ['id'=>'of__derived__finance_current_stage_margin','label'=>'当前阶段利润率（比例）','group'=>'财务计算','relation'=>'financials','attribute'=>'current_stage_margin','permission'=>'analysis.view','resolver'=>'finance_summary'],
            ['id'=>'of__derived__finance_posted_cost_count','label'=>'登记成本项数','group'=>'财务计算','relation'=>'financials','attribute'=>'posted_cost_count','permission'=>'analysis.view','resolver'=>'finance_summary'],
            ['id'=>'of__derived__finance_confirmed_cost_count','label'=>'已确认成本项数','group'=>'财务计算','relation'=>'financials','attribute'=>'confirmed_cost_count','permission'=>'analysis.view','resolver'=>'finance_summary'],
            ['id'=>'of__derived__finance_estimated_cost_count','label'=>'估算成本项数','group'=>'财务计算','relation'=>'financials','attribute'=>'estimated_cost_count','permission'=>'analysis.view','resolver'=>'finance_summary'],
            ['id'=>'of__derived__finance_required_cost_count','label'=>'所需成本项数','group'=>'财务计算','relation'=>'financials','attribute'=>'required_cost_count','permission'=>'analysis.view','resolver'=>'finance_summary'],
            ['id'=>'of__derived__finance_p82_estimated_profit_base_ready','label'=>'估算利润基础齐全','group'=>'财务计算','relation'=>'financials','attribute'=>'p82_estimated_profit_base_ready','permission'=>'analysis.view','resolver'=>'finance_summary'],
            ['id'=>'of__derived__finance_p82_required_cost_count','label'=>'估算必需成本数','group'=>'财务计算','relation'=>'financials','attribute'=>'p82_required_cost_count','permission'=>'analysis.view','resolver'=>'finance_summary'],
            ['id'=>'of__derived__finance_p82_required_cost_covered_count','label'=>'估算必需成本覆盖数','group'=>'财务计算','relation'=>'financials','attribute'=>'p82_required_cost_covered_count','permission'=>'analysis.view','resolver'=>'finance_summary'],
            ['id'=>'of__derived__finance_p82_missing_required_costs_list','label'=>'估算缺失成本类型','group'=>'财务计算','relation'=>'financials','attribute'=>'p82_missing_required_costs[]','permission'=>'analysis.view','resolver'=>'finance_summary'],
            ['id'=>'of__derived__finance_total_cost','label'=>'总成本','group'=>'财务计算','relation'=>'financials','attribute'=>'total_cost','permission'=>'analysis.view','resolver'=>'finance_summary'],
            ['id'=>'of__derived__finance_contribution_profit','label'=>'贡献利润','group'=>'财务计算','relation'=>'financials','attribute'=>'contribution_profit','permission'=>'analysis.view','resolver'=>'finance_summary'],
            ['id'=>'of__derived__finance_margin','label'=>'贡献利润率（比例）','group'=>'财务计算','relation'=>'financials','attribute'=>'margin','permission'=>'analysis.view','resolver'=>'finance_summary'],
            ['id'=>'of__derived__finance_cost_breakdown_product_cost','label'=>'产品成本分类合计','group'=>'财务计算','relation'=>'financials','attribute'=>'cost_breakdown.product_cost','permission'=>'analysis.view','resolver'=>'finance_summary'],
            ['id'=>'of__derived__finance_cost_breakdown_logistics_cost','label'=>'物流成本分类合计','group'=>'财务计算','relation'=>'financials','attribute'=>'cost_breakdown.logistics_cost','permission'=>'analysis.view','resolver'=>'finance_summary'],
            ['id'=>'of__derived__finance_cost_breakdown_other_cost','label'=>'其他成本分类合计','group'=>'财务计算','relation'=>'financials','attribute'=>'cost_breakdown.other_cost','permission'=>'analysis.view','resolver'=>'finance_summary'],
            ['id'=>'of__logistics_historical_evidences__id','label'=>'历史物流证据 · 记录ID','group'=>'历史物流证据','relation'=>'','attribute'=>'id','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_evidences','scope'=>'historical_evidence'],
            ['id'=>'of__logistics_historical_evidences__batch_id','label'=>'历史物流证据 · 批次ID','group'=>'历史物流证据','relation'=>'','attribute'=>'batch_id','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_evidences','scope'=>'historical_evidence'],
            ['id'=>'of__logistics_historical_evidences__historical_row_id','label'=>'历史物流证据 · 历史导入行ID','group'=>'历史物流证据','relation'=>'','attribute'=>'historical_row_id','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_evidences','scope'=>'historical_evidence'],
            ['id'=>'of__logistics_historical_evidences__source_row_number','label'=>'历史物流证据 · 来源行号','group'=>'历史物流证据','relation'=>'','attribute'=>'source_row_number','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_evidences','scope'=>'historical_evidence'],
            ['id'=>'of__logistics_historical_evidences__kol_id','label'=>'历史物流证据 · 网红ID','group'=>'历史物流证据','relation'=>'','attribute'=>'kol_id','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_evidences','scope'=>'historical_evidence'],
            ['id'=>'of__logistics_historical_evidences__normalized_tracking_candidate','label'=>'历史物流证据 · 标准化候选物流单号','group'=>'历史物流证据','relation'=>'','attribute'=>'normalized_tracking_candidate','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_evidences','scope'=>'historical_evidence'],
            ['id'=>'of__logistics_historical_evidences__created_at','label'=>'历史物流证据 · 创建时间','group'=>'历史物流证据','relation'=>'','attribute'=>'created_at','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_evidences','scope'=>'historical_evidence'],
            ['id'=>'of__logistics_historical_evidences__updated_at','label'=>'历史物流证据 · 更新时间','group'=>'历史物流证据','relation'=>'','attribute'=>'updated_at','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_evidences','scope'=>'historical_evidence'],
            ['id'=>'of__logistics_historical_import_rows__id','label'=>'历史物流导入 · 记录ID','group'=>'历史原始物流行','relation'=>'','attribute'=>'id','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_import_rows','scope'=>'historical_row'],
            ['id'=>'of__logistics_historical_import_rows__batch_id','label'=>'历史物流导入 · 批次ID','group'=>'历史原始物流行','relation'=>'','attribute'=>'batch_id','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_import_rows','scope'=>'historical_row'],
            ['id'=>'of__logistics_historical_import_rows__source_row_number','label'=>'历史物流导入 · 来源行号','group'=>'历史原始物流行','relation'=>'','attribute'=>'source_row_number','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_import_rows','scope'=>'historical_row'],
            ['id'=>'of__logistics_historical_import_rows__source_order_no','label'=>'历史物流导入 · 来源订单号','group'=>'历史原始物流行','relation'=>'','attribute'=>'source_order_no','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_import_rows','scope'=>'historical_row'],
            ['id'=>'of__logistics_historical_import_rows__kol_id','label'=>'历史物流导入 · 网红ID','group'=>'历史原始物流行','relation'=>'','attribute'=>'kol_id','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_import_rows','scope'=>'historical_row'],
            ['id'=>'of__logistics_historical_import_rows__source_status_raw','label'=>'历史物流导入 · 原始状态','group'=>'历史原始物流行','relation'=>'','attribute'=>'source_status_raw','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_import_rows','scope'=>'historical_row'],
            ['id'=>'of__logistics_historical_import_rows__source_carrier_raw','label'=>'历史物流导入 · 原始物流商','group'=>'历史原始物流行','relation'=>'','attribute'=>'source_carrier_raw','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_import_rows','scope'=>'historical_row'],
            ['id'=>'of__logistics_historical_import_rows__source_warehouse_raw','label'=>'历史物流导入 · 原始仓库','group'=>'历史原始物流行','relation'=>'','attribute'=>'source_warehouse_raw','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_import_rows','scope'=>'historical_row'],
            ['id'=>'of__logistics_historical_import_rows__source_tracking_raw','label'=>'历史物流导入 · 原始物流单号','group'=>'历史原始物流行','relation'=>'','attribute'=>'source_tracking_raw','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_import_rows','scope'=>'historical_row'],
            ['id'=>'of__logistics_historical_import_rows__normalized_tracking_candidate','label'=>'历史物流导入 · 标准化候选物流单号','group'=>'历史原始物流行','relation'=>'','attribute'=>'normalized_tracking_candidate','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_import_rows','scope'=>'historical_row'],
            ['id'=>'of__logistics_historical_import_rows__source_input_time_raw','label'=>'历史物流导入 · 原始录入时间','group'=>'历史原始物流行','relation'=>'','attribute'=>'source_input_time_raw','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_import_rows','scope'=>'historical_row'],
            ['id'=>'of__logistics_historical_import_rows__source_sku_raw','label'=>'历史物流导入 · 原始SKU','group'=>'历史原始物流行','relation'=>'','attribute'=>'source_sku_raw','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_import_rows','scope'=>'historical_row'],
            ['id'=>'of__logistics_historical_import_rows__source_quantity_raw','label'=>'历史物流导入 · 原始数量','group'=>'历史原始物流行','relation'=>'','attribute'=>'source_quantity_raw','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_import_rows','scope'=>'historical_row'],
            ['id'=>'of__logistics_historical_import_rows__classification','label'=>'历史物流导入 · 分类','group'=>'历史原始物流行','relation'=>'','attribute'=>'classification','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_import_rows','scope'=>'historical_row'],
            ['id'=>'of__logistics_historical_import_rows__classification_reason','label'=>'历史物流导入 · 分类原因','group'=>'历史原始物流行','relation'=>'','attribute'=>'classification_reason','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_import_rows','scope'=>'historical_row'],
            ['id'=>'of__logistics_historical_import_rows__created_at','label'=>'历史物流导入 · 创建时间','group'=>'历史原始物流行','relation'=>'','attribute'=>'created_at','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_import_rows','scope'=>'historical_row'],
            ['id'=>'of__logistics_historical_import_rows__updated_at','label'=>'历史物流导入 · 更新时间','group'=>'历史原始物流行','relation'=>'','attribute'=>'updated_at','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'logistics_historical_import_rows','scope'=>'historical_row'],
            ['id'=>'of__kol_affiliate_referrals__description','label'=>'网红佣金关联 · 描述','group'=>'网红佣金','relation'=>'','attribute'=>'description','permission'=>'analysis.view','resolver'=>'evidence','table'=>'kol_affiliate_referrals','scope'=>'order'],
            ['id'=>'of__kol_affiliate_referrals__context','label'=>'网红佣金关联 · 上下文','group'=>'网红佣金','relation'=>'','attribute'=>'context','permission'=>'analysis.view','resolver'=>'evidence','table'=>'kol_affiliate_referrals','scope'=>'order'],
            ['id'=>'of__kol_collaborations__deliverables','label'=>'网红合作 · 交付内容','group'=>'网红合作','relation'=>'','attribute'=>'deliverables','permission'=>'system.permissions.manage','resolver'=>'evidence','table'=>'kol_collaborations','scope'=>'order'],
            ['id'=>'of__structured__logistics_review_histories_snapshot_shipment_status','label'=>'发货状态','group'=>'物流复核历史快照','relation'=>'','attribute'=>'snapshot','permission'=>'logistics.view','resolver'=>'evidence_structured','table'=>'logistics_review_histories','scope'=>'order','path'=>'shipment_status'],
            ['id'=>'of__structured__logistics_review_histories_snapshot_warehouse_id','label'=>'发货仓ID','group'=>'物流复核历史快照','relation'=>'','attribute'=>'snapshot','permission'=>'logistics.view','resolver'=>'evidence_structured','table'=>'logistics_review_histories','scope'=>'order','path'=>'warehouse_id'],
            ['id'=>'of__structured__logistics_review_histories_snapshot_warehouse_selection_source','label'=>'仓库选择来源','group'=>'物流复核历史快照','relation'=>'','attribute'=>'snapshot','permission'=>'logistics.view','resolver'=>'evidence_structured','table'=>'logistics_review_histories','scope'=>'order','path'=>'warehouse_selection_source'],
            ['id'=>'of__structured__logistics_review_histories_snapshot_carrier','label'=>'物流商','group'=>'物流复核历史快照','relation'=>'','attribute'=>'snapshot','permission'=>'logistics.view','resolver'=>'evidence_structured','table'=>'logistics_review_histories','scope'=>'order','path'=>'carrier'],
            ['id'=>'of__structured__logistics_review_histories_snapshot_service','label'=>'运输服务','group'=>'物流复核历史快照','relation'=>'','attribute'=>'snapshot','permission'=>'logistics.view','resolver'=>'evidence_structured','table'=>'logistics_review_histories','scope'=>'order','path'=>'service'],
            ['id'=>'of__structured__logistics_review_histories_snapshot_carrier_selection_source','label'=>'物流商选择来源','group'=>'物流复核历史快照','relation'=>'','attribute'=>'snapshot','permission'=>'logistics.view','resolver'=>'evidence_structured','table'=>'logistics_review_histories','scope'=>'order','path'=>'carrier_selection_source'],
            ['id'=>'of__structured__logistics_review_histories_snapshot_tracking_number','label'=>'物流单号','group'=>'物流复核历史快照','relation'=>'','attribute'=>'snapshot','permission'=>'logistics.view','resolver'=>'evidence_structured','table'=>'logistics_review_histories','scope'=>'order','path'=>'tracking_number'],
            ['id'=>'of__structured__logistics_review_histories_snapshot_shipped_at','label'=>'发货时间','group'=>'物流复核历史快照','relation'=>'','attribute'=>'snapshot','permission'=>'logistics.view','resolver'=>'evidence_structured','table'=>'logistics_review_histories','scope'=>'order','path'=>'shipped_at'],
            ['id'=>'of__structured__logistics_review_histories_snapshot_logistics_note','label'=>'物流备注','group'=>'物流复核历史快照','relation'=>'','attribute'=>'snapshot','permission'=>'logistics.view','resolver'=>'evidence_structured','table'=>'logistics_review_histories','scope'=>'order','path'=>'logistics_note'],
            ['id'=>'of__structured__logistics_review_histories_snapshot_handled_by','label'=>'物流操作人ID','group'=>'物流复核历史快照','relation'=>'','attribute'=>'snapshot','permission'=>'logistics.view','resolver'=>'evidence_structured','table'=>'logistics_review_histories','scope'=>'order','path'=>'handled_by'],
            ['id'=>'of__structured__audit_records_before_order_status','label'=>'变更前订单状态','group'=>'操作变更前','relation'=>'','attribute'=>'before','permission'=>'system.permissions.manage','resolver'=>'evidence_structured','table'=>'audit_records','scope'=>'audit_typed','path'=>'order_status'],
            ['id'=>'of__structured__audit_records_before_workflow_status','label'=>'变更前工作状态','group'=>'操作变更前','relation'=>'','attribute'=>'before','permission'=>'system.permissions.manage','resolver'=>'evidence_structured','table'=>'audit_records','scope'=>'audit_typed','path'=>'workflow_status'],
            ['id'=>'of__structured__audit_records_before_routing_warehouse_code','label'=>'变更前分仓代码','group'=>'操作变更前','relation'=>'','attribute'=>'before','permission'=>'system.permissions.manage','resolver'=>'evidence_structured','table'=>'audit_records','scope'=>'audit_typed','path'=>'routing_warehouse_code'],
            ['id'=>'of__structured__audit_records_before_shipment_status','label'=>'变更前发货状态','group'=>'操作变更前','relation'=>'','attribute'=>'before','permission'=>'system.permissions.manage','resolver'=>'evidence_structured','table'=>'audit_records','scope'=>'audit_typed','path'=>'shipment_status'],
            ['id'=>'of__structured__audit_records_before_tracking_number','label'=>'变更前物流单号','group'=>'操作变更前','relation'=>'','attribute'=>'before','permission'=>'system.permissions.manage','resolver'=>'evidence_structured','table'=>'audit_records','scope'=>'audit_typed','path'=>'tracking_number'],
            ['id'=>'of__structured__audit_records_before_carrier','label'=>'变更前物流商','group'=>'操作变更前','relation'=>'','attribute'=>'before','permission'=>'system.permissions.manage','resolver'=>'evidence_structured','table'=>'audit_records','scope'=>'audit_typed','path'=>'carrier'],
            ['id'=>'of__structured__audit_records_before_service','label'=>'变更前物流服务','group'=>'操作变更前','relation'=>'','attribute'=>'before','permission'=>'system.permissions.manage','resolver'=>'evidence_structured','table'=>'audit_records','scope'=>'audit_typed','path'=>'service'],
            ['id'=>'of__structured__audit_records_before_warehouse_id','label'=>'变更前发货仓ID','group'=>'操作变更前','relation'=>'','attribute'=>'before','permission'=>'system.permissions.manage','resolver'=>'evidence_structured','table'=>'audit_records','scope'=>'audit_typed','path'=>'warehouse_id'],
            ['id'=>'of__structured__audit_records_after_order_status','label'=>'变更后订单状态','group'=>'操作变更后','relation'=>'','attribute'=>'after','permission'=>'system.permissions.manage','resolver'=>'evidence_structured','table'=>'audit_records','scope'=>'audit_typed','path'=>'order_status'],
            ['id'=>'of__structured__audit_records_after_workflow_status','label'=>'变更后工作状态','group'=>'操作变更后','relation'=>'','attribute'=>'after','permission'=>'system.permissions.manage','resolver'=>'evidence_structured','table'=>'audit_records','scope'=>'audit_typed','path'=>'workflow_status'],
            ['id'=>'of__structured__audit_records_after_routing_warehouse_code','label'=>'变更后分仓代码','group'=>'操作变更后','relation'=>'','attribute'=>'after','permission'=>'system.permissions.manage','resolver'=>'evidence_structured','table'=>'audit_records','scope'=>'audit_typed','path'=>'routing_warehouse_code'],
            ['id'=>'of__structured__audit_records_after_shipment_status','label'=>'变更后发货状态','group'=>'操作变更后','relation'=>'','attribute'=>'after','permission'=>'system.permissions.manage','resolver'=>'evidence_structured','table'=>'audit_records','scope'=>'audit_typed','path'=>'shipment_status'],
            ['id'=>'of__structured__audit_records_after_tracking_number','label'=>'变更后物流单号','group'=>'操作变更后','relation'=>'','attribute'=>'after','permission'=>'system.permissions.manage','resolver'=>'evidence_structured','table'=>'audit_records','scope'=>'audit_typed','path'=>'tracking_number'],
            ['id'=>'of__structured__audit_records_after_carrier','label'=>'变更后物流商','group'=>'操作变更后','relation'=>'','attribute'=>'after','permission'=>'system.permissions.manage','resolver'=>'evidence_structured','table'=>'audit_records','scope'=>'audit_typed','path'=>'carrier'],
            ['id'=>'of__structured__audit_records_after_service','label'=>'变更后物流服务','group'=>'操作变更后','relation'=>'','attribute'=>'after','permission'=>'system.permissions.manage','resolver'=>'evidence_structured','table'=>'audit_records','scope'=>'audit_typed','path'=>'service'],
            ['id'=>'of__structured__audit_records_after_warehouse_id','label'=>'变更后发货仓ID','group'=>'操作变更后','relation'=>'','attribute'=>'after','permission'=>'system.permissions.manage','resolver'=>'evidence_structured','table'=>'audit_records','scope'=>'audit_typed','path'=>'warehouse_id'],
            ['id'=>'of__structured__carrier_billing_import_rows_normalized_data_delivery_status','label'=>'账单交付状态','group'=>'尾程账单标准化','relation'=>'','attribute'=>'normalized_data','permission'=>'analysis.view','resolver'=>'evidence_structured','table'=>'carrier_billing_import_rows','scope'=>'shipment','path'=>'delivery_status'],
            ['id'=>'of__structured__carrier_billing_import_rows_normalized_data_carrier','label'=>'账单原物流商','group'=>'尾程账单标准化','relation'=>'','attribute'=>'normalized_data','permission'=>'analysis.view','resolver'=>'evidence_structured','table'=>'carrier_billing_import_rows','scope'=>'shipment','path'=>'carrier'],
            ['id'=>'of__structured__carrier_billing_import_rows_normalized_data_charge_description','label'=>'账单收费说明','group'=>'尾程账单标准化','relation'=>'','attribute'=>'normalized_data','permission'=>'analysis.view','resolver'=>'evidence_structured','table'=>'carrier_billing_import_rows','scope'=>'shipment','path'=>'charge_description'],
            ['id'=>'of__structured__warehouse_storage_cost_import_rows_normalized_data_warehouse_slug','label'=>'账单仓库','group'=>'仓储费标准化','relation'=>'','attribute'=>'normalized_data','permission'=>'analysis.view','resolver'=>'evidence_structured','table'=>'warehouse_storage_cost_import_rows','scope'=>'order_or_shipment','path'=>'warehouse_slug'],
            ['id'=>'of__structured__warehouse_storage_cost_import_rows_normalized_data_billing_period_start','label'=>'账期开始','group'=>'仓储费标准化','relation'=>'','attribute'=>'normalized_data','permission'=>'analysis.view','resolver'=>'evidence_structured','table'=>'warehouse_storage_cost_import_rows','scope'=>'order_or_shipment','path'=>'billing_period_start'],
            ['id'=>'of__structured__warehouse_storage_cost_import_rows_normalized_data_billing_period_end','label'=>'账期结束','group'=>'仓储费标准化','relation'=>'','attribute'=>'normalized_data','permission'=>'analysis.view','resolver'=>'evidence_structured','table'=>'warehouse_storage_cost_import_rows','scope'=>'order_or_shipment','path'=>'billing_period_end'],
            ['id'=>'of__structured__warehouse_storage_cost_import_rows_normalized_data_storage_pool_amount','label'=>'仓储总费用池','group'=>'仓储费标准化','relation'=>'','attribute'=>'normalized_data','permission'=>'analysis.view','resolver'=>'evidence_structured','table'=>'warehouse_storage_cost_import_rows','scope'=>'order_or_shipment','path'=>'storage_pool_amount'],
            ['id'=>'of__structured__warehouse_storage_cost_import_rows_normalized_data_currency','label'=>'仓储账单币种','group'=>'仓储费标准化','relation'=>'','attribute'=>'normalized_data','permission'=>'analysis.view','resolver'=>'evidence_structured','table'=>'warehouse_storage_cost_import_rows','scope'=>'order_or_shipment','path'=>'currency'],
            ['id'=>'of__structured__logistics_historical_evidences_evidence_snapshot_source_order_no','label'=>'快照来源单号','group'=>'历史物流证据快照','relation'=>'','attribute'=>'evidence_snapshot','permission'=>'system.permissions.manage','resolver'=>'evidence_structured','table'=>'logistics_historical_evidences','scope'=>'historical_evidence','path'=>'source_order_no'],
            ['id'=>'of__structured__logistics_historical_evidences_evidence_snapshot_source_status_raw','label'=>'快照原始状态','group'=>'历史物流证据快照','relation'=>'','attribute'=>'evidence_snapshot','permission'=>'system.permissions.manage','resolver'=>'evidence_structured','table'=>'logistics_historical_evidences','scope'=>'historical_evidence','path'=>'source_status_raw'],
            ['id'=>'of__structured__logistics_historical_evidences_evidence_snapshot_source_carrier_raw','label'=>'快照原始物流商','group'=>'历史物流证据快照','relation'=>'','attribute'=>'evidence_snapshot','permission'=>'system.permissions.manage','resolver'=>'evidence_structured','table'=>'logistics_historical_evidences','scope'=>'historical_evidence','path'=>'source_carrier_raw'],
            ['id'=>'of__structured__logistics_historical_evidences_evidence_snapshot_source_warehouse_raw','label'=>'快照原始仓库','group'=>'历史物流证据快照','relation'=>'','attribute'=>'evidence_snapshot','permission'=>'system.permissions.manage','resolver'=>'evidence_structured','table'=>'logistics_historical_evidences','scope'=>'historical_evidence','path'=>'source_warehouse_raw'],
            ['id'=>'of__structured__logistics_historical_evidences_evidence_snapshot_source_tracking_raw','label'=>'快照原始单号','group'=>'历史物流证据快照','relation'=>'','attribute'=>'evidence_snapshot','permission'=>'system.permissions.manage','resolver'=>'evidence_structured','table'=>'logistics_historical_evidences','scope'=>'historical_evidence','path'=>'source_tracking_raw'],
            ['id'=>'of__structured__logistics_historical_evidences_evidence_snapshot_source_input_time_raw','label'=>'快照原始时间','group'=>'历史物流证据快照','relation'=>'','attribute'=>'evidence_snapshot','permission'=>'system.permissions.manage','resolver'=>'evidence_structured','table'=>'logistics_historical_evidences','scope'=>'historical_evidence','path'=>'source_input_time_raw'],
            ['id'=>'of__structured__logistics_historical_evidences_evidence_snapshot_source_sku_raw','label'=>'快照原始SKU','group'=>'历史物流证据快照','relation'=>'','attribute'=>'evidence_snapshot','permission'=>'system.permissions.manage','resolver'=>'evidence_structured','table'=>'logistics_historical_evidences','scope'=>'historical_evidence','path'=>'source_sku_raw'],
            ['id'=>'of__structured__logistics_historical_evidences_evidence_snapshot_source_quantity_raw','label'=>'快照原始数量','group'=>'历史物流证据快照','relation'=>'','attribute'=>'evidence_snapshot','permission'=>'system.permissions.manage','resolver'=>'evidence_structured','table'=>'logistics_historical_evidences','scope'=>'historical_evidence','path'=>'source_quantity_raw'],
            ['id'=>'of__structured__logistics_historical_evidences_evidence_snapshot_normalized_tracking_candidate','label'=>'快照标准化单号','group'=>'历史物流证据快照','relation'=>'','attribute'=>'evidence_snapshot','permission'=>'system.permissions.manage','resolver'=>'evidence_structured','table'=>'logistics_historical_evidences','scope'=>'historical_evidence','path'=>'normalized_tracking_candidate'],
            ['id'=>'of__structured__shipment_attempts_evidence_snapshot_billing_id','label'=>'尾程物流账单 · 记录ID','group'=>'历史发货包装及账单快照','relation'=>'','attribute'=>'evidence_snapshot','permission'=>'analysis.view','resolver'=>'evidence_structured','table'=>'shipment_attempts','scope'=>'order','path'=>'billing.id'],
            ['id'=>'of__structured__shipment_attempts_evidence_snapshot_billing_shipment_id','label'=>'尾程物流账单 · 关联发货ID','group'=>'历史发货包装及账单快照','relation'=>'','attribute'=>'evidence_snapshot','permission'=>'analysis.view','resolver'=>'evidence_structured','table'=>'shipment_attempts','scope'=>'order','path'=>'billing.shipment_id'],
            ['id'=>'of__structured__shipment_attempts_evidence_snapshot_billing_chargeable_weight_kg','label'=>'尾程物流账单 · 计费重量kg','group'=>'历史发货包装及账单快照','relation'=>'','attribute'=>'evidence_snapshot','permission'=>'analysis.view','resolver'=>'evidence_structured','table'=>'shipment_attempts','scope'=>'order','path'=>'billing.chargeable_weight_kg'],
            ['id'=>'of__structured__shipment_attempts_evidence_snapshot_billing_actual_cost','label'=>'尾程物流账单 · 实际费用','group'=>'历史发货包装及账单快照','relation'=>'','attribute'=>'evidence_snapshot','permission'=>'analysis.view','resolver'=>'evidence_structured','table'=>'shipment_attempts','scope'=>'order','path'=>'billing.actual_cost'],
            ['id'=>'of__structured__shipment_attempts_evidence_snapshot_billing_currency','label'=>'尾程物流账单 · 币种','group'=>'历史发货包装及账单快照','relation'=>'','attribute'=>'evidence_snapshot','permission'=>'analysis.view','resolver'=>'evidence_structured','table'=>'shipment_attempts','scope'=>'order','path'=>'billing.currency'],
            ['id'=>'of__structured__shipment_attempts_evidence_snapshot_billing_billing_document_number','label'=>'尾程物流账单 · 账单编号','group'=>'历史发货包装及账单快照','relation'=>'','attribute'=>'evidence_snapshot','permission'=>'analysis.view','resolver'=>'evidence_structured','table'=>'shipment_attempts','scope'=>'order','path'=>'billing.billing_document_number'],
            ['id'=>'of__structured__shipment_attempts_evidence_snapshot_billing_provider_reference','label'=>'尾程物流账单 · 服务商参考号','group'=>'历史发货包装及账单快照','relation'=>'','attribute'=>'evidence_snapshot','permission'=>'analysis.view','resolver'=>'evidence_structured','table'=>'shipment_attempts','scope'=>'order','path'=>'billing.provider_reference'],
            ['id'=>'of__structured__shipment_attempts_evidence_snapshot_billing_delivery_status','label'=>'尾程物流账单 · 妥投状态','group'=>'历史发货包装及账单快照','relation'=>'','attribute'=>'evidence_snapshot','permission'=>'analysis.view','resolver'=>'evidence_structured','table'=>'shipment_attempts','scope'=>'order','path'=>'billing.delivery_status'],
            ['id'=>'of__structured__shipment_attempts_evidence_snapshot_billing_data_source','label'=>'尾程物流账单 · 数据来源','group'=>'历史发货包装及账单快照','relation'=>'','attribute'=>'evidence_snapshot','permission'=>'analysis.view','resolver'=>'evidence_structured','table'=>'shipment_attempts','scope'=>'order','path'=>'billing.data_source'],
            ['id'=>'of__structured__shipment_attempts_evidence_snapshot_billing_billed_at','label'=>'尾程物流账单 · 账单时间','group'=>'历史发货包装及账单快照','relation'=>'','attribute'=>'evidence_snapshot','permission'=>'analysis.view','resolver'=>'evidence_structured','table'=>'shipment_attempts','scope'=>'order','path'=>'billing.billed_at'],
            ['id'=>'of__structured__shipment_attempts_evidence_snapshot_billing_created_at','label'=>'尾程物流账单 · 创建时间','group'=>'历史发货包装及账单快照','relation'=>'','attribute'=>'evidence_snapshot','permission'=>'analysis.view','resolver'=>'evidence_structured','table'=>'shipment_attempts','scope'=>'order','path'=>'billing.created_at'],
            ['id'=>'of__structured__shipment_attempts_evidence_snapshot_billing_updated_at','label'=>'尾程物流账单 · 更新时间','group'=>'历史发货包装及账单快照','relation'=>'','attribute'=>'evidence_snapshot','permission'=>'analysis.view','resolver'=>'evidence_structured','table'=>'shipment_attempts','scope'=>'order','path'=>'billing.updated_at'],
            ['id'=>'of__structured__shipment_attempts_evidence_snapshot_packaging_list_id','label'=>'包装快照ID','group'=>'历史发货包装及账单快照','relation'=>'','attribute'=>'evidence_snapshot','permission'=>'logistics.view','resolver'=>'evidence_structured','table'=>'shipment_attempts','scope'=>'order','path'=>'packaging[].id'],
            ['id'=>'of__structured__shipment_attempts_evidence_snapshot_packaging_list_shipment_id','label'=>'包装所属发货ID','group'=>'历史发货包装及账单快照','relation'=>'','attribute'=>'evidence_snapshot','permission'=>'logistics.view','resolver'=>'evidence_structured','table'=>'shipment_attempts','scope'=>'order','path'=>'packaging[].shipment_id'],
            ['id'=>'of__structured__shipment_attempts_evidence_snapshot_packaging_list_order_item_id','label'=>'包装所属商品行ID','group'=>'历史发货包装及账单快照','relation'=>'','attribute'=>'evidence_snapshot','permission'=>'logistics.view','resolver'=>'evidence_structured','table'=>'shipment_attempts','scope'=>'order','path'=>'packaging[].order_item_id'],
            ['id'=>'of__structured__shipment_attempts_evidence_snapshot_packaging_list_product_id','label'=>'包装产品ID','group'=>'历史发货包装及账单快照','relation'=>'','attribute'=>'evidence_snapshot','permission'=>'logistics.view','resolver'=>'evidence_structured','table'=>'shipment_attempts','scope'=>'order','path'=>'packaging[].product_id'],
            ['id'=>'of__structured__shipment_attempts_evidence_snapshot_packaging_list_product_packaging_profile_id','label'=>'包装标准ID','group'=>'历史发货包装及账单快照','relation'=>'','attribute'=>'evidence_snapshot','permission'=>'logistics.view','resolver'=>'evidence_structured','table'=>'shipment_attempts','scope'=>'order','path'=>'packaging[].product_packaging_profile_id'],
            ['id'=>'of__structured__shipment_attempts_evidence_snapshot_packaging_list_packaging_measurement_record_id','label'=>'包装测量记录ID','group'=>'历史发货包装及账单快照','relation'=>'','attribute'=>'evidence_snapshot','permission'=>'logistics.view','resolver'=>'evidence_structured','table'=>'shipment_attempts','scope'=>'order','path'=>'packaging[].packaging_measurement_record_id'],
            ['id'=>'of__structured__shipment_attempts_evidence_snapshot_packaging_list_packaging_method_key','label'=>'包装方案代码','group'=>'历史发货包装及账单快照','relation'=>'','attribute'=>'evidence_snapshot','permission'=>'logistics.view','resolver'=>'evidence_structured','table'=>'shipment_attempts','scope'=>'order','path'=>'packaging[].packaging_method_key'],
            ['id'=>'of__structured__shipment_attempts_evidence_snapshot_packaging_list_packaging_method_label','label'=>'包装方案名称','group'=>'历史发货包装及账单快照','relation'=>'','attribute'=>'evidence_snapshot','permission'=>'logistics.view','resolver'=>'evidence_structured','table'=>'shipment_attempts','scope'=>'order','path'=>'packaging[].packaging_method_label'],
            ['id'=>'of__structured__shipment_attempts_evidence_snapshot_packaging_list_packaging_length_cm','label'=>'历史物流包装长cm','group'=>'历史发货包装及账单快照','relation'=>'','attribute'=>'evidence_snapshot','permission'=>'logistics.view','resolver'=>'evidence_structured','table'=>'shipment_attempts','scope'=>'order','path'=>'packaging[].packaging_length_cm'],
            ['id'=>'of__structured__shipment_attempts_evidence_snapshot_packaging_list_packaging_width_cm','label'=>'历史物流包装宽cm','group'=>'历史发货包装及账单快照','relation'=>'','attribute'=>'evidence_snapshot','permission'=>'logistics.view','resolver'=>'evidence_structured','table'=>'shipment_attempts','scope'=>'order','path'=>'packaging[].packaging_width_cm'],
            ['id'=>'of__structured__shipment_attempts_evidence_snapshot_packaging_list_packaging_height_cm','label'=>'历史物流包装高cm','group'=>'历史发货包装及账单快照','relation'=>'','attribute'=>'evidence_snapshot','permission'=>'logistics.view','resolver'=>'evidence_structured','table'=>'shipment_attempts','scope'=>'order','path'=>'packaging[].packaging_height_cm'],
            ['id'=>'of__structured__shipment_attempts_evidence_snapshot_packaging_list_packaged_weight_kg','label'=>'历史包装重量kg','group'=>'历史发货包装及账单快照','relation'=>'','attribute'=>'evidence_snapshot','permission'=>'logistics.view','resolver'=>'evidence_structured','table'=>'shipment_attempts','scope'=>'order','path'=>'packaging[].packaged_weight_kg'],
            ['id'=>'of__structured__shipment_attempts_evidence_snapshot_packaging_list_measured_at','label'=>'包装测量时间','group'=>'历史发货包装及账单快照','relation'=>'','attribute'=>'evidence_snapshot','permission'=>'logistics.view','resolver'=>'evidence_structured','table'=>'shipment_attempts','scope'=>'order','path'=>'packaging[].measured_at'],
            ['id'=>'of__structured__shipment_attempts_evidence_snapshot_packaging_list_captured_at','label'=>'包装快照采集时间','group'=>'历史发货包装及账单快照','relation'=>'','attribute'=>'evidence_snapshot','permission'=>'logistics.view','resolver'=>'evidence_structured','table'=>'shipment_attempts','scope'=>'order','path'=>'packaging[].captured_at'],
            ['id'=>'of__structured__shipment_attempts_evidence_snapshot_packaging_list_created_at','label'=>'包装快照创建时间','group'=>'历史发货包装及账单快照','relation'=>'','attribute'=>'evidence_snapshot','permission'=>'logistics.view','resolver'=>'evidence_structured','table'=>'shipment_attempts','scope'=>'order','path'=>'packaging[].created_at'],
            ['id'=>'of__structured__shipment_attempts_evidence_snapshot_packaging_list_updated_at','label'=>'包装快照更新时间','group'=>'历史发货包装及账单快照','relation'=>'','attribute'=>'evidence_snapshot','permission'=>'logistics.view','resolver'=>'evidence_structured','table'=>'shipment_attempts','scope'=>'order','path'=>'packaging[].updated_at'],
            ['id'=>'of__structured__xlwms_reshipments_sku_quantity_snapshot_list_sku','label'=>'补发商品SKU','group'=>'补发商品快照','relation'=>'','attribute'=>'sku_quantity_snapshot','permission'=>'logistics.view','resolver'=>'evidence_structured','table'=>'xlwms_reshipments','scope'=>'original_shipment_order','path'=>'[].sku'],
            ['id'=>'of__structured__xlwms_reshipments_sku_quantity_snapshot_list_quantity','label'=>'补发商品数量','group'=>'补发商品快照','relation'=>'','attribute'=>'sku_quantity_snapshot','permission'=>'logistics.view','resolver'=>'evidence_structured','table'=>'xlwms_reshipments','scope'=>'original_shipment_order','path'=>'[].quantity'],
        ];
    }

    private function allowed(Authenticatable $actor): array
    {
        if (! $actor->can('orders.view')) return [];
        $granted = [];
        foreach (array_unique(array_column($this->definitions(), 'permission')) as $permission) $granted[$permission] = $actor->can($permission);
        return array_values(array_filter($this->definitions(), fn (array $f): bool => $granted[$f['permission']] ?? false));
    }

    /** Trusted existing page collection ONLY. Never pass unscoped request IDs. */
    public function forPage(Request $request, Collection $scopedOrders, string $namespace, ?array $surfaceFields = null): ?array
    {
        if (! self::enabled()) return null;
        $actor = $request->user();
        if (! $actor) return null;
        $fields = $this->allowed($actor);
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
        }
        $fields = array_values(array_filter($fields, fn (array $f): bool => in_array($f['id'], $selected, true)));
        $selected = array_column($fields, 'id');
        sort($selected, SORT_STRING);
        if ($fields === []) return ['catalog'=>$catalog,'catalogRevision'=>$catalogRevision,'selected'=>[],'values'=>[]];
        $ids = $scopedOrders->filter(fn ($o) => $o instanceof Order)->pluck('id')->unique()->values();
        if ($ids->count() > 200) return null; // retain existing bounded all-rows fallback
        if ($ids->isEmpty()) return ['catalog'=>$catalog,'catalogRevision'=>$catalogRevision,'selected'=>$selected,'values'=>[]];
        $relations = array_values(array_unique(array_filter(array_column($fields, 'relation'))));
        if (in_array('finance_summary', array_column($fields,'resolver'), true)) $relations[] = 'costEntries';
        // Fresh models avoid partially-selected eager relations in legacy lists.
        $orders = Order::withTrashed()->whereKey($ids->all())->with([
            ...$relations,
            'fulfillmentParent'=>fn ($q) => $q->withTrashed()->select('id','order_kind','owner_id','deleted_at','archived_at','routing_warehouse_code'),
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
            foreach ($fields as $f) {
                // Derived order profit is not separately authorized by the detail view.
                if ($f['permission'] === 'analysis.view' && $order->order_kind === OrderKind::FulfillmentDerived) {
                    $row[$f['id']] = null;
                    continue;
                }
                $resolver = $f['resolver'] ?? null;
                if ($resolver === 'finance_summary') {
                    if ($order->order_kind !== OrderKind::Customer) {
                        $row[$f['id']] = null;
                        continue;
                    }
                    $financeSummary ??= app(\App\Modules\Finance\Application\OrderAnalysisService::class)->summary($order);
                    $row[$f['id']] = $this->structuredValue($financeSummary,$f['attribute']);
                    continue;
                }
                if ($resolver === 'structured') {
                    $model = $order->getRelation($f['relation']);
                    $row[$f['id']] = $this->structuredValue($model?->getAttribute($f['attribute']), $f['path']);
                    continue;
                }
                if ($resolver === 'evidence_structured') {
                    $row[$f['id']] = ($evidence[$f['table']][(string)$order->id] ?? collect())->flatMap(function ($record) use ($f): array {
                        $raw = $record->{$f['attribute']} ?? null;
                        $data = is_string($raw) ? json_decode($raw,true) : $raw;
                        $value = $this->structuredValue($data,$f['path']);
                        if (is_array($value)) return array_map(fn ($v) => ['record_id'=>$record->id.':'.$v['record_id'],'value'=>$v['value']],$value);
                        return [['record_id'=>$record->id,'value'=>$value]];
                    })->values()->all();
                    continue;
                }
                if ($resolver === 'evidence') {
                    $row[$f['id']] = ($evidence[$f['table']][(string)$order->id] ?? collect())
                        ->map(fn ($record): array => ['record_id'=>$record->id,'value'=>$this->scalar($record->{$f['attribute']} ?? null)])->values()->all();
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
                            'verified' => \App\Modules\Logistics\Application\WarehouseSkuPresentation::verified($item),
                            'product_name' => $product?->name,
                            default => $product?->getAttribute($f['attribute']),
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
        $byTable = collect($fields)->filter(fn ($f) => in_array($f['resolver'] ?? null,['evidence','evidence_structured'],true))->groupBy('table');
        $result = [];
        foreach ($byTable as $table => $definitions) {
            $scope = $definitions->first()['scope'];
            $query = \Illuminate\Support\Facades\DB::table($table.' as t');
            if (in_array($scope, ['audit_typed','outbox_typed'], true)) {
                $type = $scope === 'audit_typed' ? 'entity_type' : 'aggregate_type';
                $key = $scope === 'audit_typed' ? 'entity_id' : 'aggregate_id';
                $columns = $definitions->pluck('attribute')->push('id')->push($key)->unique()->all();
                $orderStrings = array_map('strval', $orderIds);
                $records = $query->whereIn($type,$scope === 'audit_typed' ? ['order',Order::class] : ['order'])->whereIn($key,$orderStrings)->orderBy('id')->get($columns)
                    ->filter(fn ($record) => in_array((string)$record->{$key}, $orderStrings, true))
                    ->each(fn ($record) => $record->scope_order_id = (int)$record->{$key});
                $ships = \Illuminate\Support\Facades\DB::table('shipments')->whereIn('order_id',$orderIds)->pluck('order_id','id');
                $shipStrings = array_map('strval',$ships->keys()->all());
                if ($shipStrings !== []) {
                    $shipRecords = \Illuminate\Support\Facades\DB::table($table)->whereIn($type,$scope === 'audit_typed' ? ['shipment',\App\Modules\Logistics\Infrastructure\Models\Shipment::class] : ['shipment'])->whereIn($key,$shipStrings)->orderBy('id')->get($columns)
                        ->filter(fn ($record) => in_array((string)$record->{$key}, $shipStrings, true))
                        ->each(fn ($record) => $record->scope_order_id = $ships[(int)$record->{$key}]);
                    $records = $records->concat($shipRecords);
                }
                $result[$table] = $records->sortBy('id')->groupBy('scope_order_id')->all();
                continue;
            }
            if (in_array($scope,['historical_evidence','historical_row'],true)) {
                $db = \Illuminate\Support\Facades\DB::class;
                $normal = $db::table('logistics_historical_order_materialization_rows as m')
                    ->join('logistics_historical_order_materialization_batches as b','b.id','=','m.materialization_batch_id')
                    ->join('logistics_historical_evidences as e','e.id','=','m.historical_evidence_id')
                    ->whereColumn('b.historical_import_batch_id','e.batch_id')
                    ->whereColumn('b.source_checksum','e.source_checksum')
                    ->whereColumn('m.source_row_number','e.source_row_number')
                    ->whereIn('m.decision',['applied','already_applied'])->whereIn('m.order_id',$orderIds)
                    ->select('m.order_id','e.id as evidence_id');
                $rescue = $db::table('logistics_historical_rescue_attempt_projection_rows as r')
                    ->join('logistics_historical_rescue_order_projection_rows as m','m.id','=','r.rescue_order_projection_row_id')
                    ->join('logistics_historical_rescue_order_projection_batches as b','b.id','=','m.projection_batch_id')
                    ->join('logistics_historical_rescue_attempt_projection_batches as ab','ab.id','=','r.projection_batch_id')
                    ->join('logistics_historical_evidences as e','e.id','=','r.historical_evidence_id')
                    ->join('shipment_attempts as a','a.id','=','r.shipment_attempt_id')
                    ->whereColumn('ab.rescue_order_projection_batch_id','b.id')
                    ->whereColumn('m.order_id','r.order_id')->whereColumn('a.order_id','r.order_id')
                    ->whereColumn('b.historical_import_batch_id','e.batch_id')->whereColumn('b.source_checksum','e.source_checksum')
                    ->whereColumn('m.source_row_number','e.source_row_number')->whereColumn('r.source_row_number','e.source_row_number')
                    ->where('m.decision','applied')->where('r.decision','applied')->whereIn('r.order_id',$orderIds)
                    ->select('r.order_id','e.id as evidence_id');
                $links = $normal->union($rescue);
                if ($scope === 'historical_evidence') {
                    $query->joinSub($links,'m',fn ($j) => $j->on('m.evidence_id','=','t.id'));
                } else {
                    $query->join('logistics_historical_evidences as e','e.historical_row_id','=','t.id')
                        ->whereColumn('e.batch_id','t.batch_id')->whereColumn('e.source_row_number','t.source_row_number')
                        ->joinSub($links,'m',fn ($j) => $j->on('m.evidence_id','=','e.id'));
                }
                $columns = $definitions->pluck('attribute')->push('id')->unique()->map(fn ($name) => 't.'.$name)->all();
                $records = $query->orderBy('t.id')->get([...$columns,'m.order_id as scope_order_id'])
                    ->unique(fn ($r) => $r->scope_order_id.':'.$r->id);
                $result[$table] = $records->groupBy('scope_order_id')->all();
                continue;
            }
            $orderKey = match ($scope) {
                'order' => 't.order_id',
                'shipment', 'shipment_order' => 's.order_id',
                'reservation' => 'r.order_id',
                'original_shipment_order' => 's.order_id',
                'order_or_shipment' => 'scope_order_id',
                'materialization' => 'm.order_id',
                'import_batch' => 'm.order_id',
                default => throw new \LogicException('Unregistered order evidence scope'),
            };
            if ($scope === 'shipment' || $scope === 'shipment_order') {
                $query->join('shipments as s', 's.id', '=', 't.shipment_id');
                if ($scope === 'shipment_order') $query->whereColumn('s.order_id', 't.order_id');
            } elseif ($scope === 'original_shipment_order') {
                $query->join('shipments as s','s.id','=','t.original_shipment_id')->whereColumn('s.order_id','t.original_order_id');
            } elseif ($scope === 'order_or_shipment') {
                $query->leftJoin('shipments as s','s.id','=','t.shipment_id')
                    ->where(fn ($q) => $q->whereNull('t.shipment_id')->orWhereNotNull('s.id'))
                    ->where(fn ($q) => $q->whereNull('t.order_id')->orWhereNull('t.shipment_id')->orWhereColumn('s.order_id','t.order_id'));
            } elseif ($scope === 'materialization') {
                $query->join('logistics_historical_order_materialization_rows as m','m.id','=','t.materialization_row_id')
                    ->leftJoin('shipment_attempts as a','a.id','=','t.shipment_attempt_id')
                    ->where(fn ($q) => $q->whereNull('t.shipment_attempt_id')->orWhereColumn('a.order_id','m.order_id'));
            } elseif ($scope === 'import_batch') {
                $query->join('oms_order_import_claims as m','m.batch_id','=','t.id');
            } elseif ($scope === 'reservation') {
                $query->join('inventory_reservations as r', 'r.id', '=', 't.inventory_reservation_id');
            }
            $columns = $definitions->pluck('attribute')->push('id')->unique()->map(fn ($name) => 't.'.$name)->all();
            if ($scope === 'order_or_shipment') {
                $records = $query->whereIn(\Illuminate\Support\Facades\DB::raw('COALESCE(t.order_id,s.order_id)'),$orderIds)->orderBy('t.id')
                    ->get([...$columns,\Illuminate\Support\Facades\DB::raw('COALESCE(t.order_id,s.order_id) as scope_order_id')]);
            } else {
                $records = $query->whereIn($orderKey, $orderIds)->orderBy('t.id')->get([...$columns,$orderKey.' as scope_order_id']);
            }
            $records = $records->unique(fn ($record) => $record->scope_order_id.':'.$record->id);
            $result[$table] = $records->groupBy('scope_order_id')->all();
        }
        return $result;
    }

    /** Explicit registered JSON paths only. Preserve list positions and missing values. */
    private function structuredValue(mixed $data, string $path): mixed
    {
        if (! is_array($data)) return null;
        $parts = explode('.', $path);
        $walk = function (mixed $node, array $remaining, string $position) use (&$walk): array {
            if ($remaining === []) return [['record_id'=>$position,'value'=>$this->scalar($node)]];
            $part = array_shift($remaining);
            if (str_ends_with($part,'[]')) {
                $key = substr($part,0,-2);
                $list = $key === '' ? $node : (is_array($node) ? ($node[$key] ?? null) : null);
                if (! is_array($list) || ! array_is_list($list)) return [];
                $out = [];
                foreach ($list as $i => $item) array_push($out,...$walk($item,$remaining,$position.':'.$i));
                return $out;
            }
            return $walk(is_array($node) ? ($node[$part] ?? null) : null,$remaining,$position);
        };
        $values = $walk($data,$parts,'0');
        return str_contains($path,'[]') ? $values : ($values[0]['value'] ?? null);
    }

    private function scalar(mixed $v): string|int|float|bool|null
    {
        if ($v instanceof \BackedEnum) return $v->value;
        if ($v instanceof \DateTimeInterface) return $v->format(DATE_ATOM);
        return is_scalar($v) ? $v : null;
    }
}
