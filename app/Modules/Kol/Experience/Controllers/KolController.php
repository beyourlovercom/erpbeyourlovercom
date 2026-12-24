<?php

namespace App\Modules\Kol\Experience\Controllers;

use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Kol\Application\AffiliateWp\CouponProvisioningService;
use App\Modules\Kol\Application\AffiliateWp\KolProvisioningService;
use App\Modules\Kol\Application\Email\WelcomeMailCenter;
use App\Modules\Kol\Application\KolAffiliateIdentity;
use App\Modules\Kol\Application\KolCreateAutoProvisionService;
use App\Modules\Kol\Application\KolDuplicateIdentity;
use App\Modules\Kol\Application\KolEditAccountService;
use App\Modules\Kol\Application\KolHistoricalAccountBinding;
use App\Modules\Kol\Application\KolScope;
use App\Modules\Kol\Application\KolService;
use App\Modules\Kol\Application\RecipientCustomsPolicy;
use App\Modules\Kol\Application\SavedViewService;
use App\Modules\Kol\Application\SmartInput\OnboardingDraft;
use App\Modules\Kol\Infrastructure\Models\Kol;
use App\Modules\Kol\Infrastructure\Models\KolAffiliateAccount;
use App\Modules\Kol\Infrastructure\Models\KolAffiliateCoupon;
use App\Modules\Kol\Infrastructure\Models\KolApprovalDecision;
use App\Modules\Shell\Application\UserUiPreferenceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class KolController
{
    private const GRID_NAMESPACE = 'grid.kol.library.v1';

    public function __construct(
        private readonly KolService $kols,
        private readonly SavedViewService $views,
        private readonly KolCreateAutoProvisionService $autoProvision,
        private readonly KolEditAccountService $editAccount,
        private readonly CouponProvisioningService $couponSettings,
        private readonly UserUiPreferenceService $uiPreferences,
        private readonly KolHistoricalAccountBinding $historical,
    ) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        $ownerScopeId = KolScope::effectiveOwnerId($user);
        $canManageViews = KolScope::canManageViews($user);

        $filters = $request->only(['search', 'owner_id', 'status', 'relationship_stage', 'country_code', 'platform', 'followers_min', 'followers_max', 'level', 'content_format', 'mcn', 'has_published_content', 'publication_evidence', 'view', 'sort', 'direction', 'per_page', 'grid_name', 'grid_account', 'grid_city', 'grid_country', 'grid_owner', 'grid_email']);
        $filters['per_page'] = (string) $request->input('per_page', $request->boolean('legacy_grid') ? 30 : 50);
        $filters['legacy_grid'] = $request->boolean('legacy_grid') ? '1' : '0';
        $filtersForQuery = [...$filters, 'current_user_id' => (int) $user->getAuthIdentifier()];
        $kols = $this->kols->list($filtersForQuery, $ownerScopeId);
        $savedViews = $this->views->forUser('kol', (int) $user->getAuthIdentifier(), $canManageViews);

        $ownerOptions = [];
        if ($canManageViews) {
            $ownerOptions = User::whereHas('roles', function ($q): void {
                $q->whereHas('permissions', function ($q): void {
                    $q->where('key', 'kol.view');
                });
            })->orWhereHas('customPermissions', function ($q): void {
                $q->where('key', 'kol.view');
            })->get(['id', 'name'])->map(fn (User $u) => ['value' => $u->id, 'label' => $u->name])->values()->all();
        }

        return Inertia::render('Kol/Index', [
            'kols' => $kols->through(fn (Kol $kol): array => $this->kolData($kol))->toArray(),
            'filters' => $filters,
            'savedViews' => $savedViews,
            'ownerOptions' => $ownerOptions,
            'canOperate' => KolScope::canOperate($user),
            'canManageViews' => $canManageViews,
            'isAllScope' => KolScope::isAllScope($user),
            'gridPreferenceNamespace' => self::GRID_NAMESPACE,
            'gridPreference' => $user ? $this->uiPreferences->get($user, self::GRID_NAMESPACE) : null,
        ]);
    }

    public function create(Request $request): Response|JsonResponse
    {
        $user = $request->user();

        $ownerOptions = [];
        if (KolScope::canManageViews($user)) {
            $ownerOptions = User::where('is_active', true)->get(['id', 'name'])
                ->map(fn (User $u) => ['value' => $u->id, 'label' => $u->name])->values()->all();
        }

        $canManageViews = KolScope::canManageViews($user);

        $props = [
            'accountLocalFirst' => (bool) config('kol.create_auto_provision.local_first', false),
            'ownerOptions' => $ownerOptions,
            'approvalManagerOptions' => $canManageViews ? $this->usersWithPermission('kol.approvals.manage') : [],
            'financeOwnerOptions' => $canManageViews ? $this->usersWithPermission('kol.payouts.manage') : [],
            'currentUserId' => (int) $user->getAuthIdentifier(),
            'canManageViews' => $canManageViews,
            'onboardingToken' => OnboardingDraft::read($request, $request->query('onboarding_token')) ? $request->query('onboarding_token') : null,
            'onboardingSmartDraft' => OnboardingDraft::read($request, $request->query('onboarding_token'))['smart'] ?? null,
        ];
        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json($props)->header('Cache-Control', 'no-store, private');
        }

        return Inertia::render('Kol/Create', $props);
    }

    public function duplicateCheck(Request $request): JsonResponse
    {
        $input = $request->validate([
            'wordpress_username' => ['nullable', 'string'],
            'display_name' => ['nullable', 'string', 'max:255'],
        ]);
        $username = (string) ($input['wordpress_username'] ?? '');
        $displayName = (string) ($input['display_name'] ?? '');
        $existing = KolDuplicateIdentity::find($username, $displayName);
        $canOpen = $existing && (KolScope::isAllScope($request->user())
            || (int) $existing->owner_id === (int) $request->user()->getAuthIdentifier());

        return response()->json([
            'exists' => $existing !== null,
            'message' => $existing ? '已经存在这个网红，是否重复创建账号？' : null,
            'existing_url' => $canOpen ? route('kol.library.show', $existing) : null,
            'historical_account' => ! $existing && KolScope::canOperate($request->user()) ? $this->historical->preview($username) : null,
        ]);
    }

    public function store(Request $request): RedirectResponse|JsonResponse
    {
        // Keep external onboarding I/O below the 30s web execution ceiling.
        // Request-local, monotonic deadline; does not change background sync budgets.
        $request->attributes->set('kol.create_connector_deadline', hrtime(true) / 1e9 + 23.0);

        $token = $request->input('onboarding_token');
        if ($token !== null) {
            abort_unless(is_string($token) && OnboardingDraft::read($request, $token), 422, '订单草稿已失效，请重新发起。');
        }
        $candidateUsername = $request->input('wordpress_username') ?: $request->input('display_name', '');
        $localFirst = (bool) config('kol.create_auto_provision.local_first', false);
        $historical = $request->boolean('reuse_existing_account') || (! $localFirst && is_string($candidateUsername) && $this->historical->preview($candidateUsername) !== null);
        $data = $request->validate([
            'display_name' => 'required|string|max:255',
            'legal_name' => 'nullable|string|max:255',
            'country_code' => 'nullable|string|max:128',
            'language' => 'nullable|string|in:en,es,de,fr,it,zh,other',
            'status' => 'required|string|in:active,inactive',
            'owner_id' => 'nullable|integer|exists:users,id',
            'approval_manager_id' => 'nullable|integer|exists:users,id',
            'finance_owner_id' => 'nullable|integer|exists:users,id',
            'relationship_stage' => 'required|string|in:prospect,contacted,negotiating,cooperating,long_term,paused,ended',
            'cooperation_type' => 'nullable|string|in:免费发帖,长期合作,付费发帖',
            'joined_at' => 'nullable|date',
            'kol_profile_url' => 'required|url:http,https|max:500',
            'affiliate_coupon_expiry' => 'nullable|date_format:Y-m-d|after_or_equal:today',
            'notes' => 'nullable|string|max:5000',
            'contact_email' => 'required|email|max:255',
            'wordpress_username' => ['nullable', 'string'],
            'reuse_existing_account' => 'sometimes|boolean',
            'affiliate_name' => ['nullable', 'string'],
            'affiliate_url_slug' => ['nullable', 'string'],
            'wordpress_password' => $localFirst ? ['nullable', 'string', 'confirmed'] : [$historical ? 'nullable' : 'required', 'string', 'min:7', 'regex:/^[A-Za-z]/', 'confirmed'],
            'wordpress_password_confirmation' => ($localFirst || $historical) ? 'nullable|string' : 'required|string',
            'affiliate_coupon_code' => ($localFirst || $historical) ? 'nullable|string|max:255' : 'required|string|max:255',
            'contact_phone' => 'nullable|string|max:64',
            'contact_whatsapp' => 'nullable|string|max:64',
            'other_contact' => 'nullable|string|max:255',
            'preferred_contact_method' => 'nullable|string|in:phone,email,whatsapp,other',
            'tax_id' => 'nullable|string|max:128',
            'payout_method' => 'nullable|string|in:paypal,bank,other',
            'payout_account' => 'nullable|string|max:512',
            'shipping_recipient_name' => 'nullable|string|max:255',
            'shipping_country' => 'nullable|string|max:128',
            'shipping_customs_id' => [Rule::requiredIf(fn (): bool => RecipientCustomsPolicy::requiresRecipientId($request->input('shipping_country'))), 'nullable', 'string', 'max:128'],
            'shipping_province_state' => 'nullable|string|max:128',
            'shipping_city' => 'nullable|string|max:128',
            'shipping_postal_code' => 'nullable|string|max:32',
            'shipping_address_line_1' => 'nullable|string|max:255',
            'shipping_address_line_2' => 'nullable|string|max:255',
            'level' => 'nullable|string|in:头部,腰部,尾部,素人',
            'gender' => 'nullable|string|in:男,女,女同,男同,其他',
            'categories' => 'nullable|array|max:1',
            'categories.*' => 'string|in:Lifestyle,Beauty,Fitness,漫画,家居,色情,其他',
            'products' => 'nullable|array|max:1',
            'products.*' => 'string|max:128|exists:products,sku',
            'content_format' => 'nullable|string|in:图文,短视频,直播,图文+视频,混合',
            'product_quantity' => 'nullable|integer|min:0',
            'internal_contact' => 'nullable|string|max:255',
            'mcn_agency' => 'nullable|string|max:255',
            'is_mcn_managed' => 'boolean',
            'social_accounts' => 'nullable|array|max:10',
            'social_accounts.*.platform' => 'required|string|in:instagram,tiktok,youtube,xiaohongshu,weibo,wechat,twitter,facebook,other',
            'social_accounts.*.handle' => 'nullable|string|max:255',
            'social_accounts.*.profile_url' => 'nullable|url|max:500',
            'social_accounts.*.is_active' => 'boolean',
            'social_accounts.*.followers' => 'nullable|integer|min:0',
            'social_accounts.*.raw_followers_value' => 'nullable|string|max:32',
            'sales_performance_entries' => 'nullable|array|max:20',
            'sales_performance_entries.*.order_count' => 'nullable|integer|min:1',
            'sales_performance_entries.*.recorded_at' => 'nullable|date',
            'sales_performance_entries.*.source' => 'nullable|string|max:64',
            'sales_performance_entries.*.note' => 'nullable|string|max:1000',
        ], [
            'wordpress_password.min' => 'Password 要求：英文字母开头，长度大于 6 个字符。',
            'wordpress_password.regex' => 'Password 要求：英文字母开头，长度大于 6 个字符。',
        ]);

        if (! RecipientCustomsPolicy::showsRecipientId($data['shipping_country'] ?? null)) {
            $data['shipping_customs_id'] = null;
        }

        $user = $request->user();

        if (! KolScope::isAllScope($user)) {
            $data['owner_id'] = (int) $user->getAuthIdentifier();
            $data['approval_manager_id'] = null;
            $data['finance_owner_id'] = null;
        }

        $username = KolProvisioningService::resolveUsername(
            $data['wordpress_username'] ?? null, (string) $data['display_name']
        );
        $profile = KolProvisioningService::resolveAffiliateProfile(
            $data['affiliate_name'] ?? null, $data['affiliate_url_slug'] ?? null, $username
        );
        $password = (string) ($data['wordpress_password'] ?? '');
        $couponCode = (string) ($data['affiliate_coupon_code'] ?? '');
        $couponExpiryDate = $data['affiliate_coupon_expiry'] ?? null;
        $socialAccounts = $data['social_accounts'] ?? [];
        $salesPerformanceEntries = $data['sales_performance_entries'] ?? [];
        unset(
            $data['wordpress_username'],
            $data['reuse_existing_account'],
            $data['affiliate_name'],
            $data['affiliate_url_slug'],
            $data['wordpress_password'],
            $data['wordpress_password_confirmation'],
            $data['affiliate_coupon_code'],
            $data['affiliate_coupon_expiry'],
            $data['social_accounts'],
            $data['sales_performance_entries'],
        );

        $result = $this->autoProvision->create(
            $data,
            $socialAccounts,
            $salesPerformanceEntries,
            $password,
            $couponCode,
            $username,
            $user,
            $profile['name'],
            $profile['slug'],
            $couponExpiryDate,
            $historical,
        );
        unset($password);

        $localStatus = $result['account_onboarding_status'] ?? null;
        $redirect = redirect()->route('kol.library.show', $result['kol']);
        if (is_string($token) && OnboardingDraft::read($request, $token)) {
            OnboardingDraft::bind($request, $token, (int) $result['kol']->getKey());
            $redirect = $result['success'] && $localStatus === null
                ? redirect()->route('kol.orders.create', ['kol_id' => $result['kol']->getKey(), 'onboarding_token' => $token])
                : redirect()->route('kol.library.show', ['kol' => $result['kol']->getKey(), 'onboarding_token' => $token]);
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'success' => (bool) $result['success'],
                'kol_id' => (int) $result['kol']->getKey(),
                'historical_binding' => (bool) ($result['historical_binding'] ?? false),
                'next_url' => parse_url($redirect->getTargetUrl(), PHP_URL_PATH),
                'onboarding_pending' => is_string($token),
                'account_onboarding_status' => $localStatus,
                'message' => $localStatus !== null ? 'ERP 网红档案已保存；官网开户独立处理，请查看账号关联状态。' : ($result['success']
                    ? (($result['historical_binding'] ?? false) ? 'KOL 已创建并绑定已有账号。' : 'KOL 已创建，自动开户完成。')
                    : '档案已保存但开户未确认成功，请核查该档案，勿重复创建。'),
            ], $result['success'] ? 201 : 409)->header('Cache-Control', 'no-store, private');
        }

        if ($localStatus !== null) {
            return $redirect->with('success', $localStatus === 'needs_review' ? 'ERP 网红档案已保存；发现重复账号，请在详情中核查，未重复开户。' : 'ERP 网红档案已保存，官网账号关联将在后台处理。');
        }

        return $result['success']
            ? $redirect->with('success', ($result['historical_binding'] ?? false) ? 'KOL 已创建并绑定已有 WordPress / AffiliateWP 账号及历史优惠码（如有）。' : 'KOL 已创建；WordPress / AffiliateWP / Coupon 自动开通完成。')
            : $redirect->with('error', '自动开户失败（KOL #'.$result['kol']->getKey().'）：'
                .($result['failure_summary'] ?? 'WordPress / AffiliateWP / Coupon 未全部验证成功')
                .'。已通知相关人员；请在本页打开 WordPress 核查，禁止重复创建。');
    }

    public function show(Request $request, Kol $kol): Response
    {
        $this->authorizeKolAccess($request, $kol);
        $relations = ['owner', 'approvalManager', 'financeOwner', 'socialAccounts.latestMetric', 'socialAccounts.metrics'];
        if (Schema::hasTable('kol_opportunities')) {
            $relations[] = 'opportunities.owner';
        }
        if (Schema::hasTable('kol_communications')) {
            $relations[] = 'communications.creator';
            $relations[] = 'communications.opportunity';
        }
        if (Schema::hasTable('kol_collaborations')) {
            $relations[] = 'collaborations.owner';
            $relations[] = 'collaborations.products.product';
            $relations[] = 'collaborations.opportunity';
            $relations[] = 'collaborations.order.shipment.warehouse';
            $relations[] = 'collaborations.order.manualSync';
        }
        if (Schema::hasTable('kol_contents')) {
            $relations[] = 'contents.collaboration';
            $relations[] = 'contents.attachments';
        }
        $kol->load($relations);

        $affiliateAccount = $this->affiliateAccountData($kol);
        $lastApproval = KolApprovalDecision::query()->where('kol_id', $kol->getKey())->orderByDesc('id')->first();
        $failureReason = $lastApproval?->outcome === 'pending'
            && preg_match('/^(?:affiliate_|coupon_|provider_provision_failed$)/', (string) $lastApproval->reason_code)
            ? (string) $lastApproval->reason_code : null;
        $affiliateId = (int) ($affiliateAccount['affiliate_id'] ?? 0);
        $correctSite = ($affiliateAccount['connection_key'] ?? null) === KolAffiliateIdentity::CONNECTION_KEY;
        // A failed/pending Affiliate must remain inspectable; do not conflate the
        // diagnostic link with permission to create an influencer order.
        $affiliateReady = $correctSite && $affiliateId > 0
            && ($affiliateAccount['provider_status'] ?? null) === 'active';
        $affiliateAdminUrl = $correctSite && $affiliateId > 0
            ? 'https://www.beyourlover.com/wp-admin/admin.php?page=affiliate-wp-affiliates&affiliate_id='.$affiliateId.'&action=edit_affiliate'
            : null;
        $affiliateListUrl = ($correctSite || ($affiliateAccount === null && $failureReason !== null
            && trim((string) config('services.andy_core.connection_key')) === KolAffiliateIdentity::CONNECTION_KEY))
            ? 'https://www.beyourlover.com/wp-admin/admin.php?page=affiliate-wp-affiliates'
            : null;

        return Inertia::render('Kol/Show', [
            'emailRecords' => app(WelcomeMailCenter::class)->recordsForKol((int) $kol->getKey()),
            'kol' => $this->kolDetailData($kol),
            'historicalArchive' => app(\App\Modules\Kol\Application\KolHistoricalArchive::class)->historyFor($kol),
            'historicalIdentityLinks' => Schema::hasTable('kol_historical_identity_links') ? DB::table('kol_historical_identity_links')->where('kol_id',$kol->id)->get(['id','profile_url','wordpress_user_id','website_identity_status'])->all() : [],
            'canImportHistoricalMedia' => KolScope::isAllScope($request->user()) && KolScope::canOperate($request->user()) && $request->user()->can('system.permissions.manage'),
            'accountOnboarding' => Schema::hasTable('kol_account_onboarding_runs') ? DB::table('kol_account_onboarding_runs')->where('kol_id', $kol->getKey())->first(['status', 'result_code']) : null,
            'affiliateAccount' => $affiliateAccount,
            'affiliateAdminUrl' => $affiliateAdminUrl,
            'affiliateListUrl' => $affiliateListUrl,
            'affiliateReady' => $affiliateReady,
            'kolCreateFailureReason' => $failureReason,
            'canOperate' => KolScope::canOperate($request->user()),
            'canCreateOrders' => $request->user()->can('orders.create'),
            'onboardingToken' => OnboardingDraft::readForKol($request, $request->query('onboarding_token'), (int) $kol->getKey()) ? $request->query('onboarding_token') : null,
            'canManageViews' => KolScope::canManageViews($request->user()),
        ]);
    }

    public function uploadHistoricalMedia(Request $request): RedirectResponse
    {
        abort_unless(Schema::hasTable('kol_historical_collaboration_archives'),404);
        $request->validate(['archive'=>'required|file|max:25600|mimes:zip']);
        try {
            $r=app(\App\Modules\Kol\Application\KolHistoricalArchiveMedia::class)->import($request->file('archive')->getRealPath(),$request->user());
        } catch (\RuntimeException $e) {
            return back()->withErrors(['archive'=>$e->getMessage()]);
        }
        return back()->with('success','历史原图已归档：'.$r['new'].' 张新增，'.$r['existing'].' 张已存在。');
    }

    public function historicalMedia(Request $request,Kol $kol,string $sha): \Symfony\Component\HttpFoundation\BinaryFileResponse
    {
        $this->authorizeKolAccess($request,$kol);
        abort_unless(Schema::hasTable('kol_historical_collaboration_archives') && app(\App\Modules\Kol\Application\KolHistoricalArchiveMedia::class)->allowedFor($kol,$sha),404);
        $p=\App\Modules\Kol\Application\KolHistoricalArchiveMedia::path($sha);
        $disk=\Illuminate\Support\Facades\Storage::disk('local');abort_unless($disk->exists($p),404);
        $path=$disk->path($p);abort_unless(hash_file('sha256',$path)===$sha,404);
        $mime=(new \finfo(FILEINFO_MIME_TYPE))->file($path);abort_unless(in_array($mime,['image/png','image/jpeg','image/webp','image/gif'],true),404);
        return response()->file($path,['Content-Type'=>$mime,'Cache-Control'=>'private, no-store','X-Content-Type-Options'=>'nosniff']);
    }

    public function edit(Request $request, Kol $kol): Response
    {
        $this->authorizeKolAccess($request, $kol);
        $editRelations = ['approvalManager', 'financeOwner', 'socialAccounts.latestMetric'];
        if (Schema::hasTable('kol_opportunities')) {
            $editRelations[] = 'opportunities.owner';
        }
        if (Schema::hasTable('kol_communications')) {
            $editRelations[] = 'communications.creator';
            $editRelations[] = 'communications.opportunity';
        }
        if (Schema::hasTable('kol_collaborations')) {
            $editRelations[] = 'collaborations.owner';
            $editRelations[] = 'collaborations.products.product';
            $editRelations[] = 'collaborations.opportunity';
            $editRelations[] = 'collaborations.order.shipment.warehouse';
            $editRelations[] = 'collaborations.order.manualSync';
        }
        if (Schema::hasTable('kol_contents')) {
            $editRelations[] = 'contents.collaboration';
            $editRelations[] = 'contents.attachments';
        }
        $kol->load($editRelations);

        $user = $request->user();
        $ownerOptions = [];
        if (KolScope::canManageViews($user)) {
            $ownerOptions = User::where('is_active', true)->get(['id', 'name'])
                ->map(fn (User $u) => ['value' => $u->id, 'label' => $u->name])->values()->all();
        }

        $canManageViews = KolScope::canManageViews($user);

        return Inertia::render('Kol/Edit', [
            'kol' => $this->kolDetailData($kol),
            'affiliateAccount' => $this->affiliateAccountData($kol),
            'ownerOptions' => $ownerOptions,
            'approvalManagerOptions' => $canManageViews ? $this->usersWithPermission('kol.approvals.manage') : [],
            'financeOwnerOptions' => $canManageViews ? $this->usersWithPermission('kol.payouts.manage') : [],
            'canManageViews' => $canManageViews,
            'canCreateOrders' => $user->can('orders.create'),
        ]);
    }

    public function update(Request $request, Kol $kol): RedirectResponse
    {
        $this->authorizeKolAccess($request, $kol);

        $submittedLevel = $request->input('level');
        $submittedContentFormat = $request->input('content_format');
        $submittedProduct = $request->input('products.0');
        $legacyLevelUnchanged = $submittedLevel !== null && $submittedLevel === $kol->level;
        $legacyContentFormatUnchanged = $submittedContentFormat !== null && $submittedContentFormat === $kol->content_format;
        $legacyProductUnchanged = $submittedProduct !== null && in_array($submittedProduct, $kol->products ?? [], true);

        $data = $request->validate([
            'display_name' => 'required|string|max:255',
            'legal_name' => 'nullable|string|max:255',
            'country_code' => 'nullable|string|max:128',
            'language' => 'nullable|string|in:en,es,de,fr,it,zh,other',
            'status' => 'required|string|in:active,inactive',
            'owner_id' => 'nullable|integer|exists:users,id',
            'approval_manager_id' => 'nullable|integer|exists:users,id',
            'finance_owner_id' => 'nullable|integer|exists:users,id',
            'relationship_stage' => 'required|string|in:prospect,contacted,negotiating,cooperating,long_term,paused,ended',
            'cooperation_type' => 'nullable|string|in:免费发帖,长期合作,付费发帖',
            'joined_at' => 'nullable|date',
            'kol_profile_url' => 'nullable|url:http,https|max:500',
            'notes' => 'nullable|string|max:5000',
            'contact_email' => 'nullable|email|max:255',
            'contact_phone' => 'nullable|string|max:64',
            'contact_whatsapp' => 'nullable|string|max:64',
            'other_contact' => 'nullable|string|max:255',
            'preferred_contact_method' => 'nullable|string|in:phone,email,whatsapp,other',
            'tax_id' => 'nullable|string|max:128',
            'payout_method' => 'nullable|string|in:paypal,bank,other',
            'payout_account' => 'nullable|string|max:512',
            'shipping_recipient_name' => 'nullable|string|max:255',
            'shipping_country' => 'nullable|string|max:128',
            'shipping_customs_id' => [Rule::requiredIf(fn (): bool => RecipientCustomsPolicy::requiresRecipientId($request->input('shipping_country'))), 'nullable', 'string', 'max:128'],
            'shipping_province_state' => 'nullable|string|max:128',
            'shipping_city' => 'nullable|string|max:128',
            'shipping_postal_code' => 'nullable|string|max:32',
            'shipping_address_line_1' => 'nullable|string|max:255',
            'shipping_address_line_2' => 'nullable|string|max:255',
            'level' => $legacyLevelUnchanged ? 'nullable|string|max:32' : 'nullable|string|in:头部,腰部,尾部,素人',
            'gender' => 'nullable|string|in:男,女,女同,男同,其他',
            'categories' => 'nullable|array|max:1',
            'categories.*' => 'string|in:Lifestyle,Beauty,Fitness,漫画,家居,色情,其他',
            'products' => 'nullable|array|max:1',
            'products.*' => $legacyProductUnchanged ? 'string|max:128' : 'string|max:128|exists:products,sku',
            'content_format' => $legacyContentFormatUnchanged ? 'nullable|string|max:64' : 'nullable|string|in:图文,短视频,直播,图文+视频,混合',
            'product_quantity' => 'nullable|integer|min:0',
            'internal_contact' => 'nullable|string|max:255',
            'mcn_agency' => 'nullable|string|max:255',
            'is_mcn_managed' => 'boolean',
            'social_accounts' => 'nullable|array|max:10',
            'social_accounts.*.id' => 'nullable|integer',
            'social_accounts.*.platform' => 'required|string|in:instagram,tiktok,youtube,xiaohongshu,weibo,wechat,twitter,facebook,other',
            'social_accounts.*.handle' => 'nullable|string|max:255',
            'social_accounts.*.profile_url' => 'nullable|url|max:500',
            'social_accounts.*.is_active' => 'boolean',
            'social_accounts.*.followers' => 'nullable|integer|min:0',
            'social_accounts.*.raw_followers_value' => 'nullable|string|max:32',
            'sales_performance_entries' => 'nullable|array|max:20',
            'sales_performance_entries.*.order_count' => 'nullable|integer|min:1',
            'sales_performance_entries.*.recorded_at' => 'nullable|date',
            'sales_performance_entries.*.source' => 'nullable|string|max:64',
            'sales_performance_entries.*.note' => 'nullable|string|max:1000',
        ]);

        if (! RecipientCustomsPolicy::showsRecipientId($data['shipping_country'] ?? null)) {
            $data['shipping_customs_id'] = null;
        }

        $user = $request->user();

        if (! KolScope::isAllScope($user)) {
            unset($data['owner_id'], $data['approval_manager_id'], $data['finance_owner_id']);
        }

        $this->kols->update($kol, $data, $data['social_accounts'] ?? [], $user, $data['sales_performance_entries'] ?? []);

        return redirect()->route('kol.library.show', $kol)->with('success', 'KOL 已更新');
    }

    public function provisionAffiliateAccount(Request $request, Kol $kol): JsonResponse
    {
        $this->authorizeKolAccess($request, $kol);
        $request->attributes->set('kol.create_connector_deadline', hrtime(true) / 1e9 + 23.0);
        $data = $request->validate([
            'wordpress_username' => ['nullable', 'string'],
            'affiliate_name' => ['nullable', 'string'],
            'affiliate_url_slug' => ['nullable', 'string'],
            'password' => ['required', 'string', 'min:7', 'regex:/^[A-Za-z]/', 'confirmed'],
            'password_confirmation' => 'required|string',
            'affiliate_coupon_code' => 'required|string|max:255',
            'kol_profile_url' => 'required|url:http,https|max:500',
            'affiliate_coupon_expiry' => 'nullable|date_format:Y-m-d|after_or_equal:today',
        ], [
            'password.min' => 'Password 要求：英文字母开头，长度大于 6 个字符。',
            'password.regex' => 'Password 要求：英文字母开头，长度大于 6 个字符。',
        ]);

        $username = KolProvisioningService::resolveUsername(
            $data['wordpress_username'] ?? null, (string) $kol->display_name
        );
        $profile = KolProvisioningService::resolveAffiliateProfile(
            $data['affiliate_name'] ?? null, $data['affiliate_url_slug'] ?? null, $username
        );
        $password = (string) $data['password'];
        $kol->update(['kol_profile_url' => $data['kol_profile_url']]);
        $result = $this->editAccount->provision(
            $kol,
            $password,
            (string) $data['affiliate_coupon_code'],
            $username,
            $request->user(),
            $profile['name'],
            $profile['slug'],
            $data['affiliate_coupon_expiry'] ?? null,
        );
        unset($password, $data['password'], $data['password_confirmation']);

        $kol->refresh();

        return response()->json([
            'message' => $result['success']
                ? 'WordPress / AffiliateWP / Coupon 账号已创建并完成 read-back。'
                : '账号创建已执行，但 provider read-back 尚未完整通过，请检查账号状态。',
            'success' => $result['success'],
            'affiliate_account' => $this->affiliateAccountData($kol),
        ], $result['success'] ? 200 : 202);
    }

    public function updateAffiliateCoupon(Request $request, Kol $kol): JsonResponse
    {
        $this->authorizeKolAccess($request, $kol);
        $request->attributes->set('kol.create_connector_deadline', hrtime(true) / 1e9 + 23.0);
        $data = $request->validate([
            'kol_profile_url' => 'required|url:http,https|max:500',
            'affiliate_coupon_expiry' => 'required|date_format:Y-m-d|after_or_equal:today',
        ]);
        try {
            $this->couponSettings->updateBoundSettings(
                $kol,
                (string) $data['kol_profile_url'],
                (string) $data['affiliate_coupon_expiry'],
            );
        } catch (\DomainException $error) {
            return response()->json([
                'message' => $error->getMessage(),
                'success' => false,
                'affiliate_account' => $this->affiliateAccountData($kol->fresh()),
            ], 422);
        }

        return response()->json([
            'message' => app()->environment(['local', 'testing']) && (bool) config('services.andy_core.uat_fake', false)
                ? '本地 UAT 模拟同步成功（未调用真实 WooCommerce API）。'
                : 'WooCommerce 优惠码 Description 和有效期已通过原生 API 回读验证。',
            'success' => true,
            'affiliate_account' => $this->affiliateAccountData($kol->fresh()),
            'kol_profile_url' => $kol->fresh()->kol_profile_url,
        ]);
    }

    public function updateWordpressPassword(Request $request, Kol $kol): JsonResponse
    {
        $this->authorizeKolAccess($request, $kol);
        $data = $request->validate([
            'password' => ['required', 'string', 'min:7', 'regex:/^[A-Za-z]/', 'confirmed'],
            'password_confirmation' => 'required|string',
        ], [
            'password.min' => 'Password 要求：英文字母开头，长度大于 6 个字符。',
            'password.regex' => 'Password 要求：英文字母开头，长度大于 6 个字符。',
        ]);

        $password = (string) $data['password'];
        $this->editAccount->updatePassword($kol, $password, $request->user());
        unset($password, $data['password'], $data['password_confirmation']);

        return response()->json([
            'message' => 'WordPress 密码已更新并完成 exact read-back。',
        ]);
    }

    public function uploadAvatar(Request $request, Kol $kol): JsonResponse
    {
        $this->authorizeKolAccess($request, $kol);

        $validated = $request->validate([
            'avatar' => 'required|image|mimes:jpeg,jpg,png,webp,gif|max:5120',
        ]);

        if ($kol->avatar_path) {
            Storage::disk('public')->delete($kol->avatar_path);
        }

        $path = $validated['avatar']->store("kol/avatars/{$kol->id}", 'public');
        $kol->forceFill([
            'avatar_path' => $path,
            'avatar_source' => 'manual_paste',
            'avatar_updated_at' => now(),
        ])->save();

        return response()->json([
            'avatar_url' => Storage::disk('public')->url($path),
            'avatar_updated_at' => $kol->avatar_updated_at?->toIso8601String(),
        ]);
    }

    public function archive(Request $request, Kol $kol): RedirectResponse
    {
        $this->authorizeKolAccess($request, $kol);
        $this->kols->archive($kol, $request->user());

        return redirect()->route('kol.library')->with('success', 'KOL 已归档');
    }

    public function reactivate(Request $request, Kol $kol): RedirectResponse
    {
        $this->authorizeKolAccess($request, $kol);
        $this->kols->reactivate($kol, $request->user());

        return redirect()->route('kol.library.show', $kol)->with('success', 'KOL 已重新激活');
    }

    /** @return array<string,mixed>|null */
    private function affiliateAccountData(Kol $kol): ?array
    {
        $connectionKey = trim((string) config('services.andy_core.connection_key', 'beyourlover.com')) ?: 'beyourlover.com';
        $account = KolAffiliateAccount::query()
            ->where('connection_key', $connectionKey)
            ->where('kol_id', $kol->getKey())
            ->first();

        $coupon = KolAffiliateCoupon::query()
            ->where('connection_key', $connectionKey)
            ->where('kol_id', $kol->getKey())
            ->orderByDesc('id')
            ->first();

        if (! $account && ! $coupon) {
            return null;
        }

        return [
            'connection_key' => $connectionKey,
            'affiliate_id' => $account?->affiliate_id !== null ? (int) $account->affiliate_id : null,
            'wordpress_user_id' => $account?->wordpress_user_id !== null ? (int) $account->wordpress_user_id : null,
            'wordpress_user_login' => $account?->wordpress_user_login,
            'affiliate_name' => $account?->display_name,
            'affiliate_url_slug' => $account?->affiliate_url_slug ?: $account?->wordpress_user_login,
            'affiliate_referral_url' => $account?->affiliate_referral_url,
            'wordpress_user_email' => $account?->wordpress_user_email,
            'provider_status' => $account?->provider_status,
            'provisioning_status' => $account?->provisioning_status,
            'origin' => $account?->origin,
            'sync_status' => $account?->sync_status,
            'reconciliation_status' => $account?->reconciliation_status,
            'last_successful_sync_at' => $account?->last_successful_sync_at?->toIso8601String(),
            'last_error_code' => $account?->last_error_code,
            'coupon' => $coupon ? [
                'coupon_id' => $coupon->coupon_id !== null ? (int) $coupon->coupon_id : null,
                'code' => $coupon->code,
                'date_expires' => $coupon->date_expires?->toIso8601String(),
                'provider_status' => $coupon->provider_status,
                'provisioning_status' => $coupon->provisioning_status,
                'last_error_code' => $coupon->last_error_code,
                'sync_status' => $coupon->sync_status,
            ] : null,
        ];
    }

    private function authorizeKolAccess(Request $request, Kol $kol): void
    {
        $user = $request->user();
        if (! KolScope::isAllScope($user) && $kol->owner_id !== (int) $user->getAuthIdentifier()) {
            abort(403);
        }
    }

    /** @return list<array{value:int,label:string}> */
    private function usersWithPermission(string $permission): array
    {
        return User::query()->where('is_active', true)->where(function ($q) use ($permission): void {
            $q->whereHas('roles.permissions', fn ($p) => $p->where('key', $permission))
                ->orWhereHas('customPermissions', fn ($p) => $p->where('key', $permission));
        })->orderBy('name')->get(['id', 'name'])
            ->map(fn (User $u) => ['value' => (int) $u->id, 'label' => $u->name])->values()->all();
    }

    private function kolData(Kol $kol): array
    {
        $latestFollowers = null;
        $primaryPlatform = null;

        foreach ($kol->socialAccounts as $account) {
            if ($account->is_active) {
                if ($primaryPlatform === null) {
                    $primaryPlatform = $account->platform;
                }
                $metric = $account->latestMetric;
                if ($metric && ($latestFollowers === null || $metric->followers > $latestFollowers)) {
                    $latestFollowers = $metric->followers;
                }
            }
        }

        $affiliateAccount = $kol->relationLoaded('affiliateAccounts') ? $kol->affiliateAccounts->first() : null;

        return [
            'id' => $kol->id,
            'display_name' => $kol->display_name,
            'contact_email' => $kol->contact_email,
            'avatar_url' => $kol->avatar_path ? Storage::disk('public')->url($kol->avatar_path) : null,
            'avatar_source' => $kol->avatar_source,
            'avatar_updated_at' => $kol->avatar_updated_at?->toIso8601String(),
            'country_code' => $kol->country_code,
            'shipping_city' => $kol->shipping_city,
            'status' => $kol->status,
            'relationship_stage' => $kol->relationship_stage,
            'owner' => $kol->owner ? ['id' => $kol->owner->id, 'name' => $kol->owner->name] : null,
            'approval_manager_id' => $kol->approval_manager_id,
            'approval_manager' => $kol->approvalManager ? ['id' => $kol->approvalManager->id, 'name' => $kol->approvalManager->name] : null,
            'finance_owner_id' => $kol->finance_owner_id,
            'finance_owner' => $kol->financeOwner ? ['id' => $kol->financeOwner->id, 'name' => $kol->financeOwner->name] : null,
            'primary_platform' => $primaryPlatform,
            'latest_followers' => $latestFollowers,
            'is_100k_plus' => $latestFollowers !== null && $latestFollowers >= 100000,
            'joined_at' => $kol->joined_at?->format('Y-m-d'),
            'level' => $kol->level,
            'gender' => $kol->gender,
            'categories' => $kol->categories ?? [],
            'products' => $kol->products ?? [],
            'content_format' => $kol->content_format,
            'product_quantity' => $kol->product_quantity,
            'internal_contact' => $kol->internal_contact,
            'mcn_agency' => $kol->mcn_agency,
            'is_mcn_managed' => $kol->is_mcn_managed,
            'historical_order_count' => (int) ($kol->historical_order_count ?? 0),
            'has_published_content' => (bool) ($kol->has_published_content ?? false),
            'affiliate_account' => $affiliateAccount ? [
                'affiliate_id' => (int) $affiliateAccount->affiliate_id,
                'wordpress_user_id' => $affiliateAccount->wordpress_user_id !== null ? (int) $affiliateAccount->wordpress_user_id : null,
                'wordpress_user_login' => $affiliateAccount->wordpress_user_login,
            ] : null,
        ];
    }

    private function kolDetailData(Kol $kol): array
    {
        return [
            'id' => $kol->id,
            'display_name' => $kol->display_name,
            'avatar_url' => $kol->avatar_path ? Storage::disk('public')->url($kol->avatar_path) : null,
            'avatar_source' => $kol->avatar_source,
            'avatar_updated_at' => $kol->avatar_updated_at?->toIso8601String(),
            'legal_name' => $kol->legal_name,
            'country_code' => $kol->country_code,
            'language' => $kol->language,
            'status' => $kol->status,
            'relationship_stage' => $kol->relationship_stage,
            'cooperation_type' => $kol->cooperation_type,
            'owner_id' => $kol->owner_id,
            'owner' => $kol->owner ? ['id' => $kol->owner->id, 'name' => $kol->owner->name] : null,
            'joined_at' => $kol->joined_at?->format('Y-m-d'),
            'kol_profile_url' => $kol->kol_profile_url,
            'archived_at' => $kol->archived_at?->format('Y-m-d H:i:s'),
            'notes' => $kol->notes,
            'contact_email' => $kol->contact_email,
            'contact_phone' => $kol->contact_phone,
            'tax_id' => $kol->tax_id,
            'payout_method' => $kol->payout_method,
            'payout_account' => $kol->payout_account,
            'shipping_recipient_name' => $kol->shipping_recipient_name,
            'shipping_country' => $kol->shipping_country,
            'shipping_customs_id' => $kol->shipping_customs_id,
            'shipping_province_state' => $kol->shipping_province_state,
            'shipping_city' => $kol->shipping_city,
            'shipping_postal_code' => $kol->shipping_postal_code,
            'shipping_address_line_1' => $kol->shipping_address_line_1,
            'shipping_address_line_2' => $kol->shipping_address_line_2,
            'contact_whatsapp' => $kol->contact_whatsapp,
            'other_contact' => $kol->other_contact,
            'preferred_contact_method' => $kol->preferred_contact_method,
            'level' => $kol->level,
            'gender' => $kol->gender,
            'categories' => $kol->categories ?? [],
            'products' => $kol->products ?? [],
            'content_format' => $kol->content_format,
            'product_quantity' => $kol->product_quantity,
            'internal_contact' => $kol->internal_contact,
            'mcn_agency' => $kol->mcn_agency,
            'is_mcn_managed' => $kol->is_mcn_managed,
            'historical_order_count' => $kol->historicalOrderCount(),
            'sales_performance_history' => $kol->salesPerformances()->limit(20)->get()->map(fn ($p) => [
                'id' => $p->id,
                'order_count' => $p->order_count,
                'recorded_at' => $p->recorded_at?->format('Y-m-d'),
                'source' => $p->source,
                'note' => $p->note,
            ])->values()->all(),
            'current_opportunity' => Schema::hasTable('kol_opportunities') && ($opportunity = $kol->relationLoaded('opportunities') ? $kol->opportunities->first(fn ($item) => $item->status === 'active') : null) ? [
                'id' => $opportunity->id,
                'title' => $opportunity->title,
                'cooperation_type' => $opportunity->cooperation_type,
                'target_products' => $opportunity->target_products ?? [],
                'stage' => $opportunity->stage,
                'estimated_cost' => $opportunity->estimated_cost !== null ? (float) $opportunity->estimated_cost : null,
                'currency' => $opportunity->currency,
                'expected_publish_at' => $opportunity->expected_publish_at?->format('Y-m-d'),
                'next_follow_up_at' => $opportunity->next_follow_up_at?->format('Y-m-d H:i:s'),
                'next_action' => $opportunity->next_action,
                'owner' => $opportunity->owner ? ['id' => $opportunity->owner->id, 'name' => $opportunity->owner->name] : null,
                'status' => $opportunity->status,
            ] : null,
            'recent_communications' => Schema::hasTable('kol_communications') && $kol->relationLoaded('communications') ? $kol->communications->take(5)->map(fn ($communication) => [
                'id' => $communication->id,
                'channel' => $communication->channel,
                'direction' => $communication->direction ?? 'outbound',
                'summary' => $communication->summary,
                'contacted_at' => $communication->contacted_at?->format('Y-m-d H:i:s'),
                'next_action' => $communication->next_action,
                'next_follow_up_at' => $communication->next_follow_up_at?->format('Y-m-d H:i:s'),
                'creator' => $communication->creator ? ['id' => $communication->creator->id, 'name' => $communication->creator->name] : null,
                'opportunity' => $communication->opportunity ? ['id' => $communication->opportunity->id, 'title' => $communication->opportunity->title] : null,
            ])->values()->all() : [],
            'communications' => Schema::hasTable('kol_communications') && $kol->relationLoaded('communications') ? $kol->communications->map(fn ($communication) => [
                'id' => $communication->id,
                'opportunity_id' => $communication->opportunity_id,
                'channel' => $communication->channel,
                'direction' => $communication->direction ?? 'outbound',
                'summary' => $communication->summary,
                'contacted_at' => $communication->contacted_at?->format('Y-m-d\TH:i'),
                'next_action' => $communication->next_action,
                'next_follow_up_at' => $communication->next_follow_up_at?->format('Y-m-d\TH:i'),
                'creator' => $communication->creator ? ['id' => $communication->creator->id, 'name' => $communication->creator->name] : null,
                'opportunity' => $communication->opportunity ? ['id' => $communication->opportunity->id, 'title' => $communication->opportunity->title] : null,
            ])->values()->all() : [],
            'opportunities' => Schema::hasTable('kol_opportunities') && $kol->relationLoaded('opportunities') ? $kol->opportunities->map(fn ($item) => [
                'id' => $item->id,
                'title' => $item->title,
                'cooperation_type' => $item->cooperation_type,
                'target_products' => $item->target_products ?? [],
                'stage' => $item->stage,
                'owner_id' => $item->owner_id,
                'order_id' => $item->order_id,
                'owner' => $item->owner ? ['id' => $item->owner->id, 'name' => $item->owner->name] : null,
                'estimated_cost' => $item->estimated_cost !== null ? (float) $item->estimated_cost : null,
                'currency' => $item->currency,
                'expected_publish_at' => $item->expected_publish_at?->format('Y-m-d'),
                'next_follow_up_at' => $item->next_follow_up_at?->format('Y-m-d\TH:i'),
                'next_action' => $item->next_action,
                'status' => $item->status,
                'notes' => $item->notes,
            ])->values()->all() : [],
            'collaborations' => Schema::hasTable('kol_collaborations') && $kol->relationLoaded('collaborations') ? $kol->collaborations->map(fn ($item) => [
                'id' => $item->id,
                'opportunity_id' => $item->opportunity_id,
                'owner_id' => $item->owner_id,
                'owner' => $item->owner ? ['id' => $item->owner->id, 'name' => $item->owner->name] : null,
                'title' => $item->title,
                'post_url' => $item->post_url,
                'cooperation_type' => $item->cooperation_type,
                'status' => $item->status,
                'agreement_amount' => $item->agreement_amount !== null ? (float) $item->agreement_amount : null,
                'currency' => $item->currency,
                'agreed_at' => $item->agreed_at?->format('Y-m-d'),
                'planned_publish_at' => $item->planned_publish_at?->format('Y-m-d'),
                'deliverables' => $item->deliverables,
                'fulfillment_required' => (bool) $item->fulfillment_required,
                'notes' => $item->notes,
                'products' => $item->products->map(fn ($row) => ['id' => $row->id, 'product_id' => $row->product_id, 'sku' => $row->sku_snapshot, 'name' => $row->product_name_snapshot, 'quantity' => $row->quantity])->values()->all(),
                'fulfillment_order' => $item->order ? [
                    'id' => $item->order->id,
                    'internal_order_number' => $item->order->internal_order_number,
                    'erp_order_id' => $item->order->erp_order_id,
                    'external_order_number' => $item->order->external_order_number,
                    'order_status' => $item->order->order_status instanceof \BackedEnum ? $item->order->order_status->value : (string) $item->order->order_status,
                    'shipment' => $item->order->shipment ? [
                        'shipment_status' => $item->order->shipment->shipment_status instanceof \BackedEnum ? $item->order->shipment->shipment_status->value : (string) $item->order->shipment->shipment_status,
                        'warehouse_name' => $item->order->shipment->warehouse?->name,
                        'carrier' => $item->order->shipment->carrier,
                        'service' => $item->order->shipment->service,
                        'tracking_number' => $item->order->shipment->tracking_number,
                        'shipped_at' => $item->order->shipment->shipped_at?->toIso8601String(),
                    ] : null,
                    'manual_sync_status' => $item->order->manualSync?->website_sync_status?->value,
                ] : null,
                'created_at' => $item->created_at?->format('Y-m-d H:i:s'),
            ])->values()->all() : [],
            'contents' => Schema::hasTable('kol_contents') && $kol->relationLoaded('contents') ? $kol->contents->map(fn ($item) => [
                'id' => $item->id,
                'collaboration_id' => $item->collaboration_id,
                'platform' => $item->platform,
                'content_type' => $item->content_type,
                'publication_status' => $item->publication_status,
                'post_url' => $item->post_url,
                'planned_publish_at' => $item->planned_publish_at?->format('Y-m-d'),
                'published_at' => $item->published_at?->format('Y-m-d'),
                'evidence_classification' => $item->evidenceClassification(),
                'attachments' => $item->attachments->map(fn ($attachment) => [
                    'id' => $attachment->id,
                    'name' => $attachment->original_name,
                    'url' => route('kol.contents.evidence.show', ['content' => $item->id, 'attachment' => $attachment->id], false),
                ])->values()->all(),
            ])->values()->all() : [],
            'historical_opportunities' => Schema::hasTable('kol_opportunities') && $kol->relationLoaded('opportunities') ? $kol->opportunities->filter(fn ($item) => $item->status !== 'active')->take(20)->map(fn ($item) => [
                'id' => $item->id,
                'title' => $item->title,
                'cooperation_type' => $item->cooperation_type,
                'stage' => $item->stage,
                'status' => $item->status,
                'created_at' => $item->created_at?->format('Y-m-d'),
                'estimated_cost' => $item->estimated_cost !== null ? (float) $item->estimated_cost : null,
                'currency' => $item->currency,
                'owner' => $item->owner ? ['id' => $item->owner->id, 'name' => $item->owner->name] : null,
            ])->values()->all() : [],
            'social_accounts' => $kol->socialAccounts->map(fn ($sa) => [
                'id' => $sa->id,
                'platform' => $sa->platform,
                'handle' => $sa->handle,
                'profile_url' => $sa->profile_url,
                'is_active' => $sa->is_active,
                'latest_metric' => $sa->latestMetric ? [
                    'followers' => $sa->latestMetric->followers,
                    'raw_followers_value' => $sa->latestMetric->raw_followers_value,
                    'measured_at' => $sa->latestMetric->measured_at?->format('Y-m-d'),
                ] : null,
            ])->values()->all(),
        ];
    }
}
