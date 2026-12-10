<?php

namespace App\Modules\Shell\Application;

final class WooApiCircuitOpen extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('WooCommerce API authentication protection active.');
    }
}
