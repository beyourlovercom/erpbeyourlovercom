<?php

namespace App\Modules\Orders\Application;

/** Specific to automatic Woo inbound snapshots, never a global audit filter. */
final class InboundAuditDelta
{
    /** Preserve each changed field on both sides, including list removals. */
    public static function between(array $before, array $after): array
    {
        $old = [];
        $new = [];
        $before = self::semantic($before);
        $after = self::semantic($after);
        foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $key) {
            if (array_key_exists($key, $before) !== array_key_exists($key, $after)
                || ($before[$key] ?? null) !== ($after[$key] ?? null)) {
                $old[$key] = $before[$key] ?? null;
                $new[$key] = $after[$key] ?? null;
            }
        }

        return [$old, $new];
    }

    private static function semantic(array $data): array
    {
        // Provider modification time remains in authoritative external and
        // financial records. Actual paid_at and business dates are retained.
        foreach (['address', 'financial_evidence'] as $key) {
            if (is_array($data[$key] ?? null)) {
                unset($data[$key]['created_at'], $data[$key]['updated_at'], $data[$key]['provider_modified_at']);
                ksort($data[$key]);
            }
        }
        foreach (['items', 'external_references'] as $key) {
            if (! is_array($data[$key] ?? null)) {
                continue;
            }
            foreach ($data[$key] as &$row) {
                unset($row['created_at'], $row['updated_at'], $row['provider_modified_at']);
                ksort($row);
            }
            unset($row);
            // Ignore query ordering, but retain actual row identity and values.
            usort($data[$key], fn (array $a, array $b) => strcmp(json_encode($a, JSON_THROW_ON_ERROR), json_encode($b, JSON_THROW_ON_ERROR)));
        }
        ksort($data);

        return $data;
    }
}
