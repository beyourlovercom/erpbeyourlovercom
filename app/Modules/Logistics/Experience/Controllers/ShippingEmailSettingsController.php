<?php

namespace App\Modules\Logistics\Experience\Controllers;

use App\Modules\Logistics\Application\Email\ShippingEmailCenter;
use App\Modules\Logistics\Application\Email\ShippingNoticeTemplate;
use App\Modules\Logistics\Application\Email\ShippingNoticeTracking;
use App\Modules\Logistics\Application\Email\ShippingSenderDirectory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class ShippingEmailSettingsController
{
    public function update(Request $request, ShippingEmailCenter $center): JsonResponse
    {
        $data = $request->validate(['sender' => 'sometimes|string|max:254', 'scope_rules' => 'sometimes|array', 'enabled' => 'required|boolean', 'subject' => 'required|string|max:250', 'html' => 'required|string|max:30000', 'plain' => 'required|string|max:10000']);
        $data['enabled'] = $request->boolean('enabled');
        try {
            $center->save($data, (int) $request->user()->getAuthIdentifier());
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['template' => $e->getMessage()]);
        }

        return response()->json(['settings' => $center->settings($request->user()), 'records' => $center->records()]);
    }

    public function preview(Request $request): JsonResponse
    {
        $data = $request->validate(['sender' => 'sometimes|string|max:254', 'subject' => 'required|string|max:250', 'html' => 'required|string|max:30000', 'plain' => 'required|string|max:10000', 'mode' => 'required|in:domestic,usps,dhl,ups']);
        $sender = $data['sender'] ?? app(ShippingEmailCenter::class)->settings()['sender'];
        if (! app(ShippingSenderDirectory::class)->selectable($sender, $request->user())) {
            throw ValidationException::withMessages(['template' => '请选择已有授权邮箱。']);
        }
        $number = $data['mode'] === 'domestic' ? 'WY300601790594' : 'DEMO-TRACKING-NUMBER';
        // Real resolver rejects placeholder data. Preview deliberately uses
        // a synthetic valid-shaped number, never a live tracking lookup.
        if ($data['mode'] !== 'domestic') {
            $number = 'PREVIEW123456789';
        }
        $carrier = match ($data['mode']) {
            'domestic' => '4PX','usps' => 'USPS','dhl' => 'DHL','ups' => 'UPS'
        };
        $link = ShippingNoticeTracking::link($carrier, $number, $data['mode'] === 'domestic');
        try {
            $render = ShippingNoticeTemplate::render($data, ['recipient' => 'preview@example.invalid', 'order_number' => '#BYL-DEMO-001',
                'tracking_number' => $number, ...$link, 'items' => [['name' => 'Sample Product A', 'sku' => 'DEMO-SKU-001'], ['name' => 'Sample Product B', 'sku' => 'DEMO-SKU-002']]]);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['template' => $e->getMessage()]);
        }
        unset($render['to']);

        return response()->json(['from' => $sender, 'reply_to' => ShippingNoticeTemplate::REPLY_TO, ...$render, 'simulated' => true]);
    }
}
