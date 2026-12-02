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
        abort_unless(self::allows($actor, $action), 403, '无相应操作权限');
        $scope = self::scope($order, $actor, $action, $payload, $facts, $warnings);
        self::requireConfirmation($scope, $warnings, $token);
        app(AuditRecorder::class)->record(
            AuditActor::user($actor, AuditSource::Web), 'logistics.manual_business_risk_confirmed',
            get_class($order), $order->getKey(), after: [
                'operation' => $action, 'risks' => $warnings,
                'confirmed_at_beijing' => now('Asia/Shanghai')->format('Y-m-d H:i:s'),
            ], reason: 'explicit_staff_business_decision');
    }

    /** Issue exact row grants only after one explicit, actor-bound batch confirmation. */
    public static function confirmBatch(Authenticatable $actor, string $action, string $fileToken, array $descriptors, ?string $token): array
    {
        abort_unless(DB::transactionLevel() > 0, 500, '风险确认必须处于业务事务内。');
        abort_unless(self::allows($actor, $action), 403, '无相应操作权限');
        if ($descriptors === []) {
            return [];
        }
        $scopes = [];
        $warnings = [];
        foreach ($descriptors as $descriptor) {
            $order = $descriptor['order'];
            $scopes[(int) $order->getKey()] = self::scope($order, $actor, $descriptor['action'], $descriptor['payload'], $descriptor['facts'], $descriptor['warnings']);
            foreach ($descriptor['warnings'] as $warning) {
                $warnings[] = $order->erp_order_id.'：'.$warning;
            }
        }
        ksort($scopes);
        $scope = hash('sha256', json_encode([(string) $actor->getAuthIdentifier(), $action, $fileToken, $scopes], JSON_THROW_ON_ERROR));
        self::requireConfirmation($scope, $warnings, $token);

        // Row confirmations are subsequently checked again against locked current facts.
        return array_map(fn (string $rowScope) => self::issue($rowScope), $scopes);
    }

    private static function allows(Authenticatable $actor, string $action): bool
    {
        return match ($action) {
            'order_operational_archive', 'order_operational_archive_batch' => $actor->can('orders.view') && $actor->can('orders.archive'),
            'website_tracking_recovery' => app(LogisticsTrackingPushAccess::class)->allows($actor),
            default => app(LogisticsExecutionAccess::class)->allows($actor),
        };
    }

    private static function scope(Model $order, Authenticatable $actor, string $action, array $payload, array $facts, array $warnings): string
    {
        return hash('sha256', json_encode([(string) $actor->getAuthIdentifier(), (int) $order->getKey(), $action, $payload, $facts, $warnings], JSON_THROW_ON_ERROR));
    }

    private static function issue(string $scope): string
    {
        return Crypt::encryptString(json_encode(['scope' => $scope, 'expires' => now()->addMinutes(10)->timestamp], JSON_THROW_ON_ERROR));
    }

    private static function requireConfirmation(string $scope, array $warnings, ?string $token): void
    {
        $confirmed = false;
        if ($token !== null) {
            try {
                $prior = json_decode(Crypt::decryptString($token), true, 512, JSON_THROW_ON_ERROR);
                $confirmed = is_array($prior) && is_string($prior['scope'] ?? null)
                    && hash_equals($scope, $prior['scope']) && (int) ($prior['expires'] ?? 0) >= now()->timestamp;
            } catch (DecryptException|\JsonException) {
                // Altered or unrelated confirmations do not authorize a write.
            }
        }
        if (! $confirmed) {
            throw new ManualBusinessRiskRequired($warnings, self::issue($scope));
        }
    }
}
