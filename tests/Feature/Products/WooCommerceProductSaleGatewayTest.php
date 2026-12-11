<?php

namespace Tests\Feature\Products;

use App\Modules\Products\Application\Contracts\WooCommerceProductSaleGateway;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class WooCommerceProductSaleGatewayTest extends TestCase
{
    public function test_exact_variation_write_uses_only_stock_status_and_get_readback(): void
    {
        config(['services.woocommerce.url'=>'https://woo.test', 'services.woocommerce.consumer_key'=>'test', 'services.woocommerce.consumer_secret'=>'test']);
        $url = 'https://woo.test/wp-json/wc/v3/products/10/variations/11';
        Http::preventStrayRequests();
        Http::fake([$url => Http::sequence()
            ->push(['id'=>11,'stock_status'=>'instock','stock_quantity'=>12])
            ->push(['id'=>11,'stock_status'=>'outofstock'])
            ->push(['id'=>11,'stock_status'=>'outofstock','stock_quantity'=>12])]);
        $result = app(WooCommerceProductSaleGateway::class)->markOutOfStock(10,11);
        $this->assertSame(['verified'=>true,'written'=>true], $result);
        Http::assertSent(fn (Request $r) => $r->method()==='PUT' && $r->url()===$url && $r->data()===['stock_status'=>'outofstock']);
        Http::assertSentCount(3);
    }

    public function test_gateway_fails_if_woo_stock_management_reverts_status(): void
    {
        config(['services.woocommerce.url'=>'https://woo.test','services.woocommerce.consumer_key'=>'test','services.woocommerce.consumer_secret'=>'test']);
        $url = 'https://woo.test/wp-json/wc/v3/products/10';
        Http::preventStrayRequests();
        Http::fake([$url => Http::sequence()->push(['id'=>10,'stock_status'=>'instock'])
            ->push(['id'=>10,'stock_status'=>'outofstock'])->push(['id'=>10,'stock_status'=>'instock'])]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('readback was not verified');
        app(WooCommerceProductSaleGateway::class)->markOutOfStock(10);
    }
}
