<?php

namespace App\Modules\Logistics\Application\ShipOut;

final class ShipOutFailureReason
{
    public const CANCEL_CODES = [
        'PROVIDER_ACCOUNT_BALANCE_INSUFFICIENT', 'PROVIDER_DUPLICATE_ORDER',
        'PROVIDER_EZEESHIP_SHIPPING_ERROR', 'PROVIDER_ADDRESS_INVALID',
        'PROVIDER_STOCK_INSUFFICIENT', 'PROVIDER_SHIPPING_ERROR', 'PROVIDER_CANCELLED_OTHER',
    ];

    public static function classify(mixed $reason): string
    {
        $text = strtolower(is_string($reason) ? $reason : '');

        return match (true) {
            str_contains($text, 'account balance or credit insufficient'),
            str_contains($text, '账户余额或信用额度不足') => 'PROVIDER_ACCOUNT_BALANCE_INSUFFICIENT',
            str_contains($text, 'duplicated order'), str_contains($text, 'duplicate order') => 'PROVIDER_DUPLICATE_ORDER',
            str_contains($text, 'ezeeship') => 'PROVIDER_EZEESHIP_SHIPPING_ERROR',
            str_contains($text, 'invalid address'), str_contains($text, 'address invalid'), str_contains($text, '地址无效') => 'PROVIDER_ADDRESS_INVALID',
            str_contains($text, 'insufficient stock'), str_contains($text, 'insufficient inventory'), str_contains($text, '库存不足') => 'PROVIDER_STOCK_INSUFFICIENT',
            str_contains($text, 'shipping error') => 'PROVIDER_SHIPPING_ERROR',
            default => 'PROVIDER_CANCELLED_OTHER',
        };
    }

    public static function message(string $code): string
    {
        return match ($code) {
            'PROVIDER_ACCOUNT_BALANCE_INSUFFICIENT' => 'MorePlus 账户余额或信用额度不足；请财务充值或恢复信用额度',
            'PROVIDER_DUPLICATE_ORDER' => '仓库判定重复订单；请核对已有 OMS',
            'PROVIDER_EZEESHIP_SHIPPING_ERROR' => 'EzeeShip 运输服务异常；请仓库核对账户和渠道',
            'PROVIDER_ADDRESS_INVALID' => '仓库判定收货地址无效；请核对地址',
            'PROVIDER_STOCK_INSUFFICIENT' => '仓库反馈库存不足；请核对实际可用库存',
            'PROVIDER_SHIPPING_ERROR' => '仓库运输服务异常；请核对渠道及面单',
            'PROVIDER_CANCELLED_OTHER' => '仓库取消订单但未返回可识别原因；请在 OMS 核对详细取消说明',
            'SHIPOUT_R10_US_ADDRESS_INVALID' => '美国地址州代码无效；请输入有效州名或两位代码（如 Colorado / CO），请核对州、城市及邮编是否填反',
            'SHIPOUT_R10_PHYSICAL_SKU_NOT_AVAILABLE' => '仓库没有精确匹配的可用 SKU；请核对 SKU 和库存',
            'SHIPOUT_R10_INSUFFICIENT_AVAILABLE_STOCK' => '仓库可用库存不足；请核对库存',
            'SHIPOUT_R10_PRIOR_ATTEMPT_BLOCKED', 'SHIPOUT_R10_PROVIDER_ORDER_EXISTS' => '已有仓库提交记录；请核对 OMS，已取消且未出库的订单可人工接管；保留原订单',
            'SHIPOUT_RETRY_HISTORY_UNCERTAIN' => '历史仓库请求仍存在未核实结果；请人工核对，禁止重推。',
            'SHIPOUT_RETRY_CANDIDATE_EXISTS' => '新仓库引用已存在；请核对仓库记录，禁止重复建单。',
            'SHIPOUT_RETRY_DUPLICATE_REVIEW_REQUIRED' => '历史 OMS 存在重复订单异常；请人工核对真实履约。',
            'SHIPOUT_RETRY_EXECUTION_DISABLED' => 'API 人工重推尚未获仓库契约及指定订单授权；请使用现有人工履约。',
            'SHIPOUT_RETRY_ATTEMPT_STALE' => '当前履约尝试或订单信息已变化；请刷新后重新核实，不要重复提交。',
            'SHIPOUT_RETRY_PROVIDER_ID_COLLISION' => '新引用返回了既有 OMS ID；请核实仓库，禁止再次提交。',
            'SHIPOUT_RETRY_IDENTITY_UNBOUND' => '原 OMS 身份无法确认；请核对单号',
            'SHIPOUT_RETRY_CANCEL_NOT_VERIFIED' => '正式 OMS 未确认原单已取消且未出库；禁止准备重推',
            'SHIPOUT_RETRY_OUTBOUND_EVIDENCE' => '原 OMS 仍有物流或出库证据；请人工核对，不能重推',
            'SHIPOUT_R10_SKU_NOT_MATERIALIZED' => '订单缺少最终发货 SKU；请核对仓库 SKU 映射',
            'SHIPOUT_R10_SHIPMENT_NOT_PENDING' => '订单不在待发货状态；请核对物流进度',
            'SHIPOUT_ERP_APPROVAL_OR_WAREHOUSE_BLOCKED' => '当前仓库未审核通过或分仓已变化；请重新审核',
            'SHIPOUT_R10_PREFLIGHT_STALE' => '订单数据已变化；请重新预检',
            'SHIPOUT_R10_SUBMISSION_OUTCOME_UNKNOWN' => '提交结果不确定；请先查询 OMS，禁止重复提交',
            'SHIPOUT_V1_READ_DISABLED', 'SHIPOUT_PROD_READ_DISABLED', 'SHIPOUT_R10_PRODUCTION_READ_DISABLED' => '正式仓库查询尚未启用；请联系管理员',
            'SHIPOUT_V1_DISPATCH_DISABLED' => '正式仓库下单尚未启用；请联系管理员',
            'SHIPOUT_V1_SUBMISSION_RATE_LIMITED' => '仓库接口限流；请稍后重新预检',
            'SHIPOUT_R10_SHIP_DATE_INVALID', 'SHIPOUT_SHIP_DATE_INVALID' => '计划发货日期无效或超出允许范围；请重新选择日期',
            'SHIPOUT_R10_PHYSICAL_SKU_AMBIGUOUS', 'SHIPOUT_PROVIDER_SKU_AMBIGUOUS' => '仓库 SKU 匹配存在多个候选；请核对实际 SKU 映射',
            'SHIPOUT_R10_NO_ITEMS', 'SHIPOUT_NO_ITEMS' => '订单没有有效发货商品；请检查订单商品',
            'SHIPOUT_R10_DUPLICATE_OR_INVALID_ITEM', 'SHIPOUT_DUPLICATE_SKU_REQUIRES_AGGREGATION' => '订单包含重复 SKU 或无效商品数量；请核对商品明细',
            'SHIPOUT_R10_ERP_SKU_UNVERIFIED', 'SHIPOUT_SKU_NOT_VERIFIED' => '订单 SKU 未校验；请核对产品及仓库映射',
            'SHIPOUT_R10_MODE_POLICY_BLOCKED', 'SHIPOUT_SHIPPING_MODE_NOT_ENABLED' => '运输渠道或服务模式不符合仓库当前配置；请核对渠道',
            'SHIPOUT_R10_NO_VERIFIED_ATTEMPT' => 'ERP 暂无本单的已核实提交记录；请先查询正式 OMS',
            'SHIPOUT_PROD_TRANSPORT_UNCERTAIN', 'SHIPOUT_TRANSPORT_UNCERTAIN', 'OMS_READBACK_UNAVAILABLE_MANUAL_CHECK' => '仓库 API 无法可靠返回结果；请核对网络与正式 OMS，不要重复提交',
            'SHIPOUT_PROD_BUSINESS_REJECTED', 'SHIPOUT_BUSINESS_REJECTED' => '仓库拒绝业务请求；请在 OMS 查看处理原因',
            'SHIPOUT_PROD_HTTP_REJECTED', 'SHIPOUT_HTTP_REJECTED' => '仓库 HTTP 接口拒绝请求；请核对接口连接和权限',
            'SHIPOUT_R10_RESULT_RECORD_UNCERTAIN', 'MANUAL_PROVIDER_RECONCILIATION_REQUIRED', 'WORKER_INTERRUPTED_MANUAL_CHECK' => '提交结果或本地记录未确认；请人工核对 OMS，不要重复提交',
            'OMS_READBACK_NOT_CONFIRMED_MANUAL_CHECK', 'OMS_VERIFY_QUEUE_UNAVAILABLE_MANUAL_CHECK' => '仓库订单状态未核实；请查询 OMS 后人工处理',
            'ALLOCATION_WITHDRAWN' => '原分仓已撤销；旧批次停止提交，请使用新履约单',
            default => self::categoryMessage($code),
        };
    }

    private static function categoryMessage(string $code): string
    {
        return match (true) {
            str_contains($code, 'CREDENTIAL') => '仓库 API 认证配置缺失；请联系管理员核对连接配置',
            str_contains($code, 'SKU') => '商品 SKU 或仓库映射校验失败；请核对订单商品和仓库 SKU',
            str_contains($code, 'STOCK') => '仓库库存查询或验证失败；请核对实际可用库存',
            str_contains($code, 'TRACKING'), str_contains($code, 'OUTBOUND'), str_contains($code, 'SHIPPED'), str_contains($code, 'LABEL') => '物流单号、面单或出库证据未通过核验；请核对实际仓库记录',
            str_contains($code, 'DUPLICATE'), str_contains($code, 'ALREADY_EXISTS'), str_contains($code, 'ATTEMPT') => '存在提交记录或重复风险；请核对原 OMS 及 ERP 历史记录',
            str_contains($code, 'IDENTITY'), str_contains($code, 'MISMATCH'), str_contains($code, 'REFERENCE') => '订单或仓库身份不一致；请核对 ERP 订单号、OMS 单号和仓库',
            str_contains($code, 'PAGE'), str_contains($code, 'INCOMPLETE'), str_contains($code, 'UNTRUSTED') => '仓库返回的数据不完整或未通过校验；请重新查询并核对仓库记录',
            str_contains($code, 'DENIED'), str_contains($code, 'DISABLED'), str_contains($code, 'AUTHORIZ'), str_contains($code, 'APPROVAL') => '操作未获授权或相关配置未启用；请核对权限、审核状态和仓库配置',
            str_contains($code, 'QUEUE'), str_contains($code, 'WORKER'), str_contains($code, 'BATCH') => '批次或任务队列未正常完成；请查看本批次逐单结果',
            str_contains($code, 'DATE'), str_contains($code, 'TIME') => '日期或时间未通过校验；请核对发货日期和仓库时区',
            str_contains($code, 'ADDRESS'), str_contains($code, 'RECIPIENT') => '收货地址或收件人信息未通过校验；请核对订单地址字段',
            str_contains($code, 'ITEM'), str_contains($code, 'PRODUCT') => '商品信息未通过校验；请核对订单商品及数量',
            str_contains($code, 'MODE'), str_contains($code, 'CARRIER'), str_contains($code, 'SERVICE') => '物流渠道或运输服务未通过校验；请核对仓库渠道配置',
            default => '操作未完成，未识别具体原因；请核对订单及仓库记录，并提供技术错误码给管理员',
        };
    }
}
