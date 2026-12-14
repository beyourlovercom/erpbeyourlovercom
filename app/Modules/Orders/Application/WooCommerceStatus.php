<?php

namespace App\Modules\Orders\Application;

/** REST slugs; ERP's internal completed_delivered state is independent. */
final class WooCommerceStatus
{
    public const DELIVERED = 'delivered';

    public const LEGACY_DELIVERED = 'completed-delivered';

    // Expected 20-byte storage truncation of wc-completed-delivered.
    // Protect it from writes, but do not use it as payment evidence before
    // controlled migration confirms the actual persisted status.
    public const TRUNCATED_DELIVERED = 'completed-deliver';

    public const PAID_STATUSES = ['processing', 'completed', self::DELIVERED, self::LEGACY_DELIVERED];

    public const REVENUE_STATUSES = [...self::PAID_STATUSES, 'refunded'];

    public static function isDelivered(string $status): bool
    {
        return in_array($status, [self::DELIVERED, self::LEGACY_DELIVERED, self::TRUNCATED_DELIVERED], true);
    }
}
