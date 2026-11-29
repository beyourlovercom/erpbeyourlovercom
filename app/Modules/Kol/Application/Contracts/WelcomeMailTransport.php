<?php

namespace App\Modules\Kol\Application\Contracts;

use App\Modules\Kol\Application\AffiliateWp\ConnectorResponse;

interface WelcomeMailTransport
{
    public function sendQueuedWelcome(#[\SensitiveParameter] array $payload, string $idempotencyKey): ConnectorResponse;
}
