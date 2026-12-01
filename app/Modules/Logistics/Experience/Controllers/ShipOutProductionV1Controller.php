<?php

namespace App\Modules\Logistics\Experience\Controllers;

use App\Modules\Logistics\Application\ShipOut\ShipOutFailureReason;
use App\Modules\Logistics\Application\ShipOut\ShipOutProductionCanaryDispatchService;
use App\Modules\Logistics\Application\ShipOut\ShipOutProductionDispatchState;
use App\Modules\Logistics\Application\ShipOut\ShipOutProductionOmsReadbackService;
use App\Modules\Logistics\Application\ShipOut\ShipOutProductionV1OperatorAccess;
use App\Modules\Logistics\Application\ShipOut\ShipOutRetryDispatchService;
use App\Modules\Logistics\Application\ShipOut\ShipOutRetryPreparation;
use App\Modules\Logistics\Infrastructure\ShipOut\ShipOutProductionReadOnlyGateway;
use App\Modules\Orders\Infrastructure\Models\Order;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Production V1: Dede-reviewed order workflow, isolated from ShipOut Sandbox.
 * All real actions remain OFF until a separately approved operational cutover.
 * Never exposes recipient addresses, tokens or raw provider error responses.
 */
final class ShipOutProductionV1Controller
{
    public function preflight(Order $order, ShipOutProductionCanaryDispatchService $dispatch): JsonResponse
    {
        $this->guardWarehouse($order);
        if (! $this->readEnabled()) {
            return $this->blocked('SHIPOUT_V1_READ_DISABLED', 423);
        }
        $date = now('America/Los_Angeles')->addDay()->format('Y-m-d');
        try {
            $summary = $dispatch->previewApproved((int) $order->id, $date);

            return response()->json([
                'order_id' => $summary['order_id'],
                'ship_date' => $date,
                'shipping_mode' => $summary['shipping_mode'],
                'order_no' => $summary['order_no'],
                'warehouse_id' => $summary['warehouse_id'],
                'items' => $summary['items'],
                'blockers' => $summary['ready'] ? [] : [$summary['history_risk']['code'] ?? 'SHIPOUT_R9_HISTORY_UNVERIFIED'],
                'history_risk' => $summary['history_risk'],
                'ready' => $summary['ready'],
                'payload_hash' => $summary['payload_hash'],
                'already_attempted' => false,
                'production' => true,
                'mutated' => false,
            ])->header('Cache-Control', 'no-store, private');
        } catch (\Throwable $error) {
            return $this->blocked($error instanceof RuntimeException
                ? $error->getMessage() : 'SHIPOUT_V1_PREFLIGHT_BLOCKED');
        }
    }

    public function send(
        Order $order,
        Request $request,
        ShipOutProductionCanaryDispatchService $dispatch,
        ShipOutProductionV1OperatorAccess $operatorAccess,
    ): JsonResponse {
        $this->guardWarehouse($order);
        if (! $this->dispatchEnabled()) {
            return $this->blocked('SHIPOUT_V1_DISPATCH_DISABLED', 423);
        }
        if (! $operatorAccess->allows($request->user())) {
            return $this->blocked('SHIPOUT_V1_OPERATOR_DENIED', 403);
        }
        $minOrderId = (int) config('shipout.production_v1_min_order_id', 0);
        if ($minOrderId < 1 || (int) $order->id < $minOrderId) {
            return $this->blocked('SHIPOUT_V1_OLD_ORDER_EXCLUDED', 409);
        }
        $data = $request->validate([
            'ship_date' => ['required', 'date_format:Y-m-d'],
            'shipping_mode' => ['required', 'in:9'],
            'payload_hash' => ['required', 'string', 'regex:/^[0-9a-f]{64}$/D'],
            'confirmation' => ['required', 'string', 'max:90'],
        ]);
        if (! hash_equals('SUBMIT_SHIPOUT_ORDER_'.$order->id, $data['confirmation'])) {
            return $this->blocked('SHIPOUT_V1_CONFIRMATION_MISMATCH', 422);
        }
        try {
            $result = $dispatch->dispatchApprovedOrder(
                (int) $order->id, $data['ship_date'], $data['payload_hash'],
                $data['confirmation'],
            );

            return response()->json([
                'order_id' => (int) $order->id,
                'status' => $result['status'],
                'provider_order_id' => $result['provider_order_id'],
                'result_code' => $result['result_code'],
                'erp_shipment_unchanged' => true,
                'woo_unchanged' => true,
                'tracking_apply' => false,
            ])->header('Cache-Control', 'no-store, private');
        } catch (\Throwable $error) {
            return $this->blocked($error instanceof RuntimeException
                ? $error->getMessage() : 'SHIPOUT_V1_SUBMISSION_OUTCOME_UNKNOWN');
        }
    }

    /** Explicit manual takeover; never reset business allocation or create an OMS. */
    public function prepareCancelledRetry(Order $order, Request $request,
        ShipOutProductionReadOnlyGateway $gateway,
        ShipOutProductionV1OperatorAccess $operatorAccess): JsonResponse
    {
        $this->guardWarehouse($order);
        abort_unless($operatorAccess->allows($request->user()), 403, '当前账号无 MorePlus 操作权限。');
        $data = $request->validate(['confirmed' => ['required', 'accepted'], 'provider_order_id' => ['required', 'string', 'max:128']]);
        abort_unless($this->readEnabled(), 423, '正式仓库查询未启用。');
        $order->loadMissing('shipment');
        // Do not reset a split family and accidentally reissue a healthy sibling.
        abort_if($order->originalFulfillmentChildren()->exists(), 409,
            '拆分母单不能接管履约，请处理实际子单。');
        abort_unless($order->shipment?->shipment_status === 'pending'
            && blank($order->shipment?->tracking_number) && $order->shipment?->shipped_at === null
            && ! $order->shipmentAttempts()->where(fn ($q) => $q->whereNotNull('shipped_at')
                ->orWhereNotNull('tracking_number')->orWhereIn('shipment_status', ['shipped', 'completed']))->exists(),
            409, 'ERP 已存在物流或出库证据，不能直接准备重推。');
        $attempt = DB::table('shipout_dispatch_attempts')->where('active_slot', 1)
            ->where('order_id', $order->id)->where('status', 'acknowledged')
            ->where('provider_warehouse_id', ShipOutProductionDispatchState::MOREPLUS_PROVIDER_WAREHOUSE_ID)->first();
        abort_unless($attempt && (string) $attempt->provider_order_id === $data['provider_order_id'], 409, '原 OMS 单号不一致，请刷新核对。');
        $revision = (int) $order->workflow_revision;
        $warehouseId = (int) $order->shipment->warehouse_id;
        try {
            $gateway->assertCancelledUnshipped((string) $attempt->provider_warehouse_id,
                (string) $attempt->provider_order_id, (string) $attempt->order_no);
        } catch (RuntimeException $error) {
            return $this->blocked($error->getMessage());
        }

        return DB::transaction(function () use ($order, $attempt, $revision, $warehouseId, $request) {
            $locked = Order::query()->eligibleForOperations()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            abort_unless((int) $locked->workflow_revision === $revision
                && $locked->order_status?->value === 'pending_shipment'
                && ! $locked->originalFulfillmentChildren()->exists(), 409, '订单状态已变化，请刷新核对。');
            $shipment = $locked->shipment()->lockForUpdate()->firstOrFail();
            abort_unless((int) $shipment->warehouse_id === $warehouseId
                && $shipment->shipment_status === 'pending'
                && blank($shipment->tracking_number) && $shipment->shipped_at === null
                && ! $locked->shipmentAttempts()->where(fn ($q) => $q->whereNotNull('shipped_at')
                    ->orWhereNotNull('tracking_number')->orWhereIn('shipment_status', ['shipped', 'completed']))->exists(),
                409, '履约状态已变化，请核对实际出库记录。');
            $current = DB::table('shipout_dispatch_attempts')->where('order_id', $locked->id)->where('active_slot', 1)->lockForUpdate()->first();
            abort_unless($current && (int) $current->id === (int) $attempt->id
                && $current->status === 'acknowledged'
                && (string) $current->provider_order_id === (string) $attempt->provider_order_id,
                409, 'OMS 流水已变化，请刷新核对。');
            // Existing immutable attempt blocks all automatic CREATE paths.
            // Keep its history and allocation intact; the marker records operator takeover.
            $locked->operationalMarkers()->firstOrCreate(['marker' => 'warehouse_manual_takeover'], [
                'marked_by' => $request->user()->getAuthIdentifier(), 'marked_at' => now(),
            ]);

            return response()->json(['status' => 'manual_takeover', 'order_id' => (int) $locked->id,
                'provider_post' => false, 'message' => '原订单及分仓保留；请在仓库后台人工处理，核实真实出库后录入物流单号。']);
        });
    }

    /** R2 reference reservation only. No second provider POST is exposed. */
    public function prepareRetryReference(Order $order, Request $request,
        ShipOutRetryPreparation $preparation,
        ShipOutProductionV1OperatorAccess $operatorAccess): JsonResponse
    {
        $this->guardWarehouse($order);
        abort_unless($operatorAccess->allows($request->user()), 403);
        abort_unless($this->readEnabled(), 423, '正式仓库查询未启用。');
        $data = $request->validate(['confirmed' => ['required', 'accepted'],
            'provider_order_id' => ['required', 'string', 'max:128'], 'expected_workflow_revision' => ['required', 'integer', 'min:0']]);
        try {
            return response()->json($preparation->prepare($order, $data['provider_order_id'], $request->user(), (int) $data['expected_workflow_revision']));
        } catch (RuntimeException $error) {
            return $this->blocked($error->getMessage());
        }
    }

    public function retryPreview(Order $order, Request $request, ShipOutRetryDispatchService $retry): JsonResponse
    {
        $this->guardWarehouse($order);
        $data = $request->validate(['provider_order_id' => ['required', 'string', 'max:128'],
            'expected_workflow_revision' => ['required', 'integer', 'min:0'], 'ship_date' => ['nullable', 'date_format:Y-m-d']]);
        try {
            return response()->json($retry->preview($order, $data['provider_order_id'], (int) $data['expected_workflow_revision'],
                $data['ship_date'] ?? now('America/Los_Angeles')->addDay()->format('Y-m-d'), $request->user()))->header('Cache-Control', 'no-store, private');
        } catch (RuntimeException $error) {
            return $this->blocked($error->getMessage());
        }
    }

    public function retrySend(Order $order, Request $request, ShipOutRetryDispatchService $retry): JsonResponse
    {
        $this->guardWarehouse($order);
        $data = $request->validate(['provider_order_id' => ['required', 'string', 'max:128'],
            'expected_workflow_revision' => ['required', 'integer', 'min:0'], 'ship_date' => ['required', 'date_format:Y-m-d'],
            'prior_attempt_id' => ['required', 'integer', 'min:1'], 'payload_hash' => ['required', 'string', 'regex:/^[0-9a-f]{64}$/D'],
            'confirmation' => ['required', 'string', 'max:100']]);
        try {
            return response()->json($retry->dispatch($order, $data['provider_order_id'], (int) $data['expected_workflow_revision'],
                $data['ship_date'], (int) $data['prior_attempt_id'], $data['payload_hash'], $data['confirmation'], $request->user()))
                ->header('Cache-Control', 'no-store, private');
        } catch (RuntimeException $error) {
            return $this->blocked($error->getMessage());
        }
    }

    public function status(Order $order, ShipOutProductionOmsReadbackService $reconcile): JsonResponse
    {
        $this->guardWarehouse($order);
        if (! $this->readEnabled()) {
            return $this->blocked('SHIPOUT_V1_READ_DISABLED', 423);
        }
        try {
            $result = $reconcile->inspectAndRecord((int) $order->id);

            return response()->json($result + [
                'read_only' => true,
                'erp_shipment_unchanged' => true,
                'woo_unchanged' => true,
            ])->header('Cache-Control', 'no-store, private');
        } catch (\Throwable $error) {
            return $this->blocked($error instanceof RuntimeException
                ? $error->getMessage() : 'SHIPOUT_V1_STATUS_UNAVAILABLE');
        }
    }

    private function readEnabled(): bool
    {
        return app()->environment('production')
            && (bool) config('shipout.production_read_enabled', false)
            && (bool) config('shipout.production_v1_read_enabled', false);
    }

    private function dispatchEnabled(): bool
    {
        return $this->readEnabled()
            && (bool) config('shipout.production_dispatch_enabled', false)
            && (bool) config('shipout.production_v1_dispatch_enabled', false)
            && (bool) config('shipout.production_v1_owner_approved', false);
    }

    private function guardWarehouse(Order $order): void
    {
        $order->loadMissing('shipment.warehouse');
        abort_unless(strcasecmp(
            trim((string) ($order->shipment?->warehouse?->code ?? '')), 'US-LA'
        ) === 0, 404);
    }

    private function blocked(string $reason, int $status = 409): JsonResponse
    {
        // Never emit arbitrary raw provider details or customer data.
        $known = [
            'SHIPOUT_V1_READ_DISABLED',
            'SHIPOUT_V1_DISPATCH_DISABLED',
            'SHIPOUT_V1_CONFIRMATION_MISMATCH',
            'SHIPOUT_V1_OPERATOR_DENIED',
            'SHIPOUT_V1_SUBMISSION_RATE_LIMITED',
            'SHIPOUT_V1_OLD_ORDER_EXCLUDED',
            'SHIPOUT_R10_PRIOR_ATTEMPT_BLOCKED',
            'SHIPOUT_R10_PREFLIGHT_STALE',
            'SHIPOUT_R10_PHYSICAL_SKU_NOT_AVAILABLE',
            'SHIPOUT_R10_SKU_NOT_MATERIALIZED',
            'SHIPOUT_R10_INSUFFICIENT_AVAILABLE_STOCK',
            'SHIPOUT_R10_PROVIDER_ORDER_EXISTS',
            'SHIPOUT_R10_SUBMISSION_OUTCOME_UNKNOWN',
            'SHIPOUT_R10_NO_VERIFIED_ATTEMPT',
            'SHIPOUT_ERP_APPROVAL_OR_WAREHOUSE_BLOCKED',
            'SHIPOUT_R10_SHIPMENT_NOT_PENDING',
            'SHIPOUT_RETRY_HISTORY_UNCERTAIN',
            'SHIPOUT_RETRY_CANDIDATE_EXISTS',
            'SHIPOUT_RETRY_DUPLICATE_REVIEW_REQUIRED',
            'SHIPOUT_RETRY_EXECUTION_DISABLED',
            'SHIPOUT_RETRY_ATTEMPT_STALE',
            'SHIPOUT_RETRY_PROVIDER_ID_COLLISION',
            'SHIPOUT_RETRY_IDENTITY_UNBOUND',
            'SHIPOUT_RETRY_CANCEL_NOT_VERIFIED',
            'SHIPOUT_RETRY_OUTBOUND_EVIDENCE',
            'OMS_PROVIDER_ID_MISMATCH',
            'SHIPOUT_APPLY_STATE_CHANGED',
            'SHIPOUT_ATTEMPT_LEDGER_UNAVAILABLE',
            'SHIPOUT_BATCH_ALREADY_RUNNING',
            'SHIPOUT_BATCH_CANARY_SCOPE_DENIED',
            'SHIPOUT_BATCH_DRY_RUN_NOT_AUTHORIZED',
            'SHIPOUT_BATCH_LOCKED',
            'SHIPOUT_BATCH_NOT_AUTHORIZED',
            'SHIPOUT_BATCH_NOT_FOUND',
            'SHIPOUT_BATCH_SELECTION_INVALID',
            'SHIPOUT_BATCH_STALE',
            'SHIPOUT_BUSINESS_REJECTED',
            'SHIPOUT_CARRIER_NOT_APPROVED_FOR_AUTO_APPLY',
            'SHIPOUT_CREDENTIAL_MISSING',
            'SHIPOUT_DUPLICATE_ATTEMPT_BLOCKED',
            'SHIPOUT_DUPLICATE_SKU_REQUIRES_AGGREGATION',
            'SHIPOUT_FINAL_SKU_PAYLOAD_MISMATCH',
            'SHIPOUT_HTTP_REJECTED',
            'SHIPOUT_ITEM_INVALID',
            'SHIPOUT_LABEL_PDF_INVALID',
            'SHIPOUT_LABEL_TOKEN_INVALID',
            'SHIPOUT_LABEL_TRACKING_INVALID',
            'SHIPOUT_NOT_CONFIRMED_SHIPPED',
            'SHIPOUT_NO_ITEMS',
            'SHIPOUT_NO_VERIFIED_DISPATCH_ATTEMPT',
            'SHIPOUT_ORDER_DETAIL_UNTRUSTED',
            'SHIPOUT_ORDER_IDENTITY_AMBIGUOUS',
            'SHIPOUT_ORDER_IDENTITY_MISMATCH',
            'SHIPOUT_ORDER_NOT_APPROVED_IN_SANDBOX_ALLOWLIST',
            'SHIPOUT_ORDER_PAGE_INCOMPLETE',
            'SHIPOUT_ORDER_QUERY_INVALID',
            'SHIPOUT_ORDER_REFERENCE_INVALID',
            'SHIPOUT_ORDER_RESPONSE_INCOMPLETE',
            'SHIPOUT_ORDER_ROW_UNTRUSTED',
            'SHIPOUT_PATH_NOT_ALLOWED',
            'SHIPOUT_PREFLIGHT_STALE',
            'SHIPOUT_PREVIEW_MULTIPLE_SKUS_ONE_PRODUCT',
            'SHIPOUT_PREVIEW_UNTRUSTED_ROW',
            'SHIPOUT_PRODUCT_CATALOG_INCOMPLETE',
            'SHIPOUT_PRODUCT_DUPLICATE_SKU',
            'SHIPOUT_PRODUCT_PAGE_INCOMPLETE',
            'SHIPOUT_PRODUCT_QUERY_INVALID',
            'SHIPOUT_PRODUCT_RESPONSE_INCOMPLETE',
            'SHIPOUT_PRODUCT_ROW_UNTRUSTED',
            'SHIPOUT_PROD_AUDIT_DUPLICATE_SKU',
            'SHIPOUT_PROD_AUDIT_LIMIT_INVALID',
            'SHIPOUT_PROD_AUDIT_PAGINATION_CHANGED',
            'SHIPOUT_PROD_AUDIT_PAGINATION_INCOMPLETE',
            'SHIPOUT_PROD_BUSINESS_REJECTED',
            'SHIPOUT_PROD_CREDENTIAL_MISSING',
            'SHIPOUT_PROD_ENVIRONMENT_DENIED',
            'SHIPOUT_PROD_HTTP_REJECTED',
            'SHIPOUT_PROD_IDENTITY_UNBOUND',
            'SHIPOUT_PROD_ORDER_IDENTITY_UNBOUND',
            'SHIPOUT_PROD_ORDER_ROW_UNTRUSTED',
            'SHIPOUT_PROD_OUTBOUND_IDENTITY_UNBOUND',
            'SHIPOUT_PROD_OUTBOUND_NOT_VERIFIED',
            'SHIPOUT_PROD_OUTBOUND_PROOF_INVALID',
            'SHIPOUT_PROD_PAGE_INCOMPLETE',
            'SHIPOUT_PROD_PAGE_INVALID',
            'SHIPOUT_PROD_PAGE_UNTRUSTED',
            'SHIPOUT_PROD_PATH_DENIED',
            'SHIPOUT_PROD_PRODUCT_UNTRUSTED',
            'SHIPOUT_PROD_READ_DISABLED',
            'SHIPOUT_PROD_STOCK_UNTRUSTED',
            'SHIPOUT_PROD_TRANSPORT_UNCERTAIN',
            'SHIPOUT_PROD_WAREHOUSE_NOT_AUTHORIZED',
            'SHIPOUT_PROD_WAREHOUSE_UNTRUSTED',
            'SHIPOUT_PROVIDER_ORDER_ALREADY_EXISTS',
            'SHIPOUT_PROVIDER_ORDER_IDENTITY_MISMATCH',
            'SHIPOUT_PROVIDER_ORDER_IDENTITY_NOT_UNIQUE',
            'SHIPOUT_PROVIDER_SKU_AMBIGUOUS',
            'SHIPOUT_PROVIDER_SKU_NOT_FOUND',
            'SHIPOUT_PROVIDER_SKU_OUT_OF_STOCK',
            'SHIPOUT_R10_APPROVAL_EXPIRED_OR_INVALID',
            'SHIPOUT_R10_ATTEMPT_LEDGER_UNAVAILABLE',
            'SHIPOUT_R10_CANARY_DISABLED',
            'SHIPOUT_R10_CONFIRMATION_MISMATCH',
            'SHIPOUT_R10_CREDENTIALS_MISSING',
            'SHIPOUT_R10_DUPLICATE_ATTEMPT_BLOCKED',
            'SHIPOUT_R10_DUPLICATE_OR_INVALID_ITEM',
            'SHIPOUT_R10_ERP_SKU_UNVERIFIED',
            'SHIPOUT_R10_IDENTITY_DENIED',
            'SHIPOUT_R10_MODE_POLICY_BLOCKED',
            'SHIPOUT_R10_NO_ITEMS',
            'SHIPOUT_R10_ORDER_NOT_ALLOWLISTED',
            'SHIPOUT_R10_ORDER_REFERENCE_CHANGED',
            'SHIPOUT_R10_PHYSICAL_SKU_AMBIGUOUS',
            'SHIPOUT_R10_POST_ALREADY_CLAIMED',
            'SHIPOUT_R10_PREFLIGHT_IDENTITY_DENIED',
            'SHIPOUT_R10_PRODUCTION_ONLY',
            'SHIPOUT_R10_PRODUCTION_READ_DISABLED',
            'SHIPOUT_R10_PROVIDER_ORDER_AMBIGUOUS',
            'SHIPOUT_R10_PROVIDER_ORDER_IDENTITY_MISMATCH',
            'SHIPOUT_R10_RESULT_RECORD_UNCERTAIN',
            'SHIPOUT_R10_SHIP_DATE_INVALID',
            'SHIPOUT_R10_STOCK_IDENTITY_UNTRUSTED',
            'SHIPOUT_R10_TRANSPORT_ITEM_INVALID',
            'SHIPOUT_R10_TRANSPORT_PAYLOAD_BLOCKED',
            'SHIPOUT_R10_US_ADDRESS_INVALID',
            'SHIPOUT_R12_OMS_ID_MISMATCH',
            'SHIPOUT_R12_OMS_ORDER_ID_MISMATCH',
            'SHIPOUT_R12_ORIGINAL_ATTEMPT_REQUIRED',
            'SHIPOUT_R9_CONFIRMED_DUPLICATE_BLOCKED',
            'SHIPOUT_R9_CONTENT_UNTRUSTED',
            'SHIPOUT_R9_HISTORY_ENV_DENIED',
            'SHIPOUT_R9_HISTORY_IDENTITY_UNVERIFIED',
            'SHIPOUT_R9_ITEMS_UNTRUSTED',
            'SHIPOUT_R9_MANUAL_NOT_APPROVED',
            'SHIPOUT_R9_MANUAL_NO_PRIOR_ATTEMPT',
            'SHIPOUT_R9_MANUAL_PROOF_REQUIRED',
            'SHIPOUT_R9_RECIPIENT_UNVERIFIED',
            'SHIPOUT_R9_TRACKING_ALREADY_USED',
            'SHIPOUT_SANDBOX_DISPATCH_DISABLED',
            'SHIPOUT_SANDBOX_FORBIDDEN_IN_PRODUCTION',
            'SHIPOUT_SANDBOX_PAYLOAD_NOT_ALLOWLISTED',
            'SHIPOUT_SANDBOX_READ_DISABLED',
            'SHIPOUT_SANDBOX_WAREHOUSE_NOT_CONFIGURED',
            'SHIPOUT_SERVICE_GROUP_NOT_VERIFIED',
            'SHIPOUT_SHIPMENTS_UNTRUSTED',
            'SHIPOUT_SHIPMENT_WAREHOUSE_MISMATCH',
            'SHIPOUT_SHIPPED_TIME_TIMEZONE_UNVERIFIED',
            'SHIPOUT_SHIPPED_TIME_UNTRUSTED',
            'SHIPOUT_SHIPPING_MODE_NOT_ENABLED',
            'SHIPOUT_SHIP_DATE_INVALID',
            'SHIPOUT_SKU_NOT_VERIFIED',
            'SHIPOUT_STOCK_CATALOG_INCOMPLETE',
            'SHIPOUT_STOCK_DUPLICATE_SKU',
            'SHIPOUT_STOCK_IDENTITY_UNAVAILABLE',
            'SHIPOUT_STOCK_PAGE_INCOMPLETE',
            'SHIPOUT_STOCK_QUERY_INVALID',
            'SHIPOUT_STOCK_RESPONSE_INCOMPLETE',
            'SHIPOUT_STOCK_ROW_UNTRUSTED',
            'SHIPOUT_SUBMISSION_OUTCOME_UNKNOWN',
            'SHIPOUT_SYNTHETIC_TRACKING_NOT_PUBLISHABLE',
            'SHIPOUT_TRACKING_APPLY_DISABLED',
            'SHIPOUT_TRACKING_CONFIRMATION_MISMATCH',
            'SHIPOUT_TRANSPORT_UNCERTAIN',
            'SHIPOUT_US_ONLY_FIRST_RELEASE',
            'SHIPOUT_V1_CREDENTIALS_MISSING',
            'SHIPOUT_V1_IDENTITY_DENIED',
            'SHIPOUT_V1_PRODUCTION_ONLY',
            'SHIPOUT_WAREHOUSE_RESPONSE_INCOMPLETE',
        ];

        $code = in_array($reason, $known, true) ? $reason : 'SHIPOUT_V1_OPERATION_BLOCKED';

        return response()->json([
            'error_code' => $code,
            'message' => ShipOutFailureReason::message($code),
            'retry_same_order' => false,
            'erp_shipment_unchanged' => true,
            'woo_unchanged' => true,
        ], $status)->header('Cache-Control', 'no-store, private');
    }
}
