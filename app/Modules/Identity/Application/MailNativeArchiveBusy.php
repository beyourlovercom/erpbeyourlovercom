<?php

namespace App\Modules\Identity\Application;

use Symfony\Component\HttpKernel\Exception\HttpException;

final class MailNativeArchiveBusy extends HttpException
{
    public function __construct()
    {
        parent::__construct(503);
    }
}
