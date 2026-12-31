<?php

namespace App\Modules\Identity\Application;

/** Anonymous phase durations only. Never expose IDs, provider error strings or arbitrary header parameters. */
final class MailNativeDetailTiming
{
    private const CANONICAL = ['mail_gateway', 'mail_hot_cache', 'mail_service', 'mail_order_projection', 'mail_ticket_projection'];

    private const NATIVE = ['mail_native_acl', 'mail_native_original', 'mail_native_projection'];

    public static function canonical(?string $header): array
    {
        if ($header === null || strlen($header) > 1024) {
            return [];
        }
        $result = [];
        foreach (explode(',', $header) as $field) {
            if (preg_match('/\A([a-z_]+);dur=([0-9]{1,6}(?:\.[0-9]{1,3})?)\z/D', trim($field), $m) !== 1
                || ! in_array($m[1], self::CANONICAL, true) || isset($result[$m[1]]) || (float) $m[2] > 120000) {
                continue;
            }
            $result[$m[1]] = (float) $m[2];
        }

        return $result;
    }

    public static function header(array $values): string
    {
        $parts = [];
        foreach (array_merge(self::CANONICAL, self::NATIVE) as $name) {
            $duration = $values[$name] ?? null;
            if ((! is_int($duration) && ! is_float($duration)) || ! is_finite((float) $duration) || $duration < 0 || $duration > 120000) {
                continue;
            }
            $parts[] = $name.';dur='.number_format($duration, 2, '.', '');
        }

        return implode(', ', $parts);
    }
}
