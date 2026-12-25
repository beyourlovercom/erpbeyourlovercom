<?php
namespace App\Modules\Products\Application\Contracts;
interface WooCommerceReviewReader {
    /** Read only, one bounded product page. */
    public function reviewsForProduct(int $remoteProductId, int $page = 1): array;
    public function syncReviewEvidence(int $remoteReviewId,array $evidence): array;
    public function publishSourceReview(array $payload):array;
    public function reviewOperationReceipt(string $operationId): array;
    public function trashReview(int $remoteReviewId,array $payload):array;
    public function restoreReview(int $remoteReviewId,array $payload):array;
}
