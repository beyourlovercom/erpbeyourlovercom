<?php

namespace App\Modules\Logistics\Experience\Controllers;

use App\Modules\Logistics\Application\AllocationReviewBatch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AllocationReviewBatchController
{
    public function store(Request $request, AllocationReviewBatch $service): JsonResponse
    {
        $data = $request->validate([
            'id' => ['required', 'uuid'], 'decision' => ['required', 'in:approve,reject'], 'note' => ['nullable', 'required_if:decision,reject', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.order_id' => ['required', 'integer', 'min:1', 'distinct'],
            'items.*.allocation_id' => ['required', 'integer', 'min:1', 'distinct'],
            'items.*.fingerprint' => ['required', 'regex:/^[a-f0-9]{64}$/D'],
        ]);

        return response()->json($service->admit($request->user(), $data['id'], $data['decision'], $data['note'] ?? '', $data['items']), 202);
    }

    public function show(Request $request, string $id, AllocationReviewBatch $service): JsonResponse
    {
        return response()->json($service->status($request->user(), $id));
    }

    public function latest(Request $request, AllocationReviewBatch $service): JsonResponse
    {
        return response()->json(['batch' => $service->latestPending($request->user())]);
    }
}
