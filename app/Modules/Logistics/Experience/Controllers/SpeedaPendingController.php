<?php

namespace App\Modules\Logistics\Experience\Controllers;

use App\Modules\Logistics\Application\Domestic\SpeedaPendingDispatch;
use App\Modules\Logistics\Application\Domestic\SpeedaReadbackApply;
use App\Modules\Logistics\Application\Domestic\SpeedaReadbackPreview;
use App\Modules\Logistics\Infrastructure\Speeda\HualeiGateway;
use App\Modules\Orders\Infrastructure\Models\Order;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class SpeedaPendingController
{
    public function submit(Request $request, SpeedaPendingDispatch $dispatch): JsonResponse
    {
        $data = $request->validate([
            'order_ids' => ['required', 'array', 'min:1', 'max:100'],
            'order_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'preview' => ['sometimes', 'boolean'],
        ]);
        $preview = ($data['preview'] ?? true) || ! $dispatch->enabled();

        return response()->json(['preview' => $preview, 'rows' => $dispatch->submit($data['order_ids'], (int) $request->user()->id, $preview)]);
    }

    public function readback(Request $request, SpeedaReadbackPreview $readback): JsonResponse
    {
        $data = $request->validate([
            'order_ids' => ['required', 'array', 'min:1', 'max:25'],
            'order_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ]);
        try {
            return response()->json($readback->preview($data['order_ids']));
        } catch (\RuntimeException) {
            abort(409, '速达查询结果未能核实，请稍后重新查询。ERP 未修改。');
        }
    }

    public function applyReadback(Request $request, Order $order, SpeedaReadbackApply $apply): JsonResponse
    {
        $data = $request->validate([
            'review_token' => ['required', 'string', 'size:64'],
            'verified_tracking' => ['required', 'string', 'max:128', 'regex:/^[A-Za-z0-9][A-Za-z0-9._:\/+\-]*$/D'],
            'account_reviewed' => ['required', 'accepted'],
        ]);
        try {
            return response()->json($apply->apply((int) $order->id, $data['review_token'], $data['verified_tracking'], $request->user()));
        } catch (\RuntimeException) {
            abort(409, '速达回填未完成，请重新查询核对。');
        }
    }

    public function label(Order $order, HualeiGateway $gateway): Response
    {
        $manual = (bool) config('speeda_outbound.readback_label_enabled');
        abort_unless(config('speeda_outbound.label_enabled') && ($manual || app()->environment('testing')), 409, '速达面单接口尚未启用');
        abort_unless($order->shipment?->carrier === '4PX', 409, '非4PX订单不能下载速达面单');
        try {
            $pdf = $manual ? $gateway->labelForManualReadback((int) $order->id) : $gateway->labelForOrder((int) $order->id);
        } catch (\RuntimeException) {
            abort(409, '面单尚未取得或与当前订单不一致，请核对原单。');
        }

        return response($pdf, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="speeda-'.$order->id.'.pdf"', 'Cache-Control' => 'private, no-store']);
    }
}
