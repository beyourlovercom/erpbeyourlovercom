<?php

namespace App\Modules\Inventory\Infrastructure\WarehouseCost;

use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Inventory\Infrastructure\Models\WarehouseBillImportBatch;
use App\Modules\Logistics\Infrastructure\Models\Shipment;
use App\Modules\Logistics\Infrastructure\Models\ShipmentCarrierBilling;
use App\Modules\Logistics\Infrastructure\Models\ShipmentOverseasHandlingBilling;
use App\Modules\Orders\Application\OrderKind;
use App\Modules\Orders\Infrastructure\Models\Order;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

final class SpeedaUsNyCostBridgeService
{
    public const BRIDGE_VERSION = 'speeda-us-ny-cost-bridge-v2';

    public function __construct(private readonly AuditRecorder $audit) {}

    /** @return array<string,mixed> */
    public function preview(int $batchId): array
    {
        $batch = WarehouseBillImportBatch::query()->with(['warehouse','rows'])->findOrFail($batchId);
        $this->assertBatch($batch);

        $shipmentMap = $this->shipmentMap();
        $orderMap = $this->orderIdentityMap();
        $shipping = $this->plan($batch, 'shipping', $shipmentMap, $orderMap);
        $handling = $this->plan($batch, 'parcel_outbound', $shipmentMap, $orderMap);

        $manifest = [
            'version'=>self::BRIDGE_VERSION,
            'warehouse_bill_batch_id'=>(int)$batch->id,
            'source_checksum'=>(string)$batch->source_checksum,
            'shipping'=>$shipping['groups'],
            'parcel_outbound'=>$handling['groups'],
        ];
        $planChecksum = hash('sha256', json_encode($manifest, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));

        return [
            'mode'=>'dry_run',
            'provider'=>'speeda-us-ny',
            'bridge_version'=>self::BRIDGE_VERSION,
            'warehouse_bill_batch_id'=>(int)$batch->id,
            'warehouse_id'=>(int)$batch->warehouse_id,
            'source_checksum'=>(string)$batch->source_checksum,
            'plan_checksum'=>$planChecksum,
            'invoice_number'=>$batch->invoice_number,
            'currency'=>(string)$batch->currency,
            'shipping'=>$this->summary($shipping),
            'parcel_outbound'=>$this->summary($handling),
            'storage'=>['ready_count'=>0,'review_count'=>0,'excluded_count'=>0,'already_applied'=>false,'plan_checksum'=>null],
            'groups'=>['shipping'=>$shipping['groups'],'parcel_outbound'=>$handling['groups']],
        ];
    }

    /** @return array<string,mixed> */
    public function apply(int $batchId): array
    {
        \App\Modules\Finance\Application\BillingManagerLegacyGuard::batch($batchId);

        $preview = $this->preview($batchId);

        return DB::transaction(function () use ($batchId, $preview): array {
            $batch = WarehouseBillImportBatch::query()->lockForUpdate()->findOrFail($batchId);
            $this->assertBatch($batch);
            if (! hash_equals((string) $preview['source_checksum'], (string) $batch->source_checksum)) {
                throw new RuntimeException('speeda_us_ny_bridge_source_changed');
            }

            // Rebuild the matching plan while the batch is locked. A shipment or an
            // existing billing record may have changed after the user's exact preflight.
            $fresh = $this->preview($batchId);
            if (! hash_equals((string) $preview['plan_checksum'], (string) $fresh['plan_checksum'])) {
                throw new RuntimeException('speeda_us_ny_bridge_plan_changed');
            }

            $shippingCreated = 0;
            $handlingCreated = 0;
            foreach ($fresh['groups']['shipping'] as $group) {
                if ($group['decision'] !== 'ready') {
                    continue;
                }
                $this->createShipping($batch, $group);
                $shippingCreated++;
            }
            foreach ($fresh['groups']['parcel_outbound'] as $group) {
                if ($group['decision'] !== 'ready') {
                    continue;
                }
                $this->createHandling($batch, $group);
                $handlingCreated++;
            }

            $this->audit->record(
                AuditActor::system(AuditSource::InternalSystem),
                'inventory.speeda_us_ny_cost_bridge.applied',
                WarehouseBillImportBatch::class,
                $batch->id,
                after: [
                    'source_checksum' => $fresh['source_checksum'],
                    'plan_checksum' => $fresh['plan_checksum'],
                    'shipping_created' => $shippingCreated,
                    'handling_created' => $handlingCreated,
                    'shipping' => $fresh['shipping'],
                    'parcel_outbound' => $fresh['parcel_outbound'],
                ],
                reason: 'speeda_us_ny_cost_bridge',
            );

            return array_replace($fresh, [
                'mode' => 'apply',
                'shipping_created' => $shippingCreated,
                'handling_created' => $handlingCreated,
            ]);
        });
    }

    /** @return array<string,list<Shipment>> */
    private function shipmentMap(): array
    {
        $map=[];
        foreach (Shipment::query()->with(['order.externalReferences','warehouse','billingEvidence','overseasHandlingEvidence'])->whereNotNull('tracking_number')->get() as $shipment) {
            $tracking=$this->tracking((string)$shipment->tracking_number);
            if ($tracking!=='') $map[$tracking][]=$shipment;
        }
        return $map;
    }

    /** @return array<string,list<Order>> */
    private function orderIdentityMap(): array
    {
        $map=[];
        foreach (Order::query()->with(['shipment','externalReferences','fulfillmentChildren.shipment'])->whereNull('fulfillment_parent_id')->whereNotNull('erp_order_id')->get() as $order) {
            if (preg_match('/(?|^C(\d+)-007$|-c(\d+)$)/iD',(string)$order->erp_order_id,$m)===1) $map[$m[1]][]=$order;
        }
        return $map;
    }

    /** @param array<string,list<Shipment>> $shipmentMap @param array<string,list<Order>> $orderMap @return array<string,mixed> */
    private function plan(WarehouseBillImportBatch $batch, string $category, array $shipmentMap, array $orderMap): array
    {
        $rows = $batch->rows->where('category', $category)->sortBy('id')->values();
        $grouped = [];
        foreach ($rows as $row) {
            $tracking = $this->tracking((string) ($row->tracking_number ?? ''));
            $key = $tracking !== '' ? $tracking : '__row_'.$row->id;
            $grouped[$key][] = $row;
        }

        $groups = [];
        $counts = ['ready' => 0, 'review' => 0, 'excluded' => 0, 'skip' => 0];
        foreach ($grouped as $key => $sourceRows) {
            $tracking = str_starts_with($key, '__row_') ? '' : $key;
            $amount = '0.0000';
            $rowIds = [];
            $rowHashes = [];
            $dates = [];
            $providerReferences = [];
            $sourceOrderReferences = [];
            foreach ($sourceRows as $row) {
                $amount = bcadd($amount, (string) $row->charge_amount, 4);
                $rowIds[] = (int) $row->id;
                $rowHashes[] = (string) $row->row_hash;
                if ($row->charged_on) {
                    $dates[] = $row->charged_on->toDateString();
                }
                if ($row->transaction_number) {
                    $providerReferences[] = (string) $row->transaction_number;
                }
                $sourceRef = $this->sourceOrderReference($row);
                if ($sourceRef !== '') {
                    $sourceOrderReferences[] = $sourceRef;
                }
            }
            sort($rowIds);
            sort($rowHashes);
            $sourceOrderReferences = array_values(array_unique($sourceOrderReferences));
            $providerReferences = array_values(array_unique($providerReferences));

            $decision = 'review';
            $reason = 'shipment_not_found';
            $shipmentId = null;
            $orderId = null;
            $destinationId = null;
            $matches = $tracking !== '' ? ($shipmentMap[$tracking] ?? []) : [];
            if (count($sourceOrderReferences) === 1 && preg_match('/^(?:KOL|K\d)/i', $sourceOrderReferences[0]) === 1) {
                $decision = 'excluded';
                $reason = 'source_marked_kol';
            } elseif (count($sourceOrderReferences) > 1) {
                $reason = 'source_order_reference_ambiguous';
            } elseif ($tracking === '') {
                $reason = 'tracking_missing';
            } elseif (count($matches) > 1) {
                $reason = 'shipment_tracking_ambiguous';
            } elseif (count($matches) === 1) {
                $shipment = $matches[0];
                $shipmentId = (int) $shipment->id;
                $order = $shipment->order;
                $orderId = $order ? (int) $order->id : null;
                if (! $shipment->warehouse || (int) $shipment->warehouse->id !== (int) $batch->warehouse_id) {
                    $reason = 'warehouse_mismatch';
                } elseif (! $order) {
                    $reason = 'order_missing';
                } else {
                    $kind = $order->order_kind instanceof \BackedEnum ? $order->order_kind->value : (string) $order->order_kind;
                    $historical = $order->externalReferences->contains(fn ($r) => $r->provider === 'historical_logistics');
                    if ($kind !== OrderKind::Customer->value || $historical) {
                        $decision = 'excluded';
                        $reason = 'non_customer_order';
                    } elseif (collect($sourceOrderReferences)->contains(fn ($ref) => $this->referenceConflicts($ref, (string) $order->erp_order_id))) {
                        $reason = 'reference_order_conflict';
                    } else {
                        $existing = $category === 'shipping' ? $shipment->billingEvidence : $shipment->overseasHandlingEvidence;
                        if (! $existing) {
                            $decision = 'ready';
                            $reason = 'tracking_exact';
                        } elseif ($this->sameDestination($existing, $batch, $rowIds, $amount, $category)) {
                            $decision = 'skip';
                            $reason = 'already_applied';
                            $destinationId = (int) $existing->id;
                        } else {
                            $reason = $category === 'shipping'
                                ? 'existing_carrier_billing_conflict'
                                : 'existing_overseas_handling_conflict';
                            $destinationId = (int) $existing->id;
                        }
                    }
                }
            } else {
                $fallback = $this->sourceFallback($sourceOrderReferences, $orderMap, $tracking);
                $decision = $fallback['decision'];
                $reason = $fallback['reason_code'];
                $shipmentId = $fallback['shipment_id'];
                $orderId = $fallback['order_id'];
            }

            $counts[$decision]++;
            $groups[] = [
                'tracking_number' => $tracking ?: null,
                'source_order_reference' => count($sourceOrderReferences) === 1 ? $sourceOrderReferences[0] : null,
                'source_order_references' => $sourceOrderReferences,
                'source_row_ids' => $rowIds,
                'row_hashes' => $rowHashes,
                'shipment_id' => $shipmentId,
                'order_id' => $orderId,
                'destination_id' => $destinationId,
                'amount' => $amount,
                'currency' => (string) $batch->currency,
                'billed_at' => $dates ? max($dates) : null,
                'provider_references' => $providerReferences,
                'decision' => $decision,
                'reason_code' => $reason,
            ];
        }

        usort($groups, fn ($a, $b) => strcmp((string) ($a['tracking_number'] ?? ''), (string) ($b['tracking_number'] ?? '')));

        return ['source_rows' => $rows->count(), 'groups' => $groups, 'counts' => $counts];
    }

    /** @param array<string,list<Order>> $orderMap @return array{decision:string,reason_code:string,shipment_id:?int,order_id:?int} */
    private function sourceFallback(array $sourceOrderReferences, array $orderMap, string $tracking): array
    {
        if (count($sourceOrderReferences) !== 1) {
            return ['decision' => 'review', 'reason_code' => count($sourceOrderReferences) > 1 ? 'source_order_reference_ambiguous' : 'source_order_reference_missing', 'shipment_id' => null, 'order_id' => null];
        }
        $ref = strtoupper(trim($sourceOrderReferences[0]));
        if (preg_match('/^(?:KOL|K\d)/i',$ref)===1) return ['decision'=>'excluded','reason_code'=>'source_marked_kol','shipment_id'=>null,'order_id'=>null];
        if (preg_match('/^C(\d+)(?:-007([A-Z](?:-(?:[2-9]|[1-9][0-9]))?)?|([A-Z](?:-(?:[2-9]|[1-9][0-9]))?))?$/D',$ref,$m)!==1) return ['decision'=>'review','reason_code'=>'source_order_unmapped','shipment_id'=>null,'order_id'=>null];

        $orders=$orderMap[$m[1]]??[];
        if (count($orders)===0) return ['decision'=>'review','reason_code'=>'source_order_not_found','shipment_id'=>null,'order_id'=>null];
        if (count($orders)>1) return ['decision'=>'review','reason_code'=>'source_order_ambiguous','shipment_id'=>null,'order_id'=>null];

        $order=$orders[0]; $orderId=(int)$order->id;
        $suffix=strtolower((string)(((string)($m[2]??''))!==''?$m[2]:($m[3]??'')));
        $target=$order;
        if ($suffix!=='') {
            $children=$order->fulfillmentChildren->filter(fn($child)=>strtolower((string)$child->fulfillment_suffix)===$suffix)->values();
            if ($children->count()!==1) return ['decision'=>'review','reason_code'=>'fulfillment_suffix_unresolved','shipment_id'=>null,'order_id'=>$orderId];
            $target=$children->first();
        }
        if ($target->shipment) {
            $existing=$this->tracking((string)$target->shipment->tracking_number);
            return ['decision'=>'review','reason_code'=>$existing!==$tracking?'existing_shipment_tracking_conflict':'shipment_identity_inconsistent','shipment_id'=>(int)$target->shipment->id,'order_id'=>(int)$target->id];
        }
        return ['decision'=>'review','reason_code'=>'shipment_missing','shipment_id'=>null,'order_id'=>(int)$target->id];
    }

    private function referenceConflicts(string $ref,string $erpOrderId): bool
    {
        if (preg_match('/^C(\d+)(?:-007(?:[A-Z](?:-(?:[2-9]|[1-9][0-9]))?)?|[A-Z](?:-(?:[2-9]|[1-9][0-9]))?)?$/D',$ref,$r)!==1) return false;
        return preg_match('/(?|^C(\d+)-007$|-c(\d+)$)/iD',$erpOrderId,$e)===1 && $r[1]!==$e[1];
    }

    private function sourceOrderReference($row): string
    {
        $normalized=(array)($row->normalized_data??[]);
        return strtoupper(trim((string)($normalized['source_order_reference']??'')));
    }

    private function sameDestination($existing, WarehouseBillImportBatch $batch, array $rowIds, string $amount, string $category): bool
    {
        $raw = (array) ($existing->raw_evidence ?? []);
        $existingRows = array_map('intval', (array) ($raw['warehouse_bill_row_ids'] ?? []));
        sort($existingRows);
        $expectedRows = $rowIds;
        sort($expectedRows);

        return (string) $existing->actual_cost === $amount
            && strtoupper((string) $existing->currency) === strtoupper((string) $batch->currency)
            && (string) $existing->data_source === 'warehouse_bill_bridge:speeda-us-ny'
            && (int) ($raw['warehouse_bill_batch_id'] ?? 0) === (int) $batch->id
            && $existingRows === $expectedRows
            && (string) ($raw['category'] ?? '') === $category;
    }

    private function createShipping(WarehouseBillImportBatch $batch, array $group): void
    {
        $shipment = Shipment::query()->lockForUpdate()->findOrFail($group['shipment_id']);
        if ($shipment->billingEvidence()->lockForUpdate()->exists()) {
            throw new RuntimeException('speeda_us_ny_bridge_carrier_billing_conflict_after_preflight');
        }
        ShipmentCarrierBilling::query()->create([
            'shipment_id' => $shipment->id,
            'actual_cost' => $group['amount'],
            'currency' => $batch->currency,
            'billing_document_number' => $batch->invoice_number,
            'provider_reference' => $group['provider_references'][0] ?? ('speeda-us-ny-batch-'.$batch->id),
            'data_source' => 'warehouse_bill_bridge:speeda-us-ny',
            'billed_at' => $group['billed_at'],
            'raw_evidence' => $this->rawEvidence($batch, $group, 'shipping'),
        ]);
    }

    private function createHandling(WarehouseBillImportBatch $batch, array $group): void
    {
        $shipment = Shipment::query()->lockForUpdate()->findOrFail($group['shipment_id']);
        if ($shipment->overseasHandlingEvidence()->lockForUpdate()->exists()) {
            throw new RuntimeException('speeda_us_ny_bridge_handling_conflict_after_preflight');
        }
        ShipmentOverseasHandlingBilling::query()->create([
            'shipment_id' => $shipment->id,
            'actual_cost' => $group['amount'],
            'currency' => $batch->currency,
            'billing_document_number' => $batch->invoice_number,
            'provider_reference' => $group['provider_references'][0] ?? ('speeda-us-ny-batch-'.$batch->id),
            'data_source' => 'warehouse_bill_bridge:speeda-us-ny',
            'billed_at' => $group['billed_at'],
            'raw_evidence' => $this->rawEvidence($batch, $group, 'parcel_outbound'),
        ]);
    }

    private function rawEvidence(WarehouseBillImportBatch $batch, array $group, string $category): array
    {
        return [
            'bridge_version' => self::BRIDGE_VERSION,
            'warehouse_bill_batch_id' => (int) $batch->id,
            'warehouse_bill_row_ids' => $group['source_row_ids'],
            'row_hashes' => $group['row_hashes'],
            'source_checksum' => (string) $batch->source_checksum,
            'warehouse_bill_plan_checksum' => (string) $batch->plan_checksum,
            'category' => $category,
        ];
    }

    private function assertBatch(WarehouseBillImportBatch $batch): void
    {
        if ((string)$batch->status!=='applied') throw new InvalidArgumentException('Warehouse bill batch must be applied before bridging.');
        if (strtolower((string)$batch->provider)!=='speeda-us-ny') throw new InvalidArgumentException('Speeda US-NY cost bridge requires speeda-us-ny provider.');
        if (!$batch->warehouse || strtoupper((string)$batch->warehouse->code)!=='US-NY') throw new InvalidArgumentException('Speeda US-NY cost bridge requires canonical US-NY warehouse.');
    }

    private function tracking(string $value): string { return strtoupper(preg_replace('/\s+/','',trim($value))??''); }
    /** @param array<string,mixed> $plan */ private function summary(array $plan): array { return ['source_rows'=>$plan['source_rows'],'group_count'=>count($plan['groups'])]+$plan['counts']; }
}
