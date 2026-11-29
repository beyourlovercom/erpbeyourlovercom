<?php

namespace App\Modules\Kol\Application\Contracts;

use App\Modules\Kol\Application\AffiliateWp\ConnectorResponse;

interface WooEmailManagementGateway
{
    public function manageWooEmail(array $payload): ConnectorResponse;
}
