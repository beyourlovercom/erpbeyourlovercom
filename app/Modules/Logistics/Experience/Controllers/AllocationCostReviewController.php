<?php

namespace App\Modules\Logistics\Experience\Controllers;

use App\Modules\Logistics\Application\AllocationCostReviewSettings;
use App\Modules\Logistics\Infrastructure\Models\FulfillmentAllocation;
use App\Modules\Logistics\Application\WarehouseSkuPresentation;
use App\Modules\Orders\Application\DomesticReviewAmountResolver;
use App\Modules\Orders\Application\OrderContactProjection;
use App\Modules\Orders\Application\OrderFieldRegistry;
use App\Modules\Products\Application\ProductOrderItemMetadata;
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
        $pending = $base->with(['order','submitter:id,name'])
            ->oldest('submitted_at')->orderBy('id')->paginate($perPage)->withQueryString();
        $orders = $pending->getCollection()->pluck('order')->filter()->values();
        $canViewOrders = $request->user()->can('orders.view');
        $metadata = app(ProductOrderItemMetadata::class);
        $contacts = app(OrderContactProjection::class);
        $fallback = [];
        if ($canViewOrders) {
            // Only the current administrator-scoped page, never arbitrary client IDs.
            (new \Illuminate\Database\Eloquent\Collection($orders->all()))->loadMissing(['address','items.product','financials','shipment.warehouse','fulfillmentParent.financials']);
            $contacts->prime($orders);
            $fallback = $metadata->fallbackProductsForOrders($orders);
        }
        return Inertia::render('Logistics/AllocationCostReview', [
            'orderFields' => fn () => app(OrderFieldRegistry::class)->forPage($request, $orders, 'grid.logistics.allocation-cost-review.v1'),
            'configuration' => $settings->current(),
            'activeBatch' => fn () => app(\App\Modules\Logistics\Application\AllocationReviewBatch::class)->latestPending($request->user()),
            'batchActorScope' => (string)$request->user()->getAuthIdentifier(),
            'search'=>$search,'pendingTotal'=>$pendingTotal,
            'returnedChildren' => FulfillmentAllocation::query()->where('status',AllocationCostReviewSettings::CHILD_RETURNED)->count(),
            'integrationReady' => (bool) config('allocation_cost_review.integration_ready', false),
            'reviews' => $pending->through(fn (FulfillmentAllocation $row): array => [
                'id' => $row->id, 'order_id' => $row->order_id,
                'order_number' => $row->order?->erp_order_id,
                ...($canViewOrders && $row->order ? $this->orderListFields($row->order, $metadata, $fallback, $contacts) : []),
                'decision_source'=>$row->decision_source,
                'parent_order_id'=>$row->order?->fulfillment_parent_id,
                'submitter' => $row->submitter?->name ?? ($row->decision_source==='automatic'?'系统自动分仓':null),
                'submitted_at' => $row->submitted_at?->timezone('Asia/Shanghai')->format('Y-m-d H:i:s'),
                'review' => $row->plan_snapshot['cost_review'] ?? null,
                'cost' => $row->plan_snapshot['cost_confirmation'] ?? null,
            ]),
        ]);
    }

    /** Existing order list semantics; read-only and separate from immutable review evidence. */
    private function orderListFields(\App\Modules\Orders\Infrastructure\Models\Order $order, ProductOrderItemMetadata $metadata, array $fallback, OrderContactProjection $contacts): array
    {
        $amount = app(DomesticReviewAmountResolver::class)->resolve($order);
        return [
            'original_number' => $order->external_order_number,
            'order_date' => $order->order_date?->toDateString(),
            'order_kind' => $order->order_kind?->value,
            'source_type' => $order->source_type?->value,
            'sku' => $order->items->map(fn ($item) => WarehouseSkuPresentation::sku($item))->filter()->implode(' / '),
            'material_full_name' => $order->items->map(fn ($item) => WarehouseSkuPresentation::compactMaterialName($metadata->productForItem($item, $fallback)?->material_full_name))->filter()->implode('；'),
            'quantity' => $order->items->pluck('quantity')->implode(' / '),
            'amount' => $amount['amount'],
            'amount_currency' => $amount['currency'],
            'country' => $order->address?->country,
            'recipient' => $order->address?->recipient_name,
            'contact' => $contacts->for($order)['contact_user_name'] ?? null,
        ];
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
            'decision' => ['required', 'in:approve,reject,preview,revalidate'],
            'note' => ['required_if:decision,reject', 'nullable', 'string', 'max:1000'],
            'fingerprint' => ['required', 'string', 'size:64'],
            'refresh_token' => ['nullable','regex:/^[a-f0-9]{64}$/D'],
            'actual_usd' => ['nullable', 'numeric', 'min:0', 'max:999999', 'decimal:0,2'],
            'warehouse_changes' => ['nullable', 'array', 'max:500'],
            'warehouse_changes.*.order_item_id' => ['required','integer','distinct'],
            'warehouse_changes.*.source_code' => ['required','string','max:32'],
        ]);
        if ($data['decision'] === 'revalidate') return response()->json($service->previewManualReviewEvidence($order,$request->user(),$data['fingerprint']));
        if ($data['decision'] === 'preview') return response()->json($service->previewCostReviewWarehouse($order, $request->user(), $data['fingerprint'], $data['warehouse_changes'] ?? []));
        $row = $service->decideCostReview($order, $request->user(), $data['decision'], $data['note'] ?? '', $data['fingerprint'], isset($data['actual_usd']) ? (float) $data['actual_usd'] : null, $data['warehouse_changes'] ?? [], $data['refresh_token'] ?? null);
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
