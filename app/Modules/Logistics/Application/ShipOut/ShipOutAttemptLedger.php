<?php

namespace App\Modules\Logistics\Application\ShipOut;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Current-attempt selection; historical records remain addressable by ID. */
final class ShipOutAttemptLedger
{
    public static function active(?int $orderId = null): Builder
    {
        $q = DB::table('shipout_dispatch_attempts')->where('active_slot', 1);
        return $orderId === null ? $q : $q->where('order_id', $orderId);
    }

    public static function readbacks(int $orderId, object $attempt): Builder
    {
        return DB::table('shipout_oms_readbacks')->where('order_id', $orderId)
            ->where(function ($q) use ($attempt): void {
                $q->where('dispatch_attempt_id', $attempt->id)
                    ->orWhere(fn ($legacy) => $legacy->whereNull('dispatch_attempt_id')
                        ->where('provider_order_id', $attempt->provider_order_id));
            });
    }

    /** Correlated readback query matches concrete attempt ID, or exact legacy OMS identity. */
    public static function matchReadback(Builder $q, string $readback, string $attempt): void
    {
        $q->where(function ($match) use ($readback, $attempt): void {
            $match->whereColumn($readback.'.dispatch_attempt_id', $attempt.'.id')
                ->orWhere(function ($legacy) use ($readback, $attempt): void {
                    $legacy->whereNull($readback.'.dispatch_attempt_id')->where(function ($same) use ($readback, $attempt): void {
                        $same->whereColumn($readback.'.provider_order_id', $attempt.'.provider_order_id')
                            ->orWhere(fn ($nulls) => $nulls->whereNull($readback.'.provider_order_id')->whereNull($attempt.'.provider_order_id'));
                    });
                });
        });
    }

    /** A mismatched unbound row remains an unresolved risk, not a proven historical attempt. */
    public static function excludeSupersededBatch(Builder $q, string $alias): void
    {
        $q->whereNotExists(fn ($old) => $old->selectRaw('1')->from('shipout_dispatch_attempts as retired')
            ->whereColumn('retired.order_id', $alias.'.order_id')
            ->whereNull('retired.active_slot')->whereNotNull('retired.superseded_at')
            ->where(function ($identity) use ($alias): void {
                $identity->whereColumn('retired.order_no', $alias.'.order_no')
                    ->where(function ($oms) use ($alias): void {
                        $oms->whereNull($alias.'.provider_order_id')
                            ->orWhereColumn('retired.provider_order_id', $alias.'.provider_order_id');
                    })->orWhere(fn ($oms) => $oms->whereNotNull($alias.'.provider_order_id')
                        ->whereColumn('retired.provider_order_id', $alias.'.provider_order_id'));
            }));
    }

    /** Single active row; no implicit fallback to arbitrary historical OMS. */
    public static function latestReadback(int $orderId): ?object
    {
        $attempt = self::active($orderId)->first();
        return $attempt ? self::readbacks($orderId, $attempt)->latest('id')->first() : null;
    }
}
