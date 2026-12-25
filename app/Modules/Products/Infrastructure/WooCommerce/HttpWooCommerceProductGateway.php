<?php

namespace App\Modules\Products\Infrastructure\WooCommerce;

use App\Modules\Products\Application\Contracts\WooCommerceProductGateway;
use App\Modules\Products\Application\Contracts\WooCommerceProductSaleGateway;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class HttpWooCommerceProductGateway implements WooCommerceProductGateway, WooCommerceProductSaleGateway, \App\Modules\Products\Application\Contracts\WooCommerceReviewReader
{
    public function descriptor(): array
    {
        return ['configured' => $this->configured(), 'url' => $this->baseUrl(), 'connection_key' => $this->connectionKey()];
    }

    public function probe(): array
    {
        $this->assertConfigured();
        $response = $this->client()->get($this->baseUrl().'/wp-json/wc/v3/products', ['per_page' => 1]);
        return ['ok' => $response->successful(), 'status' => $response->status()];
    }

    public function fetchProduct(int $remoteProductId): array
    {
        $this->assertConfigured();
        $payload = $this->client()->get($this->productUrl($remoteProductId))->throw()->json();
        if (! is_array($payload)) throw new RuntimeException('WooCommerce Product response is invalid.');
        return $payload;
    }

    public function products(int $page = 1, int $perPage = 100, ?string $modifiedAfter = null): array
    {
        $this->assertConfigured();
        $perPage = min(100, max(1, $perPage));
        $query = ['page' => max(1, $page), 'per_page' => $perPage, 'orderby' => 'modified', 'order' => 'asc'];
        if ($modifiedAfter !== null) $query['modified_after'] = $modifiedAfter;
        $response = $this->client()->get($this->baseUrl().'/wp-json/wc/v3/products', $query)->throw();
        $payload = $response->json();
        if (! is_array($payload)) throw new RuntimeException('WooCommerce Products response is invalid.');
        return array_values(array_filter($payload, 'is_array'));
    }

    /**
     * Exact identity is resolved by the caller from the canonical connection
     * and product/variation references. This adapter does not guess IDs.
     * Only the stock status is written; never change quantity, manage_stock,
     * backorders, prices, publish status or the SKU.
     */
    public function markOutOfStock(int $productId, ?int $variationId = null): array
    {
        $this->assertConfigured();
        if ($productId <= 0 || ($variationId !== null && $variationId <= 0)) {
            throw new RuntimeException('Invalid canonical Woo product identity.');
        }
        $url = $this->productUrl($productId).($variationId === null ? '' : '/variations/'.$variationId);
        $expectedId = $variationId ?? $productId;
        $before = $this->client()->get($url)->throw()->json();
        if (!is_array($before) || (int) ($before['id'] ?? 0) !== $expectedId) {
            throw new RuntimeException('Woo product identity readback mismatch.');
        }
        if (($before['stock_status'] ?? null) === 'outofstock') {
            return ['verified' => true, 'written' => false];
        }
        $this->client()->put($url, ['stock_status' => 'outofstock'])->throw();
        $after = $this->client()->get($url)->throw()->json();
        if (!is_array($after) || (int) ($after['id'] ?? 0) !== $expectedId
            || ($after['stock_status'] ?? null) !== 'outofstock') {
            throw new RuntimeException('Woo product Sold Out readback was not verified.');
        }
        return ['verified' => true, 'written' => true];
    }

    public function readSaleTarget(int $productId, ?int $variationId = null): array
    {
        $this->assertConfigured();
        if ($productId <= 0 || ($variationId !== null && $variationId <= 0)) {
            throw new RuntimeException('Invalid canonical Woo product identity.');
        }
        $url = $this->productUrl($productId).($variationId === null ? '' : '/variations/'.$variationId);
        $data = $this->client()->get($url)->throw()->json();
        if (!is_array($data) || (int) ($data['id'] ?? 0) !== ($variationId ?? $productId)
            || ($variationId !== null && isset($data['parent_id']) && (int) $data['parent_id'] !== $productId)) {
            throw new RuntimeException('Woo product identity readback mismatch.');
        }

        return $data;
    }

    public function setSaleStatus(int $productId, ?int $variationId, string $status): array
    {
        if (!in_array($status, ['instock', 'outofstock'], true)) {
            throw new RuntimeException('Unsupported product sale state.');
        }
        $before = $this->readSaleTarget($productId, $variationId);
        // Current production catalog is non-managed. Do not disable managed stock,
        // alter backorders or clear quantity to make a status write succeed.
        if (($before['manage_stock'] ?? null) !== false || ($before['backorders'] ?? null) !== 'no') {
            throw new RuntimeException('Woo stock ownership is not supported by this sale-state contract.');
        }
        if (($before['stock_status'] ?? null) === $status) {
            return ['verified' => true, 'written' => false];
        }
        $url = $this->productUrl($productId).($variationId === null ? '' : '/variations/'.$variationId);
        $this->client()->put($url, ['stock_status' => $status])->throw();
        $after = $this->readSaleTarget($productId, $variationId);
        if (($after['stock_status'] ?? null) !== $status) {
            throw new RuntimeException('Woo product sale state readback was not verified.');
        }

        return ['verified' => true, 'written' => true];
    }

    public function reviewsForProduct(int $remoteProductId, int $page=1): array
    {
        $this->assertConfigured();
        if ($remoteProductId < 1 || $page < 1 || $page > 500) throw new RuntimeException('Invalid review query.');
        $response=$this->client()->get($this->baseUrl().'/wp-json/wc/v3/products/reviews',['product'=>$remoteProductId,'page'=>$page,'per_page'=>100,'orderby'=>'id','order'=>'asc'])->throw()->json();
        if (!is_array($response) || !array_is_list($response)) throw new RuntimeException('WooCommerce review response invalid.');
        return $response;
    }

    public function syncReviewEvidence(int $remoteReviewId,array $evidence): array
    {
        $this->assertConfigured();
        if (!config('services.woocommerce.review_evidence_write',false) || $remoteReviewId<1) throw new RuntimeException('Review evidence writes disabled.');
        $response=$this->client()->put($this->baseUrl().'/wp-json/wc/v3/byl-review-evidence/'.$remoteReviewId,$evidence)->throw()->json();
        if (!is_array($response) || (int)($response['id']??0)!==$remoteReviewId || ($response['evidence_verified']??false)!==true) throw new RuntimeException('Review evidence readback failed.');
        foreach (['product_id','source_sha256','content_sha256','order_id'] as $field) {
            if (($response[$field]??null)!==$evidence[$field]) throw new RuntimeException('Review evidence readback mismatch.');
        }
        return $response;
    }

    public function publishSourceReview(array $payload): array
    {
        $this->assertConfigured();
        if(!config('services.woocommerce.review_publication_enabled',false))throw new RuntimeException('Review publication disabled.');
        $response=$this->client()->post($this->baseUrl().'/wp-json/wc/v3/byl-review-publication',$payload)->throw()->json();
        if(!is_array($response)||(int)($response['id']??0)<1||($response['status']??null)!=='approved'
            ||($response['source_key']??null)!==$payload['source_key']||($response['content_sha256']??null)!==$payload['content_sha256']
            ||($response['product_id']??null)!==$payload['product_id'])throw new RuntimeException('Publication readback mismatch.');
        return $response;
    }
    public function reviewOperationReceipt(string $operationId): array
    {
        $this->assertConfigured();
        if(!preg_match('/^[a-f0-9-]{36}$/D',$operationId))throw new RuntimeException('Invalid review operation identity');
        $result=$this->client()->get($this->baseUrl().'/wp-json/wc/v3/byl-review-operations/'.$operationId)->throw()->json();
        if(!is_array($result)||($result['operation_id']??null)!==$operationId)throw new RuntimeException('Review operation receipt unavailable');
        return $result;
    }
    public function trashReview(int $remoteReviewId,array $payload): array
    {
        $this->assertConfigured();
        if (!config('services.woocommerce.review_delete_enabled',false)||$remoteReviewId<1) throw new RuntimeException('Review deletion disabled.');
        $data=$this->client()->post($this->baseUrl().'/wp-json/wc/v3/byl-review-trash/'.$remoteReviewId,$payload)->throw()->json();
        if(!is_array($data)||(int)($data['id']??0)!==$remoteReviewId||($data['product_id']??null)!==$payload['product_id']||($data['content_sha256']??null)!==$payload['content_sha256']||($data['status']??null)!=='trash')throw new RuntimeException('Review deletion readback unverified.');
        return $data;
    }
    public function restoreReview(int $remoteReviewId,array $payload): array
    {
        $this->assertConfigured();
        if(!config('services.woocommerce.review_delete_enabled',false)||$remoteReviewId<1)throw new RuntimeException('Review restoration disabled.');
        $data=$this->client()->post($this->baseUrl().'/wp-json/wc/v3/byl-review-restore/'.$remoteReviewId,$payload)->throw()->json();
        if(!is_array($data)||(int)($data['id']??0)!==$remoteReviewId||($data['status']??null)!==$payload['expected_previous_status'])throw new RuntimeException('Review restoration readback unverified.');
        return $data;
    }
    private function client(): PendingRequest
    {
        return Http::acceptJson()->withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; BYL-ERP-WooCommerce-Inbound/1.0; +https://www.beyourlover.com/)'])->withBasicAuth((string) config('services.woocommerce.consumer_key'), (string) config('services.woocommerce.consumer_secret'))->timeout(max(1, (int) config('services.woocommerce.timeout', 15)));
    }
    private function assertConfigured(): void { if (! $this->configured()) throw new RuntimeException('WooCommerce connection is not configured.'); }
    private function configured(): bool { return $this->baseUrl() !== '' && trim((string) config('services.woocommerce.consumer_key')) !== '' && trim((string) config('services.woocommerce.consumer_secret')) !== ''; }
    private function baseUrl(): string { return rtrim(trim((string) config('services.woocommerce.url')), '/'); }
    private function connectionKey(): string { return trim((string) config('services.woocommerce.connection_key', 'beyourlover.com')) ?: 'beyourlover.com'; }
    private function productUrl(int $id): string { return $this->baseUrl().'/wp-json/wc/v3/products/'.$id; }
}
