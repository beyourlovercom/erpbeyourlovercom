<?php

namespace App\Modules\Logistics\Application;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class ManualBusinessRiskRequired extends HttpException
{
    public function __construct(public readonly array $warnings, public readonly string $confirmation)
    {
        parent::__construct(409, '请确认业务风险后继续执行。');
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'error_code' => 'MANUAL_BUSINESS_RISK_CONFIRMATION_REQUIRED',
            'warnings' => $this->warnings,
            'confirmation' => $this->confirmation,
        ], 409);
    }
}
