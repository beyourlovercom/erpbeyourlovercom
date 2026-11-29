<?php

namespace App\Modules\Kol\Experience\Controllers;

use App\Modules\Kol\Application\Contracts\AffiliateWpGateway;
use App\Modules\Kol\Application\Contracts\WooEmailManagementGateway;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

final class WooEmailManagementController
{
    public function __invoke(Request $request, WooEmailManagementGateway $gateway, AffiliateWpGateway $identity)
    {
        $data = $request->validate([
            'operation' => 'required|in:appearance,update_appearance,update,preview,test',
            'email_id' => 'required_if:operation,update,preview,test|string|max:100|regex:/^[a-z0-9_-]+$/D',
            'field' => 'required_if:operation,update,update_appearance|string|max:100|regex:/^[a-z0-9_-]+$/D',
            'revision' => 'required_if:operation,update,update_appearance|string|size:64|regex:/^[a-f0-9]+$/D',
            'value' => 'present_if:operation,update,update_appearance|nullable|string|max:12000',
            'recipient' => 'required_if:operation,test|email:rfc|max:254',
        ]);
        $op = $data['operation'];
        $keys = match ($op) {
            'appearance' => ['operation'],
            'update_appearance' => ['operation', 'field', 'revision', 'value'],
            'update' => ['operation', 'email_id', 'field', 'revision', 'value'],
            'preview' => ['operation', 'email_id'],
            'test' => ['operation', 'email_id', 'recipient'],
        };
        $data = array_intersect_key($data, array_flip($keys));
        if (array_key_exists('value', $data) && $data['value'] === null) {
            $data['value'] = '';
        }
        $write = in_array($op, ['update', 'update_appearance', 'test'], true);
        if ($write && ! config('kol.woo_email_management.enabled', false)) {
            return response()->json(['message' => '官网邮件写入尚未开放。'], 503);
        }
        if ($op === 'test' && (! is_string(config('kol.woo_email_management.test_recipient')) || strcasecmp($data['recipient'], config('kol.woo_email_management.test_recipient')) !== 0)) {
            return response()->json(['message' => '仅允许配置的专用测试邮箱。'], 422);
        }
        try {
            $result = $gateway->manageWooEmail($data);
            if (! $result->ok || $result->connectionKey !== ($identity->descriptor()['connection_key'] ?? null) || ! is_array($result->data)) {
                throw new \RuntimeException('Invalid response');
            }
            // Audit metadata only, never rendered messages, recipient values or raw input.
            if ($write) {
                Log::info('官网邮件配置操作', ['actor_id' => $request->user()->getAuthIdentifier(), 'beijing_time' => now('Asia/Shanghai')->format('Y-m-d H:i:s'), 'operation' => $op, 'email_id' => $data['email_id'] ?? null, 'field' => $data['field'] ?? null, 'request_id' => $result->requestId]);
            }

            return response()->json(['data' => $result->data]);
        } catch (Throwable) {
            return response()->json(['message' => '操作未确认，请重新同步官网配置核查；不要重复发送测试邮件。'], 409);
        }
    }
}
