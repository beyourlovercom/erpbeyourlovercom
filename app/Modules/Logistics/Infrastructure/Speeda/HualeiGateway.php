<?php

namespace App\Modules\Logistics\Infrastructure\Speeda;

use App\Modules\Logistics\Application\Domestic\DomesticDispatchEligibility;
use App\Modules\Logistics\Application\Domestic\SpeedaApiPayloadFactory;
use App\Modules\Logistics\Application\Domestic\SpeedaPendingDispatch;
use App\Modules\Logistics\Application\OverseaFiles\WarehouseOrderReference;
use App\Modules\Logistics\Application\ShipmentService;
use App\Modules\Logistics\Infrastructure\Models\Shipment;
use App\Modules\Logistics\Infrastructure\Models\WarehouseDispatchState;
use App\Modules\Orders\Infrastructure\Models\Order;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class HualeiGateway
{
    /** No persisted channel catalogue, only the currently selected ERP service. */
    public function productId(string $service): string
    {
        $rows = $this->json($this->secureUrl('base_url', '/getProductList.htm'), []);
        $matches = array_values(array_filter($rows, fn ($row) => is_array($row)
            && ($row['product_shortname'] ?? null) === $service
            && preg_match('/^[1-9][0-9]*$/D', (string) ($row['product_id'] ?? ''))));
        if (count($matches) !== 1 || preg_match('/测试|勿动|迁移/u', $service)) {
            throw new RuntimeException('SPEEDA_CHANNEL_NOT_UNIQUE_OR_UNAVAILABLE');
        }

        return (string) $matches[0]['product_id'];
    }

    /** Credentials are never placed in the URL or returned to the caller. */
    public function authenticate(): array
    {
        $url = $this->secureUrl('base_url', '/selectAuth.htm');
        if (! str_starts_with($url, 'https://')) {
            throw new RuntimeException('SPEEDA_SECURE_ENDPOINT_REQUIRED');
        }
        $username = (string) config('speeda_outbound.username');
        $password = (string) config('speeda_outbound.password');
        if ($username === '' || $password === '') {
            throw new RuntimeException('SPEEDA_CREDENTIALS_MISSING');
        }
        $r = $this->json($url, ['username' => $username, 'password' => $password]);
        if (! in_array($r['ack'] ?? null, [true, 'true'], true)
            || ! ctype_digit((string) ($r['customer_id'] ?? ''))
            || ! ctype_digit((string) ($r['customer_userid'] ?? ''))) {
            throw new RuntimeException('SPEEDA_AUTH_FAILED');
        }

        return ['customer_id' => (string) $r['customer_id'], 'customer_userid' => (string) $r['customer_userid']];
    }

    /** Fixed-ID mode avoids retransmitting the customer's login password. */
    private function orderIdentity(): array
    {
        $customer = trim((string) config('speeda_outbound.customer_id', ''));
        $operator = trim((string) config('speeda_outbound.customer_userid', ''));
        if ($customer === '' && $operator === '') {
            return $this->authenticate();
        }
        if (! preg_match('/^[1-9][0-9]*$/D', $customer)
            || ! preg_match('/^[1-9][0-9]*$/D', $operator)) {
            throw new RuntimeException('SPEEDA_IDENTITY_CONFIG_INVALID');
        }

        return ['customer_id' => $customer, 'customer_userid' => $operator];
    }

    private function referenceResponse(string $reference): array
    {
        if (! preg_match('/^[A-Za-z0-9-]{4,80}$/D', $reference)) {
            throw new RuntimeException('SPEEDA_REFERENCE_INVALID');
        }

        return $this->json($this->secureUrl('base_url', '/getOrderTrackingNumber.htm'), ['documentCode' => $reference]);
    }

    public function assertReferenceAbsent(string $reference): void
    {
        $r = $this->referenceResponse($reference);
        // Observed anonymous negative response. Account-scoped meaning is not
        // certified; createCandidate remains hard restricted to tests.
        if (! in_array($r['status'] ?? null, [false, 'false'], true)
            || ($r['msg'] ?? null) !== '单号不存在'
            || filled($r['order_id'] ?? null) || filled($r['order_customerinvoicecode'] ?? null)) {
            throw new RuntimeException('SPEEDA_REFERENCE_EXISTS_OR_UNKNOWN');
        }
    }

    public function lookup(string $reference): array
    {
        $r = $this->referenceResponse($reference);
        if ((string) ($r['status'] ?? '') !== '200'
            || ($r['order_customerinvoicecode'] ?? null) !== $reference
            || ! ctype_digit((string) ($r['order_id'] ?? ''))) {
            throw new RuntimeException('SPEEDA_ORDER_NOT_VERIFIED');
        }

        return [
            'order_id' => (string) $r['order_id'],
            'reference' => $reference,
            'tracking_number' => trim((string) ($r['order_serveinvoicecode'] ?? '')),
            'transfer_number' => trim((string) ($r['order_transfercode'] ?? '')),
        ];
    }

    /**
     * Read-only evidence. The provider may echo the entire request for missing
     * references. Never associate responses by array position or infer absence.
     *
     * @param  list<string>  $references
     * @return array<string,array<string,mixed>>
     */
    public function batchLookup(array $references): array
    {
        if ($references === [] || count($references) > 25
            || count(array_unique($references)) !== count($references)) {
            throw new RuntimeException('SPEEDA_BATCH_SCOPE_INVALID');
        }
        foreach ($references as $reference) {
            if (! is_string($reference) || ! preg_match('/^[A-Za-z0-9-]{4,80}$/D', $reference)) {
                throw new RuntimeException('SPEEDA_REFERENCE_INVALID');
            }
        }
        $r = $this->json($this->secureUrl('base_url', '/getOrderTrackingNumberBatch.htm'), [
            'documentCode' => implode(',', $references),
        ]);
        if (($r['success'] ?? null) !== true || (string) ($r['code'] ?? '') !== '200'
            || ! is_array($r['data'] ?? null) || ! array_is_list($r['data'])
            || count($r['data']) > count($references)) {
            throw new RuntimeException('SPEEDA_BATCH_RESPONSE_INVALID');
        }
        $result = array_fill_keys($references, ['status' => 'not_confirmed']);
        $seen = [];
        $numbers = [];
        $providerIds = [];
        foreach ($r['data'] as $row) {
            if (! is_array($row)) {
                throw new RuntimeException('SPEEDA_BATCH_RESPONSE_INVALID');
            }
            $ref = $row['order_customerinvoicecode'] ?? '';
            if (in_array($row['status'] ?? null, [false, 'false'], true)
                && ($row['msg'] ?? '') === '单号不存在'
                && blank($row['order_id'] ?? null)
                && blank($row['order_serveinvoicecode'] ?? null)
                && blank($row['order_transfercode'] ?? null)) {
                if ($ref !== implode(',', $references) && ! in_array($ref, $references, true)) {
                    throw new RuntimeException('SPEEDA_BATCH_SCOPE_MISMATCH');
                }
                if (in_array($ref, $references, true)) {
                    if (isset($seen[$ref])) {
                        throw new RuntimeException('SPEEDA_BATCH_DUPLICATE');
                    }
                    $seen[$ref] = true;
                }

                continue;
            }
            if (! is_string($ref) || ! array_key_exists($ref, $result)
                || (string) ($row['status'] ?? '') !== '200'
                || ! is_scalar($row['order_id'] ?? null)
                || ! preg_match('/^[1-9][0-9]*$/D', (string) $row['order_id'])) {
                throw new RuntimeException('SPEEDA_BATCH_SCOPE_MISMATCH');
            }
            $id = (string) $row['order_id'];
            if (isset($seen[$ref]) || isset($providerIds[$id])) {
                throw new RuntimeException('SPEEDA_BATCH_DUPLICATE');
            }
            $seen[$ref] = true;
            $providerIds[$id] = true;
            foreach (['order_serveinvoicecode', 'order_transfercode'] as $field) {
                if (isset($row[$field]) && ! is_string($row[$field])) {
                    throw new RuntimeException('SPEEDA_BATCH_TRACKING_INVALID');
                }
                $number = trim($row[$field] ?? '');
                if ($number !== '' && ! preg_match('/^[A-Za-z0-9][A-Za-z0-9._:\/+\-]{0,127}$/D', $number)) {
                    throw new RuntimeException('SPEEDA_BATCH_TRACKING_INVALID');
                }
                if ($number !== '' && isset($numbers[$number]) && $numbers[$number] !== $ref) {
                    throw new RuntimeException('SPEEDA_BATCH_DUPLICATE_TRACKING');
                }
                if ($number !== '') {
                    $numbers[$number] = $ref;
                }
            }
            $tracking = trim($row['order_serveinvoicecode'] ?? '');
            $transfer = trim($row['order_transfercode'] ?? '');
            $children = $row['childno'] ?? [];
            if (! is_array($children) || ! array_is_list($children)) {
                throw new RuntimeException('SPEEDA_BATCH_RESPONSE_INVALID');
            }
            $result[$ref] = [
                'status' => count($children) > 1 || ($tracking !== '' && $transfer !== '' && $tracking !== $transfer)
                    ? 'manual_review' : ($tracking === '' ? 'waiting_tracking' : 'matched'),
                'provider_order_id' => $id,
                'tracking_number' => $tracking,
                'transfer_number' => $transfer,
                // The public response does not attest customer/account ownership.
                'account_verified' => false,
            ];
        }

        return $result;
    }

    /** Internal transport; no HTTP route or scheduled live create in R3/R4 candidate. */
    public function createCandidate(int $orderId, array $declarations, string $dutyType, int $pieces, ?string $expectedFingerprint = null): array
    {
        // R5 must add provider reconciliation, coordinated carrier-change fencing and scoped worker.
        // Until then this transport is executable only inside isolated tests.
        if (! app()->environment('testing') || ! config('speeda_outbound.create_enabled', false)) {
            throw new RuntimeException('SPEEDA_CREATE_DISABLED');
        }
        $factory = app(SpeedaApiPayloadFactory::class);
        $url = $this->secureUrl('base_url', '/createOrderApi.htm');
        // Validate locally before any authentication or carrier request.
        $payload = $factory->prepare($orderId, $declarations, $dutyType, $pieces);
        $auth = $this->orderIdentity();
        $state = DB::transaction(function () use ($orderId, $declarations, $dutyType, $pieces, $factory, $payload, $expectedFingerprint): WarehouseDispatchState {
            $order = Order::query()->whereKey($orderId)->lockForUpdate()->firstOrFail();
            $shipment = Shipment::query()->where('order_id', $orderId)->lockForUpdate()->firstOrFail();
            if ($expectedFingerprint !== null && ! hash_equals($expectedFingerprint, app(SpeedaPendingDispatch::class)->fingerprint($order->load(['shipment.warehouse', 'items.product', 'address'])))) {
                throw new RuntimeException('SPEEDA_ORDER_CHANGED');
            }
            if ($factory->prepare($orderId, $declarations, $dutyType, $pieces) !== $payload) {
                throw new RuntimeException('SPEEDA_ORDER_CHANGED');
            }
            $state = WarehouseDispatchState::create([
                'shipment_id' => $shipment->id, 'order_id' => $order->id, 'warehouse_id' => $shipment->warehouse_id,
                'provider' => 'speeda', 'status' => 'in_flight', 'last_checked_at' => now(),
            ]);
            $this->event($state, null, 'speeda_create_claimed');

            return $state;
        });
        // The committed claim survives a process exit or unknown HTTP outcome.
        try {
            // Reacquire the canonical order and shipment write locks for the final
            // carrier check AND bounded POST. Carrier edits cannot race this request.
            $r = DB::transaction(function () use ($orderId, $state, $factory, $expectedFingerprint, $url, $payload, $auth): array {
                $order = Order::query()->whereKey($orderId)->lockForUpdate()->firstOrFail();
                $shipment = Shipment::query()->where('order_id', $orderId)->lockForUpdate()->firstOrFail();
                $order->load(['shipment.warehouse', 'items.product', 'address']);
                $factory->verifiedService($order);
                if ((int) $shipment->id !== (int) $state->shipment_id
                    || (int) $shipment->warehouse_id !== (int) $state->warehouse_id
                    || filled($shipment->tracking_number)
                    || app(DomesticDispatchEligibility::class)->blockers($order) !== []
                    || ($expectedFingerprint !== null && ! hash_equals($expectedFingerprint, app(SpeedaPendingDispatch::class)->fingerprint($order)))) {
                    throw new RuntimeException('SPEEDA_ORDER_CHANGED');
                }
                $this->assertReferenceAbsent($payload['order_customerinvoicecode']);
                $r = $this->json($url, ['param' => json_encode($payload + $auth, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
                if (! in_array($r['ack'] ?? null, [true, 'true'], true)
                    || ! ctype_digit((string) ($r['order_id'] ?? ''))
                    || ($r['reference_number'] ?? null) !== $payload['order_customerinvoicecode']) {
                    throw new RuntimeException('SPEEDA_CREATE_NOT_VERIFIED');
                }
                $state->update(['status' => 'oms_unverified', 'provider_order_no' => (string) $r['order_id'],
                    'last_checked_at' => now()]);
                $this->event($state, 'in_flight', 'speeda_create_ack');

                return $r;
            });
        } catch (\Throwable $e) {
            $code = $e instanceof RuntimeException && $e->getMessage() === 'SPEEDA_REFERENCE_EXISTS_OR_UNKNOWN'
                ? 'speeda_reference_exists_or_unknown' : 'speeda_create_outcome_unknown';
            DB::transaction(function () use ($state, $code): void {
                $state->update(['status' => 'exception', 'failure_code' => $code, 'last_checked_at' => now()]);
                $this->event($state, 'in_flight', $code);
            });
            throw new RuntimeException('SPEEDA_CREATE_RECONCILE_REQUIRED');
        }

        return ['order_id' => (string) $r['order_id'], 'reference' => $r['reference_number'],
            'tracking_number' => trim((string) ($r['tracking_number'] ?? '')),
            'delayed' => ($r['is_delay'] ?? '') === 'Y' || (string) ($r['product_tracknoapitype'] ?? '') === '3'];
    }

    /** Only reconcile our own persisted ACK. Never adopt an unrelated remote order. */
    public function reconcileCandidate(int $orderId): string
    {
        if (! app()->environment('testing') || ! config('speeda_outbound.create_enabled')) {
            throw new RuntimeException('SPEEDA_READBACK_DISABLED');
        }

        return DB::transaction(function () use ($orderId): string {
            $order = Order::query()->whereKey($orderId)->lockForUpdate()->firstOrFail();
            $shipment = Shipment::query()->where('order_id', $orderId)->lockForUpdate()->firstOrFail();
            $order->load(['shipment.warehouse', 'items.product', 'address']);
            app(SpeedaApiPayloadFactory::class)->verifiedService($order);
            if (app(DomesticDispatchEligibility::class)->blockers($order) !== []) {
                throw new RuntimeException('SPEEDA_ORDER_CHANGED');
            }
            $state = WarehouseDispatchState::query()->where('shipment_id', $shipment->id)
                ->where('provider', 'speeda')->whereIn('status', ['oms_unverified', 'tracking_verified'])
                ->lockForUpdate()->first();
            if (! $state || blank($state->provider_order_no)
                || (int) $state->warehouse_id !== (int) $shipment->warehouse_id) {
                throw new RuntimeException('SPEEDA_ACK_REQUIRED');
            }
            $remote = $this->lookup(app(WarehouseOrderReference::class)->warehouse($order));
            if ($remote['order_id'] !== (string) $state->provider_order_no) {
                throw new RuntimeException('SPEEDA_PROVIDER_ID_MISMATCH');
            }
            $number = $remote['tracking_number'];
            if ($number === '') {
                return 'waiting_tracking';
            }
            if (! preg_match('/^[A-Za-z0-9][A-Za-z0-9._:\/+\-]{0,127}$/D', $number)
                || (filled($shipment->tracking_number) && $shipment->tracking_number !== $number)
                || Shipment::query()->where('tracking_number', $number)->where('id', '!=', $shipment->id)->exists()) {
                throw new RuntimeException('SPEEDA_TRACKING_CONFLICT');
            }
            if ($shipment->tracking_number !== $number) {
                app(ShipmentService::class)->saveDraft($order, ['tracking_number' => $number], null);
            }
            if ($state->status !== 'tracking_verified') {
                $previous = $state->status;
                $state->update(['status' => 'tracking_verified', 'last_checked_at' => now(), 'failure_code' => null]);
                $this->event($state, $previous, 'speeda_tracking_verified');
            }

            return 'tracking_verified';
        });
    }

    private function event(WarehouseDispatchState $state, ?string $previous, string $code): void
    {
        DB::table('warehouse_dispatch_events')->insert([
            'shipment_id' => $state->shipment_id, 'provider' => 'speeda', 'previous_status' => $previous,
            'status' => $state->status, 'provider_order_no' => $state->provider_order_no,
            'event_code' => $code, 'created_at' => now(),
        ]);
    }

    public function labelForOrder(int $orderId): string
    {
        if (! config('speeda_outbound.label_enabled', false)) {
            throw new RuntimeException('SPEEDA_LABEL_DISABLED');
        }
        $order = Order::query()->with('shipment.warehouse')->findOrFail($orderId);
        $shipment = $order->shipment;
        if ($shipment?->carrier !== '4PX' || strtoupper((string) $shipment?->warehouse?->code) !== 'FACTORY'
            || blank($shipment->tracking_number) || $order->trashed() || $order->isOperationallyArchived()) {
            throw new RuntimeException('SPEEDA_LABEL_SCOPE_MISMATCH');
        }
        $reference = app(WarehouseOrderReference::class)->warehouse($order);
        $remote = $this->lookup($reference);
        $state = WarehouseDispatchState::query()->where('shipment_id', $shipment->id)->where('provider', 'speeda')->first();
        if (($state && (string) $state->provider_order_no !== $remote['order_id'])
            || $remote['tracking_number'] !== $shipment->tracking_number) {
            throw new RuntimeException('SPEEDA_LABEL_TRACKING_MISMATCH');
        }

        return $this->label($remote['order_id']);
    }

    /** Manual-order label bound to an existing independently recorded ERP tracking number. */
    public function labelForManualReadback(int $orderId): string
    {
        if (! config('speeda_outbound.readback_label_enabled') || ! config('speeda_outbound.label_enabled')) {
            throw new RuntimeException('SPEEDA_LABEL_DISABLED');
        }
        $order = Order::query()->eligibleForOperations()->with('shipment.warehouse')->findOrFail($orderId);
        $shipment = $order->shipment;
        if ($shipment?->carrier !== '4PX' || strtoupper((string) $shipment?->warehouse?->code) !== 'FACTORY'
            || ! $shipment->warehouse?->is_active || blank($shipment->tracking_number)
            || $order->trashed() || $order->isOperationallyArchived()
            || $order->activeFulfillmentChildren()->exists()
            || $order->externalReferences()->where('provider', 'historical_logistics')->exists()) {
            throw new RuntimeException('SPEEDA_LABEL_SCOPE_MISMATCH');
        }
        $reference = app(WarehouseOrderReference::class)->warehouse($order);
        $r = $this->batchLookup([$reference])[$reference];
        if ($r['status'] !== 'matched' || $r['tracking_number'] !== $shipment->tracking_number) {
            throw new RuntimeException('SPEEDA_LABEL_TRACKING_MISMATCH');
        }
        $state = WarehouseDispatchState::query()->where('shipment_id', $shipment->id)->first();
        if ($state && ($state->provider !== 'speeda' || (string) $state->provider_order_no !== $r['provider_order_id'])) {
            throw new RuntimeException('SPEEDA_PROVIDER_ID_MISMATCH');
        }
        $current = $order->fresh('shipment.warehouse');
        if ($current?->shipment?->id !== $shipment->id
            || $current->shipment->carrier !== '4PX'
            || $current->shipment->tracking_number !== $shipment->tracking_number
            || $current->shipment->warehouse_id !== $shipment->warehouse_id
            || $current->isOperationallyArchived()
            || $current->erp_order_id !== $order->erp_order_id) {
            throw new RuntimeException('SPEEDA_ORDER_CHANGED');
        }

        return $this->label($r['provider_order_id']);
    }

    private function label(string $providerOrderId): string
    {
        if (! config('speeda_outbound.label_enabled', false) || ! ctype_digit($providerOrderId)) {
            throw new RuntimeException('SPEEDA_LABEL_DISABLED_OR_INVALID');
        }
        $r = $this->post($this->secureUrl('print_url', '/order/FastRpt/PDF_NEW.aspx'), [
            'PrintType' => 'lab10_10', 'order_id' => $providerOrderId,
        ], [200, 302]);
        if ($r->status() === 302) {
            // Observed FastRpt contract: exactly one same-origin relative temporary PDF.
            // Never forward credentials, accept absolute URLs, or follow additional redirects.
            $path = $r->header('Location');
            if (! preg_match('~^/order/FastRpt/temp/[0-9]{1,2}/[0-9]{1,2}/[a-fA-F0-9]{32}\.pdf$~D', $path)) {
                throw new RuntimeException('SPEEDA_LABEL_UNSAFE_REDIRECT');
            }
            try {
                $r = Http::connectTimeout(4)->timeout(15)->withOptions(['allow_redirects' => false])
                    ->get($this->secureUrl('print_url', $path));
            } catch (\Throwable) {
                throw new RuntimeException('SPEEDA_REMOTE_OUTCOME_UNKNOWN');
            }
            if ($r->status() !== 200) {
                throw new RuntimeException('SPEEDA_REMOTE_HTTP_FAILED');
            }
        }
        $bytes = $r->body();
        if (! str_starts_with($bytes, '%PDF-') || ! str_ends_with(rtrim($bytes), '%%EOF')
            || strlen($bytes) > 8000000 || ! str_contains(strtolower($r->header('Content-Type')), 'application/pdf')) {
            throw new RuntimeException('SPEEDA_LABEL_INVALID_PDF');
        }

        return $bytes;
    }

    private function secureUrl(string $key, string $path): string
    {
        $base = rtrim((string) config('speeda_outbound.'.$key), '/');
        $legacy = ['base_url' => 'http://1.116.252.239:8082', 'print_url' => 'http://1.116.252.239:8089'];
        if (config('speeda_outbound.allow_legacy_http', false)
            && ($legacy[$key] ?? null) === $base && $path !== '/selectAuth.htm') {
            return $base.$path;
        }
        $u = parse_url($base);
        if (! is_array($u) || ($u['scheme'] ?? '') !== 'https' || empty($u['host'])
            || isset($u['user'], $u['pass']) || isset($u['user']) || isset($u['pass'])
            || isset($u['query']) || isset($u['fragment']) || ! empty($u['path'])) {
            throw new RuntimeException('SPEEDA_SECURE_ENDPOINT_REQUIRED');
        }

        return $base.$path;
    }

    private function post(string $url, array $params, array $allowedStatuses = [200]): Response
    {
        try {
            $r = Http::asForm()->connectTimeout(4)->timeout(15)
                ->withOptions(['allow_redirects' => false])->post($url, $params);
        } catch (\Throwable) {
            throw new RuntimeException('SPEEDA_REMOTE_OUTCOME_UNKNOWN');
        }
        if (! in_array($r->status(), $allowedStatuses, true)) {
            throw new RuntimeException('SPEEDA_REMOTE_HTTP_FAILED');
        }

        return $r;
    }

    private function json(string $url, array $params): array
    {
        $body = $this->post($url, $params)->body();
        if (strlen($body) > 2000000) {
            throw new RuntimeException('SPEEDA_RESPONSE_TOO_LARGE');
        }
        if (! mb_check_encoding($body, 'UTF-8')) {
            $body = mb_convert_encoding($body, 'UTF-8', 'GB18030');
        }
        $data = json_decode($body, true);
        if (! is_array($data)) {
            throw new RuntimeException('SPEEDA_INVALID_RESPONSE');
        }

        return $data;
    }
}
