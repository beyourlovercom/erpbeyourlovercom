<?php

namespace App\Modules\Logistics\Experience\Controllers;

use App\Modules\Logistics\Application\AllocationCostReviewSettings;
use App\Modules\Logistics\Infrastructure\Models\FulfillmentAllocation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class AllocationCostReviewController
{
    public function index(Request $request, AllocationCostReviewSettings $settings): Response
    {
        $settings->assertAdministrator($request->user());
        $pending = FulfillmentAllocation::query()->where('status', AllocationCostReviewSettings::PENDING)
            ->with(['order:id,erp_order_id,external_order_number', 'submitter:id,name'])
            ->oldest('submitted_at')->paginate(50)->withQueryString();
        return Inertia::render('Logistics/AllocationCostReview', [
            'configuration' => $settings->current(),
            'integrationReady' => (bool) config('allocation_cost_review.integration_ready', false),
            'reviews' => $pending->through(fn (FulfillmentAllocation $row): array => [
                'id' => $row->id, 'order_id' => $row->order_id,
                'order_number' => $row->order?->external_order_number ?: $row->order?->erp_order_id,
                'submitter' => $row->submitter?->name,
                'submitted_at' => $row->submitted_at?->timezone('Asia/Shanghai')->format('Y-m-d H:i:s'),
                'review' => $row->plan_snapshot['cost_review'] ?? null,
                'cost' => $row->plan_snapshot['cost_confirmation'] ?? null,
            ]),
        ]);
    }

    public function alternatives(Request $request, \App\Modules\Orders\Infrastructure\Models\Order $order, \App\Modules\Logistics\Application\FulfillmentAllocationSubmissionService $service, AllocationCostReviewSettings $settings): JsonResponse
    {
        $settings->assertAdministrator($request->user());
        $data = $request->validate(['fingerprint'=>['required','string','size:64']]);
        return response()->json($service->costReviewAlternatives($order,$request->user(),$data['fingerprint']));
    }

    public function decide(Request $request, \App\Modules\Orders\Infrastructure\Models\Order $order, \App\Modules\Logistics\Application\FulfillmentAllocationSubmissionService $service, AllocationCostReviewSettings $settings): JsonResponse
    {
        $settings->assertAdministrator($request->user());
        $data = $request->validate([
            'decision' => ['required', 'in:approve,reject'],
            'note' => ['required', 'string', 'max:1000'],
            'fingerprint' => ['required', 'string', 'size:64'],
            'actual_usd' => ['nullable', 'numeric', 'min:0', 'max:999999', 'decimal:0,2'],
        ]);
        $row = $service->decideCostReview($order, $request->user(), $data['decision'], $data['note'], $data['fingerprint'], isset($data['actual_usd']) ? (float) $data['actual_usd'] : null);
        return response()->json(['status' => $row->status]);
    }

    public function update(Request $request, AllocationCostReviewSettings $settings): JsonResponse
    {
        $settings->assertAdministrator($request->user());
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'threshold_usd' => ['required', 'numeric', 'min:0', 'max:999999', 'decimal:0,2'],
            'expected_revision' => ['required', 'integer', 'min:0'],
            'return_pending' => ['sometimes', 'boolean'],
        ]);
        return response()->json($settings->update($request->user(), (bool) $data['enabled'],
            (float) $data['threshold_usd'], (int) $data['expected_revision'], (bool) ($data['return_pending'] ?? false)));
    }
}
