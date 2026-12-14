<?php

namespace App\Modules\Logistics\Application;

use App\Modules\Logistics\Infrastructure\Models\Shipment;
use App\Modules\Orders\Infrastructure\Models\Order;

final class TrackingProgress
{
    /** Local cached evidence only. Never return cost, signer or raw evidence. */
    public static function forShipment(?Shipment $shipment, bool $history = false): ?array
    {
        if (!$shipment || blank($shipment->tracking_number)) return null;
        $empty = ['status'=>'暂不支持','updated_at'=>null,'description'=>null,'days'=>null,'events'=>[],'source'=>null];
        if (strcasecmp(trim((string)$shipment->carrier), '4PX') !== 0) return $empty;
        $empty['status'] = '未取得轨迹';
        $billing = $shipment->billingEvidence;
        $e = $billing?->raw_evidence['delivery_evidence'] ?? null;
        if (!is_array($e) || ($e['source'] ?? null) !== 'speeda_hualei_api'
            || ($e['tracking_number'] ?? null) !== trim((string)$shipment->tracking_number)) return $empty;
        $checkpoint = is_array($e['checkpoint'] ?? null) ? $e['checkpoint'] : [];
        $stage = $e['subtag'] ?? $e['tag'] ?? '';
        $status = match ($stage) {
            'Delivered'=>'已签收','Returned'=>'已退回','OutForDelivery'=>'派送中','Customs'=>'清关中',
            'Exception'=>'运输异常','InfoReceived'=>'等待揽收','InTransit'=>'运输中',default=>'未识别',
        };
        $updated = is_string($e['provider_updated_at'] ?? null) ? $e['provider_updated_at'] : null;
        $days = null;
        if ($shipment->shipped_at && $updated) {
            $end = in_array($stage,['Delivered','Returned'],true) ? substr($updated,0,10) : now()->toDateString();
            $start = $shipment->shipped_at->toDateString();
            $a = \DateTimeImmutable::createFromFormat('!Y-m-d',$start);
            $b = \DateTimeImmutable::createFromFormat('!Y-m-d',$end);
            if ($a && $b && $b >= $a) $days = (int) $a->diff($b)->days;
        }
        $events = [];
        if ($history) foreach (array_slice((array)($checkpoint['events'] ?? []),0,100) as $row) {
            if (!is_array($row) || !is_string($row['time'] ?? null) || !is_string($row['description'] ?? null)) continue;
            $events[] = ['time'=>$row['time'],'description'=>$row['description'],'location'=>is_string($row['location'] ?? null)?$row['location']:''];
        }
        return ['status'=>$status,'updated_at'=>$updated,'description'=>is_string($checkpoint['description'] ?? null)?$checkpoint['description']:null,
            'days'=>$days,'events'=>$events,'source'=>'速达华磊 API'];
    }

    /** Use existing order-scoped active package relation, never infer a root's delivery status from a sibling. */
    public static function listField(Order $order, string $field): string|int|array|null
    {
        $segments = collect([$order]);
        if ($order->relationLoaded('collaborationTrackingChildren')) {
            $children = $order->collaborationTrackingChildren;
            if ($children->contains(fn ($c)=>in_array($c->fulfillment_role,[null,'original'],true))) $segments=collect();
            $segments=$segments->concat($children);
        }
        $parts=$segments->filter(fn ($segment)=>$segment->shipment && filled($segment->shipment->tracking_number))->values();
        if ($parts->isEmpty()) return null;
        if ($parts->count()===1) return self::forShipment($parts[0]->shipment)[$field] ?? null;
        return $parts->map(fn ($segment)=>['record_id'=>$segment->shipment->id,'value'=>($segment->fulfillment_suffix ?? '主单').'：'.(self::forShipment($segment->shipment)[$field] ?? '—')])->all();
    }

    public static function detail(Order $order): array
    {
        $children=$order->fulfillmentChildren->filter(fn ($child)=>in_array($child->fulfillment_role,[null,'original','replacement'],true));
        $segments=$children->contains(fn ($child)=>in_array($child->fulfillment_role,[null,'original'],true)) ? collect() : collect([$order]);
        return $segments->concat($children)->map(function ($segment) {
            $data=self::forShipment($segment->shipment,true);
            if (!$data) return null;
            return ['order_id'=>$segment->id,'label'=>$segment->fulfillment_suffix ?? '主单','tracking_number'=>$segment->shipment->tracking_number,...$data];
        })->filter()->values()->all();
    }
}
