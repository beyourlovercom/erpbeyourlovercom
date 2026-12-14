<?php

namespace Tests\Feature;

use App\Modules\Sync\Application\WooCommerceOrderStatusUnsupportedException;
use App\Modules\Sync\Application\WooCommerceTrackingConflictException;
use App\Modules\Sync\Infrastructure\WooCommerce\HttpWooCommerceTrackingGateway;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class HttpWooCommerceTrackingGatewayTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.woocommerce.url' => 'https://shop.test',
            'services.woocommerce.consumer_key' => 'ck_test',
            'services.woocommerce.consumer_secret' => 'cs_test',
            'services.woocommerce.connection_key' => 'shop-a',
            'services.woocommerce.timeout' => 5,
        ]);
        Carbon::setTestNow('2026-09-15T01:02:03Z');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_force_sync_replaces_single_outdated_tracking_without_changing_woo_status(): void
    {
        $old = $this->tracking('usps', 'OLD', [1001]);
        $new = $this->tracking('4px', 'NEW', [1001]);
        Http::fakeSequence('https://shop.test/wp-json/wc/v3/orders/7001')
            ->push($this->remoteOrder([$old], status: 'completed'), 200)
            ->push(['id' => 7001], 200)
            ->push($this->remoteOrder([$new], status: 'completed'), 200);

        $result = app(HttpWooCommerceTrackingGateway::class)
            ->forceSyncSingleTracking(7001, '4px', 'NEW', '2026-09-15');

        self::assertSame(['written' => true, 'verified' => true], $result);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT'
            && ! array_key_exists('status', $request->data())
            && ! array_key_exists('line_items', $request->data())
            && ! array_key_exists('billing', $request->data())
            && ! array_key_exists('shipping', $request->data())
            && count(collect($request->data()['meta_data'] ?? [])->firstWhere('key', '_aftership_tracking_items')['value'] ?? []) === 1
        );
    }

    public function test_force_sync_matching_number_skips_all_remote_writes(): void
    {
        Http::fake(['https://shop.test/wp-json/wc/v3/orders/7001' => Http::response(
            $this->remoteOrder([$this->tracking('usps', 'EXACT', [1001])], status: 'processing'), 200
        )]);
        $result = app(HttpWooCommerceTrackingGateway::class)
            ->forceSyncSingleTracking(7001, '4px', 'EXACT', '2026-09-15');
        self::assertFalse($result['written']);
        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'PUT');
    }

    public function test_force_sync_does_not_guess_which_split_package_to_replace(): void
    {
        Http::fake(['https://shop.test/wp-json/wc/v3/orders/7001' => Http::response(
            $this->remoteOrder([
                $this->tracking('usps', 'A', [1001]),
                $this->tracking('usps', 'B', [1002]),
            ], status: 'completed'), 200
        )]);
        $this->expectException(WooCommerceTrackingConflictException::class);
        try {
            app(HttpWooCommerceTrackingGateway::class)
                ->forceSyncSingleTracking(7001, 'usps', 'NEW', '2026-09-15');
        } finally {
            Http::assertNotSent(fn (Request $request): bool => $request->method() === 'PUT');
        }
    }

    public function test_first_package_is_written_with_exact_woo_line_item_binding(): void
    {
        Http::fakeSequence('https://shop.test/wp-json/wc/v3/orders/7001')
            ->push($this->remoteOrder(), 200)
            ->push(['id' => 7001], 200)
            ->push($this->remoteOrder([$this->tracking('dhl-api', 'TRACK-A', [1001])]), 200);

        $result = app(HttpWooCommerceTrackingGateway::class)
            ->syncTracking(7001, 'dhl-api', 'TRACK-A', '2026-09-15', [['id' => 1001, 'quantity' => 1]]);

        $this->assertTrue($result['written']);
        $this->assertTrue($result['verified']);
        $this->assertSame(1, $result['package_count']);
        Http::assertSent(function (Request $request): bool {
            if ($request->method() !== 'PUT') {
                return false;
            }
            $meta = collect($request->data()['meta_data'] ?? [])->keyBy('key');
            $item = $meta['_aftership_tracking_items']['value'][0] ?? [];

            return ($item['tracking_id'] ?? null) === md5('dhl-api-TRACK-A')
                && ($item['line_items'][0]['id'] ?? null) === 1001
                && ($item['line_items'][0]['quantity'] ?? null) === 1
                && array_keys($item['line_items'][0] ?? []) === ['id', 'quantity']
                && ($meta['_aftership_tracking_number']['value'] ?? null) === 'TRACK-A';
        });
    }

    public function test_second_package_appends_without_deleting_first_package(): void
    {
        $a = $this->tracking('usps', 'TRACK-A', [1001]);
        $b = $this->tracking('4px', 'TRACK-B', [1002]);
        Http::fakeSequence('https://shop.test/wp-json/wc/v3/orders/7001')
            ->push($this->remoteOrder([$a]), 200)
            ->push(['id' => 7001], 200)
            ->push($this->remoteOrder([$a, $b]), 200);

        $result = app(HttpWooCommerceTrackingGateway::class)
            ->syncTracking(7001, '4px', 'TRACK-B', '2026-09-15', [['id' => 1002, 'quantity' => 1]]);

        $this->assertSame(2, $result['package_count']);
        Http::assertSent(function (Request $request) use ($a): bool {
            if ($request->method() !== 'PUT') {
                return false;
            }
            $meta = collect($request->data()['meta_data'] ?? [])->keyBy('key');
            $items = $meta['_aftership_tracking_items']['value'] ?? [];

            return count($items) === 2
                && ($items[0]['tracking_id'] ?? null) === $a['tracking_id']
                && ($items[1]['tracking_id'] ?? null) === md5('4px-TRACK-B')
                && ($meta['_aftership_tracking_number']['value'] ?? null) === 'TRACK-A'
                && ($meta['_aftership_tracking_provider_name']['value'] ?? null) === 'usps';
        });
    }

    public function test_explicit_manual_override_appends_order_level_package_without_woo_line_id(): void
    {
        $existing = $this->tracking('usps', 'TRACK-A', [1001]);
        $manual = $this->tracking('4px', 'TRACK-B', []);
        Http::fakeSequence('https://shop.test/wp-json/wc/v3/orders/7001')
            ->push($this->remoteOrder([$existing]), 200)
            ->push(['id' => 7001], 200)
            ->push($this->remoteOrder([$existing, $manual]), 200);

        $result = app(HttpWooCommerceTrackingGateway::class)
            ->syncTracking(7001, '4px', 'TRACK-B', '2026-09-15', []);

        self::assertTrue($result['verified']);
        self::assertSame(2, $result['package_count']);
        Http::assertSent(function (Request $request) use ($existing): bool {
            if ($request->method() !== 'PUT') {
                return false;
            }
            $meta = collect($request->data()['meta_data'] ?? [])->keyBy('key');
            $items = $meta['_aftership_tracking_items']['value'] ?? [];

            return count($items) === 2
                && $items[0]['tracking_id'] === $existing['tracking_id']
                && count($items[0]['line_items']) === 1
                && $items[1]['tracking_number'] === 'TRACK-B'
                && $items[1]['line_items'] === [];
        });
    }

    public function test_manual_repeat_keeps_original_line_bindings_and_never_puts_again(): void
    {
        $existing = $this->tracking('usps', 'TRACK-A', [1001]);
        Http::fake([
            'https://shop.test/wp-json/wc/v3/orders/7001' => Http::response(
                $this->remoteOrder([$existing]), 200
            ),
        ]);

        $result = app(HttpWooCommerceTrackingGateway::class)
            ->syncTracking(7001, 'usps', 'TRACK-A', '2026-09-15', []);
        self::assertFalse($result['written']);
        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'PUT');
    }

    public function test_refunded_woo_order_cannot_be_force_completed_even_with_manual_flow(): void
    {
        Http::fake([
            'https://shop.test/wp-json/wc/v3/orders/7001' => Http::response(
                $this->remoteOrder(status: 'refunded'), 200
            ),
        ]);
        $this->expectException(WooCommerceOrderStatusUnsupportedException::class);
        try {
            app(HttpWooCommerceTrackingGateway::class)->syncOrderStatus(7001, 'completed');
        } finally {
            Http::assertNotSent(fn (Request $request): bool => $request->method() === 'PUT');
        }
    }

    public function test_same_package_and_same_line_items_is_idempotent(): void
    {
        $a = $this->tracking('usps', 'TRACK-A', [1001]);
        Http::fake([
            'https://shop.test/wp-json/wc/v3/orders/7001' => Http::response($this->remoteOrder([$a]), 200),
        ]);

        $result = app(HttpWooCommerceTrackingGateway::class)
            ->syncTracking(7001, 'usps', 'TRACK-A', '2026-09-15', [['id' => 1001, 'quantity' => 1]]);

        $this->assertSame(['written' => false, 'verified' => true, 'package_count' => 1], $result);
        Http::assertNotSent(fn (Request $request) => $request->method() === 'PUT');
    }

    public function test_line_item_already_claimed_by_other_package_fails_closed(): void
    {
        $a = $this->tracking('usps', 'TRACK-A', [1001]);
        Http::fake([
            'https://shop.test/wp-json/wc/v3/orders/7001' => Http::response($this->remoteOrder([$a]), 200),
        ]);

        $this->expectException(WooCommerceTrackingConflictException::class);
        $this->expectExceptionMessage('already assigned');
        try {
            app(HttpWooCommerceTrackingGateway::class)
                ->syncTracking(7001, '4px', 'TRACK-B', '2026-09-15', [['id' => 1001, 'quantity' => 1]]);
        } finally {
            Http::assertNotSent(fn (Request $request) => $request->method() === 'PUT');
        }
    }

    public function test_business_write_falls_back_to_order_level_for_claimed_line_without_losing_existing_package(): void
    {
        $a = $this->tracking('usps', 'TRACK-A', [1001]);
        $b = $this->tracking('4px', 'TRACK-B', []);
        Http::fakeSequence('https://shop.test/wp-json/wc/v3/orders/7001')
            ->push($this->remoteOrder([$a]), 200)
            ->push($this->remoteOrder([$a]), 200)
            ->push(['id' => 7001], 200)
            ->push($this->remoteOrder([$a, $b]), 200);

        $result = \App\Modules\Sync\Application\WooOrderPackageTrackingWriter::write(
            app(HttpWooCommerceTrackingGateway::class), 7001, '4px', 'TRACK-B', '2026-09-15', [['id' => 1001, 'quantity' => 1]],
        );

        self::assertTrue($result['verified']);
        self::assertSame(2, $result['package_count']);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT'
            && collect($request->data()['meta_data'] ?? [])->firstWhere('key', '_aftership_tracking_items')['value'][0] === $a
            && collect($request->data()['meta_data'] ?? [])->firstWhere('key', '_aftership_tracking_items')['value'][1]['line_items'] === []);
        self::assertCount(1, Http::recorded(fn (Request $request) => $request->method() === 'PUT'));
    }

    public function test_business_write_does_not_fallback_on_conflicting_carrier(): void
    {
        $a = $this->tracking('usps', 'TRACK-A', [1001]);
        Http::fake(['https://shop.test/wp-json/wc/v3/orders/7001' => Http::response($this->remoteOrder([$a]), 200)]);
        $this->expectException(WooCommerceTrackingConflictException::class);
        try {
            \App\Modules\Sync\Application\WooOrderPackageTrackingWriter::write(
                app(HttpWooCommerceTrackingGateway::class), 7001, '4px', 'TRACK-A', '2026-09-15', [['id' => 1001, 'quantity' => 1]],
            );
        } finally {
            Http::assertNotSent(fn (Request $request) => $request->method() === 'PUT');
        }
    }

    public function test_order_identity_mismatch_never_writes_tracking(): void
    {
        $wrong = $this->remoteOrder();
        $wrong['id'] = 9999;
        Http::fake(['https://shop.test/wp-json/wc/v3/orders/7001' => Http::response($wrong, 200)]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('identity is invalid');
        try {
            \App\Modules\Sync\Application\WooOrderPackageTrackingWriter::write(
                app(HttpWooCommerceTrackingGateway::class), 7001, 'other', 'TRACK-B', '2026-09-15', [],
            );
        } finally {
            Http::assertNotSent(fn (Request $request) => $request->method() === 'PUT');
        }
    }

    public function test_order_status_sync_is_idempotent_and_verified(): void
    {
        Http::fakeSequence('https://shop.test/wp-json/wc/v3/orders/7001')
            ->push($this->remoteOrder(status: 'processing'), 200)
            ->push(['id' => 7001], 200)
            ->push($this->remoteOrder(status: 'completed'), 200);

        $result = app(HttpWooCommerceTrackingGateway::class)->syncOrderStatus(7001, 'completed');

        $this->assertSame(['written' => true, 'verified' => true, 'status' => 'completed'], $result);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT'
            && ($request->data()['status'] ?? null) === 'completed');
    }

    public function test_existing_woo_completed_is_never_automatically_reverted_to_processing(): void
    {
        Http::fake([
            'https://shop.test/wp-json/wc/v3/orders/7001' =>
                Http::response($this->remoteOrder(status: 'completed'), 200),
        ]);
        try {
            app(HttpWooCommerceTrackingGateway::class)->syncOrderStatus(7001, 'processing');
            self::fail('Historical Woo Completed must not be reverted to processing.');
        } catch (WooCommerceOrderStatusUnsupportedException) {
            Http::assertNotSent(fn (Request $request): bool => $request->method() === 'PUT');
        }
    }

    public function test_refunded_order_blocks_tracking_before_remote_put(): void
    {
        Http::fake([
            'https://shop.test/wp-json/wc/v3/orders/7001' => Http::response($this->remoteOrder(status: 'refunded'), 200),
        ]);
        $this->expectException(WooCommerceTrackingConflictException::class);
        try {
            app(HttpWooCommerceTrackingGateway::class)->syncTracking(
                7001, 'usps', 'TEST-TRACK', '2026-10-29', [['id' => 1001, 'quantity' => 1]]
            );
        } finally {
            Http::assertNotSent(fn (Request $request): bool => $request->method() === 'PUT');
        }
    }

    public function test_terminal_statuses_are_never_overwritten_by_tracking_sync(): void
    {
        foreach (['refunded', 'cancelled', 'failed', 'on-hold'] as $terminal) {
            Http::fake([
                'https://shop.test/wp-json/wc/v3/orders/7001' => Http::response(
                    $this->remoteOrder(status: $terminal), 200
                ),
            ]);
            try {
                app(HttpWooCommerceTrackingGateway::class)->syncOrderStatus(7001, 'completed');
                $this->fail('Terminal Woo status was not protected: '.$terminal);
            } catch (WooCommerceOrderStatusUnsupportedException) {
                Http::assertNotSent(fn (Request $request): bool => $request->method() === 'PUT');
            }
        }
    }

    public function test_inspect_status_reads_current_woo_order_without_writing(): void
    {
        Http::fake([
            'https://shop.test/wp-json/wc/v3/orders/7001' => Http::response($this->remoteOrder(status: 'processing'), 200),
        ]);
        $this->assertSame('processing', app(HttpWooCommerceTrackingGateway::class)->inspectOrderStatus(7001));
        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'PUT');
    }

    public function test_legacy_outbound_slug_is_canonicalized_before_write(): void
    {
        Http::fake([
            'https://shop.test/wp-json/wc/v3/orders/7001' => Http::sequence()
                ->push($this->remoteOrder(status: 'completed'), 200)
                ->push(['id' => 7001], 200)
                ->push($this->remoteOrder(status: 'delivered'), 200),
            'https://shop.test/wp-json/wc/v3/orders/statuses' => Http::response([
                ['slug' => 'delivered', 'name' => 'Completed & Delivered'],
            ], 200),
        ]);
        $result = app(HttpWooCommerceTrackingGateway::class)->syncOrderStatus(7001, 'completed-delivered');
        $this->assertSame(['written' => true, 'verified' => true, 'status' => 'delivered'], $result);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT'
            && ($request->data()['status'] ?? null) === 'delivered');
    }

    public static function deliveredStateCases(): array
    {
        return [
            ['delivered', 'processing'], ['delivered', 'completed'],
            ['completed-delivered', 'delivered'], ['completed-deliver', 'delivered'],
            ['completed-delivered', 'processing'], ['completed-deliver', 'completed'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('deliveredStateCases')]
    public function test_delivered_states_never_downgrade_or_automigrate(string $current, string $target): void
    {
        Http::fake([
            'https://shop.test/wp-json/wc/v3/orders/7001' => Http::response(
                $this->remoteOrder(status: $current), 200
            ),
        ]);
        try {
            app(HttpWooCommerceTrackingGateway::class)->syncOrderStatus(7001, $target);
            self::fail('Delivered state was not protected: '.$current.' -> '.$target);
        } catch (WooCommerceOrderStatusUnsupportedException) {
            Http::assertNotSent(fn (Request $request): bool => $request->method() === 'PUT');
        }
    }

    public function test_unregistered_custom_order_status_fails_closed_before_write(): void
    {
        Http::fake([
            'https://shop.test/wp-json/wc/v3/orders/7001' => Http::response($this->remoteOrder(status: 'completed'), 200),
            'https://shop.test/wp-json/wc/v3/orders/statuses' => Http::response([
                ['slug' => 'processing', 'name' => 'Processing'],
                ['slug' => 'completed', 'name' => 'Completed'],
            ], 200),
        ]);

        $this->expectException(WooCommerceOrderStatusUnsupportedException::class);
        $this->expectExceptionMessage('is not registered');

        try {
            app(HttpWooCommerceTrackingGateway::class)->syncOrderStatus(7001, 'completed-delivered');
        } finally {
            Http::assertNotSent(fn (Request $request): bool => $request->method() === 'PUT');
        }
    }

    private function remoteOrder(array $trackings = [], string $status = 'processing'): array
    {
        $meta = [];
        if ($trackings !== []) {
            $meta = [
                ['id' => 501, 'key' => '_aftership_tracking_items', 'value' => $trackings],
                ['id' => 502, 'key' => '_aftership_tracking_number', 'value' => $trackings[0]['tracking_number']],
                ['id' => 503, 'key' => '_aftership_tracking_provider_name', 'value' => $trackings[0]['slug']],
            ];
        }

        return [
            'id' => 7001,
            'status' => $status,
            'line_items' => [
                ['id' => 1001, 'name' => 'Camera', 'product_id' => 501, 'quantity' => 1, 'sku' => 'CAMERA', 'total' => '10.00'],
                ['id' => 1002, 'name' => 'Fatima App - Black', 'product_id' => 502, 'quantity' => 1, 'sku' => 'FATIMA-BLK', 'total' => '20.00'],
            ],
            'meta_data' => $meta,
        ];
    }

    private function tracking(string $provider, string $tracking, array $lineIds): array
    {
        return [
            'slug' => $provider,
            'tracking_number' => $tracking,
            'tracking_id' => md5($provider.'-'.$tracking),
            'additional_fields' => [
                'account_number' => '', 'key' => '', 'postal_code' => '', 'ship_date' => '2026-09-15',
                'destination_country' => '', 'state' => '',
            ],
            'line_items' => collect($lineIds)->map(fn (int $id): array => ['id' => $id, 'quantity' => 1])->values()->all(),
            'metrics' => ['created_at' => '2026-09-15T00:00:00Z', 'updated_at' => '2026-09-15T00:00:00Z'],
        ];
    }
}
