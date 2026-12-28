<?php

namespace App\Modules\Logistics\Experience\Jobs;

use App\Modules\Logistics\Application\AllocationReviewBatch;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class ProcessAllocationReviewBatch implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 90;

    public int $timeout = 70;

    public int $tries = 3;

    public function __construct(public readonly string $batchId) {}

    public function uniqueId(): string
    {
        return $this->batchId;
    }

    public function handle(AllocationReviewBatch $service): void
    {
        // Periodic durable recovery resumes any remainder; no worker-side blind replay.
        if ($service->work($this->batchId)) {
            self::dispatch($this->batchId)->delay(now()->addSeconds(3));
        }
    }
}
