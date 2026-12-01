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
        $search = mb_substr(trim((string) $request->query('search','')),0,100);
        $perPage = (int) $request->query('per_page',50);
        $perPage = in_array($perPage,[20,50,100],true) ? $perPage : 50;
        $base = FulfillmentAllocation::query()->where('status',AllocationCostReviewSettings::PENDING);
        $pendingTotal = (clone $base)->count();
        if ($search !== '') {
            $term = '%'.addcslashes($search,'%_\\').'%';
            $base->whereHas('order',fn($q)=>$q->where(fn($q)=>$q->where('erp_order_id','like',$term)
                ->orWhere('external_order_number','like',$term)));
        }
        $pending = $base->with(['order:id,erp_order_id,external_order_number,fulfillment_parent_id','submitter:id,name'])
            ->oldest('submitted_at')->orderBy('id')->paginate($perPage)->withQueryString();
        return Inertia::render('Logistics/AllocationCostReview', [
            'configuration' => $settings->current(),
            'search'=>$search,'pendingTotal'=>$pendingTotal,
            'navigationCounts' => fn () => app(LogisticsController::class)->allocationNavigationCounts(),
            'returnedChildren' => FulfillmentAllocation::query()->where('status',AllocationCostReviewSettings::CHILD_RETURNED)->count(),
            'integrationReady' => (bool) config('allocation_cost_review.integration_ready', false),
            'reviews' => $pending->through(fn (FulfillmentAllocation $row): array => [
                'id' => $row->id, 'order_id' => $row->order_id,
                'order_number' => $row->order?->external_order_number ?: $row->order?->erp_order_id,
                'decision_source'=>$row->decision_source,
                'parent_order_id'=>$row->order?->fulfillment_parent_id,
                'submitter' => $row->submitter?->name ?? ($row->decision_source==='automatic'?'系统自动分仓':null),
                'submitted_at' => $row->submitted_at?->timezone('Asia/Shanghai')->format('Y-m-d H:i:s'),
                'review' => $row->plan_snapshot['cost_review'] ?? null,
                'cost' => $row->plan_snapshot['cost_confirmation'] ?? null,
            ]),
        ]);
    }

    public function context(Request $request, \App\Modules\Orders\Infrastructure\Models\Order $order, AllocationCostReviewSettings $settings, LogisticsController $logistics): JsonResponse
    {
        $allocation=$this->pendingReview($request,$order,$settings);
        return response()->json($logistics->costReviewContext($order,$allocation));
    }

    public function ratePreview(Request $request, \App\Modules\Orders\Infrastructure\Models\Order $order, AllocationCostReviewSettings $settings, \App\Modules\Logistics\Application\AllocationRatePreviewService $service): JsonResponse
    {
        $this->pendingReview($request,$order,$settings);
        $data=$request->validate(['confirmed_scope'=>'nullable|string|max:192']);
        return response()->json($service->preview($order,$data['confirmed_scope']??null));
    }

    private function pendingReview(Request $request, \App\Modules\Orders\Infrastructure\Models\Order $order, AllocationCostReviewSettings $settings): FulfillmentAllocation
    {
        $settings->assertAdministrator($request->user());
        $data=$request->validate(['fingerprint'=>['required','string','size:64']]);
        $allocation=$order->fulfillmentAllocation()->first();
        abort_unless($allocation?->status === AllocationCostReviewSettings::PENDING
            && hash_equals((string)($allocation->plan_snapshot['cost_review']['fingerprint'] ?? ''),$data['fingerprint']),409,'审核方案已变化，请刷新。');
        return $allocation;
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
