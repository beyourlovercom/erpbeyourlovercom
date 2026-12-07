<?php

namespace App\Modules\Kol\Application;

use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Kol\Application\AffiliateWp\KolProvisioningService;
use App\Modules\Kol\Application\Approval\KolApprovalService;
use App\Modules\Kol\Application\Contracts\AffiliateWpGateway;
use App\Modules\Kol\Application\Email\WelcomeMailCenter;
use App\Modules\Kol\Infrastructure\Models\Kol;
use App\Modules\Kol\Infrastructure\Models\KolAffiliateAccount;
use App\Modules\Kol\Infrastructure\Models\KolAffiliateCoupon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class KolAccountOnboardingV2
{
    public function __construct(
        private readonly KolService $kols,
        private readonly KolApprovalService $approvals,
        private readonly AffiliateWpGateway $gateway,
    ) {}

    private function secrets()
    {
        return Cache::store(app()->environment('production') ? 'redis' : config('cache.default'));
    }

    public function save(array $data, array $social, array $sales, #[\SensitiveParameter] string $password, string $code, string $username, Authenticatable $actor, ?string $name, ?string $slug, ?string $expiry, bool $reuse): array
    {
        if (! KolScope::canOperate($actor)) {
            throw new AuthorizationException('KOL operation permission is required.');
        }
        $email = mb_strtolower(trim((string) $data['contact_email']));
        $id = (string) Str::uuid();
        $duplicate = KolDuplicateIdentity::find($username, (string) $data['display_name']) !== null
            || Kol::query()->whereRaw('LOWER(TRIM(contact_email)) = ?', [$email])->exists();
        $secretReady = false;
        if (! $duplicate && $password !== '') {
            try {
                $secretReady = $this->secrets()->put('kol:onboarding:'.$id, Crypt::encryptString($password), now()->addMinutes(30));
            } catch (Throwable) {
                // A credential-store outage must not prevent the local save.
            }
        }
        unset($password);
        try {
            $kol = DB::transaction(function () use ($data, $social, $sales, $actor, $id, $duplicate, $email, $code, $username, $name, $slug, $expiry, $reuse, $secretReady): Kol {
                $kol = $this->kols->create($data, $social, $actor, $sales);
                DB::table('kol_account_onboarding_runs')->insert([
                    'id' => $id,
                    'kol_id' => $kol->getKey(),
                    'actor_id' => $actor->getAuthIdentifier(),
                    'status' => $duplicate ? 'needs_review' : 'queued',
                    'result_code' => $duplicate ? 'LOCAL_DUPLICATE_NO_EXTERNAL_WRITE' : null,
                    'request_metadata' => json_encode([
                        'email_hash' => hash('sha256', $email),
                        'username' => $username,
                        'name' => $name,
                        'slug' => $slug,
                        'coupon' => trim($code),
                        'expiry' => $expiry,
                        'reuse_only' => $reuse,
                        'secret_ready' => $secretReady,
                    ], JSON_THROW_ON_ERROR),
                    'next_attempt_at' => now(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                return $kol;
            });
        } catch (Throwable $e) {
            $this->forget($id);
            throw $e;
        }

        return ['kol' => $kol, 'success' => true, 'affiliate_status' => null, 'coupon_status' => null, 'account_onboarding_status' => $duplicate ? 'needs_review' : 'queued'];
    }

    public function drain(): int
    {
        if (! config('kol.create_auto_provision.local_first', false)) {
            return 0;
        }
        // A killed worker is an uncertain outcome. Do not silently repeat mutations.
        DB::table('kol_account_onboarding_runs')->where('status', 'running')->where('updated_at', '<', now()->subMinutes(20))
            ->update(['status' => 'needs_review', 'result_code' => 'WORKER_INTERRUPTED_RECONCILE', 'updated_at' => now()]);
        $runs = DB::table('kol_account_onboarding_runs')->where('status', 'queued')->where('next_attempt_at', '<=', now())->orderBy('created_at')->limit(5)->get();
        foreach ($runs as $run) {
            $claimed = DB::table('kol_account_onboarding_runs')->where('id', $run->id)->where('status', 'queued')->update([
                'status' => 'running', 'attempts' => DB::raw('attempts + 1'), 'updated_at' => now(),
            ]);
            if ($claimed !== 1) {
                continue;
            }
            $this->process($run);
        }

        return $runs->count();
    }

    private function process(object $run): void
    {
        $mutating = false;
        try {
            $meta = json_decode($run->request_metadata, true, 512, JSON_THROW_ON_ERROR);
            $kol = Kol::query()->findOrFail($run->kol_id);
            $actor = User::query()->find($run->actor_id);
            $email = mb_strtolower(trim((string) $kol->contact_email));
            if (! $actor || ! $actor->is_active || ! KolScope::canOperate($actor)
                || (! KolScope::isAllScope($actor) && (int) $kol->owner_id !== (int) $actor->getKey())
                || $kol->archived_at !== null || $kol->status !== 'active'
                || $kol->approval_status === 'rejected'
                || ! hash_equals($meta['email_hash'], hash('sha256', $email))) {
                $this->finish($run, 'needs_review', 'SCOPE_OR_IDENTITY_CHANGED');

                return;
            }
            $duplicate = KolDuplicateIdentity::find($meta['username'], (string) $kol->display_name);
            if (($duplicate && (int) $duplicate->getKey() !== (int) $kol->getKey())
                || Kol::query()->where('id', '!=', $kol->getKey())->whereRaw('LOWER(TRIM(contact_email)) = ?', [$email])->exists()) {
                $this->finish($run, 'needs_review', 'LOCAL_DUPLICATE_NO_EXTERNAL_WRITE');

                return;
            }
            $connection = (string) ($this->gateway->descriptor()['connection_key'] ?? '');
            if ($connection !== KolAffiliateIdentity::CONNECTION_KEY) {
                throw new RuntimeException('Unexpected connector');
            }
            $identity = $this->gateway->checkAffiliateIdentity($email);
            if (! $identity->ok || $identity->connectionKey !== $connection || ! is_array($identity->data) || ! is_bool($identity->data['available'] ?? null)) {
                throw new RuntimeException('Unverified identity');
            }
            if ($identity->data['available'] === false) {
                $wpId = (int) ($identity->data['wp_user_id'] ?? 0);
                $login = (string) ($identity->data['user_login'] ?? '');
                $affiliateId = (int) ($identity->data['affiliate_id'] ?? 0);
                if ($wpId <= 0 || $login === '') {
                    $this->finish($run, 'needs_review', 'VERIFIED_REUSE_CONTRACT_REQUIRED');

                    return;
                }
                $conflict = KolAffiliateAccount::query()->where('connection_key', $connection)
                    ->where(fn ($q) => $q->where('wordpress_user_id', $wpId)->when($affiliateId > 0, fn ($q) => $q->orWhere('affiliate_id', $affiliateId)))
                    ->whereNotNull('kol_id')->where('kol_id', '!=', $kol->getKey())->exists();
                if ($conflict) {
                    $this->finish($run, 'needs_review', 'AFFILIATE_BOUND_TO_OTHER_KOL');

                    return;
                }
                // The new signed contract verifies the exact WP user again at the provider.
                $mutating = true;
                $response = $this->gateway->provisionAffiliate([
                    'erp_kol_id' => (int) $kol->getKey(),
                    'email' => $email,
                    'display_name' => $meta['name'] ?: $login,
                    'preferred_username' => $login,
                    'requested_affiliate_status' => 'active',
                    'payment_email' => $email,
                    'existing_account_policy' => 'reuse_verified',
                    'expected_wp_user_id' => $wpId,
                ], 'kol-v2-'.$run->id);
                $result = $response->data;
                if (! $response->ok || $response->connectionKey !== $connection || ! is_array($result)
                    || (int) ($result['wp_user_id'] ?? 0) !== $wpId || (int) ($result['affiliate_id'] ?? 0) <= 0
                    || ($affiliateId > 0 && (int) $result['affiliate_id'] !== $affiliateId)) {
                    throw new RuntimeException('Reuse readback mismatch');
                }
                $verified = $this->gateway->checkAffiliateIdentity($email);
                $status = (string) ($result['affiliate_status'] ?? '');
                if (! $verified->ok || $verified->connectionKey !== $connection || ($verified->data['available'] ?? null) !== false
                    || (int) ($verified->data['wp_user_id'] ?? 0) !== $wpId
                    || (int) ($verified->data['affiliate_id'] ?? 0) !== (int) $result['affiliate_id']
                    || ($verified->data['affiliate_status'] ?? null) !== $status || $status === '') {
                    throw new RuntimeException('Reuse verification mismatch');
                }
                DB::transaction(function () use ($kol, $connection, $wpId, $login, $email, $result, $status): void {
                    $affiliateId = (int) $result['affiliate_id'];
                    $account = KolAffiliateAccount::query()->where('connection_key', $connection)->where('affiliate_id', $affiliateId)->lockForUpdate()->first();
                    $other = KolAffiliateAccount::query()->where('connection_key', $connection)->where('kol_id', $kol->getKey())->lockForUpdate()->first();
                    if (($account && $account->kol_id !== null && (int) $account->kol_id !== (int) $kol->getKey())
                        || ($account && $account->wordpress_user_id !== null && (int) $account->wordpress_user_id !== $wpId)
                        || ($other && (! $account || $other->getKey() !== $account->getKey()))) {
                        throw new RuntimeException('Local binding conflict');
                    }
                    $account ??= new KolAffiliateAccount(['connection_key' => $connection, 'affiliate_id' => $affiliateId, 'origin' => 'external_sync']);
                    $account->fill([
                        'kol_id' => $kol->getKey(), 'wordpress_user_id' => $wpId, 'wordpress_user_login' => $login,
                        'wordpress_user_email' => $email, 'provider_status' => $status,
                        'provisioning_status' => $status === 'active' ? 'active' : 'not_requested',
                        'sync_status' => 'synced', 'reconciliation_status' => 'present',
                        'last_synced_at' => now(), 'last_successful_sync_at' => now(),
                    ])->save();
                    KolAffiliateCoupon::query()->where('connection_key', $connection)->where('affiliate_id', $affiliateId)
                        ->whereNull('kol_id')->where('reconciliation_status', 'present')->update(['kol_id' => $kol->getKey()]);
                });
                $this->finish($run, $status === 'active' ? 'complete' : 'needs_review', $affiliateId > 0 ? 'EXISTING_AFFILIATE_LINKED' : 'EXISTING_WP_AFFILIATE_CREATED');

                return;
            }
            $password = '';
            if ($meta['secret_ready']) {
                try {
                    $encrypted = $this->secrets()->get('kol:onboarding:'.$run->id);
                    $password = is_string($encrypted) ? Crypt::decryptString($encrypted) : '';
                } catch (Throwable) {
                }
            }
            if ($meta['reuse_only'] || mb_strlen($password) < 7 || ! preg_match('/^[A-Za-z]/', $password) || $meta['coupon'] === '') {
                $this->finish($run, 'needs_review', 'NEW_ACCOUNT_CREDENTIALS_REQUIRED');

                return;
            }
            if (KolAffiliateAccount::query()->where('connection_key', $connection)->where(fn ($q) => $q->whereRaw('LOWER(TRIM(email)) = ?', [$email])->orWhereRaw('LOWER(TRIM(wordpress_user_email)) = ?', [$email]))->exists()) {
                $this->finish($run, 'needs_review', 'MIRROR_IDENTITY_CONFLICT');

                return;
            }
            if (KolAffiliateCoupon::query()->where('connection_key', $connection)->where('normalized_code', mb_strtolower($meta['coupon']))->exists()) {
                $this->finish($run, 'needs_review', 'COUPON_UNAVAILABLE');

                return;
            }
            $coupon = $this->gateway->checkCoupon($meta['coupon']);
            if (! $coupon->ok || $coupon->connectionKey !== $connection || ($coupon->data['available'] ?? null) !== true) {
                $this->finish($run, 'needs_review', 'COUPON_UNAVAILABLE');

                return;
            }
            $legacy = app(KolCreateAutoProvisionService::class);
            $policy = $legacy->couponPolicy();
            $center = WelcomeMailCenter::active();
            if ($center) {
                app(WelcomeMailCenter::class)->assertReady();
                $health = $this->gateway->health();
                if (! $health->ok || $health->connectionKey !== $connection || ($health->data['email_center_ready'] ?? false) !== true) {
                    throw new RuntimeException('Welcome provider not ready');
                }
            }
            $profile = KolProvisioningService::resolveAffiliateProfile($meta['name'], $meta['slug'], $meta['username']);
            // Preserve the established new-account approval and welcome pipeline.
            $this->approvals->approveVerifiedCreate($kol, $actor);
            $mutating = true;
            $result = $legacy->provisionSavedNew($kol, $actor, $connection, $email, $meta['coupon'], $meta['username'], $profile, $meta['expiry'], $password, $policy, $center);
            unset($password);
            $this->finish($run, $result['success'] ? 'complete' : 'needs_review', $result['success'] ? 'NEW_ACCOUNT_CREATED' : 'NEW_ACCOUNT_RECONCILE');
        } catch (Throwable) {
            // Retry read-only failures with bounded backoff; uncertain mutations require reconciliation.
            if (! $mutating && (int) $run->attempts < 2) {
                DB::table('kol_account_onboarding_runs')->where('id', $run->id)->update([
                    'status' => 'queued', 'result_code' => 'PROVIDER_READ_RETRY', 'next_attempt_at' => now()->addMinutes(2), 'updated_at' => now(),
                ]);
            } else {
                $this->finish($run, 'needs_review', $mutating ? 'PROVIDER_MUTATION_RECONCILE' : 'PROVIDER_UNAVAILABLE');
            }
        }
    }

    private function finish(object $run, string $status, string $code): void
    {
        DB::table('kol_account_onboarding_runs')->where('id', $run->id)->update(['status' => $status, 'result_code' => $code, 'updated_at' => now()]);
        $this->forget($run->id);
    }

    private function forget(string $id): void
    {
        try {
            $this->secrets()->forget('kol:onboarding:'.$id);
        } catch (Throwable) {
        }
    }
}
