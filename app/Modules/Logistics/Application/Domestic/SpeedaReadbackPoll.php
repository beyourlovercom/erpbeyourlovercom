<?php

namespace App\Modules\Logistics\Application\Domestic;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

final class SpeedaReadbackPoll
{
    private const PREFIX = 'speeda-readback-v2:';

    /** Bounded round robin; cache-only, no shipment write or provider mutation. */
    public function run(): array
    {
        if (! config('speeda_outbound.readback_poll_enabled')) {
            return ['status' => 'disabled'];
        }

        return Cache::lock(self::PREFIX.'scan', 180)->get(function (): array {
            $cursor = (int) Cache::get(self::PREFIX.'cursor', 0);
            try {
                $page = app(SpeedaReadbackPreview::class)->preview([], $cursor);
                if ($page['rows'] === [] && $cursor !== 0) {
                    $page = app(SpeedaReadbackPreview::class)->preview();
                }
                foreach ($page['rows'] as $row) {
                    // Cache internal order IDs and readback facts only; never mark as applied.
                    Cache::put(self::PREFIX.'row:'.$row['order_id'], $row + ['checked_at' => now()->toIso8601String()], now()->addMinutes(30));
                }
                Cache::put(self::PREFIX.'cursor', count($page['rows']) < 25 ? 0 : (int) $page['next_after_id'], now()->addDay());
                Log::info('speeda.readback.poll', ['count' => count($page['rows']), 'statuses' => array_count_values(array_column($page['rows'], 'status'))]);

                return ['status' => 'ok', 'count' => count($page['rows'])];
            } catch (\RuntimeException $e) {
                Log::warning('speeda.readback.poll_unverified', ['error_type' => $e::class]);

                return ['status' => 'unverified'];
            }
        }) ?: ['status' => 'busy'];
    }

    public function cached(int $orderId): ?array
    {
        return Cache::get(self::PREFIX.'row:'.$orderId);
    }
}
