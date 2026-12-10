<?php

namespace Tests\Feature\Settings;

use App\Modules\Shell\Application\WooApiCircuit;
use App\Modules\Shell\Application\WooApiCircuitOpen;
use GuzzleHttp\Psr7\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class WooApiCircuitTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['api_protection.test_enforce'=>true,'services.woocommerce.url'=>'https://shop.test','services.woocommerce.connection_key'=>'synthetic']);
    }

    public function test_three_authentication_failures_pause_and_read_recovery_does_not_clear_write_hold(): void
    {
        $c=app(WooApiCircuit::class);
        $c->observe(false,401);$c->observe(false,401);
        self::assertFalse($c->paused());
        $c->observe(false,401);
        self::assertTrue($c->paused());
        $c->observe(false,200);
        self::assertFalse($c->paused());
        for($i=0;$i<3;$i++)$c->observe(true,403,'woocommerce_rest_cannot_edit');
        self::assertTrue($c->state()['write_paused']);
        $c->observe(false,200);
        self::assertTrue($c->paused());
    }

    public function test_only_one_actual_order_write_trial_is_permitted_after_read_probe(): void
    {
        $c=app(WooApiCircuit::class);
        for($i=0;$i<3;$i++)$c->observe(true,401);
        $c->observe(false,200);
        $this->travel(6)->minutes();
        $c->offerWriteTrial();
        self::assertFalse($c->paused());
        Http::fake(['https://shop.test/*'=>Http::response([],401)]);
        Http::put('https://shop.test/wp-json/wc/v3/orders/1',['status'=>'completed']);
        self::assertTrue($c->paused());
        $this->expectException(WooApiCircuitOpen::class);
        Http::put('https://shop.test/wp-json/wc/v3/orders/2',['status'=>'completed']);
    }

    public function test_middleware_is_exact_origin_and_path_scoped(): void
    {
        $c=app(WooApiCircuit::class);
        self::assertTrue($c->matches(new Request('GET','https://shop.test/wp-json/wc/v3/orders')));
        self::assertFalse($c->matches(new Request('GET','https://other.test/wp-json/wc/v3/orders')));
        self::assertFalse($c->matches(new Request('GET','https://shop.test/wp-json/andy/v1/health')));
        $c->observe(false,445);$c->observe(false,403,'other');
        self::assertFalse($c->paused());
        Http::fake(['https://shop.test/*'=>Http::response([],401)]);
        for($i=0;$i<3;$i++) Http::get('https://shop.test/wp-json/wc/v3/orders');
        self::assertTrue($c->paused());
        $this->expectException(WooApiCircuitOpen::class);
        Http::put('https://shop.test/wp-json/wc/v3/orders/1',['status'=>'completed']);
    }
}
