<?php

namespace App\Modules\Logistics\Application;

use App\Modules\Audit\Application\AuditActor;
use App\Modules\Audit\Application\AuditSource;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/** Action-specific confirmation of ordinary business risks. Not a gate bypass. */
final class ManualBusinessRisk
{
    public static function confirm(Model $order, Authenticatable $actor, string $action, array $payload, array $facts, array $warnings, ?string $token): void
    {
        abort_unless(DB::transactionLevel() > 0, 500, '风险确认必须处于业务事务内。');
        abort_unless($action === 'website_tracking_recovery'
            ? app(LogisticsTrackingPushAccess::class)->allows($actor)
            : app(LogisticsExecutionAccess::class)->allows($actor), 403, '无相应操作权限');
        $scope = hash('sha256', json_encode([(string) $actor->getAuthIdentifier(), (int) $order->getKey(), $action, $payload, $facts, $warnings], JSON_THROW_ON_ERROR));
        $confirmed = false;
        if ($token !== null) {
            try {
                $prior = json_decode(Crypt::decryptString($token), true, 512, JSON_THROW_ON_ERROR);
                $confirmed = is_array($prior) && is_string($prior['scope'] ?? null)
                    && hash_equals($scope, $prior['scope']) && (int) ($prior['expires'] ?? 0) >= now()->timestamp;
            } catch (DecryptException|\JsonException) {
                // Expired, altered or unrelated confirmation never authorizes a write.
            }
        }
        if (! $confirmed) {
            throw new ManualBusinessRiskRequired($warnings, Crypt::encryptString(json_encode([
                'scope' => $scope, 'expires' => now()->addMinutes(10)->timestamp,
            ], JSON_THROW_ON_ERROR)));
        }
        app(AuditRecorder::class)->record(
            AuditActor::user($actor, AuditSource::Web), 'logistics.manual_business_risk_confirmed',
            get_class($order), $order->getKey(), after: [
                'operation' => $action, 'risks' => $warnings,
                'confirmed_at_beijing' => now('Asia/Shanghai')->format('Y-m-d H:i:s'),
            ], reason: 'explicit_staff_business_decision');
    }
}
