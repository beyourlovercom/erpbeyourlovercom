<?php

namespace App\Modules\Logistics\Application\Email;

use App\Modules\Logistics\Application\AfterShipCarrierCatalog;
use App\Modules\Logistics\Infrastructure\Models\Shipment;
use App\Modules\Orders\Application\OrderKind;
use App\Modules\Orders\Infrastructure\Models\Order;
use InvalidArgumentException;
use JsonException;

/** One mutually exclusive logistics channel, independent of the recorded carrier. */
final class ShippingNoticeScope
{
    public const VERSION = 1;

    private const CHANNELS = [
        'wy' => 'WY 单号（17TRACK）',
        '4px' => '4PX / 速达（非 WY）',
        'weship' => 'Weship / 纬狮',
        'usps' => 'USPS',
        'dhl' => 'DHL',
        'ups' => 'UPS',
        'fedex' => 'FedEx',
        'canada_post' => 'Canada Post',
        'royal_mail' => 'Royal Mail',
        'sf_express' => 'SF Express / 顺丰',
        'singapore_post' => 'Singapore Post',
        'postnl' => 'POSTNL international / 佰事达',
        'kingtrans' => 'KingTrans / 唐歌',
        'deppon' => '德邦 / Deppon',
        'jd' => 'JD / 京东',
        'zto' => '中通 / ZTO',
        'other' => '其他 / 未来物流',
    ];

    private const ALIASES = [
        '4px' => ['4PX', '4PX Express', '递四方', '速达', '4PX / 速达', '速达 / 4PX'],
        'weship' => ['Weship', '纬狮', '360lion', '360 Lion Express'],
        'usps' => ['USPS', 'United States Postal Service'],
        'dhl' => ['DHL', 'DHL API', 'DHL Express', 'DHL Paket'],
        'ups' => ['UPS'],
        'fedex' => ['FedEx'],
        'canada_post' => ['Canada Post', 'CAPOST'],
        'royal_mail' => ['Royal Mail'],
        'sf_express' => ['SF Express', '顺丰', '顺丰速运'],
        'singapore_post' => ['Singapore Post'],
        'postnl' => ['POSTNL international', 'POSTNL', '佰事达'],
        'kingtrans' => ['KingTrans', '唐歌'],
        'deppon' => ['德邦', 'Deppon'],
        'jd' => ['JD', '京东快递', '京东物流'],
        'zto' => ['中通快递', 'ZTO', '中通'],
    ];

    public static function choices(): array
    {
        $result = [];
        foreach (self::CHANNELS as $key => $label) {
            $result[] = ['key' => $key, 'label' => $label];
        }

        return $result;
    }

    public static function defaults(): array
    {
        return ['customer' => ['wy'], 'kol_fulfillment' => array_keys(self::CHANNELS)];
    }

    /** Empty selections are valid. No implicit wildcards or broadening. */
    public static function validate(mixed $rules): array
    {
        if (! is_array($rules) || count($rules) !== 2
            || ! array_key_exists('customer', $rules) || ! array_key_exists('kol_fulfillment', $rules)) {
            throw new InvalidArgumentException('请分别设置客户订单和网红订单的物流通知范围。');
        }
        $canonical = [];
        foreach (['customer', 'kol_fulfillment'] as $type) {
            $selected = $rules[$type];
            if (! is_array($selected) || ! array_is_list($selected)) {
                throw new InvalidArgumentException('物流通知范围必须是选项列表。');
            }
            foreach ($selected as $channel) {
                if (! is_string($channel) || ! array_key_exists($channel, self::CHANNELS)) {
                    throw new InvalidArgumentException('存在未知的物流通知范围。');
                }
            }
            if (count($selected) !== count(array_unique($selected))) {
                throw new InvalidArgumentException('物流通知范围存在重复选项。');
            }
            $canonical[$type] = array_values(array_intersect(array_keys(self::CHANNELS), $selected));
        }

        return $canonical;
    }

    public static function fromStorage(mixed $value): array
    {
        if ($value === null) {
            return self::defaults();
        }
        try {
            return self::validate(is_string($value) ? json_decode($value, true, 32, JSON_THROW_ON_ERROR) : $value);
        } catch (JsonException) {
            throw new InvalidArgumentException('物流通知范围损坏，请重新核实。');
        }
    }

    public static function encode(array $rules): string
    {
        return json_encode(self::validate($rules), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    public static function hash(array $rules): string
    {
        return hash('sha256', self::VERSION.':'.self::encode($rules));
    }

    public static function allows(array $rules, string $orderType, string $channel): bool
    {
        return in_array($channel, $rules[$orderType] ?? [], true);
    }

    public static function channel(string $carrier, string $tracking): string
    {
        // WY wins even when the ERP recorded carrier is 4PX or something else.
        // Invalid/placeholder tracking is never promoted to the WY exception.
        if (ShippingNoticeTracking::wy($tracking)) {
            return 'wy';
        }
        $normalized = AfterShipCarrierCatalog::normalize($carrier);
        foreach (self::ALIASES as $key => $aliases) {
            if ($normalized !== '' && in_array($normalized, array_map(AfterShipCarrierCatalog::normalize(...), $aliases), true)) {
                return $key;
            }
        }

        return 'other';
    }

    /** Root order category, not the physical child’s derived kind. No recipient or body read. */
    public static function identity(Shipment $shipment): ?array
    {
        $order = Order::query()->withTrashed()->find($shipment->order_id, ['id', 'fulfillment_parent_id', 'order_kind']);
        $root = $order?->fulfillment_parent_id
            ? Order::query()->withTrashed()->find($order->fulfillment_parent_id, ['id', 'fulfillment_parent_id', 'order_kind'])
            : $order;
        if (! $root || ! in_array($root->order_kind, [OrderKind::Customer, OrderKind::KolFulfillment], true)) {
            return null;
        }

        return ['order_type' => $root->order_kind->value,
            'logistics_channel' => self::channel((string) $shipment->carrier, (string) $shipment->tracking_number)];
    }

    /** Historical task rows with null scope are never new eligible sends. */
    public static function snapshotValid(array $snapshot, array $activeRules): bool
    {
        try {
            if (! in_array($snapshot['scope_version'] ?? null, [self::VERSION, (string) self::VERSION], true)
                || ! isset($snapshot['scope_rules'], $snapshot['scope_hash'], $snapshot['order_type'], $snapshot['logistics_channel'])
                || ! is_string($snapshot['scope_hash']) || ! is_string($snapshot['order_type']) || ! is_string($snapshot['logistics_channel'])) {
                return false;
            }
            $stored = self::fromStorage($snapshot['scope_rules']);
            $hash = self::hash($stored);

            return hash_equals($hash, $snapshot['scope_hash']) && hash_equals($hash, self::hash($activeRules))
                && self::allows($stored, $snapshot['order_type'], $snapshot['logistics_channel']);
        } catch (InvalidArgumentException) {
            return false;
        }
    }
}
