<?php

namespace App\Modules\Logistics\Application\Domestic;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class SpeedaReadbackPoll
{
    private const PREFIX = 'speeda-readback-v2:';

    /** Bounded round robin over eligible domestic orders; existing exact-reference policy owns automatic confirmation. */
    public function run(): array
    {
        if (! config('speeda_outbound.readback_poll_enabled')) {
            return ['status' => 'disabled'];
        }

        return Cache::lock(self::PREFIX.'scan', 180)->get(function (): array {
            $cursor = (int) Cache::get(self::PREFIX.'cursor', 0);
            try {
                $preview = app(SpeedaReadbackPreview::class);
                $apply = app(SpeedaReadbackApply::class);
                // Tracking-only polling must not spend the bounded batch on already filled orders.
                // Keep the exact enabled canary and separately enabled fulfillment checks intact.
                $blankOnly = ! config('speeda_outbound.full_fulfillment_enabled') && ! (config('speeda_outbound.readback_auto_enabled') && $apply->referenceMatchPolicy());
                $canaryId = (int) config('speeda_outbound.readback_auto_canary_order_id');
                $canaryId = $apply->autoScope($canaryId) ? $canaryId : 0;
                $page = $preview->preview([], $cursor, $blankOnly, $canaryId);
                if ($page['rows'] === [] && $cursor !== 0) {
                    $page = $preview->preview([], 0, $blankOnly, $canaryId);
                }
                foreach ($page['rows'] as &$row) {
                    if ($row['status'] === 'matched' && $apply->autoScope((int) $row['order_id'])) {
                        try {
                            $result = $apply->applyAutomatic((int) $row['order_id']);
                            $row['status'] = match ($result['status']) {
                                'saved' => 'auto_saved',
                                'tracking_confirmed' => 'tracking_confirmed',
                                'noop', 'auto_already_applied' => 'auto_already_applied',
                                default => 'auto_identity_unverified',
                            };
                            if (isset($result['website_sync'])) {
                                $row['website_sync'] = $result['website_sync'];
                            }
                        } catch (HttpExceptionInterface|\RuntimeException $e) {
                            $row['status'] = 'auto_blocked';
                            Log::warning('speeda.readback.auto_blocked', ['order_id' => $row['order_id'], 'error_type' => $e::class]);
                        }
                    }
                    $fulfillment = app(SpeedaFullFulfillment::class);
                    if (in_array($row['status'], ['matched', 'auto_saved', 'auto_already_applied'], true)
                        && $fulfillment->enabledFor((int) $row['order_id'])) {
                        try {
                            $result = $fulfillment->apply((int) $row['order_id']);
                            $row['fulfillment_status'] = $result['status'];
                            if ($result['status'] === 'shipped') {
                                $row['status'] = 'auto_shipped';
                            }
                            if (isset($result['website_sync'])) {
                                $row['website_sync'] = $result['website_sync'];
                            }
                        } catch (HttpExceptionInterface|\RuntimeException $e) {
                            $row['fulfillment_status'] = 'handoff_blocked';
                            Log::warning('speeda.fulfillment.blocked', ['order_id' => $row['order_id'], 'error_type' => $e::class]);
                        }
                    }
                    // Cache status; only the canonical save service can establish a saved draft.
                    Cache::put(self::PREFIX.'row:'.$row['order_id'], $row + ['checked_at' => now()->toIso8601String()], now()->addMinutes(30));
                }
                unset($row);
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
