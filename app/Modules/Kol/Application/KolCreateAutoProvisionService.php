<?php

namespace App\Modules\Kol\Application;

use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Kol\Application\AffiliateWp\ConnectorResponse;
use App\Modules\Kol\Application\AffiliateWp\CouponProvisioningService;
use App\Modules\Kol\Application\AffiliateWp\KolCouponExpiry;
use App\Modules\Kol\Application\AffiliateWp\KolProvisioningService;
use App\Modules\Kol\Application\Approval\KolApprovalService;
use App\Modules\Kol\Application\Contracts\AffiliateWpGateway;
use App\Modules\Kol\Application\Email\WelcomeMailCenter;
use App\Modules\Kol\Infrastructure\Models\Kol;
use App\Modules\Kol\Infrastructure\Models\KolAffiliateAccount;
use App\Modules\Kol\Infrastructure\Models\KolAffiliateCoupon;
use App\Modules\NotificationCenter\Application\NotificationPublisher;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class KolCreateAutoProvisionService
{
    public function __construct(
        private readonly KolService $kols,
        private readonly KolApprovalService $approvals,
        private readonly KolProvisioningService $affiliates,
        private readonly CouponProvisioningService $coupons,
        private readonly AffiliateWpGateway $gateway,
        private readonly NotificationPublisher $notifications,
        private readonly KolHistoricalAccountBinding $historical,
    ) {}

    /** @return array{kol:Kol,success:bool,affiliate_status:?string,coupon_status:?string} */
    public function create(
        array $data,
        array $socialAccounts,
        array $salesPerformanceEntries,
        #[\SensitiveParameter] string $password,
        string $couponCode,
        string $username,
        Authenticatable $actor,
        ?string $affiliateName = null,
        ?string $affiliateUrlSlug = null,
        ?string $couponExpiryDate = null,
        bool $reuseExisting = false,
    ): array {
        if (! KolScope::canOperate($actor)) {
            throw new AuthorizationException('KOL operation permission is required.');
        }

        if (config('kol.create_auto_provision.local_first', false)) {
            return app(KolAccountOnboardingV2::class)->save($data, $socialAccounts, $salesPerformanceEntries, $password, $couponCode, $username, $actor, $affiliateName, $affiliateUrlSlug, $couponExpiryDate, $reuseExisting);
        }

        // Duplicate KOL identity is rejected before any ERP, WordPress or Coupon write.
        if (KolDuplicateIdentity::find($username, (string) ($data['display_name'] ?? ''))) {
            throw ValidationException::withMessages([
                'wordpress_username' => '已经存在这个网红，是否重复创建账号？请先核查已有网红档案，禁止重复开户。',
            ]);
        }

        $profile = KolProvisioningService::resolveAffiliateProfile($affiliateName, $affiliateUrlSlug, $username);
        $email = mb_strtolower(trim((string) ($data['contact_email'] ?? '')));
        $code = trim($couponCode);
        $connectionKey = (string) ($this->gateway->descriptor()['connection_key'] ?? '');
        if ($connectionKey === '') {
            throw ValidationException::withMessages(['contact_email' => 'WordPress Connector 尚未配置，无法完成自动建号。']);
        }

        $historical = $this->historical->bindIfPresent($connectionKey, $username, $data, $socialAccounts, $salesPerformanceEntries, $actor);
        if ($historical !== null) {
            return $historical;
        }
        // New signup retains its original policy. Explicit reuse requests do not require new credentials.
        $couponPolicy = $reuseExisting ? null : $this->couponPolicy();
        $existing = $this->preflight($connectionKey, $email, $code, $reuseExisting);
        if ($existing !== null) {
            return $this->historical->bindFromProvider($connectionKey, $username, $data, $socialAccounts, $salesPerformanceEntries, $actor, $existing);
        }
        if ($reuseExisting || mb_strlen($password) < 7 || ! preg_match('/^[A-Za-z]/', $password) || $code === '') {
            throw ValidationException::withMessages(['wordpress_username' => '历史账号状态已变化，请重新查重后再创建。']);
        }

        $center = WelcomeMailCenter::active();
        if ($center) {
            try {
                app(WelcomeMailCenter::class)->assertReady();
                $health = $this->gateway->health();
                if (! $health->ok || $health->connectionKey !== $connectionKey || ($health->data['email_center_ready'] ?? false) !== true) {
                    throw new RuntimeException('WELCOME_PROVIDER_NOT_READY');
                }
            } catch (\Throwable) {
                throw ValidationException::withMessages(['contact_email' => '邮件中心尚未就绪，开户未执行，请联系管理员。']);
            }
        }

        /** @var Kol $kol */
        $kol = $this->kols->create($data, $socialAccounts, $actor, $salesPerformanceEntries, false);
        $this->approvals->approveVerifiedCreate($kol, $actor);

        return $this->provisionSavedNew($kol, $actor, $connectionKey, $email, $code, $username, $profile, $couponExpiryDate, $password, $couponPolicy, $center);
    }

    /** Existing strict provisioning pipeline, shared by the local-first background worker. */
    public function provisionSavedNew(Kol $kol, Authenticatable $actor, string $connectionKey, string $email, string $code, string $username, array $profile, ?string $couponExpiryDate, #[\SensitiveParameter] string $password, array $couponPolicy, bool $center): array
    {
        if (! KolScope::canOperate($actor) || (int) $kol->owner_id !== (int) $actor->getAuthIdentifier() && ! KolScope::isAllScope($actor)) {
            throw new AuthorizationException('KOL operation permission is required.');
        }

        $affiliate = null;
        $coupon = null;
        $nativeWelcome = (bool) config('kol.create_auto_provision.native_welcome', false);
        try {
            $affiliate = $this->affiliates->provisionForCreate($connectionKey, (int) $kol->getKey(), $actor, $password, $username, $profile['name'], $profile['slug']);
            if (! $nativeWelcome && ! $center) {
                unset($password);
            }
            if ($affiliate->provisioning_status !== 'active') {
                return $this->needsAttention(
                    $kol,
                    $actor,
                    'affiliate_'.$affiliate->provisioning_status,
                    $affiliate->provisioning_status,
                    null,
                );
            }

            $coupon = $this->coupons->provisionForCreate($connectionKey, [
                'kol_id' => (int) $kol->getKey(),
                'code' => $code,
                'discount_type' => $couponPolicy['discount_type'],
                'amount' => $couponPolicy['amount'],
                'expiry' => KolCouponExpiry::resolve($kol->joined_at?->format('Y-m-d'), $couponExpiryDate),
            ], $actor, $nativeWelcome && ! $center ? $password : null);

            if ($coupon->provisioning_status !== 'active') {
                return $this->needsAttention(
                    $kol,
                    $actor,
                    'coupon_'.$coupon->provisioning_status,
                    'active',
                    $coupon->provisioning_status,
                );
            }
            if ($center) {
                // Mail failure must never undo successful account/coupon provisioning.
                try {
                    $identity = $this->gateway->checkAffiliateIdentity($email);
                    if ($identity->ok && $identity->connectionKey === $connectionKey
                        && ($identity->data['available'] ?? null) === false
                        && (int) ($identity->data['wp_user_id'] ?? 0) === (int) $affiliate->wordpress_user_id
                        && (int) ($identity->data['affiliate_id'] ?? 0) === (int) $affiliate->affiliate_id) {
                        $affiliate->update(['wordpress_user_email' => $email]);
                    } else {
                        $affiliate->wordpress_user_email = null;
                    }
                    $mailStatus = app(WelcomeMailCenter::class)->enqueue($kol, $affiliate, $coupon, $password);
                } catch (\Throwable) {
                    $mailStatus = 'needs_review';
                }
                if ($mailStatus === 'needs_review') {
                    $coupon->update(['last_error_code' => 'WELCOME_QUEUE_NEEDS_REVIEW', 'last_error_message' => '账号及优惠码已创建；邮件任务需要人工核查，不要重复开户。']);
                }
            }
            unset($password);
            if ($coupon->last_error_code === 'WELCOME_MAIL_NEEDS_REVIEW') {
                return $this->needsAttention($kol, $actor, 'welcome_mail_needs_review', 'active', 'active');
            }
        } catch (DomainException|RuntimeException $exception) {
            unset($password);
            report($exception);

            return $this->needsAttention(
                $kol,
                $actor,
                'provider_provision_failed',
                $affiliate?->provisioning_status,
                $coupon?->provisioning_status,
            );
        }

        $this->notifySuccess($kol, $actor, $affiliate, $coupon);

        return [
            'kol' => $kol->fresh(),
            'success' => true,
            'affiliate_status' => $affiliate->provisioning_status,
            'coupon_status' => $coupon->provisioning_status,
        ];
    }

    private function preflight(string $connectionKey, string $email, string $code, bool $reuseExisting): ?ConnectorResponse
    {
        if (Kol::query()->whereRaw('LOWER(TRIM(contact_email)) = ?', [$email])->exists()) {
            throw ValidationException::withMessages(['contact_email' => '该邮箱已经属于现有 ERP KOL。']);
        }
        if (KolAffiliateAccount::query()->where('connection_key', $connectionKey)
            ->where(fn ($q) => $q->whereRaw('LOWER(TRIM(email)) = ?', [$email])
                ->orWhereRaw('LOWER(TRIM(wordpress_user_email)) = ?', [$email]))
            ->exists()) {
            throw ValidationException::withMessages(['contact_email' => '该邮箱已经存在于 ERP Affiliate mirror，自动建号已阻止。']);
        }

        try {
            $identity = $this->gateway->checkAffiliateIdentity($email);
        } catch (RuntimeException $exception) {
            report($exception);
            throw ValidationException::withMessages(['contact_email' => '无法完成 WordPress / AffiliateWP 实时邮箱检查，请稍后重试。']);
        }
        $identityData = is_array($identity->data) ? $identity->data : [];
        if ($identity->ok && $identity->connectionKey === $connectionKey
            && ($identityData['available'] ?? null) === false
            && (int) ($identityData['wp_user_id'] ?? $identityData['wordpress_user_id'] ?? 0) > 0
            && (int) ($identityData['affiliate_id'] ?? 0) > 0) {
            return $identity;
        }
        if (! $identity->ok || $identity->connectionKey !== $connectionKey || ($identityData['available'] ?? null) !== true) {
            throw ValidationException::withMessages(['contact_email' => '该邮箱已存在 WordPress / AffiliateWP 账户，自动建号已阻止。']);
        }

        if ($reuseExisting || $code === '') {
            throw ValidationException::withMessages(['contact_email' => '未发现完整的历史官网账号，请核对邮箱或选择正常新建。']);
        }
        $normalizedCode = mb_strtolower(trim($code));
        if (KolAffiliateCoupon::query()->where('connection_key', $connectionKey)->where('normalized_code', $normalizedCode)->exists()) {
            throw ValidationException::withMessages(['affiliate_coupon_code' => '该 Code 已存在于 ERP Coupon mirror。']);
        }

        try {
            $couponCheck = $this->gateway->checkCoupon($code);
        } catch (RuntimeException $exception) {
            report($exception);
            throw ValidationException::withMessages(['affiliate_coupon_code' => '无法完成 WooCommerce 实时 Code 检查，请稍后重试。']);
        }
        $couponData = is_array($couponCheck->data) ? $couponCheck->data : [];
        if (($couponData['available'] ?? null) !== true) {
            throw ValidationException::withMessages(['affiliate_coupon_code' => '该 Code 已存在 WordPress / WooCommerce，自动创建已阻止。']);
        }

        return null;
    }

    /** @return array{discount_type:string,amount:string} */
    public function couponPolicy(): array
    {
        $type = (string) config('kol.create_auto_provision.coupon_discount_type', 'percent');
        $amount = trim((string) config('kol.create_auto_provision.coupon_amount', ''));
        if (! in_array($type, ['percent', 'fixed_cart', 'fixed_product'], true)
            || ! preg_match('/^(?:0|[1-9]\d*)(?:\.\d{1,6})?$/', $amount)) {
            throw ValidationException::withMessages(['affiliate_coupon_code' => 'KOL 自动 Coupon 策略尚未配置，请联系管理员。']);
        }
        if ($type === 'percent' && (float) $amount > 100) {
            throw ValidationException::withMessages(['affiliate_coupon_code' => 'KOL 自动 Coupon 百分比配置无效。']);
        }

        if ((config('kol.create_auto_provision.native_welcome', false) || WelcomeMailCenter::active()) && ($type !== 'percent' || (float) $amount !== 20.0)) {
            throw ValidationException::withMessages(['affiliate_coupon_code' => '欢迎邮件标注粉丝折扣 20%，请先核对 Coupon 策略。']);
        }

        return [
            'discount_type' => $type,
            'amount' => $amount,
        ];
    }

    /** @return array{kol:Kol,success:bool,affiliate_status:?string,coupon_status:?string} */
    private function needsAttention(
        Kol $kol,
        Authenticatable $actor,
        string $reasonCode,
        ?string $affiliateStatus,
        ?string $couponStatus,
    ): array {
        $this->approvals->markCreateNeedsAttention($kol, $actor, $reasonCode);
        $kol->refresh();

        $affiliate = KolAffiliateAccount::query()->where('kol_id', $kol->getKey())->latest('id')->first();
        $coupon = KolAffiliateCoupon::query()->where('kol_id', $kol->getKey())->latest('id')->first();
        $stage = match (true) {
            $reasonCode === 'welcome_mail_needs_review' => '账号及优惠码已创建，欢迎邮件未确认发送',
            $affiliateStatus !== 'active' => 'AffiliateWP 账号未确认 Active',
            $couponStatus === 'metadata_sync_failed' => '优惠码已创建，WooCommerce 描述或有效期核验未完成；只重试现有优惠码设置',
            default => 'WooCommerce Coupon 未确认创建成功',
        };
        $errorCode = (string) ($affiliateStatus !== 'active' ? $affiliate?->last_error_code : $coupon?->last_error_code);
        $errorCode = $errorCode !== '' ? $errorCode : $reasonCode;
        // The notification never contains a password, connector token or raw provider response.
        $failureSummary = $stage.'；错误码 '.$errorCode;
        $message = $kol->display_name.'（ERP KOL #'.$kol->getKey().'）自动开户失败：'.$failureSummary
            .'。Affiliate 状态 '.($affiliateStatus ?? '未完成').'，Coupon 状态 '.($couponStatus ?? '未创建')
            .'。请打开 ERP 网红详情并进入 WordPress 后台核查；禁止重复创建账号。';

        $payload = [
            'category' => 'kol',
            'title' => '网红自动开户失败 · 需核查 WordPress',
            'message' => $message,
            'action_url' => '/kol/library/'.$kol->getKey(),
            'entity_type' => 'kol',
            'entity_id' => $kol->getKey(),
            'actor_name' => $actor instanceof User ? $actor->name : null,
            'related_links' => [[
                'label' => 'KOL',
                'value' => '#'.$kol->getKey(),
                'url' => '/kol/library/'.$kol->getKey(),
            ]],
        ];

        if ($actor instanceof User) {
            $this->notifications->publishToUser($actor, [...$payload, 'required_permission' => 'kol.operate']);
        }
        $this->notifications->publishToPermission('kol.affiliates.manage', $payload, (int) $actor->getAuthIdentifier());

        return [
            'kol' => $kol,
            'success' => false,
            'affiliate_status' => $affiliateStatus,
            'coupon_status' => $couponStatus,
            'failure_summary' => $failureSummary,
        ];
    }

    private function notifySuccess(Kol $kol, Authenticatable $actor, object $affiliate, object $coupon): void
    {
        if (! $actor instanceof User) {
            return;
        }

        $this->notifications->publishToUser($actor, [
            'category' => 'kol',
            'title' => 'KOL 自动开通完成',
            'message' => $kol->display_name.' 已创建并自动通过审批，WordPress / AffiliateWP / Coupon 均已完成 read-back。',
            'action_url' => '/kol/library/'.$kol->getKey(),
            'required_permission' => 'kol.operate',
            'entity_type' => 'kol',
            'entity_id' => $kol->getKey(),
            'actor_name' => $actor->name,
            'related_links' => [[
                'label' => 'KOL',
                'value' => '#'.$kol->getKey(),
                'url' => '/kol/library/'.$kol->getKey(),
            ]],
        ]);
    }
}
