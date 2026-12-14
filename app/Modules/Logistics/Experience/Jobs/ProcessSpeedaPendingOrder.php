<?php

namespace App\Modules\Logistics\Experience\Jobs;

use App\Modules\Logistics\Application\Domestic\SpeedaPendingDispatch;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

final class ProcessSpeedaPendingOrder implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 100;

    public int $uniqueFor = 900;

    public function __construct(public readonly int $orderId, public readonly string $fingerprint, public readonly ?int $actorId) {}

    public function uniqueId(): string
    {
        return 'speeda:'.$this->orderId;
    }

    public function handle(SpeedaPendingDispatch $dispatch): void
    {
        try {
            $result = $dispatch->process($this->orderId, $this->fingerprint, $this->actorId);
            Log::info('speeda.pending.result', ['order_id' => $this->orderId, 'status' => $result['status']]);
        } catch (\Throwable $e) {
            // No provider body, PII or credentials in logs or automatic retries.
            Log::warning('speeda.pending.failed', ['order_id' => $this->orderId, 'exception' => get_class($e)]);
            $this->fail(new \RuntimeException('SPEEDA_PENDING_REQUIRES_REVIEW'));
        }
    }
}
